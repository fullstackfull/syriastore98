import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// A name is also written joined: zephyr_mart, zephyr-mart, zephyr.mart,
/// ZephyrMart, zephyrmart_logo.png. Every value is fictional.
void main() {
  // two words in the entry
  final spaced = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('spaced', 'brand_name', 'hard', 'Zephyr Mart'),
  ]);
  // one word in the entry, made of two words
  final joined = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('joined', 'brand_name', 'hard', 'zephyrmart'),
  ]);
  final three = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('three', 'brand_name', 'hard', 'Old Zephyr Mart'),
  ]);
  final four = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('four', 'brand_name', 'hard', 'A World Of Zephyr'),
  ]);
  final both = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('spaced', 'brand_name', 'hard', 'Zephyr Mart'),
    DenylistEntry.fromPlain('joined', 'brand_name', 'hard', 'zephyrmart'),
    DenylistEntry.fromPlain('single', 'brand_name', 'hard', 'oldshop'),
  ]);

  Set<String> ids(LegacyIdentityDenylist d, String text) =>
      d.scanText(text).map((h) => h.id).toSet();

  group('a multi-word entry is found in every joined shape', () {
    const shapes = <String>[
      'zephyr_mart',
      'zephyr-mart',
      'zephyr.mart',
      'ZephyrMart',
      'zephyrMart',
      'ZEPHYR_MART',
      'Zephyr-Mart',
      'my_zephyr_mart_app',
      'my-zephyr-mart-app',
      'my.zephyr.mart.app',
      'getZephyrMartName',
      'XMLZephyrMartHelper',
      'zephyr__mart',
      'zephyr--mart',
      'zephyr_-.mart',
      'assets/zephyr_mart/logo.png',
      'assets/zephyr-mart_logo.png',
      'https://cdn.example.test/zephyr-mart/logo.png',
      'class ZephyrMartApp extends App {}',
      'import "package:app/zephyr_mart.dart";',
      'com.zephyr.mart.app',
      '"name": "zephyr.mart"',
      '<string name="app">ZephyrMart</string>',
      'x = zephyr_mart + 1',
      'Zephyr Mart',
      'ZEPHYR   MART',
    ];
    for (final text in shapes) {
      test(text, () {
        expect(ids(spaced, text), {'spaced'});
        expect(ids(both, text).contains('spaced'), isTrue);
      });
    }
  });

  group('a single-word entry made of two words is found in joined shapes', () {
    const shapes = <String>[
      'zephyrmart',
      'zephyrmart_logo',
      'zephyrmart_logo.png',
      'assets/zephyrmart_logo.png',
      'my-zephyrmart-app',
      'my_zephyrmart_app',
      'my.zephyrmart.app',
      'ZephyrMart',
      'zephyrMart',
      'zephyr_mart',
      'zephyr-mart',
      'zephyr.mart',
      'ZEPHYR_MART',
      'my_zephyr_mart_app',
      'getZephyrMartName',
      'ic_launcher_zephyrmart.xml',
      'src/main/res/drawable/zephyrmart_logo.png',
      'ZephyrmartLogo',
      '"icon": "assets/zephyrmart_logo.png"',
    ];
    for (final text in shapes) {
      test(text, () {
        expect(ids(joined, text), {'joined'});
        expect(ids(both, text).contains('joined'), isTrue);
      });
    }
  });

  group('three and four words', () {
    test('a capital after a digit starts a new word', () {
      for (final text in [
        'Item2ZephyrMart',
        'v2ZephyrMart',
        'item2_ZephyrMart'
      ]) {
        expect(ids(spaced, text), {'spaced'}, reason: text);
      }
      // a digit after a word stays with it
      expect(ids(spaced, 'Zephyr2Mart'), isEmpty);
      expect(ids(spaced, 'ZephyrMart3'), isEmpty);
    });

    test('three words in every shape', () {
      for (final text in [
        'old_zephyr_mart',
        'old-zephyr-mart',
        'old.zephyr.mart',
        'OldZephyrMart',
        'xx_old_zephyr_mart_yy',
        'assets/OldZephyrMart.png',
        'old zephyr_mart',
      ]) {
        expect(ids(three, text), {'three'}, reason: text);
      }
    });

    test('four words in every shape', () {
      for (final text in [
        'a_world_of_zephyr',
        'a-world-of-zephyr',
        'AWorldOfZephyr',
        'x.a.world.of.zephyr.y',
        'prefix_a_world_of_zephyr_suffix',
        'a world-of zephyr',
      ]) {
        expect(ids(four, text), {'four'}, reason: text);
      }
    });
  });

  group('substrings of longer words are not found', () {
    const notFound = <String>[
      'zephyrmarts',
      'zephyr_marts',
      'zephyrs_mart',
      'xzephyr_mart',
      'zephyr_martini',
      'myzephyrmart',
      'zephyrmartin',
      'zephyrmart2',
      'zephyrmarts_logo.png',
      'my-zephyrmartx-app',
      'my-xzephyrmart-app',
      'zephyr2mart',
      'Zephyr2Mart',
      'zephyr mart2',
      'ZephyrMarty',
      'zephyr1.mart',
      'zephyr_x_mart',
      'zephyr',
      'mart',
      'mart_zephyr',
      'MartZephyr',
      'zephyr.com',
      'oldzephyr_mart',
    ];
    for (final text in notFound) {
      test(text, () {
        expect(ids(both, text).difference({'single'}), isEmpty, reason: text);
      });
    }

    test('oldshops and goldshop stay unfound in any shape', () {
      for (final text in [
        'oldshops',
        'goldshop',
        'goldshop_logo.png',
        'my-goldshop-app',
        'oldshops-app',
        'OldShops',
        'GoldShop',
        'old_shops',
        'gold_shop',
        'oldshopper',
        'assets/oldshopx.png',
        'xoldshop',
        'shopoldshop',
      ]) {
        expect(ids(both, text), isEmpty, reason: text);
      }
    });

    test('words separated by white space are not run together', () {
      // a single-word entry is not found in two separate words
      expect(ids(both, 'old shop owners; zephyr  mart'), {'spaced'});
      expect(ids(joined, 'zephyr mart'), isEmpty);
      expect(ids(both, 'old shop'), isEmpty);
    });

    test('a name spread over five pieces is not found (the documented cap)',
        () {
      final d = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('abcde', 'brand_name', 'hard', 'abcde'),
      ]);
      expect(ids(d, 'abcde'), {'abcde'});
      expect(ids(d, 'ab_c_d_e'), {'abcde'}); // four pieces
      expect(ids(d, 'a_b_c_d_e'), isEmpty); // five pieces
    });

    test('five sub-tokens in a row are not joined into a one-word entry', () {
      // a run is at most four sub-tokens long
      final d = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('abcd', 'brand_name', 'hard', 'abcd'),
      ]);
      expect(ids(d, 'a_b_c_d'), {'abcd'});
      expect(ids(d, 'a_b_c_d_e'), {'abcd'});
      expect(ids(d, 'x_a_b_c_d'), {'abcd'});
      expect(ids(d, 'a_b_c_x_d'), isEmpty);
    });
  });

  group('behaviour that must not change', () {
    final base = LegacyIdentityDenylist([
      DenylistEntry.fromPlain(
          'project_id', 'firebase_project_id', 'hard', 'oldshop-1a2b3'),
      DenylistEntry.fromPlain(
          'package', 'package_bundle_id', 'hard', 'com.oldshop.app'),
      DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
      DenylistEntry.fromPlain(
          'number', 'firebase_project_number', 'hard', '123456789012'),
    ]);

    test('whole values and dotted runs are still found', () {
      expect(ids(base, 'oldshop-1a2b3'), {'project_id', 'brand'});
      expect(
          ids(base, 'applicationId = "com.oldshop.app"'), {'package', 'brand'});
      expect(
          ids(base,
              '"client_id": "123456789012-abcdefghijklmnop.apps.googleusercontent.com"'),
          {'number'});
    });

    test('a different project id and a longer package are not found', () {
      expect(ids(base, 'oldshop2-1a2b3'), isEmpty);
      expect(ids(base, 'com.oldshop2.app'), isEmpty);
      expect(ids(base, '123456789013'), isEmpty);
    });

    test('a whole dotted label is tested, whatever it holds', () {
      // a project id as one label of a host, with its own dash
      expect(ids(base, 'https://api.oldshop-1a2b3.example/v1'),
          {'project_id', 'brand'});
      expect(ids(base, 'api.oldshop-1a2b3.example'), {'project_id', 'brand'});
      expect(ids(base, 'a.b.123456789012.c'), {'number'});
      expect(ids(base, 'x.y.z.com.oldshop.app.q.r'), {'package', 'brand'});
    });

    test('a host inside a longer dotted name, among other labels', () {
      final host = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('host', 'api_host', 'hard', 'api.oldshop.test'),
      ]);
      Set<String> hostIds(String t) =>
          host.scanText(t).map((h) => h.id).toSet();
      expect(hostIds('api.oldshop.test'), {'host'});
      expect(hostIds('cdn.api.oldshop.test.example'), {'host'});
      expect(hostIds('https://cdn.api.oldshop.test:8080/x'), {'host'});
      expect(hostIds('x.api.oldshop.testx'), isEmpty);
      expect(hostIds('api.oldshop2.test'), isEmpty);
    });

    test('a brand with a dash-joined suffix is now found: it is the brand', () {
      // Earlier only id-like parts of a dashed name were looked at; a name that
      // contains the brand as a whole dash-separated part is the brand.
      expect(ids(base, 'oldshop-1a2b4'), {'brand'});
      expect(ids(base, 'my-oldshop-app'), {'brand'});
    });
  });
}
