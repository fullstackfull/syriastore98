import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/cli.dart';
import '../../tool/merchant_generator/generator.dart';
import 'mini_template.dart';
import 'special_files.dart';
import 'synthetic_merchants.dart';

// tool/verify_merchant_export.dart as a process: the exit codes and what it
// does with an entry that is not a regular file (F11, F45).

Future<ProcessResult?> _verify(Directory export) async {
  try {
    return await Process.run(
            'dart', ['run', 'tool/verify_merchant_export.dart', export.path])
        .timeout(const Duration(seconds: 120));
  } on ProcessException {
    return null;
  }
}

void main() {
  late Directory tmp;
  late Directory export;

  setUp(() {
    tmp = Directory.systemTemp.createTempSync('verify_tool');
    final template = Directory('${tmp.path}/template')..createSync();
    miniTemplate().writeTo(Directory('${template.path}/x'));
    Directory('${template.path}/x').renameSync('${template.path}_tmp');
    template.deleteSync(recursive: true);
    Directory('${template.path}_tmp').renameSync(template.path);
    File('${template.path}/tool/merchant_generator/template.json')
      ..createSync(recursive: true)
      ..writeAsStringSync(jsonEncode(miniDescriptorJson()));
    final acme = acmeMerchant();
    final bundle = Directory('${tmp.path}/bundle')..createSync();
    acme.writeBundle(bundle);
    final manifest = File('${tmp.path}/manifest.json')
      ..writeAsStringSync(jsonEncode(acme.manifest));
    export = Directory('${tmp.path}/export');
    final log = StringBuffer();
    final code = runGenerator([
      '--template-root',
      template.path,
      '--manifest',
      manifest.path,
      '--bundle',
      bundle.path,
      '--out',
      export.path,
    ], out: log, err: log, transforms: genericTransforms);
    expect(code, 0, reason: log.toString());
  });
  tearDown(() => tmp.deleteSync(recursive: true));

  test('an untouched export verifies', () async {
    final r = await _verify(export);
    if (r == null) {
      markTestSkipped('dart is not on the PATH');
      return;
    }
    expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
    expect('${r.stdout}', contains('verified:'));
  });

  test('a named pipe in the export is refused by name and never opened',
      () async {
    final fifo = await Fifo.create('${export.path}/lib/zz_pipe');
    if (fifo == null) {
      markTestSkipped('mkfifo is not available');
      return;
    }
    addTearDown(fifo.dispose);
    final r = await _verify(export);
    if (r == null) {
      markTestSkipped('dart is not on the PATH');
      return;
    }
    expect(r.exitCode, 2, reason: '${r.stdout}${r.stderr}');
    expect('${r.stderr}', contains('lib/zz_pipe'));
    expect('${r.stderr}', contains('not a regular file'));
    expect(await fifo.wasOpened(), isFalse);
  });

  test('a file added after generation is still a hash mismatch (exit 1)',
      () async {
    File('${export.path}/lib/added.dart').writeAsStringSync('// added');
    final r = await _verify(export);
    if (r == null) {
      markTestSkipped('dart is not on the PATH');
      return;
    }
    expect(r.exitCode, 1, reason: '${r.stdout}${r.stderr}');
    expect('${r.stdout}', contains('export_tree_hash_mismatch'));
  });
}
