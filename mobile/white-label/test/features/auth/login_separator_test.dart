import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart' hide testWidgets;
import 'package:flutter_test/flutter_test.dart' as flutter_test
    show testWidgets;
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/features/auth/screens/login_screen.dart';
import 'package:syriapharmacy/features/auth/widgets/only_social_login_widget.dart';
import 'package:syriapharmacy/features/auth/widgets/social_login_widget.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/localization/controllers/localization_controller.dart';
import 'package:syriapharmacy/theme/controllers/theme_controller.dart';

const _googleId = '123456789-abc.apps.googleusercontent.com';

class _NoService implements AuthServiceInterface {
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

class _Splash extends SplashController {
  _Splash(this._config) : super(splashServiceInterface: null);

  final ConfigModel _config;

  @override
  ConfigModel? get configModel => _config;
}

ConfigModel _shop({
  int manual = 1,
  int otp = 0,
  int social = 1,
  int google = 1,
  int apple = 0,
}) =>
    ConfigModel(
      countryCode: 'SY',
      customerLogin: CustomerLogin(
        loginOption: LoginOption(
            manualLogin: manual, otpLogin: otp, socialMediaLogin: social),
        socialMediaLoginOptions:
            SocialMediaLoginOptions(google: google, apple: apple),
      ),
    );

/// The "or sign in with" / "OR" separators are drawn only when a social button
/// follows them. A build without a Google client id / Apple opt-in has no
/// button, so the shop's own flags alone must not produce a lone divider.
void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  // The platform override must be reset inside the test body: the framework
  // checks that no foundation variable is left changed before tearDown runs.
  void testWidgets(
      String description, Future<void> Function(WidgetTester) body) {
    flutter_test.testWidgets(description, (tester) async {
      try {
        await body(tester);
      } finally {
        debugDefaultTargetPlatformOverride = null;
      }
    });
  }

  Future<void> pump(
    WidgetTester tester,
    Widget child,
    ConfigModel shop, {
    TargetPlatform platform = TargetPlatform.android,
    Size size = const Size(690, 3000),
  }) async {
    tester.view.physicalSize = size;
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    debugDefaultTargetPlatformOverride = platform;
    final prefs = await SharedPreferences.getInstance();
    await tester.pumpWidget(MultiProvider(
      providers: [
        ChangeNotifierProvider<SplashController>.value(value: _Splash(shop)),
        ChangeNotifierProvider<AuthController>(
            create: (_) => AuthController(authServiceInterface: _NoService())),
        ChangeNotifierProvider<ThemeController>(
            create: (_) => ThemeController(sharedPreferences: prefs)),
        ChangeNotifierProvider<LocalizationController>(
            create: (_) => LocalizationController(
                sharedPreferences: prefs, dioClient: null)),
      ],
      child: MaterialApp(home: child),
    ));
    await tester.pump(const Duration(seconds: 2));
  }

  group('LoginScreen', () {
    final separator = find.text('or_sign_in_with');

    testWidgets('default build, Google on in the shop: no lone separator',
        (tester) async {
      await pump(tester, const LoginScreen(gates: CapabilityGates()), _shop());
      expect(tester.takeException(), isNull);
      expect(find.byType(SocialLoginButtonWidget), findsNothing);
      expect(separator, findsNothing,
          reason: 'a separator with no button under it');
      expect(find.byType(SocialLoginWidget), findsNothing,
          reason: 'no empty social slot either');
    });

    testWidgets('a Google client id in the build: separator and button',
        (tester) async {
      await pump(
          tester,
          const LoginScreen(
              gates: CapabilityGates(googleServerClientId: _googleId)),
          _shop());
      expect(separator, findsOneWidget);
      expect(find.byType(SocialLoginButtonWidget), findsOneWidget);
    });

    testWidgets('the build offers Google but the shop does not: nothing',
        (tester) async {
      await pump(
          tester,
          const LoginScreen(
              gates: CapabilityGates(googleServerClientId: _googleId)),
          _shop(google: 0));
      expect(separator, findsNothing);
      expect(find.byType(SocialLoginButtonWidget), findsNothing);
    });

    testWidgets('Apple alone: only on iOS', (tester) async {
      const gates = CapabilityGates(appleSignInEnabled: true);
      await pump(
          tester, const LoginScreen(gates: gates), _shop(google: 0, apple: 1),
          platform: TargetPlatform.android);
      expect(separator, findsNothing);
      expect(find.byType(SocialLoginButtonWidget), findsNothing);

      await pump(
          tester, const LoginScreen(gates: gates), _shop(google: 0, apple: 1),
          platform: TargetPlatform.iOS);
      expect(separator, findsOneWidget);
      expect(find.byType(SocialLoginButtonWidget), findsOneWidget);
    });

    testWidgets('social login off in the shop: nothing, whatever the build',
        (tester) async {
      await pump(
          tester,
          const LoginScreen(
              gates: CapabilityGates(googleServerClientId: _googleId)),
          _shop(social: 0));
      expect(separator, findsNothing);
      expect(find.byType(SocialLoginButtonWidget), findsNothing);
    });

    testWidgets(
        'with OTP login the separator stays out (as before), '
        'the button block still follows the build', (tester) async {
      await pump(
          tester,
          const LoginScreen(
              gates: CapabilityGates(googleServerClientId: _googleId)),
          _shop(otp: 1));
      expect(separator, findsNothing);
      expect(find.byType(SocialLoginButtonWidget), findsOneWidget);

      await pump(
          tester, const LoginScreen(gates: CapabilityGates()), _shop(otp: 1));
      expect(find.byType(SocialLoginButtonWidget), findsNothing);
      expect(find.byType(SocialLoginWidget), findsNothing);
    });
  });

