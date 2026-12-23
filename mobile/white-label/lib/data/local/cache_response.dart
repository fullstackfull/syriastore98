import 'package:drift/drift.dart';
import 'package:drift_flutter/drift_flutter.dart';
part 'cache_response.g.dart';

class CacheResponse extends Table {
  IntColumn get id => integer().autoIncrement()();
  TextColumn get endPoint => text().unique()();
  TextColumn get header => text()();
  TextColumn get response => text()();
  BoolColumn get isSuccess => boolean().withDefault(const Constant(true))(); // Change to BoolColumn
}


@DriftDatabase(tables: [CacheResponse])
class AppDatabase extends _$AppDatabase {
  AppDatabase() : super(_openConnection());

  /// Opens the same schema on another executor (tests use a file or memory).
  AppDatabase.forExecutor(super.executor);

  /// 1: original. 2: headers stored with a credential are blanked.
  @override
  int get schemaVersion => 2;

  @override
  MigrationStrategy get migration => MigrationStrategy(
        onUpgrade: (Migrator m, int from, int to) async {
          if (from < 2) {
            // Builds before the cache-header sanitiser wrote the full request
            // headers, `Authorization: Bearer <token>` included, next to every
            // cached response. The column is never read back by the app, so
            // blanking it loses nothing; rows without credentials are kept.
            //
            // A plain UPDATE leaves the old bytes in the file (SQLite does not
            // erase freed space unless secure_delete is on, and the SQLite
            // builds shipped with the app do not enable it), so overwrite them
            // here and compact the file in beforeOpen.
            await customStatement('PRAGMA secure_delete = ON');
            await customStatement("UPDATE cache_response SET header = '{}' "
                "WHERE lower(header) LIKE '%authorization%' "
                "OR lower(header) LIKE '%cookie%'");
          }
        },
        beforeOpen: (OpeningDetails details) async {
          if (details.hadUpgrade && (details.versionBefore ?? 2) < 2) {
            // Best effort: VACUUM drops the freed pages that still hold the
            // old header text. It must never stop the app from opening.
            try {
              await customStatement('VACUUM');
              await customStatement('PRAGMA wal_checkpoint(TRUNCATE)');
            } catch (_) {}
          }
        },
      );

  static QueryExecutor _openConnection() {
    return driftDatabase(name: 'cache_response_new_db');
  }

  Future<int> insertCacheResponse(CacheResponseCompanion entry) async {
    // final existing = await (select(cacheResponse)..where((tbl) => tbl.endPoint.equals(entry.endPoint as String))).getSingleOrNull();
    // if (existing == null) {
    //   return await into(cacheResponse).insert(entry);
    // } else {
    //   await update(cacheResponse).replace(entry);
    // }
    return await into(cacheResponse).insert(entry);
  }


  Future<List<CacheResponseData>> getAllCacheResponses() async {
    return await select(cacheResponse).get();
  }


  Future<CacheResponseData?> getCacheResponseById(String endPoint) async {
    return await (select(cacheResponse)..where((tbl) => tbl.endPoint.equals(endPoint)))
        .getSingleOrNull();
  }


  Future<int> updateCacheResponse(String endPoint, CacheResponseCompanion entry) async {
    return await (update(cacheResponse)..where((tbl) => tbl.endPoint.equals(endPoint)))
        .write(entry);
  }


  Future<int> deleteCacheResponse(int id) async {
    return await (delete(cacheResponse)..where((tbl) => tbl.id.equals(id)))
        .go();
  }

  Future<int> deleteCacheResponseByEndpoint(String endPoint) async {
    return await (delete(cacheResponse)..where((tbl) => tbl.endPoint.equals(endPoint)))
        .go();
  }

  Future<int> deleteCacheResponsesByPrefix(String prefix) async {
    return await (delete(cacheResponse)..where((tbl) => tbl.endPoint.like('$prefix%')))
        .go();
  }


  /// Deletes every row except those whose key starts with one of
  /// [keepPrefixes] or equals one of [keepKeys] (see `publicCachePrefixes` and
  /// `publicCacheKeys`). Used when a session ends: a cached order list or wish
  /// list belongs to the user who fetched it.
  Future<int> deleteUserScopedCache({
    required Iterable<String> keepPrefixes,
    Iterable<String> keepKeys = const <String>[],
  }) {
    final statement = delete(cacheResponse);
    statement.where((tbl) {
      Expression<bool> keep = const Constant(false);
      for (final prefix in keepPrefixes) {
        keep = keep | tbl.endPoint.like('$prefix%');
      }
      for (final key in keepKeys) {
        keep = keep | tbl.endPoint.equals(key);
      }
      return keep.not();
    });
    return statement.go();
  }

  Future<int> clearCacheResponses() async {
    return await delete(cacheResponse).go();
  }



}
