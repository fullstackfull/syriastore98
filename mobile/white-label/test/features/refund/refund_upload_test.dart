import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:image_picker/image_picker.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/refund/domain/repositories/refund_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../../helpers/fake_network.dart';

/// `RefundRepository.refundRequest` sends the refund form as multipart through
/// [DioClient] (API-2). What the old `package:http` request carried (path, POST,
/// the three text fields in this order, one `images[]` part per picture named
/// after the file and typed `image/jpg`, `Bearer <token>`) is pinned here; what
/// the client adds (base headers, timeouts) is pinned too. Only a fake network
/// is used: no test reaches a real host.
const _path = AppConstants.refundRequestUri;
const _clientToken = 'tok-client';

Future<({RefundRepository repo, DioClient client, FakeNetwork net})> _make(
    {String? token = _clientToken,
    String baseUrl = 'https://shop.test'}) async {
  SharedPreferences.setMockInitialValues(
      {if (token != null) AppConstants.userLoginToken: token});
  final prefs = await SharedPreferences.getInstance();
  final net = FakeNetwork();
  final client = DioClient(
    baseUrl,
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: prefs,
  );
  return (repo: RefundRepository(dioClient: client), client: client, net: net);
}

List<String> _fields(RecordedRequest r) =>
    [for (final e in r.multipart.fields) '${e.key}=${e.value}'];

/// The raw header lines of every part, in wire order. [parseMultipart] keeps
/// only name, filename and content type, so what a text part declares (the old
/// `package:http` typed a non-ASCII value) is read from the bytes here. The
/// body is decoded as latin1, one character per byte, which loses nothing.
List<List<String>> _partHeaders(RecordedRequest r) {
  final boundary = RegExp(r'boundary=([^;]+)')
      .firstMatch(r.header('Content-Type')!)!
      .group(1)!;
  final pieces = latin1.decode(r.body).split('--$boundary');
  return [
    for (final piece in pieces.sublist(1, pieces.length - 1))
      piece.substring(2, piece.indexOf('\r\n\r\n')).split('\r\n'),
  ];
}

const _reason = 'content-disposition: form-data; name="refund_reason"';

class _NoRealNetwork extends HttpOverrides {
  @override
  HttpClient createHttpClient(SecurityContext? context) =>
      throw StateError('a test tried to reach the real network');
}

class _SocketFailure implements HttpClientAdapter {
  @override
  Future<ResponseBody> fetch(RequestOptions options,
          Stream<List<int>>? requestStream, Future<void>? cancelFuture) =>
      throw DioException(
          requestOptions: options,
          type: DioExceptionType.connectionError,
          error: const SocketException('offline'));

  @override
  void close({bool force = false}) {}
}

