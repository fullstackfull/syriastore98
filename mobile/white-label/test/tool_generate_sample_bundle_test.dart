import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../tool/merchant_generator/asset_slots.dart';
import '../tool/merchant_generator/sample_bundle.dart';

/// `tool/generate_sample_bundle.dart` writes the synthetic merchant's artwork
/// to disk so a pipeline can generate, verify and **build** a merchant export
/// instead of only the template (OI-058). The bundle is art, never identity:
/// one flat colour per file, the exact sizes the platforms need.
void main() {
  late Directory tmp;
  late String script;

  setUp(() {
    tmp = Directory.systemTemp.createTempSync('sample_bundle');
    script =
        '${Directory.current.absolute.path}/tool/generate_sample_bundle.dart';
  });
  tearDown(() => tmp.deleteSync(recursive: true));

  Future<ProcessResult> run(List<String> args) =>
      Process.run('dart', ['run', script, ...args]);

  List<String> filesIn(Directory dir) => dir
      .listSync(recursive: true)
      .whereType<File>()
      .map((f) => f.path.substring(dir.path.length + 1))
      .toList()
    ..sort();

  test('it writes every asset slot the committed manifest names', () async {
    final out = '${tmp.path}/bundle';
    final r = await run(['--out', out]);
    expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');

    final written = filesIn(Directory(out));
    final manifest = jsonDecode(
        File('test/fixtures/manifests/acme.manifest.json')
            .readAsStringSync()) as Map<String, Object?>;
    final assets = ((manifest['branding'] as Map)['assets'] as Map)
        .values
        .whereType<String>();
    for (final slot in assets) {
      final direct = written.contains(slot);
      final directory = written.any((p) => p.startsWith('$slot/'));
      expect(direct || directory, isTrue, reason: 'nothing written for $slot');
    }
    // The Firebase client files the manifest points at are copied in from the
    // committed fixtures, so the generator has everything it needs.
    expect(written, contains('firebase/google-services.json'));
    expect(written, contains('firebase/GoogleService-Info.plist'));
    expect(r.stdout, contains('file(s) to'));
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('every file of a directory slot has the size the platform wants',
      () async {
    final out = '${tmp.path}/bundle';
    expect((await run(['--out', out])).exitCode, 0);
    final branding = brandingSet(1, onboarding: true);
    for (final slot in assetSlots.values) {
      final declared = branding.slots[slot.name];
      if (declared is! String) continue;
      for (final file in slot.files) {
        final path = slot.isDirectory
            ? '$out/$declared/${file.relativePath}'
            : '$out/$declared';
        final bytes = File(path).readAsBytesSync();
        expect(bytes, isNotEmpty, reason: path);
        if (file.width != null) {
          // IHDR: width and height are the two 32-bit numbers after the
          // signature and the chunk header.
          final width =
              bytes[16] << 24 | bytes[17] << 16 | bytes[18] << 8 | bytes[19];
          final height =
              bytes[20] << 24 | bytes[21] << 16 | bytes[22] << 8 | bytes[23];
          expect(width, file.width, reason: '$path width');
          expect(height, file.height, reason: '$path height');
        }
      }
    }
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('two runs write byte-identical bundles; a seed changes the pixels',
      () async {
    final a = '${tmp.path}/a';
    final b = '${tmp.path}/b';
    final c = '${tmp.path}/c';
    expect((await run(['--out', a])).exitCode, 0);
    expect((await run(['--out', b])).exitCode, 0);
    expect((await run(['--out', c, '--seed', '7'])).exitCode, 0);

    expect(filesIn(Directory(a)), filesIn(Directory(b)));
    for (final path in filesIn(Directory(a))) {
      expect(File('$a/$path').readAsBytesSync(),
          File('$b/$path').readAsBytesSync(),
          reason: '$path differs between two runs');
    }
    expect(File('$a/branding/logo.png').readAsBytesSync(),
        isNot(File('$c/branding/logo.png').readAsBytesSync()),
        reason: 'another seed is another merchant\'s art');
  }, timeout: const Timeout(Duration(minutes: 4)));

  test('a non-empty output is refused unless --force', () async {
    final out = '${tmp.path}/bundle';
    expect((await run(['--out', out])).exitCode, 0);
    final again = await run(['--out', out]);
    expect(again.exitCode, 2);
    expect(again.stderr, contains('not empty'));
    expect((await run(['--out', out, '--force'])).exitCode, 0);
  }, timeout: const Timeout(Duration(minutes: 4)));

  test('usage errors and unreadable inputs are exit 2', () async {
    expect((await run([])).exitCode, 2);
    expect((await run(['--out'])).exitCode, 2);
    expect(
        (await run(['--out', '${tmp.path}/x', '--seed', 'abc'])).exitCode, 2);
    expect(
        (await run(['--out', '${tmp.path}/x', '--seed', '999'])).exitCode, 2);
    expect((await run(['--bogus'])).exitCode, 2);
    expect(
        (await run([
          '--out',
          '${tmp.path}/x',
          '--manifest',
          '${tmp.path}/none.json'
        ]))
            .exitCode,
        2);
    final notJson = File('${tmp.path}/bad.json')..writeAsStringSync('nope');
    expect(
        (await run(['--out', '${tmp.path}/y', '--manifest', notJson.path]))
            .exitCode,
        2);
    expect(
        (await run([
          '--out',
          '${tmp.path}/z',
          '--firebase',
          '${tmp.path}/missing'
        ]))
            .exitCode,
        2,
        reason: 'the Firebase fixtures the manifest points at must exist');
  }, timeout: const Timeout(Duration(minutes: 5)));

  test('a manifest naming an asset path the builder cannot write is refused',
      () async {
    final manifest = jsonDecode(
        File('test/fixtures/manifests/acme.manifest.json')
            .readAsStringSync()) as Map<String, Object?>;
    ((manifest['branding'] as Map)['assets'] as Map)['app_logo'] =
        'branding/not_written.png';
    final file = File('${tmp.path}/edited.json')
      ..writeAsStringSync(jsonEncode(manifest));
    final r =
        await run(['--out', '${tmp.path}/bundle', '--manifest', file.path]);
    expect(r.exitCode, 2);
    expect(r.stderr, contains('does not'));
  }, timeout: const Timeout(Duration(minutes: 3)));

  test('the art carries no merchant identity: it is flat colour and a path',
      () async {
    final out = '${tmp.path}/bundle';
    expect((await run(['--out', out])).exitCode, 0);
    final svg = File('$out/branding/launch_mark.svg').readAsStringSync();
    expect(svg, contains('<path'));
    expect(svg.toLowerCase(), isNot(contains('script')));
    // The SVG namespace is the only URL allowed: nothing is fetched, linked
    // or referenced from outside the file.
    final withoutNamespace =
        svg.toLowerCase().replaceAll('http://www.w3.org/2000/svg', '');
    for (final outside in const ['http', 'href', '<image', '<use', 'url(']) {
      expect(withoutNamespace, isNot(contains(outside)), reason: outside);
    }
    // A PNG of one flat colour has no text chunk and no metadata.
    final logo = File('$out/branding/logo.png').readAsBytesSync();
    final text = String.fromCharCodes(logo);
    for (final chunk in const ['tEXt', 'iTXt', 'zTXt', 'eXIf', 'tIME']) {
      expect(text, isNot(contains(chunk)), reason: chunk);
    }
  }, timeout: const Timeout(Duration(minutes: 3)));
}
