import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/model/error_response.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:provider/provider.dart';
import 'package:flutter/widgets.dart';
import 'package:syriapharmacy/di_container.dart' as di;
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';

class ApiChecker {
  /// The text to show for [apiResponse]'s error, or null when there is
  /// nothing to show.
  ///
  /// This used to be an inline `ErrorResponse.fromJson(apiResponse.error)`,
  /// which is declared to take `Map<String, dynamic>` while
  /// `ApiResponseModel.error` is `dynamic`: the implicit downcast threw for
  /// every other shape, and the shape that actually arrives is frequently an
  /// `ErrorResponse` already — `ApiErrorHandler.getMessage` returns the object
  /// itself for an unhandled status that carries an `errors` array. The throw
  /// happened before any branch of [checkApi], so the user saw no snackbar and
  /// the caller's `notifyListeners()` on the following line never ran.
  static String? displayPayload(ApiResponseModel apiResponse) {
    final dynamic error = apiResponse.error;
    final String errorStr = error?.toString() ?? '';
    if (errorStr.isEmpty) return null;

    ErrorResponse? parsed;
    if (error is ErrorResponse) {
      parsed = error;
    } else if (error is Map) {
      try {
        parsed = ErrorResponse.fromJson(error.cast<String, dynamic>());
      } catch (_) {
        parsed = null;
      }
    }

    final String? first = (parsed?.errors?.isNotEmpty ?? false)
        ? parsed!.errors![0].message
        : null;
    if (first != null && first.isNotEmpty) return first;

    if (error is Map) {
      final dynamic message = error['message'];
      if (message is String && message.isNotEmpty) return message;
    }
    return errorStr;
  }

  static void checkApi(ApiResponseModel apiResponse,
      {bool firebaseResponse = false}) {
    final String errorStr = apiResponse.error?.toString() ?? '';
    if (errorStr.isEmpty) return;

    final String? payload = displayPayload(apiResponse);
    if (apiResponse.error == "Failed to load data - status code: 401") {
      _endSession();
      return;
    }

    // Everything below is a snackbar, and a snackbar needs a context. This
    // used to be `Get.context!` in four places: a GlobalKey's
    // `currentContext`, dereferenced. Before the first frame, after the tree
    // is gone, or in a test, it is null — and the throw landed in the caller
    // *before* its `notifyListeners()`, so a screen lost its loading state
    // over a missing toast. Nothing to show is not an error.
    final BuildContext? context = Get.context;
    if (context == null) return;

    if (apiResponse.response?.statusCode == 500) {
      showCustomSnackBarWidget(
          getTranslated('internal_server_error', context), context,
          snackBarType: SnackBarType.error);
    } else if (apiResponse.response?.statusCode == 503) {
      final dynamic body = apiResponse.response?.data;
      // A maintenance page is not always JSON; indexing a String threw here.
      final String? maintenance =
          body is Map && body['message'] is String ? body['message'] : payload;
      showCustomSnackBarWidget(maintenance, context,
          snackBarType: SnackBarType.error);
    } else {
      showCustomSnackBarWidget(
          firebaseResponse ? payload?.replaceAll('_', ' ') : payload, context,
          snackBarType: SnackBarType.error);
    }
  }

  /// Acts on a 401: the backend has decided the session is over.
  ///
  /// Both places that handle a 401 — here and `ApiErrorHandler.getMessage`,
  /// which runs inside every repository's `catch` — went through
  /// `Provider.of<AuthController>(Get.context!)`, so ending the session
  /// depended on a widget tree that happened to have an `AuthController`
  /// above the navigator's context. When it did not, the result was a thrown
  /// error *instead of* the session ending: the token stayed on the device
  /// and the app went on using it, which is the opposite of what a 401 asks
  /// for. From inside a repository's `catch` it was worse — the throw
  /// replaced the error being described and escaped the repository, so the
  /// controller awaiting it never cleared its loading flag either.
  ///
  /// [SessionTeardown] is the service that ends a session (SEC-6) and needs
  /// no context; `AuthController.clearSharedData` calls exactly it. The
  /// provider path remains for a build that has not registered the service.
  static void endSessionOnUnauthorised() => _endSession();

  static void _endSession() {
    if (di.sl.isRegistered<SessionTeardown>()) {
      di.sl<SessionTeardown>().run();
      return;
    }
    final BuildContext? context = Get.context;
    if (context == null) return;
    Provider.of<AuthController>(context, listen: false).clearSharedData();
  }

  /// The error as something a screen can read.
  ///
  /// Every auth path reads `getError(...).errors![0].message` — login,
  /// registration and the OTP flows. Both the `!` and the `[0]` are
  /// unchecked, and `ErrorResponse.fromJson` leaves `errors` null whenever the
  /// body carries no `errors` array, so a 400 that says only
  /// `{"message": "..."}` and an HTML error page used to throw a null-check
  /// error on the login screen instead of showing the server's reason. This
  /// therefore always answers with at least one entry that has a message.
  static ErrorResponse getError(ApiResponseModel apiResponse) {
    return _usableErrorResponse(apiResponse.response?.data) ??
        _usableErrorResponse(apiResponse.error) ??
        ErrorResponse(errors: [
          Errors(code: '', message: displayPayload(apiResponse) ?? _unexpected),
        ]);
  }

  static const String _unexpected = 'Unexpected error occured';

  /// [value] as an `ErrorResponse` whose first entry carries a message, or
  /// null when it is anything else — a String body, a bare array, a map with
  /// no `errors`, or an `errors` value of a shape the model cannot read.
  static ErrorResponse? _usableErrorResponse(dynamic value) {
    ErrorResponse? parsed;
    if (value is ErrorResponse) {
      parsed = value;
    } else if (value is Map) {
      try {
        parsed = ErrorResponse.fromJson(value.cast<String, dynamic>());
      } catch (_) {
        return null;
      }
    }
    final List<Errors>? errors = parsed?.errors;
    if (errors == null || errors.isEmpty) return null;
    final String? first = errors[0].message;
    return (first != null && first.isNotEmpty) ? parsed : null;
  }
}
