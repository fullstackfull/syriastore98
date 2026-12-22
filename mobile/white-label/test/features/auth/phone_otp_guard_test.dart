import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart'
    show kPushUnavailable;
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/core/firebase/firebase_runtime.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/features/auth/enums/from_page.dart';
import 'package:syriapharmacy/main.dart' show navigatorKey;

class _NoService implements AuthServiceInterface {
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

class _TokenService extends _NoService {
  @override
  Future<ApiResponseModel> updateDeviceToken() async =>
      ApiResponseModel.withError(kPushUnavailable);
}

/// D-023: Firebase phone verification needs Firebase. Without it the call must
/// return at once and leave the buttons usable, instead of throwing `no-app`
/// after the spinner flags were set.
void main() {
  TestWidgetsFlutterBinding
      .ensureInitialized(); // Get.context reads the binding
  tearDown(FirebaseRuntime.reset);

  for (final status in [
    FirebaseStatus.pending,
    FirebaseStatus.unconfigured,
    FirebaseStatus.failed,
  ]) {
    test('with Firebase $status the flags are not left spinning', () async {
      FirebaseRuntime.update(status);
      final controller = AuthController(authServiceInterface: _NoService());

      await controller.firebaseVerifyPhoneNumber(
          '+10000000000', FromPage.login);
      await controller.firebaseVerifyPhoneNumber('+10000000000', FromPage.login,
          isResend: true);

      expect(controller.isPhoneNumberVerificationButtonLoading, isFalse);
      expect(controller.resendButtonLoading, isFalse);
    });
  }

  testWidgets('"push unavailable" is not shown to the shopper', (tester) async {
    await tester.pumpWidget(const SizedBox());
    final controller = AuthController(authServiceInterface: _TokenService());
    // ApiChecker would reach for Get.context! and a snackbar: it must not run.
    await controller.updateToken(tester.element(find.byType(SizedBox)));
  });

  group('the Firebase SDK refuses the request', () {
    // A bare MaterialApp on the app's navigator key: Get.context and the
    // ScaffoldMessenger the snackbar needs.
    Future<void> pumpApp(WidgetTester tester) => tester.pumpWidget(MaterialApp(
        navigatorKey: navigatorKey,
        home: const Scaffold(body: SizedBox.shrink())));

    FirebasePhoneVerifier refusing(Object error, {bool synchronous = false}) =>
        ({
          required phoneNumber,
          required verificationCompleted,
          required verificationFailed,
          required codeSent,
          required codeAutoRetrievalTimeout,
        }) {
          if (synchronous) throw error;
          return Future<void>.error(error);
        };

    for (final synchronous in [false, true]) {
      testWidgets(
          'the shopper is told, the buttons are released and the call returns'
          '${synchronous ? ' (thrown before a future exists)' : ''}',
          (tester) async {
        await pumpApp(tester);
        FirebaseRuntime.update(FirebaseStatus.ready);
        final controller = AuthController(
          authServiceInterface: _NoService(),
          phoneVerifier: refusing(StateError('network down +10000000000'),
              synchronous: synchronous),
        );

        await controller.firebaseVerifyPhoneNumber(
            '+10000000000', FromPage.login);
        await tester.pump();

        expect(controller.isPhoneNumberVerificationButtonLoading, isFalse);
        expect(controller.resendButtonLoading, isFalse);
        // Untranslated in this harness, so the translation key is what shows.
        expect(find.text('unexpectedError'), findsOneWidget);
        expect(find.textContaining('+10000000000'), findsNothing,
            reason: 'the phone number is never shown or echoed');
        // Let the snackbar's timers finish.
        await tester.pump(const Duration(seconds: 5));
      });
    }

    testWidgets('a resend that is refused releases the resend button too',
        (tester) async {
      await pumpApp(tester);
      FirebaseRuntime.update(FirebaseStatus.ready);
      final controller = AuthController(
        authServiceInterface: _NoService(),
        phoneVerifier: refusing(StateError('x')),
      );

      await controller.firebaseVerifyPhoneNumber('+10000000000', FromPage.login,
          isResend: true);
      await tester.pump(const Duration(seconds: 5));

      expect(controller.resendButtonLoading, isFalse);
      expect(controller.isPhoneNumberVerificationButtonLoading, isFalse);
    });
  });
}
