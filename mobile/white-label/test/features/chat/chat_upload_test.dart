import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:file_picker/file_picker.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:image_picker/image_picker.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/chat/domain/models/message_body.dart';
import 'package:syriapharmacy/features/chat/domain/repositories/chat_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../../helpers/fake_network.dart';

/// `ChatRepository.sendMessage` sends the chat message as multipart through
/// [DioClient] (API-2). What the old `package:http` request carried (path with
/// the `seller` / `delivery-man` suffix, POST, the text fields `id` then
/// `message`, `media[]` parts for the picked images and videos, `file[]` parts
/// for the picked documents, all `application/octet-stream`, `Bearer <token>`)
/// is pinned here; what the client adds (base headers, timeouts) is pinned too.
/// Only a fake network is used: no test reaches a real host.
const _seller = '${AppConstants.sendMessageUri}seller';
const _deliveryMan = '${AppConstants.sendMessageUri}delivery-man';
const _clientToken = 'tok-client';

// Bytes that cannot be mistaken for multipart markup (no printable text).
const _jpg = [0xFF, 0xD8, 0xFF, 0xE0, 0x00, 0x10, 0x01, 0x02];
const _mp4 = [0x00, 0x00, 0x00, 0x18, 0x66, 0x74, 0x79, 0x70, 0x0D, 0x0A];
const _pdf = [0x25, 0x50, 0x44, 0x46, 0x00, 0xFF, 0x0D, 0x0A, 0x80];

Future<({ChatRepository repo, DioClient client, FakeNetwork net})> _make(
    {String? token = _clientToken}) async {
  SharedPreferences.setMockInitialValues(
      {if (token != null) AppConstants.userLoginToken: token});
  final prefs = await SharedPreferences.getInstance();
  final net = FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: prefs,
  );
  return (repo: ChatRepository(dioClient: client), client: client, net: net);
}

List<String> _fields(RecordedRequest r) =>
    [for (final e in r.multipart.fields) '${e.key}=${e.value}'];

/// The part names in the order they sit in the body.
List<String> _partOrder(RecordedRequest r) => [
      for (final m in RegExp(r'; name="([^"]*)"').allMatches(r.bodyText))
        m.group(1)!
    ];

class _NoRealNetwork extends HttpOverrides {
  @override
  HttpClient createHttpClient(SecurityContext? context) =>
      throw StateError('a test tried to reach the real network');
}

/// An adapter whose every request fails at the transport level with [cause]
/// wrapped in a [DioException], the way Dio's `dart:io` adapter reports it.
class _FailingAdapter implements HttpClientAdapter {
  _FailingAdapter(this.cause);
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

/// A repository whose transport fails with [cause] on every request.
Future<ChatRepository> _failingWith(Object cause) async {
  SharedPreferences.setMockInitialValues({});
  return ChatRepository(
    dioClient: DioClient(
      'https://shop.test',
      Dio()..httpClientAdapter = _FailingAdapter(cause),
      loggingInterceptor: LoggingInterceptor(),
      sharedPreferences: await SharedPreferences.getInstance(),
    ),
  );
}

void main() {
  late Directory tmp;

  setUpAll(() => HttpOverrides.global = _NoRealNetwork());
  tearDownAll(() => HttpOverrides.global = null);
  setUp(() async => tmp = await Directory.systemTemp.createTemp('chat_up_'));
  tearDown(() async {
    if (await tmp.exists()) await tmp.delete(recursive: true);
  });

  /// A picked image or video, as the controller hands it over.
  Future<XFile> media(String name, List<int> bytes) async {
    final f = File('${tmp.path}/$name')..writeAsBytesSync(bytes);
    return XFile(f.path);
  }

  /// A picked document, as `FilePicker(withReadStream: true)` returns it.
  Future<PlatformFile> document(String name, List<int> bytes,
      {String? shownName}) async {
    final f = File('${tmp.path}/$name')..writeAsBytesSync(bytes);
    return PlatformFile(
        path: f.path,
        name: shownName ?? name,
        size: bytes.length,
        readStream: f.openRead());
  }

  group('request', () {
    test('POST to send-message/seller with the client headers', () async {
      final t = await _make();
      await t.repo.sendMessage(
          MessageBody(id: 12, message: 'hello'), 'seller', const [], const []);

      expect(t.net.count(_seller), 1);
      expect(t.net.requests.length, 1);
      final r = t.net.last(_seller);
      expect(r.method, 'POST');
      expect(r.header('Authorization'), 'Bearer $_clientToken');
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
      // Not sent, as before: a JSON Accept can change how the server words an error.
      expect(r.header('Accept'), isNull);
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('X-Client-Id'), isNotNull);
    });

    test('the type is the path suffix: delivery-man goes to its own path',
        () async {
      final t = await _make();
      await t.repo.sendMessage(
          MessageBody(id: 3, message: 'hi'), 'delivery-man', const [], null);

      expect(t.net.count(_deliveryMan), 1);
      expect(t.net.count(_seller), 0);
      expect(t.net.last(_deliveryMan).method, 'POST');
    });

    test('text only: the two fields in the old order (id, message), no files',
        () async {
      final t = await _make();
      await t.repo.sendMessage(
          MessageBody(id: 12, message: 'hello'), 'seller', const [], null);

      final r = t.net.last(_seller);
      expect(_fields(r), ['id=12', 'message=hello']);
      expect(r.multipart.files, isEmpty);
    });

    test('an empty list of documents behaves like none', () async {
      final t = await _make();
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], const []);
      expect(t.net.last(_seller).multipart.files, isEmpty);
    });

