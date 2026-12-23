import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import '../helpers/fake_network.dart';

/// Header, cache and de-duplication behaviour of [DioClient] against a fake
/// network (API-2). These pin what the client does today so the cache can be
/// extracted into its own class without a behaviour change.
const _catalogue = '/api/v1/categories'; // cached (memory + disk)
const _private = '/api/v1/customer/info'; // never cached

Future<({DioClient client, FakeNetwork net, SharedPreferences prefs})> _make(
    [Map<String, Object> initial = const {}]) async {
  SharedPreferences.setMockInitialValues(initial);
  final prefs = await SharedPreferences.getInstance();
  final net = FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: prefs,
  );
  return (client: client, net: net, prefs: prefs);
}

void main() {
  setUp(DioClient.clearMemoryCache);

  group('request headers', () {
    test('a guest sends the baseline set, with Bearer null', () async {
      final t = await _make();
      await t.client.get(_private);
      final r = t.net.last(_private);
      expect(r.header('Authorization'), 'Bearer null');
      expect(r.header('Accept'), 'application/json');
      expect(r.header('Content-Type'), startsWith('application/json'));
      expect(r.header('X-Platform'), 'android');
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
    });

    test('a signed-in customer sends the stored token', () async {
      final t = await _make({AppConstants.userLoginToken: 'tok-123'});
      await t.client.get(_private);
      expect(t.net.last(_private).header('Authorization'), 'Bearer tok-123');
    });

    test('updateHeader changes the token and keeps Accept', () async {
      final t = await _make();
      t.client.updateHeader('new-token', null);
      await t.client.get(_private);
      final r = t.net.last(_private);
      expect(r.header('Authorization'), 'Bearer new-token');
      expect(r.header('Accept'), 'application/json');
      expect(r.header('X-App-Version'), AppConstants.appVersion);
    });

    test('the lang header follows the stored language once headers are rebuilt',
        () async {
      final t = await _make({AppConstants.languageCode: 'en'});
      await t.client.get(_private);
      expect(t.net.last(_private).header('lang'), 'en');
      await t.prefs.setString(AppConstants.languageCode, 'ar');
      t.client.updateHeader(null, null);
      await t.client.get(_private);
      expect(t.net.last(_private).header('lang'), 'ar');
    });

    test('an installation id is minted once, persisted and reused', () async {
      final t = await _make();
      await t.client.get(_private);
      final id = t.net.last(_private).header('X-Client-Id');
      expect(id, matches(RegExp(r'^[0-9a-f]{32}$')));
      expect(t.prefs.getString(AppConstants.analyticsClientId), id);

      // A second client over the same preferences keeps the identity.
      final net2 = FakeNetwork();
      final again = DioClient(
          'https://shop.test', Dio()..httpClientAdapter = net2,
          loggingInterceptor: LoggingInterceptor(), sharedPreferences: t.prefs);
      await again.get(_private);
      expect(net2.last(_private).header('X-Client-Id'), id);
    });
  });

  group('GET caching', () {
    test('a private endpoint is never cached', () async {
      final t = await _make();
      await t.client.get(_private);
      await t.client.get(_private);
      expect(t.net.count(_private), 2);
      expect(
          t.prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty);
    });

    test('a catalogue endpoint is answered from memory the second time',
        () async {
      final t = await _make();
      final first = await t.client.get(_catalogue);
      final second = await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 1);
      expect(second.data, first.data);
    });

    test('after the memory cache is cleared the disk copy answers', () async {
      final t = await _make();
      await t.client.get(_catalogue);
      DioClient.clearMemoryCache();
      final again = await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 1);
      expect(again.data, {'ok': true});
    });

    test('an expired disk copy is dropped and fetched again', () async {
      final t = await _make();
      await t.client.get(_catalogue);
      final timeKey = t.prefs.getKeys().firstWhere((k) => k.endsWith('_time'));
      await t.prefs.setInt(
          timeKey, DateTime.now().millisecondsSinceEpoch - 60 * 60 * 1000);
      DioClient.clearMemoryCache();
      await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 2);
    });

    test('the key ignores query order and empty values in the URI string',
        () async {
      final t = await _make();
      await t.client.get(_catalogue, queryParameters: {'a': '1', 'b': '2'});
      await t.client.get(_catalogue, queryParameters: {'b': '2', 'a': '1'});
      expect(t.net.count(_catalogue), 1, reason: 'order does not matter');
      await t.client.get('$_catalogue?a=1&b=2&c=');
      expect(t.net.count(_catalogue), 1,
          reason: 'an empty value written into the URI is dropped');
      await t.client.get(_catalogue, queryParameters: {'a': '2', 'b': '2'});
      expect(t.net.count(_catalogue), 2, reason: 'a different value is a miss');
    });

    test('an empty value passed as a parameter is part of the key (as today)',
        () async {
      final t = await _make();
      await t.client.get(_catalogue, queryParameters: {'a': '1'});
      await t.client.get(_catalogue, queryParameters: {'a': '1', 'c': ''});
      expect(t.net.count(_catalogue), 2);
    });

    test('a language switch is a different cache entry', () async {
      final t = await _make({AppConstants.languageCode: 'en'});
      await t.client.get(_catalogue);
      await t.prefs.setString(AppConstants.languageCode, 'ar');
      await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 2);
      await t.prefs.setString(AppConstants.languageCode, 'en');
      await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 2, reason: 'the English entry is reused');
    });

    test('only a 200 answer is cached', () async {
      final t = await _make();
      t.net.reply(_catalogue, status: 201);
      await t.client.get(_catalogue);
      await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 2);
    });

    test('two callers asking at once share one request', () async {
      final t = await _make();
      t.net.holdPaths.add(_catalogue);
      final a = t.client.get(_catalogue);
      final b = t.client.get(_catalogue);
      for (var i = 0; i < 200 && t.net.count(_catalogue) == 0; i++) {
        await Future<void>.delayed(const Duration(milliseconds: 1));
      }
      t.net.release();
      await Future.wait([a, b]);
      expect(t.net.count(_catalogue), 1);
    });

    test('a failed request is not cached and the next call retries', () async {
      final t = await _make();
      t.net.failWith(_catalogue, DioExceptionType.connectionError);
      await expectLater(t.client.get(_catalogue), throwsA(isA<DioException>()));
      t.net.reply(_catalogue);
      await t.client.get(_catalogue);
      expect(t.net.count(_catalogue), 2);
    });
  });

  group('multipart uploads through the client (API-2)', () {
    test('a FormData post goes out as multipart with the client\'s own headers',
        () async {
      final t = await _make({AppConstants.userLoginToken: 'tok-9'});
      final form = FormData.fromMap({'f_name': 'Amal'})
        ..files.add(MapEntry(
            'image', MultipartFile.fromBytes([1, 2, 3], filename: 'a.jpg')));
      await t.client.post('/api/v1/customer/update-profile', data: form);

      final r = t.net.last('/api/v1/customer/update-profile');
      expect(r.method, 'POST');
      expect(r.header('Content-Type'),
          startsWith('multipart/form-data; boundary='));
      expect(r.header('Authorization'), 'Bearer tok-9');
      expect(r.header('X-App-Version'), AppConstants.appVersion);
      expect(r.header('lang'), AppConstants.languages[0].languageCode);
      expect(r.multipart.fieldMap, {'f_name': 'Amal'});
      expect(r.multipart.files.single.filename, 'a.jpg');
      expect(r.multipart.files.single.bytes, [1, 2, 3]);
    });
  });
}
