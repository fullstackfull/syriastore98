import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/model/error_response.dart';
import 'package:syriapharmacy/helper/api_checker.dart';

/// Session 11, Task E. `ApiChecker.checkApi` coerced its payload before
/// branching:
///
/// ```dart
/// dynamic errorResponse = apiResponse.error is String
///     ? apiResponse.error
///     : ErrorResponse.fromJson(apiResponse.error);   // implicit downcast
/// ```
///
/// `ErrorResponse.fromJson` takes `Map<String, dynamic>`, and
/// `ApiResponseModel.error` is `dynamic`, so the compiler inserts a cast that
/// throws for anything else. The value that actually arrives there is often an
/// `ErrorResponse` already — `ApiErrorHandler.getMessage` returns the object
/// itself for an unhandled status with an `errors` array (422 among them) —
/// so the cast throws before any branch runs: no snackbar, and the caller's
/// `notifyListeners()` on the next line never happens either.
///
/// `checkApi` itself needs a mounted navigator (it reaches for `Get.context!`
/// and shows a snackbar), so the coercion is tested where it can be: as the
/// pure function it should have been.
void main() {
  ApiResponseModel errorOf(Object? error) => ApiResponseModel.withError(error);

  group('the payload a snackbar is built from', () {
    test('a plain string passes through', () {
      expect(ApiChecker.displayPayload(errorOf('Coupon expired')),
          'Coupon expired');
    });

    test('a JSON error object becomes its first message', () {
      expect(
          ApiChecker.displayPayload(errorOf(<String, dynamic>{
            'errors': <dynamic>[
              <String, dynamic>{'code': 'v-1', 'message': 'Phone already used'}
            ]
          })),
          'Phone already used');
    });

    test('an ErrorResponse object becomes its first message, not a crash', () {
      final payload = ErrorResponse(
          errors: [Errors(code: 'v-2', message: 'Quantity unavailable')]);
      expect(
          ApiChecker.displayPayload(errorOf(payload)), 'Quantity unavailable');
    });

    test('an ErrorResponse with no messages falls back to its own text', () {
      final payload = ApiChecker.displayPayload(errorOf(ErrorResponse()));
      expect(payload, isA<String>());
      expect(payload as String, isNotEmpty);
    });

    test('a map with no errors array falls back to its message', () {
      expect(
          ApiChecker.displayPayload(
              errorOf(<String, dynamic>{'message': 'Out of stock'})),
          'Out of stock');
    });

    test('a shape nobody anticipated still yields a string', () {
      for (final odd in <Object?>[
        <dynamic>[1, 2, 3],
        42,
        true,
        <String, dynamic>{'errors': 'not a list'},
      ]) {
        final payload = ApiChecker.displayPayload(errorOf(odd));
        expect(payload, isA<String>(), reason: 'payload for $odd');
        expect(payload as String, isNotEmpty, reason: 'payload for $odd');
      }
    });

    test('an empty error is reported as nothing to show', () {
      expect(ApiChecker.displayPayload(errorOf('')), isNull);
      expect(ApiChecker.displayPayload(errorOf(null)), isNull);
    });
  });

  group('the whole path from a dio failure to the snackbar payload', () {
    test('a 422 validation answer reaches the user as its message', () {
      final request = RequestOptions(path: '/api/v1/cart/add');
      final message = ApiErrorHandler.getMessage(DioException(
        requestOptions: request,
        type: DioExceptionType.badResponse,
        response: Response<dynamic>(
          requestOptions: request,
          statusCode: 422,
          data: <String, dynamic>{
            'errors': <dynamic>[
              <String, dynamic>{'code': 'q-1', 'message': 'Only 2 left'}
            ]
          },
        ),
      ));
      // This is the value a repository puts in ApiResponseModel.error.
      expect(ApiChecker.displayPayload(errorOf(message)), 'Only 2 left');
    });

    test('an HTML error page reaches the user as a status message', () {
      final request = RequestOptions(path: '/api/v1/cart/add');
      final message = ApiErrorHandler.getMessage(DioException(
        requestOptions: request,
        type: DioExceptionType.badResponse,
        response: Response<dynamic>(
          requestOptions: request,
          statusCode: 503,
          data: '<html><body>maintenance</body></html>',
        ),
      ));
      final payload = ApiChecker.displayPayload(errorOf(message));
      expect(payload, isA<String>());
      expect(payload as String, isNotEmpty);
      expect(payload, isNot(contains('<html>')));
    });
  });

  /// `ApiChecker.getError(...).errors![0].message` is how every auth failure
  /// path reads its message — login, registration and all four OTP flows, 15
  /// call sites in `auth_controller.dart` alone. Both the `!` and the `[0]`
  /// are unchecked, and `ErrorResponse.fromJson` leaves `errors` null whenever
  /// the body has no `errors` array. A 400 that says only
  /// `{"message": "..."}`, or an HTML error page, therefore threw a null-check
  /// error on the login screen instead of showing the server's reason.
  group('the error every auth screen reads', () {
    ApiResponseModel responded(Object? body, {Object? error}) =>
        ApiResponseModel.withError(error ?? body,
            responseValue: Response<dynamic>(
              requestOptions: RequestOptions(path: '/api/v1/auth/login'),
              statusCode: 400,
              data: body,
            ));

    void expectUsable(ErrorResponse error, {String? message}) {
      expect(error.errors, isNotNull,
          reason: 'every caller does errors![0] without a check');
      expect(error.errors, isNotEmpty);
      expect(error.errors![0].message, isNotNull);
      if (message != null) expect(error.errors![0].message, message);
    }

    test('an errors array is read as before', () {
      expectUsable(
          ApiChecker.getError(responded(<String, dynamic>{
            'errors': <dynamic>[
              <String, dynamic>{'code': 'l-1', 'message': 'Wrong password'}
            ]
          })),
          message: 'Wrong password');
    });

    test('a body with only a message is usable', () {
      expectUsable(
          ApiChecker.getError(
              responded(<String, dynamic>{'message': 'Account disabled'})),
          message: 'Account disabled');
    });

    test('an HTML error page is usable', () {
      expectUsable(ApiChecker.getError(
          responded('<html><body>502 Bad Gateway</body></html>')));
    });

    test('a plain string error is read as before', () {
      expectUsable(ApiChecker.getError(ApiResponseModel.withError('No route')),
          message: 'No route');
    });

    test('an ErrorResponse object error is usable', () {
      expectUsable(
          ApiChecker.getError(responded('<html>x</html>',
              error: ErrorResponse(
                  errors: [Errors(code: 'e', message: 'Try again')]))),
          message: 'Try again');
    });

    test('nothing at all is still usable', () {
      expectUsable(ApiChecker.getError(ApiResponseModel.withError(null)));
    });
  });
}