  group('OnlySocialLoginWidget', () {
    final or = find.text('OR');
    final notice = find.byKey(const ValueKey('social-login-unavailable'));

    testWidgets('a build with no social capability: notice, no lone divider',
        (tester) async {
      await pump(tester, const OnlySocialLoginWidget(gates: CapabilityGates()),
          _shop(manual: 0, google: 1, apple: 1),
          platform: TargetPlatform.iOS);
      expect(tester.takeException(), isNull);
      expect(or, findsNothing);
      expect(find.byType(Divider), findsNothing);
      expect(notice, findsOneWidget,
          reason: 'say that sign-in is unavailable instead of an empty page');
      expect(find.byType(InkWell), findsOneWidget,
          reason: 'only the guest link is left to tap');
    });

    testWidgets('the shop switches every provider off: same notice',
        (tester) async {
      await pump(
          tester,
          const OnlySocialLoginWidget(
              gates: CapabilityGates(
                  googleServerClientId: _googleId, appleSignInEnabled: true)),
          _shop(manual: 0, google: 0, apple: 0),
          platform: TargetPlatform.iOS);
      expect(or, findsNothing);
      expect(notice, findsOneWidget);
    });

    testWidgets('Apple off iOS and no Google: notice', (tester) async {
      await pump(
          tester,
          const OnlySocialLoginWidget(
              gates: CapabilityGates(appleSignInEnabled: true)),
          _shop(manual: 0, google: 0, apple: 1),
          platform: TargetPlatform.android);
      expect(or, findsNothing);
      expect(notice, findsOneWidget);
    });

    testWidgets('Apple alone on iOS is a button: the divider, no notice',
        (tester) async {
      await pump(
          tester,
          const OnlySocialLoginWidget(
              gates: CapabilityGates(appleSignInEnabled: true)),
          _shop(manual: 0, google: 0, apple: 1),
          platform: TargetPlatform.iOS);
      expect(or, findsOneWidget);
      expect(notice, findsNothing);
    });

    testWidgets('the screen hands its gates to the social-only page',
        (tester) async {
      await pump(
          tester,
          const LoginScreen(
              gates: CapabilityGates(googleServerClientId: _googleId)),
          _shop(manual: 0, google: 1),
          platform: TargetPlatform.iOS);
      expect(or, findsOneWidget,
          reason: 'the build of the test run has no client id; the passed '
              'gates have one');
      expect(notice, findsNothing);
    });

    testWidgets('a button is offered: the divider and no notice',
        (tester) async {
      await pump(
          tester,
          const OnlySocialLoginWidget(
              gates: CapabilityGates(googleServerClientId: _googleId)),
          _shop(manual: 0));
      expect(or, findsOneWidget);
      expect(find.byType(Divider), findsNWidgets(2));
      expect(notice, findsNothing);
      expect(find.byType(InkWell), findsNWidgets(2),
          reason: 'the Google button and the guest link');
    });

    testWidgets('an Arabic locale gets the Arabic notice', (tester) async {
      tester.view.physicalSize = const Size(690, 3000);
      tester.view.devicePixelRatio = 1.0;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      await tester.pumpWidget(MultiProvider(
        providers: [
          ChangeNotifierProvider<SplashController>.value(
              value: _Splash(_shop(manual: 0))),
          ChangeNotifierProvider<AuthController>(
              create: (_) =>
                  AuthController(authServiceInterface: _NoService())),
        ],
        child: MaterialApp(
          home: Builder(
            builder: (context) => Localizations.override(
              context: context,
              locale: const Locale('ar'),
              child: const OnlySocialLoginWidget(gates: CapabilityGates()),
            ),
          ),
        ),
      ));
      await tester.pump();
      expect(notice, findsOneWidget);
      final text = tester.widget<Text>(
          find.descendant(of: notice, matching: find.byType(Text)));
      expect(text.data, contains('تسجيل الدخول'));
    });
  });
}
