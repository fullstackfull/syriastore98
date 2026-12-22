import 'dart:io';

import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/local/cache_response.dart';

/// The schema as shipped before the credential clean-up (version 1).
class _SchemaV1 extends AppDatabase {
  _SchemaV1(super.executor) : super.forExecutor();

  @override
  int get schemaVersion => 1;
}

Future<CacheResponseCompanion> _row(String endPoint, String header) async =>
    CacheResponseCompanion.insert(
      endPoint: endPoint,
      header: header,
      response: '{"ok":true}',
    );

void main() {
  late Directory dir;
  late File file;

  setUp(() {
    dir = Directory.systemTemp.createTempSync('cache_migration_test');
    file = File('${dir.path}/cache.sqlite');
  });
  tearDown(() => dir.deleteSync(recursive: true));

  test(
      'upgrading from v1 blanks headers that hold a bearer token, nothing else',
      () async {
    final old = _SchemaV1(NativeDatabase(file));
    await old.insertCacheResponse(await _row('/api/v1/products/latest',
        '{"Authorization":"Bearer abc123-secret","lang":"ar"}'));
    await old.insertCacheResponse(await _row('/api/v1/categories',
        '{"authorization":"Bearer other-secret","X-Platform":"android"}'));
    await old.insertCacheResponse(
        await _row('dynamic_theme_home', '{"revision":"r42"}'));
    await old.close();

    final upgraded = AppDatabase.forExecutor(NativeDatabase(file));
    addTearDown(upgraded.close);

    final rows = {
      for (final r in await upgraded.getAllCacheResponses()) r.endPoint: r
    };
    expect(rows['/api/v1/products/latest']!.header, '{}');
    expect(rows['/api/v1/categories']!.header, '{}');
    for (final row in rows.values) {
      expect(row.header.toLowerCase(), isNot(contains('bearer')));
      expect(row.response, '{"ok":true}', reason: 'bodies are untouched');
    }
    expect(rows['dynamic_theme_home']!.header, '{"revision":"r42"}',
        reason: 'rows without credentials are untouched');
  });

  test('the old token bytes are gone from the file, not just from the column',
      () async {
    // SQLite keeps the bytes of an UPDATEd value in free space unless
    // secure_delete is on. Some builds (e.g. the container's) enable it by
    // default; the ones shipped in the app do not, so turn it OFF explicitly
    // to test the production default.
    void insecure(dynamic db) => db.execute('PRAGMA secure_delete = OFF');
    const marker = 'MARKER-TOKEN-7f3a9c2e';

    final old = _SchemaV1(NativeDatabase(file, setup: insecure));
    for (var i = 0; i < 20; i++) {
      await old.insertCacheResponse(await _row(
          '/api/v1/e$i', '{"Authorization":"Bearer $marker-$i","lang":"ar"}'));
    }
    await old.insertCacheResponse(
        await _row('/api/v1/cookie', '{"Set-Cookie":"sid=$marker-cookie"}'));
    await old.close();

    final upgraded =
        AppDatabase.forExecutor(NativeDatabase(file, setup: insecure));
    final rows = await upgraded.getAllCacheResponses();
    expect(rows.map((r) => r.header).toSet(), {'{}'});
    await upgraded.close();

    for (final entity in dir.listSync().whereType<File>()) {
      final bytes = String.fromCharCodes(entity.readAsBytesSync());
      expect(bytes.contains(marker), isFalse,
          reason: '${entity.path.split('/').last} still holds the old token');
    }
  });

  test('a new database starts at the current schema without touching rows',
      () async {
    final fresh = AppDatabase.forExecutor(NativeDatabase(file));
    addTearDown(fresh.close);
    await fresh
        .insertCacheResponse(await _row('/api/v1/categories', '{"lang":"ar"}'));
    expect((await fresh.getAllCacheResponses()).single.header, '{"lang":"ar"}');
    expect(fresh.schemaVersion, greaterThan(1));
  });
}
