import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/review/domain/models/review_body.dart';
import 'package:syriapharmacy/features/review/domain/repositories/review_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../../helpers/fake_network.dart';

/// `ReviewRepository.submitReview` used to send its multipart request with
/// `package:http` (no base headers, no timeouts, token read through
/// `Provider.of<AuthController>(Get.context!)`). It now goes through
/// [DioClient] (API-2) while the body is still encoded by `package:http`. These
/// tests pin what the request carries, against a scripted network: nothing here
/// reaches a real host. The group 'the request on the wire' pins what the
/// server can see (headers, part headers, framing); it was checked once against
/// a loopback server running the former code side by side with this one, and
/// only the four base headers `lang`, `X-Platform`, `X-App-Version` and
/// `X-Client-Id` differ.
const _create = AppConstants.submitReviewUri;
const _update = AppConstants.updateOrderWiseReview;

// Binary on purpose: a JPEG-looking header, a NUL, CRLF and "--" inside.
const _bytesA = [0xFF, 0xD8, 0xFF, 0xE0, 0x00, 13, 10, 45, 45, 1, 2, 3];
const _bytesB = [1, 2, 3, 4, 5];

late Directory _tmp;

File _image(String name, List<int> bytes) =>
    File('${_tmp.path}/$name')..writeAsBytesSync(bytes);

Future<({ReviewRepository repo, DioClient client, FakeNetwork net})> _make(
    {Map<String, Object> prefs = const {}}) async {
  SharedPreferences.setMockInitialValues(prefs);
  final net = FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: await SharedPreferences.getInstance(),
  );
  return (repo: ReviewRepository(dioClient: client), client: client, net: net);
}

ReviewBody _body({String? id = '7', String? orderId = '1001'}) => ReviewBody(
      id: id,
      orderId: orderId,
      productId: '55',
      comment: 'ممتاز جدا, thanks', // non-ASCII must survive untouched
      rating: '4',
    );

/// The header names that reach the socket. Dio's IO adapter skips a header
/// whose value is `null`, so a `null` entry is how a request drops a base
/// header; [RecordedRequest.header] would answer the text 'null' for it.
Set<String> _onWire(RecordedRequest r) => {
      for (final e in r.options.headers.entries)
        if (e.value != null) e.key.toLowerCase(),
    };

/// The raw multipart body as text (binary file bytes decode lossily, which is
/// fine: these tests only read the text parts and every part's header lines).
String _raw(RecordedRequest r) => r.bodyText;

String _boundary(RecordedRequest r) => RegExp(r'boundary=([^;]+)')
    .firstMatch(r.header('content-type')!)!
    .group(1)!;

