import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';

/// `LoggingInterceptor.onResponse` ran this on **every** response, in every
/// build:
///
/// ```dart
/// String responseAsString = response.data.toString();
/// if (responseAsString.length > maxCharactersPerLine) { ...loop... }
/// ```
///
/// and then printed nothing — both `print` calls inside the loop and the
/// else-branch are commented out. So a product list of a few hundred
/// kilobytes was converted to a String on the UI isolate, measured, and
/// thrown away, once per request, on every device. The only output the class
/// actually produces is the status line, which is already debug-guarded.
class _Loud {
  int calls = 0;

  @override
  String toString() {
    calls++;
    return 'a very large body';
  }
}

void main() {
  late LoggingInterceptor interceptor;

  setUp(() => interceptor = LoggingInterceptor());

  Response<dynamic> answer(Object? data) => Response<dynamic>(
        requestOptions: RequestOptions(path: '/api/v1/products/latest'),
        statusCode: 200,
        data: data,
      );

  test('a response body is not stringified', () async {
    final body = _Loud();
    await interceptor.onResponse(answer(body), ResponseInterceptorHandler());
    expect(body.calls, 0,
        reason: 'the work was done for output that is commented out');
  });

  test('the response still passes through untouched', () async {
    final response = answer(<String, dynamic>{'ok': true});
    final handler = ResponseInterceptorHandler();
    await interceptor.onResponse(response, handler);
    expect(response.data, <String, dynamic>{'ok': true});
    expect(response.statusCode, 200);
  });

  test('the error path does not reach for a body either', () {
    // `handler.future` is protected, so the error path cannot be driven from
    // a test without a lint violation (dio completes it with an
    // InterceptorState that nobody here is waiting for). What can be checked
    // is that the method never touches the body: it interpolates the status
    // and the path, and nothing else.
    final source = File('lib/data/datasource/remote/dio/'
            'logging_interceptor.dart')
        .readAsStringSync();
    final onError = source.substring(source.indexOf('Future onError('));
    expect(onError, isNot(contains('.data')),
        reason: 'a raw API response must not reach logcat');
  });
}
