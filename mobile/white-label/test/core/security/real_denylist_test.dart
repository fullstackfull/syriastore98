import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// Pins the shape of the real hashed denylist (D-023). The file holds no
/// plaintext, so these tests cannot say that a given former-merchant value is
/// in it; they say that it is the list the tools expect (not emptied, not
/// truncated, not malformed, not carrying anything but hashes), and that a
/// list with nothing to enforce is refused instead of silently passing every
/// scan.
void main() {
  const path = 'tool/merchant_generator/legacy_identity_denylist.json';
  late Map<String, Object?> json;
  late List<Map<String, Object?>> entries;

  setUpAll(() {
    json = jsonDecode(File(path).readAsStringSync()) as Map<String, Object?>;
    entries = (json['entries']! as List)
        .map((e) => (e as Map).cast<String, Object?>())
        .toList();
  });

  group('the real list', () {
    test('has the expected schema and algorithm', () {
      expect(json['schema'], 1);
      expect(json['algorithm'], 'sha256');
      expect(json['entries'], isA<List<Object?>>());
    });

    test('has at least sixty hard entries', () {
      final hard = entries.where((e) => e['scope'] == 'hard').length;
      expect(hard, greaterThanOrEqualTo(60));
    });

    test('has only hard and soft entries', () {
      for (final e in entries) {
        expect(e['scope'], anyOf('hard', 'soft'), reason: '${e['id']}');
      }
    });

    test('has unique, non-empty ids', () {
      final ids = entries.map((e) => e['id']).toList();
      for (final id in ids) {
        expect(id, isA<String>());
        expect((id! as String).trim(), isNotEmpty);
      }
      expect(ids.toSet().length, ids.length, reason: 'duplicate ids');
    });

    test('has a category on every entry', () {
      for (final e in entries) {
        expect(e['category'], isA<String>(), reason: '${e['id']}');
        expect((e['category']! as String).trim(), isNotEmpty,
            reason: '${e['id']}');
      }
    });

    test('has a 64-digit lower-case hexadecimal hash on every entry, once', () {
      final pattern = RegExp(r'^[0-9a-f]{64}$');
      final seen = <String>{};
      for (final e in entries) {
        final hash = e['hash'];
        expect(hash, isA<String>(), reason: '${e['id']}');
        expect(pattern.hasMatch(hash! as String), isTrue, reason: '${e['id']}');
        expect(seen.add(hash as String), isTrue,
            reason: '${e['id']}: the same hash twice');
      }
    });

    test('has a length of at least one on every entry', () {
      for (final e in entries) {
        expect(e['length'], isA<int>(), reason: '${e['id']}');
        expect(e['length']! as int, greaterThanOrEqualTo(1),
            reason: '${e['id']}');
      }
    });

    test('has a short non-empty mask on every entry', () {
      for (final e in entries) {
        final mask = e['mask'];
        expect(mask, isA<String>(), reason: '${e['id']}');
        expect((mask! as String).trim(), isNotEmpty, reason: '${e['id']}');
        // four characters and an ellipsis at most: a longer mask would give
        // the value away
        expect((mask as String).runes.length, lessThanOrEqualTo(5),
            reason: '${e['id']}');
      }
    });

    test('carries nothing but the six fields (no plaintext)', () {
      const allowed = {'id', 'category', 'scope', 'hash', 'length', 'mask'};
      for (final e in entries) {
        expect(allowed.containsAll(e.keys), isTrue,
            reason: '${e['id']} has ${e.keys.toSet().difference(allowed)}');
      }
      expect(json.keys.toSet(),
          {'schema', 'algorithm', 'normalization', 'entries'});
    });

    test('says how its values were normalised, and the loader follows', () {
      final marker = json['normalization'];
      expect(
          marker,
          anyOf(LegacyIdentityDenylist.legacyNormalization,
              LegacyIdentityDenylist.foldedNormalization));
      final list = LegacyIdentityDenylist.fromJson(json);
      expect(list.foldArabic,
          marker == LegacyIdentityDenylist.foldedNormalization);
    });

    test('is accepted by the loader, entry for entry', () {
      final list = LegacyIdentityDenylist.fromJson(json);
      expect(list.entries.length, entries.length);
      expect(list.entries.map((e) => e.id), entries.map((e) => e['id']));
      expect(list.entries.where((e) => e.isHard), isNotEmpty);
    });
  });

  group('a list that enforces nothing is refused', () {
    Map<String, Object?> listOf(List<Object?> entries) => <String, Object?>{
          'schema': 1,
          'algorithm': 'sha256',
          'normalization': LegacyIdentityDenylist.foldedNormalization,
          'entries': entries,
        };
    final hash = '0' * 64;
    Map<String, Object?> entry(String scope, String id) => <String, Object?>{
          'id': id,
          'category': 'c',
          'scope': scope,
          'hash': hash,
          'length': 5,
          'mask': 'x…',
        };

    test('an empty entries list', () {
      expect(() => LegacyIdentityDenylist.fromJson(listOf(<Object?>[])),
          throwsFormatException);
    });

    test('only soft entries', () {
      expect(
          () => LegacyIdentityDenylist.fromJson(
              listOf(<Object?>[entry('soft', 'a'), entry('soft', 'b')])),
          throwsFormatException);
    });

    test('one hard entry is enough', () {
      final list = LegacyIdentityDenylist.fromJson(
          listOf(<Object?>[entry('soft', 'a'), entry('hard', 'b')]));
      expect(list.entries.length, 2);
    });

    test('allowEmpty accepts an empty list, which then finds nothing', () {
      final list = LegacyIdentityDenylist.fromJson(listOf(<Object?>[]),
          allowEmpty: true);
      expect(list.entries, isEmpty);
      expect(list.scanText('anything at all'), isEmpty);
      expect(list.scanBytes(utf8.encode('anything at all')), isEmpty);
      expect(list.matchesValue('anything'), isFalse);
    });

    test('allowEmpty accepts a list of soft entries only', () {
      final list = LegacyIdentityDenylist.fromJson(
          listOf(<Object?>[entry('soft', 'a')]),
          allowEmpty: true);
      expect(list.entries.length, 1);
    });

    test('allowEmpty does not excuse a malformed list', () {
      for (final bad in <Object?>[
        null,
        <String, Object?>{'schema': 2, 'algorithm': 'sha256', 'entries': []},
        <String, Object?>{'schema': 1, 'algorithm': 'md5', 'entries': []},
        <String, Object?>{'schema': 1, 'algorithm': 'sha256'},
        <String, Object?>{
          'schema': 1,
          'algorithm': 'sha256',
          'normalization': LegacyIdentityDenylist.foldedNormalization,
          'entries': 'x'
        },
        listOf(<Object?>[
          <String, Object?>{'id': 'x'}
        ]),
      ]) {
        expect(() => LegacyIdentityDenylist.fromJson(bad, allowEmpty: true),
            throwsFormatException);
      }
    });

    test('an entry whose length is absurd is refused', () {
      for (final length in <Object?>[0, -1, 4097, 1 << 40, 'x', null, 1.5]) {
        final bad = listOf(<Object?>[
          entry('hard', 'ok'),
          <String, Object?>{...entry('hard', 'bad'), 'length': length},
        ]);
        expect(
            () => LegacyIdentityDenylist.fromJson(bad), throwsFormatException,
            reason: '$length');
      }
      // the longest length accepted
      expect(
          LegacyIdentityDenylist.fromJson(listOf(<Object?>[
            <String, Object?>{...entry('hard', 'long'), 'length': 4096},
          ])).entries.length,
          1);
    });

    test('a list built in memory refuses such an entry too', () {
      for (final length in [0, -3, 4097, 1 << 40]) {
        expect(
            () => LegacyIdentityDenylist([
                  DenylistEntry(
                      id: 'x',
                      category: 'c',
                      scope: 'hard',
                      hash: hash,
                      length: length,
                      mask: 'x…'),
                ]),
            throwsArgumentError,
            reason: '$length');
      }
    });

    test('the constructor itself still builds an empty list', () {
      // tests and tools that build a list in memory are not affected
      expect(LegacyIdentityDenylist(const <DenylistEntry>[]).entries, isEmpty);
    });
  });
}
