import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';

import 'art_rules.dart';
import 'png_probe.dart';

/// tool/generate_launch_assets.py (and its .sh wrapper) bake the native launch
/// frame: launch_logo / launch_icon for Android, LaunchImage for iOS. The inputs
/// (wordmark, colour, mark, font, opacity) come from flags or a small JSON file;
/// with none the output is the neutral template, byte for byte what
/// tool/generate_template_assets.py writes. These tests run the real tool.
///
/// They need `python3` with Pillow and are SKIPPED, with the reason, without.
void main() {
  const tool = 'tool/generate_launch_assets.py';
  final String? skipReason = pythonPillowProblem();

  const files = [
    'android/app/src/main/res/drawable-mdpi/launch_logo.png',
    'android/app/src/main/res/drawable-mdpi/launch_icon.png',
    'android/app/src/main/res/drawable-hdpi/launch_logo.png',
    'android/app/src/main/res/drawable-hdpi/launch_icon.png',
    'android/app/src/main/res/drawable-xhdpi/launch_logo.png',
    'android/app/src/main/res/drawable-xhdpi/launch_icon.png',
    'android/app/src/main/res/drawable-xxhdpi/launch_logo.png',
    'android/app/src/main/res/drawable-xxhdpi/launch_icon.png',
    'android/app/src/main/res/drawable-xxxhdpi/launch_logo.png',
    'android/app/src/main/res/drawable-xxxhdpi/launch_icon.png',
    'ios/Runner/Assets.xcassets/LaunchImage.imageset/LaunchImage.png',
    'ios/Runner/Assets.xcassets/LaunchImage.imageset/LaunchImage@2x.png',
    'ios/Runner/Assets.xcassets/LaunchImage.imageset/LaunchImage@3x.png',
  ];
  const logo = 'android/app/src/main/res/drawable-xxxhdpi/launch_logo.png';
  const icon = 'android/app/src/main/res/drawable-xxxhdpi/launch_icon.png';

  final temp = <Directory>[];
  Directory fresh() {
    final dir = Directory.systemTemp.createTempSync('launch_assets_');
    temp.add(dir);
    return dir;
  }

  tearDownAll(() {
    for (final dir in temp) {
      if (dir.existsSync()) dir.deleteSync(recursive: true);
    }
  });

  ProcessResult run(List<String> args, {String executable = 'python3'}) =>
      Process.runSync(
          executable, executable == 'python3' ? [tool, ...args] : args);

  Directory render(List<String> args) {
    final dir = fresh();
    final result = run([...args, '--out', dir.path]);
    expect(result.exitCode, 0, reason: '${result.stdout}${result.stderr}');
    return dir;
  }

  Uint8List bytes(Directory dir, String relative) =>
      File('${dir.path}/$relative').readAsBytesSync();

  bool same(List<int> a, List<int> b) {
    if (a.length != b.length) return false;
    for (var i = 0; i < a.length; i++) {
      if (a[i] != b[i]) return false;
    }
    return true;
  }

  group('defaults', () {
    test('with no input the tool writes the thirteen files and nothing else',
        () {
      final dir = render(const []);
      final written = dir
          .listSync(recursive: true)
          .whereType<File>()
          .map((f) => f.path.substring(dir.path.length + 1))
          .toList()
        ..sort();
      expect(written, [...files]..sort());
    }, skip: skipReason);

    test('with no input the output is exactly the template generator\'s', () {
      final launch = render(const []);
      final template = fresh();
      final r = Process.runSync('python3',
          ['tool/generate_template_assets.py', '--out', template.path]);
      expect(r.exitCode, 0, reason: '${r.stderr}');
      for (final file in files) {
        expect(same(bytes(launch, file), bytes(template, file)), isTrue,
            reason: '$file differs from the template generator output');
      }
    }, skip: skipReason);

    test('the neutral default has an empty wordmark band and says the 1x size',
        () {
      final dir = fresh();
      final result = run(['--out', dir.path]);
      expect(result.stdout as String,
          contains('size the LaunchImage image view 118x158'));
      final png = PngProbe.file('${dir.path}/$logo');
      final pixels = png.rgba();
      // below the mark (a square of png.width) and its gap nothing is drawn
      final bandStart = png.width + 64;
      var visibleInBand = 0;
      for (var y = bandStart; y < png.height; y++) {
        for (var x = 0; x < png.width; x++) {
          if (pixels[(y * png.width + x) * 4 + 3] != 0) visibleInBand++;
        }
      }
      expect(visibleInBand, 0);
    }, skip: skipReason);

    test('the tool and its wrapper name no merchant and carry no text literal',
        () {
      final py = File(tool).readAsStringSync();
      final sh = File('tool/generate_launch_assets.sh').readAsStringSync();
      // No Arabic-script letter written out, and the default wordmark is empty.
      final arabic = RegExp('[؀-ۿݐ-ݿﭐ-﷿ﹰ-﻿]');
      expect(arabic.hasMatch(py) || arabic.hasMatch(sh), isFalse,
          reason: 'a wordmark literal is back in the tool');
      expect(py, contains("'wordmark': ''"));
    });
  });

  group('inputs', () {
    test('a wordmark is baked under an unchanged mark, in white', () {
      final plain = render(const []);
      final marked = render(['--wordmark', 'Acme']);
      final a = PngProbe.file('${plain.path}/$logo');
      final b = PngProbe.file('${marked.path}/$logo');
      expect(b.width, a.width, reason: 'a short word does not widen the frame');
      expect(b.height, greaterThanOrEqualTo(a.height));
      final pa = a.rgba();
      final pb = b.rgba();
      final markRows = a.width * 4 * a.width; // the square mark region
      expect(same(pa.sublist(0, markRows), pb.sublist(0, markRows)), isTrue,
          reason: 'the mark must not move or change');
      var white = 0;
      for (var i = markRows; i < pb.length; i += 4) {
        if (pb[i + 3] == 0) continue;
        white++;
        expect(pb[i] == 255 && pb[i + 1] == 255 && pb[i + 2] == 255, isTrue,
            reason: 'the wordmark is white');
      }
      expect(white, greaterThan(200));
    }, skip: skipReason);

    test('a JSON file gives the same result as flags, and a flag wins', () {
      final dir = fresh();
      final config = File('${dir.path}/launch.json')
        ..writeAsStringSync(
            json.encode({'wordmark': 'Zeta', 'color': '#FFFFFF'}));
      final fromFlags = render(['--wordmark', 'Acme']);
      final fromFile = render(['--config', config.path]);
      final overridden =
          render(['--config', config.path, '--wordmark', 'Acme']);
      expect(same(bytes(fromFile, logo), bytes(fromFlags, logo)), isFalse,
          reason: 'Zeta is not Acme');
      expect(same(bytes(overridden, logo), bytes(fromFlags, logo)), isTrue,
          reason: 'the flag overrides the file');
      final onlyFile = File('${dir.path}/same.json')
        ..writeAsStringSync(json.encode({'wordmark': 'Acme'}));
      expect(
          same(bytes(render(['--config', onlyFile.path]), logo),
              bytes(fromFlags, logo)),
          isTrue);
    }, skip: skipReason);

    test('a colour recolours the built-in mark and a lower opacity dims it',
        () {
      final red = render(['--color', '#FF0000', '--opacity', '1']);
      final pixels = PngProbe.file('${red.path}/$icon').rgba();
      var visible = 0;
      var maxAlpha = 0;
      for (var i = 0; i < pixels.length; i += 4) {
        if (pixels[i + 3] == 0) continue;
        visible++;
        maxAlpha = pixels[i + 3] > maxAlpha ? pixels[i + 3] : maxAlpha;
        expect(pixels[i] == 255 && pixels[i + 1] == 0 && pixels[i + 2] == 0,
            isTrue,
            reason: 'every visible pixel is the requested colour');
      }
      expect(visible, greaterThan(1000));
      expect(maxAlpha, 255);
      final dimmed = render(const []);
      var dimmedMax = 0;
      final dp = PngProbe.file('${dimmed.path}/$icon').rgba();
      for (var i = 3; i < dp.length; i += 4) {
        dimmedMax = dp[i] > dimmedMax ? dp[i] : dimmedMax;
      }
      expect(dimmedMax, 235, reason: 'the default 0.92 opacity of frame one');
    }, skip: skipReason);

    test('Arabic text is shaped when Pillow has libraqm, refused otherwise',
        () {
      final raqm = Process.runSync('python3', [
            '-c',
            'from PIL import features; print(features.check("raqm"))'
          ]).stdout.toString().trim() ==
          'True';
      final dir = fresh();
      final result = run(['--wordmark', 'متجر', '--out', dir.path]);
      if (raqm) {
        expect(result.exitCode, 0, reason: '${result.stderr}');
        final png = PngProbe.file('${dir.path}/$logo');
        expect(png.height, greaterThanOrEqualTo(632));
      } else {
        expect(result.exitCode, 2);
        expect(result.stderr as String, contains('libraqm'));
      }
    }, skip: skipReason);

    test('a custom SVG mark needs rsvg-convert and says so when it is absent',
        () {
      final dir = fresh();
      final svg = File('${dir.path}/mark.svg')
        ..writeAsStringSync('<svg xmlns="http://www.w3.org/2000/svg" '
            'viewBox="0 0 10 10"><path fill="#FFFFFF" d="M0 0H10V10H0Z"/></svg>');
      final haveRsvg =
          Process.runSync('sh', ['-c', 'command -v rsvg-convert']).exitCode ==
              0;
      final result = run(['--mark', svg.path, '--out', '${dir.path}/out']);
      if (haveRsvg) {
        expect(result.exitCode, 0, reason: '${result.stderr}');
        expect(File('${dir.path}/out/$logo').existsSync(), isTrue);
      } else {
        expect(result.exitCode, 2);
        expect(result.stderr as String, contains('rsvg-convert'));
        expect(Directory('${dir.path}/out').existsSync(), isFalse,
            reason: 'nothing is written when the tool is missing');
      }
    }, skip: skipReason);
  });

  group('bad input is refused with exit 2 and a message', () {
    final cases = <String, List<String>>{
      'a colour that is not #RRGGBB': ['--color', 'red'],
      'an opacity above 1': ['--opacity', '2'],
      'an opacity that is not a number': ['--opacity', 'x'],
      'a missing font': ['--wordmark', 'Acme', '--font', '/nonexistent.ttf'],
      'a missing config file': ['--config', '/nonexistent.json'],
    };
    cases.forEach((name, args) {
      test(name, () {
        final dir = fresh();
        final result = run([...args, '--out', dir.path]);
        expect(result.exitCode, 2, reason: '${result.stdout}${result.stderr}');
        expect(result.stderr as String, contains('generate_launch_assets.py:'));
      }, skip: skipReason);
    });

    test('an unknown key in the JSON file', () {
      final dir = fresh();
      final config = File('${dir.path}/bad.json')
        ..writeAsStringSync('{"wordmarks": "x"}');
      final result = run(['--config', config.path, '--out', dir.path]);
      expect(result.exitCode, 2);
      expect(result.stderr as String, contains('unknown key'));
    }, skip: skipReason);
  });

  group('the shell wrapper', () {
    test('passes its arguments through and keeps the exit status', () {
      final dir = fresh();
      final ok = Process.runSync(
          'bash', ['tool/generate_launch_assets.sh', '--out', dir.path]);
      expect(ok.exitCode, 0, reason: '${ok.stdout}${ok.stderr}');
      expect(File('${dir.path}/$logo').existsSync(), isTrue);
      final bad = Process.runSync(
          'bash', ['tool/generate_launch_assets.sh', '--color', 'nope']);
      expect(bad.exitCode, 2);
    }, skip: skipReason);
  });
}
