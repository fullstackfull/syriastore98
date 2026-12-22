import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/file_tree.dart';
import 'special_files.dart';

void main() {
  group('paths', () {
    test('iterate sorted whatever the insertion order', () {
      final t = FileTree()
        ..writeText('z/last.txt', 'z')
        ..writeText('a/first.txt', 'a')
        ..writeText('m.txt', 'm');
      expect(t.paths.toList(), ['a/first.txt', 'm.txt', 'z/last.txt']);
    });

    test('unsafe paths are refused', () {
      final t = FileTree();
      for (final bad in [
        '',
        '/abs.txt',
        '../up.txt',
        'a/../b.txt',
        './x.txt',
        'a//b.txt',
        r'a\b.txt',
        'dir/',
      ]) {
        expect(() => t.writeText(bad, 'x'), throwsArgumentError,
            reason: 'path "$bad" must be refused');
      }
      expect(t.length, 0);
    });
  });

  group('text', () {
    test('is stored with LF endings and exactly one trailing newline', () {
      final t = FileTree()
        ..writeText('a.txt', 'one\r\ntwo')
        ..writeText('b.txt', 'one\n');
      expect(t.text('a.txt'), 'one\ntwo\n');
      expect(t.text('b.txt'), 'one\n');
    });

    test('raw bytes are stored untouched', () {
      final bytes = [0, 13, 10, 255];
      final t = FileTree()..write('bin.dat', bytes);
      expect(t.bytes('bin.dat'), bytes);
    });

    test('the input list is copied, later changes to it do not leak in', () {
      final input = <int>[1, 2, 3];
      final t = FileTree()..write('x.bin', input);
      input[0] = 9;
      expect(t.bytes('x.bin'), [1, 2, 3]);
    });
  });

  group('copy', () {
    test('writes and deletes on the copy never reach the original', () {
      final original = FileTree()
        ..writeText('keep.txt', 'k')
        ..writeText('dir/gone.txt', 'g');
      final copy = FileTree.from(original)
        ..writeText('new.txt', 'n')
        ..writeText('keep.txt', 'changed')
        ..delete('dir/gone.txt');
      expect(original.paths.toList(), ['dir/gone.txt', 'keep.txt']);
      expect(original.text('keep.txt'), 'k\n');
      expect(copy.paths.toList(), ['keep.txt', 'new.txt']);
    });
  });

  group('deleteUnder', () {
    test('removes a directory prefix only', () {
      final t = FileTree()
        ..writeText('android/a.txt', 'a')
        ..writeText('android/app/b.txt', 'b')
        ..writeText('android2/c.txt', 'c')
        ..writeText('androidx.txt', 'd');
      expect(t.deleteUnder('android/'), 2);
      expect(t.paths.toList(), ['android2/c.txt', 'androidx.txt']);
    });
  });

  group('contentHash', () {
    FileTree sample() => FileTree()
      ..writeText('a.txt', 'a')
      ..writeText('b/c.txt', 'c');

    test('does not depend on insertion order', () {
      final reversed = FileTree()
        ..writeText('b/c.txt', 'c')
        ..writeText('a.txt', 'a');
      expect(reversed.contentHash(), sample().contentHash());
    });

    test('changes with content, path and executable bit', () {
      final base = sample().contentHash();
      expect((sample()..writeText('a.txt', 'A')).contentHash(), isNot(base));
      expect(
          (sample()
                ..delete('a.txt')
                ..writeText('a2.txt', 'a'))
              .contentHash(),
          isNot(base));
      expect(
          (sample()..writeText('a.txt', 'a', executable: true)).contentHash(),
          isNot(base));
    });

    test('a file moved between two names is not confused with its content', () {
      final one = FileTree()
        ..writeText('x', 'v')
        ..writeText('y', 'w');
      final two = FileTree()
        ..writeText('x', 'w')
        ..writeText('y', 'v');
      expect(one.contentHash(), isNot(two.contentHash()));
    });
  });

  group('disk', () {
    late Directory tmp;
    setUp(() => tmp = Directory.systemTemp.createTempSync('file_tree_test'));
    tearDown(() => tmp.deleteSync(recursive: true));

    test('writeTo then read round-trips the content', () {
      final t = FileTree()
        ..writeText('a/b.txt', 'hello')
        ..write('bin/x.dat', [0, 1, 2, 255]);
      final out = Directory('${tmp.path}/out');
      t.writeTo(out);
      final back = FileTree.read(out, ['a/b.txt', 'bin/x.dat']);
      expect(back.contentHash(), t.contentHash());
      expect(utf8.decode(File('${out.path}/a/b.txt').readAsBytesSync()),
          'hello\n');
    });

    test('writeTo refuses a directory that already has content', () {
      File('${tmp.path}/stale.txt').writeAsStringSync('x');
      expect(() => FileTree().writeTo(tmp), throwsStateError);
      expect(File('${tmp.path}/stale.txt').existsSync(), isTrue);
    });

    test('the executable bit survives a round trip', () {
      if (Platform.isWindows) {
        return;
      }
      final t = FileTree()
        ..writeText('run.sh', '#!/bin/sh', executable: true)
        ..writeText('plain.txt', 'p');
      final out = Directory('${tmp.path}/out');
      t.writeTo(out);
      final back = FileTree.read(out, ['run.sh', 'plain.txt']);
      expect(back.file('run.sh')!.executable, isTrue);
      expect(back.file('plain.txt')!.executable, isFalse);
    });

    test('read refuses a listed path that is a symbolic link', () {
      if (Platform.isWindows) {
        return;
      }
      File('${tmp.path}/target.txt').writeAsStringSync('secret');
      Link('${tmp.path}/link.txt').createSync('${tmp.path}/target.txt');
      expect(
          () => FileTree.read(tmp, ['link.txt']),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains('link.txt'))
              .having(
                  (e) => e.message, 'message', isNot(contains('target.txt')))));
    });

    test('read skips a listed file that no longer exists', () {
      File('${tmp.path}/here.txt').writeAsStringSync('h');
      final t = FileTree.read(tmp, ['here.txt', 'gone.txt']);
      expect(t.paths.toList(), ['here.txt']);
    });

    group('a directory given as a relative path or with a trailing slash', () {
      late Directory previous;
      setUp(() {
        previous = Directory.current;
        FileTree()
          ..writeText('a/b.txt', 'hello')
          ..writeText('c.txt', 'c')
          ..writeTo(Directory('${tmp.path}/export'));
        Directory.current = tmp;
      });
      tearDown(() => Directory.current = previous);

      for (final spelling in [
        'export',
        'export/',
        './export',
        './export/',
        'export//',
        'export/../export',
      ]) {
        test('"$spelling" lists the same relative paths', () {
          final t = FileTree.readDirectory(Directory(spelling));
          expect(t.paths.toList(), ['a/b.txt', 'c.txt']);
          expect(t.text('a/b.txt'), 'hello\n');
        });
      }

      test('an absolute path with a trailing slash too', () {
        final t = FileTree.readDirectory(Directory('${tmp.path}/export/'));
        expect(t.paths.toList(), ['a/b.txt', 'c.txt']);
      });

      test('a symbolic link is still refused, and named relative to the root',
          () {
        if (Platform.isWindows) {
          return;
        }
        Link('${tmp.path}/export/escape').createSync('/etc');
        expect(
            () => FileTree.readDirectory(Directory('export/')),
            throwsA(isA<StateError>()
                .having((e) => e.message, 'message', contains(': escape'))));
      });
    });
  });

  group('only regular files are read (F11, F45)', () {
    late Directory tmp;
    late Fifo? fifo;
    setUp(() {
      tmp = Directory.systemTemp.createTempSync('file_tree_special');
      fifo = null;
    });
    tearDown(() {
      fifo?.dispose();
      tmp.deleteSync(recursive: true);
    });

    test('read refuses a named pipe by name and never opens it', () async {
      fifo = await Fifo.create('${tmp.path}/pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      File('${tmp.path}/ok.txt').writeAsStringSync('fine');
      expect(
          () => FileTree.read(tmp, ['ok.txt', 'pipe']),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains('"pipe"'))
              .having((e) => e.message, 'message',
                  contains('not a regular file'))));
      expect(await fifo!.wasOpened(), isFalse,
          reason: 'a pipe must not even be opened: it can block forever');
    });

    test('readDirectory refuses a named pipe inside the tree', () async {
      fifo = await Fifo.create('${tmp.path}/zz_pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      File('${tmp.path}/a.dart').writeAsStringSync('void main() {}');
      expect(
          () => FileTree.readDirectory(tmp),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains('zz_pipe'))));
      expect(await fifo!.wasOpened(), isFalse);
    });

    test('read refuses a listed directory the same way', () {
      Directory('${tmp.path}/dir').createSync();
      expect(
          () => FileTree.read(tmp, ['dir']),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains('"dir"'))));
    });

    test('listRegularFiles leaves a pipe out and reports it through onSpecial',
        () async {
      fifo = await Fifo.create('${tmp.path}/pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      File('${tmp.path}/ok.txt').writeAsStringSync('fine');
      Directory('${tmp.path}/sub').createSync();
      File('${tmp.path}/sub/b.txt').writeAsStringSync('b');
      final special = <String>[];
      final paths = listRegularFiles(tmp,
          onLink: (l) => fail('no link expected: $l'), onSpecial: special.add);
      expect(paths, ['ok.txt', 'sub/b.txt']);
      expect(special, ['pipe']);
      // Without a callback the entry is skipped, never returned.
      expect(listRegularFiles(tmp, onLink: (_) {}), ['ok.txt', 'sub/b.txt']);
      expect(await fifo!.wasOpened(), isFalse);
    });

    test('listRegularFiles leaves a socket out as well', () async {
      final server = await bindUnixSocket('${tmp.path}/s.sock');
      if (server == null) {
        markTestSkipped('unix domain sockets are not available');
        return;
      }
      addTearDown(server.close);
      File('${tmp.path}/ok.txt').writeAsStringSync('fine');
      final special = <String>[];
      final paths = listRegularFiles(tmp,
          onLink: (l) => fail('no link expected: $l'), onSpecial: special.add);
      expect(paths, ['ok.txt']);
      expect(special, ['s.sock']);
    });
  });

  group('a symbolic link in a parent directory is never followed (F48)', () {
    late Directory tmp;
    setUp(() => tmp = Directory.systemTemp.createTempSync('file_tree_parent'));
    tearDown(() => tmp.deleteSync(recursive: true));

    test('a file reached through a linked directory is refused by its name',
        () {
      if (Platform.isWindows) {
        return;
      }
      Directory('${tmp.path}/outside/lang').createSync(recursive: true);
      File('${tmp.path}/outside/lang/en.json').writeAsStringSync('{"x":1}');
      Directory('${tmp.path}/root/assets').createSync(recursive: true);
      Link('${tmp.path}/root/assets/language')
          .createSync('${tmp.path}/outside/lang');
      File('${tmp.path}/root/pubspec.yaml').writeAsStringSync('name: x');
      expect(
          () => FileTree.read(Directory('${tmp.path}/root'),
              ['pubspec.yaml', 'assets/language/en.json']),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message',
                  contains('assets/language/en.json'))
              .having(
                  (e) => e.message, 'message', isNot(contains('outside')))));
    });

    test('a link in the spelling of the root itself is not a violation', () {
      if (Platform.isWindows) {
        return;
      }
      Directory('${tmp.path}/real/lib').createSync(recursive: true);
      File('${tmp.path}/real/lib/a.dart').writeAsStringSync('a');
      Link('${tmp.path}/alias').createSync('${tmp.path}/real');
      final t = FileTree.read(Directory('${tmp.path}/alias'), ['lib/a.dart']);
      expect(t.paths.toList(), ['lib/a.dart']);
    });

    test('a link directory that leads to a missing file is a missing file', () {
      if (Platform.isWindows) {
        return;
      }
      Directory('${tmp.path}/outside').createSync();
      Directory('${tmp.path}/root').createSync();
      Link('${tmp.path}/root/lib').createSync('${tmp.path}/outside');
      expect(
          FileTree.read(Directory('${tmp.path}/root'), ['lib/a.dart']).length,
          0);
    });
  });

  group('clipName caps what a message echoes (F12, F44)', () {
    test('short names are unchanged, long ones end in an ellipsis', () {
      expect(clipName('lib/a.dart'), 'lib/a.dart');
      expect(clipName('x' * 80), 'x' * 80);
      final cut = clipName('x' * 81);
      expect(cut.length, 80);
      expect(cut, endsWith('...'));
      expect(cut, '${'x' * 77}...');
      expect(clipName('abcdefghij', 5), 'ab...');
    });

    test('a long listed name is cut in the StateError too', () {
      final tmp = Directory.systemTemp.createTempSync('file_tree_clip');
      addTearDown(() => tmp.deleteSync(recursive: true));
      final long = '${'d' * 200}.dart';
      try {
        FileTree.read(tmp, ['a//$long']);
        fail('expected a StateError');
      } on StateError catch (e) {
        expect(e.message, contains('...'));
        expect(e.message, isNot(contains('d' * 100)));
      }
    });
  });

  group('unsafe listed names are named, not reported as an ArgumentError', () {
    late Directory tmp;
    setUp(() => tmp = Directory.systemTemp.createTempSync('file_tree_names'));
    tearDown(() => tmp.deleteSync(recursive: true));

    test('a backslash in a listed name is a StateError that names the path',
        () {
      if (Platform.isWindows) {
        return;
      }
      File('${tmp.path}/${r'a\b.dart'}').writeAsStringSync('x');
      expect(
          () => FileTree.read(tmp, [r'a\b.dart']),
          throwsA(isA<StateError>()
              .having((e) => e.message, 'message', contains(r'a\b.dart'))));
      expect(() => FileTree.readDirectory(tmp), throwsStateError);
    });

    test('so is a name with an empty or dot segment', () {
      for (final bad in ['a//b.dart', './a.dart', 'a/../b.dart', '/abs.dart']) {
        expect(
            () => FileTree.read(tmp, [bad]),
            throwsA(isA<StateError>()
                .having((e) => e.message, 'message', contains(bad))),
            reason: bad);
      }
    });
  });

  group('line endings are normalised by content, not by extension (F8, F40)',
      () {
    late Directory tmp;
    setUp(() => tmp = Directory.systemTemp.createTempSync('file_tree_eol'));
    tearDown(() => tmp.deleteSync(recursive: true));

    FileTree readWith(Map<String, List<int>> files,
        {bool normalize = true, List<String> preserve = const []}) {
      files.forEach((rel, bytes) {
        File('${tmp.path}/$rel')
          ..createSync(recursive: true)
          ..writeAsBytesSync(bytes);
      });
      return FileTree.read(tmp, files.keys,
          normalizeLineEndings: normalize, preserveLineEndings: preserve);
    }

    List<int> u(String s) => utf8.encode(s);

    test('every text file, whatever its name or extension, becomes LF', () {
      final names = [
        'a.dart',
        'android/app/build.gradle.kts',
        'ios/Runner/Info.plist',
        'assets/launch/mark.svg',
        'android/MainActivity.kt',
        'ios/Runner/Runner-Bridging-Header.h',
        'ios/x.xcsettings',
        'android/key.properties.example',
        'ios/Podfile',
        '.gitattributes',
        'LICENSE',
        'weird.unknownext',
        'README',
        'a.b.c.d',
        'x.json',
        'x.yaml',
        'x.lock',
        'x.sh',
      ];
      final t = readWith({for (final n in names) n: u('one\r\ntwo\r\n')});
      for (final n in names) {
        expect(t.text(n), 'one\ntwo\n', reason: n);
      }
    });

    test('a CRLF checkout gives the same tree hash as an LF checkout', () {
      final lf = readWith({
        'a.svg': u('<svg>\n</svg>\n'),
        'b.kt': u('class B\n'),
      });
      final lfHash = lf.contentHash();
      final crlf = readWith({
        'a.svg': u('<svg>\r\n</svg>\r\n'),
        'b.kt': u('class B\r\n'),
      });
      expect(crlf.contentHash(), lfHash);
    });

    test('only CRLF becomes LF: a lone CR is kept (F40)', () {
      final t = readWith({
        'a.txt': u('a\rb\r\nc\r'),
        'b.dart': u('x\r\r\ny\r'),
      });
      expect(t.text('a.txt'), 'a\rb\nc\r');
      // CR CR LF: the CRLF pair collapses, the CR before it stays.
      expect(t.text('b.dart'), 'x\r\ny\r');
    });

    test('a binary file keeps its bytes: a NUL in the first 8 KiB', () {
      final png = [
        0x89,
        0x50,
        0x4e,
        0x47,
        0x0d,
        0x0a,
        0x1a,
        0x0a,
        0,
        0,
        0x0d,
        0x0a
      ];
      final late = [...List<int>.filled(5000, 0x61), 0, 0x0d, 0x0a];
      final t = readWith({'a.png': png, 'b.dat': late});
      expect(t.bytes('a.png'), png);
      expect(t.bytes('b.dat'), late);
    });

    test('a NUL after the first 8 KiB does not make a file binary', () {
      final text = [...List<int>.filled(8192, 0x61), 0x0d, 0x0a, 0, 0x0d, 0x0a];
      final t = readWith({'a.dat': text});
      expect(
          t.bytes('a.dat'), [...List<int>.filled(8192, 0x61), 0x0a, 0, 0x0a]);
    });

    test('a file that is not valid UTF-8 keeps its bytes', () {
      final latin1 = [0x63, 0x61, 0x66, 0xe9, 0x0d, 0x0a];
      final t = readWith({'a.txt': latin1});
      expect(t.bytes('a.txt'), latin1);
    });

    test('Arabic text is text', () {
      final t = readWith({'ar.json': u('{"a":"مرحبا"}\r\n')});
      expect(t.text('ar.json'), '{"a":"مرحبا"}\n');
    });

    test('preserved prefixes keep their bytes, everything else is normalised',
        () {
      final t = readWith({
        'assets/licenses/a-OFL.txt': u('x\r\ny\r\n'),
        'assets/licenses/sub/b.txt': u('x\r\n'),
        'assets/other/c.txt': u('x\r\n'),
        'assets/licenses.md': u('x\r\n'),
      }, preserve: [
        'assets/licenses/'
      ]);
      expect(t.text('assets/licenses/a-OFL.txt'), 'x\r\ny\r\n');
      expect(t.text('assets/licenses/sub/b.txt'), 'x\r\n');
      expect(t.text('assets/other/c.txt'), 'x\n');
      expect(t.text('assets/licenses.md'), 'x\n');
    });

    test('without normalizeLineEndings nothing is touched', () {
      final t = readWith({'a.dart': u('a\r\n')}, normalize: false);
      expect(t.text('a.dart'), 'a\r\n');
    });
  });
}
