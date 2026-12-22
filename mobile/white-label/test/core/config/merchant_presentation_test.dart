import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/feature_capabilities.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';

/// What the shopper sees of one merchant — its name, the languages it sells
/// in, its currency, how to reach it, where its shop lives on social media and
/// which features it bought — comes from that merchant's own runtime document
/// (P3-1). Where the document is silent the build-time template values stay,
/// so a development build behaves exactly as before.
void main() {
  final build = AppBuildConfig.current;

  /// The document shape the generator embeds (`locales`, `currencies`,
  /// `store`, see docs/architecture/MERCHANT-MANIFEST.md).
  MerchantRuntimeConfig config(Map<String, Object?> extra) =>
      MerchantRuntimeConfig.fromJson(<String, Object?>{
        'schema_version': 1,
        'store': <String, Object?>{
          'key': 'acme-shop',
          'display_name': 'Acme Shop',
          ...?(extra['store'] as Map<String, Object?>?),
        },
        'api': const <String, Object?>{'base_url': 'https://api.acme.example'},
        ...Map<String, Object?>.from(extra)..remove('store'),
      }, source: MerchantConfigOrigin.bundled);

  MerchantPresentation presentation(Map<String, Object?> extra) =>
      MerchantPresentation(config: config(extra), build: build);

  group('the name the shopper reads', () {
    test('the merchant display name wins over the build-time app name', () {
      final p = presentation(const {});
      expect(p.name, 'Acme Shop');
      expect(p.name, isNot(build.appName));
    });

    test('a localized name is used for that language only', () {
      final p = presentation(const {
        'store': {
          'display_names': {'ar': 'متجر أكمي', 'en': 'Acme Shop'},
        },
      });
      expect(p.nameFor('ar'), 'متجر أكمي');
      expect(p.nameFor('en'), 'Acme Shop');
      expect(p.nameFor('fr'), 'Acme Shop', reason: 'the display name');
    });

    test('without a merchant document the build-time name stays', () {
      final p = MerchantPresentation(
          config: MerchantRuntimeConfig.fallback(build), build: build);
      expect(p.name, build.appName);
      expect(p.nameFor('ar'), build.appName);
    });

    test('a blank display name does not blank the app', () {
      final p = MerchantPresentation(
          config: config(const {
            'store': {'display_name': '   '},
          }),
          build: build);
      expect(p.name, build.appName);
    });
  });

  group('languages', () {
    test('the merchant list is used, in its own order', () {
      final p = presentation(const {
        'locales': {
          'default': 'en',
          'supported': [
            {'code': 'en', 'name': 'English', 'country': 'US'},
            {'code': 'ar', 'name': 'العربية', 'country': 'SY', 'rtl': true},
          ],
        },
      });
      expect(p.languages.map((l) => l.languageCode), ['en', 'ar']);
      expect(p.languages.map((l) => l.countryCode), ['US', 'SY']);
      expect(p.languages.first.languageName, 'English');
      expect(p.defaultLanguageCode, 'en');
      expect(p.languages.every((l) => (l.imageUrl ?? '').isNotEmpty), isTrue,
          reason: 'every row keeps a flag the picker can draw');
    });

    test('an empty list keeps the template catalogue', () {
      final p = presentation(const {});
      expect(p.languages.map((l) => l.languageCode),
          MerchantPresentation.templateLanguages.map((l) => l.languageCode));
    });

    test('a language the app has no catalogue for is dropped', () {
      final p = presentation(const {
        'locales': {
          'supported': [
            {'code': 'ar', 'name': 'العربية', 'country': 'SY'},
            {'code': 'zz', 'name': 'Nowhere', 'country': 'ZZ'},
          ],
        },
      });
      expect(p.languages.map((l) => l.languageCode), ['ar']);
    });

    test('a default language outside the list falls back to the first', () {
      final p = presentation(const {
        'locales': {
          'default': 'en',
          'supported': [
            {'code': 'ar', 'name': 'العربية', 'country': 'SY'},
          ],
        },
      });
      expect(p.defaultLanguageCode, 'ar');
    });
  });

  group('currency', () {
    test('the merchant default currency formats the price', () {
      final p = presentation(const {
        'currencies': {
          'default': 'SYP',
          'supported': [
            {
              'code': 'SYP',
              'symbol': 'ل.س',
              'decimals': 0,
              'position': 'after',
            },
            {'code': 'USD', 'symbol': r'$', 'decimals': 2},
          ],
        },
      });
      expect(p.currency!.code, 'SYP');
      expect(p.format(1234.5), '1,235 ل.س');
      expect(p.format(0), '0 ل.س');
    });

    test('decimals and a leading symbol are honoured', () {
      final p = presentation(const {
        'currencies': {
          'default': 'USD',
          'supported': [
            {'code': 'USD', 'symbol': r'$', 'decimals': 2},
          ],
        },
      });
      expect(p.format(1234.5), r'$1,234.50');
    });

    test('no currency in the document means no merchant formatting', () {
      final p = presentation(const {});
      expect(p.currency, isNull);
      expect(p.format(12), isNull,
          reason: 'the caller keeps the shop configuration it already uses');
    });
  });

  group('contact and social', () {
    test('only the channels the merchant filled in are offered', () {
      final p = presentation(const {
        'contact': {'email': 'hello@acme.example', 'phone': '+10000000000'},
      });
      expect(p.contacts.map((c) => c.kind),
          [MerchantContactKind.email, MerchantContactKind.phone]);
      expect(p.contacts.first.value, 'hello@acme.example');
      expect(p.contacts.first.uri.toString(), 'mailto:hello@acme.example');
      expect(p.contacts.last.uri.toString(), 'tel:+10000000000');
    });

    test('whitespace is not a contact channel', () {
      final p = presentation(const {
        'contact': {'email': '  ', 'address': 'Acme Street 1'},
      });
      expect(p.contacts.map((c) => c.kind), [MerchantContactKind.address]);
    });

    test('a social link must be an absolute https URL', () {
      final p = presentation(const {
        'social_links': {
          'facebook': 'https://facebook.example/acme',
          'instagram': 'http://instagram.example/acme',
          'x': 'javascript:alert(1)',
          'tiktok': 'not a url',
          'youtube': '  ',
        },
      });
      expect(p.socialLinks.map((s) => s.network), ['facebook']);
      expect(p.socialLinks.single.url.scheme, 'https');
    });

    test('the links are ordered by network name, so the UI is stable', () {
      final p = presentation(const {
        'social_links': {
          'youtube': 'https://youtube.example/acme',
          'facebook': 'https://facebook.example/acme',
        },
      });
      expect(p.socialLinks.map((s) => s.network), ['facebook', 'youtube']);
    });
  });

  group('features', () {
    test('a capability the merchant disabled reads as disabled', () {
      final p = presentation(const {
        'features': {'wallet': false},
      });
      expect(p.isEnabled(AppFeature.wallet), isFalse);
      expect(p.isEnabled(AppFeature.loyaltyPoints), isTrue,
          reason: 'everything else stays enabled by default');
    });

    test('without a document every feature stays enabled', () {
      final p = MerchantPresentation(
          config: MerchantRuntimeConfig.fallback(build), build: build);
      for (final feature in AppFeature.values) {
        expect(p.isEnabled(feature), isTrue, reason: feature.name);
      }
    });
  });

  group('two merchants', () {
    test('nothing of merchant A appears in merchant B', () {
      final a = presentation(const {
        'contact': {'email': 'hello@acme.example'},
        'social_links': {'facebook': 'https://facebook.example/acme'},
      });
      final b = MerchantPresentation(
          config: MerchantRuntimeConfig.fromJson(const <String, Object?>{
            'schema_version': 1,
            'store': {'key': 'zephyr-mart', 'display_name': 'Zephyr Mart'},
            'api': {'base_url': 'https://api.zephyr.example'},
            'contact': {'phone': '+20000000000'},
          }, source: MerchantConfigOrigin.bundled),
          build: build);
      expect(b.name, 'Zephyr Mart');
      expect(b.contacts.map((c) => c.value),
          isNot(contains('hello@acme.example')));
      expect(b.socialLinks, isEmpty);
      expect(a.name, 'Acme Shop', reason: 'A is unchanged by B existing');
    });
  });
}
