import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The generator's command-line tools must compile and run under the **plain
/// Dart VM**, because that is how Store Syria will run them and how
/// `CLAUDE.md` documents them (`dart run tool/...`).
///
/// Why a test that starts a process: every other generator test runs inside
/// `flutter test`, where the Flutter SDK libraries resolve. A `tool/` file that
/// imports something from `lib/` which in turn imports `package:flutter/...`
/// therefore passes the whole suite and still fails the moment anyone runs the
/// tool for real (`Error: Method not found: 'Color'`). VERIFIED: that is
/// exactly how the BR-11 validation broke `generate_merchant_source` in
/// Session 5.
void main() {
  late String dart;

  setUpAll(() {
    dart = _dartExecutable();
  });

  /// Runs the tool with no arguments: every tool here answers that with its
  /// usage text and a non-zero exit code, which is enough to prove the whole
  /// program compiled.
  void expectCompilesAndRuns(String tool) {
    final result = Process.runSync(dart, ['run', tool],
        workingDirectory: Directory.current.path);
    final output = '${result.stdout}\n${result.stderr}';
    expect(output, isNot(contains('Error: Method not found')),
        reason: '$tool pulled a Flutter-only library into the Dart VM:\n'
            '${_firstErrorLines(output)}');
    expect(output, isNot(contains("Error: Couldn't resolve the package")),
        reason:
            '$tool cannot resolve its imports:\n${_firstErrorLines(output)}');
    expect(output, isNot(contains('package:flutter/')),
        reason: '$tool reached into Flutter:\n${_firstErrorLines(output)}');
    // A compile failure in the Dart VM exits with 254; usage exits with 2.
    expect(result.exitCode, lessThan(64),
        reason: '$tool exited $result.exitCode, which is not a usage error:\n'
            '${_firstErrorLines(output)}');
  }

  test('generate_merchant_source runs under the Dart VM', () {
    expectCompilesAndRuns('tool/generate_merchant_source.dart');
  });

  test('verify_merchant_export runs under the Dart VM', () {
    expectCompilesAndRuns('tool/verify_merchant_export.dart');
  });

  test('generate_sample_bundle runs under the Dart VM', () {
    expectCompilesAndRuns('tool/generate_sample_bundle.dart');
  });

  test('scan_legacy_identity runs under the Dart VM', () {
    // It succeeds with no arguments by scanning the whole tree, which is slow
    // here, so point it at an empty directory: the compile is what matters.
    final empty = Directory.systemTemp.createTempSync('scan_vm_');
    addTearDown(() => empty.deleteSync(recursive: true));
    final result = Process.runSync(
        dart, ['run', 'tool/scan_legacy_identity.dart', '--root', empty.path],
        workingDirectory: Directory.current.path);
    final output = '${result.stdout}\n${result.stderr}';
    expect(output, isNot(contains('Error: Method not found')),
        reason: 'scan_legacy_identity pulled in a Flutter-only library:\n'
            '${_firstErrorLines(output)}');
    expect(output, isNot(contains('is not available on this platform')),
        reason: 'scan_legacy_identity reached into dart:ui:\n'
            '${_firstErrorLines(output)}');
    expect(result.exitCode, 0,
        reason: 'an empty tree has no findings:\n${_firstErrorLines(output)}');
  });
}

/// The Dart VM that ships with the Flutter SDK running this test, or the one on
/// `PATH`. Never silently absent: a missing Dart would make this test
/// meaningless, so it fails instead.
String _dartExecutable() {
  final exe = Platform.resolvedExecutable;
  final marker = '${Platform.pathSeparator}cache${Platform.pathSeparator}';
  final at = exe.indexOf(marker);
  if (at != -1) {
    final candidate = '${exe.substring(0, at)}/cache/dart-sdk/bin/dart'
        .replaceAll('/', Platform.pathSeparator);
    if (File(candidate).existsSync()) return candidate;
  }
  if (exe.endsWith('dart') || exe.endsWith('dart.exe')) return exe;
  final which = Process.runSync('which', ['dart']);
  final path = (which.stdout as String).trim();
  if (which.exitCode == 0 && path.isNotEmpty) return path;
  fail('no Dart VM found next to ${Platform.resolvedExecutable} or on PATH; '
      'this test cannot prove the tools run outside flutter test');
}

String _firstErrorLines(String output) => output
    .split('\n')
    .where((l) => l.contains('Error') || l.contains('package:flutter/'))
    .take(4)
    .join('\n');
