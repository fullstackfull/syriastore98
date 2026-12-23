import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import 'art_rules.dart';
import 'png_probe.dart';

/// The template's bundled art and native resources, as committed (D-023,
/// TEMPLATE-CONTRACT section 6). Text-level: nothing here builds an app. The
/// art itself is produced by tool/generate_template_assets.py and its output
/// is checked in template_assets_generator_test.dart and, for the committed
/// tree, below.
void main() {
  _assetInventoryIsComplete();
  group('legacy artwork is gone', () {
    // Files that carried a former merchant's or a template vendor's art, or that
    // nothing referenced. Each was removed after a zero-reference check.
    const removedFiles = [
      'flutter_launcher_icons.yaml',
      'assets/images/icon_luncher.png',
      'assets/launch/butterfly_purple.svg',
      'assets/launch/sparkle_purple.svg',
      'assets/lottie/nairgoword.json',
      'android/app/src/main/res/drawable/splash.png',
    ];
    const removedDirectories = ['assets/onboarding', 'assets/brand'];

    test('the removed files and directories do not come back', () {
      final present = [
        for (final path in removedFiles)
          if (File(path).existsSync()) path,
        for (final path in removedDirectories)
          if (Directory(path).existsSync()) path,
      ];
      expect(present, isEmpty);
    });

    test('no logo or brand vector sits in the bundled SVG sets', () {
      final offenders = [
        for (final dir in ['assets/svg', 'assets/launch'])
          for (final file in _filesUnder(dir))
            if (file.path.endsWith('.svg') &&
                RegExp(r'logo|brand|lockup|purple', caseSensitive: false)
                    .hasMatch(file.uri.pathSegments.last))
              file.path,
      ];
      expect(offenders, isEmpty);
    });

    test('no icon-generator configuration points at a missing file', () {
      final dangling = <String>[];
      for (final config in ['pubspec.yaml', 'flutter_launcher_icons.yaml']) {
        final file = File(config);
        if (!file.existsSync()) continue;
        for (final m in RegExp(
                r'''^\s*(?:image_path|adaptive_icon_foreground|adaptive_icon_monochrome)\s*:\s*["']?([^"'\s#]+)''',
                multiLine: true)
            .allMatches(file.readAsStringSync())) {
          if (!File(m.group(1)!).existsSync()) {
            dangling.add('$config -> ${m.group(1)}');
          }
        }
      }
      expect(dangling, isEmpty);
    });

    test('the pubspec declares no directory that no longer exists', () {
      final declared = RegExp(r'^\s*-\s+(assets/[^\s#]+/)\s*$', multiLine: true)
          .allMatches(File('pubspec.yaml').readAsStringSync())
          .map((m) => m.group(1)!)
          .toList();
      expect(declared, isNotEmpty);
      final missing =
          declared.where((d) => !Directory(d).existsSync()).toList();
      expect(missing, isEmpty,
          reason: 'flutter fails the asset build on a declared directory that '
              'is missing');
    });
  });

  group('the committed neutral art', () {
    const res = 'android/app/src/main/res';
    const buckets = ['mdpi', 'hdpi', 'xhdpi', 'xxhdpi', 'xxxhdpi'];

    PngProbe png(String path) {
      expect(File(path).existsSync(), isTrue, reason: '$path is missing');
      return PngProbe.file(path);
    }

    void expectSize(PngProbe image, int width, int height, String path) {
      expect([image.width, image.height], [width, height],
          reason: '$path must be exactly ${width}x$height');
    }

    test(
        'Android launcher icons (ic_launcher, launcher_icon) are exact and opaque',
        () {
      const sizes = [48, 72, 96, 144, 192];
      for (var i = 0; i < buckets.length; i++) {
        for (final name in ['ic_launcher.png', 'launcher_icon.png']) {
          final path = '$res/mipmap-${buckets[i]}/$name';
          final image = png(path);
          expectSize(image, sizes[i], sizes[i], path);
          expect(image.hasAlpha, isFalse, reason: '$path has an alpha channel');
        }
      }
    });

    test('Android notification icons: five densities, white on transparent',
        () {
      const sizes = [24, 36, 48, 72, 96];
      expect(File('$res/drawable/notification_icon.png').existsSync(), isFalse,
          reason: 'the single unqualified bitmap is replaced by the buckets');
      for (var i = 0; i < buckets.length; i++) {
        final path = '$res/drawable-${buckets[i]}/notification_icon.png';
        final image = png(path);
        expectSize(image, sizes[i], sizes[i], path);
        expect(image.hasAlpha, isTrue, reason: path);
        final pixels = image.rgba();
        var visible = 0;
        var clear = 0;
        for (var p = 0; p < pixels.length; p += 4) {
          if (pixels[p + 3] == 0) {
            clear++;
          } else {
            visible++;
            expect(
                pixels[p] == 255 &&
                    pixels[p + 1] == 255 &&
                    pixels[p + 2] == 255,
                isTrue,
                reason: '$path: a visible pixel is not white');
          }
        }
        expect(visible, greaterThan(0), reason: '$path is empty');
        expect(clear, greaterThan(0), reason: '$path has no transparency');
      }
    });

    test(
        'Android splash drawables: launch_logo and launch_icon at five densities',
        () {
      const logoWidths = [118, 177, 236, 354, 472];
      const logoHeights = [158, 237, 316, 474, 632];
      const iconSides = [240, 360, 480, 720, 960];
      for (var i = 0; i < buckets.length; i++) {
        final logo = '$res/drawable-${buckets[i]}/launch_logo.png';
        final icon = '$res/drawable-${buckets[i]}/launch_icon.png';
        final logoPng = png(logo);
        final iconPng = png(icon);
        expectSize(logoPng, logoWidths[i], logoHeights[i], logo);
        expectSize(iconPng, iconSides[i], iconSides[i], icon);
        expect(logoPng.hasAlpha && iconPng.hasAlpha, isTrue,
            reason:
                '${buckets[i]}: the splash art is drawn over a flat colour');
      }
    });

    test(
        'iOS AppIcon: the 21 files Contents.json names, exact and without alpha',
        () {
      const dir = 'ios/Runner/Assets.xcassets/AppIcon.appiconset';
      final contents =
          json.decode(File('$dir/Contents.json').readAsStringSync()) as Map;
      final expected = <String, int>{};
      for (final entry in (contents['images'] as List).cast<Map>()) {
        final points = double.parse((entry['size'] as String).split('x').first);
        final scale = int.parse((entry['scale'] as String).replaceAll('x', ''));
        expected[entry['filename'] as String] = (points * scale).round();
      }
      expect(expected.length, 21, reason: 'distinct icon files referenced');
      expected.forEach((name, pixels) {
        final image = png('$dir/$name');
        expectSize(image, pixels, pixels, '$dir/$name');
        expect(image.hasAlpha, isFalse,
            reason: '$name: store icons must not have an alpha channel');
      });
      expect(expected['Icon-App-1024x1024@1x.png'], 1024);
    });

    test('iOS LaunchImage: three scales of the launch composition', () {
      const dir = 'ios/Runner/Assets.xcassets/LaunchImage.imageset';
      const sizes = {
        'LaunchImage.png': [118, 158],
        'LaunchImage@2x.png': [236, 316],
        'LaunchImage@3x.png': [354, 474],
      };
      sizes.forEach((name, size) {
        final image = png('$dir/$name');
        expectSize(image, size[0], size[1], '$dir/$name');
        expect(image.hasAlpha, isTrue, reason: name);
      });
    });

    test(
        'in-app logos: every name Images.logo* resolves to is a transparent PNG',
        () {
      final images = File('lib/utill/images.dart').readAsStringSync();
      final logoFiles = RegExp(
              r"'(assets/images/logo(?:_splash|_with_name(?:_white)?)?\.png)'")
          .allMatches(images)
          .map((m) => m.group(1)!)
          .toSet();
      expect(
          logoFiles,
          containsAll([
            'assets/images/logo.png',
            'assets/images/logo_splash.png',
            'assets/images/logo_with_name.png',
            'assets/images/logo_with_name_white.png',
          ]));
      for (final path in logoFiles) {
        final image = png(path);
        expect(image.width >= 500 || image.height >= 500, isTrue,
            reason: '$path needs a long side of at least 500 px');
        expect(image.hasAlpha, isTrue, reason: '$path needs transparency');
        final pixels = image.rgba();
        expect(pixels[3], 0, reason: '$path: the corner must be transparent');
        expect(
            Iterable<int>.generate(pixels.length ~/ 4)
                .any((i) => pixels[i * 4 + 3] == 255),
            isTrue,
            reason: '$path has no opaque pixel');
      }
    });

    test('onboarding slides: the three names Images.onBoarding1..3 resolve to',
        () {
      final images = File('lib/utill/images.dart').readAsStringSync();
      final slides = [
        for (final n in ['onBoarding1', 'onBoarding2', 'onBoarding3'])
          RegExp("$n = '([^']+)'").firstMatch(images)!.group(1)!,
      ];
      expect(slides.toSet().length, 3);
      for (final path in slides) {
        final image = png(path);
        expect(image.width >= 512 && image.height >= 512, isTrue,
            reason: '$path needs at least 512 px');
        expect(image.hasAlpha, isTrue, reason: path);
      }
    });

    test('the launch mark and accent are single-colour white vector paths', () {
      for (final name in ['butterfly_mono_white.svg', 'sparkle.svg']) {
        final text = File('assets/launch/$name').readAsStringSync();
        expect(svgProblems(text), isEmpty, reason: name);
      }
    });

    final String? skip = pythonPillowProblem();
    test('the tree is exactly what tool/generate_template_assets.py renders',
        () {
      final result = Process.runSync(
          'python3', ['tool/generate_template_assets.py', '--check']);
      expect(result.exitCode, 0, reason: '${result.stdout}${result.stderr}');
    }, skip: skip);
  });

  group('no legacy artwork under another name', () {
    test('the SHA-256 implementation matches the published test vectors', () {
      expect(sha256Hex(const []),
          'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
      expect(sha256Hex('abc'.codeUnits),
          'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
      expect(
          sha256Hex('abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq'
              .codeUnits),
          '248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1');
    });

    test(
        'no image under assets/, android res or ios xcassets equals a removed legacy file',
        () {
      final denied = <String, String>{};
      for (final raw
          in File('test/native/legacy_art_hashes.txt').readAsLinesSync()) {
        final line = raw.trim();
        if (line.isEmpty || line.startsWith('#')) continue;
        final match = RegExp(r'^([0-9a-f]{64}) (\S.*)$').firstMatch(line);
        expect(match, isNotNull, reason: 'malformed digest line');
        denied[match!.group(1)!] = match.group(2)!;
      }
      expect(denied.length, greaterThan(50));
      final found = <String>[];
      for (final root in [
        'assets',
        'android/app/src/main/res',
        'ios/Runner/Assets.xcassets',
      ]) {
        for (final file in _filesUnder(root)) {
          final name = file.path.toLowerCase();
          if (!RegExp(r'\.(png|jpe?g|webp|svg)$').hasMatch(name)) continue;
          if (file.lengthSync() > 2 * 1024 * 1024) continue;
          final category = denied[sha256Hex(file.readAsBytesSync())];
          if (category != null) found.add('${file.path} ($category)');
        }
      }
      expect(found, isEmpty,
          reason: 'artwork of a former merchant or template vendor is back');
    });
  });

  group('nothing ships that nothing uses', () {
    late final String corpus;
    late final List<_AllowEntry> allow;
    setUpAll(() {
      corpus = _referenceCorpus();
      allow = _readAllowList();
    });

    test('every file under assets/ is referenced by path or allow-listed', () {
      final unlisted = <String>[];
      for (final file in _filesUnder('assets')) {
        final path = file.path;
        if (allow.any((a) => a.matches(path))) continue;
        if (!corpus.contains(path)) unlisted.add(path);
      }
      expect(unlisted, isEmpty,
          reason: 'Unreferenced and not in '
              'test/native/template_assets_allowlist.txt. Delete the file or '
              'add it with the reason it must stay.');
    });

    test('every drawable, mipmap, raw and xml resource is referenced by name',
        () {
      const res = 'android/app/src/main/res';
      final unlisted = <String>[];
      for (final file in _filesUnder(res)) {
        final path = file.path;
        final segments = path.substring(res.length + 1).split('/');
        final kind = segments.first.split('-').first;
        if (!{'drawable', 'mipmap', 'raw', 'xml'}.contains(kind)) continue;
        if (allow.any((a) => a.matches(path))) continue;
        final name = segments.last.split('.').first;
        final byName = RegExp('(@$kind/$name\\b)|(R\\.$kind\\.$name\\b)|'
            '(resource://$kind/$name\\b)|([\'"]$name[\'"])');
        if (!byName.hasMatch(corpus)) unlisted.add(path);
      }
      expect(unlisted, isEmpty,
          reason: 'Android resources nothing names. Delete them or allow-list '
              'them with a reason.');
    });

    test('every image in an asset-catalog set is named by its Contents.json',
        () {
      const catalog = 'ios/Runner/Assets.xcassets';
      final problems = <String>[];
      for (final dir in Directory(catalog).listSync().whereType<Directory>()) {
        final contents = File('${dir.path}/Contents.json');
        if (!contents.existsSync()) continue;
        final named = <String>{};
        void collect(Object? node) {
          if (node is Map) {
            final filename = node['filename'];
            if (filename is String) named.add(filename);
            node.values.forEach(collect);
          } else if (node is List) {
            node.forEach(collect);
          }
        }

        collect(json.decode(contents.readAsStringSync()));
        final present = dir
            .listSync()
            .whereType<File>()
            .map((f) => f.uri.pathSegments.last)
            .where((n) => n != 'Contents.json')
            .toSet();
        for (final extra in present.difference(named)) {
          problems.add('${dir.path}: $extra is not named by Contents.json');
        }
        for (final missing in named.difference(present)) {
          problems.add('${dir.path}: Contents.json names missing $missing');
        }
      }
      expect(problems, isEmpty);
    });

    test('the allow-list holds no stale entry and gives every entry a reason',
        () {
      final stale = <String>[];
      final files = [
        ..._filesUnder('assets'),
        ..._filesUnder('android/app/src/main/res'),
      ].map((f) => f.path).toList();
      for (final entry in allow) {
        expect(entry.reason.trim(), isNotEmpty,
            reason: '${entry.pattern} needs a reason after "#"');
        if (!files.any(entry.matches)) stale.add(entry.pattern);
      }
      expect(stale, isEmpty, reason: 'entries that match no file: remove them');
    });
  });
}

/// A line of test/native/template_assets_allowlist.txt: `glob  # reason`.
class _AllowEntry {
  _AllowEntry(this.pattern, this.reason)
      : _regex = RegExp(
            '^${RegExp.escape(pattern).replaceAll(r'\*\*', '\u0000').replaceAll(r'\*', '[^/]*').replaceAll('\u0000', '.*')}\$');

  final String pattern;
  final String reason;
  final RegExp _regex;

  bool matches(String path) => _regex.hasMatch(path);
}

List<_AllowEntry> _readAllowList() {
  final entries = <_AllowEntry>[];
  for (final raw
      in File('test/native/template_assets_allowlist.txt').readAsLinesSync()) {
    final line = raw.trim();
    if (line.isEmpty || line.startsWith('#')) continue;
    final hash = line.indexOf('#');
    final pattern = (hash < 0 ? line : line.substring(0, hash)).trim();
    final reason = hash < 0 ? '' : line.substring(hash + 1);
    entries.add(_AllowEntry(pattern, reason));
  }
  return entries;
}

List<File> _filesUnder(String dir) {
  final root = Directory(dir);
  if (!root.existsSync()) return const [];
  return root
      .listSync(recursive: true)
      .whereType<File>()
      .where((f) => !f.uri.pathSegments.last.startsWith('.'))
      .toList()
    ..sort((a, b) => a.path.compareTo(b.path));
}

/// Everything that can legitimately name an asset or a resource: the Dart
/// sources and tests, the tools, the Android and iOS sources, the pubspec and
/// the JSON data under assets/json. Excluded on purpose: the generators (they
/// write the files, they do not use them) and the tests and allow-list of this
/// very check.
String _referenceCorpus() {
  const roots = [
    'lib',
    'test',
    'tool',
    'android/app/src/main',
    'android/app/build.gradle.kts',
    'ios/Runner',
    'ios/Runner.xcodeproj/project.pbxproj',
    'pubspec.yaml',
    'white_label',
    'assets/json',
  ];
  const textExtensions = {
    '.dart',
    '.kt',
    '.kts',
    '.xml',
    '.plist',
    '.storyboard',
    '.swift',
    '.gradle',
    '.yaml',
    '.json',
    '.pbxproj',
    '.properties',
    '.txt',
    '.py',
    '.sh',
    '.entitlements',
  };
  const excluded = {
    'tool/generate_template_assets.py',
    'tool/generate_launch_assets.py',
    'tool/generate_launch_assets.sh',
    'test/native/template_assets_test.dart',
    'test/native/template_assets_generator_test.dart',
    'test/native/template_assets_allowlist.txt',
  };
  final out = StringBuffer();
  void add(File file) {
    final path = file.path;
    if (excluded.contains(path)) return;
    if (path.endsWith('/Contents.json')) return;
    final dot = path.lastIndexOf('.');
    if (dot < 0 || !textExtensions.contains(path.substring(dot))) return;
    out.writeln(utf8.decode(file.readAsBytesSync(), allowMalformed: true));
  }

  for (final root in roots) {
    if (FileSystemEntity.isFileSync(root)) {
      add(File(root));
    } else {
      _filesUnder(root).forEach(add);
    }
  }
  return out.toString();
}

/// The owner-facing asset inventory (`docs/legal/TEMPLATE-ASSET-EVIDENCE.md`,
/// generated by `tool/asset_evidence.py`) is the one page a licence decision is
/// made from, so a short list is worse than no list. Its first version counted
/// 353 of 373 tracked asset files: `git ls-files` C-quotes a path with a space
/// or a non-ASCII character, the tool split that output on whitespace, and the
/// twenty health illustrations with Arabic names were dropped without a word.
/// This reads the tree the NUL-safe way and holds the document to it.
void _assetInventoryIsComplete() {
  group('the asset evidence list', () {
    late List<String> tracked;

    setUpAll(() {
      final out = Process.runSync('git', ['ls-files', '-z', 'assets'],
          stdoutEncoding: null);
      tracked = const Utf8Decoder(allowMalformed: true)
          .convert(out.stdout as List<int>)
          .split('\u0000')
          .where((p) => p.isNotEmpty)
          .toList();
    });

    test('counts every tracked asset file, Arabic names and spaces included',
        () {
      final doc = File('docs/legal/TEMPLATE-ASSET-EVIDENCE.md');
      expect(doc.existsSync(), isTrue);
      final totals = RegExp(r'Totals: \*\*([\d,]+) tracked asset files\*\*, '
              r'([\d,]+) bytes')
          .firstMatch(doc.readAsStringSync());
      expect(totals, isNotNull,
          reason: 'the totals line is the one line a reader checks first');

      int number(String s) => int.parse(s.replaceAll(',', ''));
      final statedFiles = number(totals!.group(1)!);
      final statedBytes = number(totals.group(2)!);

      var bytes = 0;
      for (final rel in tracked) {
        final f = File(rel);
        expect(f.existsSync(), isTrue,
            reason: 'tracked asset "$rel" is not a readable file');
        bytes += f.lengthSync();
      }

      expect(statedFiles, tracked.length,
          reason: 'the document counts $statedFiles of ${tracked.length} '
              'tracked asset files; regenerate with '
              'python3 tool/asset_evidence.py --write');
      expect(statedBytes, bytes, reason: 'the stated byte total is stale');
    });

    test('the inventory still reads paths the way git quotes them', () {
      // The regression: `git ls-files` without `-z` C-quotes any path holding
      // a non-ASCII character or a space, and the first version of the tool
      // counted 353 of 373 files because of it, understating the one document
      // whose job is to be complete. Until D-044 this tree proved the point
      // itself with 20 Arabic-named health illustrations; it has none now, so
      // the guard moved from the tree to the tool — and the case still arises
      // in a merchant's own asset bundle, which is copied in as supplied.
      final tool = File('tool/asset_evidence.py').readAsStringSync();
      expect(tool, contains('"git", "ls-files", "-z"'),
          reason: 'without -z the inventory understates itself again');
      expect(tracked.where((p) => p.contains(r'\3')), isEmpty,
          reason: 'a C-quoted path in the listing means -z was dropped');
      expect(File('docs/legal/TEMPLATE-ASSET-EVIDENCE.md').readAsStringSync(),
          isNot(contains(r'\330')),
          reason: 'the document must not carry C-quoted octal escapes');
    });
  });
}
