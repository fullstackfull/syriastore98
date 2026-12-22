import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/model/error_response.dart';
import 'package:syriapharmacy/di_container.dart' as di;
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Session 11, Task E. `ApiErrorHandler.getMessage` is called from inside the
/// `catch` block of every repository in the app, so anything it throws replaces
/// the error it was asked to describe and escapes the repository entirely. The
/// controller that was awaiting it then never clears its loading flag and never
/// calls `notifyListeners`, which the user sees as a spinner that never stops.
///
/// Two bodies make it throw today, and neither is exotic:
///
/// * **An error page that is not JSON.** dio only json-decodes when the
///   response content type says JSON; an HTML maintenance page, a WAF block
///   page or a plain-text 500 arrives as a `String`, and `data['message']`
///   on a String is a `NoSuchMethodError`. The only guard in the method is
///   `on FormatException`, which does not catch it.
/// * **A JSON list.** Some gateways answer with a bare array; the same index
///   throws.
///
/// And two transport failures produce no message at all, which
/// `ApiChecker.checkApi` turns into silence: a rejected certificate and an
/// unreachable host.
DioException _bad(int status, Object? body, {String? statusMessage}) {
  final request = RequestOptions(path: '/api/v1/anything');
  return DioException(
    requestOptions: request,
    type: DioExceptionType.badResponse,
    response: Response<dynamic>(
      requestOptions: request,
      statusCode: status,
      statusMessage: statusMessage,
      data: body,
    ),
  );
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('an unauthorised answer', () {
    /// The 401 branch did `Provider.of<AuthController>(Get.context!)`. This
    /// method runs inside the `catch` block of every repository, so when that
    /// dereference fails — before the first frame, after the tree is gone, or
    /// in a tree with no AuthController above the navigator — the throw
    /// replaces the error being described and escapes the repository: the
    /// session does **not** end, the token stays, and the controller that was
    /// awaiting never clears its loading flag.
    setUp(() async {
      SharedPreferences.setMockInitialValues(<String, Object>{
        AppConstants.userLoginToken: 'a-token',
        AppConstants.userId: '4213',
      });
      final prefs = await SharedPreferences.getInstance();
      if (di.sl.isRegistered<SessionTeardown>()) {
        await di.sl.unregister<SessionTeardown>();
      }
      di.sl.registerSingleton<SessionTeardown>(SessionTeardown(
        dioClient: null,
        sharedPreferences: prefs,
        events: SessionEvents(),
      ));
    });

    tearDown(() async {
      if (di.sl.isRegistered<SessionTeardown>()) {
        await di.sl.unregister<SessionTeardown>();
      }
    });

    test('describes itself instead of throwing', () {
      final message = ApiErrorHandler.getMessage(_bad(401, <String, dynamic>{
        'errors': <dynamic>[
          <String, dynamic>{'code': 'auth-001', 'message': 'Unauthenticated.'}
        ]
      }));
      expect(message, isNotNull);
    });

    test('ends the session', () async {
      ApiErrorHandler.getMessage(_bad(401, 'Unauthenticated.'));
      await Future<void>.delayed(Duration.zero);
      final prefs = await SharedPreferences.getInstance();
      expect(prefs.containsKey(AppConstants.userLoginToken), isFalse,
          reason: 'a 401 is the backend saying the session is over');
    });
  });

  group('a body that is not a JSON object', () {
    const html = '<html><body><h1>503 Service Unavailable</h1></body></html>';

    for (final status in <int>[400, 403, 500, 503, 422]) {
      test('status $status with an HTML page yields a message, not a throw',
          () {
        final message = ApiErrorHandler.getMessage(_bad(status, html));
        expect(message, isA<String>());
        expect((message as String), isNotEmpty,
            reason: 'an empty message makes ApiChecker return early and the '
                'user sees nothing at all');
        expect(message, isNot(contains('<html>')),
            reason: 'the page body is not a message for a shopper');
      });
    }

    test('a JSON array body yields a message, not a throw', () {
      final message = ApiErrorHandler.getMessage(
          _bad(400, <dynamic>['something', 'unexpected']));
      expect(message, isA<String>());
      expect(message as String, isNotEmpty);
    });

    test('a null body yields a message, not a throw', () {
      final message = ApiErrorHandler.getMessage(_bad(500, null));
      expect(message, isA<String>());
      expect(message as String, isNotEmpty);
    });
  });

  group('a JSON error body still behaves exactly as before', () {
    test('403 with an errors array returns the first message', () {
      final message = ApiErrorHandler.getMessage(_bad(403, <String, dynamic>{
        'errors': <dynamic>[
          <String, dynamic>{'code': 'auth-001', 'message': 'Not allowed'}
        ]
      }));
      expect(message, 'Not allowed');
    });

    test('400 with a plain message returns it', () {
      final message = ApiErrorHandler.getMessage(
          _bad(400, <String, dynamic>{'message': 'Coupon expired'}));
      expect(message, 'Coupon expired');
    });

    test('503 with a message returns it', () {
      final message = ApiErrorHandler.getMessage(
          _bad(503, <String, dynamic>{'message': 'Back at 09:00'}));
      expect(message, 'Back at 09:00');
    });

    test('an unhandled status with an errors array returns the ErrorResponse',
        () {
      final message = ApiErrorHandler.getMessage(_bad(422, <String, dynamic>{
        'errors': <dynamic>[
          <String, dynamic>{'code': 'v-1', 'message': 'Phone already used'}
        ]
      }));
      expect(message, isA<ErrorResponse>());
      expect((message as ErrorResponse).errors!.first.message,
          'Phone already used');
    });

    test('429 keeps using the status message', () {
      final message = ApiErrorHandler.getMessage(
          _bad(429, null, statusMessage: 'Too Many Requests'));
      expect(message, 'Too Many Requests');
    });
  });

  group('transport failures say something', () {
    DioException transport(DioExceptionType type) => DioException(
        requestOptions: RequestOptions(path: '/api/v1/anything'), type: type);

    test('a rejected certificate is reported', () {
      final message = ApiErrorHandler.getMessage(
          transport(DioExceptionType.badCertificate));
      expect(message, isA<String>());
      expect(message as String, isNotEmpty,
          reason: 'an empty message is swallowed by ApiChecker, so a TLS '
              'failure currently produces no feedback whatsoever');
    });

    test('an unreachable host is reported', () {
      final message = ApiErrorHandler.getMessage(
          transport(DioExceptionType.connectionError));
      expect(message, isA<String>());
      expect(message as String, isNotEmpty);
    });

    test('a cancelled request keeps its existing message', () {
      expect(ApiErrorHandler.getMessage(transport(DioExceptionType.cancel)),
          'Request to API server was cancelled');
    });

    test('a non-exception argument keeps its existing answer', () {
      expect(ApiErrorHandler.getMessage('just a string'),
          'is not a subtype of exception');
    });
  });
}
