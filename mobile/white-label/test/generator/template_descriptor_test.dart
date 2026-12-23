import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';

import '../../tool/merchant_generator/template_descriptor.dart';
import 'special_files.dart';

Map<String, Object?> _doc({
  Object? include = const ['lib/'],
  Object? exclude = const <String>[],
  Object? neverExport = const <String>[],
  Object? generatorOwned = const <String>[],
  Object? markers = const <Object>[],
  Object? version = '1.2.3',
  Object? schema = 1,
  Object? preserveLineEndings,
}) =>
    {
      if (preserveLineEndings != null)
        'preserve_line_endings': preserveLineEndings,
      'schema': schema,
      'template_id': 't',
      'template_version': version,
      'include': include,
      'exclude': exclude,
      'never_export': neverExport,
      'generator_owned': generatorOwned,
      'markers': markers,
    };

TemplateDescriptor _real() =>
    loadTemplateDescriptor(File('tool/merchant_generator/template.json'));

/// Git AND a work tree: a source archive (a GitHub ZIP, a docker context) has
/// the binary but no index, so `ls-files` gives nothing and the tests that read
/// the index must skip instead of failing (second review 37).
bool _git() {
  try {
    if (Process.runSync('git', ['--version']).exitCode != 0) return false;
    final tree = Process.runSync('git', ['rev-parse', '--is-inside-work-tree'],
        stdoutEncoding: utf8);
    return tree.exitCode == 0 && (tree.stdout as String).trim() == 'true';
  } on ProcessException {
    return false;
  }
}

