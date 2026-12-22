import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// An entry that carries separators of its own (an e-mail address, a Firebase
/// project id with hyphens, a host, an app id with colons) is found inside a
/// longer token: the pieces of a token are also joined with the separator
/// characters the text has between them. Every value is fictional.
void main() {
  // The same entries under both hashing rules: the real file follows the
  // legacy rule, a list built in memory the folded one.
  for (final fold in [false, true]) {
    group('entries that carry separators (foldArabic: $fold)', () {
      final d = LegacyIdentityDenylist([
        DenylistEntry.fromPlain(
            'email', 'contact', 'hard', 'info@zephyrmart.example',
            foldArabic: fold),
        DenylistEntry.fromPlain(
            'project', 'firebase_project_id', 'hard', 'zephyr-mart-12345',
            foldArabic: fold),
        DenylistEntry.fromPlain(
            'host', 'api_host', 'hard', 'api.zephyrmart.example',
            foldArabic: fold),
        DenylistEntry.fromPlain(
            'appid', 'firebase_app_id', 'hard', '1:123456789012:android:abc123',
            foldArabic: fold),
        DenylistEntry.fromPlain('under', 'brand_name', 'hard', 'zephyr_mart_x',
            foldArabic: fold),
        DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop',
            foldArabic: fold),
      ], foldArabic: fold);

      Set<String> ids(String text) => d.scanText(text).map((h) => h.id).toSet();

      group('an e-mail address', () {
        for (final text in [
          'info@zephyrmart.example',
          'email: info@zephyrmart.example',
          'mailto:info@zephyrmart.example',
          'mailto:info@zephyrmart.example?subject=Hi',
          'x?email=info@zephyrmart.example&a=1',
          '<a href="mailto:info@zephyrmart.example">write</a>',
          'MAILTO:Info@ZephyrMart.Example',
          'reply-to:info@zephyrmart.example,',
        ]) {
          test(text, () {
            expect(ids(text), contains('email'), reason: text);
          });
        }
      });

      group('a hyphenated project id', () {
        for (final text in [
          'zephyr-mart-12345',
          'projects/zephyr-mart-12345/databases',
          'https://zephyr-mart-12345-default-rtdb.firebaseio.com',
          'https://us-central1-zephyr-mart-12345.cloudfunctions.net/f',
          'zephyr-mart-12345-prod',
          'zephyr-mart-12345-android',
          'staging_zephyr-mart-12345',
          'Zephyr-Mart-12345-Default-RTDB',
          'MyZephyr-Mart-12345',
          'gs://zephyr-mart-12345.appspot.com',
        ]) {
          test(text, () {
            expect(ids(text), contains('project'), reason: text);
          });
        }
      });

      group('a host whose first label is hyphenated in the text', () {
        for (final text in [
          'api.zephyrmart.example',
          'staging-api.zephyrmart.example',
          'https://staging-api.zephyrmart.example/v1',
          'eu_west-api.zephyrmart.example:8443',
          'x-y-api.zephyrmart.example',
        ]) {
          test(text, () {
            expect(ids(text), contains('host'), reason: text);
          });
        }
      });

      test('an app id with colons inside a longer token', () {
        expect(ids('1:123456789012:android:abc123'), contains('appid'));
        expect(ids('app-id-1:123456789012:android:abc123'), contains('appid'));
        expect(ids('x=1:123456789012:android:abc123-debug'), contains('appid'));
      });

      test('an entry with underscores inside a longer token', () {
        expect(ids('zephyr_mart_x'), contains('under'));
        expect(ids('my-zephyr_mart_x-app'), contains('under'));
        expect(ids('release.zephyr_mart_x.json'), contains('under'));
      });

      test('the pieces keep their own separators: a different one is no match',
          () {
        // joined with other separators these are other names
        expect(ids('zephyr.mart.12345'), isNot(contains('project')));
        expect(ids('zephyr_mart_12345-prod'), isNot(contains('project')));
        expect(ids('info.zephyrmart.example'), isNot(contains('email')));
        expect(ids('api-zephyrmart-example'), isNot(contains('host')));
        expect(ids('zephyr-mart-x'), isNot(contains('under')));
      });

      group('an entry inside a longer WORD (no separator) is still no finding',
          () {
        for (final text in [
          'xzephyr-mart-12345',
          'zephyr-mart-12345x',
          'zephyr-mart-123456',
          'zephyr-marts-12345',
          'zephyr-mart-1234',
          'myzephyr-mart-12345-prod',
          'https://us-central1-xzephyr-mart-12345.cloudfunctions.net/f',
          'mailto:xinfo@zephyrmart.example',
          'mailto:info@zephyrmarts.example',
          'mailto:info@zephyrmart.examples',
          'myinfo@zephyrmart.example',
          'info@zephyrmart.example2',
          'staging-xapi.zephyrmart.example',
          'staging-api.zephyrmarts.example',
          'staging-api.zephyrmart.examplex',
          'xapi.zephyrmart.example',
          'x1:123456789012:android:abc123',
          '1:123456789012:android:abc1234',
          'zephyr_mart_xx',
          'xzephyr_mart_x',
        ]) {
          test(text, () {
            expect(ids(text), isEmpty, reason: text);
          });
        }
      });

      test('oldshops and goldshop stay unfound next to separators', () {
        for (final text in [
          'oldshops',
          'goldshop',
          'goldshop-1',
          'oldshops-1',
          'mailto:oldshops@example.test',
          'staging-goldshop.example.test',
          'x-oldshopper-y',
          'goldshop:8443',
        ]) {
          expect(ids(text), isEmpty, reason: text);
        }
        // and the brand itself is found among them
        expect(ids('mailto:oldshop@example.test'), {'brand'});
        expect(ids('staging-oldshop.example.test'), {'brand'});
      });

      test('a finding is reported once per line, with its line number', () {
        final hits = d.scanText('a\nmailto:info@zephyrmart.example\nb');
        expect(hits.single.id, 'email');
        expect(hits.single.line, 2);
      });
    });
  }

  group('camelCase humps keep the separators the text has between segments',
      () {
    final d = LegacyIdentityDenylist([
      DenylistEntry.fromPlain('id', 'c', 'hard', 'zephyrmart-12345'),
    ]);
    Set<String> ids(String text) => d.scanText(text).map((h) => h.id).toSet();

    test('a name that starts inside a camelCase segment', () {
      expect(ids('zephyrmart-12345'), {'id'});
      expect(ids('MyZephyrMart-12345'), {'id'});
      expect(ids('myZephyrMart-12345-prod'), {'id'});
    });

    test('but not with another separator or inside a longer word', () {
      expect(ids('MyZephyrMart_12345'), isEmpty);
      expect(ids('MyZephyrMarts-12345'), isEmpty);
      expect(ids('MyZephyrMart-123456'), isEmpty);
    });
  });

  group('the cap on the number of pieces joined with their separators', () {
    final d = LegacyIdentityDenylist([
      DenylistEntry.fromPlain('four', 'c', 'hard', 'ab-cd-ef-gh'),
      DenylistEntry.fromPlain('five', 'c', 'hard', 'ab-cd-ef-gh-ij'),
    ]);
    Set<String> ids(String text) => d.scanText(text).map((h) => h.id).toSet();

    test('four pieces inside a longer token are found', () {
      expect(ids('x-ab-cd-ef-gh-y'), {'four'});
      expect(ids('mailto:ab-cd-ef-gh'), {'four'});
      expect(ids('ab-cd-ef-gh-ij-kl'), {'four'});
    });

    test('five pieces are found as a whole word, not inside a longer token',
        () {
      // the documented cap: a run is at most four pieces long
      expect(ids('ab-cd-ef-gh-ij'), {'four', 'five'});
      expect(ids('x ab-cd-ef-gh-ij y'), {'four', 'five'});
      expect(ids('x-ab-cd-ef-gh-ij'), {'four'});
      expect(ids('ab-cd-ef-gh-ij-y'), {'four'});
    });

    test('a very long token is scanned in bounded work and finds nothing', () {
      final long = List<String>.generate(40, (i) => 'p$i').join('-');
      expect(ids(long), isEmpty);
    });
  });
}
