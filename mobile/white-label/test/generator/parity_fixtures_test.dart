import 'dart:convert';
import 'dart:io';

import 'package:syriapharmacy/core/security/sha256.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/generator.dart';

/// P3-7. Store Syria's platform will write merchant manifests in PHP and must
/// produce **byte-identical** canonical JSON, because the export's tree hash is
/// computed over those bytes: one different space and a merchant's download
/// fails verification for a reason nobody can see.
///
/// A document describing the rules is not enough to test against, so the rules
/// ship as fixtures: an input, the canonical bytes this implementation produces
/// for it, and their SHA-256. A PHP test reads the input, canonicalises it and
/// compares with the committed bytes. This test keeps that corpus honest from
/// the Dart side — if `canonicalJson` ever changes, the fixtures stop matching
/// and this fails before the platform notices.
///
/// Refresh the corpus deliberately:
///   dart run tool/generate_parity_fixtures.dart --write
void main() {
  final dir = Directory('test/fixtures/parity');
  final indexFile = File('${dir.path}/index.json');

  test('the corpus exists and indexes itself', () {
    expect(dir.existsSync(), isTrue);
    expect(indexFile.existsSync(), isTrue);
    final index = jsonDecode(indexFile.readAsStringSync()) as Map;
    expect(index['canonical_json_version'], 1);
    final cases = (index['cases']! as List).cast<Map<String, Object?>>();
    // The two synthetic merchants plus the shape corpus, at least.
    expect(cases.length, greaterThanOrEqualTo(3));
    expect(
        cases.map((c) => c['name']),
        containsAll(
            <String>['acme-manifest', 'bravo-manifest', 'edge-shapes']));
  });

  test('every case still canonicalises to exactly the committed bytes', () {
    final index = jsonDecode(indexFile.readAsStringSync()) as Map;
    for (final c in (index['cases']! as List).cast<Map<String, Object?>>()) {
      final name = c['name']! as String;
      final input = File('${dir.path}/${c['input']}');
      final expected = File('${dir.path}/${c['canonical']}');
      expect(input.existsSync(), isTrue, reason: '$name has no input file');
      expect(expected.existsSync(), isTrue,
          reason: '$name has no expected file');

      final produced =
          canonicalJson(jsonDecode(input.readAsStringSync()) as Object?);
      // Bytes, not strings: the contract is about bytes on disk.
      expect(utf8.encode(produced), expected.readAsBytesSync(),
          reason:
              '$name: canonicalJson no longer produces the committed bytes');
      // UTF-8 BYTES, not Dart string length: a PHP implementation compares
      // with strlen(), and `produced.length` counts UTF-16 code units, so an
      // Arabic string or an em dash made the recorded number smaller than the
      // file on disk. Caught by cross-checking the corpus from python — which
      // is exactly what this corpus exists for.
      expect(utf8.encode(produced).length, c['bytes'],
          reason: '$name: the recorded length is not the UTF-8 byte count');
      expect(expected.lengthSync(), c['bytes'],
          reason: '$name: the committed file is not the recorded size');
      expect(sha256Hex(utf8.encode(produced)), c['sha256'],
          reason: '$name: the recorded digest is stale');
    }
  });

  group('the rules a PHP implementation has to match', () {
    // Each of these is a line of canonicalJson's documented contract, pinned
    // against a value rather than against prose.
    test('keys are sorted, two-space indent, one trailing newline', () {
      final out = canonicalJson(<String, Object?>{
        'b': 1,
        'a': <String, Object?>{'d': <Object?>[], 'c': <String, Object?>{}},
      });
      expect(
          out,
          '{\n'
          '  "a": {\n'
          '    "c": {},\n'
          '    "d": []\n'
          '  },\n'
          '  "b": 1\n'
          '}\n');
    });

    test('non-ASCII text is written as it is, not escaped', () {
      final out = canonicalJson(<String, Object?>{'k': 'متجر — ok/DEL\u007f'});
      expect(out, contains('متجر — ok/DEL\u007f'),
          reason: 'escaping non-ASCII would change the bytes a PHP encoder '
              'produces with JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES');
    });

    test('the five named control escapes, and lower-case \\u00xx otherwise',
        () {
      final out = canonicalJson(<String, Object?>{
        'k': '\b\t\n\f\r\u0001\u001f',
      });
      expect(out, contains(r'\b\t\n\f\r\u0001\u001f'));
    });

    test('an integer at the edge is kept; anything else is refused', () {
      expect(canonicalJson(<String, Object?>{'n': 9007199254740992}),
          contains('9007199254740992'));
      expect(() => canonicalJson(<String, Object?>{'n': 1.5}),
          throwsArgumentError);
      expect(
          () => canonicalJson(<String, Object?>{'n': 2.0}), throwsArgumentError,
          reason:
              '2.0 has no portable spelling: PHP writes 2.0, Dart writes 2');
    });
  });
}
