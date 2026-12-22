import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/white_label.dart';

AppBuildConfig _build({
  String asset = '',
  String storeKey = '',
  AppEnvironment env = AppEnvironment.development,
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
      merchantConfigAsset: asset,
      platform: const PlatformConfiguration(
        androidApplicationId: 'com.acme.shop',
        iosBundleId: 'com.acme.shop',
        firebaseProjectId: 'acme-shop',
        deepLinkHost: '',
        urlScheme: '',
      ),
    );

const _assetPath = 'assets/white_label/merchant.json';

Future<String> _exampleLoader(String path) async {
  expect(path, _assetPath, reason: 'the configured asset is what is loaded');
  return File('white_label/example.merchant.json').readAsStringSync();
}

void main() {
  group('resolveMerchantConfig (CFG-2)', () {
    test('without a bundled asset the app keeps the legacy single-shop config',
        () async {
      var loaderCalls = 0;
      final r = await resolveMerchantConfig(
        _build(),
        loadAsset: (_) async {
          loaderCalls++;
          return '{}';
        },
      );
      expect(loaderCalls, 0, reason: 'nothing is read unless an asset is set');
      expect(r.usedFallback, isTrue);
      expect(r.rejected, isEmpty);
      expect(r.config.displayName, 'Legacy Shop');
      expect(r.config.apiBaseUrl, 'https://legacy.example');
      expect(r.config.source, MerchantConfigOrigin.buildFallback);
    });

    test('a bundled merchant document is used when it validates', () async {
      final r = await resolveMerchantConfig(_build(asset: _assetPath),
          loadAsset: _exampleLoader);
      expect(r.usedFallback, isFalse);
      expect(r.config.source, MerchantConfigOrigin.bundled);
      expect(r.config.displayName, 'Example Store');
      expect(r.config.features.isDisabled(AppFeature.multiVendor), isTrue);
    });

    test('a missing asset falls back and never throws', () async {
      final r = await resolveMerchantConfig(_build(asset: _assetPath),
          loadAsset: (_) async => throw Exception('Unable to load asset'));
      expect(r.usedFallback, isTrue);
      expect(r.config.displayName, 'Legacy Shop');
    });

    test('a corrupt document falls back and is reported, not hidden', () async {
      final r = await resolveMerchantConfig(_build(asset: _assetPath),
          loadAsset: (_) async => '{not json');
      expect(r.usedFallback, isTrue);
      expect(r.rejected.single.value.map((i) => i.code),
          contains('source_unreadable'));
    });

    test('an invalid document falls back with the reasons', () async {
      final r = await resolveMerchantConfig(_build(asset: _assetPath),
          loadAsset: (_) async => jsonEncode({'schema_version': 1}));
      expect(r.usedFallback, isTrue);
      expect(r.rejected.single.value.errors.map((i) => i.code),
          contains('store_key_missing'));
    });

    test('a build bound to one store ignores a bundled document for another',
        () async {
      final r = await resolveMerchantConfig(
          _build(asset: _assetPath, storeKey: 'st_OTHER'),
          loadAsset: _exampleLoader);
      expect(r.usedFallback, isTrue);
      expect(r.rejected.single.value.errors.map((i) => i.code),
          contains('store_key_mismatch'));
    });

    test('a production build refuses a bundled document over plain http',
        () async {
      final json = jsonDecode(
              File('white_label/example.merchant.json').readAsStringSync())
          as Map<String, Object?>;
      (json['api'] as Map)['base_url'] = 'http://shop.local';
      final r = await resolveMerchantConfig(
          _build(asset: _assetPath, env: AppEnvironment.production),
          loadAsset: (_) async => jsonEncode(json));
      expect(r.usedFallback, isTrue);
      expect(r.rejected.single.value.errors.map((i) => i.code),
          contains('api_base_url_not_https'));
    });

    test('the fallback equals what the app registered before CFG-2', () async {
      final build = _build();
      final r = await resolveMerchantConfig(build, loadAsset: (_) async => '');
      final before = MerchantRuntimeConfig.fallback(build);
      expect(r.config.describe(), before.describe());
    });
  });

  group('MERCHANT_CONFIG_ASSET define', () {
    test('defaults to nothing, so a plain build is unchanged', () {
      expect(BuildDefines.merchantConfigAsset, isEmpty);
      expect(AppBuildConfig.current.merchantConfigAsset, isEmpty);
    });

    test('must be a bundled .json asset path', () {
      for (final bad in [
        'merchant.json',
        'assets/merchant.txt',
        '/etc/x.json'
      ]) {
        expect(_build(asset: bad).validate().errors.map((i) => i.code),
            contains('merchant_config_asset_invalid'),
            reason: bad);
      }
      expect(_build(asset: _assetPath).validate().errors, isEmpty);
    });
  });
}
