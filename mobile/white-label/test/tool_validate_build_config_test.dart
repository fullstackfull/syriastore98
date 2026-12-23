import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// The command-line gate a merchant pipeline runs before `flutter build`. These
/// tests run the real tool in a child process, from a directory that is not
/// the repository, because the APP_VERSION comparison used to depend on the
/// working directory and was silently skipped elsewhere.
void main() {
  final root = Directory.current.absolute.path;
  late Directory scratch;

  setUp(() => scratch = Directory.systemTemp.createTempSync('validate_tool_'));
  tearDown(() => scratch.deleteSync(recursive: true));

  Future<ProcessResult> runTool(List<String> args) => Process.run(
        'dart',
        ['run', '$root/tool/validate_build_config.dart', ...args],
        workingDirectory: scratch.path,
      );

  String definesFile(String appVersion) {
    final defines = jsonDecode(
            File('$root/white_label/release.example.json').readAsStringSync())
        as Map<String, Object?>;
    defines['APP_VERSION'] = appVersion;
    final f = File('${scratch.path}/defines.json')
      ..writeAsStringSync(jsonEncode(defines));
    return f.path;
  }

  final pubspecVersion = RegExp(r'^version:\s*(\d+\.\d+\.\d+)', multiLine: true)
      .firstMatch(File('pubspec.yaml').readAsStringSync())!
      .group(1)!;

  test('from another directory the repository pubspec still decides', () async {
    final bad = await runTool(['--release', definesFile('9.9.9')]);
    expect(bad.exitCode, 1, reason: '${bad.stdout}\n${bad.stderr}');
    expect(bad.stdout, contains('app_version_pubspec_mismatch'));

    final good = await runTool(['--release', definesFile(pubspecVersion)]);
    expect(good.exitCode, 0, reason: '${good.stdout}\n${good.stderr}');
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('a quoted pubspec version is read; one that cannot be read fails closed',
      () async {
    final quoted = File('${scratch.path}/pubspec_quoted.yaml')
      ..writeAsStringSync('name: x\nversion: "2.1.0+1"\n');
    final mismatch = await runTool(
        ['--release', '--pubspec', quoted.path, definesFile('9.9.9')]);
    expect(mismatch.exitCode, 1);
    expect(mismatch.stdout, contains('app_version_pubspec_mismatch'));

    final none = File('${scratch.path}/pubspec_none.yaml')
      ..writeAsStringSync('name: x\n');
    final unreadable = await runTool(
        ['--release', '--pubspec', none.path, definesFile('9.9.9')]);
    expect(unreadable.exitCode, 1);
    expect(unreadable.stdout, contains('pubspec_version_unreadable'));
  }, timeout: const Timeout(Duration(minutes: 3)));

  group('the hashed former-merchant denylist (D-023)', () {
    File denylist(String plain) => File('${scratch.path}/deny.json')
      ..writeAsStringSync(jsonEncode(LegacyIdentityDenylist([
        DenylistEntry.fromPlain('old_host', 'api_host', 'hard', plain),
      ]).toJson()));

    test('a hit in a define fails the gate and never echoes the value',
        () async {
      final r = await runTool([
        '--release',
        '--denylist',
        denylist('shop.acme-store.test').path,
        definesFile(pubspecVersion),
      ]);
      expect(r.exitCode, 1, reason: '${r.stdout}\n${r.stderr}');
      expect(r.stdout, contains('legacy_identity_present'));
      expect(r.stdout, contains('old_host'));
      expect(r.stdout, isNot(contains('acme-store')));
    }, timeout: const Timeout(Duration(minutes: 3)));

    test('no hit passes', () async {
      final r = await runTool([
        '--release',
        '--denylist',
        denylist('nobody.example').path,
        definesFile(pubspecVersion),
      ]);
      expect(r.exitCode, 0, reason: '${r.stdout}\n${r.stderr}');
    }, timeout: const Timeout(Duration(minutes: 3)));

    test('an unreadable or malformed denylist is a usage error', () async {
      final missing = await runTool([
        '--release',
        '--denylist',
        '${scratch.path}/none.json',
        definesFile(pubspecVersion),
      ]);
      expect(missing.exitCode, 2);
      final bad = File('${scratch.path}/bad.json')..writeAsStringSync('[1]');
      final malformed = await runTool(
          ['--release', '--denylist', bad.path, definesFile(pubspecVersion)]);
      expect(malformed.exitCode, 2);
    }, timeout: const Timeout(Duration(minutes: 3)));

    test("the template's own denylist is used by default", () async {
      // release.example.json passes with it, and the run says nothing is skipped.
      final r = await runTool(['--release', definesFile(pubspecVersion)]);
      expect(r.exitCode, 0, reason: '${r.stdout}\n${r.stderr}');
      expect(r.stdout, isNot(contains('legacy_identity_check_skipped')));
    }, timeout: const Timeout(Duration(minutes: 3)));
  });
}
