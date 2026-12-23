import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/features/auth/widgets/only_social_login_widget.dart';
import 'package:syriapharmacy/features/auth/widgets/social_login_widget.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/utill/images.dart';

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

ConfigModel _shop({int google = 1, int apple = 1}) => ConfigModel(
      customerLogin: CustomerLogin(
        socialMediaLoginOptions:
            SocialMediaLoginOptions(google: google, apple: apple),
      ),
    );

Finder _asset(String name) => find.byWidgetPredicate((w) =>
    w is Image &&
    w.image is AssetImage &&
    (w.image as AssetImage).assetName == name);

/// Which social buttons appear is the build's decision first (the capability
/// defines) and the shop's second; Apple additionally needs iOS.
void main() {
  setUp(() => SharedPreferences.setMockInitialValues({}));

  final widgets = <String, Widget Function(CapabilityGates gates)>{
    'SocialLoginWidget': (gates) => SocialLoginWidget(gates: gates),
    'OnlySocialLoginWidget': (gates) => OnlySocialLoginWidget(gates: gates),
  };

  Future<void> pump(
    WidgetTester tester,
    Widget child, {
    required ConfigModel shop,
    TargetPlatform platform = TargetPlatform.iOS,
  }) async {
    tester.view.physicalSize = const Size(690, 1600);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    debugDefaultTargetPlatformOverride = platform;
    await tester.pumpWidget(MultiProvider(
      providers: [
        ChangeNotifierProvider<SplashController>.value(value: _Splash(shop)),
        ChangeNotifierProvider<AuthController>(
            create: (_) => AuthController(authServiceInterface: _NoService())),
      ],
      child: MaterialApp(home: Scaffold(body: child)),
    ));
    await tester.pump();
  }

  for (final entry in widgets.entries) {
    group(entry.key, () {
      Future<void> check(
        WidgetTester tester, {
        required CapabilityGates gates,
        required bool google,
        required bool apple,
        ConfigModel? shop,
        TargetPlatform platform = TargetPlatform.iOS,
      }) async {
        try {
          await pump(tester, entry.value(gates),
              shop: shop ?? _shop(), platform: platform);
          expect(_asset(Images.google), google ? findsOneWidget : findsNothing,
              reason: 'Google button');
          expect(
              _asset(Images.appleLogo), apple ? findsOneWidget : findsNothing,
              reason: 'Apple button');
        } finally {
          debugDefaultTargetPlatformOverride = null;
        }
      }

      testWidgets('the template build (no opt-in, no client id) shows neither',
          (tester) async {
        await check(tester,
            gates: const CapabilityGates(), google: false, apple: false);
      });

      testWidgets('Apple needs the build flag even when the shop enables it',
          (tester) async {
        await check(tester,
            gates: const CapabilityGates(googleServerClientId: _googleId),
            google: true,
            apple: false);
      });

      testWidgets('Apple appears with the build flag, the shop flag and iOS',
          (tester) async {
        await check(tester,
            gates: const CapabilityGates(
                appleSignInEnabled: true, googleServerClientId: _googleId),
            google: true,
            apple: true);
      });

      testWidgets('Apple never appears off iOS', (tester) async {
        await check(tester,
            gates: const CapabilityGates(
                appleSignInEnabled: true, googleServerClientId: _googleId),
            platform: TargetPlatform.android,
            google: true,
            apple: false);
      });

      testWidgets('Apple needs the shop flag too', (tester) async {
        await check(tester,
            gates: const CapabilityGates(
                appleSignInEnabled: true, googleServerClientId: _googleId),
            shop: _shop(apple: 0),
            google: true,
            apple: false);
      });

      testWidgets('Google needs a client id in the build', (tester) async {
        await check(tester,
            gates: const CapabilityGates(appleSignInEnabled: true),
            google: false,
            apple: true);
      });

      testWidgets('Google needs the shop flag too', (tester) async {
        await check(tester,
            gates: const CapabilityGates(
                appleSignInEnabled: true, googleServerClientId: _googleId),
            shop: _shop(google: 0),
            google: false,
            apple: true);
      });
    });
  }
}