void main() {
  group('parsing', () {
    test('a well-formed descriptor round-trips its fields', () {
      final d = TemplateDescriptor.fromJson(_doc(markers: [
        {'file': 'a.xml', 'name': 'perms'},
        {'file': 'b.kts', 'name': 'cfg', 'style': 'gradle'},
      ]));
      expect(d.templateId, 't');
      expect(d.templateVersion, '1.2.3');
      expect(d.include, ['lib/']);
      expect(d.markers.map((m) => m.name), ['perms', 'cfg']);
    });

    for (final entry in <String, Map<String, Object?>>{
      'unknown schema': _doc(schema: 2),
      'version not x.y.z': _doc(version: '1.2'),
      'include not a list': _doc(include: 'lib/'),
      'include with a non-string': _doc(include: ['lib/', 3]),
      'marker without a name': _doc(markers: [
        {'file': 'a.xml'}
      ]),
    }.entries) {
      test('rejects ${entry.key}', () {
        expect(() => TemplateDescriptor.fromJson(entry.value),
            throwsFormatException);
      });
    }

    test('preserve_line_endings is an optional list of path prefixes', () {
      expect(TemplateDescriptor.fromJson(_doc()).preserveLineEndings, isEmpty);
      expect(
          TemplateDescriptor.fromJson(
                  _doc(preserveLineEndings: ['assets/licenses/', 'a/b.txt']))
              .preserveLineEndings,
          ['assets/licenses/', 'a/b.txt']);
      expect(
          () => TemplateDescriptor.fromJson(
              _doc(preserveLineEndings: 'assets/licenses/')),
          throwsFormatException);
      expect(() => TemplateDescriptor.fromJson(_doc(preserveLineEndings: [1])),
          throwsFormatException);
    });

    test('rejects a document that is not an object', () {
      expect(() => TemplateDescriptor.fromJson([]), throwsFormatException);
    });

    test('marker delimiters per style', () {
      const xml = TemplateMarker('a.xml', 'perms');
      expect(xml.begin, '<!-- >>> merchant:perms -->');
      expect(xml.end, '<!-- <<< merchant:perms -->');
      const gradle = TemplateMarker('b.kts', 'cfg', style: 'gradle');
      expect(gradle.begin, '// >>> merchant:cfg');
      expect(gradle.end, '// <<< merchant:cfg');
    });
  });

  group('patterns', () {
    TemplateDescriptor d({
      List<String> include = const [],
      List<String> exclude = const [],
      List<String> never = const [],
    }) =>
        TemplateDescriptor.fromJson(
            _doc(include: include, exclude: exclude, neverExport: never));

    test('a directory prefix matches below it and not a sibling', () {
      final t = d(include: ['android/']);
      expect(t.isExported('android/app/a.txt'), isTrue);
      expect(t.isExported('android2/a.txt'), isFalse);
      expect(t.isExported('sub/android/a.txt'), isFalse);
      expect(t.isExported('android'), isFalse);
    });

    test('an exact path matches only itself', () {
      final t = d(include: ['pubspec.yaml']);
      expect(t.isExported('pubspec.yaml'), isTrue);
      expect(t.isExported('sub/pubspec.yaml'), isFalse);
      expect(t.isExported('pubspec.yaml.bak'), isFalse);
    });

    test('**/name matches that file in any directory, not a longer name', () {
      final t = d(include: ['x/'], never: ['**/key.properties']);
      expect(t.isExported('x/key.properties'), isFalse);
      expect(t.isExported('x/a/b/key.properties'), isFalse);
      expect(t.isExported('x/key.properties.example'), isTrue);
      expect(t.isExported('x/key.propertiesx'), isTrue);
      expect(t.isExported('x/mykey.txt'), isTrue);
    });

    test('*.ext and **/*.ext match by suffix anywhere', () {
      final t = d(include: ['x/', 'root.dat'], never: ['**/*.jks', '*.dat']);
      expect(t.isExported('x/a.jks'), isFalse);
      expect(t.isExported('x/deep/er/a.jks'), isFalse);
      expect(t.isExported('x/a.jksx'), isTrue);
      expect(t.isExported('x/jks'), isTrue);
      // Without a leading **/ a pattern is anchored at the root.
      expect(t.isExported('root.dat'), isFalse);
      expect(t.isExported('x/a.dat'), isTrue);
    });

    test('* stays inside one path segment, a wildcard in the middle works', () {
      final t = d(include: ['x/'], never: ['**/service-account*.json']);
      expect(t.isExported('x/service-account-prod.json'), isFalse);
      expect(t.isExported('x/y/service-account.json'), isFalse);
      expect(t.isExported('x/service-account/readme.json'), isTrue);
      expect(t.isExported('x/my-service-account.json'), isTrue);
    });

    test('a ** prefix reaches through a directory name with a newline (F40)',
        () {
      // The glob is compiled with dotAll: without it `.*` stops at a line
      // break and a hostile directory name would hide a forbidden file.
      final t =
          d(include: ['android/'], never: ['**/*.apk', '**/key.properties']);
      expect(t.isForbidden('android/a\nb/x.apk'), isTrue);
      expect(t.isExported('android/a\nb/x.apk'), isFalse);
      expect(t.isForbidden('android/a\r\nb/c/key.properties'), isTrue);
      expect(t.isExported('android/a\nb/x.txt'), isTrue);
    });

    test('regex metacharacters in a pattern are literal', () {
      final t = d(include: ['x/'], never: ['x/a+b(1).txt']);
      expect(t.isExported('x/a+b(1).txt'), isFalse);
      expect(t.isExported('x/aab1.txt'), isTrue);
      expect(t.isExported('x/a+b(1)Xtxt'), isTrue);
    });

    test('never_export ignores case, exclude and include do not', () {
      final t = d(
          include: ['x/', 'Y/'],
          exclude: ['x/Skip.txt'],
          never: ['x/Secrets/']);
      expect(t.isExported('x/secrets/a.txt'), isFalse);
      expect(t.isExported('x/SECRETS/a.txt'), isFalse);
      expect(t.isExported('x/skip.txt'), isTrue);
      expect(t.isExported('x/Skip.txt'), isFalse);
      expect(t.isExported('y/a.txt'), isFalse);
      expect(t.isExported('Y/a.txt'), isTrue);
    });

    test('exclude removes from include, never_export removes from both', () {
      final t = d(
          include: ['lib/'],
          exclude: ['lib/skip.dart'],
          never: ['lib/secret/']);
      expect(t.isExported('lib/keep.dart'), isTrue);
      expect(t.isExported('lib/skip.dart'), isFalse);
      expect(t.isExported('lib/secret/k.dart'), isFalse);
      expect(t.isForbidden('lib/skip.dart'), isFalse);
      expect(t.isForbidden('lib/secret/k.dart'), isTrue);
    });

    test('nothing is exported unless included', () {
      expect(d().isExported('lib/a.dart'), isFalse);
    });
  });

  group('the real template descriptor', () {
    final d = _real();

    test('exports the application and what a merchant needs to build it', () {
      for (final p in [
        'lib/main.dart',
        'pubspec.yaml',
        'pubspec.lock',
        'analysis_options.yaml',
        'android/app/build.gradle.kts',
        'android/key.properties.example',
        'ios/Runner/Info.plist',
        'assets/images/placeholder.png',
        'tool/validate_build_config.dart',
        'docs/legal/THIRD-PARTY-LICENSES.md',
        '.gitignore',
      ]) {
        expect(d.isExported(p), isTrue, reason: '$p should be exported');
      }
    });

    test('keeps the repository, its evidence and its tests out', () {
      for (final p in [
        'test/core/config/app_build_config_test.dart',
        'docs/project/DECISIONS.md',
        'docs/discovery/06-SECURITY-AUDIT.md',
        'docs/architecture/TEMPLATE-CONTRACT.md',
        '.claude/rules/security.md',
        '.github/workflows/flutter-ci.yml',
        'white_label/dev.json',
        'README.md',
        'CLAUDE.md',
        'firebase.json',
        'tool/scan_secrets.sh',
        'tool/merchant_generator/manifest.dart',
        'tool/merchant_generator/legacy_identity_denylist.json',
        'assets/config/merchant.json',
      ]) {
        expect(d.isExported(p), isFalse, reason: '$p must not be exported');
      }
    });

    test(
        'key material, environment files and the template\'s Firebase client '
        'files are forbidden outright', () {
      for (final p in [
        'android/app/upload.jks',
        'android/app/release.keystore',
        'android/key.properties',
        'android/local.properties',
        'ios/Runner/dist.p12',
        'ios/AuthKey_ABC.p8',
        'ios/dist.mobileprovision',
        'secrets/.env',
        'prod.env',
        'tool/service-account-prod.json',
        'x/app-firebase-adminsdk-abcde.json',
        'android/app/google-services.json',
        'ios/Runner/GoogleService-Info.plist',
        'ios/GoogleService-Info.plist',
        'ios/Flutter/Generated.xcconfig',
        'tool/merchant_generator/legacy_identity_denylist.json',
      ]) {
        expect(d.isForbidden(p), isTrue, reason: '$p must be forbidden');
        expect(d.isExported(p), isFalse);
      }
    });

    test('keeps the upstream licence texts as committed, nothing else', () {
      expect(d.preserveLineEndings, ['assets/licenses/']);
      expect(d.isExported('assets/licenses/tajawal-OFL.txt'), isTrue);
    });

    test('the generator-owned files are not template files', () {
      for (final p in d.generatorOwned) {
        expect(d.isExported(p), isFalse,
            reason: '$p is written by the generator, never copied from the '
                'template');
      }
    });

    test('every tracked top-level entry has an explicit export decision', () {
      if (!_git()) {
        markTestSkipped('git is not available');
        return;
      }
      final r =
          Process.runSync('git', ['ls-files', '-z'], stdoutEncoding: utf8);
      final tracked = (r.stdout as String)
          .split('\u0000')
          .where((p) => p.isNotEmpty)
          .toList();
      expect(tracked, isNotEmpty);
      // A new top-level directory or file must be classified on purpose, here
      // and in template.json, never exported or dropped by accident.
      const exportedRoots = {
        'lib',
        'assets',
        'android',
        'ios',
        'pubspec.yaml',
        'pubspec.lock',
        'analysis_options.yaml',
        '.gitignore',
        '.gitattributes',
        '.metadata',
      };
      const partlyExported = {'tool', 'docs'};
      const notExported = {
        '.claude',
        '.github',
        'test',
        'test_e2e',
        'white_label',
        '.gitleaks.toml',
        '.gitleaks-baseline.json',
        '.mcp.json',
        'AGENTS.md',
        'ANIMATION_SYSTEM_GUIDE.md',
        'CLAUDE.md',
        'README.md',
        'devtools_options.yaml',
        'firebase.json',
        'flutter_launcher_icons.yaml',
        'skills-lock.json',
        // Which template this is, for the platform; the buyer's tree records its own.
        'template-identity.json',
      };
      final unknown = <String>{};
      for (final p in tracked) {
        final root = p.split('/').first;
        if (!exportedRoots.contains(root) &&
            !partlyExported.contains(root) &&
            !notExported.contains(root)) {
          unknown.add(root);
        }
        if (notExported.contains(root)) {
          expect(d.isExported(p), isFalse, reason: p);
        }
        if (partlyExported.contains(root) && d.isExported(p)) {
          expect([
            'tool/validate_build_config.dart',
            'docs/legal/THIRD-PARTY-LICENSES.md',
            'docs/legal/ASSET-PROVENANCE.md',
          ], contains(p));
        }
      }
      expect(unknown, isEmpty,
          reason: 'classify new top-level entries in template.json and here');
    });

    test(
        'no tracked path of the real repository is both exported and '
        'forbidden', () {
      if (!_git()) {
        markTestSkipped('git is not available');
        return;
      }
      final tree = loadTemplateTree(Directory.current, d);
      expect(tree.paths.where(d.isForbidden), isEmpty);
      expect(tree.has('lib/main.dart'), isTrue);
      expect(tree.has('pubspec.yaml'), isTrue);
    });
  });

  group('loading', () {
    late Directory tmp;
    setUp(() => tmp = Directory.systemTemp.createTempSync('template_load'));
    tearDown(() => tmp.deleteSync(recursive: true));

    void put(String rel, [String text = 'x']) {
      File('${tmp.path}/$rel')
        ..createSync(recursive: true)
        ..writeAsStringSync(text);
    }

    final d = TemplateDescriptor.fromJson(_doc(
      include: ['lib/', 'pubspec.yaml'],
      neverExport: ['**/*.jks'],
    ));

    test('without git every file below the root is a candidate', () {
      put('lib/a.dart');
      put('lib/n/b.dart');
      put('pubspec.yaml');
      put('README.md');
      put('lib/key.jks');
      final tree = loadTemplateTree(tmp, d);
      expect(
          tree.paths.toList(), ['lib/a.dart', 'lib/n/b.dart', 'pubspec.yaml']);
    });

    test('in a git work tree only tracked files are candidates', () {
      if (!_git()) {
        markTestSkipped('git is not available');
        return;
      }
      put('lib/tracked.dart');
      put('lib/untracked.dart');
      put('pubspec.yaml');
      Process.runSync('git', ['init', '-q'], workingDirectory: tmp.path);
      Process.runSync('git', ['add', 'lib/tracked.dart', 'pubspec.yaml'],
          workingDirectory: tmp.path);
      final tree = loadTemplateTree(tmp, d);
      expect(tree.paths.toList(), ['lib/tracked.dart', 'pubspec.yaml']);
    });

    test('a tracked symbolic link is refused by name, never followed', () {
      if (!_git() || Platform.isWindows) {
        markTestSkipped('git or symbolic links are not available');
        return;
      }
      File('${tmp.path}/outside.txt').writeAsStringSync('outside the template');
      Directory('${tmp.path}/repo/lib').createSync(recursive: true);
      Link('${tmp.path}/repo/lib/linked.dart').createSync('../../outside.txt');
      File('${tmp.path}/repo/lib/real.dart').writeAsStringSync('real');
      final repo = Directory('${tmp.path}/repo');
      Process.runSync('git', ['init', '-q'], workingDirectory: repo.path);
      Process.runSync('git', ['add', '.'], workingDirectory: repo.path);
      expect(
          () => loadTemplateTree(repo, d),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains('lib/linked.dart'))
              .having((e) => e.message, 'message',
                  isNot(contains('outside.txt')))));
    });

    test('git\'s record decides: a link replaced by a file is still refused',
        () {
      if (!_git() || Platform.isWindows) {
        markTestSkipped('git or symbolic links are not available');
        return;
      }
      final repo = Directory('${tmp.path}/repo')..createSync();
      Directory('${repo.path}/lib').createSync();
      Link('${repo.path}/lib/linked.dart').createSync('../../outside.txt');
      Process.runSync('git', ['init', '-q'], workingDirectory: repo.path);
      Process.runSync('git', ['add', '.'], workingDirectory: repo.path);
      Link('${repo.path}/lib/linked.dart').deleteSync();
      File('${repo.path}/lib/linked.dart')
          .writeAsStringSync('now a regular file');
      expect(() => loadTemplateTree(repo, d), throwsStateError);
    });

    test('a tracked submodule entry is refused', () {
      if (!_git()) {
        markTestSkipped('git is not available');
        return;
      }
      final repo = Directory('${tmp.path}/repo')..createSync();
      Process.runSync('git', ['init', '-q'], workingDirectory: repo.path);
      Process.runSync(
          'git',
          [
            'update-index',
            '--add',
            '--cacheinfo',
            '160000,${'a' * 40},lib/sub'
          ],
          workingDirectory: repo.path);
      expect(() => loadTemplateTree(repo, d), throwsStateError);
    });

    test('a tracked link outside the exported set is not a problem', () {
      if (!_git() || Platform.isWindows) {
        markTestSkipped('git or symbolic links are not available');
        return;
      }
      File('${tmp.path}/repo/lib/real.dart')
        ..createSync(recursive: true)
        ..writeAsStringSync('real');
      Link('${tmp.path}/repo/docs_link').createSync('lib/real.dart');
      final repo = Directory('${tmp.path}/repo');
      Process.runSync('git', ['init', '-q'], workingDirectory: repo.path);
      Process.runSync('git', ['add', '.'], workingDirectory: repo.path);
      expect(loadTemplateTree(repo, d).paths.toList(), ['lib/real.dart']);
    });

    test('the tree hash follows git\'s recorded mode, not the permission bits',
        () {
      if (!_git() || Platform.isWindows) {
        markTestSkipped('git or POSIX permissions are not available');
        return;
      }
      put('lib/a.dart');
      put('lib/run.sh');
      Process.runSync('git', ['init', '-q'], workingDirectory: tmp.path);
      Process.runSync('git', ['config', 'core.fileMode', 'false'],
          workingDirectory: tmp.path);
      Process.runSync('git', ['add', '.'], workingDirectory: tmp.path);
      Process.runSync('git', ['update-index', '--chmod=+x', 'lib/run.sh'],
          workingDirectory: tmp.path);
      final all = TemplateDescriptor.fromJson(_doc(include: ['lib/']));
      final before = loadTemplateTree(tmp, all);
      expect(before.file('lib/run.sh')!.executable, isTrue);
      expect(before.file('lib/a.dart')!.executable, isFalse);
      // Permission bits of the checkout change; git's record does not.
      Process.runSync('chmod', ['755', '${tmp.path}/lib/a.dart']);
      Process.runSync('chmod', ['644', '${tmp.path}/lib/run.sh']);
      final after = loadTemplateTree(tmp, all);
      expect(after.contentHash(), before.contentHash());
    });

    test('without git nothing is executable, whatever the permission bits', () {
      if (Platform.isWindows) {
        return;
      }
      put('lib/a.dart');
      Process.runSync('chmod', ['755', '${tmp.path}/lib/a.dart']);
      final t = loadTemplateTree(tmp, d);
      expect(t.file('lib/a.dart')!.executable, isFalse);
    });

    test('a CRLF checkout gives the same tree as an LF one', () {
      put('lib/a.dart', 'one\ntwo\n');
      put('pubspec.yaml', 'name: x\n');
      final lf = loadTemplateTree(tmp, d).contentHash();
      put('lib/a.dart', 'one\r\ntwo\r\n');
      put('pubspec.yaml', 'name: x\r\n');
      final crlf = loadTemplateTree(tmp, d);
      expect(crlf.contentHash(), lf);
      expect(crlf.text('lib/a.dart'), 'one\ntwo\n');
    });

    test('a named pipe where the export would carry a file is refused',
        () async {
      put('lib/a.dart');
      final fifo = await Fifo.create('${tmp.path}/lib/zz_pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      addTearDown(fifo.dispose);
      expect(
          () => loadTemplateTree(tmp, d),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains('lib/zz_pipe'))));
      expect(await fifo.wasOpened(), isFalse);
    });

    test('a named pipe among machine output the export skips is not a problem',
        () async {
      final real = _real();
      put('lib/a.dart');
      put('android/app/src/main/AndroidManifest.xml');
      Directory('${tmp.path}/android/app/build').createSync(recursive: true);
      final fifo = await Fifo.create('${tmp.path}/android/app/build/pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      addTearDown(fifo.dispose);
      expect(loadTemplateTree(tmp, real).paths.toList(),
          ['android/app/src/main/AndroidManifest.xml', 'lib/a.dart']);
      expect(await fifo.wasOpened(), isFalse);
    });

    test('a path under preserve_line_endings keeps its bytes', () {
      final keep = TemplateDescriptor.fromJson(_doc(
          include: ['assets/'], preserveLineEndings: ['assets/licenses/']));
      put('assets/licenses/x-OFL.txt', 'a\r\nb\r\n');
      put('assets/notes.txt', 'a\r\nb\r\n');
      final t = loadTemplateTree(tmp, keep);
      expect(t.text('assets/licenses/x-OFL.txt'), 'a\r\nb\r\n');
      expect(t.text('assets/notes.txt'), 'a\nb\n');
    });

    test('there is no extension list: any text file is normalised (F8)', () {
      final any = TemplateDescriptor.fromJson(_doc(include: ['assets/']));
      put('assets/licenses/x-OFL.txt', 'a\r\nb\r\n');
      put('assets/launch/mark.svg', '<svg>\r\n</svg>\r\n');
      put('assets/Podfile', 'x\r\n');
      final t = loadTemplateTree(tmp, any);
      expect(t.text('assets/licenses/x-OFL.txt'), 'a\nb\n');
      expect(t.text('assets/launch/mark.svg'), '<svg>\n</svg>\n');
      expect(t.text('assets/Podfile'), 'x\n');
    });

    test('a binary file is read byte for byte', () {
      final any = TemplateDescriptor.fromJson(_doc(include: ['assets/']));
      final png = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0, 0];
      File('${tmp.path}/assets/a.png')
        ..createSync(recursive: true)
        ..writeAsBytesSync(png);
      expect(loadTemplateTree(tmp, any).bytes('assets/a.png'), png);
    });

    test('a CRLF checkout of the REAL template gives the LF checkout\'s tree',
        () {
      final real = _real();
      final reference = loadTemplateTree(Directory.current, real);
      final lf = Directory('${tmp.path}/lf')..createSync();
      final crlf = Directory('${tmp.path}/crlf')..createSync();
      var converted = 0;
      for (final rel in reference.paths) {
        // The LF checkout is the template exactly as it is stored; the CRLF
        // one is what a Windows checkout without .gitattributes would write:
        // every NUL-free UTF-8 file with CRLF, but the preserved texts.
        final bytes = File(rel).readAsBytesSync();
        File('${lf.path}/$rel')
          ..createSync(recursive: true)
          ..writeAsBytesSync(bytes);
        var out = bytes;
        if (!real.preserveLineEndings.any(rel.startsWith) &&
            !bytes.contains(0) &&
            _validUtf8(bytes)) {
          out = utf8.encode(utf8.decode(bytes).replaceAll('\n', '\r\n'));
          if (out.length != bytes.length) converted++;
        }
        File('${crlf.path}/$rel')
          ..createSync(recursive: true)
          ..writeAsBytesSync(out);
      }
      expect(converted, greaterThan(500),
          reason: 'the CRLF copy must really differ from the LF copy');
      final fromLf = loadTemplateTree(lf, real);
      final fromCrlf = loadTemplateTree(crlf, real);
      expect(fromCrlf.paths.toList(), fromLf.paths.toList());
      expect(fromCrlf.contentHash(), fromLf.contentHash());
      // And the LF copy is the very tree the repository gives.
      for (final p in reference.paths) {
        expect(fromLf.hashOf(p), reference.hashOf(p), reason: p);
      }
    });

    test('build output and machine directories are not candidates', () {
      final real = _real();
      put('android/app/src/main/AndroidManifest.xml');
      put('android/app/build/outputs/x.apk');
      put('android/.gradle/caches/x.bin');
      put('ios/Pods/Pods.xcodeproj/project.pbxproj');
      put('ios/Flutter/ephemeral/x.py');
      put('ios/Runner/Info.plist');
      expect(loadTemplateTree(tmp, real).paths.toList(), [
        'android/app/src/main/AndroidManifest.xml',
        'ios/Runner/Info.plist',
      ]);
    });

    group('a work tree that differs from its commit is reported (F48)', () {
      void git(String dir, List<String> args) {
        final r = Process.runSync(
            'git',
            [
              '-c',
              'user.name=Test',
              '-c',
              'user.email=test@example.invalid',
              '-c',
              'commit.gpgsign=false',
              ...args,
            ],
            workingDirectory: dir);
        expect(r.exitCode, 0, reason: '${r.stderr}');
      }

      void commitAll(String dir) {
        git(dir, ['init', '-q']);
        git(dir, ['add', '.']);
        git(dir, ['commit', '-q', '-m', 'seed']);
      }

      final all = TemplateDescriptor.fromJson(
          _doc(include: ['lib/'], exclude: ['**/build/']));

      List<ConfigIssue> load(Directory dir) {
        final issues = <ConfigIssue>[];
        loadTemplateTree(dir, all, issues: issues);
        return issues;
      }

      test('a clean commit reports nothing', () {
        if (!_git()) {
          markTestSkipped('git is not available');
          return;
        }
        put('lib/a.dart');
        put('docs/notes.md');
        commitAll(tmp.path);
        expect(load(tmp), isEmpty);
      });

      test('modified and deleted files warn; an untracked one is refused', () {
        if (!_git()) {
          markTestSkipped('git is not available');
          return;
        }
        put('lib/a.dart', 'one');
        put('lib/gone.dart');
        put('lib/kept.dart');
        put('docs/notes.md');
        commitAll(tmp.path);
        put('lib/a.dart', 'two');
        File('${tmp.path}/lib/gone.dart').deleteSync();
        put('lib/new.dart');
        put('docs/notes.md', 'changed, but not exported');
        put('lib/build/x.bin');

        final issues = load(tmp);
        expect(issues.map((i) => i.code),
            containsAll(<String>['template_dirty', 'template_untracked']));

        // Modified and deleted stay a warning: the export reads the work tree,
        // so a changed file is in it and a deleted one is visibly absent from
        // its own file list.
        final dirty = issues.firstWhere((i) => i.code == 'template_dirty');
        expect(dirty.severity, ConfigSeverity.warning);
        expect(dirty.message, contains('2 file'));
        for (final name in ['lib/a.dart', 'lib/gone.dart']) {
          expect(dirty.message, contains(name));
        }
        expect(dirty.message, isNot(contains('docs/notes.md')));
        expect(dirty.message, isNot(contains('lib/kept.dart')));

        // An UNTRACKED file is different in kind, and it is an error: the
        // export is built from `git ls-files`, so the file is simply missing
        // from it — and the tracked files that reference it then do not
        // compile. That is not a theory: a merchant's release build failed
        // exactly this way in Session 8, on a new widget that had not been
        // committed yet, with only this warning to go on.
        final untracked =
            issues.firstWhere((i) => i.code == 'template_untracked');
        expect(untracked.severity, ConfigSeverity.error);
        expect(untracked.message, contains('lib/new.dart'));
        expect(untracked.message, isNot(contains('lib/a.dart')));

        // What is exported is still the work tree as it is, for what is
        // tracked.
        final tree = loadTemplateTree(tmp, all);
        expect(tree.text('lib/a.dart'), 'two');
        expect(tree.has('lib/gone.dart'), isFalse);
        expect(tree.has('lib/new.dart'), isFalse);
      });

      test('staging the new file is enough to clear the refusal', () {
        if (!_git()) {
          markTestSkipped('git is not available');
          return;
        }
        put('lib/a.dart');
        commitAll(tmp.path);
        put('lib/new.dart', 'fresh');
        expect(load(tmp).map((i) => i.code), contains('template_untracked'));

        // `git add` makes it tracked, so it is in the export and the refusal
        // goes; the file does not have to be committed first.
        git(tmp.path, ['add', 'lib/new.dart']);
        final issues = load(tmp);
        expect(
            issues.map((i) => i.code), isNot(contains('template_untracked')));
        expect(loadTemplateTree(tmp, all).text('lib/new.dart'), 'fresh');
      });

      test('a rename counts both names', () {
        if (!_git()) {
          markTestSkipped('git is not available');
          return;
        }
        put('lib/old_name.dart', 'same content, long enough to be a rename\n');
        put('lib/other.dart');
        commitAll(tmp.path);
        git(tmp.path, ['mv', 'lib/old_name.dart', 'lib/new_name.dart']);
        final message = load(tmp).single.message;
        expect(message, contains('2 file'));
        expect(message, contains('lib/old_name.dart'));
        expect(message, contains('lib/new_name.dart'));
        expect(message, isNot(contains('lib/other.dart')));
      });

      test('the message names at most a handful of files', () {
        if (!_git()) {
          markTestSkipped('git is not available');
          return;
        }
        put('lib/seed.dart');
        commitAll(tmp.path);
        for (var i = 0; i < 12; i++) {
          put('lib/new$i.dart');
        }
        final message = load(tmp).single.message;
        expect(message, contains('12 file'));
        expect(RegExp(r'lib/new\d+\.dart').allMatches(message).length, 5);
        expect(message, contains('...'));
      });

      test('without a git work tree there is nothing to compare', () {
        put('lib/a.dart');
        expect(load(tmp), isEmpty);
      });

      test('the tree hash does not depend on the work tree being clean', () {
        if (!_git()) {
          markTestSkipped('git is not available');
          return;
        }
        put('lib/a.dart');
        commitAll(tmp.path);
        final clean = loadTemplateTree(tmp, all).contentHash();
        put('lib/untracked.dart');
        expect(
            loadTemplateTree(tmp, all, issues: <ConfigIssue>[]).contentHash(),
            clean);
      });
    });

    test('a tracked file removed from the work tree is not exported', () {
      if (!_git()) {
        markTestSkipped('git is not available');
        return;
      }
      put('lib/gone.dart');
      put('lib/here.dart');
      Process.runSync('git', ['init', '-q'], workingDirectory: tmp.path);
      Process.runSync('git', ['add', '.'], workingDirectory: tmp.path);
      File('${tmp.path}/lib/gone.dart').deleteSync();
      expect(loadTemplateTree(tmp, d).paths.toList(), ['lib/here.dart']);
    });
  });
}

bool _validUtf8(List<int> bytes) {
  try {
    utf8.decode(bytes);
    return true;
  } on FormatException {
    return false;
  }
}
