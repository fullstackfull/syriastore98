import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/config/merchant_presentation.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';
import 'package:syriapharmacy/core/config/merchant_scope.dart';

/// The screens read the merchant from [MerchantScope]; a build that has no
/// merchant document must behave exactly as before (P3-1).
void main() {
  final build = AppBuildConfig.current;

  MerchantPresentation merchant(String name,
          {Map<String, String> localized = const {}}) =>
      MerchantPresentation(
        config: MerchantRuntimeConfig.fromJson(<String, Object?>{
          'schema_version': 1,
          'store': <String, Object?>{
            'key': 'shop',
            'display_name': name,
            'display_names': localized,
          },
          'api': const <String, Object?>{
            'base_url': 'https://api.shop.example'
          },
        }, source: MerchantConfigOrigin.bundled),
        build: build,
      );

  tearDown(MerchantScope.reset);

  test('without an installed merchant the build-time name is used', () {
    expect(MerchantScope.current.name, build.appName);
  });

  test('install replaces it; reset puts the template back', () {
    MerchantScope.install(merchant('Acme Shop'));
    expect(MerchantScope.current.name, 'Acme Shop');
    MerchantScope.install(merchant('Zephyr Mart'));
    expect(MerchantScope.current.name, 'Zephyr Mart');
    MerchantScope.reset();
    expect(MerchantScope.current.name, build.appName);
  });

  testWidgets('nameIn follows the language the tree is showing',
      (tester) async {
    MerchantScope.install(merchant('Acme Shop',
        localized: const {'ar': 'متجر أكمي', 'en': 'Acme Shop'}));
    final seen = <String>[];
    for (final locale in const [Locale('ar'), Locale('en'), Locale('es')]) {
      await tester.pumpWidget(MaterialApp(
        locale: locale,
        // `delegates` (plural) covers Cupertino too, so no locale warning is
        // raised for Arabic or Spanish.
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        supportedLocales: const [Locale('ar'), Locale('en'), Locale('es')],
        home:
            Builder(builder: (context) => Text(MerchantScope.nameIn(context))),
      ));
      await tester.pumpAndSettle();
      seen.add(tester.widget<Text>(find.byType(Text)).data!);
    }
    expect(seen, ['متجر أكمي', 'Acme Shop', 'Acme Shop']);
  });

  testWidgets('outside a Localizations scope the display name is used',
      (tester) async {
    MerchantScope.install(merchant('Acme Shop', localized: const {'ar': 'x'}));
    await tester.pumpWidget(Directionality(
      textDirection: TextDirection.ltr,
      child: Builder(builder: (context) => Text(MerchantScope.nameIn(context))),
    ));
    expect(tester.widget<Text>(find.byType(Text)).data, 'Acme Shop');
  });
}
