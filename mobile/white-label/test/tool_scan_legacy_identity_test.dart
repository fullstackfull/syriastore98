import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// `tool/scan_legacy_identity.dart` is the CI step that keeps a former
/// merchant's identifiers out of the tree and out of every export. These tests
/// run the real command on small fictional trees.
void main() {
  late Directory tmp;
  late String script;
  late File denylist;

  setUp(() {
    tmp = Directory.systemTemp.createTempSync('scan_cli');
    script =
        '${Directory.current.absolute.path}/tool/scan_legacy_identity.dart';
    denylist = File('${tmp.path}/deny.json')
      ..writeAsStringSync(jsonEncode(LegacyIdentityDenylist([
        DenylistEntry.fromPlain('old_word', 'brand_name', 'hard', 'oldshop'),
        DenylistEntry.fromPlain(
            'old_pkg_dir', 'package_path', 'hard', 'com/oldshop/app'),
        DenylistEntry.fromPlain(
            'old_vendor', 'template_vendor', 'soft', 'oldvendor'),
      ]).toJson()));
  });
  tearDown(() => tmp.deleteSync(recursive: true));

  void put(String rel, String text) => File('${tmp.path}/tree/$rel')
    ..createSync(recursive: true)
    ..writeAsStringSync(text);

  Future<ProcessResult> scan(List<String> args, {String? cwd}) =>
      Process.run('dart', ['run', script, ...args], workingDirectory: cwd);

  List<String> base() =>
      ['--root', '${tmp.path}/tree', '--denylist', denylist.path];

  test('a clean tree passes', () async {
    put('lib/main.dart', 'void main() {}');
    final r = await scan(base());
    expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
    expect(r.stdout, contains('0 hard finding(s)'));
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('a hit in the text is reported by file, line and id, never the value',
      () async {
    put('lib/a.dart', 'void main() {}\n// built for oldshop customers\n');
    final r = await scan(base());
    expect(r.exitCode, 1);
    expect(r.stdout, contains('lib/a.dart:2: old_word'));
    expect('${r.stdout}${r.stderr}', isNot(contains('oldshop customers')));
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('a hit in a file NAME, including a package-directory entry', () async {
    put('android/kotlin/com/oldshop/app/Main.kt', 'class A');
    final r = await scan(base());
    expect(r.exitCode, 1);
    expect(r.stdout, contains('old_pkg_dir'));
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('a soft finding alone does not fail, and is listed with --soft',
      () async {
    put('lib/a.dart', '// oldvendor\n');
    final quiet = await scan(base());
    expect(quiet.exitCode, 0);
    expect(quiet.stdout, isNot(contains('old_vendor')));
    final loud = await scan([...base(), '--soft']);
    expect(loud.exitCode, 0);
    expect(loud.stdout, contains('old_vendor'));
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('--exclude skips a path prefix', () async {
    put('docs/a.md', 'oldshop');
    put('lib/b.dart', 'ok');
    expect((await scan(base())).exitCode, 1);
    expect((await scan([...base(), '--exclude', 'docs/'])).exitCode, 0);
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('a relative root, with or without a trailing slash', () async {
    put('lib/a.dart', '// oldshop\n');
    for (final root in ['tree', 'tree/', './tree/']) {
      final r = await scan(['--root', root, '--denylist', denylist.path],
          cwd: tmp.path);
      expect(r.exitCode, 1, reason: '$root: ${r.stdout}${r.stderr}');
      expect(r.stdout, contains('lib/a.dart:1: old_word'), reason: root);
    }
  }, timeout: const Timeout(Duration(minutes: 3)));

  // CI and every default local run take this branch: only TRACKED files are
  // scanned, so machine output that git ignores (build/, .dart_tool,
  // ios/Flutter/Generated.xcconfig) never reaches the scan.
  group('in a git work tree', () {
    final gitAvailable = _gitWorks();
    final skip = gitAvailable ? null : 'git is not available';

    ProcessResult git(String dir, List<String> args) => Process.runSync('git', [
          '-C',
          dir,
          '-c',
          'user.name=scan test',
          '-c',
          'user.email=scan@test.invalid',
          '-c',
          'commit.gpgsign=false',
          ...args,
        ]);

    String initRepo() {
      final dir = '${tmp.path}/tree';
      Directory(dir).createSync(recursive: true);
      expect(git(dir, ['init', '-q']).exitCode, 0);
      return dir;
    }

    test('an untracked file is not scanned until it is added', () async {
      final dir = initRepo();
      put('lib/ok.dart', 'void main() {}');
      put('build/generated.txt', 'oldshop');
      git(dir, ['add', 'lib/ok.dart']);
      final before = await scan(base());
      expect(before.exitCode, 0, reason: '${before.stdout}${before.stderr}');
      expect(before.stdout, contains('scanned 1 file(s)'));

      git(dir, ['add', '-f', 'build/generated.txt']);
      final after = await scan(base());
      expect(after.exitCode, 1, reason: '${after.stdout}${after.stderr}');
      expect(after.stdout, contains('build/generated.txt:1: old_word'));
    }, skip: skip, timeout: const Timeout(Duration(minutes: 3)));

    test('git-ignored machine output stays out of the scan', () async {
      final dir = initRepo();
      put('.gitignore', 'build/\n');
      put('lib/ok.dart', 'void main() {}');
      put('build/generated.txt', 'oldshop');
      git(dir, ['add', '-A']);
      final r = await scan(base());
      expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
      expect(r.stdout, contains('scanned 2 file(s)'));
    }, skip: skip, timeout: const Timeout(Duration(minutes: 3)));

    test('the .git directory itself is never walked', () async {
      final dir = initRepo();
      put('lib/ok.dart', 'void main() {}');
      git(dir, ['add', 'lib/ok.dart']);
      // A hook sample or config may legitimately contain anything.
      File('$dir/.git/info/exclude').writeAsStringSync('oldshop\n');
      final r = await scan(base());
      expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
      expect(r.stdout, contains('scanned 1 file(s)'));
    }, skip: skip, timeout: const Timeout(Duration(minutes: 3)));

    test('a tracked file deleted from the disk is skipped', () async {
      final dir = initRepo();
      put('lib/ok.dart', 'void main() {}');
      put('lib/gone.dart', '// oldshop\n');
      git(dir, ['add', '-A']);
      File('$dir/lib/gone.dart').deleteSync();
      final r = await scan(base());
      expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
    }, skip: skip, timeout: const Timeout(Duration(minutes: 3)));

    test('a linked work tree (.git is a file) is scanned the same way',
        () async {
      final dir = initRepo();
      put('lib/ok.dart', 'void main() {}');
      git(dir, ['add', '-A']);
      expect(git(dir, ['commit', '-q', '-m', 'x']).exitCode, 0);
      final linked = '${tmp.path}/linked';
      final add = git(dir, ['worktree', 'add', '-q', '-b', 'other', linked]);
      expect(add.exitCode, 0, reason: '${add.stderr}');
      expect(File('$linked/.git').existsSync(), isTrue,
          reason: 'a linked work tree has a .git FILE');
      // tracked in the linked tree only
      File('$linked/lib/b.dart').writeAsStringSync('// oldshop\n');
      git(linked, ['add', 'lib/b.dart']);
      File('$linked/untracked.txt').writeAsStringSync('oldshop');

      final r = await scan(['--root', linked, '--denylist', denylist.path]);
      expect(r.exitCode, 1, reason: '${r.stdout}${r.stderr}');
      expect(r.stdout, contains('lib/b.dart:1: old_word'));
      expect(r.stdout, isNot(contains('untracked.txt')));
      expect(r.stdout, contains('scanned 2 file(s)'));
    }, skip: skip, timeout: const Timeout(Duration(minutes: 3)));
  });

  test('a missing or malformed denylist and a missing root are usage errors',
      () async {
    put('lib/a.dart', 'ok');
    expect(
        (await scan([
          '--root',
          '${tmp.path}/tree',
          '--denylist',
          '${tmp.path}/none.json'
        ]))
            .exitCode,
        2);
    final bad = File('${tmp.path}/bad.json')..writeAsStringSync('[1]');
    expect(
        (await scan(['--root', '${tmp.path}/tree', '--denylist', bad.path]))
            .exitCode,
        2);
    expect(
        (await scan(
                ['--root', '${tmp.path}/nowhere', '--denylist', denylist.path]))
            .exitCode,
        2);
    expect((await scan(['--bogus'])).exitCode, 2);
  }, timeout: const Timeout(Duration(minutes: 3)));
}

bool _gitWorks() {
  try {
    return Process.runSync('git', ['--version']).exitCode == 0;
  } on ProcessException {
    return false;
  }
}
