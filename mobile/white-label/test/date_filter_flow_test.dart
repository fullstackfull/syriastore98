import 'package:flutter/foundation.dart' show SynchronousFuture;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/features/loyaltyPoint/controllers/loyalty_point_controller.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/services/loyalty_point_service_interface.dart';
import 'package:syriapharmacy/features/loyaltyPoint/widget/loyalty_filter_bottom_sheet_widget.dart';
import 'package:syriapharmacy/features/wallet/controllers/wallet_controller.dart';
import 'package:syriapharmacy/features/wallet/domain/services/wallet_service_interface.dart';
import 'package:syriapharmacy/features/wallet/widgets/wallet_filter_bottom_sheet_widget.dart';
import 'package:syriapharmacy/localization/app_localization.dart';
import 'package:syriapharmacy/theme/controllers/theme_controller.dart';

/// Returns every key as its own text and reads no asset, so the tests are
/// synchronous and independent of the language files.
class _KeyLocalization extends AppLocalization {
  _KeyLocalization() : super(const Locale('en'));

  @override
  Future<void> load() async {}

  @override
  String? translate(String? key) => key;
}

class _KeyLocalizationDelegate extends LocalizationsDelegate<AppLocalization> {
  const _KeyLocalizationDelegate();

  @override
  bool isSupported(Locale locale) => true;

  @override
  Future<AppLocalization> load(Locale locale) =>
      SynchronousFuture<AppLocalization>(_KeyLocalization());

  @override
  bool shouldReload(covariant LocalizationsDelegate<AppLocalization> old) =>
      false;
}

class _Wallet implements WalletServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

class _Loyalty implements LoyaltyPointServiceInterface {
  @override
  dynamic noSuchMethod(Invocation i) => null;
}

Future<Widget> _host(Widget sheet, List<ChangeNotifierProvider> extra) async {
  SharedPreferences.setMockInitialValues({});
  final prefs = await SharedPreferences.getInstance();
  return MultiProvider(
    providers: [
      ChangeNotifierProvider(
          create: (_) => ThemeController(sharedPreferences: prefs)),
      ...extra,
    ],
    child: MaterialApp(
      localizationsDelegates: [
        const _KeyLocalizationDelegate(),
        ...GlobalMaterialLocalizations.delegates,
      ],
      supportedLocales: const [Locale('en')],
      home: Scaffold(
          body: Align(alignment: Alignment.bottomCenter, child: sheet)),
    ),
  );
}

Future<void> _settle(WidgetTester tester, Finder sheet) async {
  await _frames(tester);
  expect(sheet, findsOneWidget, reason: 'the filter sheet never built');
}

/// Fixed pumps, never pumpAndSettle: the sheet carries infinite animations.
Future<void> _frames(WidgetTester tester) async {
  for (var i = 0; i < 6; i++) {
    await tester.pump(const Duration(milliseconds: 150));
  }
}

Future<void> _pickRange(WidgetTester tester) async {
  // The tappable date-range row shows the two empty placeholders.
  await tester.tap(find.text('dd-mm-yyyy').first);
  await _frames(tester);
  expect(find.byType(DateRangePickerDialog), findsOneWidget,
      reason: 'the SDK range picker opens');
  await tester.tap(find
      .descendant(
          of: find.byType(DateRangePickerDialog), matching: find.text('10'))
      .first);
  await tester.pump();
  await tester.tap(find
      .descendant(
          of: find.byType(DateRangePickerDialog), matching: find.text('15'))
      .first);
  await tester.pump();
  await tester.tap(find.text('Save'));
  await _frames(tester);
}

/// The SDK calendar opens on the current month. The clock is read before and
/// after the picking, so a month that changes while the test runs (midnight on
/// the last day) cannot fail it: either month is right, but both ends must be
/// in the same one.
void _expectPickedRange(
    DateTime? start, DateTime? end, DateTime before, DateTime after) {
  final months = {
    DateTime(before.year, before.month),
    DateTime(after.year, after.month),
  };
  expect(start, isNotNull);
  expect(months, contains(DateTime(start!.year, start.month)));
  expect(start.day, 10);
  expect(end, DateTime(start.year, start.month, 15));
}

void main() {
  testWidgets('wallet filter: choosing a date range reaches the controller',
      (tester) async {
    tester.view.physicalSize = const Size(800, 1600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final wallet = WalletController(walletServiceInterface: _Wallet());
    await tester.pumpWidget(await _host(
      const WalletFilterBottomSheetWidget(),
      [ChangeNotifierProvider<WalletController>.value(value: wallet)],
    ));
    await _settle(tester, find.byType(WalletFilterBottomSheetWidget));

    final before = DateTime.now();
    await _pickRange(tester);

    _expectPickedRange(
        wallet.startDate, wallet.endDate, before, DateTime.now());
  });

  testWidgets('loyalty filter: choosing a date range reaches the controller',
      (tester) async {
    tester.view.physicalSize = const Size(800, 1600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final loyalty =
        LoyaltyPointController(loyaltyPointServiceInterface: _Loyalty());
    await tester.pumpWidget(await _host(
      const LoyaltyFilterBottomSheetWidget(),
      [ChangeNotifierProvider<LoyaltyPointController>.value(value: loyalty)],
    ));
    await _settle(tester, find.byType(LoyaltyFilterBottomSheetWidget));

    final before = DateTime.now();
    await _pickRange(tester);

    _expectPickedRange(
        loyalty.startDate, loyalty.endDate, before, DateTime.now());
  });
}