    test('a missing message goes out as an empty field, a missing id as "null"',
        () async {
      final t = await _make();
      await t.repo.sendMessage(
          MessageBody(id: null, message: null), 'seller', const [], null);

      expect(_fields(t.net.last(_seller)), ['id=null', 'message=']);
    });

    test('an Arabic message with line breaks and quotes arrives intact',
        () async {
      final t = await _make();
      const text = 'السلام عليكم\nأريد "بانادول" ٢ علبة';
      await t.repo.sendMessage(
          MessageBody(id: 5, message: text), 'seller', const [], null);

      expect(
          t.net.last(_seller).multipart.fieldMap, {'id': '5', 'message': text});
    });

    test('media: one media[] part per picked file, named after the file',
        () async {
      final t = await _make();
      final photo = await media('prescription.jpg', _jpg);
      final clip = await media('IMG 2 (copy).mp4', _mp4);
      await t.repo.sendMessage(
          MessageBody(id: 9, message: 'see'), 'seller', [photo, clip], null);

      final r = t.net.last(_seller);
      expect(_fields(r), ['id=9', 'message=see']);
      expect(r.multipart.files.length, 2);
      final a = r.multipart.files[0];
      expect(a.field, 'media[]');
      expect(a.filename, 'prescription.jpg');
      // `package:http` sent its default; Dio would guess `image/jpeg` here.
      expect(a.contentType, 'application/octet-stream');
      expect(a.bytes, _jpg);
      final b = r.multipart.files[1];
      expect(b.field, 'media[]');
      expect(b.filename, 'IMG 2 (copy).mp4');
      expect(b.contentType, 'application/octet-stream');
      expect(b.bytes, _mp4);
    });

    test('documents: one file[] part each, the picker\'s name, from the stream',
        () async {
      final t = await _make();
      final report = await document('report.pdf', _pdf);
      await t.repo.sendMessage(
          MessageBody(id: 9, message: 'doc'), 'seller', const [], [report]);

      final r = t.net.last(_seller);
      final part = r.multipart.files.single;
      expect(part.field, 'file[]');
      expect(part.filename, 'report.pdf');
      expect(part.contentType, 'application/octet-stream');
      expect(part.bytes, _pdf);
    });

    test('a document name that carries a folder is cut to its basename',
        () async {
      final t = await _make();
      final report = await document('r.pdf', _pdf, shownName: 'inbox/lab.pdf');
      await t.repo.sendMessage(
          MessageBody(id: 9, message: 'doc'), 'seller', const [], [report]);
      expect(t.net.last(_seller).multipart.files.single.filename, 'lab.pdf');
    });

    test('media and documents together: fields, media[]..., file[]... in order',
        () async {
      final t = await _make();
      final photo = await media('a.jpg', _jpg);
      final clip = await media('b.mp4', _mp4);
      final doc1 = await document('c.pdf', _pdf);
      final doc2 = await document('d.pdf', _pdf.reversed.toList());
      await t.repo.sendMessage(MessageBody(id: 4, message: 'all'), 'seller',
          [photo, clip], [doc1, doc2]);

      final r = t.net.last(_seller);
      expect(_partOrder(r),
          ['id', 'message', 'media[]', 'media[]', 'file[]', 'file[]']);
      expect([for (final f in r.multipart.files) '${f.field}:${f.filename}'],
          ['media[]:a.jpg', 'media[]:b.mp4', 'file[]:c.pdf', 'file[]:d.pdf']);
      expect(r.multipart.files[3].bytes, _pdf.reversed.toList());
    });

    test('a larger file is sent whole', () async {
      final t = await _make();
      final big = [for (var i = 0; i < 300000; i++) i % 251];
      final photo = await media('big.jpg', big);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'big'), 'seller', [photo], null);

