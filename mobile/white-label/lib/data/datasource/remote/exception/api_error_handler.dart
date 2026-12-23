import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:syriapharmacy/data/model/error_response.dart';
import 'package:syriapharmacy/helper/api_checker.dart';

class ApiErrorHandler {
  static dynamic getMessage(dynamic error) {
    dynamic errorDescription = "";
    if (error is Exception) {
      try {
        if (error is DioException) {
          switch (error.type) {
            case DioExceptionType.cancel:
              errorDescription = "Request to API server was cancelled";
              break;
            case DioExceptionType.connectionTimeout:
              errorDescription = "Connection timeout with API server";
              break;
            case DioExceptionType.sendTimeout:
              errorDescription = "Send timeout";
              break;
            case DioExceptionType.receiveTimeout:
              errorDescription =
                  "Receive timeout in connection with API server";
              break;
            // Added in dio 5.11: the response transformer exceeded its
            // timeout. Treated like a receive timeout for the user.
            case DioExceptionType.transformTimeout:
              errorDescription =
                  "Receive timeout in connection with API server";
              break;
            case DioExceptionType.badResponse:
              switch (error.response!.statusCode) {
                case 403:
                  errorDescription = _describe(error.response);

                  if (kDebugMode) {
                    print(
                        "=================403=============>>$errorDescription");
                  }

                  break;
                case 401:
                  errorDescription = _describe(error.response);
                  // Not through a BuildContext: this runs inside every
                  // repository's catch block, where a throw would replace the
                  // error being described and escape the repository — leaving
                  // the session alive and the screen's spinner turning.
                  ApiChecker.endSessionOnUnauthorised();
                  break;
                case 404:
                  break;
                case 400:
                  errorDescription = _describe(error.response);
                  break;
                case 500:
                  errorDescription = 'Internal server error';
                case 503:
                  errorDescription = _describe(error.response);
                case 429:
                  errorDescription = error.response!.statusMessage ??
                      _statusFallback(error.response);
                  break;
                default:
                  final ErrorResponse? errorResponse =
                      _errorResponse(error.response);
                  if (errorResponse != null &&
                      errorResponse.errors != null &&
                      errorResponse.errors!.isNotEmpty) {
                    errorDescription = errorResponse;
                  } else {
                    errorDescription = _statusFallback(error.response);
                  }
              }
              break;
            case DioExceptionType.badCertificate:
              // Left empty until Session 11: an empty message is dropped by
              // ApiChecker.checkApi, so a rejected certificate produced no
              // feedback at all — the one failure a shopper most needs to see.
              errorDescription = "The server's security certificate was "
                  "rejected";
              break;
            case DioExceptionType.connectionError:
              errorDescription = "Could not reach the API server";
              break;
            case DioExceptionType.unknown:
              errorDescription = "Request to API call limit excited ";
              break;
          }
        } else {
          errorDescription = "Unexpected error occured";
        }
      } on FormatException catch (e) {
        errorDescription = e.toString();
      }
      // A body shape nobody anticipated must still not escape: this method is
      // called from inside every repository's own catch block, so anything it
      // throws replaces the error it was asked to describe and leaves the
      // calling controller's loading flag set forever.
      if (errorDescription is String && errorDescription.isEmpty) {
        errorDescription = "Unexpected error occured";
      }
    } else {
      errorDescription = "is not a subtype of exception";
    }
    return errorDescription;
  }

  /// The error body as a JSON object, or null when the server did not send
  /// one. dio only decodes JSON when the response content type says so, so an
  /// HTML maintenance page, a WAF block page or a plain-text 500 arrives here
  /// as a `String`, and a few gateways answer with a bare array. Indexing
  /// either as a map throws a `NoSuchMethodError`, which the `FormatException`
  /// guard above never caught.
  static Map<String, dynamic>? _jsonObject(Response<dynamic>? response) {
    final dynamic data = response?.data;
    if (data is Map<String, dynamic>) return data;
    if (data is Map) return data.cast<String, dynamic>();
    return null;
  }

  static ErrorResponse? _errorResponse(Response<dynamic>? response) {
    final Map<String, dynamic>? json = _jsonObject(response);
    if (json == null || json['errors'] == null) return null;
    try {
      return ErrorResponse.fromJson(json);
    } catch (_) {
      // An `errors` value of a shape ErrorResponse cannot read.
      return null;
    }
  }

  static String _statusFallback(Response<dynamic>? response) =>
      "Failed to load data - status code: ${response?.statusCode}";

  /// The server's own message when it sent a readable one, else a message
  /// naming the status. Never the raw body: an HTML page is not something to
  /// show a shopper.
  static dynamic _describe(Response<dynamic>? response) {
    final ErrorResponse? parsed = _errorResponse(response);
    final String? first =
        parsed?.errors?.isNotEmpty == true ? parsed!.errors![0].message : null;
    if (first != null && first.isNotEmpty) return first;
    final dynamic message = _jsonObject(response)?['message'];
    if (message is String && message.isNotEmpty) return message;
    return _statusFallback(response);
  }
}