void main() {
  late Directory tmp;

  setUpAll(() => HttpOverrides.global = _NoRealNetwork());
  tearDownAll(() => HttpOverrides.global = null);
  setUp(() async => tmp = await Directory.systemTemp.createTemp('refund_up_'));
  tearDown(() async {
    if (await tmp.exists()) await tmp.delete(recursive: true);
  });

  Future<XFile> picture(String name, List<int> bytes) async {
    final file = File('${tmp.path}/$name')..writeAsBytesSync(bytes);
    return XFile(file.path);
  }

  group('request', () {
    test('POST to the refund-store path with the client headers', () async {
      final t = await _make();
      await t.repo.refundRequest(42, 12.5, 'damaged box', []);

      expect(t.net.count(_path), 1);
      final r = t.net.last(_path);
      expect(r.method, 'POST');
      // The host is the client's base URL (the app registers it with
      // AppConstants.baseUrl, which the old request prefixed by hand).
      expect(r.options.uri.toString(), 'https://shop.test$_path');
      expect(r.header('Authorization'), 'Bearer $_clientToken');
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
      // Not sent, as before: a JSON Accept can change how the server words an error.
      expect(r.header('Accept'), isNull);
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('X-Client-Id'), isNotNull);
    });

    test('the three text fields in the old order, no file when none picked',
        () async {
      final t = await _make();
      await t.repo.refundRequest(42, 12.5, 'العلبة تالفة', []);

      final r = t.net.last(_path);
      expect(_fields(r), [
        'order_details_id=42',
        'amount=12.5',
        'refund_reason=العلبة تالفة',
      ]);
      expect(r.multipart.files, isEmpty);
    });

    test('numbers are written with toString, nulls as the word null', () async {
      final t = await _make();
      await t.repo.refundRequest(7, 100.0, 'r', []);
      expect(_fields(t.net.last(_path)),
          ['order_details_id=7', 'amount=100.0', 'refund_reason=r']);

      await t.repo.refundRequest(null, null, 'r', []);
      expect(_fields(t.net.last(_path)),
          ['order_details_id=null', 'amount=null', 'refund_reason=r']);
    });

    test('each picture is an images[] part named after the file, image/jpg',
        () async {
      final bytes = [for (var i = 0; i < 256; i++) i, 0xFF, 0xD8, 0x00, 0x0D];
      final other = [1, 2, 3, 4, 5];
      final t = await _make();
      final files = [
        await picture('front.jpg', bytes),
        await picture('Back Side.PNG', other),
        await picture('no-extension', [9]),
      ];
      await t.repo.refundRequest(42, 12.5, 'damaged', files);

      final r = t.net.last(_path);
      final parts = r.multipart.files;
      expect(parts.map((p) => p.field), everyElement('images[]'));
      expect(parts.map((p) => p.filename),
          ['front.jpg', 'Back Side.PNG', 'no-extension']);
      // `package:http` was told image/jpg whatever the extension is; Dio would
      // otherwise guess from the name (image/png) or fall back to octet-stream.
      expect(parts.map((p) => p.contentType), everyElement('image/jpg'));
      expect(parts[0].bytes, bytes);
      expect(parts[1].bytes, other);
      expect(parts[2].bytes, [9]);
      expect(_fields(r), [
        'order_details_id=42',
        'amount=12.5',
        'refund_reason=damaged',
      ]);
    });

    test('a picture held in memory is sent from readAsBytes, named by its path',
        () async {
      final t = await _make();
      final inMemory = XFile.fromData(Uint8List.fromList([5, 6, 7]),
          path: '${tmp.path}/not-on-disk.jpg');
      await t.repo.refundRequest(42, 12.5, 'damaged', [inMemory]);

      final part = t.net.last(_path).multipart.files.single;
      expect(part.field, 'images[]');
      expect(part.filename, 'not-on-disk.jpg');
      expect(part.bytes, [5, 6, 7]);
    });

    test('the client\'s 60 s timeouts apply (the old request had none)',
        () async {
      final t = await _make();
      await t.repo.refundRequest(42, 12.5, 'damaged', []);
      final o = t.net.last(_path).options;
      expect(o.connectTimeout, const Duration(seconds: 60));
      expect(o.receiveTimeout, const Duration(seconds: 60));
    });
  });

  group('wire format', () {
    test('a non-ASCII reason is typed text/plain utf-8 and binary, as before',
        () async {
      final t = await _make();
      await t.repo.refundRequest(42, 12.5, 'العلبة تالفة', []);

      expect(_partHeaders(t.net.last(_path)), [
        ['content-disposition: form-data; name="order_details_id"'],
        ['content-disposition: form-data; name="amount"'],
        [
          _reason,
          'content-type: text/plain; charset=utf-8',
          'content-transfer-encoding: binary',
        ],
      ]);
    });

    test(
        'an empty reason is typed too (package:http wants one ASCII character)',
        () async {
      final t = await _make();
      await t.repo.refundRequest(42, 12.5, '', []);

      expect(_partHeaders(t.net.last(_path)).last, [
        _reason,
        'content-type: text/plain; charset=utf-8',
        'content-transfer-encoding: binary',
      ]);
      expect(t.net.last(_path).multipart.allOf('refund_reason'), ['']);
    });

    test('an ASCII reason, like the other text fields, has no extra headers',
        () async {
      final t = await _make();
      await t.repo.refundRequest(42, 12.5, 'damaged\r\nbox', []);

      expect(_partHeaders(t.net.last(_path)), [
        ['content-disposition: form-data; name="order_details_id"'],
        ['content-disposition: form-data; name="amount"'],
        [_reason],
      ]);
    });

    test('parts go out as fields, reason, then one images[] per picture',
        () async {
      final t = await _make();
      final files = [
        await picture('a.jpg', [1, 2]),
        await picture('b.png', [3]),
      ];
      for (final reason in ['damaged', 'العلبة تالفة']) {
        await t.repo.refundRequest(42, 12.5, reason, files);
        final parts = _partHeaders(t.net.last(_path));
        String disposition(List<String> p) =>
            p.firstWhere((h) => h.startsWith('content-disposition'));
        expect(
            parts.map((p) =>
                RegExp(r'name="([^"]*)"').firstMatch(disposition(p))![1]),
            [
              'order_details_id',
              'amount',
              'refund_reason',
              'images[]',
              'images[]',
            ],
            reason: reason);
        // Only a picture carries a filename, so the server reads the reason as
        // a plain field whichever way it is typed.
        expect(parts.map((p) => disposition(p).contains('filename=')),
            [false, false, false, true, true],
            reason: reason);
        expect(parts[3], [
          'content-type: image/jpg',
          'content-disposition: form-data; name="images[]"; filename="a.jpg"',
        ]);
      }
    });

    test('reasons come through byte for byte, whatever they contain', () async {
      final t = await _make();
      const reasons = [
        'plain',
        'العلبة تالفة',
        'line one\nline two',
        'line one\r\nline two',
        'lone\rcarriage return',
        'تالف 😀 damaged',
        'say "damaged" and \\"quoted\\"',
        '--dio-boundary-0000000000\r\n--',
        'ends with a newline\n',
        'نهاية\r\n',
        '',
      ];
      for (final reason in reasons) {
        await t.repo.refundRequest(42, 12.5, reason, []);
        expect(t.net.last(_path).multipart.allOf('refund_reason'), [reason],
            reason: 'reason: ${jsonEncode(reason)}');
        expect(t.net.last(_path).multipart.fieldMap['amount'], '12.5');
      }
    });

    test('a base URL with a trailing slash still gives a single slash',
        () async {
      // The old request glued baseUrl and path by hand (// after the host);
      // like every other DioClient call it now goes out normalised.
      final t = await _make(baseUrl: 'https://shop.test/');
      await t.repo.refundRequest(42, 12.5, 'damaged', []);
      expect(
          t.net.last(_path).options.uri.toString(), 'https://shop.test$_path');
    });

    test('pictures arrive byte for byte', () async {
      final t = await _make();
      final a = await picture('a.jpg', [1, 2, 3]);
      final b = await picture('b.jpg', [4]);
      await t.repo.refundRequest(42, 12.5, 'damaged', [a, b]);

      expect(t.net.last(_path).multipart.files.map((p) => p.bytes), [
        [1, 2, 3],
        [4]
      ]);
    });
  });

  group('token', () {
    test('signed out, the Authorization is an empty bearer, as before',
        () async {
      final t = await _make(token: null);
      await t.repo.refundRequest(42, 12.5, 'damaged', []);
      expect(t.net.last(_path).header('Authorization'), 'Bearer ');
    });

    test('the bearer is the DioClient\'s token', () async {
      final t = await _make(token: 'tok-stored');
      await t.repo.refundRequest(42, 12.5, 'damaged', []);
      expect(t.net.last(_path).header('Authorization'), 'Bearer tok-stored');
    });

    test('after a login (updateHeader) the new token goes out', () async {
      final t = await _make(token: null);
      t.client.updateHeader('tok-after-login', null);
      await t.repo.refundRequest(42, 12.5, 'damaged', []);
      expect(
          t.net.last(_path).header('Authorization'), 'Bearer tok-after-login');
    });
  });

  group('answer', () {
    test('200: status and the server\'s exact body reach the controller',
        () async {
      final t = await _make();
      const body = '{"message":"تم طلب الاسترجاع","z":1,"a":2}';
      t.net.reply(_path, body: body, reason: 'OK');

      final res = await t.repo.refundRequest(42, 12.5, 'damaged', []);
      expect(res.statusCode, 200);
      expect(res.reasonPhrase, 'OK');
      expect(await res.stream.bytesToString(), body);
    });

    test('422 is an answer, not an exception', () async {
      final t = await _make();
      t.net.reply(_path,
          status: 422,
          reason: 'Unprocessable Entity',
          body: '{"errors":[{"code":"refund_reason","message":"Required"}]}');

      final res = await t.repo.refundRequest(42, 12.5, '', []);
      expect(res.statusCode, 422);
      expect(res.reasonPhrase, 'Unprocessable Entity');
      final decoded = jsonDecode(await res.stream.bytesToString());
      expect(decoded['errors'][0]['message'], 'Required');
    });

    test('302, 401 and 500 with an empty body are answers too', () async {
      final t = await _make();
      for (final status in [302, 401, 500]) {
        t.net.reply(_path, status: status, json: null);
        final res = await t.repo.refundRequest(42, 12.5, 'damaged', []);
        expect(res.statusCode, status);
        expect(await res.stream.bytesToString(), isEmpty);
      }
    });
  });

  group('failures', () {
    test('a transport failure still throws', () async {
      final t = await _make();
      t.net.failWith(_path, DioExceptionType.connectionError);
      await expectLater(t.repo.refundRequest(42, 12.5, 'damaged', []),
          throwsA(isA<DioException>()));
    });

    test('a socket failure is rethrown as the SocketException', () async {
      final t = await _make();
      final repo = RefundRepository(
        dioClient: DioClient(
          'https://shop.test',
          Dio()..httpClientAdapter = _SocketFailure(),
          loggingInterceptor: LoggingInterceptor(),
          sharedPreferences: await SharedPreferences.getInstance(),
        ),
      );
      await expectLater(repo.refundRequest(42, 12.5, 'damaged', []),
          throwsA(isA<SocketException>()));
      expect(t.net.requests, isEmpty);
    });

    test('a picture that is gone throws before anything is sent', () async {
      final t = await _make();
      final present = await picture('ok.jpg', [1]);
      final gone = XFile('${tmp.path}/missing.jpg');
      await expectLater(
          t.repo.refundRequest(42, 12.5, 'damaged', [present, gone]),
          throwsA(isA<FileSystemException>()));
      expect(t.net.requests, isEmpty);
    });

    test('a null entry in the picture list throws before anything is sent',
        () async {
      final t = await _make();
      await expectLater(t.repo.refundRequest(42, 12.5, 'damaged', [null]),
          throwsA(isA<TypeError>()));
      expect(t.net.requests, isEmpty);
    });
  });
}
