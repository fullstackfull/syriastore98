import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:image_picker/image_picker.dart';
import 'package:path/path.dart' show basename;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/support/domain/models/support_ticket_body.dart';
import 'package:syriapharmacy/features/support/domain/repositories/support_ticket_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../../helpers/fake_network.dart';

/// `SupportTicketRepository.createNewSupportTicket` and `sendReply` used to send
/// their multipart requests with `package:http` (no base headers, no timeouts,
/// token read through `Provider.of<AuthController>(Get.context!)`). They now go
/// through [DioClient] (API-2), with the body still encoded by `package:http`.
/// These tests pin what each request carries and what each answer is, against a
/// scripted network: nothing here reaches a real host.
const _create = AppConstants.supportTicketUri;
const _replyBase = AppConstants.supportTicketReplyUri;
const _ticketId = '42';
const _reply = '$_replyBase$_ticketId';

// Binary on purpose: a JPEG-looking header, a NUL, CRLF and "--" inside.
const _bytesA = [0xFF, 0xD8, 0xFF, 0xE0, 0x00, 13, 10, 45, 45, 1, 2, 3];
const _bytesB = [1, 2, 3, 4, 5];

late Directory _tmp;

XFile _image(String name, List<int> bytes) {
  final file = File('${_tmp.path}/$name')..writeAsBytesSync(bytes);
  return XFile(file.path);
}

Future<({SupportTicketRepository repo, DioClient client, FakeNetwork net})>
    _make({Map<String, Object> prefs = const {}}) async {
  SharedPreferences.setMockInitialValues(prefs);
  final net = FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: await SharedPreferences.getInstance(),
  );
  return (
    repo: SupportTicketRepository(dioClient: client),
    client: client,
    net: net
  );
}

SupportTicketBody _body() => SupportTicketBody(
      'Website problem',
      'الدفع لا يعمل', // non-ASCII must survive untouched
      'Checkout fails at step 3, order #1001 -- see photo',
      'urgent',
    );

List<String> _fields(RecordedRequest r) =>
    [for (final e in r.multipart.fields) '${e.key}=${e.value}'];

/// The helper parser reads part headers as Latin-1; a non-ASCII filename was
/// written as UTF-8 bytes, so compare against the same bytes read that way.
String _asSeenByParser(String s) => latin1.decode(utf8.encode(s));

/// The header names that really go out. Dio's IO adapter skips a header whose
/// value is null; that is how a base header is switched off for one request.
Set<String> _onWire(RecordedRequest r) => {
      for (final e in r.options.headers.entries)
        if (e.value != null) e.key.toLowerCase()
    };

String _boundaryOf(String contentType) =>
    RegExp(r'boundary=([^;]+)').firstMatch(contentType)!.group(1)!;

/// The raw header block of every part, in order. The body is read as Latin-1 so
/// binary content cannot confuse the split.
List<String> _partHeaders(RecordedRequest r) {
  final text = latin1.decode(r.body);
  return [
    for (final part
        in text.split('--${_boundaryOf(r.header('content-type')!)}').skip(1))
      if (!part.startsWith('--')) part.substring(2, part.indexOf('\r\n\r\n'))
  ];
}

/// [body] with its (random) boundary replaced, as Latin-1 text, so two bodies
/// compare byte for byte.
String _withoutBoundary(List<int> body, String contentType) =>
    latin1.decode(body).replaceAll(_boundaryOf(contentType), '<boundary>');

/// The request as the code before API-2 built it (copied from the repository's
/// history, only the token and the URL left out): `package:http` encodes the
/// body. This is the oracle for what the server used to receive.
Future<({List<int> body, int? length, String contentType})> _former(
    Map<String, String> fields, List<XFile?> file) async {
  final request =
      http.MultipartRequest('POST', Uri.parse('https://shop.test/former'));
  for (int i = 0; i < file.length; i++) {
    final list = await file[i]!.readAsBytes();
    request.files.add(http.MultipartFile(
        'image[]', file[i]!.readAsBytes().asStream(), list.length,
        filename: basename(file[i]!.path),
        contentType: http.MediaType('image', 'jpg')));
  }
  request.fields.addAll(fields);
  final body = await request.finalize().toBytes();
  return (
    body: body,
    length: request.contentLength,
    contentType: request.headers['content-type']!
  );
}

