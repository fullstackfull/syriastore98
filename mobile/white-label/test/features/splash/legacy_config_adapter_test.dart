import 'package:flutter/painting.dart' show Color;
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/white_label.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/features/splash/domain/services/legacy_config_adapter.dart';

/// CFG-3: the legacy `GET /api/v1/config` payload (ConfigModel) read as a
/// MerchantRuntimeConfig. A read-through view: nothing in the app consumes it
/// yet, the legacy model stays the source of truth, and a merchant-published
/// configuration always wins over the legacy shop's.
void main() {
  final fallback = MerchantRuntimeConfig.fallback(AppBuildConfig.current);

  MerchantRuntimeConfig published() => MerchantRuntimeConfig.fromJson({
        'schema_version': 1,
        'store': {'key': 'st_acme', 'display_name': 'Acme Shop'},
        'api': {'base_url': 'https://shop.acme-store.test'},
        'locales': {
          'default': 'ar',
          'supported': [
            {'code': 'ar', 'name': 'Arabic'}
          ]
        },
        'contact': {'email': 'hello@acme-store.test'},
      }, source: MerchantConfigOrigin.remote);

  ConfigModel legacy({
    String? companyName = 'Legacy Pharmacy',
    String? companyPhone = '+963 11 000 0000',
    String? companyEmail = 'info@legacy.test',
    List<CurrencyList>? currencies,
    int? defaultCurrencyId = 2,
    String? position = 'right',
    int? decimals = 2,
    String? primary = '#1455AC',
    String? secondary = '#FF8800',
  }) =>
      ConfigModel(
        companyName: companyName,
        companyPhone: companyPhone,
        companyEmail: companyEmail,
        currencyList: currencies ??
            [
              CurrencyList(
                  id: 1,
                  code: 'USD',
                  symbol: r'$',
                  name: 'US Dollar',
                  status: true),
              CurrencyList(
                  id: 2,
                  code: 'syp',
                  symbol: 'ل.س',
                  name: 'Syrian Pound',
                  status: true),
              CurrencyList(
                  id: 3, code: 'EUR', symbol: '€', name: 'Euro', status: false),
            ],
        systemDefaultCurrency: defaultCurrencyId,
        currencySymbolPosition: position,
        decimalPointSettings: decimals,
        primaryColorCode: primary,
        secondaryColorCode: secondary,
      );

  group('nothing to read', () {
    test('no legacy configuration returns the base itself', () {
      expect(
          identical(
              mergeLegacyShopConfig(fallback, null, isIos: false), fallback),
          isTrue);
    });

    test('an empty legacy model changes nothing and keeps every feature on',
        () {
      final merged =
          mergeLegacyShopConfig(fallback, ConfigModel(), isIos: false);
      expect(identical(merged, fallback), isTrue);
      expect(merged.features.disabled, isEmpty);
    });
  });

  group('the build fallback is completed from the legacy shop', () {
    final merged = mergeLegacyShopConfig(fallback, legacy(), isIos: false);

    test('store name and contact', () {
      expect(merged.displayName, 'Legacy Pharmacy');
      expect(merged.contact.phone, '+963 11 000 0000');
      expect(merged.contact.email, 'info@legacy.test');
    });

    test(
        'currencies: active ones only, codes upper-cased, position and decimals',
        () {
      expect(merged.currencies.map((c) => c.code), ['USD', 'SYP']);
      final syp = merged.currencies.last;
      expect(syp.symbol, 'ل.س');
      expect(syp.symbolAfter, isTrue);
      expect(syp.decimals, 2);
      expect(merged.defaultCurrency, 'SYP');
    });

    test('brand colours', () {
      expect(merged.branding.primaryColor, const Color(0xFF1455AC));
      expect(merged.branding.secondaryColor, const Color(0xFFFF8800));
    });

    test('identity that is not legacy-owned is untouched', () {
      expect(merged.storeKey, fallback.storeKey);
      expect(merged.apiBaseUrl, fallback.apiBaseUrl);
      expect(merged.languages.map((l) => l.code),
          fallback.languages.map((l) => l.code));
      expect(merged.source, MerchantConfigOrigin.buildFallback);
    });

    test('introduces no new validation issue, and removes currencies_missing',
        () {
      // A plain build has no STORE_KEY, so the fallback itself reports
      // store_key_missing; the adapter must neither add to nor hide issues.
      final before = fallback.validate().map((i) => i.code).toSet();
      final after = merged.validate().map((i) => i.code).toSet();
      expect(after.difference(before), isEmpty);
      expect(before, contains('currencies_missing'));
      expect(after, isNot(contains('currencies_missing')));
    });

    test('the inputs are not modified', () {
      expect(fallback.currencies, isEmpty);
      expect(fallback.displayName, AppBuildConfig.current.appName);
    });
  });

  group('legacy quirks are not copied', () {
    test('the string "null" (company_phone.toString()) is no phone number', () {
      final m = mergeLegacyShopConfig(
          fallback, legacy(companyPhone: 'null', companyEmail: '  '),
          isIos: false);
      expect(m.contact.phone, isNull);
      expect(m.contact.email, isNull);
    });

    test('a blank store name does not blank the display name', () {
      final m = mergeLegacyShopConfig(fallback, legacy(companyName: ' '),
          isIos: false);
      expect(m.displayName, fallback.displayName);
    });

    test(
        'a default currency that is inactive or unknown is dropped, not dangling',
        () {
      for (final id in [3, 99, null]) {
        final m = mergeLegacyShopConfig(fallback, legacy(defaultCurrencyId: id),
            isIos: false);
        expect(m.defaultCurrency, isNull, reason: 'id=$id');
        expect(m.validate().map((i) => i.code),
            isNot(contains('default_currency_unsupported')),
            reason: 'id=$id');
      }
    });

    test(
        'currencies without a code are skipped; a missing symbol falls back to the code',
        () {
      final m = mergeLegacyShopConfig(
          fallback,
          legacy(currencies: [
            CurrencyList(id: 1, code: ' ', symbol: 'x'),
            CurrencyList(id: 2, code: 'SYP'),
          ]),
          isIos: false);
      expect(m.currencies.map((c) => c.code), ['SYP']);
      expect(m.currencies.single.symbol, 'SYP');
    });

    test('decimals are kept inside a sane range', () {
      for (final entry in {-3: 0, 0: 0, 9: 6}.entries) {
        final m = mergeLegacyShopConfig(fallback, legacy(decimals: entry.key),
            isIos: false);
        expect(m.currencies.first.decimals, entry.value,
            reason: '${entry.key}');
      }
    });

    test('an unparsable colour is ignored', () {
      final m = mergeLegacyShopConfig(
          fallback, legacy(primary: 'blue', secondary: '#12'),
          isIos: false);
      expect(m.branding.primaryColor, isNull);
      expect(m.branding.secondaryColor, isNull);
    });
  });

  group('a merchant-published configuration always wins', () {
    final base = published();
    final merged = mergeLegacyShopConfig(base, legacy(), isIos: false);

    test('published values are kept', () {
      expect(merged.displayName, 'Acme Shop');
      expect(merged.contact.email, 'hello@acme-store.test');
      expect(merged.source, MerchantConfigOrigin.remote);
    });

    test('gaps are filled from the legacy shop', () {
      expect(merged.contact.phone, '+963 11 000 0000');
      expect(merged.currencies.map((c) => c.code), ['USD', 'SYP']);
      expect(merged.branding.primaryColor, const Color(0xFF1455AC));
    });

    test('a published phone number is not replaced either', () {
      final withPhone = MerchantRuntimeConfig.fromJson({
        'schema_version': 1,
        'store': {'key': 'st_acme', 'display_name': 'Acme Shop'},
        'api': {'base_url': 'https://shop.acme-store.test'},
        'contact': {'phone': '+1 555 0100', 'whatsapp': '+1 555 0101'},
      }, source: MerchantConfigOrigin.bundled);
      final m = mergeLegacyShopConfig(withPhone, legacy(), isIos: false);
      expect(m.contact.phone, '+1 555 0100');
      expect(m.contact.whatsapp, '+1 555 0101'); // untouched part is preserved
      expect(m.contact.email, 'info@legacy.test'); // the gap is filled
    });

    test('currencies the merchant published are not replaced', () {
      final withCurrencies = MerchantRuntimeConfig.fromJson({
        'schema_version': 1,
        'store': {'key': 'st_acme', 'display_name': 'Acme Shop'},
        'api': {'base_url': 'https://shop.acme-store.test'},
        'currencies': {
          'default': 'EUR',
          'supported': [
            {'code': 'EUR', 'symbol': '€'}
          ]
        },
      }, source: MerchantConfigOrigin.cached);
      final m = mergeLegacyShopConfig(withCurrencies, legacy(), isIos: false);
      expect(m.currencies.map((c) => c.code), ['EUR']);
      expect(m.defaultCurrency, 'EUR');
    });

    test('capabilities stay the merchant\'s, whatever the legacy shop says',
        () {
      final off = ConfigModel(walletStatus: 0, loyaltyPointStatus: 0);
      final m = mergeLegacyShopConfig(base, off, isIos: false);
      expect(m.features.disabled, isEmpty);
      expect(m.features.source, CapabilitySource.merchantConfig);
    });
  });

  group('capabilities read from the legacy flags', () {
    FeatureCapabilities caps(ConfigModel c) =>
        mergeLegacyShopConfig(fallback, c, isIos: false).features;

    test('a decision is recorded with the legacy provenance', () {
      final c = caps(ConfigModel(walletStatus: 1));
      expect(c.source, CapabilitySource.legacyShopConfig);
      expect(c.disabled, isEmpty);
    });

    final table = <String, (ConfigModel, Set<AppFeature>)>{
      'wallet_status 0': (
        ConfigModel(walletStatus: 0),
        {AppFeature.wallet, AppFeature.walletPayment}
      ),
      'loyalty_point_status 0': (
        ConfigModel(loyaltyPointStatus: 0),
        {AppFeature.loyaltyPoints}
      ),
      'ref_earning_status "0"': (
        ConfigModel(refEarningStatus: '0'),
        {AppFeature.referral}
      ),
      'guest_checkout 0': (
        ConfigModel(guestCheckOut: 0),
        {AppFeature.guestCheckout}
      ),
      'map_api_status 0': (ConfigModel(mapApiStatus: 0), {AppFeature.maps}),
      'brand_setting "0"': (
        ConfigModel(brandSetting: '0'),
        {AppFeature.brands}
      ),
      'digital_product_setting "0"': (
        ConfigModel(digitalProductSetting: '0'),
        {AppFeature.digitalProducts}
      ),
      'cash_on_delivery false': (
        ConfigModel(cashOnDelivery: false),
        {AppFeature.cashOnDelivery}
      ),
      'digital_payment false': (
        ConfigModel(digitalPayment: false),
        {AppFeature.digitalPayment}
      ),
      'business_mode "single"': (
        ConfigModel(businessMode: 'single'),
        {AppFeature.multiVendor}
      ),
    };
    table.forEach((name, entry) {
      test('$name disables exactly what it gates', () {
        expect(caps(entry.$1).disabled, entry.$2);
      });
    });

    test('the enabled values leave everything on', () {
      final c = caps(ConfigModel(
          walletStatus: 1,
          loyaltyPointStatus: 1,
          refEarningStatus: '1',
          guestCheckOut: 1,
          mapApiStatus: 1,
          brandSetting: '1',
          digitalProductSetting: '1',
          cashOnDelivery: true,
          digitalPayment: true,
          businessMode: 'multi'));
      expect(c.disabled, isEmpty);
      expect(c.source, CapabilitySource.legacyShopConfig);
    });

    test('absent or unrecognised values are no decision (never a silent off)',
        () {
      final c = caps(ConfigModel(
          refEarningStatus: 'null', // the legacy `.toString()` of a missing key
          brandSetting: 'maybe',
          walletStatus: 7));
      expect(c.disabled, isEmpty);
    });
  });

  group('keys the shop did not send (read through ConfigModel.fromJson)', () {
    // fromJson fills a missing guest_checkout with 0 and a missing
    // decimal_point_settings with 1 for the legacy screens; the adapter must
    // not read those fill-ins as the shop's decisions.
    Map<String, dynamic> payload([Map<String, dynamic>? extra]) => {
          'company_name': 'Shop',
          'unit': [],
          'wallet_status': 1,
          'currency_list': [
            {
              'id': 1,
              'code': 'USD',
              'symbol': '\$',
              'name': 'US',
              'status': true
            }
          ],
          ...?extra,
        };

    test('a missing guest_checkout leaves guest checkout on', () {
      final m = mergeLegacyShopConfig(fallback, ConfigModel.fromJson(payload()),
          isIos: false);
      expect(m.features.isEnabled(AppFeature.guestCheckout), isTrue);
    });

    test('a sent guest_checkout is honoured, 0 and 1', () {
      final off = mergeLegacyShopConfig(
          fallback, ConfigModel.fromJson(payload({'guest_checkout': 0})),
          isIos: false);
      expect(off.features.isEnabled(AppFeature.guestCheckout), isFalse);
      final on = mergeLegacyShopConfig(
          fallback, ConfigModel.fromJson(payload({'guest_checkout': '1'})),
          isIos: false);
      expect(on.features.isEnabled(AppFeature.guestCheckout), isTrue);
    });

    test('a payload that decides nothing leaves the capability source alone',
        () {
      final m = mergeLegacyShopConfig(
          fallback, ConfigModel.fromJson({'company_name': 'Shop', 'unit': []}),
          isIos: false);
      expect(m.features.source, isNot(CapabilitySource.legacyShopConfig));
    });

    test('missing decimal_point_settings keeps the config default of 2', () {
      final m = mergeLegacyShopConfig(fallback, ConfigModel.fromJson(payload()),
          isIos: false);
      expect(m.currencies.single.decimals, 2);
      final sent = mergeLegacyShopConfig(fallback,
          ConfigModel.fromJson(payload({'decimal_point_settings': 3})),
          isIos: false);
      expect(sent.currencies.single.decimals, 3);
    });

    test('the legacy screens still see the old fill-in values', () {
      final c = ConfigModel.fromJson(payload());
      expect(c.guestCheckOut, 0);
      expect(c.decimalPointSettings, 1);
    });
  });

  group('forced update (per platform, honouring the shop\'s switch)', () {
    ConfigModel withControl({ForAndroid? android, ForAndroid? ios}) =>
        ConfigModel(
            userAppVersionControl:
                UserAppVersionControl(forAndroid: android, forIos: ios));

    test('an enforced minimum becomes the minimum app version', () {
      final m = mergeLegacyShopConfig(fallback,
          withControl(android: ForAndroid(status: 1, version: '2.2.0')),
          isIos: false);
      expect(m.minAppVersion.toString(), '2.2.0');
      expect(m.features.isEnabled(AppFeature.forcedUpdate), isTrue);
    });

    test('the platform decides which entry is read', () {
      final c = withControl(
          android: ForAndroid(status: 1, version: '2.2.0'),
          ios: ForAndroid(status: 1, version: '3.0.0'));
      expect(
          mergeLegacyShopConfig(fallback, c, isIos: true)
              .minAppVersion
              .toString(),
          '3.0.0');
      expect(
          mergeLegacyShopConfig(fallback, c, isIos: false)
              .minAppVersion
              .toString(),
          '2.2.0');
    });

    test('a switched-off update sets no minimum and turns the capability off',
        () {
      final m = mergeLegacyShopConfig(fallback,
          withControl(android: ForAndroid(status: 0, version: '9.9.9')),
          isIos: false);
      expect(m.minAppVersion, isNull);
      expect(m.features.isDisabled(AppFeature.forcedUpdate), isTrue);
    });

    test('an unparsable or empty version sets no minimum', () {
      for (final v in ['', 'latest', null]) {
        final m = mergeLegacyShopConfig(
            fallback, withControl(android: ForAndroid(status: 1, version: v)),
            isIos: false);
        expect(m.minAppVersion, isNull, reason: '$v');
      }
    });

    test('a missing platform entry is no decision', () {
      final m = mergeLegacyShopConfig(
          fallback, withControl(ios: ForAndroid(status: 1, version: '3.0.0')),
          isIos: false);
      expect(m.minAppVersion, isNull);
      expect(m.features.isEnabled(AppFeature.forcedUpdate), isTrue);
    });

    test('a published minimum is not replaced', () {
      final base = MerchantRuntimeConfig.fromJson({
        'schema_version': 1,
        'store': {'key': 'k', 'display_name': 'n'},
        'api': {'base_url': 'https://x.test', 'min_app_version': '2.5.0'},
      }, source: MerchantConfigOrigin.bundled);
      final m = mergeLegacyShopConfig(
          base, withControl(android: ForAndroid(status: 1, version: '9.0.0')),
          isIos: false);
      expect(m.minAppVersion.toString(), '2.5.0');
    });
  });
}
