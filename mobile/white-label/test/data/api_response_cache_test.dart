import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/api_response_cache.dart';

/// The response cache that used to be static state inside `DioClient`
/// (API-2): memory + disk copies with a server-provided lifetime, request
/// de-duplication, and a session epoch so a late answer fetched for a previous
/// user never enters the cache (SEC-6). The clock is injected, so lifetimes
/// are tested without waiting.
void main() {
  late SharedPreferences prefs;
  late DateTime now;
  late ApiResponseCache cache;

  Response ok(Object? data, {int status = 200}) => Response(
      requestOptions: RequestOptions(path: '/x'),
      data: data,
      statusCode: status);

  setUp(() async {
    SharedPreferences.setMockInitialValues({});
    prefs = await SharedPreferences.getInstance();
    now = DateTime.utc(2026, 10, 21, 12);
    cache = ApiResponseCache(prefs: prefs, now: () => now);
  });

  group('lookup', () {
    test('an unknown key is a miss', () {
      expect(cache.read('/k#ar', uri: '/k'), isNull);
    });

    test('a stored 200 is returned from memory and mirrored to disk', () {
      final r = ok({'a': 1});
      cache.write('/k#ar', r, epoch: cache.epoch);
      expect(identical(cache.read('/k#ar', uri: '/k'), r), isTrue);
      expect(prefs.getString('api_cache_/k#ar'), '{"a":1}');
      expect(prefs.getInt('api_cache_/k#ar_time'), now.millisecondsSinceEpoch);
    });

    test('after memory is cleared the disk copy answers, then is promoted', () {
      cache.write('/k#ar', ok({'a': 1}), epoch: cache.epoch);
      cache.clearMemory();
      final r = cache.read('/k#ar', uri: '/k')!;
      expect(r.data, {'a': 1});
      expect(r.statusCode, 200);
      expect(r.requestOptions.path, '/k');
      expect(identical(cache.read('/k#ar', uri: '/k'), r), isTrue,
          reason: 'second read comes from memory');
    });

    test('a disk copy older than the lifetime is dropped, not served', () {
      cache.write('/k#ar', ok({'a': 1}), epoch: cache.epoch);
      cache.clearMemory();
      now = now.add(const Duration(minutes: 5, milliseconds: 1));
      expect(cache.read('/k#ar', uri: '/k'), isNull);
      expect(prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty);
    });

    test('a disk copy exactly at the lifetime is already stale', () {
      cache.write('/k#ar', ok(1), epoch: cache.epoch);
      cache.clearMemory();
      now = now.add(const Duration(minutes: 5));
      expect(cache.read('/k#ar', uri: '/k'), isNull);
    });

    test('a memory copy does not expire by itself (as before the extraction)',
        () {
      cache.write('/k#ar', ok(1), epoch: cache.epoch);
      now = now.add(const Duration(days: 2));
      expect(cache.read('/k#ar', uri: '/k'), isNotNull);
    });
  });

  group('hardening over the static version', () {
    test('a corrupt disk copy is a miss and is removed, not an exception',
        () async {
      await prefs.setString('api_cache_/k#ar', '{not json');
      await prefs.setInt('api_cache_/k#ar_time', now.millisecondsSinceEpoch);
      expect(cache.read('/k#ar', uri: '/k'), isNull);
      expect(prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty);
    });

    test('an answer that cannot be written to disk is still served from memory',
        () {
      final r = ok(Object()); // jsonEncode cannot encode a plain Object
      cache.write('/k#ar', r, epoch: cache.epoch);
      expect(identical(cache.read('/k#ar', uri: '/k'), r), isTrue);
      expect(prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty);
    });

    test('half a disk entry (data without time) is ignored', () async {
      await prefs.setString('api_cache_/k#ar', '{"a":1}');
      expect(cache.read('/k#ar', uri: '/k'), isNull);
    });
  });

  group('what is stored', () {
    test('only a 200', () {
      for (final status in [201, 204, 301, 404]) {
        cache.write('/s$status#ar', ok(1, status: status), epoch: cache.epoch);
        expect(cache.read('/s$status#ar', uri: '/s'), isNull,
            reason: '$status');
      }
    });

    test('nothing is stored for an epoch that has ended', () {
      final started = cache.epoch;
      cache.endSession();
      cache.write('/k#ar', ok(1), epoch: started);
      expect(cache.read('/k#ar', uri: '/k'), isNull);
      expect(prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty);
    });
  });

  group('session end', () {
    test('clears memory, disk and in-flight requests and moves the epoch', () {
      cache.write('/k#ar', ok(1), epoch: cache.epoch);
      final gate = Completer<Response>();
      unawaited(
          cache.share('/p#ar', () => gate.future).catchError((_) => ok(0)));
      final before = cache.epoch;

      cache.endSession();

      expect(cache.epoch, isNot(before));
      expect(cache.read('/k#ar', uri: '/k'), isNull);
      expect(cache.pending('/p#ar'), isNull);
      expect(prefs.getKeys().where((k) => k.startsWith('api_cache_')), isEmpty);
      gate.complete(ok(1));
    });

    test('other preference keys are left alone', () async {
      await prefs.setString('user_login_token', 'x');
      cache.write('/k#ar', ok(1), epoch: cache.epoch);
      cache.clearDisk();
      expect(prefs.getString('user_login_token'), 'x');
    });
  });

  group('de-duplication', () {
    test('a second caller shares the first request', () async {
      final gate = Completer<Response>();
      var fetches = 0;
      Future<Response> fetch() {
        fetches++;
        return gate.future;
      }

      final a = cache.share('/k#ar', fetch);
      final b = cache.share('/k#ar', fetch);
      gate.complete(ok('shared'));
      expect((await a).data, 'shared');
      expect((await b).data, 'shared');
      expect(fetches, 1);
    });

    test('the entry is released after completion, success or failure',
        () async {
      await cache.share('/k#ar', () async => ok(1));
      expect(cache.pending('/k#ar'), isNull);
      await expectLater(
          cache.share('/f#ar', () async => throw StateError('boom')),
          throwsStateError);
      expect(cache.pending('/f#ar'), isNull);
    });

    test('a request replaced by a session end does not remove its successor',
        () async {
      final first = Completer<Response>();
      unawaited(
          cache.share('/k#ar', () => first.future).catchError((_) => ok(0)));
      cache.endSession();
      final second = Completer<Response>();
      unawaited(
          cache.share('/k#ar', () => second.future).catchError((_) => ok(0)));
      first.complete(ok(1));
      await Future<void>.delayed(Duration.zero);
      expect(cache.pending('/k#ar'), isNotNull,
          reason: 'the newer request is still in flight');
      second.complete(ok(2));
    });
  });

  group('lifetime from the server', () {
    test('defaults to five minutes', () {
      expect(cache.ttl, const Duration(minutes: 5));
    });

    test('is asked once; a positive number replaces the default', () async {
      var probes = 0;
      Future<int?> probe() async {
        probes++;
        return 60000;
      }

      await cache.ensureTtl(probe);
      await cache.ensureTtl(probe);
      expect(probes, 1);
      expect(cache.ttl, const Duration(minutes: 1));

      cache.write('/k#ar', ok(1), epoch: cache.epoch);
      cache.clearMemory();
      now = now.add(const Duration(seconds: 61));
      expect(cache.read('/k#ar', uri: '/k'), isNull,
          reason: 'the shorter server lifetime applies');
    });

    test('zero, negative, missing or failing answers keep the default',
        () async {
      for (final answer in <Future<int?> Function()>[
        () async => 0,
        () async => -5,
        () async => null,
        () async => throw StateError('offline'),
      ]) {
        final c = ApiResponseCache(prefs: prefs, now: () => now);
        await c.ensureTtl(answer);
        expect(c.ttl, const Duration(minutes: 5));
      }
    });

    test('a failed probe is not retried within the session', () async {
      var probes = 0;
      await cache.ensureTtl(() async {
        probes++;
        throw StateError('offline');
      });
      await cache.ensureTtl(() async {
        probes++;
        return 1000;
      });
      expect(probes, 1);
      expect(cache.ttl, const Duration(minutes: 5));
    });
  });
}
