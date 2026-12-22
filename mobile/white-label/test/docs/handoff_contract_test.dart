import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// Session 11, Task H: `STORE-SYRIA-FLUTTER-CONTRACT.md` is the page another
/// team programs against, and it is the one document in this repository whose
/// readers cannot check it against the code — they do not have the code yet.
///
/// So two kinds of rot are worth catching here.
///
/// 1. **A missing section.** The owner named the twelve things the contract has
///    to state. A later edit that drops one leaves a platform team guessing at
///    exactly the point where guessing produces an unverifiable export.
/// 2. **A name that no longer exists.** The page quotes commands, issue codes,
///    fixture files and tool paths. Every one of those is checked against the
///    tree below, because a contract that cites `firebase_android_app_mismatch`
///    when the code is `firebase_android_package_mismatch` teaches a consumer
///    to branch on a string that will never arrive.
///
/// What this test deliberately does **not** do is assert that the prose is
/// good, or that Store Syria implements any of it. The third group below only
/// holds the page to saying that it does not.
void main() {
  final contract = File('docs/architecture/STORE-SYRIA-FLUTTER-CONTRACT.md');
  late String text;

  setUpAll(() {
    text = contract.readAsStringSync();
  });

  group('the handoff contract states all twelve required things', () {
    // The owner's list, in the owner's order. The wording of a heading may
    // change; the subject may not disappear.
    const required = <int, List<String>>{
      1: ['manifest'],
      2: ['Build-time', 'runtime'],
      3: ['Canonical JSON', 'version'],
      4: ['generation', 'command'],
      5: ['Validation', 'error reporting'],
      6: ['branding', 'Firebase'],
      7: ['Deterministic', 'verification'],
      8: ['Download package'],
      9: ['Signing', 'publishing'],
      10: ['Internal', 'commercial', 'delivery'],
      11: ['Security', 'secrets'],
      12: ['Platform responsibilities', 'Flutter responsibilities'],
    };

    final headings = RegExp(r'^## (\d+)\. (.+)$', multiLine: true)
        .allMatches(contract.readAsStringSync())
        .map((m) => MapEntry(int.parse(m.group(1)!), m.group(2)!))
        .toList();

    test('the twelve sections are numbered 1..12, in order, once each', () {
      expect(headings.map((e) => e.key).toList(),
          List<int>.generate(12, (i) => i + 1),
          reason: 'a section was dropped, renumbered or duplicated');
    });

    for (final entry in required.entries) {
      test('section ${entry.key} is about ${entry.value.first}', () {
        final heading =
            headings.firstWhere((h) => h.key == entry.key).value.toLowerCase();
        for (final word in entry.value) {
          expect(heading, contains(word.toLowerCase()),
              reason: 'section ${entry.key} must state '
                  '"${entry.value.join(' / ')}"');
        }
      });
    }
  });

  group('every name the contract cites exists', () {
    test('the issue codes it tells a platform to branch on are real', () {
      // Codes appear as `code_like_this` in backticks; only the ones that
      // read as an issue code are checked, and each must be constructed
      // somewhere in the generator or the config layer.
      final cited = RegExp(r'`([a-z][a-z0-9]*(?:_[a-z0-9]+){2,})`')
          .allMatches(text)
          .map((m) => m.group(1)!)
          .toSet()
        // Not issue codes: report-JSON keys and manifest paths.
        ..removeAll(const {
          'legacy_denylist_applied',
          'source_tree_sha256',
          'source_tree_excludes',
          'canonical_json_version',
          'schema_version',
        });
      expect(cited, isNotEmpty, reason: 'the page quotes issue codes');

      final haystack = <String>[
        for (final dir in const ['tool', 'lib'])
          for (final f in Directory(dir)
              .listSync(recursive: true)
              .whereType<File>()
              .where((f) => f.path.endsWith('.dart')))
            f.readAsStringSync(),
      ].join('\n');

      for (final code in cited) {
        expect(haystack, contains("'$code'"),
            reason: '"$code" is cited in the contract but no Dart source '
                'constructs it: a consumer branching on it would never match');
      }
    });

    test('the files and commands it names exist', () {
      final paths = <String>{
        for (final m in RegExp(r'`((?:tool|test|docs|android|lib)/[^`\s]+)`')
            .allMatches(text))
          m.group(1)!,
        for (final m
            in RegExp(r'dart run (tool/[A-Za-z0-9_/]+\.dart)').allMatches(text))
          m.group(1)!,
      }..removeWhere((p) => p.endsWith('/'));

      expect(paths.length, greaterThan(5));
      for (final p in paths) {
        expect(File(p).existsSync() || Directory(p).existsSync(), isTrue,
            reason: '$p is cited in the contract but is not in the tree');
      }
    });

    test('the documents it points at are either in docs/ or generated', () {
      final docs = RegExp(r'`([A-Z][A-Z0-9-]+\.md)`')
          .allMatches(text)
          .map((m) => m.group(1)!)
          .toSet();
      expect(docs, contains('MERCHANT-MANIFEST.md'));

      // Some pages the contract names do not live here at all: the generator
      // writes them into each export. Citing one is right, but a reader has to
      // be able to find it, so each name must be either a file under docs/ or
      // one this generator emits.
      final generator =
          File('tool/merchant_generator/generator.dart').readAsStringSync();

      for (final d in docs) {
        final inTree = const [
          'docs/architecture/',
          'docs/legal/',
          'docs/project/',
          'docs/integration/',
          'docs/discovery/',
          'docs/',
        ].any((dir) => File('$dir$d').existsSync());
        expect(inTree || generator.contains("'$d'"), isTrue,
            reason: '$d is cited but is neither a file under docs/ nor a '
                'document the generator writes into an export');
      }
    });
  });

  group('the contract does not overclaim', () {
    test('it says the Store Syria side is not implemented', () {
      expect(text, contains('not implemented'));
      expect(text.toLowerCase(), contains('does not claim that store syria'),
          reason: 'the owner asked specifically that the page not read as a '
              'description of a working integration');
    });

    test('it does not present the delivery record as a licence', () {
      final lower = text.toLowerCase();
      expect(lower, contains('audit trail, not proof of licence'));
      for (final phrase in const [
        'legally cleared',
        'licence approved',
        'license approved',
      ]) {
        expect(lower, isNot(contains(phrase)));
      }
    });

    test('it does not promise a runtime configuration channel', () {
      expect(text, contains('applies to your next app update'));
      expect(text, contains('nothing from the manifest'),
          reason: 'today no manifest field is runtime, and the page has to '
              'say so where a reader would otherwise assume otherwise');
    });
  });
}
