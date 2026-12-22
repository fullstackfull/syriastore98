import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/merchant_palette.dart';
import 'package:syriapharmacy/theme/custom_theme_colors.dart';
import 'package:syriapharmacy/theme/dark_theme.dart';
import 'package:syriapharmacy/theme/light_theme.dart';

/// The same widgets, built twice from the same template, must come out in two
/// different merchants' colours — and the pixels, not only the ThemeData, must
/// show it (P3-2).
void main() {
  const acmeTeal = Color(0xFF00897B);
  const zephyrOrange = Color(0xFFE2601A);

  setUp(BrandColors.resetToTemplate);
  tearDown(BrandColors.resetToTemplate);

  /// A page with the chrome a shopper sees: an app bar, a filled button, a
  /// card, a divider and a price in the brand colour.
  Widget page() => Builder(
        builder: (context) => Scaffold(
          appBar: AppBar(
            backgroundColor: Theme.of(context).colorScheme.primary,
            title: const Text('Shop'),
          ),
          body: Column(
            children: [
              Container(
                key: const Key('header'),
                decoration: BoxDecoration(gradient: BrandGradients.primary),
                height: 40,
              ),
              Card(
                key: const Key('card'),
                child: Column(
                  children: [
                    Text('Vitamin C',
                        key: const Key('title'),
                        style: TextStyle(color: BrandColors.ink)),
                    Text('12.50',
                        key: const Key('price'),
                        style: TextStyle(color: BrandColors.primary)),
                    Divider(
                        key: const Key('rule'), color: BrandColors.hairline),
                    ElevatedButton(
                      key: const Key('cta'),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: BrandColors.primary,
                        foregroundColor: BrandColors.onPrimary,
                      ),
                      onPressed: () {},
                      child: const Text('Add'),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      );

  /// The colours the page actually renders with.
  Map<String, Object?> rendered(WidgetTester tester) {
    final header = tester.widget<Container>(find.byKey(const Key('header')));
    final gradient = (header.decoration! as BoxDecoration).gradient!;
    final cta = tester.widget<ElevatedButton>(find.byKey(const Key('cta')));
    final style = cta.style!;
    const states = <WidgetState>{};
    return <String, Object?>{
      'appBar': tester.widget<AppBar>(find.byType(AppBar)).backgroundColor,
      'gradient': (gradient as LinearGradient).colors.toString(),
      'title': tester.widget<Text>(find.byKey(const Key('title'))).style!.color,
      'price': tester.widget<Text>(find.byKey(const Key('price'))).style!.color,
      'rule': tester.widget<Divider>(find.byKey(const Key('rule'))).color,
      'ctaFill': style.backgroundColor!.resolve(states),
      'ctaLabel': style.foregroundColor!.resolve(states),
      'scaffold': tester
          .widget<Material>(find
              .descendant(
                  of: find.byType(Scaffold), matching: find.byType(Material))
              .first)
          .color,
    };
  }

  Future<Map<String, Object?>> build(
      WidgetTester tester, MerchantPalette palette,
      {bool night = false}) async {
    BrandColors.apply(palette);
    await tester.pumpWidget(MaterialApp(
      theme: night ? dark() : light(),
      home: page(),
    ));
    // MaterialApp animates between themes, so a single frame would still hold
    // the previous merchant's interpolated colours.
    await tester.pumpAndSettle();
    return rendered(tester);
  }

  testWidgets('the same page renders in each merchant\'s own colours',
      (tester) async {
    final acme =
        await build(tester, MerchantPalette.fromColors(primary: acmeTeal));
    final zephyr =
        await build(tester, MerchantPalette.fromColors(primary: zephyrOrange));

    expect(acme['appBar'], acmeTeal);
    expect(zephyr['appBar'], zephyrOrange);
    expect(acme['price'], acmeTeal);
    expect(zephyr['price'], zephyrOrange);
    expect(acme['ctaFill'], acmeTeal);
    expect(zephyr['ctaFill'], zephyrOrange);

    // Nothing that carries identity may be equal between the two.
    for (final key in <String>[
      'appBar',
      'gradient',
      'title',
      'price',
      'rule'
    ]) {
      expect(acme[key], isNot(zephyr[key]), reason: key);
    }
  });

  testWidgets('switching back shows no colour of the other merchant',
      (tester) async {
    final first =
        await build(tester, MerchantPalette.fromColors(primary: acmeTeal));
    await build(tester, MerchantPalette.fromColors(primary: zephyrOrange));
    final again =
        await build(tester, MerchantPalette.fromColors(primary: acmeTeal));
    expect(again, first, reason: 'the palette is a pure function of the input');
  });

  testWidgets('a build without a merchant renders the template colours',
      (tester) async {
    await tester.pumpWidget(MaterialApp(theme: light(), home: page()));
    await tester.pumpAndSettle();
    final values = rendered(tester);
    expect(values['appBar'], MerchantPalette.template.primary);
    // The colours the former brand used must not appear anywhere (OI-057).
    const retired = <Color>[
      Color(0xFF7B3FE4),
      Color(0xFF26ABF2),
      Color(0xFFBF23CD),
    ];
    for (final colour in retired) {
      expect(values.values.map((v) => v.toString()).join(' '),
          isNot(contains(colour.toString())));
    }
  });

  testWidgets('the night theme renders the merchant hue, still readable',
      (tester) async {
    final acme = await build(
        tester, MerchantPalette.fromColors(primary: acmeTeal),
        night: true);
    final zephyr = await build(
        tester, MerchantPalette.fromColors(primary: zephyrOrange),
        night: true);
    expect(acme['scaffold'], isNot(zephyr['scaffold']));
    for (final values in <Map<String, Object?>>[acme, zephyr]) {
      final scaffold = values['scaffold']! as Color;
      expect(
          MerchantPalette.contrastRatio(values['ctaFill']! as Color, scaffold),
          greaterThanOrEqualTo(1.5),
          reason: 'the call to action stands out from the night surface');
    }
  });
}
