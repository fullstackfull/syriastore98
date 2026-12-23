import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// D-023 / TEMPLATE-CONTRACT section 6: the language catalogues of the reusable
/// template carry no merchant contact data, domain, legal claim, jurisdiction or
/// brand. This is a text-level test of the shipped JSON, not of a build.
///
/// What it can prove: the structure (parse, parity), the absence of whole key
/// families, and the absence of contact-shaped data in any value. What it cannot
/// prove: that no brand name is hiding in free text. That is the job of the
/// hashed denylist scan (P2-7); a list of brand names is deliberately not kept
/// in a public test.
void main() {
  const languages = ['en', 'ar', 'bn', 'es', 'hi'];

  Map<String, String> load(String language) {
    final decoded = json.decode(File('assets/language/$language.json')
        .readAsStringSync(encoding: utf8));
    if (decoded is! Map<String, dynamic>) {
      throw StateError('$language.json root is not an object');
    }
    return decoded.map((key, value) {
      if (value is! String) {
        throw StateError('$language.json: "$key" is not a string');
      }
      return MapEntry(key, value);
    });
  }

  late final Map<String, Map<String, String>> catalogues;
  setUpAll(() {
    catalogues = {for (final language in languages) language: load(language)};
  });

  group('catalogue structure', () {
    for (final language in languages) {
      test('$language.json parses to a flat map of non-empty-keyed strings',
          () {
        final map = catalogues[language]!;
        expect(map, isNotEmpty);
        expect(map.keys.every((key) => key.trim().isNotEmpty), isTrue);
      });
    }

    test('every English key also exists in Arabic (the shipped pair)', () {
      final en = catalogues['en']!.keys.toSet();
      final ar = catalogues['ar']!.keys.toSet();
      expect(en.difference(ar), isEmpty,
          reason: 'keys present in en.json but missing from ar.json');
    });

    test('keys are unique and written one per line', () {
      // dart:convert keeps duplicate keys silently (last wins); count lines so a
      // pasted duplicate cannot hide.
      for (final language in languages) {
        final lines = File('assets/language/$language.json')
            .readAsLinesSync(encoding: utf8);
        final keyLine = RegExp(r'^\s*"((?:[^"\\]|\\.)*)"\s*:');
        final seen = <String>{};
        final duplicates = <String>[];
        for (final line in lines) {
          final match = keyLine.firstMatch(line);
          if (match == null) continue;
          final key = json.decode('"${match.group(1)}"') as String;
          if (!seen.add(key)) duplicates.add(key);
        }
        expect(duplicates, isEmpty, reason: '$language.json duplicate keys');
        expect(seen.length, catalogues[language]!.length,
            reason: '$language.json: one key per line, no inline objects');
      }
    });
  });

  group('no former-merchant content', () {
    test('no key family named after a merchant survives', () {
      for (final language in languages) {
        final offenders = catalogues[language]!
            .keys
            .where((key) => key.toLowerCase().startsWith('syria'))
            .toList();
        expect(offenders, isEmpty,
            reason: '$language.json merchant key family');
      }
    });

    // The one legal document that shipped inside the catalogues (privacy,
    // about-us and terms of a single merchant, with its contact line and its
    // jurisdiction). The real legal pages come from the backend (ConfigModel).
    const removedLegalBlock = [
      'privacyPolicyTitle',
      'privacyIntroductionContent',
      'privacyRightsContent',
      'privacyLawContent',
      'privacyContactContent',
      'aboutUsIntroContent',
      'aboutUsMissionContent',
      'aboutUsVisionContent',
      'termsIntroContent',
      'termsUsageContent',
    ];

    test('the merchant legal block is gone from every catalogue', () {
      for (final language in languages) {
        final present = removedLegalBlock
            .where((key) => catalogues[language]!.containsKey(key))
            .toList();
        expect(present, isEmpty, reason: '$language.json legal block keys');
      }
    });

    test('vendor welcome and copyright keys are gone', () {
      for (final language in languages) {
        final present = ['welcome_to_eFood', 'copyright']
            .where((key) => catalogues[language]!.containsKey(key))
            .toList();
        expect(present, isEmpty, reason: '$language.json vendor keys');
      }
    });

    // Contact-shaped data. These keys hold format examples and are not contact
    // data of anybody (a digits-only hint, the reserved example.com mailbox, an
    // illustrative phone format).
    const placeholderExamples = {
      'number_hint',
      'phoneHintFormat',
      'invalidEmailFormat',
    };
    final email = RegExp(r'[\w.+-]+@[\w-]+\.[\w.]+');
    final url = RegExp(r'(https?://|www\.)\S+', caseSensitive: false);
    final host = RegExp(
        r'\b[a-z0-9-]+\.(com|net|org|xyz|io|sy|eg|co|info|app|shop|store)\b',
        caseSensitive: false);
    final phone = RegExp(r'\+?\d[\d\s().-]{7,}\d');

    test('no value holds an e-mail address, URL, domain or phone number', () {
      final offenders = <String>[];
      for (final language in languages) {
        catalogues[language]!.forEach((key, value) {
          if (placeholderExamples.contains(key)) return;
          if (email.hasMatch(value) ||
              url.hasMatch(value) ||
              host.hasMatch(value) ||
              phone.hasMatch(value)) {
            offenders.add('$language:$key');
          }
        });
      }
      expect(offenders, isEmpty,
          reason: 'contact-shaped values (key names only, no values printed)');
    });

    test('the only mailbox a value may show is the reserved example one', () {
      for (final language in languages) {
        for (final value in catalogues[language]!.values) {
          for (final match in email.allMatches(value)) {
            // A boolean, not the value: a failure must not echo the address
            // into CI output.
            expect(match.group(0) == 'example@domain.com', isTrue,
                reason:
                    '$language.json shows a mailbox other than the example');
          }
        }
      }
    });

    test('neutralised keys exist in both shipped languages and are generic',
        () {
      const neutralised = [
        'onboarding_title_1',
        'onboarding_subtitle_1',
        'onboarding_title_2',
        'onboarding_subtitle_2',
        'onboarding_title_3',
        'onboarding_subtitle_3',
        'become_merchant_desc',
      ];
      // Vertical-specific words the former merchant's onboarding copy used.
      final vertical = RegExp(
          r'beauty|makeup|perfume|skin|glow|cosmetic|pharmacy|ميكب|عطور|بشرة|جمال|تجميل|صيدلية',
          caseSensitive: false);
      for (final language in ['en', 'ar']) {
        for (final key in neutralised) {
          final value = catalogues[language]![key];
          expect(value, isNotNull, reason: '$language:$key must still exist');
          expect(value!.trim(), isNotEmpty, reason: '$language:$key not empty');
          expect(vertical.hasMatch(value), isFalse,
              reason: '$language:$key must carry no vertical or brand wording');
        }
      }
    });
  });
}
