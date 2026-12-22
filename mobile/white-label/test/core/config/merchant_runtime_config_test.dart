import 'dart:convert';
import 'dart:io';
import 'dart:ui';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/white_label.dart';

AppBuildConfig _build({
  AppEnvironment env = AppEnvironment.development,
  String storeKey = '',
}) =>
    AppBuildConfig(
      appName: 'Legacy Shop',
      slogan: '',
      appVersion: '2.1.0',
      apiBaseUrl: 'https://legacy.example',
      googleServerClientId: '',
      pushTopic: 'topic',
      storeKey: storeKey,
      environment: env,
      platform: const PlatformConfiguration(
        androidApplicationId: 'com.acme.shop',
        iosBundleId: 'com.acme.shop',
        firebaseProjectId: 'acme-shop',
        deepLinkHost: '',
        urlScheme: '',
      ),
    );

Map<String, Object?> _example() =>
    jsonDecode(File('white_label/example.merchant.json').readAsStringSync())
        as Map<String, Object?>;

void main() {
  group('fallback', () {
    test('reproduces the legacy single-shop behaviour from the build config',
        () {
      final fallback = MerchantRuntimeConfig.fallback(_build());
      expect(fallback.displayName, 'Legacy Shop');
      expect(fallback.apiBaseUrl, 'https://legacy.example');
      expect(fallback.defaultLanguage, 'ar');
      expect(fallback.languages.map((l) => l.code), ['ar', 'en']);
      expect(fallback.languages.first.rtl, isTrue);
      expect(fallback.features.isEnabled(AppFeature.wallet), isTrue);
      expect(fallback.source, MerchantConfigOrigin.buildFallback);
      expect(fallback.isCompatibleWith('0.0.1'), isTrue);
    });
  });

  group('the example document in white_label/', () {
    test('parses and validates cleanly', () {
      final config = MerchantRuntimeConfig.fromJson(_example());
      final issues = config.validate();
      expect(issues.hasErrors, isFalse, reason: issues.join('\n'));
      expect(config.storeKey, isNotEmpty);
      expect(config.nameFor('ar'), isNot(config.displayName));
      expect(config.nameFor('xx'), config.displayName);
      expect(config.branding.primaryColor, isA<Color>());
      expect(config.currencies.first.code, 'SYP');
      expect(config.features.isDisabled(AppFeature.multiVendor), isTrue);
      expect(config.features.isEnabled(AppFeature.wallet), isTrue);
    });
  });

  group('copyWith', () {
    test('replaces only what it is given and never the identity', () {
      final base = MerchantRuntimeConfig.fromJson(_example());
      final copy = base.copyWith(
        displayName: 'Other',
        contact: const ContactInfo(phone: '1'),
        currencies: const [
          CurrencyOption(
              code: 'SYP', symbol: 'S', decimals: 0, symbolAfter: true)
        ],
      );
      expect(copy.displayName, 'Other');
      expect(copy.contact.phone, '1');
      expect(copy.currencies.single.code, 'SYP');
      // identity and everything not given is carried over unchanged
      expect(copy.storeKey, base.storeKey);
      expect(copy.apiBaseUrl, base.apiBaseUrl);
      expect(copy.schemaVersion, base.schemaVersion);
      expect(copy.source, base.source);
      expect(copy.revision, base.revision);
      expect(
          copy.languages.map((l) => l.code), base.languages.map((l) => l.code));
      expect(copy.features, same(base.features));
      expect(copy.branding, same(base.branding));
      expect(identical(base.copyWith(), base), isFalse);
      expect(base.displayName, isNot('Other')); // the original is untouched
    });
  });

  group('lenient parsing', () {
    test('an empty object parses and reports the missing fields as errors', () {
      final config = MerchantRuntimeConfig.fromJson(const {});
      final codes = config.validate().errors.map((i) => i.code).toList();
      expect(
          codes,
          containsAll([
            'schema_version_missing',
            'store_key_missing',
            'display_name_missing',
            'api_base_url_invalid',
            'languages_missing',
          ]));
    });

    test('wrong types do not throw', () {
      final config = MerchantRuntimeConfig.fromJson({
        'schema_version': 'one',
        'store': 'not a map',
        'locales': {'supported': 'ar', 'default': 7},
        'currencies': {
          'supported': [1, null, 'x']
        },
        'branding': {'primary_color': 'reddish', 'theme_mode': 'neon'},
        'features': ['wallet'],
      });
      expect(config.schemaVersion, 0);
      expect(config.languages, isEmpty);
      expect(config.currencies, isEmpty);
      expect(config.branding.primaryColor, isNull);
      expect(config.branding.themeMode, 'system');
      final codes = config.validate().map((i) => i.code);
      expect(codes, contains('branding_color_invalid'));
    });

    test('non-finite numbers do not throw (1e999 decodes to Infinity)', () {
      final config = MerchantRuntimeConfig.fromJson(
        jsonDecode(
                '{"schema_version": 1e999, "currencies": {"supported": [{"code": "SYP", "decimals": 1e999}]}}')
            as Map<String, Object?>,
      );
      expect(config.schemaVersion, 0);
      expect(config.currencies.single.decimals, 2,
          reason: 'falls back to the default number of decimals');
    });

    test('default language and currency are matched case-insensitively', () {
      final json = _example();
      (json['locales'] as Map)
        ..['default'] = 'AR'
        ..['supported'] = [
          {'code': 'AR'}
        ];
      (json['currencies'] as Map)
        ..['default'] = 'syp'
        ..['supported'] = [
          {'code': 'syp'}
        ];
      final config = MerchantRuntimeConfig.fromJson(json);
      expect(config.defaultLanguage, 'ar');
      expect(config.defaultCurrency, 'SYP');
      final issues = config.validate();
      expect(issues.hasErrors, isFalse, reason: issues.join('\n'));
    });

    test('a trailing slash on api.base_url is an error (callers append /path)',
        () {
      final json = _example();
      (json['api'] as Map)['base_url'] = 'https://shop.example/';
      final issues = MerchantRuntimeConfig.fromJson(json).validate();
      expect(issues.errors.map((i) => i.code),
          contains('api_base_url_trailing_slash'));
    });

    test('a newer schema than this build understands is rejected', () {
      final json = _example()..['schema_version'] = 99;
      final issues = MerchantRuntimeConfig.fromJson(json).validate();
      expect(issues.errors.map((i) => i.code),
          contains('schema_version_unsupported'));
    });

    test('default language / currency must be in the supported lists', () {
      final json = _example();
      (json['locales'] as Map)['default'] = 'fr';
      (json['currencies'] as Map)['default'] = 'EUR';
      final codes = MerchantRuntimeConfig.fromJson(json)
          .validate()
          .errors
          .map((i) => i.code);
      expect(
          codes,
          containsAll([
            'default_language_unsupported',
            'default_currency_unsupported'
          ]));
    });

    test('http base url is rejected only when https is required', () {
      final json = _example();
      (json['api'] as Map)['base_url'] = 'http://shop.local';
      final config = MerchantRuntimeConfig.fromJson(json);
      expect(config.validate(requireHttps: true).hasErrors, isTrue);
      expect(config.validate(requireHttps: false).hasErrors, isFalse);
    });

    test('unknown feature keys are reported as warnings and ignored', () {
      final json = _example();
      (json['features'] as Map)['teleportation'] = false;
      final issues = MerchantRuntimeConfig.fromJson(json).validate();
      expect(issues.hasErrors, isFalse);
      expect(issues.warnings.where((i) => i.code == 'feature_unknown'),
          hasLength(1));
    });
  });

  group('compatibility', () {
    test('min_app_version gates older builds only', () {
      final json = _example();
      (json['api'] as Map)['min_app_version'] = '2.2.0';
      final config = MerchantRuntimeConfig.fromJson(json);
      expect(config.isCompatibleWith('2.1.0'), isFalse);
      expect(config.isCompatibleWith('2.2.0'), isTrue);
      expect(config.isCompatibleWith('3.0.0+7'), isTrue);
      expect(config.isCompatibleWith('garbage'), isTrue,
          reason: 'unparseable -> do not lock out');
    });

    test('an unparseable min_app_version fails open but is reported', () {
      for (final bad in ['2.1.0-rc1', '2.3.0.1', 'soon']) {
        final json = _example();
        (json['api'] as Map)['min_app_version'] = bad;
        final config = MerchantRuntimeConfig.fromJson(json);
        expect(config.isCompatibleWith('0.0.1'), isTrue,
            reason: 'never locks shoppers out because of a typo ($bad)');
        final issues = config.validate();
        expect(issues.hasErrors, isFalse, reason: bad);
        expect(issues.warnings.map((i) => i.code),
            contains('min_app_version_invalid'),
            reason: bad);
      }
      final ok = _example();
      (ok['api'] as Map)['min_app_version'] = '2.2.0';
      expect(MerchantRuntimeConfig.fromJson(ok).validate().map((i) => i.code),
          isNot(contains('min_app_version_invalid')));
      expect(
          MerchantRuntimeConfig.fromJson(_example())
              .validate()
              .map((i) => i.code),
          isNot(contains('min_app_version_invalid')),
          reason: 'an absent minimum is fine');
    });

    test('AppVersion ordering', () {
      expect(AppVersion.tryParse('2.1.0')! < AppVersion.tryParse('2.1.1')!,
          isTrue);
      expect(AppVersion.tryParse('v2.10')!, const AppVersion(2, 10, 0));
      expect(AppVersion.tryParse('1.2.3.4'), isNull);
      expect(AppVersion.tryParse('a.b'), isNull);
    });
  });

  group('resolver', () {
    test('first valid source wins; invalid ones are recorded; fallback last',
        () async {
      final badJson = _example()..remove('store');
      final resolver = MerchantConfigResolver(build: _build(), sources: [
        const StaticMerchantConfigSource(null),
        StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(badJson,
            source: MerchantConfigOrigin.cached)),
        JsonMerchantConfigSource(
          location: 'white_label/example.merchant.json',
          loadString: (path) async => File(path).readAsStringSync(),
        ),
      ]);
      final resolution = await resolver.resolve();
      expect(resolution.usedFallback, isFalse);
      expect(resolution.config.source, MerchantConfigOrigin.bundled);
      expect(
          resolution.rejected.map((e) => e.key), [MerchantConfigOrigin.cached]);
      expect(resolution.rejected.single.value.hasErrors, isTrue);
    });

    test('a missing asset and no other source yields the build fallback',
        () async {
      final resolver = MerchantConfigResolver(build: _build(), sources: [
        JsonMerchantConfigSource(
          location: 'nope.json',
          loadString: (_) async => throw Exception('asset not found'),
        ),
      ]);
      final resolution = await resolver.resolve();
      expect(resolution.usedFallback, isTrue);
      expect(resolution.config.displayName, 'Legacy Shop');
    });

    test('a config for a different store is rejected by a bound build',
        () async {
      final other = _example();
      (other['store'] as Map)['key'] = 'st_OTHER';
      final resolver = MerchantConfigResolver(
        build: _build(storeKey: 'st_A'),
        sources: [
          StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(other,
              source: MerchantConfigOrigin.cached)),
        ],
      );
      final resolution = await resolver.resolve();
      expect(resolution.usedFallback, isTrue);
      expect(resolution.rejected.single.key, MerchantConfigOrigin.cached);
      expect(resolution.rejected.single.value.errors.map((i) => i.code),
          contains('store_key_mismatch'));
    });

    test('a config for the same store is accepted by a bound build', () async {
      final json = _example();
      final key = (json['store'] as Map)['key'] as String;
      final resolver = MerchantConfigResolver(
        build: _build(storeKey: key),
        sources: [
          StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(json))
        ],
      );
      final resolution = await resolver.resolve();
      expect(resolution.usedFallback, isFalse);
      expect(resolution.rejected, isEmpty);
    });

    test('the build store key is compared trimmed, like the published one',
        () async {
      final json = _example();
      final key = (json['store'] as Map)['key'] as String;
      final padded = _build(storeKey: '  $key\n');
      final accepted = await MerchantConfigResolver(build: padded, sources: [
        StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(json)),
      ]).resolve();
      expect(accepted.usedFallback, isFalse,
          reason: 'whitespace in the define must not reject its own store');

      final other = _example();
      (other['store'] as Map)['key'] = 'st_OTHER';
      final rejected = await MerchantConfigResolver(build: padded, sources: [
        StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(other)),
      ]).resolve();
      expect(rejected.usedFallback, isTrue);

      final blank = _build(storeKey: '   ');
      final unbound = await MerchantConfigResolver(build: blank, sources: [
        StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(other)),
      ]).resolve();
      expect(unbound.usedFallback, isFalse,
          reason: 'a blank STORE_KEY is "not bound", not "bound to nothing"');
    });

    test('an unbound build (no STORE_KEY) accepts any valid store', () async {
      final resolver = MerchantConfigResolver(
        build: _build(),
        sources: [
          StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(_example()))
        ],
      );
      expect((await resolver.resolve()).usedFallback, isFalse);
    });

    test('a corrupt document is recorded as rejected, not silently skipped',
        () async {
      for (final raw in ['{not json', '[1, 2, 3]']) {
        final resolver = MerchantConfigResolver(build: _build(), sources: [
          JsonMerchantConfigSource(
            location: 'cached.json',
            origin: MerchantConfigOrigin.cached,
            loadString: (_) async => raw,
          ),
        ]);
        final resolution = await resolver.resolve();
        expect(resolution.usedFallback, isTrue, reason: raw);
        expect(resolution.rejected, hasLength(1), reason: raw);
        expect(resolution.rejected.single.key, MerchantConfigOrigin.cached);
        expect(resolution.rejected.single.value.errors.map((i) => i.code),
            contains('source_unreadable'),
            reason: raw);
        expect(resolution.rejected.single.value.join('\n'),
            isNot(contains('not json')),
            reason: 'the document text must not leak into diagnostics');
      }
    });

    test('a source that throws is recorded and the next source still runs',
        () async {
      final resolver = MerchantConfigResolver(build: _build(), sources: [
        _ThrowingSource(),
        StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(_example())),
      ]);
      final resolution = await resolver.resolve();
      expect(resolution.usedFallback, isFalse);
      expect(resolution.rejected.single.value.errors.map((i) => i.code),
          contains('source_unreadable'));
    });

    test('a production build refuses an http merchant config and falls back',
        () async {
      final json = _example();
      (json['api'] as Map)['base_url'] = 'http://shop.local';
      final resolver = MerchantConfigResolver(
        build: _build(env: AppEnvironment.production),
        sources: [
          StaticMerchantConfigSource(MerchantRuntimeConfig.fromJson(json))
        ],
      );
      final resolution = await resolver.resolve();
      expect(resolution.usedFallback, isTrue);
      expect(resolution.rejected.single.value.errors.map((i) => i.code),
          contains('api_base_url_not_https'));
    });
  });
}

class _ThrowingSource implements MerchantConfigSource {
  @override
  MerchantConfigOrigin get origin => MerchantConfigOrigin.remote;

  @override
  Future<MerchantRuntimeConfig?> load() async => throw StateError('boom');
}
