import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

import '../../tool/merchant_generator/cli.dart';
import '../../tool/merchant_generator/generator.dart';
import 'mini_template.dart';
import 'special_files.dart';
import 'synthetic_merchants.dart';

// Second-review hardening of the command line: where output may go (F4, F5,
// F47), what a --report-json run promises (F9, F10, F46), what an error
// message may echo (F12, F44) and what the template and bundle readers refuse
// (F11, F45, F48). Everything uses fictional values.

class _Run {
  _Run(this.code, this.out, this.err);
  final int code;
  final String out;
  final String err;
  String get all => '$out$err';
}

void main() {
  late Directory tmp;
  late Directory template;
  late Directory bundle;
  late File manifest;

  _Run run(List<String> args, {List<GeneratorTransform>? transforms}) {
    final out = StringBuffer();
    final err = StringBuffer();
    final code = runGenerator(args,
        out: out, err: err, transforms: transforms ?? genericTransforms);
    return _Run(code, out.toString(), err.toString());
  }

  List<String> base(
          {String? out,
          String? zip,
          String? report,
          bool check = false,
          List<String> extra = const []}) =>
      [
        '--template-root',
        template.path,
        '--manifest',
        manifest.path,
        '--bundle',
        bundle.path,
        if (out != null) ...['--out', out],
        if (zip != null) ...['--zip', zip],
        if (report != null) ...['--report-json', report],
        if (check) '--check',
        ...extra,
      ];

  Map<String, Object?> readReport(String path) =>
      jsonDecode(File(path).readAsStringSync()) as Map<String, Object?>;

  List<String> codes(Map<String, Object?> report) => (report['issues'] as List)
      .map((i) => (i as Map)['code'] as String)
      .toList();

  setUp(() {
    tmp = Directory.systemTemp.createTempSync('gen_cli_out');
    template = Directory('${tmp.path}/template')..createSync();
    miniTemplate().writeTo(Directory('${template.path}/x'));
    Directory('${template.path}/x').renameSync('${template.path}_tmp');
    template.deleteSync(recursive: true);
    Directory('${template.path}_tmp').renameSync(template.path);
    File('${template.path}/tool/merchant_generator/template.json')
      ..createSync(recursive: true)
      ..writeAsStringSync(jsonEncode(miniDescriptorJson()));
    final acme = acmeMerchant();
    bundle = Directory('${tmp.path}/bundle')..createSync();
    acme.writeBundle(bundle);
    manifest = File('${tmp.path}/manifest.json')
      ..writeAsStringSync(jsonEncode(acme.manifest));
  });
  tearDown(() => tmp.deleteSync(recursive: true));

  group('an output path is resolved once and that path is what is written', () {
    test('<non-empty dir>/<missing>/.. is the non-empty dir (F4)', () {
      final ne = Directory('${tmp.path}/ne')..createSync();
      File('${ne.path}/pubspec.yaml').writeAsStringSync('precious');
      File('${ne.path}/keep.txt').writeAsStringSync('keep');
      final r = run(base(out: '${ne.path}/zzmissing/..'));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('not empty'));
      expect(File('${ne.path}/pubspec.yaml').readAsStringSync(), 'precious');
      expect(Directory('${ne.path}/zzmissing').existsSync(), isFalse);
      expect(ne.listSync().length, 2);
    });

    test('the same through a relative spelling and a link', () {
      if (Platform.isWindows) {
        return;
      }
      final ne = Directory('${tmp.path}/ne')..createSync();
      File('${ne.path}/keep.txt').writeAsStringSync('keep');
      Link('${tmp.path}/alias').createSync(ne.path);
      for (final target in [
        '${tmp.path}/alias/missing/..',
        '${ne.path}/a/b/../..',
        '${ne.path}/./',
      ]) {
        final r = run(base(out: target));
        expect(r.code, 2, reason: '$target ${r.all}');
        expect(ne.listSync().length, 1, reason: target);
      }
    });

    test('an empty directory spelled with a missing segment is filled', () {
      final empty = Directory('${tmp.path}/empty')..createSync();
      final r = run(base(out: '${empty.path}/missing/..'));
      expect(r.code, 0, reason: r.all);
      expect(File('${empty.path}/merchant-export.json').existsSync(), isTrue);
      expect(Directory('${empty.path}/missing').existsSync(), isFalse);
    });

    test('".." above the filesystem root stays at the root (F5)', () {
      if (Platform.isWindows) {
        return;
      }
      // Both spellings resolve to <tmp>/o on POSIX: '/..' is '/'.
      final target = '/../../..${tmp.path}/o';
      final r = run(base(out: target));
      expect(r.code, 0, reason: r.all);
      expect(r.err, isNot(contains('RangeError')));
      expect(File('${tmp.path}/o/merchant-export.json').existsSync(), isTrue);
    });

    test('more ".." than the working directory has levels (F5)', () {
      if (Platform.isWindows) {
        return;
      }
      final previous = Directory.current;
      Directory.current = tmp;
      try {
        final up = List.filled(60, '..').join('/');
        final r = run(base(out: '$up${tmp.path}/o2'));
        expect(r.code, 0, reason: r.all);
        expect(
            File('${tmp.path}/o2/merchant-export.json').existsSync(), isTrue);
      } finally {
        Directory.current = previous;
      }
    });

    test('the filesystem root itself is refused with a reason, not a crash',
        () {
      for (final target in ['/', '/..', '/../..']) {
        final r = run(base(out: target, check: true));
        expect(r.code, 2, reason: target);
        expect(r.err, isNot(contains('unexpected error')), reason: target);
        expect(r.err, contains('template'), reason: target);
      }
    });
  });

  group('outputs and inputs may not overlap (F47)', () {
    test('--report-json cannot overwrite the manifest', () {
      final before = manifest.readAsStringSync();
      final r = run(base(check: true, report: manifest.path));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('--report-json'));
      expect(r.err, contains('--manifest'));
      expect(manifest.readAsStringSync(), before);
    });

    test('--report-json inside the bundle, or on the denylist, is refused', () {
      final deny = File('${tmp.path}/deny.json')
        ..writeAsStringSync(jsonEncode(LegacyIdentityDenylist([
          DenylistEntry.fromPlain('other', 'api_host', 'hard', 'nobody.example')
        ]).toJson()));
      final before = deny.readAsStringSync();
      expect(
          run(base(check: true, report: '${bundle.path}/report.json')).code, 2);
      expect(File('${bundle.path}/report.json').existsSync(), isFalse);
      final r = run(base(
          check: true, report: deny.path, extra: ['--denylist', deny.path]));
      expect(r.code, 2, reason: r.all);
      expect(deny.readAsStringSync(), before);
    });

    test('--out cannot be, contain or lie inside an input', () {
      final inputs = {
        'bundle': bundle.path,
        'inside the bundle': '${bundle.path}/export',
        'the manifest': manifest.path,
        'the manifest as a directory': '${manifest.path}/export',
        'the folder holding the manifest and the bundle': tmp.path,
      };
      for (final e in inputs.entries) {
        final r = run(base(out: e.value));
        expect(r.code, 2, reason: '${e.key}: ${r.all}');
        expect(r.err, contains('--out'), reason: e.key);
      }
      expect(File('${bundle.path}/export/merchant-export.json').existsSync(),
          isFalse);
    });

    test('--zip cannot lie inside --out, nor --out inside the zip path (F47)',
        () {
      final r = run(base(out: '${tmp.path}/o2', zip: '${tmp.path}/o2/pkg.zip'));
      expect(r.code, 2, reason: r.all);
      expect(Directory('${tmp.path}/o2').existsSync(), isFalse);
      final r2 =
          run(base(out: '${tmp.path}/p.zip/out', zip: '${tmp.path}/p.zip'));
      expect(r2.code, 2, reason: r2.all);
      expect(File('${tmp.path}/p.zip').existsSync(), isFalse);
      // Equal paths too.
      expect(
          run(base(out: '${tmp.path}/same', zip: '${tmp.path}/same')).code, 2);
    });

    test('the report cannot be the ZIP, lie inside --out, or contain it', () {
      expect(
          run(base(
                  out: '${tmp.path}/o3',
                  zip: '${tmp.path}/pkg.zip',
                  report: '${tmp.path}/pkg.zip'))
              .code,
          2);
      expect(
          run(base(out: '${tmp.path}/o3', report: '${tmp.path}/o3/report.json'))
              .code,
          2);
      expect(
          run(base(out: '${tmp.path}/r.json/o', report: '${tmp.path}/r.json'))
              .code,
          2);
      expect(Directory('${tmp.path}/o3').existsSync(), isFalse);
    });

    test('--out cannot contain the template (it would also not be empty)', () {
      final r = run(base(out: tmp.path, check: true));
      expect(r.code, 2);
      expect(r.err, contains('template'));
    });

    test('disjoint outputs next to the inputs are fine', () {
      final r = run(base(
          out: '${tmp.path}/export',
          zip: '${tmp.path}/export.zip',
          report: '${tmp.path}/report.json'));
      expect(r.code, 0, reason: r.all);
      expect(readReport('${tmp.path}/report.json')['ok'], isTrue);
    });

    test('a message names the flag, never the path', () {
      final r = run(base(check: true, report: manifest.path));
      expect(r.err, isNot(contains(tmp.path)));
    });
  });

  group('nothing is left behind when the outputs cannot be written (F47)', () {
    test('a ZIP path that is a directory fails before the tree is written', () {
      Directory('${tmp.path}/pkg.zip').createSync();
      final r = run(base(out: '${tmp.path}/o', zip: '${tmp.path}/pkg.zip'));
      expect(r.code, 2, reason: r.all);
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
      // A retry with a usable ZIP path is not refused as "not empty".
      final retry = run(base(out: '${tmp.path}/o', zip: '${tmp.path}/ok.zip'));
      expect(retry.code, 0, reason: retry.all);
    });

    test('a ZIP whose parent is a file fails before the tree is written', () {
      File('${tmp.path}/afile').writeAsStringSync('x');
      final r = run(base(out: '${tmp.path}/o', zip: '${tmp.path}/afile/p.zip'));
      expect(r.code, 2, reason: r.all);
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a report path that is a directory fails before the tree is written',
        () {
      Directory('${tmp.path}/report.json').createSync();
      final r =
          run(base(out: '${tmp.path}/o', report: '${tmp.path}/report.json'));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('report'));
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    void explode(GenerationContext c) {
      // A name no file system accepts: every file sorted before it is written
      // first, so the failure comes in the middle of the tree.
      c.out.write('zz/${'x' * 300}', [1]);
    }

    test('a failure in the middle of the tree removes what the run created',
        () {
      final r = run(
          base(
              out: '${tmp.path}/new/deep/o',
              zip: '${tmp.path}/zips/pkg.zip',
              report: '${tmp.path}/report.json'),
          transforms: [...genericTransforms, explode]);
      expect(r.code, 2, reason: r.all);
      expect(Directory('${tmp.path}/new').existsSync(), isFalse,
          reason: 'directories this run created are removed');
      expect(Directory('${tmp.path}/zips').existsSync(), isFalse);
      expect(File('${tmp.path}/zips/pkg.zip').existsSync(), isFalse);
      final j = readReport('${tmp.path}/report.json');
      expect(j['ok'], isFalse);
      expect(codes(j), contains('output_write_failed'));
      // The retry is not refused as "not empty".
      final retry = run(
          base(out: '${tmp.path}/new/deep/o', zip: '${tmp.path}/zips/pkg.zip'));
      expect(retry.code, 0, reason: retry.all);
    });

    test('an existing empty directory stays, emptied again', () {
      final empty = Directory('${tmp.path}/empty')..createSync();
      final r = run(base(out: empty.path),
          transforms: [...genericTransforms, explode]);
      expect(r.code, 2, reason: r.all);
      expect(empty.existsSync(), isTrue);
      expect(empty.listSync(), isEmpty);
    });

    test('a ZIP that existed before is not damaged by a failed run', () {
      final zip = File('${tmp.path}/pkg.zip')..writeAsStringSync('previous');
      final r = run(base(out: '${tmp.path}/o', zip: zip.path),
          transforms: [...genericTransforms, explode]);
      expect(r.code, 2, reason: r.all);
      expect(zip.readAsStringSync(), 'previous');
    });

    test('a report that cannot be written at the end removes the outputs', () {
      // The folder of the report is swapped for a file while the generator
      // runs, after the up-front check passed.
      void breakReportFolder(GenerationContext c) {
        Directory('${tmp.path}/rep').deleteSync(recursive: true);
        File('${tmp.path}/rep').writeAsStringSync('now a file');
      }

      final r = run(
          base(
              out: '${tmp.path}/new/o',
              zip: '${tmp.path}/zips/pkg.zip',
              report: '${tmp.path}/rep/report.json'),
          transforms: [...genericTransforms, breakReportFolder]);
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('cannot write the report'));
      expect(Directory('${tmp.path}/new').existsSync(), isFalse);
      expect(Directory('${tmp.path}/zips').existsSync(), isFalse);
      expect(r.out, isNot(contains('source tree')),
          reason: 'a run that failed does not announce its outputs');
    });

    test('no temporary file stays next to a written ZIP or report', () {
      final r = run(base(
          out: '${tmp.path}/o',
          zip: '${tmp.path}/z/pkg.zip',
          report: '${tmp.path}/rep/report.json'));
      expect(r.code, 0, reason: r.all);
      String name(FileSystemEntity e) => e.path.split('/').last;
      expect(Directory('${tmp.path}/z').listSync().map(name), ['pkg.zip']);
      expect(
          Directory('${tmp.path}/rep').listSync().map(name), ['report.json']);
    });
  });

  group('--report-json always says what the run did (F9, F10, F46)', () {
    test('a report that cannot be written is exit 2, with or without --check',
        () {
      Directory('${tmp.path}/report.json').createSync();
      for (final check in [true, false]) {
        final r = run(base(
            out: check ? null : '${tmp.path}/o',
            check: check,
            report: '${tmp.path}/report.json'));
        expect(r.code, 2, reason: 'check=$check ${r.all}');
        expect(r.err, contains('report'));
      }
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    final stageFailures = <String, void Function()>{
      'bundle_missing': () => bundle.deleteSync(recursive: true),
      'manifest_unreadable': () => manifest.deleteSync(),
      'template_descriptor_missing': () =>
          File('${template.path}/tool/merchant_generator/template.json')
              .deleteSync(),
      'template_descriptor_malformed': () =>
          File('${template.path}/tool/merchant_generator/template.json')
              .writeAsStringSync('{"schema": 7}'),
    };
    for (final entry in stageFailures.entries) {
      test('a stale ok:true report never survives: ${entry.key}', () {
        final report = '${tmp.path}/report.json';
        expect(run(base(check: true, report: report)).code, 0);
        final stale = readReport(report);
        expect(stale['ok'], isTrue);
        expect(stale['source_tree_sha256'], isNotNull);
        entry.value();
        final r = run(base(check: true, report: report));
        expect(r.code, 2, reason: r.all);
        final j = readReport(report);
        expect(j['ok'], isFalse);
        expect(j['source_tree_sha256'], isNull);
        expect(j['file_count'], isNull);
        expect(codes(j), [entry.key]);
      });
    }

    test('a crash leaves no report at all, not the old one', () {
      final report = '${tmp.path}/report.json';
      expect(run(base(check: true, report: report)).code, 0);
      expect(File(report).existsSync(), isTrue);
      void crash(GenerationContext c) => throw RangeError('boom');
      final r = run(base(check: true, report: report),
          transforms: [...genericTransforms, crash]);
      expect(r.code, 2);
      expect(r.err, contains('unexpected error'));
      expect(File(report).existsSync(), isFalse,
          reason: 'the stale ok:true report was deleted before the run began');
    });

    test('a malformed denylist, a link and a pipe in the bundle', () async {
      final report = '${tmp.path}/report.json';
      // malformed denylist
      final bad = File('${tmp.path}/bad.json')..writeAsStringSync('[1]');
      File(report).writeAsStringSync('{"ok":true}');
      var r = run(
          base(check: true, report: report, extra: ['--denylist', bad.path]));
      expect(r.code, 2);
      expect(readReport(report)['ok'], isFalse);
      expect(codes(readReport(report)), ['denylist_malformed']);
      // unreadable denylist
      File(report).writeAsStringSync('{"ok":true}');
      r = run(base(
          check: true,
          report: report,
          extra: ['--denylist', '${tmp.path}/none.json']));
      expect(r.code, 2);
      expect(codes(readReport(report)), ['denylist_unreadable']);
      // a link in the bundle
      if (!Platform.isWindows) {
        Link('${bundle.path}/branding/escape').createSync('/etc/hostname');
        File(report).writeAsStringSync('{"ok":true}');
        r = run(base(check: true, report: report));
        expect(r.code, 2);
        expect(codes(readReport(report)), ['bundle_link']);
        Link('${bundle.path}/branding/escape').deleteSync();
      }
      // a named pipe in the bundle
      final fifo = await Fifo.create('${bundle.path}/branding/pipe');
      if (fifo != null) {
        addTearDown(fifo.dispose);
        File(report).writeAsStringSync('{"ok":true}');
        r = run(base(check: true, report: report));
        expect(r.code, 2, reason: r.all);
        expect(codes(readReport(report)), ['bundle_special_file']);
        expect(r.err, contains('not a regular file'));
        expect(await fifo.wasOpened(), isFalse);
      }
    });

    test('a bad flag after --report-json still produces the report', () {
      final report = '${tmp.path}/report.json';
      File(report).writeAsStringSync('{"ok":true}');
      final r = run([...base(check: true, report: report), '--bogus']);
      expect(r.code, 2);
      final j = readReport(report);
      expect(j['ok'], isFalse);
      expect(codes(j), ['usage_error']);
    });

    test('a missing required flag too', () {
      final report = '${tmp.path}/report.json';
      File(report).writeAsStringSync('{"ok":true}');
      final r = run([
        '--template-root',
        template.path,
        '--report-json',
        report,
        '--check',
      ]);
      expect(r.code, 2);
      expect(codes(readReport(report)), ['usage_error']);
    });

    test('a refused output path writes the report with its own code', () {
      final report = '${tmp.path}/report.json';
      File(report).writeAsStringSync('{"ok":true}');
      final r = run(base(out: '${template.path}/out', report: report));
      expect(r.code, 2);
      expect(codes(readReport(report)), ['output_path_refused']);
    });

    test('a refused REPORT path is neither written nor deleted', () {
      final stale = File('${template.path}/report.json')
        ..writeAsStringSync('{"ok":true}');
      final r = run(base(check: true, report: stale.path));
      expect(r.code, 2);
      expect(stale.readAsStringSync(), '{"ok":true}');
    });

    test('--check says so: ok means "valid", not "a package exists"', () {
      final report = '${tmp.path}/report.json';
      run(base(check: true, report: report));
      expect(readReport(report)['checked_only'], isTrue);
      run(base(out: '${tmp.path}/o', report: report));
      expect(readReport(report)['checked_only'], isFalse);
      expect(readReport(report)['ok'], isTrue);
    });

    test('the report of an early stop carries no value the operator typed', () {
      final report = '${tmp.path}/report.json';
      run(base(
          check: true,
          report: report,
          extra: ['--denylist', '${tmp.path}/zorblax.json']));
      final text = File(report).readAsStringSync();
      expect(text, isNot(contains('zorblax')));
      expect(text, isNot(contains(tmp.path)));
      expect(readReport(report)['legacy_denylist_applied'], isFalse);
    });
  });

  group('error messages are withheld and capped like every other (F12, F44)',
      () {
    File denylist() => File('${tmp.path}/deny.json')
      ..writeAsStringSync(jsonEncode(LegacyIdentityDenylist([
        DenylistEntry.fromPlain('old_word', 'brand_name', 'hard', 'zorblax')
      ]).toJson()));

    void expectWithheld(_Run r, String reason) {
      expect(r.code, 2, reason: '$reason ${r.all}');
      expect(r.all.toLowerCase(), isNot(contains('zorblax')), reason: reason);
      expect(r.err, contains('old_word'), reason: reason);
    }

    test('a bundle symbolic link named after a denylisted word', () {
      if (Platform.isWindows) {
        return;
      }
      Link('${bundle.path}/branding/zorblax_link').createSync('/etc/hostname');
      expectWithheld(
          run(base(check: true, extra: ['--denylist', denylist().path])),
          'link');
    });

    test('a bundle file name with a backslash', () {
      if (Platform.isWindows) {
        return;
      }
      File('${bundle.path}/branding\\zorblax.png').writeAsBytesSync([1, 2, 3]);
      expectWithheld(
          run(base(check: true, extra: ['--denylist', denylist().path])),
          'backslash');
    });

    test('an oversized bundle file', () {
      File('${bundle.path}/branding/zorblax_big.bin')
          .writeAsBytesSync(List.filled(8 * 1024 * 1024 + 1, 0));
      expectWithheld(
          run(base(check: true, extra: ['--denylist', denylist().path])),
          'oversize');
    });

    test('a bundle directory path that contains the word', () {
      final r = run([
        '--template-root',
        template.path,
        '--manifest',
        manifest.path,
        '--bundle',
        '${tmp.path}/zorblax_dir/nonexistent',
        '--check',
        '--denylist',
        denylist().path,
      ]);
      expectWithheld(r, 'directory');
    });

    test('a template file path that contains the word', () async {
      final fifo = await Fifo.create('${template.path}/lib/zorblax_pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      addTearDown(fifo.dispose);
      expectWithheld(
          run(base(check: true, extra: ['--denylist', denylist().path])),
          'template');
    });

    test('a long name is cut to 80 characters with an ellipsis', () {
      final long = '${'n' * 200}.bin';
      File('${bundle.path}/branding/$long')
          .writeAsBytesSync(List.filled(8 * 1024 * 1024 + 1, 0));
      final r = run(base(check: true));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('...'));
      expect(r.err, isNot(contains('n' * 100)));
      // the name part (after the folder) is what is cut
      expect(r.err, contains('branding/${'n' * 60}'));
    });

    test('the success lines are filtered too', () {
      final r = run(base(
          out: '${tmp.path}/zorblax_out',
          zip: '${tmp.path}/zorblax.zip',
          extra: ['--denylist', denylist().path]));
      expect(r.code, 0, reason: r.all);
      expect(r.all.toLowerCase(), isNot(contains('zorblax')));
    });

    test('an unexpected argument is not echoed, a flag-shaped one is', () {
      final plain = run([...base(check: true), 'zorblax-secret-value']);
      expect(plain.code, 2);
      expect(plain.all, isNot(contains('zorblax')));
      final flag = run([...base(check: true), '--bogus']);
      expect(flag.err, contains('--bogus'));
    });

    test('a short name is echoed whole', () {
      File('${bundle.path}/branding/big.bin')
          .writeAsBytesSync(List.filled(8 * 1024 * 1024 + 1, 0));
      final r = run(base(check: true));
      expect(r.err, contains('branding/big.bin'));
      expect(r.err, isNot(contains('...')));
    });

    test('the denylist is loaded before the bundle: its own errors win', () {
      // A broken denylist and a broken bundle: the denylist is reported, so
      // the bundle messages can never have been printed unfiltered first.
      final bad = File('${tmp.path}/bad.json')..writeAsStringSync('[1]');
      Link('${bundle.path}/branding/escape').createSync('/etc/hostname');
      final r = run(base(check: true, extra: ['--denylist', bad.path]));
      expect(r.code, 2);
      expect(r.err, contains('denylist'));
      expect(r.err, isNot(contains('symbolic link')));
    });
  });

  group('only regular files are read (F11, F45)', () {
    test('a socket in the bundle is refused', () async {
      final server = await bindUnixSocket('${bundle.path}/branding/s.sock');
      if (server == null) {
        markTestSkipped('unix domain sockets are not available');
        return;
      }
      addTearDown(server.close);
      final r = run(base(check: true));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('not a regular file'));
    });

    test('a named pipe in the template, where the export would carry a file',
        () async {
      final fifo = await Fifo.create('${template.path}/lib/zz_pipe');
      if (fifo == null) {
        markTestSkipped('mkfifo is not available');
        return;
      }
      addTearDown(fifo.dispose);
      final r = run(base(check: true));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('not a regular file'));
      expect(await fifo.wasOpened(), isFalse);
    });
  });

  group('the template reader (F48)', () {
    bool gitAvailable() {
      try {
        return Process.runSync('git', ['--version']).exitCode == 0;
      } on ProcessException {
        return false;
      }
    }

    void git(List<String> args) {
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
          workingDirectory: template.path);
      expect(r.exitCode, 0, reason: '${r.stderr}');
    }

    test('a directory replaced by a link to outside content is refused', () {
      if (!gitAvailable() || Platform.isWindows) {
        markTestSkipped('git or symbolic links are not available');
        return;
      }
      git(['init', '-q']);
      git(['add', '.']);
      git(['commit', '-q', '-m', 'seed']);
      final outside = Directory('${tmp.path}/outside_copy')..createSync();
      File('${outside.path}/main.dart')
          .writeAsStringSync('// content from outside the checkout');
      Directory('${template.path}/lib').deleteSync(recursive: true);
      Link('${template.path}/lib').createSync(outside.path);
      final r = run(base(check: true));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('lib/main.dart'));
      expect(r.err, isNot(contains('outside_copy')));
    });

    test('a tracked name with a backslash is named, not an ArgumentError', () {
      if (!gitAvailable() || Platform.isWindows) {
        markTestSkipped('git is not available');
        return;
      }
      File('${template.path}/lib/a\\b.dart').writeAsStringSync('x');
      git(['init', '-q']);
      git(['add', '.']);
      final r = run(base(check: true));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains(r'lib/a\b.dart'));
      expect(r.err, isNot(contains('unexpected error')));
    });

    test('a dirty work tree is reported as a warning, in the output and report',
        () {
      if (!gitAvailable()) {
        markTestSkipped('git is not available');
        return;
      }
      git(['init', '-q']);
      git(['add', '.']);
      git(['commit', '-q', '-m', 'seed']);
      final report = '${tmp.path}/report.json';
      var r = run(base(check: true, report: report));
      expect(r.code, 0, reason: r.all);
      expect(codes(readReport(report)), isNot(contains('template_dirty')));

      File('${template.path}/lib/main.dart').writeAsStringSync('// changed');
      File('${template.path}/lib/untracked.dart').writeAsStringSync('// new');
      r = run(base(check: true, report: report));
      expect(r.code, 0, reason: r.all);
      expect(r.out, contains('template_dirty'));
      final j = readReport(report);
      expect(j['ok'], isTrue);
      final dirty = (j['issues'] as List)
          .cast<Map>()
          .singleWhere((i) => i['code'] == 'template_dirty');
      expect(dirty['severity'], 'warning');
      expect(dirty['message'], contains('lib/main.dart'));
    });

    test('merchant-export.json never records a commit or a dirty flag', () {
      if (!gitAvailable()) {
        markTestSkipped('git is not available');
        return;
      }
      git(['init', '-q']);
      git(['add', '.']);
      git(['commit', '-q', '-m', 'seed']);
      final clean = run(base(out: '${tmp.path}/clean'));
      expect(clean.code, 0, reason: clean.all);
      File('${template.path}/lib/untracked.dart').writeAsStringSync('// new');
      final dirty = run(base(out: '${tmp.path}/dirty'));
      expect(dirty.code, 0, reason: dirty.all);
      expect(File('${tmp.path}/dirty/merchant-export.json').readAsStringSync(),
          File('${tmp.path}/clean/merchant-export.json').readAsStringSync());
    });
  });
}
