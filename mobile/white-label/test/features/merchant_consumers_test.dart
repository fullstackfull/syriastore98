import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/feature_capabilities.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/core/config/merchant_scope.dart';
import 'package:syriapharmacy/features/more/widgets/merchant_contact_sheet.dart';
import 'package:syriapharmacy/features/more/widgets/more_entry_rules.dart';
import 'package:syriapharmacy/helper/price_converter.dart';

/// The merchant's configuration must reach the screens, not only the config
/// object (P3-1): a price without a shop configuration, the contact and social
/// rows, and a feature the merchant switched off.
void main() {
  final build = AppBuildConfig.current;

  MerchantPresentation merchant(Map<String, Object?> extra) =>
      MerchantPresentation(
        config: MerchantRuntimeConfig.fromJson(<String, Object?>{
          'schema_version': 1,
          'store': const <String, Object?>{
            'key': 'acme-shop',
            'display_name': 'Acme Shop',
          },
          'api': const <String, Object?>{
            'base_url': 'https://api.acme.example',
          },
          ...extra,
        }, source: MerchantConfigOrigin.bundled),
        build: build,
      );

  tearDown(MerchantScope.reset);

  group('prices before the shop configuration has loaded', () {
    test("the merchant's own currency is used instead of a bare number", () {
      MerchantScope.install(merchant(const {
        'currencies': {
          'default': 'SYP',
          'supported': [
            {
              'code': 'SYP',
              'symbol': 'ل.س',
              'decimals': 0,
              'position': 'after',
            },
          ],
        },
      }));
      expect(PriceConverter.merchantFallbackPrice(1234.5), '1,235 ل.س');
      expect(PriceConverter.merchantFallbackPrice(null), isNull);
    });

    test('without a configured currency the old bare number is kept', () {
      MerchantScope.install(merchant(const {}));
      expect(PriceConverter.merchantFallbackPrice(1234.5), isNull);
    });
  });

  group('the contact sheet', () {
    Future<void> pump(WidgetTester tester) => tester.pumpWidget(MaterialApp(
          home: Scaffold(
              body: MerchantContactSheet(presentation: MerchantScope.current)),
        ));

    testWidgets('shows only the channels the merchant filled in',
        (tester) async {
      MerchantScope.install(merchant(const {
        'contact': {'email': 'hello@acme.example', 'address': 'Acme Street 1'},
        'social_links': {
          'facebook': 'https://facebook.example/acme',
          'x': 'not a url',
        },
      }));
      await pump(tester);
      expect(find.text('hello@acme.example'), findsOneWidget);
      expect(find.text('Acme Street 1'), findsOneWidget);
      expect(
          find.textContaining('facebook', findRichText: true), findsOneWidget);
      expect(find.textContaining('not a url'), findsNothing);
    });

    testWidgets('a merchant with nothing configured shows nothing at all',
        (tester) async {
      MerchantScope.install(merchant(const {}));
      await pump(tester);
      expect(find.byType(ListTile), findsNothing);
      expect(find.byType(SizedBox), findsWidgets);
    });

    testWidgets("merchant B's sheet holds nothing of merchant A",
        (tester) async {
      MerchantScope.install(merchant(const {
        'contact': {'email': 'hello@acme.example'},
      }));
      await pump(tester);
      expect(find.text('hello@acme.example'), findsOneWidget);

      MerchantScope.install(MerchantPresentation(
        config: MerchantRuntimeConfig.fromJson(const <String, Object?>{
          'schema_version': 1,
          'store': {'key': 'zephyr-mart', 'display_name': 'Zephyr Mart'},
          'api': {'base_url': 'https://api.zephyr.example'},
          'contact': {'phone': '+20000000000'},
        }, source: MerchantConfigOrigin.bundled),
        build: build,
      ));
      await pump(tester);
      expect(find.text('hello@acme.example'), findsNothing);
      expect(find.text('+20000000000'), findsOneWidget);
    });
  });

  group('a feature the merchant switched off', () {
    test('reads as disabled without the implementation being removed', () {
      MerchantScope.install(merchant(const {
        'features': {'wallet': false},
      }));
      expect(MerchantScope.current.isEnabled(AppFeature.wallet), isFalse);
      expect(MerchantScope.current.isEnabled(AppFeature.loyaltyPoints), isTrue);
      // The screen and the route still exist: a capability hides an entry, it
      // never deletes a feature (feature-preservation rule).
      expect(
          MerchantScope.current.config.features.disabled, {AppFeature.wallet});
    });
  });

  group('the entries the "more" screen offers', () {
    test('an entry needs the shop flag AND the merchant capability', () {
      MerchantScope.install(merchant(const {
        'features': {'wallet': false},
      }));
      // The shop has the wallet on, the merchant did not buy it.
      expect(
          MoreEntryRules.showsWallet(guest: false, walletStatus: 1), isFalse);
      // The merchant has loyalty points, the shop has them on.
      expect(
          MoreEntryRules.showsLoyaltyPoints(
              guest: false, loyaltyPointStatus: 1),
          isTrue);
      // A guest, or a shop flag that is off, still hides the entry.
      expect(
          MoreEntryRules.showsLoyaltyPoints(guest: true, loyaltyPointStatus: 1),
          isFalse);
      expect(
          MoreEntryRules.showsLoyaltyPoints(
              guest: false, loyaltyPointStatus: 0),
          isFalse);
      expect(
          MoreEntryRules.showsLoyaltyPoints(
              guest: false, loyaltyPointStatus: null),
          isFalse);
    });

    test('without a merchant document the shop flags alone decide', () {
      expect(MoreEntryRules.showsWallet(guest: false, walletStatus: 1), isTrue);
      expect(MoreEntryRules.showsReferral(refEarningStatus: '1'), isTrue);
      expect(MoreEntryRules.showsReferral(refEarningStatus: '0'), isFalse);
    });
  });
}
