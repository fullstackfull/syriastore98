import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/cli.dart';
import '../../tool/merchant_generator/delivery.dart';
import '../../tool/merchant_generator/generator.dart';
import 'mini_template.dart';
import 'synthetic_merchants.dart';

/// An export can be two very different things: a developer's test run, or the
/// source package a paying merchant downloads and publishes. Until now the
/// artefacts were identical, so nothing in an export said which it was — and a
/// test export is one `cp` away from looking like a delivery.
///
/// What this adds is a **record**, not a permission. No generator can verify a
/// licence. What it can do is refuse to produce a commercially-labelled export
/// unless the operator names the authorization record the supplier holds, and
/// then state in the export exactly what was asserted and against which
/// record — so a reader asks for that record rather than trusting a flag.
///
/// The default stays `internal`, so every existing run, test and CI job
/// behaves as before.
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

  List<String> base({String? out, List<String> extra = const []}) => [
        '--template-root',
        template.path,
        '--manifest',
        manifest.path,
        '--bundle',
        bundle.path,
        if (out != null) ...['--out', out],
        ...extra,
      ];

  Map<String, Object?> exportJson(String outDir) =>
      jsonDecode(File('$outDir/merchant-export.json').readAsStringSync())
          as Map<String, Object?>;

  setUp(() {
    tmp = Directory.systemTemp.createTempSync('gen_delivery');
    template = Directory('${tmp.path}/template')..createSync();
    miniTemplate().writeTo(Directory('${template.path}/x'));
    Directory('${template.path}/x').renameSync('${template.path}_tmp');
    template.deleteSync(recursive: true);
    Directory('${template.path}_tmp').renameSync(template.path);
    File('${template.path}/tool/merchant_generator/template.json')
      ..createSync(recursive: true)
      ..writeAsStringSync(jsonEncode(miniDescriptorJson()));
    final acme = acmeMerchant();
    manifest = File('${tmp.path}/merchant.json')
      ..writeAsStringSync(jsonEncode(acme.manifestCopy()));
    bundle = Directory('${tmp.path}/bundle')..createSync();
    acme.bundleCopy().forEach((path, bytes) {
      File('${bundle.path}/$path')
        ..createSync(recursive: true)
        ..writeAsBytesSync(bytes);
    });
  });

  tearDown(() {
    if (tmp.existsSync()) tmp.deleteSync(recursive: true);
  });

  group('the default is an internal export', () {
    test('no flag means internal, and the export says so', () {
      final out = '${tmp.path}/o';
      final r = run(base(out: out));
      expect(r.code, 0, reason: r.all);

      final delivery = exportJson(out)['delivery']! as Map<String, Object?>;
      expect(delivery['channel'], 'internal');
      expect(delivery['authorization'], isNull,
          reason: 'an internal export attaches no record, because none is '
              'asserted');

      final instructions =
          File('$out/BUILD-INSTRUCTIONS.md').readAsStringSync();
      expect(instructions, contains('internal development and testing'));
      expect(instructions.toLowerCase(), isNot(contains('authorised delivery')),
          reason: 'an internal export must not read like a delivery');
    });

    test('the in-memory API defaults to internal too', () {
      expect(const DeliveryIntent.internal().channel, DeliveryChannel.internal);
      expect(DeliveryIntent.internal().toJson()['channel'], 'internal');
    });
  });

  group('a commercial export has to name its authorization record', () {
    test('--delivery commercial without --authorization is refused', () {
      final out = '${tmp.path}/o';
      final r = run(base(out: out, extra: ['--delivery', 'commercial']));
      expect(r.code, 1, reason: r.all);
      expect(r.all, contains('delivery_authorization_missing'));
      expect(Directory(out).existsSync(), isFalse,
          reason: 'a refused run writes nothing');
    });

    test('an unknown channel is refused, and the known ones are named', () {
      final r =
          run(base(out: '${tmp.path}/o', extra: ['--delivery', 'production']));
      expect(r.code, 1, reason: r.all);
      expect(r.all, contains('delivery_unknown'));
      expect(r.all, contains('internal'));
      expect(r.all, contains('commercial'));
    });

    test('an authorization record on an internal export is refused', () {
      final record = File('${tmp.path}/auth.txt')..writeAsStringSync('x');
      final r = run(
          base(out: '${tmp.path}/o', extra: ['--authorization', record.path]));
      expect(r.code, 1, reason: r.all);
      expect(r.all, contains('delivery_authorization_unexpected'),
          reason: 'attaching evidence to an export that does not claim to be a '
              'delivery can only mislead whoever reads it later');
    });

    test('an empty or unreadable record is refused', () {
      final empty = File('${tmp.path}/empty.pdf')..writeAsStringSync('');
      expect(
          run(base(out: '${tmp.path}/o1', extra: [
            '--delivery',
            'commercial',
            '--authorization',
            empty.path,
          ])).all,
          contains('delivery_authorization_empty'));

      expect(
          run(base(out: '${tmp.path}/o2', extra: [
            '--delivery',
            'commercial',
            '--authorization',
            '${tmp.path}/nothing-here.pdf',
          ])).all,
          contains('delivery_authorization_unreadable'));
    });
  });

  group('what a commercial export records', () {
    late String out;
    late File record;

    setUp(() {
      out = '${tmp.path}/o';
      record = File('${tmp.path}/licence-answer.txt')
        ..writeAsStringSync('AUTHORIZATION-BODY-SECRET-STRING\n' * 4);
      final r = run(base(out: out, extra: [
        '--delivery',
        'commercial',
        '--authorization',
        record.path,
      ]));
      expect(r.code, 0, reason: r.all);
    });

    test('the record is identified by name, size and digest', () {
      final delivery = exportJson(out)['delivery']! as Map<String, Object?>;
      expect(delivery['channel'], 'commercial');
      final auth = delivery['authorization']! as Map<String, Object?>;
      expect(auth['name'], 'licence-answer.txt',
          reason: 'the base name only: the operator\'s directory layout is not '
              'the merchant\'s business');
      expect(auth['bytes'], record.lengthSync());
      expect((auth['sha256']! as String).length, 64);
    });

    test('the record itself never enters the export', () {
      for (final f in Directory(out).listSync(recursive: true)) {
        if (f is! File) continue;
        final bytes = f.readAsBytesSync();
        expect(latin1.decode(bytes, allowInvalid: true),
            isNot(contains('AUTHORIZATION-BODY-SECRET-STRING')),
            reason: '${f.path} carries the authorization text; only its digest '
                'may travel');
      }
    });

    test('the instructions state what was asserted, and by whom it was not',
        () {
      final instructions =
          File('$out/BUILD-INSTRUCTIONS.md').readAsStringSync();
      expect(instructions, contains('licence-answer.txt'));
      expect(instructions, contains('commercial delivery'));
      // The honest half: the generator records an assertion and verifies
      // nothing about it. A document that reads as a clearance would be worse
      // than no document.
      expect(instructions, contains('does not verify'));
    });

    test('an internal and a commercial export of the same merchant differ', () {
      final commercialHash = exportJson(out)['source_tree_sha256'];
      final other = '${tmp.path}/o-internal';
      expect(run(base(out: other)).code, 0);
      expect(exportJson(other)['source_tree_sha256'], isNot(commercialHash),
          reason: 'the two are different artefacts and must not be confused '
              'by hash');
    });
  });
}
