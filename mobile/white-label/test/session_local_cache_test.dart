import 'package:drift/drift.dart' show Value;
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/local/cache_response.dart';
import 'package:syriapharmacy/data/local/public_cache_prefixes.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

Future<void> _put(AppDatabase db, String key) => db.insertCacheResponse(
      CacheResponseCompanion(
        endPoint: Value(key),
        header: const Value('{}'),
        response: const Value('{"rows":[1]}'),
      ),
    );

void main() {
  late AppDatabase db;
  setUp(() => db = AppDatabase.forExecutor(NativeDatabase.memory()));
  tearDown(() => db.close());

  test(
      'a sign-out removes cached rows that may belong to the user, keeps public ones',
      () async {
    final keep = [
      AppConstants.configUri, // the row SplashController really writes
      '${AppConstants.configUri}#ar',
      '${AppConstants.configUri}#en',
      '${AppConstants.themeHomeUri}::home',
    ];
    final drop = [
      '${AppConstants.orderUri}#ar', // the signed-in user's orders
      '/api/v1/customer/wish-list#ar',
      '/api/v1/some/new/endpoint#ar', // anything unknown is private by default
      '/api/v1/configuration/other#ar', // not the config endpoint itself
      '${AppConstants.configUri}/other', // a longer path is not the config row
    ];
    for (final key in [...keep, ...drop]) {
      await _put(db, key);
    }

    final removed = await db.deleteUserScopedCache(
        keepPrefixes: publicCachePrefixes, keepKeys: publicCacheKeys);

    expect(removed, drop.length);
    final left = (await db.getAllCacheResponses()).map((r) => r.endPoint);
    expect(left.toSet(), keep.toSet());
  });

  test('with nothing cached it is a no-op', () async {
    expect(
        await db.deleteUserScopedCache(
            keepPrefixes: publicCachePrefixes, keepKeys: publicCacheKeys),
        0);
  });
}
