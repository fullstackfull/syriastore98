import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart' show SynchronousFuture;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/features/more/domain/vendor_portal.dart';
import 'package:syriapharmacy/features/more/screens/become_merchant_screen.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/localization/app_localization.dart';

/// The shipped English strings, read from disk so a test needs no asset I/O.
class _EnglishStrings extends AppLocalization {
  _EnglishStrings() : super(const Locale('en')) {
    final raw = json.decode(File('assets/language/en.json').readAsStringSync())
        as Map<String, dynamic>;
    _values = raw.map((key, value) => MapEntry(key, value.toString()));
  }

  late final Map<String, String> _values;

  @override
  String? translate(String? key) => _values[key];
}

class _EnglishDelegate extends LocalizationsDelegate<AppLocalization> {
  const _EnglishDelegate();

  @override
  bool isSupported(Locale locale) => true;

  @override
  Future<AppLocalization> load(Locale locale) =>
      SynchronousFuture(_EnglishStrings());

  @override
  bool shouldReload(covariant LocalizationsDelegate<AppLocalization> old) =>
      false;
}

class _Splash extends SplashController {
  _Splash(this._config) : super(splashServiceInterface: null);

  final ConfigModel? _config;

  @override
  ConfigModel? get configModel => _config;
}

ConfigModel _storeLinks({String? android, String? ios}) => ConfigModel(
      vendorAppVersionControl: UserAppVersionControl(
        forAndroid: android == null ? null : ForAndroid(link: android),
        forIos: ios == null ? null : ForAndroid(link: ios),
      ),
    );

const _web = 'Vendor Web Dashboard';
const _openDashboard = 'Open Dashboard';
const _android = 'Vendor App (Android)';
const _ios = 'Vendor App (iOS)';
const _none = 'Merchant registration is not available right now.';

/// The registration options follow what is configured: a card whose button
/// cannot open anything is never shown, and a build with nothing configured
/// gets a plain notice (the screen stays in the code base).
void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  Future<void> pumpScreen(
    WidgetTester tester, {
    required VendorPortal portal,
    ConfigModel? config,
  }) async {
    tester.view.physicalSize = const Size(800, 3200);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    await tester.pumpWidget(MaterialApp(
      locale: const Locale('en'),
      supportedLocales: const [Locale('en')],
      localizationsDelegates: const [
        _EnglishDelegate(),
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      home: ChangeNotifierProvider<SplashController>.value(
        value: _Splash(config),
        child: BecomeMerchantScreen(portal: portal),
      ),
    ));
    await tester.pumpAndSettle();
  }

  testWidgets('a registration URL shows the web dashboard card with it',
      (tester) async {
    await pumpScreen(tester,
        portal: const VendorPortal(
            registrationUrl: 'https://vendors.example.test/join'));

    expect(find.text(_web), findsOneWidget);
    expect(find.text('https://vendors.example.test/join'), findsOneWidget);
    expect(find.text(_openDashboard), findsOneWidget);
    expect(find.text(_none), findsNothing);
  });

  testWidgets(
      'only store links configured: no web card with an empty subtitle, '
      'and no "nothing available" notice', (tester) async {
    await pumpScreen(tester,
        portal: VendorPortal.empty,
        config: _storeLinks(
            android: 'https://play.example.test/vendor',
            ios: 'https://apps.example.test/vendor'));

    expect(find.text(_web), findsNothing);
    expect(find.text(_openDashboard), findsNothing);
    expect(find.text(_android), findsOneWidget);
    expect(find.text(_ios), findsOneWidget);
    expect(find.text(_none), findsNothing);
  });

  testWidgets('a whitespace-only registration URL counts as none',
      (tester) async {
    await pumpScreen(tester,
        portal: const VendorPortal(registrationUrl: '   '),
        config: _storeLinks(android: 'https://play.example.test/vendor'));

    expect(find.text(_web), findsNothing);
    expect(find.text(_android), findsOneWidget);
    expect(find.text(_ios), findsNothing);
  });

  // A blank-but-not-empty link (a stray space in the shop configuration) is no
  // link: the notice and a card must never be on screen together.
  testWidgets('whitespace-only Android store link: the notice, no card',
      (tester) async {
    await pumpScreen(tester,
        portal: VendorPortal.empty, config: _storeLinks(android: '   '));

    expect(find.text(_none), findsOneWidget);
    expect(find.text(_android), findsNothing);
    expect(find.text(_ios), findsNothing);
    expect(find.byType(ElevatedButton), findsNothing);
  });

  testWidgets('whitespace-only iOS store link: the notice, no card',
      (tester) async {
    await pumpScreen(tester,
        portal: VendorPortal.empty, config: _storeLinks(ios: ' \t\n '));

    expect(find.text(_none), findsOneWidget);
    expect(find.text(_ios), findsNothing);
    expect(find.byType(ElevatedButton), findsNothing);
  });

  testWidgets('both store links blank: the notice, no card', (tester) async {
    await pumpScreen(tester,
        portal: VendorPortal.empty,
        config: _storeLinks(android: ' ', ios: '  '));

    expect(find.text(_none), findsOneWidget);
    expect(find.text(_android), findsNothing);
    expect(find.text(_ios), findsNothing);
  });

  testWidgets('a valid link beside a blank one: only the valid card, no notice',
      (tester) async {
    await pumpScreen(tester,
        portal: VendorPortal.empty,
        config: _storeLinks(
            android: 'https://play.example.test/vendor', ios: '  '));

    expect(find.text(_android), findsOneWidget);
    expect(find.text(_ios), findsNothing);
    expect(find.text(_none), findsNothing);

    await pumpScreen(tester,
        portal: VendorPortal.empty,
        config: _storeLinks(
            android: '   ', ios: 'https://apps.example.test/vendor'));

    expect(find.text(_android), findsNothing);
    expect(find.text(_ios), findsOneWidget);
    expect(find.text(_none), findsNothing);
  });

  testWidgets('blank store links beside a registration page: the web card only',
      (tester) async {
    await pumpScreen(tester,
        portal: const VendorPortal(
            registrationUrl: 'https://vendors.example.test/join'),
        config: _storeLinks(android: ' ', ios: ' '));

    expect(find.text(_web), findsOneWidget);
    expect(find.text(_android), findsNothing);
    expect(find.text(_ios), findsNothing);
    expect(find.text(_none), findsNothing);
  });

  testWidgets('a store link with stray spaces is shown (and opened) trimmed',
      (tester) async {
    await pumpScreen(tester,
        portal: VendorPortal.empty,
        config: _storeLinks(
            android: '  https://play.example.test/vendor \n',
            ios: '\thttps://apps.example.test/vendor  '));

    expect(find.text('https://play.example.test/vendor'), findsOneWidget);
    expect(find.text('https://apps.example.test/vendor'), findsOneWidget);
    expect(find.text(_none), findsNothing);
  });

  testWidgets('nothing configured: a neutral notice and no option card',
      (tester) async {
    await pumpScreen(tester, portal: VendorPortal.empty);

    expect(find.byKey(const ValueKey('become-merchant-no-option')),
        findsOneWidget);
    expect(find.text(_none), findsOneWidget);
    expect(find.text(_web), findsNothing);
    expect(find.text(_android), findsNothing);
    expect(find.text(_ios), findsNothing);
    expect(find.byType(ElevatedButton), findsNothing);
  });

  testWidgets('the header copy is the neutral template wording',
      (tester) async {
    await pumpScreen(tester, portal: VendorPortal.empty);

    expect(find.text('Join our marketplace and grow your sales today.'),
        findsOneWidget);
  });
}
