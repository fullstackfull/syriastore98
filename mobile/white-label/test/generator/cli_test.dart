import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

import '../../tool/merchant_generator/cli.dart';
import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import 'mini_template.dart';
import 'synthetic_merchants.dart';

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

  _Run run(List<String> args) {
    final out = StringBuffer();
    final err = StringBuffer();
    final code =
        runGenerator(args, out: out, err: err, transforms: genericTransforms);
    return _Run(code, out.toString(), err.toString());
  }

  List<String> base(
          {String? out, String? zip, List<String> extra = const []}) =>
      [
        '--template-root',
        template.path,
        '--manifest',
        manifest.path,
        '--bundle',
        bundle.path,
        if (out != null) ...['--out', out],
        if (zip != null) ...['--zip', zip],
        ...extra,
      ];

  setUp(() {
    tmp = Directory.systemTemp.createTempSync('gen_cli');
    template = Directory('${tmp.path}/template')..createSync();
    miniTemplate().writeTo(Directory('${template.path}/x'));
    // writeTo needs an empty target; flatten the sample into the template root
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

  String templateFingerprint() {
    final paths = template
        .listSync(recursive: true)
        .whereType<File>()
        .map((f) => f.path.substring(template.path.length + 1))
        .toList()
      ..sort();
    return FileTree.read(template, paths).contentHash();
  }

  group('a successful run', () {
    test('writes the source tree and a ZIP, and leaves the template alone', () {
      final before = templateFingerprint();
      final out = '${tmp.path}/out';
      final zip = '${tmp.path}/pkg/acme.zip';
      final r = run(base(out: out, zip: zip));
      expect(r.code, 0, reason: r.all);
      expect(File('$out/merchant-export.json').existsSync(), isTrue);
      expect(
          File('$out/white_label/merchant.defines.json').existsSync(), isTrue);
      expect(File(zip).lengthSync(), greaterThan(100));
      expect(templateFingerprint(), before);
    });

    test('--check validates and writes nothing', () {
      final out = '${tmp.path}/out';
      final r = run(base(out: out, extra: ['--check']));
      expect(r.code, 0, reason: r.all);
      expect(Directory(out).existsSync(), isFalse);
      expect(r.out, contains('nothing written'));
    });

    test('--check needs no --out', () {
      expect(run(base(extra: ['--check'])).code, 0);
    });

    test('two runs write identical trees and identical archives', () {
      final a = run(base(out: '${tmp.path}/a', zip: '${tmp.path}/a.zip'));
      final b = run(base(out: '${tmp.path}/b', zip: '${tmp.path}/b.zip'));
      expect(a.code, 0);
      expect(b.code, 0);
      List<String> files(String d) => Directory(d)
          .listSync(recursive: true)
          .whereType<File>()
          .map((f) => f.path.substring(d.length))
          .toList()
        ..sort();
      expect(files('${tmp.path}/b'), files('${tmp.path}/a'));
      for (final f in files('${tmp.path}/a')) {
        expect(File('${tmp.path}/b$f').readAsBytesSync(),
            File('${tmp.path}/a$f').readAsBytesSync(),
            reason: f);
      }
      expect(File('${tmp.path}/b.zip').readAsBytesSync(),
          File('${tmp.path}/a.zip').readAsBytesSync());
    });

    test('says so when no denylist is available instead of skipping silently',
        () {
      final r = run(base(extra: ['--check']));
      expect(r.out, contains('denylist'));
    });
  });

  group('usage errors', () {
    test('missing manifest or bundle', () {
      expect(run(['--out', '${tmp.path}/o']).code, 2);
      expect(
          run(['--manifest', manifest.path, '--out', '${tmp.path}/o']).code, 2);
    });

    test('--out is required unless --check', () {
      expect(run(base()).code, 2);
    });

    test('unknown flag, and a flag without its value', () {
      expect(run([...base(out: '${tmp.path}/o'), '--bogus']).code, 2);
      expect(run(['--manifest']).code, 2);
    });

    test('--help prints the usage and succeeds', () {
      final r = run(['--help']);
      expect(r.code, 0);
      expect(r.out, contains('--manifest'));
    });
  });

  group('refusals leave nothing behind', () {
    test('an output directory inside the template', () {
      final before = templateFingerprint();
      for (final target in [
        template.path,
        '${template.path}/out',
        '${template.path}/lib/deep/er',
      ]) {
        final r = run(base(out: target));
        expect(r.code, 2, reason: target);
        expect(r.err, contains('inside the template'));
      }
      expect(templateFingerprint(), before);
    });

    test('a ZIP path inside the template', () {
      final r = run(base(out: '${tmp.path}/o', zip: '${template.path}/x.zip'));
      expect(r.code, 2);
      expect(File('${template.path}/x.zip').existsSync(), isFalse);
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a symbolic link to the template does not hide an output inside it',
        () {
      if (Platform.isWindows) {
        return;
      }
      final link = Link('${tmp.path}/alias')..createSync(template.path);
      final r = run(base(out: '${link.path}/out'));
      expect(r.code, 2);
      expect(Directory('${template.path}/out').existsSync(), isFalse);
    });

    test('a ".." after a missing directory cannot hide a path in the template',
        () {
      final before = templateFingerprint();
      final previous = Directory.current;
      Directory.current = tmp;
      try {
        for (final target in [
          'missing/../template/inside',
          'a/b/../../template/inside',
          './template/./inside',
          'template/../template/inside/',
        ]) {
          final r = run(base(out: target));
          expect(r.code, 2, reason: '$target ${r.all}');
          expect(r.err, contains('inside the template'), reason: target);
        }
        final z =
            run(base(zip: 'missing/../template/x.zip', extra: ['--check']));
        expect(z.code, 2);
      } finally {
        Directory.current = previous;
      }
      expect(Directory('${tmp.path}/missing').existsSync(), isFalse);
      expect(Directory('${tmp.path}/a').existsSync(), isFalse);
      expect(templateFingerprint(), before);
    });

    test('a dangling symbolic link in an output path is refused', () {
      if (Platform.isWindows) {
        return;
      }
      Link('${tmp.path}/dangling').createSync('${tmp.path}/nowhere');
      final r = run(base(out: '${tmp.path}/dangling/out'));
      expect(r.code, 2, reason: r.all);
      expect(Directory('${tmp.path}/nowhere').existsSync(), isFalse);
    });

    test('a non-empty output directory is not touched', () {
      final out = Directory('${tmp.path}/out')..createSync();
      File('${out.path}/keep.txt').writeAsStringSync('mine');
      final r = run(base(out: out.path));
      expect(r.code, 2);
      expect(File('${out.path}/keep.txt').readAsStringSync(), 'mine');
      expect(out.listSync().length, 1);
    });
  });

  group('bad inputs', () {
    test('a manifest that is not JSON', () {
      manifest.writeAsStringSync('{ nope');
      final r = run(base(out: '${tmp.path}/o'));
      expect(r.code, 1);
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a manifest that does not exist', () {
      manifest.deleteSync();
      expect(run(base(out: '${tmp.path}/o')).code, 2);
    });

    test('an invalid manifest prints its issues and writes nothing', () {
      final m = acmeMerchant().manifestCopy();
      (m['android'] as Map)['application_id'] = 'com.example.whitelabel';
      manifest.writeAsStringSync(jsonEncode(m));
      final r = run(base(out: '${tmp.path}/o'));
      expect(r.code, 1);
      expect(r.out, contains('error:'));
      expect(r.out, contains('nothing was written'));
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a bundle without the Firebase file the manifest names', () {
      File('${bundle.path}/firebase/google-services.json').deleteSync();
      final r = run(base(out: '${tmp.path}/o'));
      expect(r.code, 1);
      expect(r.out, contains('bundle_file_missing'));
    });

    group('paths spelled relative to the working directory', () {
      late Directory previous;
      setUp(() {
        previous = Directory.current;
        Directory.current = tmp;
      });
      tearDown(() => Directory.current = previous);

      for (final spelling in ['bundle', 'bundle/', './bundle', './bundle//']) {
        test('--bundle $spelling reads the same bundle as the absolute path',
            () {
          final expected = run(base(extra: ['--check']));
          expect(expected.code, 0, reason: expected.all);
          final args = base(extra: ['--check']);
          args[args.indexOf('--bundle') + 1] = spelling;
          final r = run(args);
          expect(r.code, 0, reason: r.all);
          expect(r.out, expected.out);
        });
      }

      test('a relative --template-root with a trailing slash', () {
        final args = base(extra: ['--check']);
        args[args.indexOf('--template-root') + 1] = 'template/';
        final r = run(args);
        expect(r.code, 0, reason: r.all);
      });

      test('a relative --out is written below the working directory', () {
        final r = run(base(out: 'generated/'));
        expect(r.code, 0, reason: r.all);
        expect(File('${tmp.path}/generated/merchant-export.json').existsSync(),
            isTrue);
      });
    });

    test('an unexpected exception is exit 2 with a one-line message', () {
      final out = StringBuffer();
      final err = StringBuffer();
      void explode(GenerationContext c) =>
          throw RangeError('internal detail that must not be printed');
      final code = runGenerator(base(out: '${tmp.path}/o'),
          out: out, err: err, transforms: [...genericTransforms, explode]);
      expect(code, 2, reason: '$out$err');
      expect(err.toString(), contains('unexpected error'));
      expect(err.toString(), contains('RangeError'));
      expect(err.toString(), isNot(contains('internal detail')));
      expect(err.toString(), isNot(contains('#0')));
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a bundle directory that does not exist', () {
      bundle.deleteSync(recursive: true);
      expect(run(base(out: '${tmp.path}/o')).code, 2);
    });

    test('a symbolic link inside the bundle is refused', () {
      if (Platform.isWindows) {
        return;
      }
      Link('${bundle.path}/branding/escape').createSync('/etc/hostname');
      final r = run(base(out: '${tmp.path}/o'));
      expect(r.code, 2);
      expect(r.err, contains('symbolic link'));
    });

    test('a template without template.json', () {
      File('${template.path}/tool/merchant_generator/template.json')
          .deleteSync();
      expect(run(base(out: '${tmp.path}/o')).code, 2);
    });

    test('a malformed template.json', () {
      File('${template.path}/tool/merchant_generator/template.json')
          .writeAsStringSync('{"schema": 7}');
      expect(run(base(out: '${tmp.path}/o')).code, 2);
    });
  });

  group('the legacy-identity denylist', () {
    File denylistFor(String plain, {String id = 'old_host'}) {
      final d = LegacyIdentityDenylist(
          [DenylistEntry.fromPlain(id, 'api_host', 'hard', plain)]);
      return File('${tmp.path}/deny.json')
        ..writeAsStringSync(jsonEncode(d.toJson()));
    }

    test('a hit fails the run, names the entry and never the value', () {
      final f = denylistFor('shop.acme-store.test');
      final r = run(base(out: '${tmp.path}/o', extra: ['--denylist', f.path]));
      expect(r.code, 1);
      expect(r.out, contains('legacy_identity_in_output'));
      expect(r.out, contains('old_host'));
      expect(r.all, isNot(contains('acme-store')));
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('no hit passes', () {
      final f = denylistFor('somebody-else.example');
      expect(
          run(base(out: '${tmp.path}/o', extra: ['--denylist', f.path])).code,
          0);
    });

    test('the template\'s own denylist is picked up by default', () {
      File('${template.path}/tool/merchant_generator/legacy_identity_denylist.json')
          .writeAsStringSync(jsonEncode(LegacyIdentityDenylist([
        DenylistEntry.fromPlain(
            'old_host', 'api_host', 'hard', 'shop.acme-store.test'),
      ]).toJson()));
      expect(run(base(out: '${tmp.path}/o')).code, 1);
    });

    test('an unreadable or malformed denylist is a usage error', () {
      expect(
          run(base(
              out: '${tmp.path}/o',
              extra: ['--denylist', '${tmp.path}/none.json'])).code,
          2);
      final bad = File('${tmp.path}/bad.json')..writeAsStringSync('[1]');
      expect(
          run(base(out: '${tmp.path}/o', extra: ['--denylist', bad.path])).code,
          2);
    });
  });

  group('what the messages may carry', () {
    File denylistFor(String plain) {
      final d = LegacyIdentityDenylist(
          [DenylistEntry.fromPlain('old_word', 'brand_name', 'hard', plain)]);
      return File('${tmp.path}/deny.json')
        ..writeAsStringSync(jsonEncode(d.toJson()));
    }

    test('a denylisted word used as a key, group or file name is withheld', () {
      final m = acmeMerchant().manifestCopy();
      m['oldshop'] = 1;
      (m['android'] as Map)['permission_groups'] = ['oldshop'];
      manifest.writeAsStringSync(jsonEncode(m));
      File('${bundle.path}/oldshop.txt').writeAsStringSync('stray');
      final report = '${tmp.path}/report.json';
      final f = denylistFor('oldshop');
      final r = run(base(
          out: '${tmp.path}/o',
          extra: ['--denylist', f.path, '--report-json', report]));
      expect(r.code, 1, reason: r.all);
      expect(r.all, isNot(contains('oldshop')));
      expect(File(report).readAsStringSync(), isNot(contains('oldshop')));
      expect(r.out, contains('old_word'));
      // The error is still reported, by code.
      expect(r.out, contains('unknown_key'));
    });

    test('a missing bundle file named after a denylisted word is withheld', () {
      final m = acmeMerchant().manifestCopy();
      (m['firebase'] as Map)['android_client_file'] = 'firebase/oldshop.json';
      manifest.writeAsStringSync(jsonEncode(m));
      final f = denylistFor('oldshop');
      final r = run(
          base(out: '${tmp.path}/o', extra: ['--denylist', f.path, '--check']));
      expect(r.code, 1, reason: r.all);
      expect(r.all, isNot(contains('oldshop')));
      expect(r.out, contains('bundle_file_missing'));
      expect(r.out, contains('old_word'));
    });

    test('messages without such a word are untouched', () {
      final m = acmeMerchant().manifestCopy();
      (m['firebase'] as Map)['android_client_file'] = 'firebase/notes.json';
      manifest.writeAsStringSync(jsonEncode(m));
      final f = denylistFor('oldshop');
      final r = run(
          base(out: '${tmp.path}/o', extra: ['--denylist', f.path, '--check']));
      expect(r.out, contains('notes.json'));
      expect(r.out, isNot(contains('withheld')));
    });
  });

  group('the bundle reader', () {
    test('a file over the size limit is refused before it is read', () {
      File('${bundle.path}/huge.bin')
          .writeAsBytesSync(List.filled(8 * 1024 * 1024 + 1, 0));
      final r = run(base(out: '${tmp.path}/o'));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('huge.bin'));
      expect(r.err, contains('limit'));
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a file name with a backslash is refused, not rewritten', () {
      if (Platform.isWindows) {
        return;
      }
      final data = File('${bundle.path}/branding/logo.png').readAsBytesSync();
      File('${bundle.path}/branding\\logo.png').writeAsBytesSync(data);
      final r = run(base(out: '${tmp.path}/o'));
      expect(r.code, 2, reason: r.all);
      expect(r.err, contains('backslash'));
    });
  });

  group('the machine-readable report', () {
    Map<String, Object?> read(String path) =>
        jsonDecode(File(path).readAsStringSync()) as Map<String, Object?>;

    test('on success: ok, hash, files, no issue', () {
      final report = '${tmp.path}/report.json';
      final r =
          run(base(out: '${tmp.path}/o', extra: ['--report-json', report]));
      expect(r.code, 0, reason: r.all);
      final j = read(report);
      expect(j['ok'], isTrue);
      expect(j['schema'], 1);
      expect(j['issues'], isEmpty);
      expect(j['file_count'], greaterThan(3));
      expect(j['changed_files'], contains('white_label/merchant.defines.json'));
      final meta = jsonDecode(
              File('${tmp.path}/o/merchant-export.json').readAsStringSync())
          as Map<String, Object?>;
      expect(j['source_tree_sha256'], meta['source_tree_sha256']);
    });

    test('says whether the denylist scan ran', () {
      final report = '${tmp.path}/report.json';
      run(base(extra: ['--check', '--report-json', report]));
      expect(read(report)['legacy_denylist_applied'], isFalse);
      final f = File('${tmp.path}/deny.json')
        ..writeAsStringSync(jsonEncode(LegacyIdentityDenylist([
          DenylistEntry.fromPlain('other', 'api_host', 'hard', 'nobody.example')
        ]).toJson()));
      run(base(
          extra: ['--check', '--report-json', report, '--denylist', f.path]));
      expect(read(report)['legacy_denylist_applied'], isTrue);
    });

    test('is written after the output, and says so when the write fails', () {
      final out = Directory('${tmp.path}/o')..createSync();
      File('${out.path}/old.txt').writeAsStringSync('previous export');
      final report = '${tmp.path}/report.json';
      final r = run(base(out: out.path, extra: ['--report-json', report]));
      expect(r.code, 2, reason: r.all);
      final j = read(report);
      expect(j['ok'], isFalse);
      expect(j['source_tree_sha256'], isNull);
      final codes =
          (j['issues'] as List).map((i) => (i as Map)['code']).toList();
      expect(codes, contains('output_write_failed'));
    });

    test('a failing ZIP write is reported the same way', () {
      // The ZIP path is a directory, so it cannot be written.
      Directory('${tmp.path}/pkg.zip').createSync();
      final report = '${tmp.path}/report.json';
      final r = run(base(
          out: '${tmp.path}/o',
          zip: '${tmp.path}/pkg.zip',
          extra: ['--report-json', report]));
      expect(r.code, 2, reason: r.all);
      expect(read(report)['ok'], isFalse);
    });

    test('is written with --check too', () {
      final report = '${tmp.path}/report.json';
      expect(run(base(extra: ['--check', '--report-json', report])).code, 0);
      expect(read(report)['ok'], isTrue);
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('on failure: not ok, the issues, no hash', () {
      final m = acmeMerchant().manifestCopy();
      (m['android'] as Map)['application_id'] = 'com.example.whitelabel';
      manifest.writeAsStringSync(jsonEncode(m));
      final report = '${tmp.path}/report.json';
      final r =
          run(base(out: '${tmp.path}/o', extra: ['--report-json', report]));
      expect(r.code, 1);
      final j = read(report);
      expect(j['ok'], isFalse);
      expect(j['source_tree_sha256'], isNull);
      expect(j['changed_files'], isEmpty);
      final issues = (j['issues'] as List).cast<Map<String, Object?>>();
      expect(issues.map((i) => i['severity']), contains('error'));
      expect(issues.every((i) => i['code'] is String && i['message'] is String),
          isTrue);
      expect(Directory('${tmp.path}/o').existsSync(), isFalse);
    });

    test('a manifest that is not JSON still produces a report', () {
      manifest.writeAsStringSync('{ nope');
      final report = '${tmp.path}/report.json';
      final r =
          run(base(out: '${tmp.path}/o', extra: ['--report-json', report]));
      expect(r.code, 1);
      final issues = (read(report)['issues'] as List).cast<Map>();
      expect(issues.single['code'], 'manifest_not_json');
    });

    test('is deterministic', () {
      final a = '${tmp.path}/a.json';
      final b = '${tmp.path}/b.json';
      run(base(extra: ['--check', '--report-json', a]));
      run(base(extra: ['--check', '--report-json', b]));
      expect(File(b).readAsStringSync(), File(a).readAsStringSync());
    });

    test('never lands inside the template', () {
      final r = run(base(
          extra: ['--check', '--report-json', '${template.path}/report.json']));
      expect(r.code, 2);
      expect(File('${template.path}/report.json').existsSync(), isFalse);
    });

    test('a denylist hit is reported by id, never by value', () {
      final d = LegacyIdentityDenylist([
        DenylistEntry.fromPlain(
            'old_host', 'api_host', 'hard', 'shop.acme-store.test'),
      ]);
      final f = File('${tmp.path}/deny.json')
        ..writeAsStringSync(jsonEncode(d.toJson()));
      final report = '${tmp.path}/report.json';
      run(base(
          extra: ['--check', '--denylist', f.path, '--report-json', report]));
      final text = File(report).readAsStringSync();
      expect(text, contains('legacy_identity_in_output'));
      expect(text, contains('old_host'));
      expect(text, isNot(contains('acme-store')));
    });
  });
}
