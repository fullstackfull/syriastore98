import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';
import 'package:syriapharmacy/features/profile/domain/repositories/profile_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../../helpers/fake_network.dart';

/// `ProfileRepository.updateProfile` sends the profile form as multipart
/// through [DioClient] (API-2). What the old `package:http` request carried
/// (path, POST, the text fields in this order, one `image` part named after the
/// file, `application/octet-stream`, `Bearer <token>`) is pinned here; what the
/// client adds (base headers, timeouts) is pinned too. Only a fake network is
/// used: no test reaches a real host.
const _path = AppConstants.updateProfileUri;
const _clientToken = 'tok-client';

Future<({ProfileRepository repo, DioClient client, FakeNetwork net})> _make(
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
  return (
    repo: ProfileRepository(dioClient: client, sharedPreferences: prefs),
    client: client,
    net: net,
  );
}

/// What the profile screens hand over: the model already carries `put`.
ProfileModel _user() => ProfileModel(
      id: 7,
      fName: 'أمل',
      lName: 'Haddad',
      phone: '0999000111',
      email: 'amal@example.test',
    )..method = 'put';

List<String> _fields(RecordedRequest r) =>
    [for (final e in r.multipart.fields) '${e.key}=${e.value}'];

/// The request headers that reach the socket, lower-cased: Dio's IO adapter
/// skips a header whose value is `null`, so `null` means "not sent".
Map<String, Object> _onTheWire(RecordedRequest r) => {
      for (final e in r.options.headers.entries)
        if (e.value != null) e.key.toLowerCase(): e.value as Object,
    };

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
  setUp(() async => tmp = await Directory.systemTemp.createTemp('profile_up_'));
  tearDown(() async {
    if (await tmp.exists()) await tmp.delete(recursive: true);
  });

  Future<File> photo(String name, List<int> bytes) async =>
      File('${tmp.path}/$name')..writeAsBytesSync(bytes);

  group('request', () {
    test('POST to the update-profile path with the client headers', () async {
      final t = await _make();
      await t.repo.updateProfile(_user(), '', null, _clientToken);

      expect(t.net.count(_path), 1);
      final r = t.net.last(_path);
      expect(r.method, 'POST');
      expect(r.header('Authorization'), 'Bearer $_clientToken');
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.header('X-Client-Id'), isNotNull);
    });

    test('no Accept header goes out: the old request sent none', () async {
      final t = await _make();
      await t.repo.updateProfile(_user(), '', null, _clientToken);

      // The client's base headers carry `Accept: application/json`; this call
      // switches it off so the server answers exactly as it did before.
      final wire = _onTheWire(t.net.last(_path));
      expect(wire.containsKey('accept'), isFalse);
      // ...and nothing else of the client's identity is lost with it.
      expect(wire['authorization'], 'Bearer $_clientToken');
      expect(wire['x-app-version'], AppConstants.appVersion);
      expect(wire['lang'], AppConstants.languages[0].languageCode);
      expect(wire['x-platform'], isNotNull);
      expect(wire['x-client-id'], isNotNull);
    });

    test('without a password: the five text fields in the old order, no file',
        () async {
      final t = await _make();
      await t.repo.updateProfile(_user(), '', null, _clientToken);

      final r = t.net.last(_path);
      expect(_fields(r), [
        '_method=put',
        'f_name=أمل',
        'l_name=Haddad',
        'phone=0999000111',
        'email=amal@example.test',
      ]);
      expect(r.multipart.files, isEmpty);
    });

    test('with a password it sits between phone and email', () async {
      final t = await _make();
      await t.repo.updateProfile(_user(), 'New-Pass-123', null, _clientToken);

      expect(_fields(t.net.last(_path)), [
        '_method=put',
        'f_name=أمل',
        'l_name=Haddad',
        'phone=0999000111',
        'password=New-Pass-123',
        'email=amal@example.test',
      ]);
    });

    test('_method is always put, whatever the model carries', () async {
      final t = await _make();
      await t.repo
          .updateProfile(_user()..method = null, '', null, _clientToken);
      expect(t.net.last(_path).multipart.allOf('_method'), ['put']);
    });

    test('with a photo: one image part named after the file, octet-stream',
        () async {
      final bytes = [for (var i = 0; i < 256; i++) i, 0xFF, 0xD8, 0x00, 0x0D];
      for (final name in ['avatar.jpg', 'scan.PNG', 'no-extension']) {
        final t = await _make();
        final file = await photo(name, bytes);
        await t.repo.updateProfile(_user(), '', file, _clientToken);

        final r = t.net.last(_path);
        final part = r.multipart.files.single;
        expect(part.field, 'image', reason: name);
        expect(part.filename, name);
        // `package:http` sent its default; Dio would guess `image/jpeg` here.
        expect(part.contentType, 'application/octet-stream', reason: name);
        expect(part.bytes, bytes, reason: name);
        expect(_fields(r).first, '_method=put');
        expect(r.multipart.fields.length, 5);
      }
    });

    test('the filename is the last path segment, spaces kept', () async {
      final t = await _make();
      final file = await photo('my photo 1.jpeg', [1, 2, 3]);
      await t.repo.updateProfile(_user(), '', file, _clientToken);
      expect(
          t.net.last(_path).multipart.files.single.filename, 'my photo 1.jpeg');
    });

    test('the client\'s 60 s timeouts apply (the old request had none)',
        () async {
      final t = await _make();
      await t.repo.updateProfile(_user(), '', null, _clientToken);
      final o = t.net.last(_path).options;
      expect(o.connectTimeout, const Duration(seconds: 60));
      expect(o.receiveTimeout, const Duration(seconds: 60));
    });
  });

  group('token', () {
    test('the bearer is the token the screen passes, as before', () async {
      final t = await _make();
      await t.repo.updateProfile(_user(), '', null, 'tok-from-argument');
      expect(t.net.last(_path).header('Authorization'),
          'Bearer tok-from-argument');
    });

    test('after a login (updateHeader) the new token goes out', () async {
      final t = await _make(token: null);
      t.client.updateHeader('tok-after-login', null);
      await t.repo.updateProfile(_user(), '', null, 'tok-after-login');
      expect(
          t.net.last(_path).header('Authorization'), 'Bearer tok-after-login');
    });

    test('a guest (no token anywhere) sends "Bearer " as before, not "null"',
        () async {
      final t = await _make(token: null);
      // What the screens pass for a signed-out customer:
      // AuthRepository.getUserToken() answers "" when nothing is stored.
      await t.repo.updateProfile(_user(), '', null, '');
      expect(t.net.last(_path).header('Authorization'), 'Bearer ');
      expect(_onTheWire(t.net.last(_path))['authorization'],
          isNot(contains('null')));
    });

    test('with no token on the client, the argument is used as it always was',
        () async {
      final t = await _make(token: null);
      await t.repo.updateProfile(_user(), '', null, 'tok-from-argument');
      expect(t.net.last(_path).header('Authorization'),
          'Bearer tok-from-argument');
    });

    test('an emptied client token falls back to the argument too', () async {
      final t = await _make();
      t.client.updateHeader('', null);
      await t.repo.updateProfile(_user(), '', null, 'tok-from-argument');
      expect(t.net.last(_path).header('Authorization'),
          'Bearer tok-from-argument');
    });
  });

  group('answer', () {
    test('200: status and the server\'s exact body reach the controller',
        () async {
      final t = await _make();
      const body = '{"message":"تم تحديث الملف","z":1,"a":2}';
      t.net.reply(_path, body: body, reason: 'OK');

      final res = await t.repo.updateProfile(_user(), '', null, _clientToken);
      expect(res.statusCode, 200);
      expect(res.reasonPhrase, 'OK');
      expect(await res.stream.bytesToString(), body);
    });

    test('the body is the server\'s raw bytes, not a re-encoded copy',
        () async {
      final t = await _make();
      // Valid UTF-8 and a byte that is not: a text round trip would turn the
      // 0xFF into U+FFFD (EF BF BD).
      const raw = [0x7b, 0xd8, 0xa3, 0xff, 0x7d];
      t.net.replyBytes(_path, raw, status: 500);

      final res = await t.repo.updateProfile(_user(), '', null, _clientToken);
      expect(res.statusCode, 500);
      expect(await res.stream.toBytes(), raw);
    });

    test('malformed UTF-8 still fails strictly in bytesToString, as before',
        () async {
      final t = await _make();
      t.net.replyBytes(_path, [0x7b, 0xff, 0x7d]);

      final res = await t.repo.updateProfile(_user(), '', null, _clientToken);
      await expectLater(res.stream.bytesToString(), throwsFormatException);
    });

    test('422 is an answer, not an exception', () async {
      final t = await _make();
      t.net.reply(_path,
          status: 422,
          reason: 'Unprocessable Entity',
          body: '{"errors":[{"code":"email","message":"Email taken"}]}');

      final res = await t.repo.updateProfile(_user(), '', null, _clientToken);
      expect(res.statusCode, 422);
      expect(res.reasonPhrase, 'Unprocessable Entity');
      final decoded = jsonDecode(await res.stream.bytesToString());
      expect(decoded['errors'][0]['message'], 'Email taken');
    });

    test('401 and 500 with an empty body are answers too', () async {
      final t = await _make();
      for (final status in [401, 500]) {
        t.net.reply(_path, status: status, json: null);
        final res = await t.repo.updateProfile(_user(), '', null, _clientToken);
        expect(res.statusCode, status);
        expect(await res.stream.bytesToString(), isEmpty);
      }
    });
  });

  group('failures', () {
    test('a transport failure still throws', () async {
      final t = await _make();
      t.net.failWith(_path, DioExceptionType.connectionError);
      await expectLater(t.repo.updateProfile(_user(), '', null, _clientToken),
          throwsA(isA<DioException>()));
    });

    test('a socket failure is rethrown as the SocketException', () async {
      final t = await _make();
      final repo = ProfileRepository(
        dioClient: DioClient(
          'https://shop.test',
          Dio()..httpClientAdapter = _SocketFailure(),
          loggingInterceptor: LoggingInterceptor(),
          sharedPreferences: await SharedPreferences.getInstance(),
        ),
        sharedPreferences: await SharedPreferences.getInstance(),
      );
      await expectLater(repo.updateProfile(_user(), '', null, _clientToken),
          throwsA(isA<SocketException>()));
      expect(t.net.requests, isEmpty);
    });

    test('a photo that is gone throws before anything is sent', () async {
      final t = await _make();
      final gone = File('${tmp.path}/missing.jpg');
      await expectLater(t.repo.updateProfile(_user(), '', gone, _clientToken),
          throwsA(isA<FileSystemException>()));
      expect(t.net.requests, isEmpty);
    });

    test('a model without a first name throws before anything is sent',
        () async {
      final t = await _make();
      final broken = _user()..fName = null;
      await expectLater(t.repo.updateProfile(broken, '', null, _clientToken),
          throwsA(isA<TypeError>()));
      expect(t.net.requests, isEmpty);
    });
  });
}
