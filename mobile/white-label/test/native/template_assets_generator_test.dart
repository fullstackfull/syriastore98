import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import 'art_rules.dart';
import 'png_probe.dart';

/// tool/generate_template_assets.py draws the neutral, project-owned art of the
/// template (TEMPLATE-CONTRACT section 6). These tests run the real script into
/// temporary directories and check what it promises: the same bytes every run,
/// no text and no fonts, no metadata, no alpha where a store forbids it, white
/// on transparent where Android wants it.
///
/// They need `python3` with Pillow. Where either is missing every test below is
/// reported as SKIPPED with the reason (never silently passed): the committed
/// tree is still checked by template_assets_test.dart, which needs neither.
void main() {
  const script = 'tool/generate_template_assets.py';
  final String? skipReason = pythonPillowProblem();

  late Directory run1;
  late Directory run2;
  late List<String> listing;

  setUpAll(() {
    if (skipReason != null) return;
    run1 = Directory.systemTemp.createTempSync('template_assets_1_');
    run2 = Directory.systemTemp.createTempSync('template_assets_2_');
    final a = Process.runSync('python3', [script, '--out', run1.path]);
    final b = Process.runSync('python3', [script, '--out', run2.path]);
    if (a.exitCode != 0 || b.exitCode != 0) {
      throw StateError('generator failed: ${a.stderr}${b.stderr}');
    }
    final out = Process.runSync('python3', [script, '--list']);
    listing = (out.stdout as String)
        .split('\n')
        .where((line) => line.trim().isNotEmpty)
        .toList();
  });

  tearDownAll(() {
    if (skipReason != null) return;
    run1.deleteSync(recursive: true);
    run2.deleteSync(recursive: true);
  });

  List<File> filesIn(Directory dir) =>
      dir.listSync(recursive: true).whereType<File>().toList()
        ..sort((a, b) => a.path.compareTo(b.path));

  String rel(Directory root, File file) =>
      file.path.substring(root.path.length + 1);

  test('two runs write the same files with the same bytes', () {
    final first = filesIn(run1);
    final second = filesIn(run2);
    expect(first.map((f) => rel(run1, f)).toList(),
        second.map((f) => rel(run2, f)).toList());
    expect(first.length, listing.length,
        reason: '--list names exactly the files the run writes');
    final differing = <String>[];
    for (var i = 0; i < first.length; i++) {
      if (!_sameBytes(
          first[i].readAsBytesSync(), second[i].readAsBytesSync())) {
        differing.add(rel(run1, first[i]));
      }
    }
    expect(differing, isEmpty);
  }, skip: skipReason);

  test('every PNG has the size --list declares and carries no metadata', () {
    for (final line in listing) {
      final parts = line.trim().split(RegExp(r'\s+'));
      final path = '${run1.path}/${parts[1]}';
      if (parts[0] == 'svg') continue;
      final png = PngProbe.file(path);
      expect('${png.width}x${png.height}', parts[0], reason: parts[1]);
      // Only the three structural chunks: no tIME (timestamp), tEXt/iTXt
      // (software, author), eXIf, pHYs or colour-profile chunks.
      final ancillary = png.chunks
          .where((c) => c != 'IHDR' && c != 'IDAT' && c != 'IEND')
          .toList();
      expect(ancillary, isEmpty, reason: '${parts[1]} must carry no metadata');
    }
  }, skip: skipReason);

  test('the test probe decodes exactly the pixels Pillow decodes', () {
    final sample = '${run1.path}/assets/images/onboarding_image_two.png';
    // Outside run1: the determinism test lists that directory, so a file left
    // in it would fail that test under --test-randomize-ordering-seed.
    final scratch =
        Directory.systemTemp.createTempSync('template_assets_probe_');
    addTearDown(() => scratch.deleteSync(recursive: true));
    final raw = File('${scratch.path}/probe_reference.rgba');
    final r = Process.runSync('python3', [
      '-c',
      'import sys; from PIL import Image; '
          'open(sys.argv[2],"wb").write(Image.open(sys.argv[1]).convert("RGBA").tobytes())',
      sample,
      raw.path,
    ]);
    expect(r.exitCode, 0, reason: '${r.stderr}');
    expect(_sameBytes(PngProbe.file(sample).rgba(), raw.readAsBytesSync()),
        isTrue);
    // Also an RGB file (opaque icon) and one with a different filter mix.
    final icon =
        '${run1.path}/ios/Runner/Assets.xcassets/AppIcon.appiconset/Icon-App-1024x1024@1x.png';
    Process.runSync('python3', [
      '-c',
      'import sys; from PIL import Image; '
          'open(sys.argv[2],"wb").write(Image.open(sys.argv[1]).convert("RGBA").tobytes())',
      icon,
      raw.path,
    ]);
    expect(
        _sameBytes(PngProbe.file(icon).rgba(), raw.readAsBytesSync()), isTrue);
  }, skip: skipReason);

  group('contract rules on the generated files', () {
    test('the 1024 marketing icon and every app icon have no alpha', () {
      final icons = filesIn(run1)
          .where((f) => f.path.contains('AppIcon.appiconset/'))
          .toList();
      expect(icons.length, 21, reason: 'the 21 files Contents.json names');
      for (final file in icons) {
        final png = PngProbe.file(file.path);
        expect(png.hasAlpha, isFalse, reason: rel(run1, file));
      }
    });

    test('Android launcher bitmaps are opaque; splash and logos are not', () {
      for (final file in filesIn(run1)) {
        final path = rel(run1, file);
        if (!path.endsWith('.png')) continue;
        final png = PngProbe.file(file.path);
        if (path.contains('/mipmap-')) {
          // The legacy launcher bitmap fills its canvas, so it is opaque; the
          // adaptive icon's foreground must be transparent outside the mark or
          // the launcher would draw a filled square over the background layer
          // (P3-6).
          expect(png.hasAlpha, path.endsWith('/ic_launcher_foreground.png'),
              reason: path);
        }
        if (path.contains('/drawable-') || path.contains('LaunchImage')) {
          expect(png.hasAlpha, isTrue, reason: path);
        }
      }
    });

    test('the notification icons are white on transparent at five densities',
        () {
      final icons = filesIn(run1)
          .where((f) => f.path.endsWith('/notification_icon.png'))
          .toList();
      final sizes = <String, int>{
        'drawable-mdpi': 24,
        'drawable-hdpi': 36,
        'drawable-xhdpi': 48,
        'drawable-xxhdpi': 72,
        'drawable-xxxhdpi': 96,
      };
      expect(icons.length, sizes.length);
      for (final file in icons) {
        final bucket = sizes.keys.firstWhere((k) => file.path.contains('/$k/'));
        final png = PngProbe.file(file.path);
        expect(png.width, sizes[bucket], reason: bucket);
        expect(png.height, sizes[bucket], reason: bucket);
        final pixels = png.rgba();
        var visible = 0;
        var transparent = 0;
        for (var i = 0; i < pixels.length; i += 4) {
          final alpha = pixels[i + 3];
          if (alpha == 0) {
            transparent++;
            continue;
          }
          visible++;
          expect(
              pixels[i] == 255 && pixels[i + 1] == 255 && pixels[i + 2] == 255,
              isTrue,
              reason: '$bucket: a visible pixel is not white');
        }
        expect(visible, greaterThan(png.width * png.height ~/ 5),
            reason: '$bucket: the glyph has a body');
        expect(transparent, greaterThan(png.width * png.height ~/ 5),
            reason: '$bucket: there is real transparency around the glyph');
      }
    });

    test('the launch mark and accent are single-colour white vector paths', () {
      for (final name in ['butterfly_mono_white.svg', 'sparkle.svg']) {
        final text =
            File('${run1.path}/assets/launch/$name').readAsStringSync();
        expect(svgProblems(text), isEmpty, reason: name);
      }
    });
  }, skip: skipReason);

  group('--check', () {
    test(
        'passes on a fresh tree and rejects a changed, a resized and a missing file',
        () {
      final tree = Directory.systemTemp.createTempSync('template_assets_chk_');
      addTearDown(() => tree.deleteSync(recursive: true));
      expect(
          Process.runSync('python3', [script, '--out', tree.path]).exitCode, 0);
      ProcessResult check() =>
          Process.runSync('python3', [script, '--check', '--out', tree.path]);
      expect(check().exitCode, 0, reason: 'a fresh render matches itself');

      final logo = File('${tree.path}/assets/images/logo.png');
      final original = logo.readAsBytesSync();
      // another picture of the same size: the pixels differ
      logo.writeAsBytesSync(
          File('${tree.path}/assets/images/logo_with_name_white.png')
              .readAsBytesSync());
      expect(check().exitCode, 1, reason: 'different pixels');
      logo.writeAsBytesSync(original);
      expect(check().exitCode, 0);

      final onboarding =
          File('${tree.path}/assets/images/onboarding_image_one.png');
      final onboardingBytes = onboarding.readAsBytesSync();
      onboarding.writeAsBytesSync(File(
              '${tree.path}/android/app/src/main/res/mipmap-hdpi/ic_launcher.png')
          .readAsBytesSync());
      expect(check().exitCode, 1, reason: 'wrong size');
      onboarding.writeAsBytesSync(onboardingBytes);

      File('${tree.path}/assets/launch/sparkle.svg').deleteSync();
      final missing = check();
      expect(missing.exitCode, 1, reason: 'missing file');
      expect(missing.stdout as String,
          contains('missing: assets/launch/sparkle.svg'));
    });
  }, skip: skipReason);

  group('the script itself', () {
    final source = File(script).readAsStringSync();

    test('uses no font, no text drawing, no network and no other program', () {
      // Comment lines and the module docstring state these rules in words; only
      // code is scanned.
      final code = _stripCommentsAndDocstrings(source);
      const forbidden = [
        'ImageFont',
        'truetype',
        '.text(',
        'textbbox',
        'textlength',
        'import subprocess',
        'import socket',
        'import urllib',
        'import requests',
        'import http',
        'os.system',
        'datetime',
        'time.time',
        'random',
      ];
      final found = forbidden.where(code.contains).toList();
      expect(found, isEmpty);
    });

    test('imports Pillow and the standard library only', () {
      final imports =
          RegExp(r'^\s*(?:from|import)\s+([A-Za-z_][\w.]*)', multiLine: true)
              .allMatches(source)
              .map((m) => m.group(1)!.split('.').first)
              .toSet();
      const allowed = {'argparse', 'os', 'sys', 'tempfile', 'PIL'};
      expect(imports.difference(allowed), isEmpty);
    });
  });
}

bool _sameBytes(List<int> a, List<int> b) {
  if (a.length != b.length) return false;
  for (var i = 0; i < a.length; i++) {
    if (a[i] != b[i]) return false;
  }
  return true;
}

String _stripCommentsAndDocstrings(String python) {
  var text = python.replaceAll(RegExp(r'"""[\s\S]*?"""'), '');
  text = text.replaceAll(RegExp(r'#.*'), '');
  return text;
}
