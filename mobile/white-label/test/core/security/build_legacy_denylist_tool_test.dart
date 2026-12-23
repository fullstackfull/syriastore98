import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import '../../../tool/build_legacy_denylist.dart';

/// tool/build_legacy_denylist.dart turns a PRIVATE list of plain values into
/// the hashed denylist file. Every value below is fictional.
void main() {
  late Directory tmp;

  setUp(() => tmp = Directory.systemTemp.createTempSync('denylist_tool'));
  tearDown(() => tmp.deleteSync(recursive: true));

  // 'akadimiyya al-zafir' (a made-up name), hamza-alef and a fatha
  const arabic = '\u0623\u064E\u0643\u0627\u062F\u064A\u0645\u064A\u0629 '
      '\u0627\u0644\u0632\u0641\u064A\u0631';

  List<Map<String, Object?>> values() => [
        {
          'id': 'host_01',
          'category': 'api_host',
          'scope': 'hard',
          'value': 'api.oldshop.test',
        },
        {
          'id': 'brand_01',
          'category': 'brand_name',
          'scope': 'hard',
          'value': 'Zephyr Mart',
        },
        {
          'id': 'brand_02',
          'category': 'brand_name',
          'scope': 'hard',
          'value': arabic,
        },
        {
          'id': 'vendor_01',
          'category': 'template_vendor',
          'scope': 'soft',
          'value': 'AcmeTemplates',
        },
      ];

  String write(Object? content, [String name = 'values.json']) {
    final f = File('${tmp.path}/$name')
      ..writeAsStringSync(content is String ? content : jsonEncode(content));
    return f.path;
  }

  ({int code, String out, String err}) run(List<String> args) {
    final out = StringBuffer();
    final err = StringBuffer();
    final code = runBuildLegacyDenylist(args, out: out, err: err);
    return (code: code, out: out.toString(), err: err.toString());
  }

  group('a good list', () {
    test('is written to standard output in the folded form', () {
      final r = run([write(values())]);
      expect(r.code, 0, reason: r.err);
      final json = jsonDecode(r.out) as Map<String, Object?>;
      expect(json['schema'], 1);
      expect(json['algorithm'], 'sha256');
      expect(json['normalization'], LegacyIdentityDenylist.foldedNormalization);
      final entries = (json['entries']! as List).cast<Map<String, Object?>>();
      expect(entries.map((e) => e['id']),
          ['host_01', 'brand_01', 'brand_02', 'vendor_01']);
      expect(entries.map((e) => e['scope']), ['hard', 'hard', 'hard', 'soft']);
      expect(entries[0]['hash'], sha256OfString('api.oldshop.test'));
      expect(entries[1]['hash'], sha256OfString('zephyr mart'));
      // the Arabic value is folded: plain alef, no fatha
      expect(
          entries[2]['hash'],
          sha256OfString(
              '\u0627\u0643\u0627\u062F\u064A\u0645\u064A\u0629 \u0627\u0644\u0632\u0641\u064A\u0631'));
      expect(entries[3]['hash'], sha256OfString('acmetemplates'));
      expect(entries[0]['length'], 'api.oldshop.test'.length);
      expect(r.out.endsWith('\n'), isTrue);
    });

    test('loads, and finds each value in text', () {
      final r = run([write(values())]);
      final list = LegacyIdentityDenylist.fromJson(jsonDecode(r.out));
      expect(list.foldArabic, isTrue);
      expect(list.entries.length, 4);
      Set<String> ids(String t) => list.scanText(t).map((h) => h.id).toSet();
      expect(ids('GET https://api.oldshop.test/v1'), contains('host_01'));
      expect(ids('Welcome to ZephyrMart!'), {'brand_01'});
      expect(
          ids('x \u0627\u0643\u0627\u062F\u064A\u0645\u064A\u0629 '
              '\u0627\u0644\u0632\u0641\u064A\u0631 y'),
          {'brand_02'});
      expect(ids('by acmetemplates'), {'vendor_01'});
    });

    test('carries no plaintext: only hashes, ids, lengths and masks', () {
      final r = run([write(values())]);
      final lower = r.out.toLowerCase();
      for (final secret in [
        'api.oldshop.test',
        'zephyr mart',
        'zephyrmart',
        'acmetemplates',
        arabic,
        '\u0627\u0644\u0632\u0641\u064A\u0631',
      ]) {
        expect(lower, isNot(contains(secret.toLowerCase())), reason: secret);
      }
      final entries =
          ((jsonDecode(r.out) as Map)['entries'] as List).cast<Map>();
      for (final e in entries) {
        expect(e.keys.toSet(),
            {'id', 'category', 'scope', 'hash', 'length', 'mask'});
      }
    });

    test('is the same every time, in the format of the committed file', () {
      final path = write(values());
      final a = run([path]).out;
      final b = run([path]).out;
      expect(a, b);
      expect(
          a.startsWith('{\n "schema": 1,\n "algorithm": "sha256",\n'), isTrue);
      expect(a, contains('\n  {\n   "id": "host_01",\n'));
    });

    test(
        '--out writes the file, prints nothing to standard output, and says '
        'how many entries without naming one', () {
      final target = '${tmp.path}/denylist.json';
      final r = run([write(values()), '--out', target]);
      expect(r.code, 0, reason: r.err);
      expect(r.out, isEmpty);
      expect(r.err, contains('4 entries'));
      expect(r.err, contains('3 hard'));
      expect(r.err, contains('1 soft'));
      expect(r.err.toLowerCase(), isNot(contains('zephyr')));
      final list = LegacyIdentityDenylist.fromJson(
          jsonDecode(File(target).readAsStringSync()));
      expect(list.entries.length, 4);
    });

    test('--out may come first', () {
      final target = '${tmp.path}/d.json';
      final r = run(['--out', target, write(values())]);
      expect(r.code, 0, reason: r.err);
      expect(File(target).existsSync(), isTrue);
    });

    test('the file does not trip the scan it will be scanned by', () {
      // the committed denylist is itself part of the tree the scanner reads
      final r = run([write(values())]);
      final list = LegacyIdentityDenylist.fromJson(jsonDecode(r.out));
      expect(list.scanText(r.out), isEmpty);
      expect(list.scanBytes(utf8.encode(r.out)), isEmpty);
    });
  });

  /// Runs the tool on [content] and expects a refusal that names [inMessage]
  /// and writes nothing. [neverInOutput] holds the fragments no message may
  /// carry (the tool names entries, never values).
  void refused(Object? content, Pattern inMessage,
      {List<String> neverInOutput = const []}) {
    final target = '${tmp.path}/never.json';
    final r = run([write(content), '--out', target]);
    expect(r.code, 2, reason: 'out: ${r.out} err: ${r.err}');
    expect(r.out, isEmpty);
    expect(File(target).existsSync(), isFalse, reason: 'nothing is written');
    expect(r.err, contains(inMessage));
    // The message names the entry, and an id the owner wrote may itself carry
    // the value -- that is exactly what the refusal is about -- so the name is
    // taken out before the message is checked for plaintext.
    final text = (r.out + r.err)
        .replaceAll(inMessage is String ? inMessage : '', '')
        .toLowerCase();
    for (final secret in neverInOutput) {
      expect(text, isNot(contains(secret.toLowerCase())), reason: secret);
    }
  }

  /// Runs the tool on [content], expects the file to be built, and expects the
  /// result to carry none of [neverInOutput].
  String accepted(Object? content, {List<String> neverInOutput = const []}) {
    final r = run([write(content)]);
    expect(r.code, 0, reason: r.err);
    for (final secret in neverInOutput) {
      expect(r.out.toLowerCase(), isNot(contains(secret.toLowerCase())),
          reason: secret);
    }
    return r.out;
  }

  Map<String, Object?> v(String id, String value,
          {String scope = 'hard', String category = 'brand_name'}) =>
      {'id': id, 'category': category, 'scope': scope, 'value': value};

  group('a list that cannot be turned into a denylist is refused', () {
    test('not a list, an empty list, an element that is not an object', () {
      refused({'entries': []}, 'list');
      refused([], 'empty');
      refused(['Zephyr Mart'], 'element 0', neverInOutput: ['zephyr']);
      refused('zephyr mart {', 'JSON', neverInOutput: ['zeph']);
    });

    test('missing or malformed fields name the element, never the value', () {
      refused([
        {'id': 'a1', 'category': 'c', 'scope': 'hard'}
      ], 'a1');
      refused([v('', 'Zephyr Mart')], 'element 0', neverInOutput: ['zephyr']);
      refused([v('a1', 'Zephyr Mart', scope: 'medium')], 'a1',
          neverInOutput: ['zephyr']);
      refused([v('a1', 'Zephyr Mart', category: '')], 'a1',
          neverInOutput: ['zephyr']);
      refused([v('a1', '')], 'a1');
      refused(
          [
            {...v('a1', 'Zephyr Mart'), 'note': 'x'}
          ],
          'a1',
          neverInOutput: ['zephyr']);
      refused([
        {...v('a1', 'Zephyr Mart'), 'value': 42}
      ], 'a1');
    });

    test('a duplicate id, or the same value twice', () {
      refused([v('a1', 'Zephyr Mart'), v('a1', 'Other Thing')], 'a1',
          neverInOutput: ['zephyr', 'other thing']);
      refused([v('a1', 'Zephyr Mart'), v('a2', '  ZEPHYR   mart ')], 'a2',
          neverInOutput: ['zephyr']);
    });

    test('a value the scanner could not find is named by its id only', () {
      refused([v('a1', 'Zephyr & Mart'), v('a2', 'Fine Value')], 'a1',
          neverInOutput: ['zephyr']);
      refused([v('a1', '@zephyrmart')], 'a1', neverInOutput: ['zephyr']);
    });

    test('a value so short that its mask would be the value', () {
      refused([v('a1', 'abcd'), v('a2', 'Fine Value')], 'too short',
          neverInOutput: ['abcd']);
    });

    test('an id that gives its entry away, so the file would trip its own scan',
        () {
      refused([v('brand_zephyr_mart', 'Zephyr Mart')], 'brand_zephyr_mart');
      refused([v('a1', 'Zephyr Mart', category: 'zephyr_mart')], 'a1');
    });

    test('no hard entry', () {
      refused([v('a1', 'Zephyr Mart', scope: 'soft')], 'hard');
    });
  });

  group('usage and files', () {
    test('no arguments, an unknown flag, --out without a path, two inputs', () {
      expect(run([]).code, 2);
      expect(run([]).err, contains('usage'));
      expect(run(['--nope']).code, 2);
      expect(run([write(values()), '--out']).code, 2);
      expect(run([write(values()), write(values(), 'b.json')]).code, 2);
    });

    test('a missing input file', () {
      final r = run(['${tmp.path}/missing.json']);
      expect(r.code, 2);
      expect(r.err, contains('cannot read'));
    });

    test('an output path that cannot be written', () {
      final r =
          run([write(values()), '--out', '${tmp.path}/no/such/dir/x.json']);
      expect(r.code, 2);
      expect(r.err, contains('cannot write'));
    });
  });
  // OI-056. An id and a category travel into the PUBLIC denylist file, so
  // neither may name what its entry hides. The check is in both directions
  // and ignores case, separators and digits: all values below are fictional.
  group('an id or a category that would give a value away is refused', () {
    // 'matjar al-amal' (a made-up shop name), with a hamza-alef
    const arabicShop = '\u0645\u062A\u062C\u0631 '
        '\u0627\u0644\u0623\u0645\u0644';

    test('an id that spells the value out with no separator at all', () {
      refused([v('brandzephyrmart', 'Zephyr Mart')], 'brandzephyrmart',
          neverInOutput: ['zephyr']);
      refused(
          [v('hostapioldshoptest', 'api.oldshop.test')], 'hostapioldshoptest',
          neverInOutput: ['oldshop']);
    });

    test('a category that spells the value out with no separator at all', () {
      refused([v('a1', 'Zephyr Mart', category: 'zephyrmart2')], 'a1',
          neverInOutput: ['zephyr']);
      refused([v('a1', 'Zephyr Mart', category: 'zephyrmart2')], 'category');
    });

    test('separators in the value do not hide it', () {
      // the scanner hashes 'ze.phyr.mart', the id token 'zephyrmart': two
      // different hashes, one and the same name
      refused([v('zephyrmart', 'ze.phyr.mart')], 'zephyrmart',
          neverInOutput: ['phyr']);
    });

    test('separators in the id do not hide it', () {
      // five pieces: more than the scanner joins back together
      refused([v('ze_ph_yr_ma_rt', 'ZephyrMart')], 'ze_ph_yr_ma_rt',
          neverInOutput: ['zephyrmart']);
    });

    test('the id is the value once case and separators are folded', () {
      refused([v('zephyr_mart', 'Zephyr-Mart')], 'zephyr_mart',
          neverInOutput: ['zephyr-mart']);
    });

    test('the value contains the id, or a distinctive part of it', () {
      for (final id in ['oldshop', 'host_oldshop', 'hostoldshop', 'old1shop']) {
        refused([v(id, 'api.oldshop.test', category: 'api_host')], id,
            neverInOutput: ['api.oldshop']);
      }
    });

    test('a value that is itself one of the opaque vocabulary words', () {
      // 'vendor' is a word an opaque id is made of, which is why a piece of a
      // label that is nothing but vocabulary is allowed below; a whole value
      // inside a label is refused all the same. Both ids below run together,
      // so the token scanner cannot see the value in them.
      refused([v('brandvendor', 'vendor')], 'brandvendor');
      // and the digits of the value do not hide it either
      refused([v('brandvendor', 'vendor99')], 'brandvendor');
    });

    test('an id that gives away ANOTHER entry\'s value', () {
      refused(
          [
            v('brand_01', 'api.oldshop.test', category: 'api_host'),
            v('oldshop_02', 'Zephyr Mart'),
          ],
          'oldshop_02',
          neverInOutput: ['api.oldshop', 'zephyr']);
    });

    test('an id that, with the published mask, spells the value out', () {
      // the file publishes the first four characters as the mask; an id that
      // carries the rest publishes the whole value
      refused([v('brand_mart', 'Zephmart')], 'brand_mart',
          neverInOutput: ['zephmart']);
    });

    test('an obvious transliteration of an Arabic value', () {
      refused([v('brand_matjar_alamal', arabicShop)], 'brand_matjar_alamal',
          neverInOutput: ['matjar', arabicShop]);
    });

    test('the refusal names the entry and the reason, never the value', () {
      final target = '${tmp.path}/never.json';
      final r = run([
        write([v('brandzephyrmart', 'Zephyr Mart')]),
        '--out',
        target
      ]);
      expect(r.code, 2);
      expect(r.err, contains('brandzephyrmart'));
      expect(r.err, contains('not opaque'));
      expect(r.err.toLowerCase(), isNot(contains('zephyr m')));
      expect(r.err.toLowerCase(), isNot(contains('"zephyrmart"')));
    });

    test('a short or generic id stays allowed', () {
      // 'host' is in the value and 'brandname' is not distinctive: an id of
      // four characters or fewer carries no identity the mask does not
      // already publish
      accepted([
        v('host_01', 'api.host.test', category: 'api_host'),
        v('brand_name_08', 'Zephyr Mart'),
        v('pkg', 'com.example.app', category: 'package_bundle_id'),
        v('id', 'Quiet Harbour'),
        v('a', 'zephyrmart.example', category: 'brand_host'),
      ], neverInOutput: [
        'api.host.test',
        'zephyr mart',
        'zephyrmart',
        'com.example.app',
        'quiet harbour'
      ]);
    });

    test('a category of project vocabulary stays allowed', () {
      accepted([
        v('vendor_01', 'AcmeTemplates',
            scope: 'soft', category: 'template_vendor'),
        v('host_01', 'api.oldshop.test', category: 'api_host'),
      ], neverInOutput: [
        'acmetemplates',
        'api.oldshop.test'
      ]);
    });

    test('an Arabic value with an opaque id stays allowed', () {
      accepted([v('brand_09', arabicShop)], neverInOutput: [arabicShop]);
    });

    test('the committed denylist still loads and trips no hard finding', () {
      const path = 'tool/merchant_generator/legacy_identity_denylist.json';
      final text = File(path).readAsStringSync();
      final list = LegacyIdentityDenylist.fromJson(jsonDecode(text));
      expect(list.entries.where((e) => e.isHard), isNotEmpty);
      expect(list.scanText(text).where((h) => h.isHard), isEmpty);
    });
  });
}
