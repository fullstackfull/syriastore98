import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// A name hidden by an encoding rather than by punctuation: UTF-16 files, JSON
/// \uXXXX escapes, HTML numeric entities, percent escapes. Every value is
/// fictional.
void main() {
  // 'matjar al-zafir' (a made-up Arabic name)
  const arStore =
      '\u0645\u062A\u062C\u0631 \u0627\u0644\u0632\u0641\u064A\u0631';

  final denylist = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
    DenylistEntry.fromPlain('spaced', 'brand_name', 'hard', 'Zephyr Mart'),
    DenylistEntry.fromPlain('host', 'brand_host', 'hard', 'oldshop.example'),
    DenylistEntry.fromPlain('ar_store', 'brand_name', 'hard', arStore),
    DenylistEntry.fromPlain('vendor', 'template_vendor', 'soft', 'acmevendor'),
  ]);

  Set<String> ids(String text) =>
      denylist.scanText(text).map((h) => h.id).toSet();
  Set<String> bytesIds(List<int> bytes) =>
      denylist.scanBytes(bytes).map((h) => h.id).toSet();

  List<int> utf16le(String s, {bool bom = false}) => <int>[
        if (bom) ...[0xFF, 0xFE],
        for (final u in s.codeUnits) ...[u & 0xff, u >> 8],
      ];
  List<int> utf16be(String s, {bool bom = false}) => <int>[
        if (bom) ...[0xFE, 0xFF],
        for (final u in s.codeUnits) ...[u >> 8, u & 0xff],
      ];

  group('UTF-16 files', () {
    test('little-endian with a byte order mark', () {
      expect(bytesIds(utf16le('name = oldshop;', bom: true)), {'brand'});
    });

    test('big-endian with a byte order mark', () {
      expect(bytesIds(utf16be('name = oldshop;', bom: true)), {'brand'});
    });

    test('little-endian ASCII text without a mark (NUL-interleaved)', () {
      expect(bytesIds(utf16le('<string>oldshop</string>')), {'brand'});
      expect(bytesIds(utf16le('Zephyr Mart')), {'spaced'});
    });

    test('big-endian ASCII text without a mark (NUL-interleaved)', () {
      expect(bytesIds(utf16be('<string>oldshop</string>')), {'brand'});
      expect(bytesIds(utf16be('Zephyr Mart')), {'spaced'});
    });

    test('Arabic text in UTF-16 with a mark', () {
      expect(bytesIds(utf16le('x $arStore y', bom: true)), {'ar_store'});
      expect(bytesIds(utf16be('x $arStore y', bom: true)), {'ar_store'});
    });

    test('line numbers are those of the decoded text', () {
      final hits = denylist.scanBytes(
          utf16le('one\r\ntwo\r\nid = oldshop\r\nfour\r\n', bom: true));
      expect(hits.single.id, 'brand');
      expect(hits.single.line, 3);
      final noBom = denylist.scanBytes(utf16le('one\ntwo\nid = oldshop\nfour'));
      expect(noBom.single.line, 3);
    });

    test('a trailing odd byte and a mark without text are harmless', () {
      expect(bytesIds([...utf16le('oldshop', bom: true), 0x41]), {'brand'});
      expect(bytesIds(const [0xFF, 0xFE]), isEmpty);
      expect(bytesIds(const [0xFE, 0xFF, 0x00]), isEmpty);
      expect(bytesIds(const [0xFF]), isEmpty);
    });

    test('the byte order mark is not part of the first word', () {
      expect(bytesIds(utf16le('oldshop', bom: true)), {'brand'});
      expect(
          bytesIds([0xEF, 0xBB, 0xBF, ...utf8.encode('oldshop')]), {'brand'});
    });

    test('plain UTF-8 and binary still work, and a hit is not duplicated', () {
      final hits = denylist.scanBytes(utf8.encode('oldshop\nnothing\noldshop'));
      expect(hits.map((h) => h.line), [1, 3]);
      expect(denylist.scanBytes(utf8.encode('oldshop')).length, 1);
    });

    test('UTF-16 text with surrogate pairs is decoded whole', () {
      expect(bytesIds(utf16le('\u{1F600} oldshop \u{1F680}', bom: true)),
          {'brand'});
    });

    test('binary data without a name is not mistaken for a finding', () {
      final noise = <int>[
        for (var i = 0; i < 4096; i++) (i * 131 + (i >> 3)) & 0xff
      ];
      expect(bytesIds(noise), isEmpty);
      expect(bytesIds(List<int>.filled(3000, 0)), isEmpty);
    });

    test('without a mark the first kilobyte must look like UTF-16 text', () {
      // Audio and images have many zero bytes too; only ASCII text beside the
      // NULs is taken for UTF-16. (A documented limit: a file that starts with
      // other data and holds UTF-16 text later is not decoded.)
      final notText = <int>[
        for (var i = 0; i < 100; i++) ...[0x01, 0]
      ];
      expect(bytesIds([...notText, ...utf16le('oldshop')]), isEmpty);
      // the same text after only a little non-text is still found
      final little = <int>[0x01, 0];
      expect(bytesIds([...little, ...utf16le('x oldshop x')]), {'brand'});
    });

    test('UTF-16 text with a few accented letters is still recognised', () {
      final bytes = utf16le('caf\u00E9 oldshop na\u00EFve text here');
      expect(bytesIds(bytes), {'brand'});
    });

    test('NUL padding that is not UTF-16 text does not hide a UTF-8 name', () {
      final bytes = <int>[0, 0, 0, 0, ...utf8.encode('oldshop'), 0, 0, 0, 0];
      expect(bytesIds(bytes), {'brand'});
    });
  });

  group(r'JSON \uXXXX and \u{...} escapes', () {
    test('every letter escaped', () {
      expect(ids(r'"name": "\u006f\u006c\u0064\u0073\u0068\u006f\u0070"'),
          {'brand'});
      expect(ids(r'"name": "\u006F\u006C\u0064\u0073\u0068\u006F\u0070"'),
          {'brand'});
    });

    test('some letters escaped', () {
      expect(ids(r'"name": "old\u0073hop"'), {'brand'});
      expect(ids(r'"name": "\u004fldshop"'), {'brand'});
      expect(ids(r'"name": "oldshop\u0021"'), {'brand'});
    });

    test('a space and a dot escaped', () {
      expect(ids(r'"name": "Zephyr\u0020Mart"'), {'spaced'});
      expect(ids(r'"host": "oldshop\u002eexample"'), {'host', 'brand'});
    });

    test(r'the braced form \u{...}', () {
      expect(ids(r'"name": "\u{6f}ldshop"'), {'brand'});
      expect(ids(r'"name": "\u{006F}\u{6c}dshop"'), {'brand'});
    });

    test('Arabic written as escapes', () {
      expect(
          ids(r'"name": "\u0645\u062a\u062c\u0631 \u0627\u0644\u0632\u0641\u064a\u0631"'),
          {'ar_store'});
    });

    test('a surrogate pair next to a name', () {
      expect(ids(r'"x": "\ud83d\ude00 \u006fldshop \u{1F680}"'), {'brand'});
    });

    test('an escape that is not one is left alone', () {
      expect(ids(r'\u00zz \u12 \u{110000} \u{} \u{zz} \u'), isEmpty);
      expect(ids(r'\\u006fldshop'), {'brand'});
    });

    test('escaped longer words do not match', () {
      expect(ids(r'"name": "\u006fldshops"'), isEmpty);
      expect(ids(r'"name": "g\u006fldshop"'), isEmpty);
    });
  });

  group('HTML / XML numeric entities', () {
    test('decimal and hexadecimal', () {
      expect(ids('&#111;ldshop'), {'brand'});
      expect(ids('&#x6f;ldshop'), {'brand'});
      expect(ids('&#X6F;ldshop'), {'brand'});
      expect(ids('&#111;&#108;&#100;&#115;&#104;&#111;&#112;'), {'brand'});
      expect(ids('&#x6f;&#x6c;&#x64;&#x73;&#x68;&#x6f;&#x70;'), {'brand'});
    });

    test('without the semicolon, as browsers accept it', () {
      expect(ids('&#111&#108&#100&#115&#104&#111&#112'), {'brand'});
      expect(ids('&#x6f&#x6c;dshop'), {'brand'});
    });

    test('a space and a dot as entities', () {
      expect(ids('Zephyr&#32;Mart'), {'spaced'});
      expect(ids('Zephyr&#x20;Mart'), {'spaced'});
      expect(ids('oldshop&#46;example'), {'host', 'brand'});
    });

    test('Arabic as entities', () {
      expect(
          ids('&#1605;&#1578;&#1580;&#1585; &#x627;&#x644;&#x632;&#x641;&#x64A;&#x631;'),
          {'ar_store'});
    });

    test('an entity that is not valid is left alone', () {
      expect(ids('&#99999999; &#xD800; &#x110000; &#; &#x; &#xzz; &amp;'),
          isEmpty);
    });

    test('entities of longer words do not match', () {
      expect(ids('&#111;ldshops'), isEmpty);
      expect(ids('&#103;&#111;ldshop'), isEmpty);
    });
  });

  group('percent escapes (UTF-8)', () {
    test('ASCII letters', () {
      expect(ids('%6Fldshop'), {'brand'});
      expect(ids('old%73hop'), {'brand'});
      expect(ids('%6f%6c%64%73%68%6f%70'), {'brand'});
      expect(ids('https://example.test/?q=%6F%6c%64shop'), {'brand'});
    });

    test('a space, a dot, a dash', () {
      expect(ids('Zephyr%20Mart'), {'spaced'});
      expect(ids('https://oldshop%2Eexample/path'), {'host', 'brand'});
      expect(ids('zephyr%2Dmart'), {'spaced'});
    });

    test('Arabic as UTF-8 percent escapes', () {
      expect(
          ids('%D9%85%D8%AA%D8%AC%D8%B1%20%D8%A7%D9%84%D8%B2%D9%81%D9%8A%D8%B1'),
          {'ar_store'});
      expect(
          ids('x=%d9%85%d8%aa%d8%ac%d8%b1+%d8%a7%d9%84%d8%b2%d9%81%d9%8a%d8%b1'),
          {'ar_store'});
    });

    test('malformed escapes are left alone', () {
      expect(ids('100% sure %zz %4 %E0%A4 %%%'), isEmpty);
    });

    test('escaped longer words do not match', () {
      expect(ids('%6Fldshops'), isEmpty);
      expect(ids('g%6Fldshop'), isEmpty);
    });
  });

  group('longer and other escape forms', () {
    // single-word entries, so that a hit by "zephyr mart" cannot hide a miss
    final names = LegacyIdentityDenylist([
      DenylistEntry.fromPlain('one', 'brand_name', 'hard', 'zephyrmart'),
      DenylistEntry.fromPlain('tail', 'brand_name', 'hard', 'mabcd'),
    ]);
    Set<String> found(String text) =>
        names.scanText(text).map((h) => h.id).toSet();
    final zeros = '0' * 100;

    test('numeric references with any number of leading zeros', () {
      for (final text in [
        'zephyr&#x6d;art',
        'zephyr&#x00006d;art',
        'zephyr&#x0000006d;art',
        'zephyr&#X0000006D;art',
        'zephyr&#x${zeros}6d;art',
        'zephyr&#109;art',
        'zephyr&#0000109;art',
        'zephyr&#00000109;art',
        'zephyr&#${zeros}109;art',
        'zephyr&#x0000006d&#x61;rt',
        'zephyr&#00000109art',
      ]) {
        expect(found(text), {'one'}, reason: text);
      }
    });

    test(r'\u{...} with any number of leading zeros', () {
      for (final text in [
        r'zephyr\u{6d}art',
        r'zephyr\u{00006d}art',
        r'zephyr\u{0000006d}art',
        r'zephyr\u{0000006D}art',
        'zephyr\\u{${zeros}6d}art',
      ]) {
        expect(found(text), {'one'}, reason: text);
      }
    });

    test('a reference whose value is out of range is left alone', () {
      // none of these may be read as a letter or throw
      for (final text in [
        '&#x${zeros}110000;',
        '&#${zeros}1114112;',
        '&#x${'f' * 40};',
        '&#${'9' * 40};',
        r'\u{110000}',
        '\\u{${zeros}110000}',
        '\\u{${'f' * 40}}',
        '&#x$zeros;',
        '&#$zeros;',
        r'\u{0}',
        '\\u{$zeros}',
      ]) {
        expect(() => found('zephyr${text}art'), returnsNormally, reason: text);
        expect(found('zephyr${text}art'), isEmpty, reason: text);
      }
    });

    test(r'\UXXXX (property lists) and \UXXXXXXXX (C99, Objective-C)', () {
      for (final text in [
        r'zephyr\U006dart',
        r'zephyr\U006Dart',
        r'zephyr\U0000006dart',
        r'zephyr\U0000006Dart',
        r'\U007aephyrmart',
        r'\U0000007aephyrmart',
        r'zephyrmar\U0074',
        r'zephyrmar\U00000074',
      ]) {
        expect(found(text), {'one'}, reason: text);
      }
      // an 8-digit reading that is not a code point falls back to four digits
      expect(found(r'\U006dabcd'), {'tail'});
      expect(found(r'\U0000006dabcd'), {'tail'});
    });

    test(r'an invalid \U escape is left alone', () {
      for (final text in [
        r'zephyr\U00110000art',
        r'zephyr\U12art',
        r'zephyr\Uzzzzart',
        r'zephyr\U0000art',
        r'zephyr\Uart',
      ]) {
        expect(() => found(text), returnsNormally, reason: text);
        expect(found(text), isEmpty, reason: text);
      }
    });

    test(r'the double-escaped form (JSON inside JSON): \\u004d', () {
      for (final text in [
        r'zephyr\\u006dart',
        r'{"n":"Zephyr\\u004dart"}',
        r'x = {"n": "Zephyr\\u004dart", "m": 1}',
        r'zephyr\\u{6d}art',
        r'zephyr\\U006dart',
        r'zephyr\\U0000006dart',
        r'\\u007aephyrmart',
        r'zephyrmar\\u0074',
      ]) {
        expect(found(text), {'one'}, reason: text);
      }
    });

    test('escaped three and four times, up to the round limit', () {
      expect(found(r'zephyr\\\\u006dart'), {'one'});
      expect(found(r'zephyr\\\\\\\\u006dart'), {'one'});
      expect(found(r'zephyr%5C%5Cu006dart'), {'one'});
      expect(found(r'zephyr&#92;&#92;u006dart'), {'one'});
      expect(found(r'zephyr%255C%255Cu006dart'), {'one'});
    });

    test('a lone surrogate escape does not crash', () {
      for (final text in [
        r'\ud800',
        r'\udc00',
        r'\\ud800',
        r'\ud83d',
        r'\ud83dzephyrmart',
        r'zephyrmart\udc00',
        r'\ud800\ud800zephyrmart',
        r'\U0000d800',
        r'\U0000dc00zephyrmart',
        r'\Ud800',
        r'\u{d800}',
        '&#xD800;zephyrmart',
        '&#55296;zephyrmart',
      ]) {
        expect(() => found(text), returnsNormally, reason: text);
        if (text.contains('zephyrmart')) {
          expect(found(text), {'one'}, reason: text);
        }
      }
    });

    test('a surrogate pair of escapes is one character', () {
      expect(found(r'\ud83d\ude00 zephyrmart'), {'one'});
      expect(found(r'\\ud83d\\ude00zephyrmart'), {'one'});
    });

    test('longer words are still not found when written with escapes', () {
      for (final text in [
        r'zephyr\U0000006dart2',
        r'zephyr\\u006darts',
        r'xzephyr&#x0000006d;art',
        r'zephyr\u{0000006d}arts',
      ]) {
        expect(found(text), isEmpty, reason: text);
      }
    });

    test('the same names are found under the legacy hashing rule', () {
      final legacy = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('one', 'brand_name', 'hard', 'zephyrmart',
            foldArabic: false),
      ], foldArabic: false);
      for (final text in [
        'zephyr&#x0000006d;art',
        r'zephyr\U0000006dart',
        r'zephyr\\u006dart',
        r'zephyr\u{0000006d}art',
      ]) {
        expect(legacy.scanText(text).map((h) => h.id), ['one'], reason: text);
      }
    });

    test('what the shorter forms revealed is still found next to a long form',
        () {
      // A long form read as one character can glue a neighbour to the name
      // (`oldshop` + `o`); the name is found in the reading without it too.
      for (final text in [
        r'%5Coldshop\\u006fapp2',
        r'%5Coldshop&#x0000006f;',
        r'%5Coldshop\U006fapp',
        r'%5Coldshop\U0000006f',
        r'%2Eoldshop\U0000006f#+x',
        r'\\%5Coldshop\\\U0000006f',
        r'%5Coldshop&#00000111;',
      ]) {
        expect(denylist.scanText(text).map((h) => h.id), contains('brand'),
            reason: text);
      }
    });

    test('a backslash path is not mistaken for an escape', () {
      expect(found(r'C:\\Users\\zephyrmart\\Desktop'), {'one'});
      expect(found(r'C:\\Users\\bob'), isEmpty);
    });
  });

  group('combinations and line numbers', () {
    test('several encodings in one name', () {
      expect(ids(r'\u006fl%64&#115;hop'), {'brand'});
      expect(ids(r'%5Cu006fldshop'), {'brand'});
      expect(ids('&amp;#111;ldshop'), isEmpty); // not an entity once escaped
    });

    test('escapes inside escapes are resolved, up to three rounds', () {
      // json first, percent second: needs a second round
      expect(ids(r'%6fldshop'), {'brand'});
      // entity of a percent sign of a hex pair
      expect(ids('&#37;6fldshop'), {'brand'});
      // %25255C -> %255C -> %5C -> \ : three rounds
      expect(ids(r'%25255Cu006fldshop'), {'brand'});
      // a fourth level is out of reach (documented)
      expect(ids(r'%2525255Cu006fldshop'), isEmpty);
    });

    test('one hit per line however many forms the line holds', () {
      final hits =
          denylist.scanText(r'oldshop \u006fldshop &#111;ldshop %6fldshop');
      expect(hits.length, 1);
      expect(hits.single.line, 1);
    });

    test('the line number is that of the original text', () {
      final hits = denylist.scanText('one\n"id": "\\u006fldshop"\nthree');
      expect(hits.single.id, 'brand');
      expect(hits.single.line, 2);
    });

    test('an escape of a line break does not move the line number', () {
      for (final text in [
        'one\nx%0Aoldshop\nthree\nfour',
        'one\nx%0aoldshop\nthree\nfour',
        'one\nx&#10;\\u006fldshop\nthree\nfour',
        'one\nx&#13;&#x0A;%6fldshop\nthree\nfour',
        'one\nx\\u000a\\u000d%6fldshop\nthree\nfour',
      ]) {
        final hits = denylist.scanText(text);
        expect(hits.map((h) => h.id), ['brand'], reason: text);
        expect(hits.single.line, 2, reason: text);
      }
    });

    test('a soft entry keeps its scope when it is hidden', () {
      final hits = denylist.scanText(r'by \u0061cmevendor');
      expect(hits.single.id, 'vendor');
      expect(hits.single.scope, 'soft');
    });

    test('text without escapes is unchanged', () {
      expect(ids('nothing here, 100% and a \\ backslash &# and %'), isEmpty);
      expect(ids('oldshop'), {'brand'});
    });
  });
}