/// A repository over a network that fails every request with [error] wrapped
/// in a [DioException], the way Dio's IO adapter reports a socket failure.
Future<SupportTicketRepository> _failingWith(Object error) async {
  SharedPreferences.setMockInitialValues({});
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = _Failing(error),
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: await SharedPreferences.getInstance(),
  );
  return SupportTicketRepository(dioClient: client);
}

void main() {
  setUp(
      () => _tmp = Directory.systemTemp.createTempSync('support_upload_test'));
  tearDown(() {
    if (_tmp.existsSync()) _tmp.deleteSync(recursive: true);
  });

  group('createNewSupportTicket', () {
    test('posts to the create path with the client\'s token and base headers',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo.createNewSupportTicket(_body(), []);

      expect(t.net.count(_create), 1);
      expect(t.net.requests, hasLength(1));
      final r = t.net.last(_create);
      expect(r.method, 'POST');
      expect(r.header('Authorization'), 'Bearer tok-1');
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('X-Platform'), 'android');
      expect(r.header('X-Client-Id'), matches(RegExp(r'^[0-9a-f]{32}$')));
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
      expect(r.options.baseUrl, 'https://shop.test');
    });

    test('sends exactly type, subject, description, priority, in that order',
        () async {
      final t = await _make();
      await t.repo.createNewSupportTicket(_body(), []);
      final r = t.net.last(_create);

      expect(_fields(r), [
        'type=Website problem',
        'subject=الدفع لا يعمل',
        'description=Checkout fails at step 3, order #1001 -- see photo',
        'priority=urgent',
      ]);
      expect(r.multipart.files, isEmpty);
    });

    test('a missing value is sent as an empty string, as before', () async {
      final t = await _make();
      await t.repo.createNewSupportTicket(SupportTicketBody.fromJson({}), []);
      expect(_fields(t.net.last(_create)),
          ['type=', 'subject=', 'description=', 'priority=']);
    });

    test('sends every picked image as an image[] part, in order, as image/jpg',
        () async {
      final t = await _make();
      final a = _image('IMG_0001.jpg', _bytesA);
      // A PNG on disk is still labelled image/jpg: the former code never looked
      // at the extension.
      final b = _image('scan 2.png', _bytesB);
      await t.repo.createNewSupportTicket(_body(), [a, b]);
      final parts = t.net.last(_create).multipart.files;

      expect(parts, hasLength(2));
      expect(parts.map((p) => p.field), ['image[]', 'image[]']);
      expect(parts.map((p) => p.filename), ['IMG_0001.jpg', 'scan 2.png']);
      expect(parts.map((p) => p.contentType), ['image/jpg', 'image/jpg']);
      expect(parts[0].bytes, _bytesA);
      expect(parts[1].bytes, _bytesB);
      // The text fields are unchanged by the files.
      expect(_fields(t.net.last(_create)).length, 4);
    });

    test('the filename is the file\'s basename, whatever its characters',
        () async {
      final t = await _make();
      final f = _image('وصفة طبية.jpg', _bytesB);
      await t.repo.createNewSupportTicket(_body(), [f]);
      expect(t.net.last(_create).multipart.files.single.filename,
          _asSeenByParser('وصفة طبية.jpg'));
    });

    test('a success answer keeps the status and the server\'s exact body',
        () async {
      final t = await _make();
      const body = '{"message":"تم","z":1,"a":2}'; // key order, non-ASCII
      t.net.reply(_create, body: body);
      final r = await t.repo.createNewSupportTicket(_body(), []);
      expect(r.statusCode, 200);
      expect(await r.stream.bytesToString(), body);
    });

    test('an error status is an answer, not an exception', () async {
      final t = await _make();
      t.net.reply(_create,
          status: 422,
          reason: 'Unprocessable Entity',
          body:
              '{"errors":[{"code":"subject","message":"Subject is required"}]}');
      final r = await t.repo.createNewSupportTicket(_body(), []);
      expect(r.statusCode, 422);
      expect(r.reasonPhrase, 'Unprocessable Entity');
      expect(jsonDecode(await r.stream.bytesToString())['errors'][0]['message'],
          'Subject is required');
    });

    test('a 401 answer is returned too (the controller decides)', () async {
      final t = await _make();
      t.net.reply(_create, status: 401, body: '{"message":"Unauthenticated."}');
      final r = await t.repo.createNewSupportTicket(_body(), []);
      expect(r.statusCode, 401);
    });

    test('a transport failure still throws, and nothing is sent', () async {
      final t = await _make();
      t.net.failWith(_create, DioExceptionType.connectionError);
      await expectLater(t.repo.createNewSupportTicket(_body(), []),
          throwsA(isA<DioException>()));
    });

    test('an offline SocketException is thrown as itself', () async {
      final repo = await _failingWith(const SocketException('offline'));
      await expectLater(repo.createNewSupportTicket(_body(), []),
          throwsA(isA<SocketException>()));
    });

    test('an unreadable picked file fails before anything is sent', () async {
      final t = await _make();
      final missing = XFile('${_tmp.path}/gone.jpg');
      await expectLater(t.repo.createNewSupportTicket(_body(), [missing]),
          throwsA(isA<FileSystemException>()));
      expect(t.net.requests, isEmpty);
    });
  });

  group('sendReply', () {
    test('posts to the reply path of the ticket with token and base headers',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-2'});
      await t.repo.sendReply(_ticketId, 'Thanks, any news?', []);

      expect(t.net.requests, hasLength(1));
      expect(t.net.count(_reply), 1);
      final r = t.net.last(_reply);
      expect(r.path, '/api/v1/customer/support-ticket/reply/$_ticketId');
      expect(r.method, 'POST');
      expect(r.header('Authorization'), 'Bearer tok-2');
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
    });

    test('sends exactly one text field: message', () async {
      final t = await _make();
      await t.repo.sendReply(_ticketId, 'شكرا, thanks -- 100%', []);
      final r = t.net.last(_reply);
      expect(_fields(r), ['message=شكرا, thanks -- 100%']);
      expect(r.multipart.files, isEmpty);
    });

    test('an empty message with an image is still sent as an empty field',
        () async {
      final t = await _make();
      await t.repo.sendReply(_ticketId, '', [_image('IMG_0002.jpg', _bytesA)]);
      final r = t.net.last(_reply);
      expect(_fields(r), ['message=']);
      expect(r.multipart.files.single.bytes, _bytesA);
    });

    test('sends every picked image as an image[] part, in order, as image/jpg',
        () async {
      final t = await _make();
      final a = _image('IMG_0003.jpeg', _bytesA);
      final b = _image('shot.png', _bytesB);
      await t.repo.sendReply(_ticketId, 'see attached', [a, b]);
      final parts = t.net.last(_reply).multipart.files;

      expect(parts, hasLength(2));
      expect(parts.map((p) => p.field), ['image[]', 'image[]']);
      expect(parts.map((p) => p.filename), ['IMG_0003.jpeg', 'shot.png']);
      expect(parts.map((p) => p.contentType), ['image/jpg', 'image/jpg']);
      expect(parts[0].bytes, _bytesA);
      expect(parts[1].bytes, _bytesB);
      expect(_fields(t.net.last(_reply)), ['message=see attached']);
    });

    test('a success answer keeps the status and the server\'s exact body',
        () async {
      final t = await _make();
      const body = '{"message":"Reply sent","b":1,"a":2}';
      t.net.reply(_reply, body: body);
      final r = await t.repo.sendReply(_ticketId, 'hi', []);
      expect(r.statusCode, 200);
      expect(await r.stream.bytesToString(), body);
    });

    test('an error status is an answer, not an exception', () async {
      final t = await _make();
      t.net.reply(_reply,
          status: 422,
          reason: 'Unprocessable Entity',
          body: '{"errors":[{"code":"message","message":"Required"}]}');
      final r = await t.repo.sendReply(_ticketId, '', []);
      expect(r.statusCode, 422);
      expect(r.reasonPhrase, 'Unprocessable Entity');
      expect(await r.stream.bytesToString(), contains('Required'));
    });

    test('a transport failure still throws', () async {
      final t = await _make();
      t.net.failWith(_reply, DioExceptionType.connectionError);
      await expectLater(
          t.repo.sendReply(_ticketId, 'hi', []), throwsA(isA<DioException>()));
    });

    test('an offline SocketException is thrown as itself', () async {
      final repo = await _failingWith(const SocketException('offline'));
      await expectLater(
          repo.sendReply(_ticketId, 'hi', []), throwsA(isA<SocketException>()));
    });

    test('an unreadable picked file fails before anything is sent', () async {
      final t = await _make();
      final missing = XFile('${_tmp.path}/gone.jpg');
      await expectLater(t.repo.sendReply(_ticketId, 'hi', [missing]),
          throwsA(isA<FileSystemException>()));
      expect(t.net.requests, isEmpty);
    });
  });

  // The token is the DioClient's (no BuildContext any more). A customer
  // without one goes out as the former code sent them: an empty bearer, not the
  // client's base header for every other call, which would say "Bearer null".
  group('the token is the DioClient\'s', () {
    test('a guest sends an empty bearer, as before', () async {
      final t = await _make();
      await t.repo.createNewSupportTicket(_body(), []);
      await t.repo.sendReply(_ticketId, 'hi', []);
      expect(t.net.last(_create).header('Authorization'), 'Bearer ');
      expect(t.net.last(_reply).header('Authorization'), 'Bearer ');
    });

    test('an empty stored token is the same as none', () async {
      final t = await _make();
      t.client.updateHeader('', null);
      await t.repo.sendReply(_ticketId, 'hi', []);
      expect(t.net.last(_reply).header('Authorization'), 'Bearer ');
    });

    test('the override is for these requests only', () async {
      final t = await _make();
      await t.repo.sendReply(_ticketId, 'hi', []);
      await t.client.get('/api/v1/customer/info');
      expect(t.net.last('/api/v1/customer/info').header('Authorization'),
          'Bearer null');
    });

    test('a login after construction (updateHeader) is picked up', () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'old'});
      t.client.updateHeader('fresh', null);
      await t.repo.createNewSupportTicket(_body(), []);
      await t.repo.sendReply(_ticketId, 'hi', []);
      expect(t.net.last(_create).header('Authorization'), 'Bearer fresh');
      expect(t.net.last(_reply).header('Authorization'), 'Bearer fresh');
    });

    test('after clearSession the next upload goes out like a guest\'s',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-3'});
      t.client.clearSession();
      await t.repo.sendReply(_ticketId, 'hi', []);
      expect(t.net.last(_reply).header('Authorization'), 'Bearer ');
    });
  });

  // What the former package:http request put on the wire, and so what the
  // server can see. Only the transport moved (DioClient: base headers,
  // timeouts, logging, TLS policy); the body is still encoded by package:http.
  group('the request on the wire', () {
    test('carries the token, the framing and the four base headers - no more',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo
          .createNewSupportTicket(_body(), [_image('IMG_0001.jpg', _bytesA)]);
      await t.repo.sendReply(_ticketId, 'hi', []);
      const expected = {
        'authorization',
        'content-type',
        'content-length',
        'lang',
        'x-platform',
        'x-app-version',
        'x-client-id',
      };
      expect(_onWire(t.net.last(_create)), expected);
      expect(_onWire(t.net.last(_reply)), expected);
    });

    test('sends no Accept header (the former request had none)', () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo.createNewSupportTicket(_body(), []);
      await t.repo.sendReply(_ticketId, 'hi', []);
      expect(_onWire(t.net.last(_create)), isNot(contains('accept')));
      expect(_onWire(t.net.last(_reply)), isNot(contains('accept')));
      // ... while every other DioClient request still sends it.
      await t.client.get('/api/v1/customer/info');
      expect(t.net.last('/api/v1/customer/info').header('Accept'),
          'application/json');
    });

    test('the content type is multipart with a package:http style boundary',
        () async {
      final t = await _make();
      await t.repo.createNewSupportTicket(_body(), []);
      await t.repo.sendReply(_ticketId, 'hi', []);
      for (final r in [t.net.last(_create), t.net.last(_reply)]) {
        expect(
            r.header('Content-Type'),
            matches(RegExp(
                r'^multipart/form-data; boundary=dart-http-boundary-[^;\s]{51}$')));
      }
    });

    test('a text field with non-ASCII characters says so in its part headers',
        () async {
      final t = await _make();
      await t.repo.createNewSupportTicket(_body(), []);
      expect(_partHeaders(t.net.last(_create)), [
        'content-disposition: form-data; name="type"',
        'content-disposition: form-data; name="subject"\r\n'
            'content-type: text/plain; charset=utf-8\r\n'
            'content-transfer-encoding: binary',
        'content-disposition: form-data; name="description"',
        'content-disposition: form-data; name="priority"',
      ]);
      await t.repo.sendReply(_ticketId, 'شكرا', []);
      expect(_partHeaders(t.net.last(_reply)), [
        'content-disposition: form-data; name="message"\r\n'
            'content-type: text/plain; charset=utf-8\r\n'
            'content-transfer-encoding: binary',
      ]);
    });

    test('a file part lists content-type before content-disposition', () async {
      final t = await _make();
      final a = _image('IMG_0001.jpg', _bytesA);
      await t.repo.createNewSupportTicket(_body(), [a]);
      await t.repo.sendReply(_ticketId, 'see', [a]);
      const file = 'content-type: image/jpg\r\n'
          'content-disposition: form-data; name="image[]"; '
          'filename="IMG_0001.jpg"';
      expect(_partHeaders(t.net.last(_create)).last, file);
      expect(_partHeaders(t.net.last(_reply)).last, file);
    });

    test('the create body is byte for byte what package:http made of it',
        () async {
      final t = await _make();
      final files = [
        _image('IMG_0001.jpg', _bytesA),
        _image('وصفة "طبية".png', _bytesB),
      ];
      final b = _body();
      await t.repo.createNewSupportTicket(b, files);
      final sent = t.net.last(_create);
      final former = await _former({
        'type': b.type ?? '',
        'subject': b.subject ?? '',
        'description': b.description ?? '',
        'priority': b.priority ?? '',
      }, files);

      expect(_withoutBoundary(sent.body, sent.header('content-type')!),
          _withoutBoundary(former.body, former.contentType));
      expect(sent.body.length, former.body.length);
      expect(sent.header('content-length'), '${former.length}');
    });

    test('the reply body is byte for byte what package:http made of it',
        () async {
      final t = await _make();
      final files = [_image('shot.png', _bytesA), _image('b.jpg', _bytesB)];
      await t.repo.sendReply(_ticketId, 'شكرا, thanks -- 100%', files);
      final sent = t.net.last(_reply);
      final former = await _former({'message': 'شكرا, thanks -- 100%'}, files);

      expect(_withoutBoundary(sent.body, sent.header('content-type')!),
          _withoutBoundary(former.body, former.contentType));
      expect(sent.header('content-length'), '${former.length}');
    });

    test('without images the body is still the one package:http made',
        () async {
      final t = await _make();
      await t.repo.sendReply(_ticketId, 'hi', []);
      final sent = t.net.last(_reply);
      final former = await _former({'message': 'hi'}, []);
      expect(_withoutBoundary(sent.body, sent.header('content-type')!),
          _withoutBoundary(former.body, former.contentType));
    });
  });

  // The controllers read `statusCode`; the rest of the former response is kept
  // as well, so nothing that reads it can tell the difference.
  group('the answer', () {
    test('is the server\'s own bytes, untouched (even if not valid UTF-8)',
        () async {
      final t = await _make();
      const raw = [0xFF, 0xFE, 0x41, 0xC3, 0x28, 0x00];
      t.net.replyBytes(_create, raw);
      t.net.replyBytes(_reply, raw);
      final c = await t.repo.createNewSupportTicket(_body(), []);
      final r = await t.repo.sendReply(_ticketId, 'hi', []);
      expect(await c.stream.toBytes(), raw);
      expect(await r.stream.toBytes(), raw);
    });

    test('carries the content length the server announced', () async {
      final t = await _make();
      t.net.reply(_create, body: '{"a":1}', headers: {
        'content-length': ['7']
      });
      final r = await t.repo.createNewSupportTicket(_body(), []);
      expect(r.contentLength, 7);
    });

    test('has no content length when the server announced none', () async {
      final t = await _make();
      t.net.reply(_reply, body: '{"a":1}', headers: {
        'content-length': ['-1']
      });
      final r = await t.repo.sendReply(_ticketId, 'hi', []);
      expect(r.contentLength, isNull);
    });

    test('knows the request it answers', () async {
      final t = await _make();
      final c = await t.repo.createNewSupportTicket(_body(), []);
      final r = await t.repo.sendReply(_ticketId, 'hi', []);
      expect(c.request, isA<http.MultipartRequest>());
      expect(c.request!.method, 'POST');
      // The request keeps the path it was built with; the client's base URL
      // supplies the host.
      expect(c.request!.url, Uri.parse(_create));
      expect(r.request!.url, Uri.parse(_reply));
    });

    test('keeps the status, reason phrase and headers of an error answer',
        () async {
      final t = await _make();
      t.net.reply(_reply, status: 401, reason: 'Unauthorized', body: '{}');
      final r = await t.repo.sendReply(_ticketId, 'hi', []);
      expect(r.statusCode, 401);
      expect(r.reasonPhrase, 'Unauthorized');
      expect(r.headers['content-type'], contains('application/json'));
    });
  });

  // package:http threw a private type that is both a ClientException and a
  // SocketException for a refused connection, and a ClientException for an
  // HttpException; anything else (TLS) came through as itself. The timeouts
  // are new on purpose: Dio applies the client's 60 s.
  group('transport failures', () {
    test('a SocketException surfaces as itself, with its details', () async {
      final repo = await _failingWith(const SocketException('refused',
          port: 443, osError: OSError('Connection refused', 111)));
      Object? caught;
      try {
        await repo.createNewSupportTicket(_body(), []);
      } catch (e) {
        caught = e;
      }
      expect(caught, isA<SocketException>());
      final asSocket = caught! as SocketException;
      expect(asSocket.message, 'refused');
      expect(asSocket.port, 443);
      expect(asSocket.osError?.errorCode, 111);
    });

    test('the reply upload fails the same way', () async {
      final repo = await _failingWith(const SocketException('refused'));
      await expectLater(
          repo.sendReply(_ticketId, 'hi', []), throwsA(isA<SocketException>()));
    });

    test('an HttpException surfaces as itself, with its message and uri',
        () async {
      final uri = Uri.parse('https://shop.test/closed');
      final repo = await _failingWith(
          HttpException('Connection closed before full header', uri: uri));
      Object? caught;
      try {
        await repo.sendReply(_ticketId, 'hi', []);
      } catch (e) {
        caught = e;
      }
      expect(caught, isA<HttpException>());
      final asHttp = caught! as HttpException;
      expect(asHttp.message, 'Connection closed before full header');
      expect(asHttp.uri, uri);
    });

    test('a TLS failure comes through as itself', () async {
      final repo = await _failingWith(const HandshakeException('bad cert'));
      await expectLater(repo.createNewSupportTicket(_body(), []),
          throwsA(isA<HandshakeException>()));
    });

    test('a timeout is a DioException (the 60 s limits are new)', () async {
      final t = await _make();
      t.net.failWith(_create, DioExceptionType.receiveTimeout);
      await expectLater(t.repo.createNewSupportTicket(_body(), []),
          throwsA(isA<DioException>()));
    });
  });

  group('timeouts', () {
    test('both uploads carry the client\'s 60 s connect and receive timeouts',
        () async {
      final t = await _make();
      await t.repo.createNewSupportTicket(_body(), []);
      await t.repo.sendReply(_ticketId, 'hi', []);
      for (final r in [t.net.last(_create), t.net.last(_reply)]) {
        expect(r.options.connectTimeout, const Duration(seconds: 60));
        expect(r.options.receiveTimeout, const Duration(seconds: 60));
      }
    });
  });
}

class _Failing implements HttpClientAdapter {
  _Failing(this.error);
  final Object error;

  @override
  Future<ResponseBody> fetch(RequestOptions options,
          Stream<List<int>>? requestStream, Future<void>? cancelFuture) =>
      throw DioException(
          requestOptions: options,
          type: DioExceptionType.connectionError,
          error: error);

  @override
  void close({bool force = false}) {}
}
