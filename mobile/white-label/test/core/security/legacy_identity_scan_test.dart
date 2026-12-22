import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// A fictional "former merchant". The real denylist stores only hashes; these
/// tests build their own from fictional plaintext so the scanner's behaviour is
/// pinned without any real identifier appearing in the repository.
void main() {
  final apiKey = 'AIza${'Sy'}OLDSHOPOLDSHOPOLDSHOPOLDSHOPOLDSH';
  final denylist = LegacyIdentityDenylist([
    DenylistEntry.fromPlain(
        'project_id', 'firebase_project_id', 'hard', 'oldshop-1a2b3'),
    DenylistEntry.fromPlain(
        'project_number', 'firebase_project_number', 'hard', '123456789012'),
    DenylistEntry.fromPlain(
        'app_hex', 'firebase_app_id_part', 'hard', 'abcdef0123456789abcdef'),
    DenylistEntry.fromPlain('api_key', 'firebase_api_key', 'hard', apiKey),
    DenylistEntry.fromPlain(
        'package', 'package_bundle_id', 'hard', 'com.oldshop.app'),
    DenylistEntry.fromPlain('host', 'brand_host', 'hard', 'oldshop.com'),
    DenylistEntry.fromPlain('api_host', 'api_host', 'hard', 'api.oldshop.test'),
    DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
    DenylistEntry.fromPlain(
        'brand_two_words', 'brand_name', 'hard', 'Old Shop Pharmacy'),
    DenylistEntry.fromPlain('brand_ar', 'brand_name', 'hard', 'صيدلية القديمة'),
    DenylistEntry.fromPlain(
        'vendor', 'template_vendor', 'soft', 'acmetemplates'),
  ]);

  Set<String> ids(List<LegacyIdentityHit> hits) =>
      hits.map((h) => h.id).toSet();

  group('what is found', () {
    test('a whole value inside JSON, with its line number', () {
      final hits =
          denylist.scanText('{\n  "project_id": "oldshop-1a2b3",\n  "x": 1\n}');
      // the dash-separated brand part of the id is a finding of its own
      expect(ids(hits), {'project_id', 'brand'});
      expect(hits.map((h) => h.line).toSet(), {2});
    });

    test('a value inside a URL, a path, an e-mail and a reverse-DNS id', () {
      expect(
          ids(denylist.scanText('GET https://api.oldshop.test/api/v1/config')),
          containsAll({'api_host'}));
      expect(ids(denylist.scanText('src/main/kotlin/oldshop/app/Main.kt')),
          {'brand'});
      // the package id is found whole, and its brand segment on its own
      expect(ids(denylist.scanText('applicationId = "com.oldshop.app"')),
          {'package', 'brand'});
      expect(ids(denylist.scanText('mail info@oldshop.com now')),
          containsAll({'host'}));
      expect(ids(denylist.scanText('www.oldshop.com/path')),
          containsAll({'host'}));
    });

    test('parts of Firebase app ids and the project number', () {
      final hits = denylist.scanText(
          '"mobilesdk_app_id": "1:123456789012:android:abcdef0123456789abcdef"');
      expect(ids(hits), {'project_number', 'app_hex'});
    });

    test('the project number inside an OAuth client id and its reversed form',
        () {
      expect(
          ids(denylist.scanText(
              '"client_id": "123456789012-abcdefghijklmnop.apps.googleusercontent.com"')),
          {'project_number'});
      expect(
          ids(denylist.scanText(
              'com.googleusercontent.apps.123456789012-abcdefghijklmnop')),
          {'project_number'});
    });

    test('an API key and a case variant', () {
      expect(ids(denylist.scanText('key=$apiKey')), {'api_key'});
      expect(ids(denylist.scanText('PROJECT OLDSHOP-1A2B3 here')),
          {'project_id', 'brand'});
    });

    test('multi-word and Arabic names, whatever the case or spacing', () {
      expect(ids(denylist.scanText('Welcome to OLD   SHOP pharmacy!')),
          {'brand_two_words'});
      expect(ids(denylist.scanText('مرحبا بكم في صيدلية القديمة اليوم')),
          {'brand_ar'});
    });

    test('binary metadata: text hiding between control bytes', () {
      final bytes = <int>[
        0x89,
        0x50,
        0x4e,
        0x47,
        0,
        0,
        1,
        2,
        ...utf8.encode('<x:user>oldshop</x:user>'),
        0,
        3
      ];
      expect(ids(denylist.scanBytes(bytes)), {'brand'});
      final arabic = <int>[0, 0, ...utf8.encode('صيدلية القديمة'), 0];
      expect(ids(denylist.scanBytes(arabic)), {'brand_ar'});
    });

    test('soft entries are reported with their scope', () {
      final hits = denylist.scanText('powered by AcmeTemplates');
      expect(hits.single.scope, 'soft');
      expect(
          denylist.scanText('powered by AcmeTemplates').where((h) => h.isHard),
          isEmpty);
    });
  });

  group('what is not found', () {
    test('masked and hashed documentation forms', () {
      expect(denylist.scanText('project olds… (a1b2c3d4), key AIza…, 1234…'),
          isEmpty);
    });

    test('ordinary words, near misses and other projects', () {
      expect(
          denylist.scanText(
              'old shop owners; shopping; oldshops are not oldshop2-1a2b4; 123456789013; com.oldshop2.app'),
          isEmpty);
    });

    test('empty and whitespace-only input', () {
      expect(denylist.scanText(''), isEmpty);
      expect(denylist.scanText('  \n \t '), isEmpty);
      expect(denylist.scanBytes(const <int>[]), isEmpty);
    });
  });

  group('whole-value check (Firebase ids, hosts, package names)', () {
    test('matches the normalised value only', () {
      expect(denylist.matchesValue(' OldShop-1A2B3 '), isTrue);
      expect(denylist.matchesValue('com.oldshop.app'), isTrue);
      expect(denylist.matchesValue('acme-shop'), isFalse);
      expect(denylist.matchesValue('oldshop-1a2b3-extra'), isFalse);
      expect(denylist.matchesValue(''), isFalse);
    });

    test('soft entries do not count as a match', () {
      expect(denylist.matchesValue('acmetemplates'), isFalse);
    });
  });

  group('the data never carries plaintext', () {
    test('hits and the serialised list contain hashes, ids and masks only', () {
      final hit = denylist
          .scanText('oldshop-1a2b3')
          .singleWhere((h) => h.id == 'project_id');
      expect(hit.toString(), isNot(contains('oldshop')));
      expect(hit.mask, 'olds…');
      final json = jsonEncode(denylist.toJson());
      for (final plain in [
        'oldshop',
        '123456789012',
        'abcdef0123',
        'Old Shop',
        apiKey
      ]) {
        expect(json.toLowerCase(), isNot(contains(plain.toLowerCase())),
            reason: plain);
      }
      final again = LegacyIdentityDenylist.fromJson(jsonDecode(json));
      expect(ids(again.scanText('oldshop-1a2b3 123456789012')),
          {'project_id', 'brand', 'project_number'});
    });

    test('a malformed list is rejected rather than ignored', () {
      for (final bad in <Object?>[
        null,
        <String, Object?>{
          'schema': 2,
          'algorithm': 'sha256',
          'entries': <Object?>[]
        },
        <String, Object?>{
          'schema': 1,
          'algorithm': 'md5',
          'entries': <Object?>[]
        },
        <String, Object?>{
          'schema': 1,
          'algorithm': 'sha256',
          'entries': <Object?>[
            <String, Object?>{
              'id': 'x',
              'category': 'c',
              'scope': 'hard',
              'hash': 'zz',
              'length': 3
            }
          ]
        },
      ]) {
        expect(
            () => LegacyIdentityDenylist.fromJson(bad), throwsFormatException);
      }
    });
  });
}
