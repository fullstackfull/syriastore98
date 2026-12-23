// Writes the cross-language parity corpus for canonical JSON (P3-7).
//
// Store Syria's platform will write merchant manifests in PHP, and the export's
// tree hash is computed over the canonical bytes — so "nearly the same JSON" is
// a failed download with no visible cause. The rules are documented on
// `canonicalJson`; this corpus is what a PHP test can actually assert against:
// an input, the bytes this implementation produces for it, and their digest.
//
//   dart run tool/generate_parity_fixtures.dart            # check, changes nothing
//   dart run tool/generate_parity_fixtures.dart --write    # refresh deliberately
//
// Runs on the plain Dart VM: no Flutter, no dart:ui (see
// test/generator/cli_runs_on_dart_vm_test.dart for why that matters).
import 'dart:convert';
import 'dart:io';

import 'package:syriapharmacy/core/security/sha256.dart';

import 'merchant_generator/generator.dart';

/// The shape corpus: one value per documented rule, with the keys deliberately
/// out of order so the fixture demonstrates the sort rather than asserting it.
Map<String, Object?> edgeShapes() => <String, Object?>{
      'zz_last': 'sorted after everything else',
      'nested': <String, Object?>{
        'b': <Object?>[
          1,
          'two',
          <String, Object?>{'inner_b': true, 'inner_a': null},
        ],
        'a': <String, Object?>{},
      },
      'empty_list': <Object?>[],
      'empty_map': <String, Object?>{},
      'empty_string': '',
      // Written as they are: a PHP encoder needs JSON_UNESCAPED_UNICODE and
      // JSON_UNESCAPED_SLASHES to match these bytes.
      'unicode_raw': 'متجر أكمي — Acme / DEL\u007f    ',
      // Escaped: the five named ones, then lower-case \u00xx.
      'control_chars': '\b\t\n\f\r\u0001\u001f',
      'quote_and_backslash': r'he said "x" \ y',
      'integers': <Object?>[0, -1, 9007199254740992, -9007199254740992],
      'booleans': <Object?>[true, false],
      'null_value': null,
      'ARABIC_KEY_متجر': 'a non-ASCII key sorts by code unit',
      'Aa': 'upper case sorts before lower case: A < a',
      'aa': 'and so "Aa" comes before "aa"',
    };

class ParityCase {
  ParityCase(
      this.name, this.inputPath, this.canonicalPath, this.value, this.note);

  final String name;

  /// Where the input lives, relative to `test/fixtures/parity/`.
  final String inputPath;

  /// Where the expected canonical bytes live, relative to the same directory.
  /// For the two merchant manifests this points **into
  /// `test/fixtures/manifests/`**, which already owns those bytes and has its
  /// own guard: a second copy here would be a second source of truth, and the
  /// two would drift.
  final String canonicalPath;
  final Object? value;
  final String note;
}

/// True when this case's canonical bytes are owned by another fixture
/// directory, and this tool must therefore not write them.
bool _ownedElsewhere(ParityCase c) => c.canonicalPath.startsWith('..');

