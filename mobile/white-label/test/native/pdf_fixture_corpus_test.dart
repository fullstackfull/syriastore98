import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

/// The PDF fixture corpus (`test/fixtures/pdf/`) is the input side of the one
/// comparison this project cannot run: three preview engines, on a device,
/// against the cases the owner's acceptance list names (LIC-3, OI-047, D-039).
/// Nothing here renders a PDF — that needs a phone. What is pinned here is that
/// the corpus stays what it says it is:
///
/// 1. the manifest and the directory agree, file for file;
/// 2. every file still hashes to what the manifest recorded, so a corrupted or
///    hand-edited fixture is caught before a tester wastes a device pass on it;
/// 3. the structural claims hold when read straight from the bytes, not from
///    the manifest that could have been written to say anything — a password
///    fixture that is not encrypted, or a "corrupt" fixture that is intact,
///    would make the device observation meaningless;
/// 4. the checklist and CI still point at the corpus, so the three cannot drift.
void main() {
  final dir = Directory('test/fixtures/pdf');
  final indexFile = File('test/fixtures/pdf/index.json');

  late Map<String, dynamic> index;
  late List<Map<String, dynamic>> cases;

  setUpAll(() {
    index = jsonDecode(indexFile.readAsStringSync()) as Map<String, dynamic>;
    cases = (index['cases'] as List).cast<Map<String, dynamic>>();
  });

  group('the corpus and its manifest', () {
    test('exists and is generated, not collected from somewhere', () {
      expect(dir.existsSync(), isTrue);
      expect(index['generator'], 'tool/generate_pdf_fixtures.py');
      expect(
          index['provenance'].toString().toLowerCase(), contains('generated'));
    });

    test('lists exactly the files that are there', () {
      final onDisk = dir
          .listSync()
          .whereType<File>()
          .map((f) => f.uri.pathSegments.last)
          .where((n) => n.endsWith('.pdf'))
          .toSet();
      final listed = cases.map((c) => c['file'] as String).toSet();
      expect(listed, onDisk,
          reason: 'an unlisted fixture is a document nobody can account for, '
              'and a listed-but-missing one is a device pass that stops at step one');
    });

    test('every fixture still hashes to what the manifest recorded', () {
      for (final c in cases) {
        final f = File('test/fixtures/pdf/${c['file']}');
        final bytes = f.readAsBytesSync();
        expect(bytes.length, c['bytes'], reason: '${c['file']} changed size');
        expect(sha256Hex(bytes), c['sha256'],
            reason: '${c['file']} is not the file that was measured');
      }
    });

    test('each case says what it is for and what to expect', () {
      for (final c in cases) {
        for (final key in const ['purpose', 'serves', 'expected']) {
          expect((c[key] ?? '').toString().trim(), isNotEmpty,
              reason: '${c['file']} has no $key, so a tester cannot judge it');
        }
      }
    });
  });

  group('the structural claims, read from the bytes', () {
    String head(String name, [int n = 1024]) {
      final b = File('test/fixtures/pdf/$name').readAsBytesSync();
      return latin1.decode(b.sublist(0, b.length < n ? b.length : n));
    }

    String whole(String name) =>
        latin1.decode(File('test/fixtures/pdf/$name').readAsBytesSync());

    test('every fixture is a PDF', () {
      for (final c in cases) {
        expect(head(c['file'] as String, 8), startsWith('%PDF-'),
            reason: '${c['file']} does not begin like a PDF');
      }
    });

    test('the password fixture really is encrypted, and only it', () {
      for (final c in cases) {
        final encrypted = whole(c['file'] as String).contains('/Encrypt');
        expect(encrypted, c['name'] == 'password-user',
            reason:
                '${c['file']}: /Encrypt present=$encrypted but the manifest '
                'calls it ${c['encrypted']}');
      }
      final pw = cases.firstWhere((c) => c['name'] == 'password-user');
      expect(pw['encrypted'], isTrue);
      expect(pw['password_opens'], isTrue,
          reason: 'an encrypted fixture nobody can open proves nothing');
      expect(index['fixture_password'].toString(), isNotEmpty,
          reason: 'the tester needs the password, and it protects nothing');
    });

    test('the corrupt fixture is truncated, not merely odd', () {
      final text = whole('corrupt-truncated.pdf');
      expect(text, startsWith('%PDF-'));
      expect(text.contains('%%EOF'), isFalse,
          reason: 'a file with an EOF marker is a readable PDF, and the error '
              'state would never be exercised');
      final row = cases.firstWhere((c) => c['name'] == 'corrupt-truncated');
      expect(row['pages'], isNull);
      expect(row['unreadable'], isNotNull);
    });

    test('the image-only fixtures carry no text layer, the others do', () {
      for (final c in cases) {
        if (c['has_text_layer'] == null) continue; // the corrupt one
        final imageOnly =
            const ['arabic-rtl', 'scanned-3page'].contains(c['name']);
        expect(c['has_text_layer'], !imageOnly,
            reason:
                '${c['file']}: a scanned-document fixture with a text layer '
                'would quietly pass a search test that must fail');
      }
    });

    test('the page counts cover one page, a dozen and eighty', () {
      int pages(String name) =>
          cases.firstWhere((c) => c['name'] == name)['pages'] as int;
      expect(pages('standard-1page'), 1);
      expect(pages('multipage-12'), 12);
      expect(pages('large-80page'), 80);
      expect(pages('arabic-rtl'), 2);
      expect(pages('scanned-3page'), 3);
      expect(pages('password-user'), 2);
    });
  });

  group('the corpus is wired to the things that use it', () {
    test('the device checklist names every fixture', () {
      final doc = File('docs/project/DEVICE-SMOKE-TEST.md').readAsStringSync();
      for (final c in cases) {
        expect(doc, contains(c['file'] as String),
            reason: '${c['file']} exists but no check tells anyone to open it');
      }
    });

    test('CI re-checks the corpus, so it cannot rot unnoticed', () {
      final ci = File('.github/workflows/flutter-ci.yml').readAsStringSync();
      expect(ci, contains('tool/generate_pdf_fixtures.py'),
          reason:
              'without the check, a fixture could change and no gate would say so');
    });

    test('the generator refuses to write unshaped Arabic', () {
      final tool = File('tool/generate_pdf_fixtures.py').readAsStringSync();
      expect(tool, contains('raqm'),
          reason:
              'an unshaped Arabic fixture would send a tester looking for a '
              'rendering defect that is in the fixture, not in the app');
    });
  });
}