      expect(t.net.last(_seller).multipart.files.single.bytes, big);
    });

    test('the client\'s 60 s timeouts apply (the old request had none)',
        () async {
      final t = await _make();
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      final o = t.net.last(_seller).options;
      expect(o.connectTimeout, const Duration(seconds: 60));
      expect(o.receiveTimeout, const Duration(seconds: 60));
    });
  });

  group('token', () {
    test('the bearer is the one DioClient holds (the stored login token)',
        () async {
      final t = await _make(token: 'tok-stored');
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(t.net.last(_seller).header('Authorization'), 'Bearer tok-stored');
    });

    test('after a login (updateHeader) the new token goes out', () async {
      final t = await _make(token: null);
      t.client.updateHeader('tok-after-login', null);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(t.net.last(_seller).header('Authorization'),
          'Bearer tok-after-login');
    });

    // The old request read the stored token with `?? ''`, so a signed-out
    // sender went out as an empty bearer. DioClient's base header would say
    // `Bearer null`; the chat upload keeps the empty one.
    test('after the session is cleared the bearer is empty, not "null"',
        () async {
      final t = await _make();
      t.client.clearSession();
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(t.net.last(_seller).header('Authorization'), 'Bearer ');
    });

    test('never signed in (fresh install): an empty bearer, not "null"',
        () async {
      final t = await _make(token: null);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(t.net.last(_seller).header('Authorization'), 'Bearer ');
    });

    test('signed out, the client\'s identification headers still go out',
        () async {
      final t = await _make(token: null);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      final r = t.net.last(_seller);
      expect(r.header('Accept'), isNull);
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('X-Platform'), isNotNull);
      expect(r.header('X-Client-Id'), isNotNull);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
    });

    test('signing in after being signed out sends the new token', () async {
      final t = await _make(token: null);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'a'), 'seller', const [], null);
      t.client.updateHeader('tok-new', null);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'b'), 'seller', const [], null);
      expect(t.net.requests.map((r) => r.header('Authorization')),
          ['Bearer ', 'Bearer tok-new']);
    });

    test('the empty bearer is per request: other calls keep the client headers',
        () async {
      final t = await _make(token: null);
      await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      await t.client.get('/api/v1/customer/info');
      expect(t.net.last('/api/v1/customer/info').header('Authorization'),
          'Bearer null');
    });
  });

  group('answer', () {
    test('200: status and the server\'s exact body reach the controller',
        () async {
      final t = await _make();
      const body = '{"message":"تم إرسال الرسالة","z":1,"a":2}';
      t.net.reply(_seller, body: body, reason: 'OK');

      final res = await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(res, isA<http.StreamedResponse>());
      expect(res.statusCode, 200);
      expect(res.reasonPhrase, 'OK');
      expect(await res.stream.bytesToString(), body);
    });

    test('422 is an answer, not an exception', () async {
      final t = await _make();
      t.net.reply(_seller,
          status: 422,
          reason: 'Unprocessable Entity',
          body: '{"errors":[{"code":"message","message":"Too long"}]}');

      final res = await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(res.statusCode, 422);
      expect(res.reasonPhrase, 'Unprocessable Entity');
      final decoded = jsonDecode(await res.stream.bytesToString());
      expect(decoded['errors'][0]['message'], 'Too long');
    });

    // `package:http` took `contentLength` from the response header (null when
    // the server sent none, e.g. a chunked answer).
    test('contentLength is the header\'s: 0 for an empty 401', () async {
      final t = await _make();
      t.net.reply(_seller, status: 401, json: null, headers: {
        'content-length': ['0']
      });
      final res = await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(res.statusCode, 401);
      expect(res.contentLength, 0);
    });

    test('contentLength is the header\'s for a body, null when none was sent',
        () async {
      final t = await _make();
      const body = '{"message":"ok"}';
      t.net.reply(_seller, body: body, headers: {
        'content-length': ['${utf8.encode(body).length}']
      });
      final sized = await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(sized.contentLength, utf8.encode(body).length);
      expect(await sized.stream.bytesToString(), body);

      t.net.reply(_seller, body: body); // no content-length header
      final unsized = await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(unsized.contentLength, isNull);
      expect(await unsized.stream.bytesToString(), body);
    });

    test('a malformed or negative content-length header is no length',
        () async {
      final t = await _make();
      for (final bad in ['abc', '', '-1']) {
        t.net.reply(_seller, body: '{}', headers: {
          'content-length': [bad]
        });
        final res = await t.repo.sendMessage(
            MessageBody(id: 1, message: 'x'), 'seller', const [], null);
        expect(res.statusCode, 200, reason: 'header "$bad"');
        expect(res.contentLength, isNull, reason: 'header "$bad"');
        expect(await res.stream.bytesToString(), '{}');
      }
    });

    test('the response headers reach the controller (content-type)', () async {
      final t = await _make();
      t.net.reply(_seller, body: '{}');
      final res = await t.repo.sendMessage(
          MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      expect(res.headers['content-type'], startsWith('application/json'));
    });

    test('401 and 500 with an empty body are answers too', () async {
      final t = await _make();
      for (final status in [401, 500]) {
        t.net.reply(_seller, status: status, json: null);
        final res = await t.repo.sendMessage(
            MessageBody(id: 1, message: 'x'), 'seller', const [], null);
        expect(res.statusCode, status);
        expect(await res.stream.bytesToString(), isEmpty);
      }
    });
  });

  group('failures', () {
    test('a transport failure still throws', () async {
      final t = await _make();
      t.net.failWith(_seller, DioExceptionType.connectionError);
      await expectLater(
          t.repo.sendMessage(
              MessageBody(id: 1, message: 'x'), 'seller', const [], null),
          throwsA(isA<DioException>()));
    });

    test('a socket failure is rethrown as the SocketException', () async {
      final repo = await _failingWith(const SocketException('offline'));
      await expectLater(
          repo.sendMessage(
              MessageBody(id: 1, message: 'x'), 'seller', const [], null),
          throwsA(isA<SocketException>()));
    });

    // package:http threw one object that was both a SocketException and a
    // ClientException; nothing in the app catches ClientException, so the
    // underlying SocketException now surfaces as itself.
    test('a refused connection surfaces as the SocketException', () async {
      final repo = await _failingWith(const SocketException('refused'));
      Object? caught;
      try {
        await repo.sendMessage(
            MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      } catch (e) {
        caught = e;
      }
      expect(caught, isA<SocketException>());
      expect((caught! as SocketException).message, 'refused');
    });

    test('the OS error, address and port of a refused connection survive',
        () async {
      final repo = await _failingWith(SocketException('refused',
          osError: const OSError('Connection refused', 111),
          address: InternetAddress.loopbackIPv4,
          port: 443));
      Object? caught;
      try {
        await repo.sendMessage(
            MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      } catch (e) {
        caught = e;
      }
      expect((caught! as SocketException).osError?.errorCode, 111);
      expect((caught as SocketException).address, InternetAddress.loopbackIPv4);
      expect(caught.port, 443);
    });

    test('a dropped connection surfaces as the HttpException', () async {
      final repo = await _failingWith(HttpException('Connection closed',
          uri: Uri.parse('https://shop.test$_seller')));
      Object? caught;
      try {
        await repo.sendMessage(
            MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      } catch (e) {
        caught = e;
      }
      expect(caught, isA<HttpException>());
      expect(caught, isNot(isA<DioException>()));
      expect((caught! as HttpException).message, 'Connection closed');
    });

    test('other IO failures (a TLS handshake) are rethrown as themselves',
        () async {
      final repo = await _failingWith(const HandshakeException('bad cert'));
      Object? caught;
      try {
        await repo.sendMessage(
            MessageBody(id: 1, message: 'x'), 'seller', const [], null);
      } catch (e) {
        caught = e;
      }
      expect(caught, isA<HandshakeException>());
      expect(caught, isNot(isA<http.ClientException>()));
    });

    test('a timeout is a DioException (the 60 s limits are new)', () async {
      final t = await _make();
      t.net.failWith(_seller, DioExceptionType.receiveTimeout);
      await expectLater(
          t.repo.sendMessage(
              MessageBody(id: 1, message: 'x'), 'seller', const [], null),
          throwsA(isA<DioException>()
              .having((e) => e.type, 'type', DioExceptionType.receiveTimeout)));
    });

    test('a picked media file that is gone throws before anything is sent',
        () async {
      final t = await _make();
      final gone = XFile('${tmp.path}/missing.jpg');
      await expectLater(
          t.repo.sendMessage(
              MessageBody(id: 1, message: 'x'), 'seller', [gone], null),
          throwsA(isA<FileSystemException>()));
      expect(t.net.requests, isEmpty);
    });

    test('a null entry in the media list throws before anything is sent',
        () async {
      final t = await _make();
      await expectLater(
          t.repo.sendMessage(
              MessageBody(id: 1, message: 'x'), 'seller', [null], null),
          throwsA(isA<TypeError>()));
      expect(t.net.requests, isEmpty);
    });

    test('a document without a read stream throws before anything is sent',
        () async {
      final t = await _make();
      final noStream = PlatformFile(
          name: 'x.pdf', size: 3, bytes: Uint8List.fromList([1, 2, 3]));
      await expectLater(
          t.repo.sendMessage(
              MessageBody(id: 1, message: 'x'), 'seller', const [], [noStream]),
          throwsA(isA<TypeError>()));
      expect(t.net.requests, isEmpty);
    });
  });
}
