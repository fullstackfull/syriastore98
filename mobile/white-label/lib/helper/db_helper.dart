import 'package:syriapharmacy/data/local/cache_response.dart';
import 'package:syriapharmacy/data/local/public_cache_prefixes.dart';
import 'package:syriapharmacy/main.dart';

class DbHelper {
  static Future<void> insertOrUpdate(
      {required String id, required CacheResponseCompanion data}) async {
    final response = await database.getCacheResponseById(id);

    if (response != null) {
      await database.updateCacheResponse(id, data);
    } else {
      await database.insertCacheResponse(data);
    }
  }

  /// Called when a session ends: drops every cached row that may belong to
  /// the signed-in user and keeps the public ones.
  static Future<void> clearUserScopedCache() async {
    await database.deleteUserScopedCache(
        keepPrefixes: publicCachePrefixes, keepKeys: publicCacheKeys);
  }
}
