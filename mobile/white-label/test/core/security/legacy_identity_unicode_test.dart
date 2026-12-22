import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

/// Token boundaries and normalisation beyond ASCII. Every value is fictional:
/// "oldshop" and "Zephyr Mart" are invented, and the Arabic names are made up.
void main() {
  // 'akadimiyya al-zafir' (a made-up name), hamza-alef in the first word
  const arAcademy = '\u0623\u0643\u0627\u062F\u064A\u0645\u064A\u0629 '
      '\u0627\u0644\u0632\u0641\u064A\u0631';
  // the same with a plain alef
  const arAcademyPlainAlef = '\u0627\u0643\u0627\u062F\u064A\u0645\u064A\u0629 '
      '\u0627\u0644\u0632\u0641\u064A\u0631';

  final denylist = LegacyIdentityDenylist([
    DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
    DenylistEntry.fromPlain('brand_two', 'brand_name', 'hard', 'Zephyr Mart'),
    DenylistEntry.fromPlain('host', 'brand_host', 'hard', 'oldshop.example'),
    DenylistEntry.fromPlain('ar_academy', 'brand_name', 'hard', arAcademy),
    // 'matjar al-zafir' (a made-up name)
    DenylistEntry.fromPlain('ar_store', 'brand_name', 'hard',
        '\u0645\u062A\u062C\u0631 \u0627\u0644\u0632\u0641\u064A\u0631'),
  ]);

  Set<String> ids(String text) =>
      denylist.scanText(text).map((h) => h.id).toSet();

  group('Unicode punctuation and symbols are word boundaries', () {
    const marks = <String, String>{
      'left single quote': '\u2018',
      'right single quote': '\u2019',
      'left double quote': '\u201C',
      'right double quote': '\u201D',
      'low double quote': '\u201E',
      'left guillemet': '\u00AB',
      'right guillemet': '\u00BB',
      'single guillemet': '\u2039',
      'en dash': '\u2013',
      'em dash': '\u2014',
      'horizontal bar': '\u2015',
      'ellipsis': '\u2026',
      'trade mark': '\u2122',
      'registered': '\u00AE',
      'copyright': '\u00A9',
      'bullet': '\u2022',
      'middle dot': '\u00B7',
      'arabic comma': '\u060C',
      'arabic semicolon': '\u061B',
      'arabic question mark': '\u061F',
      'fullwidth comma': '\uFF0C',
      'ideographic full stop': '\u3002',
      'euro': '\u20AC',
      'section sign': '\u00A7',
      'inverted exclamation': '\u00A1',
      'no-break space': '\u00A0',
      'ideographic space': '\u3000',
      'line separator': '\u2028',
      'paragraph separator': '\u2029',
      'narrow no-break space': '\u202F',
      'replacement character': '\uFFFD',
    };

    marks.forEach((name, mark) {
      test('$name, directly attached on both sides', () {
        expect(ids('${mark}oldshop$mark'), {'brand'}, reason: name);
        expect(ids('see${mark}oldshop${mark}now'), {'brand'}, reason: name);
        expect(ids('x ${mark}oldshop'), {'brand'}, reason: name);
        expect(ids('oldshop$mark x'), {'brand'}, reason: name);
      });
    });

    test('a multi-word name is found across such marks', () {
      expect(ids('\u201CZephyr\u201D\u2014\u00ABMart\u00BB'), {'brand_two'});
      expect(ids('Zephyr\u2026Mart'), {'brand_two'});
      expect(ids('Zephyr\u00A0\u00A0Mart'), {'brand_two'});
    });

    test(
        'a host stays one token across its own dot, and is found next to marks',
        () {
      expect(ids('\u201Coldshop.example\u201D'), {'host', 'brand'});
      expect(ids('\u00ABoldshop.example\u00BB,'), {'host', 'brand'});
    });

    test('the same marks do not create findings out of longer words', () {
      expect(ids('\u201Coldshops\u201D \u2014 goldshop\u2122 shopping\u2026'),
          isEmpty);
      expect(ids('old\u2014shop'), isEmpty);
      expect(ids('\u00ABoldshopper\u00BB'), isEmpty);
    });

    test('line numbers stay those of the original text', () {
      final hits =
          denylist.scanText('one\n\u201Cnothing\u201D\n\u2014oldshop\u2122');
      expect(hits.single.id, 'brand');
      expect(hits.single.line, 3);
    });
  });

  group('characters outside the Basic Multilingual Plane', () {
    test('emoji, musical symbols and tag characters separate words', () {
      for (final mark in [
        '\u{1F600}', // grinning face
        '\u{1F680}', // rocket
        '\u{1F1E6}', // regional indicator
        '\u{1D11E}', // musical symbol G clef
        '\u{E0041}', // tag letter A (a format character)
      ]) {
        expect(ids('${mark}oldshop$mark'), {'brand'}, reason: mark);
        expect(ids('x${mark}oldshop${mark}y'), {'brand'}, reason: mark);
        expect(ids('Zephyr${mark}Mart'), {'brand_two'}, reason: mark);
      }
    });

    test('astral letters belong to the word', () {
      expect(ids('oldshop\u{10400}'), isEmpty); // Deseret capital letter
      expect(ids('\u{1D400}oldshop'), isEmpty); // mathematical bold capital A
    });

    test('an unpaired surrogate separates words', () {
      expect(ids('\uD83Doldshop\uDE00'), {'brand'});
      expect(ids('\uDE00oldshop'), {'brand'});
    });
  });

  group('ASCII word separators', () {
    // quotes, brackets, operators, control characters, white space
    final separators = <String>[
      '"', "'", '<', '>', '=', ',', ';', '(', ')', '{', '}', '[', ']', '|',
      r'\', '`', '!', '*', '^', '~', ' ', '\t', '\r', '\x00', '\x01', '\x08',
      '\x0b', '\x0c', '\x0e', '\x1f', '\x7f', //
    ];
    for (final c in separators) {
      test('U+${c.codeUnitAt(0).toRadixString(16).padLeft(4, '0')} separates',
          () {
        expect(ids('${c}oldshop$c'), {'brand'});
        expect(ids('x${c}oldshop${c}y'), {'brand'});
        // and does not run two words into one
        expect(ids('old${c}shop'), isEmpty);
        expect(ids('Zephyr${c}Mart'), {'brand_two'});
      });
    }

    // identifier punctuation stays inside a word but its parts are looked at
    for (final c in ['.', '-', '_', '/', ':', '@', '?', '&', '#', r'$', '+']) {
      test('$c joins the parts of a name', () {
        expect(ids('x${c}oldshop${c}y'), {'brand'});
        expect(ids('old${c}shop'), {'brand'});
        expect(ids('Zephyr${c}Mart'), {'brand_two'});
      });
    }
  });

  group('format characters (zero width, bidi, soft hyphen, BOM)', () {
    const formats = <String, String>{
      'zero width space': '\u200B',
      'zero width non-joiner': '\u200C',
      'zero width joiner': '\u200D',
      'left-to-right mark': '\u200E',
      'right-to-left mark': '\u200F',
      'left-to-right embedding': '\u202A',
      'right-to-left embedding': '\u202B',
      'pop directional formatting': '\u202C',
      'left-to-right override': '\u202D',
      'right-to-left override': '\u202E',
      'left-to-right isolate': '\u2066',
      'right-to-left isolate': '\u2067',
      'first strong isolate': '\u2068',
      'pop directional isolate': '\u2069',
      'byte order mark': '\uFEFF',
      'soft hyphen': '\u00AD',
      'word joiner': '\u2060',
      'arabic letter mark': '\u061C',
    };

    formats.forEach((name, f) {
      test('$name trailing, leading and inside a word', () {
        expect(ids('oldshop$f'), {'brand'}, reason: 'trailing $name');
        expect(ids('${f}oldshop'), {'brand'}, reason: 'leading $name');
        expect(ids('${f}oldshop$f'), {'brand'}, reason: 'both $name');
        expect(ids('old${f}shop'), {'brand'}, reason: 'inside $name');
        expect(ids('o${f}l${f}d${f}s${f}h${f}o${f}p'), {'brand'},
            reason: 'between every letter, $name');
        expect(ids('Zephyr$f Mart'), {'brand_two'}, reason: 'two words $name');
        expect(ids('Zeph${f}yr Mart'), {'brand_two'},
            reason: 'in a word $name');
      });
    });

    test('a format character does not glue two words together', () {
      expect(ids('oldshop\u200Bnow'), {'brand'});
      expect(ids('now\u200Boldshop'), {'brand'});
    });

    test('stacked marks around a host', () {
      expect(ids('\u202Eoldshop.example\u202C\u200B'), {'host', 'brand'});
    });

    test('format characters do not create findings out of longer words', () {
      expect(ids('oldshops\u200B goldshop\u200E'), isEmpty);
    });
  });

  group('invisible characters that are not format characters', () {
    // Unicode Default_Ignorable_Code_Point outside category Cf: not drawn, so a
    // name that holds one reads as the plain name.
    const invisible = <String, String>{
      'combining grapheme joiner': '͏',
      'variation selector-1': '︀',
      'variation selector-16': '️',
      'variation selector-17': '\u{E0100}',
      'variation selector-256': '\u{E01EF}',
      'hangul choseong filler': 'ᅟ',
      'hangul jungseong filler': 'ᅠ',
      'hangul filler': 'ㅤ',
      'halfwidth hangul filler': 'ﾠ',
      'khmer vowel inherent aq': '឴',
      'khmer vowel inherent aa': '឵',
      'mongolian free variation selector one': '᠋',
      'mongolian free variation selector two': '᠌',
      'mongolian free variation selector three': '᠍',
      'mongolian free variation selector four': '᠏',
      'unassigned, default ignorable (U+2065)': '⁥',
      'unassigned, default ignorable (U+FFF0)': '￰',
      'unassigned, default ignorable (U+E0FFF)': '\u{E0FFF}',
    };

    // the same findings under the real file's rule and under the folded rule
    for (final fold in [false, true]) {
      final d = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop',
            foldArabic: fold),
        DenylistEntry.fromPlain(
            'brand_two', 'brand_name', 'hard', 'Zephyr Mart',
            foldArabic: fold),
        DenylistEntry.fromPlain('host', 'brand_host', 'hard', 'oldshop.example',
            foldArabic: fold),
      ], foldArabic: fold);
      Set<String> found(String text) =>
          d.scanText(text).map((h) => h.id).toSet();

      invisible.forEach((name, f) {
        test('$name (foldArabic: $fold) trailing, leading and inside a word',
            () {
          expect(found('oldshop$f'), {'brand'}, reason: 'trailing');
          expect(found('${f}oldshop'), {'brand'}, reason: 'leading');
          expect(found('${f}oldshop$f'), {'brand'}, reason: 'both');
          expect(found('old${f}shop'), {'brand'}, reason: 'inside');
          expect(found('o${f}l${f}d${f}s${f}h${f}o${f}p'), {'brand'},
              reason: 'between every letter');
          expect(found('Zephyr${f}Mart'), {'brand_two'}, reason: 'glued words');
          expect(found('Zephyr$f Mart'), {'brand_two'}, reason: 'two words');
          expect(found('Zeph${f}yr Mart'), {'brand_two'}, reason: 'in a word');
          expect(found('oldshop$f.example'), {'host', 'brand'},
              reason: 'in a host');
          expect(found('x=old${f}shop;'), {'brand'}, reason: 'in a value');
          // it separates words as well: it does not glue a name to its neighbour
          expect(found('oldshop${f}now'), {'brand'}, reason: 'before a word');
          expect(found('now${f}oldshop'), {'brand'}, reason: 'after a word');
          expect(found('zephyr${f}mart'), {'brand_two'}, reason: 'lower case');
        });

        test(
            '$name (foldArabic: $fold) does not create findings out of longer '
            'words', () {
          expect(found('oldshops$f goldshop$f'), isEmpty);
          expect(found('old${f}shops'), isEmpty);
          expect(found('gold${f}shop'), isEmpty);
          expect(found('${f}oldshop2'), isEmpty);
        });
      });

      test('several kinds together (foldArabic: $fold)', () {
        expect(found('o​l͏d️sㅤh‍o\u{E0100}p'), {'brand'});
        expect(found('Zephyr͏​️ Mart'), {'brand_two'});
      });

      test(
          'an ordinary combining accent is still not folded (foldArabic: $fold)',
          () {
        expect(found('old́shop'), isEmpty);
        expect(found('oldshoṕ'), isEmpty);
      });
    }

    test('every Default_Ignorable_Code_Point the SDK knows is treated so', () {
      final d = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('brand', 'brand_name', 'hard', 'oldshop'),
      ]);
      final ignorable =
          RegExp(r'\p{Default_Ignorable_Code_Point}', unicode: true);
      final missed = <String>[];
      for (var cp = 0; cp <= 0x10FFFF; cp++) {
        if (cp >= 0xD800 && cp <= 0xDFFF) continue;
        final c = String.fromCharCode(cp);
        if (!ignorable.hasMatch(c)) continue;
        if (d.scanText('old${c}shop').isEmpty) {
          missed.add('U+${cp.toRadixString(16).toUpperCase()}');
        }
      }
      expect(missed, isEmpty);
    });

    test('line numbers stay those of the original text', () {
      final hits = denylist.scanText('one\nx old͏shop\nthree');
      expect(hits.single.id, 'brand');
      expect(hits.single.line, 2);
    });

    test('an entry typed with such a character is found in its plain form', () {
      // the folded rule removes it before hashing ...
      final folded = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('x', 'c', 'hard', 'old͏shop'),
      ]);
      expect(folded.entries.single.hash, sha256OfString('oldshop'));
      expect(folded.scanText('oldshop').single.id, 'x');
      expect(folded.scanText('old️shop').single.id, 'x');
      // ... the legacy rule of the real file keeps it, and the text that has it
      // is found exactly as before
      final legacy = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('x', 'c', 'hard', 'old͏shop',
            foldArabic: false),
      ], foldArabic: false);
      expect(legacy.entries.single.hash, sha256OfString('old͏shop'));
      expect(legacy.scanText('a old͏shop b').single.id, 'x');
      expect(legacy.scanText('a oldshop b'), isEmpty);
    });
  });

  group('Arabic folding is applied to the entry and to the text alike', () {
    test('the entry is found with every alef form and without hamza', () {
      for (final alef in ['\u0623', '\u0625', '\u0622', '\u0671', '\u0627']) {
        final text = '$alef\u0643\u0627\u062F\u064A\u0645\u064A\u0629 '
            '\u0627\u0644\u0632\u0641\u064A\u0631';
        expect(ids('x $text y'), {'ar_academy'},
            reason: 'alef ${alef.codeUnitAt(0).toRadixString(16)}');
      }
    });

    test('tashkeel (U+064B-U+065F, U+0670) in the text is removed', () {
      for (var cp = 0x064B; cp <= 0x065F; cp++) {
        final mark = String.fromCharCode(cp);
        expect(
            ids('\u0645\u062A$mark\u062C\u0631 \u0627\u0644\u0632$mark\u0641\u064A\u0631$mark'),
            {'ar_store'},
            reason: 'U+${cp.toRadixString(16)}');
      }
      // dagger alef
      expect(
          ids('\u0645\u062A\u062C\u0631 \u0627\u0644\u0632\u0641\u0670\u064A\u0631'),
          {'ar_store'});
      // fatha, shadda, kasra spelled out
      expect(
          ids('\u0645\u064E\u062A\u0652\u062C\u064E\u0631 '
              '\u0627\u0644\u0632\u064E\u0651\u0641\u0650\u064A\u0631'),
          {'ar_store'});
    });

    test('tatweel (U+0640) in the text is removed', () {
      expect(
          ids('\u0645\u062A\u062C\u0640\u0640\u0631 '
              '\u0627\u0644\u0640\u0640\u0640\u0632\u0641\u064A\u0631'),
          {'ar_store'});
    });

    test('an entry typed with marks, tatweel and hamza matches the plain text',
        () {
      final withMarks = LegacyIdentityDenylist([
        DenylistEntry.fromPlain(
            'x',
            'brand_name',
            'hard',
            '\u0623\u064E\u0643\u0640\u0627\u062F\u064A\u0645\u064A\u0629 '
                '\u0627\u0644\u0632\u0651\u064E\u0641\u064A\u0631'),
      ]);
      expect(withMarks.scanText(arAcademyPlainAlef).map((h) => h.id), ['x']);
      expect(withMarks.matchesValue(arAcademyPlainAlef), isTrue);
      // and the very same hash as the entry typed plain
      expect(DenylistEntry.fromPlain('y', 'c', 'hard', arAcademyPlainAlef).hash,
          DenylistEntry.fromPlain('y', 'c', 'hard', arAcademy).hash);
    });

    test('nothing else is folded: ta marbuta / heh, ya / alef maksura', () {
      final d = LegacyIdentityDenylist([
        // 'maktaba': ends in ta marbuta
        DenylistEntry.fromPlain(
            'lib', 'brand_name', 'hard', '\u0645\u0643\u062A\u0628\u0629'),
        // 'mustafa': ends in alef maksura
        DenylistEntry.fromPlain(
            'name', 'brand_name', 'hard', '\u0645\u0635\u0637\u0641\u0649'),
      ]);
      expect(d.scanText('\u0645\u0643\u062A\u0628\u0629').map((h) => h.id),
          ['lib']);
      // heh in place of ta marbuta: a different word
      expect(d.scanText('\u0645\u0643\u062A\u0628\u0647'), isEmpty);
      expect(d.scanText('\u0645\u0635\u0637\u0641\u0649').map((h) => h.id),
          ['name']);
      // ya in place of alef maksura: a different spelling, not folded
      expect(d.scanText('\u0645\u0635\u0637\u0641\u064A'), isEmpty);
    });

    test('Arabic punctuation next to Arabic words', () {
      expect(
          ids('\u0645\u0631\u062D\u0628\u0627\u060C\u0645\u062A\u062C\u0631 '
              '\u0627\u0644\u0632\u0641\u064A\u0631\u061B'),
          {'ar_store'});
      expect(
          ids('\u061F\u0645\u062A\u062C\u0631 '
              '\u0627\u0644\u0632\u0641\u064A\u0631\u061F'),
          {'ar_store'});
    });

    test('ZWNJ inside and next to Arabic words', () {
      expect(
          ids('\u0645\u062A\u062C\u200C\u0631 \u0627\u0644\u0632\u0641\u064A\u0631\u200F'),
          {'ar_store'});
    });
  });

  group('normalize(): Latin values keep their hash', () {
    // sha256 of the normalised value, computed independently (Python hashlib)
    // at the time the Unicode rules were added. A change here would silently
    // invalidate every Latin entry of the real denylist.
    const pinned = <String, String>{
      'oldshop-1a2b3':
          'a037d52e38d1f95e747656f7b9db6677dd74c43716bb19e8740d2c148211b7b3',
      'old shop pharmacy':
          'b4ab095192a5e704ce51b38ab442443079b74834116c5ea3ad1f0ed30573833e',
      'com.oldshop.app':
          'e764b59ed98a5ea04df95b0130165b5e8fc4be544f9dd1e76b776806af6d2691',
      'zephyr mart':
          '4a8353b0b436a29f41a423fdfa1337590b718bba439653296de8bf0a6aeab808',
      '123456789012':
          '2a33349e7e606a8ad2e30e3c84521f9377450cf09083e162e0a9b1480ce0f972',
    };

    test('known digests of normalised Latin and numeric values', () {
      pinned.forEach((plain, digest) {
        expect(sha256OfString(LegacyIdentityDenylist.normalize(plain)), digest,
            reason: plain);
        expect(DenylistEntry.fromPlain('p', 'c', 'hard', plain).hash, digest,
            reason: plain);
      });
      // case and spacing are part of the normalisation
      expect(
          DenylistEntry.fromPlain('p', 'c', 'hard', '  Old \t SHOP   Pharmacy ')
              .hash,
          pinned['old shop pharmacy']);
      expect(DenylistEntry.fromPlain('p', 'c', 'hard', 'OldShop-1A2B3').hash,
          pinned['oldshop-1a2b3']);
    });

    test('normalize() equals the previous rule for ASCII and Latin-1 text', () {
      // the rule before the Unicode work: trim, lower-case, collapse whitespace
      String previous(String v) =>
          v.trim().toLowerCase().replaceAll(RegExp(r'\s+'), ' ');
      const corpus = <String>[
        'oldshop',
        'OldShop-1A2B3',
        '  Zephyr   Mart  ',
        'com.OldShop.App',
        'AIza${'Sy'}ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
        '1:123456789012:android:ABCDEF0123456789abcdef',
        'api.OLDSHOP.test/v1/Config?x=1&y=2#frag',
        'tab\tseparated\nand\r\nnewlines',
        'caf\u00E9 \u00C9COLE na\u00EFve \u00DCBER',
        'ASCII punctuation !"#\$%&\'()*+,-./:;<=>?@[\\]^_`{|}~',
        '6\u00A0valley',
        '9780201633610',
        '',
        ' ',
      ];
      for (final v in corpus) {
        expect(LegacyIdentityDenylist.normalize(v), previous(v), reason: v);
      }
    });

    test('invisible characters outside Cf are removed by the folded rule only',
        () {
      expect(LegacyIdentityDenylist.normalize('old͏shop'), 'oldshop');
      expect(LegacyIdentityDenylist.normalize('Old️Shop\u{E0100}'), 'oldshop');
      expect(LegacyIdentityDenylist.normalize('ㅤ oldᅟshop ﾠ'), 'oldshop');
      // the legacy rule is exactly trim, lower-case, collapse: nothing else
      expect(LegacyIdentityDenylist.normalize('Old͏Shop', foldArabic: false),
          'old͏shop');
      expect(LegacyIdentityDenylist.normalize('Old️Shop', foldArabic: false),
          'old️shop');
    });

    test('Latin, numeric and Arabic values hash as before in both rules', () {
      // no default-ignorable code point in any of these: both rules must give
      // what the rule before the invisible-character work gave
      String previousFolded(String v) {
        final noFormat = v.replaceAll(RegExp(r'\p{Cf}', unicode: true), '');
        final out = StringBuffer();
        for (final u in noFormat.codeUnits) {
          if ((u >= 0x064B && u <= 0x065F) || u == 0x0670 || u == 0x0640) {
            continue;
          }
          out.writeCharCode(
              (u == 0x0623 || u == 0x0625 || u == 0x0622 || u == 0x0671)
                  ? 0x0627
                  : u);
        }
        return out
            .toString()
            .trim()
            .toLowerCase()
            .replaceAll(RegExp(r'\s+'), ' ');
      }

      const corpus = <String>[
        'oldshop-1a2b3',
        'Old Shop Pharmacy',
        'com.OldShop.App',
        'info@zephyrmart.example',
        '1:123456789012:android:ABCDEF0123456789abcdef',
        'café ÉCOLE naïve',
        'أَكـاديمية '
            'الزفير',
        'متجر الزفير',
        'متجر‌الزفير',
        'old​shop­',
        '\u{1F600} oldshop \u{1F680}',
        'école',
        '9780201633610',
        '',
      ];
      for (final v in corpus) {
        expect(LegacyIdentityDenylist.normalize(v), previousFolded(v),
            reason: v);
      }
    });

    test('Unicode rules do touch what they should', () {
      expect(
          LegacyIdentityDenylist.normalize('old\u200Bshop\u00AD'), 'oldshop');
      expect(LegacyIdentityDenylist.normalize('\u0623\u064E\u0640'), '\u0627');
    });
  });
}