void main(List<String> args) {
  final write = args.contains('--write');
  if (args.any((a) => a != '--write')) {
    stderr.writeln('usage: dart run tool/generate_parity_fixtures.dart '
        '[--write]');
    exit(2);
  }

  final root = Directory('test/fixtures/parity');
  Object? readJson(String path) =>
      jsonDecode(File(path).readAsStringSync()) as Object?;

  final cases = <ParityCase>[
    ParityCase(
        'acme-manifest',
        '../manifests/acme.manifest.json',
        '../manifests/acme.canonical.json',
        readJson('test/fixtures/manifests/acme.manifest.json'),
        'a whole merchant manifest, as the platform will store it; the bytes '
            'belong to test/fixtures/manifests/'),
    ParityCase(
        'bravo-manifest',
        '../manifests/bravo.manifest.json',
        '../manifests/bravo.canonical.json',
        readJson('test/fixtures/manifests/bravo.manifest.json'),
        'a second merchant: proves nothing of the first leaks into the bytes'),
    ParityCase(
        'edge-shapes',
        'input/edge-shapes.json',
        'canonical/edge-shapes.json',
        edgeShapes(),
        'one value per documented rule (sorting, escapes, integers, empties)'),
  ];

  final index = <String, Object?>{
    'what': 'Canonical-JSON parity corpus (P3-7). A PHP implementation reads '
        'each case\'s input, canonicalises it, and must produce the committed '
        'bytes exactly. Paths are relative to this file; the two merchant '
        'cases point into test/fixtures/manifests/, which owns those bytes. '
        'The other half of the contract, the export tree hash, is per template '
        'version and is not fixtured here: every export carries its own '
        'source_tree_sha256 in merchant-export.json, and '
        'tool/verify_merchant_export.dart checks it (--expected-tree-sha256 '
        'pins an expected one). Regenerate with '
        'dart run tool/generate_parity_fixtures.dart --write',
    'canonical_json_version': 1,
    'rules': <String>[
      'object keys sorted by UTF-16 code unit, two-space indent, LF line ends, '
          'one trailing newline',
      'strings: escape only " \\ and the five control characters as '
          r'\b \t \n \f \r; every other character below U+0020 as \u00xx with '
          'lower-case hex; everything else, including / and non-ASCII, written '
          'as it is',
      'numbers: only integers of magnitude at most 2^53, plain decimal digits '
          'with an optional minus; any other number is refused rather than '
          'rewritten',
      'true, false and null as literals',
    ],
    'cases': <Object?>[],
  };

  var changed = 0;
  for (final c in cases) {
    final produced = canonicalJson(c.value);
    final bytes = utf8.encode(produced);
    final digest = sha256Hex(bytes);

    if (write) {
      if (c.inputPath.startsWith('input/')) {
        final input = File('${root.path}/${c.inputPath}');
        input.parent.createSync(recursive: true);
        // The input keeps its author's key order on purpose.
        input.writeAsStringSync(
            '${const JsonEncoder.withIndent('  ').convert(c.value)}\n');
      }
      if (!_ownedElsewhere(c)) {
        final out = File('${root.path}/${c.canonicalPath}');
        out.parent.createSync(recursive: true);
        if (!out.existsSync() || out.readAsStringSync() != produced) changed++;
        out.writeAsBytesSync(bytes);
      }
    }

    (index['cases']! as List).add(<String, Object?>{
      'name': c.name,
      'note': c.note,
      'input': c.inputPath,
      'canonical': c.canonicalPath,
      // UTF-8 BYTES. `produced.length` counts UTF-16 code units, which is a
      // smaller number as soon as the document holds Arabic text or an em
      // dash — and a PHP implementation comparing with strlen() would read
      // that as a failure while the content was identical.
      'bytes': bytes.length,
      'sha256': digest,
    });
  }

  final indexText = canonicalJson(index);
  final indexFile = File('${root.path}/index.json');
  if (write) {
    indexFile.parent.createSync(recursive: true);
    if (!indexFile.existsSync() || indexFile.readAsStringSync() != indexText) {
      changed++;
    }
    indexFile.writeAsStringSync(indexText);
    stdout.writeln('wrote ${cases.length} case(s) to ${root.path} '
        '($changed file(s) changed)');
    return;
  }

  // Check mode: say what would change, change nothing, and fail if anything
  // would — so CI and a reviewer see drift without a refresh happening by
  // accident.
  final problems = <String>[];
  if (!indexFile.existsSync() || indexFile.readAsStringSync() != indexText) {
    problems.add('index.json');
  }
  for (final c in cases) {
    // Checked for every case, including the ones another directory owns: if
    // those bytes ever stop matching, this corpus is lying about them.
    final out = File('${root.path}/${c.canonicalPath}');
    if (!out.existsSync() || out.readAsStringSync() != canonicalJson(c.value)) {
      problems.add(c.canonicalPath);
    }
  }
  if (problems.isEmpty) {
    stdout.writeln('parity corpus is current (${cases.length} cases)');
    return;
  }
  stderr.writeln('the parity corpus is stale: ${problems.join(', ')}');
  stderr.writeln('run with --write if the change is deliberate');
  exit(1);
}
