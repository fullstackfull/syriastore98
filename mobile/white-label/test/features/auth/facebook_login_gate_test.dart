import 'package:app_tracking_transparency/app_tracking_transparency.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_facebook_auth/flutter_facebook_auth.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/features/auth/controllers/facebook_login_controller.dart';

/// Facebook login asks for App Tracking Transparency only when the build opted
/// into the prompt (ATT_REQUEST_ENABLED); otherwise it logs in with limited
/// tracking and never shows the prompt.
void main() {
  tearDown(() => debugDefaultTargetPlatformOverride = null);

  FacebookLoginController controller(
    CapabilityGates gates,
    List<String> log,
    List<LoginTracking> tracking,
  ) =>
      FacebookLoginController(
        gates: gates,
        requestTracking: () async {
          log.add('att');
          return TrackingStatus.authorized;
        },
        loginCall: ({required permissions, required loginTracking}) async {
          log.add('login');
          tracking.add(loginTracking);
          return LoginResult(status: LoginStatus.cancelled);
        },
      );

  test(
      'on iOS without the opt-in the prompt is not shown and tracking is '
      'limited', () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    final log = <String>[];
    final tracking = <LoginTracking>[];
    await controller(const CapabilityGates(), log, tracking).login();
    expect(log, ['login']);
    expect(tracking, [LoginTracking.limited]);
  });

  test('on iOS with the opt-in the prompt is shown before the login', () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    final log = <String>[];
    final tracking = <LoginTracking>[];
    await controller(
            const CapabilityGates(attRequestEnabled: true), log, tracking)
        .login();
    expect(log, ['att', 'login']);
    expect(tracking, [LoginTracking.enabled]);
  });

  test('on Android there is no prompt either way and tracking is classic',
      () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    for (final gates in const [
      CapabilityGates(),
      CapabilityGates(attRequestEnabled: true),
    ]) {
      final log = <String>[];
      final tracking = <LoginTracking>[];
      await controller(gates, log, tracking).login();
      expect(log, ['login']);
      expect(tracking, [LoginTracking.enabled]);
    }
  });

  test('a failing prompt stops the login with a message', () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    final log = <String>[];
    final c = FacebookLoginController(
      gates: const CapabilityGates(attRequestEnabled: true),
      requestTracking: () async => throw StateError('plugin missing'),
      loginCall: ({required permissions, required loginTracking}) async {
        log.add('login');
        return LoginResult(status: LoginStatus.cancelled);
      },
    );
    await c.login();
    expect(log, isEmpty);
    expect(c.loginStatusMessage, contains('ATT failed'));
  });
}
