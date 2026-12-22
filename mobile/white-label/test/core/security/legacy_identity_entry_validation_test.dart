import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// An entry the scanner can never find is a hole in the list that nobody would
/// notice, so DenylistEntry.fromPlain refuses to build one. Every value is
/// fictional.
void main() {
  Matcher rejectedWithoutTheValue(String secret) => throwsA(
        isA<ArgumentError>().having(
            (e) => e.toString().toLowerCase(),
            'message',
            allOf(isNot(contains(secret.toLowerCase())),
                contains('cannot be matched'))),
      );

  group('an entry the scanner cannot find is refused', () {
    const unmatchable = <String>[
      'Zephyr & Mart',
      "Zephyr's Mart",
      '@zephyrmart',
      '#zephyrmart',
      'zephyrmart.',
      '-zephyrmart',
      'zephyrmart!',
      '"zephyrmart"',
      'Zephyr, Mart',
      'Care, delivered',
      '(zephyr mart)',
      'zephyr\nmart',
      'com\\zephyr\\mart',
      '+963123456789',
      '\u2018zephyrmart\u2019',
      'zephyr \u2014 mart',
      'one two three four five',
      'a b c d e',
    ];
    for (final plain in unmatchable) {
      test(plain.replaceAll('\n', r'\n'), () {
        expect(
            () => DenylistEntry.fromPlain('brand', 'brand_name', 'hard', plain),
            throwsArgumentError);
      });
    }

    test('an empty or blank value', () {
      for (final plain in ['', ' ', '\t\n', '\u200B', '\u00AD\u200E']) {
        expect(() => DenylistEntry.fromPlain('x', 'c', 'hard', plain),
            throwsArgumentError,
            reason: plain.codeUnits.toString());
      }
    });

    test('the message names the entry, never the value', () {
      for (final plain in ['Zephyr & Mart', '@zephyrmart', 'zephyrmart!']) {
        expect(
            () => DenylistEntry.fromPlain('brand', 'brand_name', 'hard', plain),
            rejectedWithoutTheValue('zephyr'));
        expect(
            () => DenylistEntry.fromPlain('brand', 'brand_name', 'hard', plain),
            throwsA(isA<ArgumentError>()
                .having((e) => e.toString(), 'message', contains('"brand"'))));
      }
    });

    test('a soft entry is checked too', () {
      expect(() => DenylistEntry.fromPlain('v', 'vendor', 'soft', '@vendor'),
          throwsArgumentError);
    });
  });

  group('every shape the tools use is accepted and found', () {
    const matchable = <String, String>{
      'project id': 'oldshop-1a2b3',
      'project number': '123456789012',
      'hex part': 'abcdef0123456789abcdef',
      'api key': 'AIzaSyOLDSHOPOLDSHOPOLDSHOPOLDSHOPOLDSH',
      'package': 'com.oldshop.app',
      'host': 'oldshop.com',
      'api host': 'api.oldshop.test',
      'brand': 'oldshop',
      'two words': 'Old Shop Pharmacy',
      'four words': 'A World Of Zephyr',
      'mixed case and spaces': '  Zephyr    MART ',
      'app id': '1:123456789012:android:abcdef0123456789abcdef',
      'reversed client id':
          'com.googleusercontent.apps.123456789012-abcdefghijklmnop',
      'url scheme': 'fb123456789012',
      'url': 'https://oldshop.example/path',
      'e-mail': 'info@oldshop.example',
      'path': 'com/zephyr/mart',
      'longer path': 'src/main/kotlin/com/zephyr/mart',
      'arabic': '\u0645\u062A\u062C\u0631 \u0627\u0644\u0632\u0641\u064A\u0631',
      'arabic with marks and hamza':
          '\u0623\u064E\u0643\u0640\u0627\u062F\u064A\u0645\u064A\u0629',
      'certificate sha1':
          '50:47:a1:b2:c3:d4:e5:f6:a7:b8:c9:d0:e1:f2:03:14:25:36:47:58',
      'camel case': 'ZephyrMart',
      'a name with a zero-width mark inside': 'old\u200Bshop',
      'a dotted label with a dash': 'zephyr-mart.example',
    };
    matchable.forEach((name, plain) {
      test(name, () {
        final entry = DenylistEntry.fromPlain('e', 'c', 'hard', plain);
        final list = LegacyIdentityDenylist([entry]);
        expect(list.scanText(plain).map((h) => h.id), ['e']);
        expect(list.scanText('prefix $plain suffix').map((h) => h.id), ['e'],
            reason: 'inside a sentence');
        expect(list.scanText('{"k": "$plain"}').map((h) => h.id), ['e'],
            reason: 'inside JSON');
      });
    });

    test('the mask and the hash are those of the plain value', () {
      final e = DenylistEntry.fromPlain('e', 'c', 'hard', ' Zephyr Mart ');
      expect(e.mask, 'Zeph\u2026');
      expect(e.length, 'zephyr mart'.length);
    });
  });

  group('path-like entries', () {
    final path = LegacyIdentityDenylist([
      DenylistEntry.fromPlain('dir', 'package_path', 'hard', 'com/zephyr/mart'),
    ]);
    Set<String> ids(String text) =>
        path.scanText(text).map((h) => h.id).toSet();

    test('are found in a longer path, whatever follows', () {
      expect(ids('com/zephyr/mart'), {'dir'});
      expect(ids('src/main/kotlin/com/zephyr/mart/MainActivity.kt'), {'dir'});
      expect(ids('/com/zephyr/mart/'), {'dir'});
      expect(ids('path = "app/src/main/java/com/zephyr/mart"'), {'dir'});
      expect(ids('COM/Zephyr/Mart/Main.kt'), {'dir'});
      expect(ids('com//zephyr///mart'), {'dir'});
    });

    test('are not found in a different path', () {
      expect(ids('com/zephyr/marts'), isEmpty);
      expect(ids('xcom/zephyr/mart'), isEmpty);
      expect(ids('com/zephyr2/mart'), isEmpty);
      expect(ids('com/zephyr'), isEmpty);
      expect(ids('com/mart/zephyr'), isEmpty);
      expect(ids('com.zephyr.mart'), isEmpty);
      expect(ids('com zephyr mart'), isEmpty);
      expect(ids('zephyr/mart'), isEmpty);
    });

    test('a run of segments is at most eight long', () {
      final deep = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('deep', 'c', 'hard', 'a/b/c/d/e/f/g/h'),
      ]);
      expect(deep.scanText('x/a/b/c/d/e/f/g/h/y').map((h) => h.id), ['deep']);
      expect(
          () =>
              DenylistEntry.fromPlain('deep', 'c', 'hard', 'q/a/b/c/d/e/f/g/h'),
          returnsNormally); // the whole token is always tested
    });
  });
}
