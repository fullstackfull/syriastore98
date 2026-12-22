import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// `tool/provenance_census.py` answers a question the owner has to put to a
/// licensor: how much of what a merchant receives is still the purchased
/// material, and how much is this project's own work. The numbers are evidence,
/// so two things have to hold: the census must be internally consistent (every
/// file lands in exactly one bucket), and the write-up must say which commits
/// it was measured against — a page of percentages with no baseline is not
/// evidence, it is an impression.
///
/// The shares themselves are deliberately NOT pinned: they move as this project
/// writes more of its own code, and a test that forbade that would be a test
/// against progress.
void main() {
  final doc = File('docs/legal/SOURCE-PROVENANCE-MATRIX.md');
  final tool = File('tool/provenance_census.py');

  late Map<String, dynamic> census;

  setUpAll(() {
    final run = Process.runSync(
        'python3', ['-I', 'tool/provenance_census.py', '--json']);
    expect(run.exitCode, 0, reason: run.stderr.toString());
    census = jsonDecode(run.stdout as String) as Map<String, dynamic>;
  });

  group('the census tool', () {
    test('exists and names one baseline, in one place', () {
      expect(tool.existsSync(), isTrue);
      final text = tool.readAsStringSync();
      final assignments =
          RegExp(r'^BASELINE = "', multiLine: true).allMatches(text).length;
      expect(assignments, 1,
          reason: 'two definitions of "inherited" would be two different '
              'answers to the same question');
    });

    test('every tracked file lands in exactly one bucket', () {
      final repo = census['repository'] as Map<String, dynamic>;
      final buckets = (repo['buckets'] as Map<String, dynamic>)
          .values
          .map((b) => (b as Map<String, dynamic>)['files'] as int)
          .toList();
      expect(buckets.reduce((a, b) => a + b), repo['total_files'],
          reason: 'the buckets must partition the tree, not sample it');
    });

    test('nothing in the repository counts as generated-or-merchant', () {
      final repo = census['repository'] as Map<String, dynamic>;
      final generated =
          (repo['buckets'] as Map<String, dynamic>)['GENERATED_OR_MERCHANT']
              as Map<String, dynamic>;
      expect(generated['files'], 0,
          reason: 'that bucket exists for files that appear only inside an '
              'export (a merchant\'s Firebase file, the generated defines); a '
              'tracked file in it means the classification is wrong');
    });

    test('the inherited share is not empty, and neither is the first-party one',
        () {
      final b = (census['repository'] as Map<String, dynamic>)['buckets']
          as Map<String, dynamic>;
      int files(String k) => (b[k] as Map<String, dynamic>)['files'] as int;
      expect(files('INHERITED_UNMODIFIED') + files('INHERITED_MODIFIED'),
          greaterThan(0));
      expect(files('FIRST_PARTY'), greaterThan(0));
    });
  });

  group('the write-up', () {
    test('states the baseline the tool actually uses', () {
      final baseline = census['baseline'] as String;
      expect(doc.readAsStringSync(), contains(baseline),
          reason: 'the page must name the commit its percentages are measured '
              'against, and it must be the one the tool uses');
    });

    test('says when it was measured and against which commit', () {
      final text = doc.readAsStringSync();
      expect(text, contains('Measured 2026-10-28 at commit'));
      expect(text, contains('python3 tool/provenance_census.py'),
          reason: 'a reader has to be able to re-run it');
    });

    test('claims no clearance and alleges no infringement', () {
      final text = doc.readAsStringSync().toLowerCase();
      for (final phrase in const [
        'purchased legitimately',
        'makes no legal claim',
      ]) {
        expect(text, contains(phrase),
            reason: 'this page is a measurement; both readings have to be '
                'ruled out in its own words');
      }
      for (final forbidden in const [
        'we are licensed to',
        'this is permitted',
        'infringement',
      ]) {
        expect(text, isNot(contains(forbidden)),
            reason: 'the page must not decide what only the licence can');
      }
    });
  });
}
