import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/feature_capabilities.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';

import '../../tool/merchant_generator/build_plan.dart';
import '../../tool/merchant_generator/manifest.dart';
import 'synthetic_merchants.dart';

MerchantBuildPlan _plan(SyntheticMerchant merchant,
    {void Function(Map<String, Object?> m)? edit,
    void Function(Map<String, List<int>> b)? editBundle}) {
  final m = merchant.manifestCopy();
  edit?.call(m);
  final parsed = parseMerchantManifest(m);
  expect(parsed.manifest, isNotNull,
      reason: 'the edit must keep the manifest parseable: ${parsed.issues}');
  final bundle = merchant.bundleCopy();
  editBundle?.call(bundle);
  return planMerchantBuild(parsed.manifest!, bundle);
}

List<String> _errors(MerchantBuildPlan p) =>
    p.issues.errors.map((i) => i.code).toList();

List<String> _warnings(MerchantBuildPlan p) => p.issues
    .where((i) => i.severity == ConfigSeverity.warning)
    .map((i) => i.code)
    .toList();

void main() {
  group('the capability and launch defines', () {
    Map<String, Object?> defines(SyntheticMerchant m,
            {void Function(Map<String, Object?> m)? edit}) =>
        _plan(m, edit: edit).defines;

    void facebook(Map<String, Object?> m, {bool autoLog = false}) {
      (m['sign_in'] as Map)['facebook'] = {
        'app_id': '123456789012345',
        'auto_log_app_events': autoLog,
      };
    }

    test('LAUNCH_BACKGROUND is the manifest colour, one per merchant', () {
      expect(defines(acmeMerchant())['LAUNCH_BACKGROUND'], '#1455AC');
      expect(defines(bravoMerchant())['LAUNCH_BACKGROUND'], '#0B3D2E');
    });

    test('no launch colour set: the define is left out (template default)', () {
      // The adaptive slot goes with it: since Session 11 an adaptive icon
      // without a background colour is refused rather than half-written, so a
      // merchant with no colour at all is a merchant with no adaptive icon.
      final d = defines(acmeMerchant(), edit: (m) {
        final branding = m['branding']! as Map;
        branding.remove('launch_background');
        (branding['assets']! as Map).remove('adaptive_icon_android');
      });
      expect(d.containsKey('LAUNCH_BACKGROUND'), isFalse);
    });

    test('APPLE_SIGN_IN_ENABLED follows sign_in.apple.enabled', () {
      expect(defines(acmeMerchant())['APPLE_SIGN_IN_ENABLED'], 'true');
      expect(
          defines(acmeMerchant(),
              edit: (m) => (m['sign_in'] as Map)
                  .remove('apple'))['APPLE_SIGN_IN_ENABLED'],
          'false');
    });

    test('ATT_REQUEST_ENABLED only when a purpose string is given', () {
      expect(defines(acmeMerchant())['ATT_REQUEST_ENABLED'], 'false');
      expect(
          defines(acmeMerchant(),
                  edit: (m) => (m['ios'] as Map)['tracking_usage_description'] =
                      'Used to measure the effect of our offers.')[
              'ATT_REQUEST_ENABLED'],
          'true');
    });

    test('META_TRACKING_ENABLED needs the Facebook SDK and event logging', () {
      expect(defines(acmeMerchant())['META_TRACKING_ENABLED'], 'false');
      expect(defines(acmeMerchant(), edit: facebook)['META_TRACKING_ENABLED'],
          'false');
      expect(
          defines(acmeMerchant(),
              edit: (m) => facebook(m, autoLog: true))['META_TRACKING_ENABLED'],
          'true');
    });

    test('META_ADVERTISER_ID_ENABLED follows the manifest, not the SDK switch',
        () {
      expect(defines(acmeMerchant())['META_ADVERTISER_ID_ENABLED'], 'false');
      // The SDK present with event logging on, advertiser-id still off.
      expect(
          defines(acmeMerchant(), edit: (m) => facebook(m, autoLog: true))[
              'META_ADVERTISER_ID_ENABLED'],
          'false');
      expect(
          defines(acmeMerchant(), edit: (m) {
            facebook(m, autoLog: true);
            ((m['sign_in'] as Map)['facebook']
                as Map)['advertiser_id_collection'] = true;
          })['META_ADVERTISER_ID_ENABLED'],
          'true');
    });

    test('Google sign-in without Apple draws a recommendation (F20)', () {
      final noApple = _plan(acmeMerchant(),
          edit: (m) => (m['sign_in'] as Map).remove('apple'));
      expect(noApple.issues.map((i) => i.code), ['apple_sign_in_recommended']);
      expect(noApple.issues.single.severity, ConfigSeverity.warning);
      expect(noApple.issues.single.message, startsWith('Google sign-in'));
      expect(noApple.issues.single.message, isNot(contains('Facebook')));
      expect(noApple.issues.errors, isEmpty);
    });

    test('a Facebook block alone offers no sign-in, so it draws no warning',
        () {
      // The app draws no Facebook sign-in button (the code is compiled out):
      // the block only configures the Meta SDK, and a warning that says
      // otherwise would push the merchant into an Apple entitlement it does
      // not need.
      for (final autoLog in [false, true]) {
        final fbOnly = _plan(acmeMerchant(), edit: (m) {
          (m['sign_in'] as Map)
            ..remove('apple')
            ..remove('google');
          facebook(m, autoLog: autoLog);
        });
        expect(fbOnly.issues, isEmpty, reason: 'autoLog=$autoLog');
      }
      // With Google as well, it is Google that counts.
      final both = _plan(acmeMerchant(), edit: (m) {
        (m['sign_in'] as Map).remove('apple');
        facebook(m);
      });
      expect(both.issues.map((i) => i.code), ['apple_sign_in_recommended']);
    });

    test('no third-party sign-in, or Apple enabled: no recommendation', () {
      expect(
          _plan(acmeMerchant(),
              edit: (m) => (m['sign_in'] as Map)
                ..remove('apple')
                ..remove('google')).issues,
          isEmpty);
      expect(_plan(acmeMerchant()).issues, isEmpty);
    });

    test('the template reads every define the generator writes', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        facebook(m, autoLog: true);
        (m['ios'] as Map)['tracking_usage_description'] = 'Measure offers.';
      });
      expect(_errors(plan), isEmpty);
    });
  });

  group('a complete merchant plans cleanly', () {
    for (final merchant in [acmeMerchant(), bravoMerchant()]) {
      test(
          '${merchant.name}: no issue, and the defines are the merchant\'s own',
          () {
        final plan = _plan(merchant);
        // Bravo offers Google sign-in without Apple: only the recommendation.
        expect(plan.issues.map((i) => i.code),
            merchant.name == 'bravo' ? ['apple_sign_in_recommended'] : isEmpty,
            reason: plan.issues.join('\n'));
        expect(plan.issues.errors, isEmpty);
        final defines = plan.defines;
        expect(defines['APP_ENV'], 'production');
        expect(
            defines['STORE_KEY'], (merchant.manifest['store']! as Map)['key']);
        expect(defines['MERCHANT_CONFIG_ASSET'], 'assets/config/merchant.json');
        for (final key in [
          'FIREBASE_PROJECT_ID',
          'FIREBASE_MESSAGING_SENDER_ID',
          'FIREBASE_ANDROID_APP_ID',
          'FIREBASE_ANDROID_API_KEY',
          'FIREBASE_IOS_APP_ID',
          'FIREBASE_IOS_API_KEY',
        ]) {
          expect(defines[key], isNotEmpty, reason: key);
        }
        // Derived from the merchant's own files and nothing else.
        expect(merchant.identifiers.contains(defines['FIREBASE_PROJECT_ID']),
            isTrue);
        for (final value in defines.values) {
          expect(TemplateIdentity.isTemplateValue('$value'), isFalse,
              reason: '$value');
        }
      });
    }

    test('the two merchants share no define value except the structure', () {
      final a = _plan(acmeMerchant()).defines;
      final b = _plan(bravoMerchant()).defines;
      for (final key in a.keys) {
        final va = '${a[key]}';
        // Structure, not identity: the same environment, the same bundled
        // runtime-config path, and capability switches that two merchants may
        // well both leave off.
        if (va.isEmpty ||
            const {
              'APP_ENV',
              'MERCHANT_CONFIG_ASSET',
              'ATT_REQUEST_ENABLED',
              'META_TRACKING_ENABLED',
              'META_ADVERTISER_ID_ENABLED',
            }.contains(key)) {
          continue;
        }
        expect(b[key], isNot(a[key]), reason: key);
      }
    });

    test('the embedded runtime document is a valid MerchantRuntimeConfig', () {
      for (final merchant in [acmeMerchant(), bravoMerchant()]) {
        final plan = _plan(merchant);
        final config = MerchantRuntimeConfig.fromJson(plan.runtimeDocument,
            source: MerchantConfigOrigin.bundled);
        final problems = config.validate();
        expect(problems.hasErrors, isFalse, reason: problems.join('\n'));
        expect(config.storeKey, (merchant.manifest['store']! as Map)['key']);
      }
    });

    test('without a runtime section a minimal valid document is derived', () {
      final plan = _plan(acmeMerchant(), edit: (m) => m.remove('runtime'));
      expect(plan.issues, isEmpty, reason: plan.issues.join('\n'));
      final doc = plan.runtimeDocument;
      expect((doc['store']! as Map)['key'], 'st_01HZACME0001');
      expect((doc['api']! as Map)['base_url'], 'https://shop.acme-store.test');
    });
  });

  group('push environment', () {
    void push(Map<String, Object?> m, {String? manifest, Object? publishing}) {
      if (manifest != null) (m['ios'] as Map)['push_environment'] = manifest;
      final ios = (m['publishing'] as Map)['ios'] as Map;
      if (publishing == #absent) {
        ios.remove('push_environment');
      } else if (publishing != null) {
        ios['push_environment'] = publishing;
      }
    }

    test('the entitlement and the publishing record must agree', () {
      final mismatch = _plan(acmeMerchant(),
          edit: (m) =>
              push(m, manifest: 'development', publishing: 'production'));
      expect(_errors(mismatch), contains('push_environment_mismatch'));
      final other = _plan(acmeMerchant(),
          edit: (m) =>
              push(m, manifest: 'production', publishing: 'development'));
      expect(_errors(other), contains('push_environment_mismatch'));
      final agree = _plan(acmeMerchant(),
          edit: (m) =>
              push(m, manifest: 'production', publishing: 'production'));
      expect(_errors(agree), isNot(contains('push_environment_mismatch')));
      expect(_errors(agree), isEmpty);
    });

    test('a publishing record without the key is not a mismatch', () {
      final plan =
          _plan(acmeMerchant(), edit: (m) => push(m, publishing: #absent));
      expect(_errors(plan), isNot(contains('push_environment_mismatch')));
      expect(_errors(plan), isEmpty);
    });

    group('an export is a store build: development is an error (F17)', () {
      for (final entry in <String, Object?>{
        'the publishing record states production': 'production',
        'the publishing record states the same': 'development',
        'the publishing record omits the key': #absent,
      }.entries) {
        test('ios.push_environment=development when ${entry.key}', () {
          final plan = _plan(acmeMerchant(),
              edit: (m) =>
                  push(m, manifest: 'development', publishing: entry.value));
          expect(plan.ok, isFalse);
          final issue = plan.issues.errors
              .singleWhere((i) => i.code == 'push_environment_not_production');
          expect(issue.field, 'ios.push_environment');
          expect(issue.message, contains('production'));
        });
      }

      test('with no publishing.ios section at all', () {
        final plan = _plan(acmeMerchant(), edit: (m) {
          (m['ios'] as Map)['push_environment'] = 'development';
          (m['publishing'] as Map).remove('ios');
        });
        expect(_errors(plan), contains('push_environment_not_production'));
        expect(plan.ok, isFalse);
      });

      test('production, stated or by default, is not an error', () {
        for (final edit in <void Function(Map<String, Object?>)>[
          (m) => push(m, manifest: 'production'),
          (m) => (m['ios'] as Map).remove('push_environment'),
        ]) {
          final plan = _plan(acmeMerchant(), edit: edit);
          expect(_errors(plan),
              isNot(contains('push_environment_not_production')));
          expect(plan.ok, isTrue, reason: plan.issues.join('\n'));
        }
      });
    });
  });

  group('the release rules apply to the manifest', () {
    test('the template identity is refused', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        (m['app']! as Map)['name'] = TemplateIdentity.appName;
        (m['api']! as Map)['base_url'] = TemplateIdentity.apiBaseUrl;
        (m['android']! as Map)['application_id'] =
            TemplateIdentity.androidApplicationId;
        (m['links']! as Map)['url_scheme'] = TemplateIdentity.urlScheme;
        ((m['runtime']! as Map)['api']! as Map)['base_url'] =
            TemplateIdentity.apiBaseUrl;
      });
      expect(_errors(plan), contains('template_identity_in_release'));
    });

    test('a Firebase file of another application is refused', () {
      final bravo = bravoMerchant();
      final plan = _plan(acmeMerchant(), editBundle: (b) {
        b['firebase/google-services.json'] =
            bravo.bundle['firebase/google-services.json']!;
      });
      expect(_errors(plan), contains('firebase_android_package_mismatch'));
    });

    test('a missing Firebase file is a bundle error and a release error', () {
      final plan = _plan(acmeMerchant(),
          editBundle: (b) => b.remove('firebase/GoogleService-Info.plist'));
      expect(_errors(plan), contains('bundle_file_missing'));
      expect(_errors(plan), contains('firebase_ios_file_missing'));
    });

    test('a publishing identity for another application is refused', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        ((m['publishing']! as Map)['android']! as Map)['application_id'] =
            'com.rival.shop';
      });
      expect(_errors(plan), isNotEmpty);
    });

    test('a trailing-slash API host is refused by the release gate', () {
      const url = 'https://shop.acme-store.test/';
      final plan = _plan(acmeMerchant(), edit: (m) {
        (m['api']! as Map)['base_url'] = url;
        ((m['runtime']! as Map)['api']! as Map)['base_url'] = url;
      });
      expect(_errors(plan), contains('api_base_url_trailing_slash'));
    });

    test('a plain-http API host never gets as far as a plan', () {
      // the manifest parser itself requires an https URL (second review 52)
      const url = 'http://shop.acme-store.test';
      final m = acmeMerchant().manifestCopy();
      (m['api']! as Map)['base_url'] = url;
      ((m['runtime']! as Map)['api']! as Map)['base_url'] = url;
      final parsed = parseMerchantManifest(m);
      expect(parsed.manifest, isNull);
      expect(parsed.issues.errors.map((i) => i.code), contains('url_invalid'));
    });

    test('every deep-link host is validated, not only the first', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        (m['links']! as Map)['deep_link_hosts'] = [
          'shop.acme-store.test',
          'Not A Host'
        ];
      });
      final bad = plan.issues.errors
          .where((i) => i.field == 'links.deep_link_hosts[1]');
      expect(bad, isNotEmpty);
    });

    test('a Google client id of another project is refused', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        ((m['sign_in']! as Map)['google']! as Map)['server_client_id'] =
            '590173824461-webbravoclient.apps.googleusercontent.com';
      });
      expect(
          _errors(plan), contains('google_server_client_id_project_mismatch'));
    });
  });

  group('the runtime document must describe the same store', () {
    test('a different store key or API host is refused', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        ((m['runtime']! as Map)['store']! as Map)['key'] = 'st_01HZOTHER9999';
        ((m['runtime']! as Map)['api']! as Map)['base_url'] =
            'https://elsewhere.test';
      });
      expect(
          _errors(plan),
          containsAll(
              ['runtime_store_key_mismatch', 'runtime_api_base_url_mismatch']));
    });

    test('unknown keys, bad colours and non-boolean features are refused', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        final r = m['runtime']! as Map;
        r['surprise'] = 1;
        (r['branding']! as Map)['primary_color'] = 'blue';
        (r['features']! as Map)['wallet'] = 'yes';
      });
      expect(
          _errors(plan),
          containsAll([
            'runtime_unknown_key',
            'runtime_color_invalid',
            'runtime_feature_not_boolean'
          ]));
    });

    /// Session 11, Task D. The feature VALUES were checked; the KEYS were
    /// not. `FeatureCapabilities.fromMap` drops an unrecognised key into
    /// `unknownKeys` and leaves every real feature at its default, which is
    /// **enabled** — and the only code that reports `unknownKeys` is
    /// `MerchantRuntimeConfig.validate()`, which nothing in this pipeline
    /// runs. So a merchant who switched a feature off under a typo shipped it
    /// on, with no error and no warning. The same mistake class is already
    /// refused for defines (`define_unknown_to_template`) and for fonts
    /// (`runtime_font_unsupported`, D-034), for exactly this reason.
    test('a feature key the app does not know is refused', () {
      for (final key in const [
        'walet', // a typo
        'loyality', // a plausible misspelling
        'dark_mode', // a setting, not a capability
      ]) {
        final plan = _plan(acmeMerchant(), edit: (m) {
          (((m['runtime']! as Map)['features'])! as Map)[key] = false;
        });
        expect(_errors(plan), contains('runtime_feature_unknown'),
            reason: 'features.$key reaches nothing, so the merchant\'s "off" '
                'silently becomes "on"');
      }
    });

    test('every key the app does know is accepted', () {
      // Not a sample: the whole enum, so a renamed feature cannot pass here
      // while failing in the app.
      final plan = _plan(acmeMerchant(), edit: (m) {
        final features = ((m['runtime']! as Map)['features'])! as Map;
        for (final feature in AppFeature.values) {
          features[feature.key] = true;
        }
      });
      expect(_errors(plan), isNot(contains('runtime_feature_unknown')));
    });

    test('a retired key cannot be enabled; carrying it off still builds', () {
      // D-044. The two directions are deliberately different. A manifest
      // written before a retirement is still a correct manifest, so carrying
      // the key disabled must keep generating — but asking for the feature to
      // be ON is asking for something no build can deliver, and silently
      // producing an app without it is how a merchant discovers the gap in
      // the store listing instead of here.
      expect(retiredFeatureKeys, isNotEmpty,
          reason: 'this test is about the retired register; if it empties, '
              'delete the test with the last entry');
      for (final key in retiredFeatureKeys.keys) {
        final enabling = _plan(acmeMerchant(), edit: (m) {
          (((m['runtime']! as Map)['features'])! as Map)[key] = true;
        });
        expect(_errors(enabling), contains('runtime_feature_retired'),
            reason: 'features.$key names a feature that is not in the app');
        expect(_errors(enabling), isNot(contains('runtime_feature_unknown')),
            reason: 'a retired key is known and dead, not unrecognised');

        final carrying = _plan(acmeMerchant(), edit: (m) {
          (((m['runtime']! as Map)['features'])! as Map)[key] = false;
        });
        expect(_errors(carrying), isEmpty,
            reason: 'an older document that carries it disabled still builds');
        expect(
            _warnings(carrying), contains('runtime_feature_retired_ignored'));
        expect((carrying.runtimeDocument['features']! as Map).keys,
            isNot(contains(key)),
            reason: 'a retired key must not reach the generated runtime '
                'document: the export would carry dead config');
      }
    });

    test('no define is generated for a retired manifest key (D-044)', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        (m['integrations']! as Map)['health_news_feed_url'] =
            'https://news.example.test/wp-json/wp/v2/posts';
      });
      expect(plan.defines.keys, isNot(contains('HEALTH_NEWS_FEED_URL')));
      expect(_errors(plan), isEmpty, reason: 'an older manifest still builds');
      // The warning belongs to the manifest parse, not to the plan: see
      // test/generator/manifest_test.dart, 'a key an owner decision retired'.
      expect(plan.defines.values.whereType<String>(),
          isNot(contains('https://news.example.test/wp-json/wp/v2/posts')),
          reason: 'the value must not reach any other define either');
    });

    test('a key in the app\'s other accepted spellings is accepted', () {
      // AppFeature.fromKey normalises case and hyphens and also matches the
      // enum name itself; the generator must accept exactly what the app
      // accepts, or it would refuse a document the app reads correctly.
      for (final key in const ['flashDeals', 'flash-deals', 'FLASH_DEALS']) {
        final plan = _plan(acmeMerchant(), edit: (m) {
          (((m['runtime']! as Map)['features'])! as Map)[key] = false;
        });
        expect(_errors(plan), isNot(contains('runtime_feature_unknown')),
            reason: key);
      }
    });

    test('a default language or currency that is not offered is refused', () {
      final plan = _plan(acmeMerchant(), edit: (m) {
        final r = m['runtime']! as Map;
        (r['locales']! as Map)['default'] = 'fr';
        (r['currencies']! as Map)['default'] = 'EUR';
      });
      expect(
          _errors(plan),
          containsAll([
            'runtime_locales_default_unsupported',
            'runtime_currencies_default_unsupported'
          ]));
    });
  });

  test('a plan never carries a Firebase value the files do not have', () {
    final plan = _plan(acmeMerchant());
    final json = jsonEncode(plan.defines);
    expect(json, isNot(contains('bravo')));
  });
}
