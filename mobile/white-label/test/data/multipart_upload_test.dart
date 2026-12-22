import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/multipart_upload.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../helpers/fake_network.dart';

/// `sendMultipart` is what the five repositories that used
/// `http.MultipartRequest.send()` call now (API-2). The body is still encoded by
/// package:http, byte for byte; only the transport moved to DioClient. The
/// controllers keep reading the same `StreamedResponse`.
const _path = '/api/v1/customer/update-profile';

Future<({DioClient client, FakeNetwork net})> _make(
    {Map<String, Object> prefs = const {}}) async {
  SharedPreferences.setMockInitialValues(prefs);
  final net = FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: await SharedPreferences.getInstance(),
  );
  return (client: client, net: net);
}

/// A request like the repositories build: a path under the API host.
http.MultipartRequest _request({String comment = 'Hello'}) =>
    http.MultipartRequest('POST', Uri.parse('https://shop.test$_path'))
      ..fields['f_name'] = 'Amal'
      ..fields['comment'] = comment
      ..files.add(http.MultipartFile.fromBytes(
          'image', [9, 8, 7, 13, 10, 0, 255],
          filename: 'a.jpg'));

void main() {
  group('what goes out', () {
    test('the same multipart body package:http encodes, over DioClient',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await sendMultipart(t.client, _request(comment: 'مرحبا\nمعك "اقتباس"'));
      final r = t.net.last(_path);
      expect(r.method, 'POST');
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary=dart-http-boundary-'));
      expect(r.header('Content-Length'), '${r.body.length}');
      final m = r.multipart;
      expect(m.fields.map((e) => e.key), ['f_name', 'comment'],
          reason: 'order kept');
      expect(m.fieldMap['comment'], 'مرحبا\nمعك "اقتباس"');
      expect(m.files.single.field, 'image');
      expect(m.files.single.filename, 'a.jpg');
      expect(m.files.single.bytes, [9, 8, 7, 13, 10, 0, 255]);
      // package:http labels a non-ASCII text part; Dio's own encoder would not.
      expect(r.bodyText, contains('content-transfer-encoding: binary'));
    });

    test('gains the client\'s identification headers and nothing else',
        () async {
      final t = await _make();
      await sendMultipart(t.client, _request());
      final r = t.net.last(_path);
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('X-Platform'), 'android');
      expect(r.header('X-Client-Id'), matches(RegExp(r'^[0-9a-f]{32}$')));
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
    });

    test(
        'Accept is not sent: the former request had none, and a JSON Accept '
        'can change how the server words an error', () async {
      final t = await _make();
      await sendMultipart(t.client, _request());
      expect(t.net.last(_path).header('Accept'), isNull);
    });

    test(
        'the client\'s own default token is used, as an empty bearer for a guest',
        () async {
      final guest = await _make();
      await sendMultipart(guest.client, _request());
      expect(guest.net.last(_path).header('Authorization'), 'Bearer ');

      final signedIn =
          await _make(prefs: {AppConstants.userLoginToken: 'tok-2'});
      await sendMultipart(signedIn.client, _request());
      expect(signedIn.net.last(_path).header('Authorization'), 'Bearer tok-2');

      signedIn.client.updateHeader('tok-3', null);
      await sendMultipart(signedIn.client, _request());
      expect(signedIn.net.last(_path).header('Authorization'), 'Bearer tok-3');
    });

    test('a bearer the caller already set on the request wins', () async {
      final t =
          await _make(prefs: {AppConstants.userLoginToken: 'client-token'});
      final request = _request()
        ..headers['Authorization'] = 'Bearer from-caller';
      await sendMultipart(t.client, request);
      expect(t.net.last(_path).header('Authorization'), 'Bearer from-caller');
    });

    test(
        'the request\'s URL is used as given (a path under the client\'s host)',
        () async {
      final t = await _make();
      await sendMultipart(t.client, _request());
      expect(t.net.last(_path).options.uri.host, 'shop.test');
    });

    test('the client\'s timeouts apply (new: the old request had none)',
        () async {
      final t = await _make();
      await sendMultipart(t.client, _request());
      final o = t.net.last(_path).options;
      expect(o.connectTimeout, const Duration(seconds: 60));
      expect(o.receiveTimeout, const Duration(seconds: 60));
    });
  });

  group('what comes back', () {
    test('a success answer keeps the status and the server\'s exact bytes',
        () async {
      final t = await _make();
      const body = '{"message":"تم التحديث","z":1,"a":2}';
      t.net.reply(_path, body: body, reason: 'OK');
      final r = await sendMultipart(t.client, _request());
      expect(r.statusCode, 200);
      expect(r.reasonPhrase, 'OK');
      expect(await r.stream.bytesToString(), body);
    });

    test('an error status is an answer, not an exception', () async {
      final t = await _make();
      t.net.reply(_path,
          status: 422,
          reason: 'Unprocessable Entity',
          body: '{"errors":[{"code":"f_name","message":"Name is required"}]}');
      final r = await sendMultipart(t.client, _request());
      expect(r.statusCode, 422);
      expect(r.reasonPhrase, 'Unprocessable Entity');
      expect(jsonDecode(await r.stream.bytesToString())['errors'][0]['message'],
          'Name is required');
    });

    test('401, 403 and 500 are answers too; an empty body is an empty stream',
        () async {
      final t = await _make();
      for (final status in [401, 403, 500]) {
        t.net.reply(_path, status: status, json: null);
        final r = await sendMultipart(t.client, _request());
        expect(r.statusCode, status);
        expect(await r.stream.bytesToString(), isEmpty);
      }
    });

    test('a non-JSON error page is returned untouched', () async {
      final t = await _make();
      t.net.reply(_path, status: 502, body: '<html>Bad Gateway</html>');
      final r = await sendMultipart(t.client, _request());
      expect(await r.stream.bytesToString(), '<html>Bad Gateway</html>');
    });

    test('response headers are passed on', () async {
      final t = await _make();
      t.net.reply(_path, headers: {
        'x-trace': ['abc']
      });
      final r = await sendMultipart(t.client, _request());
      expect(r.headers['x-trace'], 'abc');
    });
  });

  group('failures', () {
    test('a transport failure with no IO cause surfaces as the DioException',
        () async {
      final t = await _make();
      t.net.failWith(_path, DioExceptionType.connectionError);
      await expectLater(
          sendMultipart(t.client, _request()), throwsA(isA<DioException>()));
    });

    test('a SocketException inside the DioException is rethrown as itself',
        () async {
      SharedPreferences.setMockInitialValues({});
      final client = DioClient(
        'https://shop.test',
        Dio()..httpClientAdapter = _Failing(const SocketException('offline')),
        loggingInterceptor: LoggingInterceptor(),
        sharedPreferences: await SharedPreferences.getInstance(),
      );
      await expectLater(
          sendMultipart(client, _request()), throwsA(isA<SocketException>()));
    });

    test('an HttpException and a TLS failure also surface as themselves',
        () async {
      for (final cause in <Object>[
        const HttpException('connection closed'),
        const HandshakeException('bad certificate'),
      ]) {
        SharedPreferences.setMockInitialValues({});
        final client = DioClient(
          'https://shop.test',
          Dio()..httpClientAdapter = _Failing(cause),
          loggingInterceptor: LoggingInterceptor(),
          sharedPreferences: await SharedPreferences.getInstance(),
        );
        await expectLater(sendMultipart(client, _request()),
            throwsA(predicate((e) => identical(e, cause))));
      }
    });

    test('an unreadable file fails before anything is sent', () async {
      final t = await _make();
      final request =
          http.MultipartRequest('POST', Uri.parse('https://shop.test$_path'))
            ..files.add(http.MultipartFile('image',
                Stream<List<int>>.error(const FileSystemException('gone')), 3));
      await expectLater(sendMultipart(t.client, request), throwsA(anything));
      expect(t.net.requests, isEmpty);
    });
  });
}

class _Failing implements HttpClientAdapter {
  _Failing(this.cause);
  final Object cause;

  @override
  Future<ResponseBody> fetch(RequestOptions options,
          Stream<List<int>>? requestStream, Future<void>? cancelFuture) =>
      throw DioException(
          requestOptions: options,
          type: DioExceptionType.connectionError,
          error: cause);

  @override
  void close({bool force = false}) {}
}