void main() {
  setUp(() => _tmp = Directory.systemTemp.createTempSync('review_upload_test'));
  tearDown(() {
    if (_tmp.existsSync()) _tmp.deleteSync(recursive: true);
  });

  group('a new review', () {
    test('posts to the submit path with the client\'s token and base headers',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo.submitReview(_body(), [], false);

      expect(t.net.count(_create), 1);
      final r = t.net.last(_create);
      expect(r.method, 'POST');
      expect(r.header('Authorization'), 'Bearer tok-1');
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('X-Platform'), 'android');
      expect(r.header('X-Client-Id'), matches(RegExp(r'^[0-9a-f]{32}$')));
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
    });

    test('sends exactly order_id, product_id, comment, rating, in that order',
        () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], false);

      final form = t.net.last(_create).multipart;
      expect(form.fields.map((e) => '${e.key}=${e.value}').toList(), [
        'order_id=1001',
        'product_id=55',
        'comment=ممتاز جدا, thanks',
        'rating=4',
      ]);
      expect(form.files, isEmpty);
    });

    test('a missing order id is sent empty, never invented', () async {
      final t = await _make();
      await t.repo.submitReview(_body(orderId: null), [], false);
      expect(t.net.last(_create).multipart.allOf('order_id'), ['']);
    });

    test('each image is a fileUpload[i] part: filename, octet-stream, bytes',
        () async {
      final t = await _make();
      final a = _image('IMG_0001.jpg', _bytesA);
      final b = _image('second photo.png', _bytesB);
      await t.repo.submitReview(_body(), [a, b], false);

      final files = t.net.last(_create).multipart.files;
      expect(files.map((f) => f.field).toList(),
          ['fileUpload[0]', 'fileUpload[1]']);
      expect(files.map((f) => f.filename).toList(),
          ['IMG_0001.jpg', 'second photo.png']);
      // The former package:http part had no content type of its own, so it
      // went out as application/octet-stream whatever the extension was.
      expect(files.map((f) => f.contentType?.toLowerCase()).toList(),
          ['application/octet-stream', 'application/octet-stream']);
      expect(files[0].bytes, _bytesA);
      expect(files[1].bytes, _bytesB);
    });

    test('the text fields come before the image parts in the body', () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [_image('a.jpg', _bytesB)], false);
      final text = t.net.last(_create).bodyText;
      expect(text.indexOf('name="rating"'),
          lessThan(text.indexOf('name="fileUpload[0]"')));
    });

    test('an image with an empty path is skipped but keeps its index',
        () async {
      final t = await _make();
      await t.repo
          .submitReview(_body(), [File(''), _image('b.jpg', _bytesB)], false);
      final files = t.net.last(_create).multipart.files;
      expect(files.single.field, 'fileUpload[1]');
      expect(files.single.filename, 'b.jpg');
      expect(files.single.bytes, _bytesB);
    });

    test('a null product id, comment or rating fails before anything is sent',
        () async {
      final t = await _make();
      final noProduct =
          ReviewBody(orderId: '1', comment: 'c', rating: '5'); // productId null
      await expectLater(
          t.repo.submitReview(noProduct, [], false), throwsA(isA<TypeError>()));
      expect(t.net.requests, isEmpty);
    });
  });

  // What the former package:http request put on the wire, and so what the
  // server can see. The migration changes the transport (DioClient: base
  // headers, timeouts, logging, TLS policy) and nothing else about the request.
  group('the request on the wire', () {
    test('carries the token, the framing and the four base headers - no more',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo.submitReview(_body(), [_image('a.jpg', _bytesA)], false);
      expect(_onWire(t.net.last(_create)), {
        'authorization',
        'content-type',
        'content-length',
        'lang',
        'x-platform',
        'x-app-version',
        'x-client-id',
      });
    });

    test('sends no Accept header (the former request had none)', () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo.submitReview(_body(), [], false);
      expect(_onWire(t.net.last(_create)), isNot(contains('accept')));
      // ... while every other DioClient request still sends it.
      await t.client.get('/api/v1/customer/info');
      expect(t.net.last('/api/v1/customer/info').header('Accept'),
          'application/json');
    });

    test('the edit request has the same header set as the new one', () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-1'});
      await t.repo.submitReview(_body(), [], false);
      await t.repo.submitReview(_body(), [], true);
      expect(_onWire(t.net.last(_update)), _onWire(t.net.last(_create)));
    });

    test('the content type is multipart with a package:http style boundary',
        () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], false);
      expect(
          t.net.last(_create).header('Content-Type'),
          matches(RegExp(
              r'^multipart/form-data; boundary=dart-http-boundary-[^;\s]{51}$')));
    });

    test('Content-Length is the exact size of the body that is sent', () async {
      final t = await _make();
      final a = _image('IMG_0001.jpg', _bytesA);
      final b = _image('b.png', _bytesB);
      await t.repo.submitReview(_body(), [a, File(''), b], false);
      await t.repo.submitReview(_body(), [a], true);
      for (final path in [_create, _update]) {
        final r = t.net.last(path);
        expect(int.parse(r.header('content-length')!), r.body.length,
            reason: path);
      }
    });

    test('a text part has only a content-disposition header', () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], false);
      final raw = _raw(t.net.last(_create));
      expect(
          raw,
          contains('content-disposition: form-data; name="order_id"\r\n\r\n'
              '1001\r\n'));
      expect(
          raw,
          contains('content-disposition: form-data; name="rating"\r\n\r\n'
              '4\r\n'));
    });

    test('a non-ASCII text part also says it is UTF-8 text, as before',
        () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], false);
      expect(
          _raw(t.net.last(_create)),
          contains('content-disposition: form-data; name="comment"\r\n'
              'content-type: text/plain; charset=utf-8\r\n'
              'content-transfer-encoding: binary\r\n\r\n'
              'ممتاز جدا, thanks\r\n'));
    });

    test('a file part lists its content-type before its content-disposition',
        () async {
      final t = await _make();
      await t.repo
          .submitReview(_body(), [_image('IMG_0001.jpg', _bytesB)], false);
      expect(
          _raw(t.net.last(_create)),
          contains('content-type: application/octet-stream\r\n'
              'content-disposition: form-data; name="fileUpload[0]"; '
              'filename="IMG_0001.jpg"\r\n\r\n'));
    });

    test('the parts are delimited by the boundary the header announces',
        () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [_image('a.jpg', _bytesB)], true);
      final r = t.net.last(_update);
      final raw = _raw(r);
      final boundary = _boundary(r);
      expect(raw, startsWith('--$boundary\r\n'));
      expect(raw, endsWith('--$boundary--\r\n'));
      // 6 fields + 1 file part.
      expect('--$boundary\r\n'.allMatches(raw).length, 7);
    });

    test('goes to the client\'s base URL plus the path, for both requests',
        () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], false);
      await t.repo.submitReview(_body(), [], true);
      expect(t.net.last(_create).options.uri.toString(),
          'https://shop.test/api/v1/products/reviews/submit');
      expect(t.net.last(_update).options.uri.toString(),
          'https://shop.test/api/v1/products/review/update');
    });
  });

  group('an edited review', () {
    test('posts to the update path with the _method=put field, in order',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-2'});
      await t.repo.submitReview(_body(), [_image('c.jpg', _bytesA)], true);

      expect(t.net.count(_update), 1);
      expect(t.net.count(_create), 0);
      final r = t.net.last(_update);
      expect(r.method, 'POST', reason: 'the override is the _method field');
      expect(r.header('Authorization'), 'Bearer tok-2');
      final form = r.multipart;
      expect(form.fields.map((e) => '${e.key}=${e.value}').toList(), [
        'id=7',
        'order_id=1001',
        'product_id=55',
        'comment=ممتاز جدا, thanks',
        '_method=put',
        'rating=4',
      ]);
      expect(form.files.single.field, 'fileUpload[0]');
      expect(form.files.single.filename, 'c.jpg');
      expect(form.files.single.contentType?.toLowerCase(),
          'application/octet-stream');
      expect(form.files.single.bytes, _bytesA);
    });

    test('a null review id fails before anything is sent', () async {
      final t = await _make();
      await expectLater(t.repo.submitReview(_body(id: null), [], true),
          throwsA(isA<TypeError>()));
      expect(t.net.requests, isEmpty);
    });
  });

  group('the answer', () {
    test('a 200 is returned with its status and the server\'s exact body',
        () async {
      final t = await _make();
      const body = '{"message":"ok","z":1,"a":"تم"}';
      t.net.reply(_create, body: body);
      final r = await t.repo.submitReview(_body(), [], false);
      expect(r.statusCode, 200);
      expect(await r.stream.bytesToString(), body);
    });

    test('a 422 is an answer with its reason phrase, not an exception',
        () async {
      final t = await _make();
      t.net.reply(_update,
          status: 422,
          reason: 'Unprocessable Entity',
          body: '{"errors":[{"code":"comment","message":"required"}]}');
      final r = await t.repo.submitReview(_body(), [], true);
      expect(r.statusCode, 422);
      expect(r.reasonPhrase, 'Unprocessable Entity');
      expect(await r.stream.bytesToString(),
          '{"errors":[{"code":"comment","message":"required"}]}');
    });

    test('a 401 is an answer too', () async {
      final t = await _make();
      t.net.reply(_create, status: 401, json: null);
      final r = await t.repo.submitReview(_body(), [], false);
      expect(r.statusCode, 401);
    });
  });

  group('the token', () {
    test('follows the client when it changes (login, refresh)', () async {
      final t = await _make();
      t.client.updateHeader('fresh-token', null);
      await t.repo.submitReview(_body(), [], false);
      expect(t.net.last(_create).header('Authorization'), 'Bearer fresh-token');
    });

    // The former request read the stored token with `?? ''`, so a guest sent
    // 'Bearer ' (empty), not the text 'null' that DioClient's other requests
    // send.
    test('a guest sends an empty bearer, as the former request did', () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], false);
      expect(t.net.last(_create).header('Authorization'), 'Bearer ');
    });

    test('after clearSession (logout, 401) the bearer is empty again',
        () async {
      final t = await _make(prefs: {AppConstants.userLoginToken: 'tok-old'});
      await t.repo.submitReview(_body(), [], false);
      expect(t.net.last(_create).header('Authorization'), 'Bearer tok-old');
      t.client.clearSession();
      await t.repo.submitReview(_body(), [], false);
      expect(t.net.last(_create).header('Authorization'), 'Bearer ');
    });

    test('the edit request follows the same rule', () async {
      final t = await _make();
      await t.repo.submitReview(_body(), [], true);
      expect(t.net.last(_update).header('Authorization'), 'Bearer ');
      t.client.updateHeader('fresh-token', null);
      await t.repo.submitReview(_body(), [], true);
      expect(t.net.last(_update).header('Authorization'), 'Bearer fresh-token');
    });
  });

  group('failures', () {
    test('a transport failure still throws to the caller', () async {
      final t = await _make();
      t.net.failWith(_create, DioExceptionType.connectionError);
      await expectLater(t.repo.submitReview(_body(), [], false),
          throwsA(isA<DioException>()));
    });

    // package:http threw a private type that was both a ClientException and a
    // SocketException. Only the SocketException half is kept: no code in lib/
    // catches ClientException, and ReviewController does not catch at all.
    test('a SocketException surfaces as itself', () async {
      SharedPreferences.setMockInitialValues({});
      final client = DioClient(
        'https://shop.test',
        Dio()..httpClientAdapter = _SocketFailure(),
        loggingInterceptor: LoggingInterceptor(),
        sharedPreferences: await SharedPreferences.getInstance(),
      );
      await expectLater(
          ReviewRepository(dioClient: client).submitReview(_body(), [], false),
          throwsA(isA<SocketException>()));
    });

    test('an image that cannot be read throws before anything is sent',
        () async {
      final t = await _make();
      final missing = File('${_tmp.path}/gone.jpg');
      await expectLater(t.repo.submitReview(_body(), [missing], false),
          throwsA(isA<FileSystemException>()));
      expect(t.net.requests, isEmpty);
    });
  });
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
