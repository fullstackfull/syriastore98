import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

/// A denylist file says how its values were normalised before they were
/// hashed (the "normalization" field). The real file was hashed with the first
/// rule ("legacy": trim, lower-case, single spaces) and its plain values are
/// not available, so it cannot be rehashed; a file written by the build tool
/// carries the second rule ("folded": format characters removed, Arabic
/// folded). The list keeps the flag of the file it came from, for entries and
/// for text. Every value here is fictional.
void main() {
  const legacyMarker =
      'trim, lower-case, single spaces; length in UTF-16 code units';
  const foldedMarker = 'remove format characters, fold Arabic (diacritics, '
      'tatweel, alef forms), trim, lower-case, single spaces; length in '
      'UTF-16 code units';

  // 'akadimiyya al-zafir' (a made-up name) as it was typed when hashed:
  // hamza-alef, a fatha and a tatweel
  const typed = '\u0623\u064E\u0643\u0640\u0627\u062F\u064A\u0645\u064A\u0629 '
      '\u0627\u0644\u0632\u0641\u064A\u0631';
  // the same name with plain alef, no marks, no tatweel
  const plainSpelling = '\u0627\u0643\u0627\u062F\u064A\u0645\u064A\u0629 '
      '\u0627\u0644\u0632\u0641\u064A\u0631';
  // typed with another alef form and a kasra, tatweel elsewhere
  const otherSpelling =
      '\u0625\u0643\u0650\u0627\u062F\u064A\u0645\u064A\u0629 '
      '\u0627\u0644\u0640\u0632\u0641\u064A\u0631';

  LegacyIdentityDenylist listOf(String plain, {required bool fold}) =>
      LegacyIdentityDenylist([
        DenylistEntry.fromPlain('ar', 'brand_name', 'hard', plain,
            foldArabic: fold),
      ], foldArabic: fold);

  Set<String> ids(LegacyIdentityDenylist d, String text) =>
      d.scanText(text).map((h) => h.id).toSet();

  group('the two markers', () {
    test('are published as constants', () {
      expect(LegacyIdentityDenylist.legacyNormalization, legacyMarker);
      expect(LegacyIdentityDenylist.foldedNormalization, foldedMarker);
    });

    test('a list written by toJson says which rule its hashes follow', () {
      final folded = listOf('oldshop', fold: true).toJson();
      final legacy = listOf('oldshop', fold: false).toJson();
      expect(folded['normalization'], foldedMarker);
      expect(legacy['normalization'], legacyMarker);
    });

    test('the default, in memory, is the folded rule', () {
      final d = LegacyIdentityDenylist(const <DenylistEntry>[]);
      expect(d.foldArabic, isTrue);
      expect(DenylistEntry.fromPlain('a', 'c', 'hard', typed).hash,
          DenylistEntry.fromPlain('a', 'c', 'hard', plainSpelling).hash);
      expect(d.toJson()['normalization'], foldedMarker);
    });
  });

  group('a legacy file (hashed before Arabic folding existed)', () {
    final legacy = listOf(typed, fold: false);

    test('finds the name with exactly the spelling it was hashed with', () {
      expect(ids(legacy, 'x $typed y'), {'ar'});
      expect(ids(legacy, '"$typed"'), {'ar'});
    });

    test('does not find it with a folded or another spelling', () {
      expect(ids(legacy, plainSpelling), isEmpty);
      expect(ids(legacy, otherSpelling), isEmpty);
      // not even with only the tatweel removed
      expect(ids(legacy, typed.replaceAll('\u0640', '')), isEmpty);
    });

    test('its entry hashes to the old rule, marks and all', () {
      final e = DenylistEntry.fromPlain('ar', 'c', 'hard', '  $typed ',
          foldArabic: false);
      expect(e.hash, sha256OfString(typed));
      expect(e.length, typed.length);
    });

    test('matchesValue follows the same rule', () {
      expect(legacy.matchesValue(typed), isTrue);
      expect(legacy.matchesValue(plainSpelling), isFalse);
    });

    test('keeps the new token boundaries, joined forms and encodings', () {
      final latin = LegacyIdentityDenylist([
        DenylistEntry.fromPlain('brand', 'c', 'hard', 'oldshop',
            foldArabic: false),
        DenylistEntry.fromPlain('two', 'c', 'hard', 'Zephyr Mart',
            foldArabic: false),
      ], foldArabic: false);
      for (final text in [
        '\u201Coldshop\u201D',
        'oldshop\u200B',
        'old\u200Bshop',
        'old_shop',
        'OldShop',
        'my-oldshop-app',
        r'oldshop',
        '%6Fldshop',
        '&#111;ldshop',
      ]) {
        expect(ids(latin, text), contains('brand'), reason: text);
      }
      expect(ids(latin, 'Zephyr\u2014Mart'), {'two'});
      expect(ids(latin, 'zephyr_mart'), {'two'});
      expect(ids(latin, 'oldshops'), isEmpty);
    });

    test('an entry with a format character inside cannot be found: refused',
        () {
      // the old rule keeps the character in the hash, text can never carry it
      expect(
          () => DenylistEntry.fromPlain('x', 'c', 'hard', 'old\u200Bshop',
              foldArabic: false),
          throwsArgumentError);
      // the folded rule removes it first
      expect(DenylistEntry.fromPlain('x', 'c', 'hard', 'old\u200Bshop').hash,
          sha256OfString('oldshop'));
    });

    test('an entry typed with marks is accepted: marks stay in the word', () {
      expect(
          () => DenylistEntry.fromPlain('x', 'c', 'hard', typed,
              foldArabic: false),
          returnsNormally);
    });
  });

  group('a folded file', () {
    final folded = listOf(typed, fold: true);

    test('finds the name in every spelling', () {
      expect(ids(folded, typed), {'ar'});
      expect(ids(folded, plainSpelling), {'ar'});
      expect(ids(folded, otherSpelling), {'ar'});
    });

    test('hashes the folded value', () {
      expect(DenylistEntry.fromPlain('ar', 'c', 'hard', typed).hash,
          sha256OfString(plainSpelling));
    });
  });

  group('Latin and numeric hashes are identical in both forms', () {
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

    test('known digests', () {
      pinned.forEach((plain, digest) {
        for (final fold in [true, false]) {
          expect(
              DenylistEntry.fromPlain('p', 'c', 'hard', plain, foldArabic: fold)
                  .hash,
              digest,
              reason: '$plain fold=$fold');
        }
      });
    });

    test('the legacy rule is exactly the old rule for any string', () {
      String old(String v) =>
          v.trim().toLowerCase().replaceAll(RegExp(r'\s+'), ' ');
      for (final v in <String>[
        'oldshop',
        '  Zephyr   MART ',
        'caf\u00E9 \u00C9COLE',
        typed,
        plainSpelling,
        otherSpelling,
        'old\u200Bshop\u00AD',
        '\u202Eoldshop',
        '\uFEFFoldshop',
        'tab\tand\nnewline',
        '',
      ]) {
        expect(LegacyIdentityDenylist.normalize(v, foldArabic: false), old(v),
            reason: v.codeUnits.toString());
      }
      // and the folded rule is not, for these
      expect(LegacyIdentityDenylist.normalize(typed), isNot(old(typed)));
      expect(LegacyIdentityDenylist.normalize('old\u200Bshop'), 'oldshop');
    });
  });

  group('the flag travels with the file', () {
    Map<String, Object?> roundTrip(LegacyIdentityDenylist d) =>
        jsonDecode(jsonEncode(d.toJson())) as Map<String, Object?>;

    test('a round trip keeps it, and the findings', () {
      for (final fold in [true, false]) {
        final original = listOf(typed, fold: fold);
        final json = roundTrip(original);
        expect(json['normalization'], fold ? foldedMarker : legacyMarker);
        final loaded = LegacyIdentityDenylist.fromJson(json);
        expect(loaded.foldArabic, fold);
        expect(loaded.entries.single.hash, original.entries.single.hash);
        expect(ids(loaded, typed), {'ar'});
        expect(ids(loaded, plainSpelling), fold ? {'ar'} : isEmpty);
      }
    });

    test('the loader reads the marker of the file', () {
      final base = roundTrip(listOf('oldshop', fold: true));
      expect(
          LegacyIdentityDenylist.fromJson(
              {...base, 'normalization': legacyMarker}).foldArabic,
          isFalse);
      expect(
          LegacyIdentityDenylist.fromJson(
              {...base, 'normalization': foldedMarker}).foldArabic,
          isTrue);
    });

    test('an unknown, missing or malformed marker is refused', () {
      final base = roundTrip(listOf('oldshop', fold: true));
      for (final marker in <Object?>[
        'something else',
        '',
        legacyMarker.toUpperCase(),
        ' $legacyMarker',
        '$foldedMarker.',
        42,
        true,
        <String>[legacyMarker],
        null,
      ]) {
        expect(
            () => LegacyIdentityDenylist.fromJson(
                {...base, 'normalization': marker}),
            throwsFormatException,
            reason: '$marker');
      }
      final without = {...base}..remove('normalization');
      expect(() => LegacyIdentityDenylist.fromJson(without),
          throwsFormatException);
    });
  });
}
