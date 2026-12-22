import 'dart:io';

import 'dart:async';
import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Answers every request with `{"ok":true}` and remembers what was sent, so a
/// test can read the headers the next user's request would really carry.
/// A request whose path is in [holdPaths] waits until [release] is called.
class _FakeNetwork implements HttpClientAdapter {
  final List<RequestOptions> requests = [];
  final Set<String> holdPaths = {};
  final Completer<void> _release = Completer<void>();

  void release() {
    if (!_release.isCompleted) _release.complete();
  }

  int count(String path) => requests.where((r) => r.path == path).length;

  String? authorizationOf(String path) =>
      requests.lastWhere((r) => r.path == path).headers['Authorization']
          as String?;

  @override
  Future<ResponseBody> fetch(RequestOptions options,
      Stream<List<int>>? requestStream, Future<void>? cancelFuture) async {
    requests.add(options);
    if (holdPaths.contains(options.path)) await _release.future;
    return ResponseBody.fromString(
      jsonEncode({'ok': true}),
      200,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

/// Lets queued work run until [done] holds (the cache-duration probe and the
/// request itself are separate awaits), instead of guessing a delay.
Future<void> _until(bool Function() done) async {
  for (var i = 0; i < 200 && !done(); i++) {
    await Future<void>.delayed(const Duration(milliseconds: 1));
  }
  expect(done(), isTrue, reason: 'the request never reached the network');
}

const _private = '/api/v1/customer/info'; // never cached
const _catalogue = '/api/v1/categories'; // cached (memory + disk)
const _latest = '/api/v1/products/latest'; // cached

Future<
    ({
      AuthRepository repo,
      DioClient client,
      _FakeNetwork net,
      SharedPreferences prefs
    })> _signedInAs(String token) async {
  SharedPreferences.setMockInitialValues({AppConstants.userLoginToken: token});
  final prefs = await SharedPreferences.getInstance();
  final net = _FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: prefs,
  );
  return (
    repo: AuthRepository(
      dioClient: client,
      sharedPreferences: prefs,
      // Injected, because the dependency is required now — the fallback this
      // used to rely on was a partial sign-out. The database hook is left out
      // here on purpose: this file is about what the *transport* does after a
      // sign-out, and `DbHelper` would need a platform binding the file does
      // not set up. The hook's own behaviour is covered where the teardown
      // itself is tested.
      sessionTeardown:
          SessionTeardown(dioClient: client, sharedPreferences: prefs),
    ),
    client: client,
    net: net,
    prefs: prefs,
  );
}

void main() {
  setUp(DioClient.clearMemoryCache);

  group('after the session ends', () {
    test('the next request does not carry the previous user\'s authorization',
        () async {
      final s = await _signedInAs('tokenAAA');
      await s.client.get(_private);
      expect(s.net.authorizationOf(_private), 'Bearer tokenAAA',
          reason: 'sanity: the signed-in request is authenticated');

      await s.repo.clearSharedData();
      await s.client.get(_private);

      expect(s.net.authorizationOf(_private), isNot(contains('tokenAAA')));
      expect(s.client.token, isNull);
      expect(s.prefs.containsKey(AppConstants.userLoginToken), isFalse);
    });

    test('a new login carries only the new user\'s token', () async {
      final s = await _signedInAs('tokenAAA');
      await s.repo.clearSharedData();
      s.client.updateHeader('tokenBBB', null);
      await s.client.get(_private);
      expect(s.net.authorizationOf(_private), 'Bearer tokenBBB');
    });

    test('POST, PUT and DELETE requests are cleared too', () async {
      final s = await _signedInAs('tokenAAA');
      await s.repo.clearSharedData();
      await s.client.post(_private, data: {'a': 1});
      await s.client.put(_private, data: {'a': 1});
      await s.client.delete(_private);
      for (final r in s.net.requests) {
        expect(r.headers['Authorization'], isNot(contains('tokenAAA')),
            reason: r.method);
      }
    });

    test('cached responses fetched under the old session are not served again',
        () async {
      final s = await _signedInAs('tokenAAA');
      await s.client.get(_catalogue);
      await s.client.get(_catalogue);
      expect(s.net.count(_catalogue), 1,
          reason: 'sanity: second read is cached');
      expect(s.prefs.getKeys().any((k) => k.startsWith('api_cache_')), isTrue);

      await s.repo.clearSharedData();

      expect(
          s.prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty,
          reason: 'the disk cache is cleared');
      await s.client.get(_catalogue);
      expect(s.net.count(_catalogue), 2, reason: 'the memory cache is cleared');
    });

    test(
        'a request in flight when the session ends does not repopulate the cache',
        () async {
      final s = await _signedInAs('tokenAAA');
      s.net.holdPaths.add(_latest);
      final inFlight = s.client.get(_latest);
      await _until(() => s.net.count(_latest) == 1);

      await s.repo.clearSharedData();
      s.net.release();
      await inFlight;

      expect(
          s.prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty,
          reason: 'the old user\'s late answer must not be cached');
      await s.client.get(_latest);
      expect(s.net.count(_latest), 2,
          reason: 'it was not cached in memory either');
    });

    test(
        'a caller after the teardown is not handed the old user\'s in-flight request',
        () async {
      final s = await _signedInAs('tokenAAA');
      s.net.holdPaths.add(_latest);
      final old = s.client.get(_latest);
      await _until(() => s.net.count(_latest) == 1);

      await s.repo.clearSharedData();
      s.client.updateHeader('tokenBBB', null);
      final fresh = s.client.get(_latest);
      await _until(() => s.net.count(_latest) == 2);
      expect(s.net.requests.last.headers['Authorization'], 'Bearer tokenBBB');

      s.net.release();
      await Future.wait([old, fresh]);
    });
  });

  /// The teardown a sign-out actually gets must be the wired one.
  ///
  /// `AuthRepository.clearSharedData` used to fall back to building its own
  /// `SessionTeardown` when none was injected — and that one carried no
  /// `clearLocalCache`, no `events` and none of the release hooks. So a
  /// caller who forgot the dependency got a **partial** sign-out: the token
  /// went, while the cached responses, the non-public database rows, the
  /// in-memory controllers and the push topics all stayed. Silently, and
  /// only in whichever build forgot it.
  ///
  /// The dependency is required now, so this cannot happen by omission. The
  /// ratchet is on the source, because a compile-time guarantee has no
  /// runtime failure to assert.
  group('the sign-out path cannot build its own teardown', () {
    test('AuthRepository never constructs a SessionTeardown', () {
      final source =
          File('lib/features/auth/domain/repositories/auth_repository.dart')
              .readAsLinesSync()
              .where((l) => !l.trimLeft().startsWith('//'))
              .join('\n');
      expect(source, isNot(contains('SessionTeardown(')),
          reason: 'a locally built teardown is a partial sign-out');
      expect(source, contains('required this.sessionTeardown'),
          reason: 'the real one must be injected, not optional');
    });
  });
}
