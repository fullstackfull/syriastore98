import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';

class LoggingInterceptor extends InterceptorsWrapper {
  int maxCharactersPerLine = 200;

  @override
  Future onRequest(RequestOptions options, RequestInterceptorHandler handler) async {
    return super.onRequest(options, handler);
  }

  @override
  Future onResponse(Response response, ResponseInterceptorHandler handler) async {
    if (kDebugMode) {
      print("<-- ${response.statusCode} ${response.requestOptions.method} ${response.requestOptions.path}");
    }

    // What used to be here: `response.data.toString()` on every response, in
    // every build, then a loop measuring the result — and both `print` calls
    // inside it commented out. So a product list of a few hundred kilobytes
    // was converted to a String on the UI isolate and thrown away, once per
    // request, on every device. Printing the body back is not the fix either:
    // a raw API response must not reach logcat (.claude/rules/security.md).

    return super.onResponse(response, handler);
  }

  @override
  Future onError(DioException err, ErrorInterceptorHandler handler) async {
    if (kDebugMode) {
      print("ERROR[${err.response?.statusCode}] => PATH: ${err.requestOptions.path}");
    }
    return super.onError(err, handler);
  }
}

