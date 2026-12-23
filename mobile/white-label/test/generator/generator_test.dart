import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import 'mini_template.dart';
import 'synthetic_merchants.dart';

GenerationResult gen(
  SyntheticMerchant m, {
  FileTree? template,
  List<GeneratorTransform>? transforms,
  LegacyIdentityDenylist? denylist,
  Map<String, Object?>? manifest,
}) =>
    generateMerchantSource(
      template: template ?? miniTemplate(),
      descriptor: miniDescriptor(),
      manifestJson: manifest ?? m.manifestCopy(),
      bundle: m.bundleCopy(),
      transforms: transforms ?? genericTransforms,
      denylist: denylist,
    );

List<String> codes(GenerationResult r) =>
    r.issues.errors.map((i) => i.code).toList();

void main() {
  group('canonicalJson', () {
    test('sorts keys at every depth and ends with one newline', () {
      final a = canonicalJson({
        'b': 1,
        'a': {
          'z': [1, 2],
          'y': null
        },
      });
      expect(a,
          '{\n  "a": {\n    "y": null,\n    "z": [\n      1,\n      2\n    ]\n  },\n  "b": 1\n}\n');
    });

    test('is independent of insertion order', () {
      expect(
          canonicalJson({
            'a': 1,
            'b': {'c': 1, 'd': 2}
          }),
          canonicalJson({
            'b': {'d': 2, 'c': 1},
            'a': 1
          }));
    });

    test('keeps non-ASCII text readable', () {
      expect(canonicalJson({'name': 'متجر'}), contains('متجر'));
    });

    test('keeps list order', () {
      expect(canonicalJson([3, 1, 2]), isNot(canonicalJson([1, 2, 3])));
    });

    group('numbers (the canonical form a PHP producer must reproduce)', () {
      test('an integer is written in plain decimal, exactly, up to 2^53', () {
        expect(
            canonicalJson(
                [0, -1, 7, 1234567890123, 9007199254740992, -9007199254740992]),
            '[\n  0,\n  -1,\n  7,\n  1234567890123,\n  9007199254740992,\n  -9007199254740992\n]\n');
      });

      test('any other number is refused, never rewritten', () {
        // These used to come out as 9223372036854776000.0, 1.0, 1e+21 and
        // -0.0, or crash the encoder (NaN, infinity).
        for (final bad in <num>[
          9007199254740993,
          9223372036854775807,
          9223372036854775808.0,
          1.0,
          1.5,
          1e21,
          -0.0,
          double.nan,
          double.infinity,
          double.negativeInfinity,
        ]) {
          expect(() => canonicalJson({'n': bad}), throwsArgumentError,
              reason: '$bad');
          expect(() => canonicalJson([bad]), throwsArgumentError,
              reason: '$bad');
        }
      });

      test('a manifest carrying such a number is reported, not crashed on', () {
        // `"decimals": 1e999` decodes to infinity and used to make the encoder
        // throw an unexpected error; 2^63 used to be rewritten as a double.
        for (final bad in <num>[double.infinity, 9223372036854775808.0]) {
          final m = acmeMerchant().manifestCopy();
          final usd = (((m['runtime'] as Map)['currencies'] as Map)['supported']
              as List)[0] as Map;
          usd['decimals'] = bad;
          late GenerationResult r;
          expect(() => r = gen(acmeMerchant(), manifest: m), returnsNormally,
              reason: '$bad');
          expect(codes(r), contains('manifest_number_unsupported'),
              reason: '$bad');
          expect(r.tree, isNull, reason: '$bad');
        }
      });

      test('the refusal does not quote the number', () {
        try {
          canonicalJson({'n': 123456.789});
          fail('should throw');
        } on ArgumentError catch (e) {
          expect('$e', isNot(contains('123456')));
        }
      });
    });
  });

  group('the generic transforms', () {
    final r = gen(acmeMerchant());

    test('succeed for a valid merchant', () {
      expect(r.issues.errors, isEmpty);
      expect(r.ok, isTrue);
    });

    test('write the build defines from the manifest and the Firebase files',
        () {
      final defines =
          jsonDecode(r.tree!.text('white_label/merchant.defines.json')!)
              as Map<String, Object?>;
      expect(defines['APP_NAME'], 'Acme Shop');
      expect(defines['ANDROID_APPLICATION_ID'], 'com.acme.shop');
      expect(defines['APP_ENV'], 'production');
      expect(defines['FIREBASE_PROJECT_ID'], 'acme-shop-1a2b3');
      expect(defines[r'$comment'], contains('Do not edit'));
    });

    test('bundle the runtime document where the app reads it', () {
      expect(r.tree!.text('assets/config/merchant.json'),
          canonicalJson(r.plan!.runtimeDocument));
      final doc = jsonDecode(r.tree!.text('assets/config/merchant.json')!)
          as Map<String, Object?>;
      expect((doc['store'] as Map)['key'], 'st_01HZACME0001');
      expect(doc.containsKey('android'), isFalse,
          reason: 'the runtime document is not the manifest');
    });

    test('write the publishing identity for the release validator', () {
      final pub = jsonDecode(r.tree!.text('white_label/publishing.json')!)
          as Map<String, Object?>;
      expect((pub['android'] as Map)['application_id'], 'com.acme.shop');
      expect(r.tree!.text('white_label/publishing.json'),
          canonicalJson(acmeMerchant().manifest['publishing']));
      expect(pub.containsKey('app'), isFalse,
          reason: 'only the publishing identity, not the whole manifest');
    });

    test('stamp the version and nothing else in pubspec.yaml', () {
      expect(r.tree!.text('pubspec.yaml'),
          'name: syriapharmacy\nversion: 2.1.0+14\n\nflutter:\n  uses-material-design: true\n');
    });

    test('leave every other template file untouched', () {
      final t = miniTemplate();
      for (final p in [
        'lib/main.dart',
        'android/app/src/main/AndroidManifest.xml',
        'android/key.properties.example'
      ]) {
        expect(r.tree!.hashOf(p), t.hashOf(p), reason: p);
      }
    });

    test('record exactly what changed', () {
      expect(r.changedFiles, [
        'BUILD-INSTRUCTIONS.md',
        'assets/config/merchant.json',
        'merchant-export.json',
        'merchant.manifest.json',
        'pubspec.yaml',
        'white_label/merchant.defines.json',
        'white_label/publishing.json',
      ]);
      expect(r.removedFiles, isEmpty);
    });
  });

  group('removed files', () {
    test('a template file a transform deletes is reported and recorded', () {
      final r = gen(acmeMerchant(), transforms: [
        ...genericTransforms,
        (c) => c.out.delete('android/key.properties.example'),
      ]);
      expect(r.removedFiles, ['android/key.properties.example']);
      final meta = jsonDecode(r.tree!.text('merchant-export.json')!) as Map;
      expect(meta['removed_files'], ['android/key.properties.example']);
      expect(r.changedFiles, isNot(contains('android/key.properties.example')));
    });
  });

  group('the template', () {
    test('is never modified', () {
      final template = miniTemplate();
      final before = template.contentHash();
      final paths = template.paths.toList();
      gen(acmeMerchant(), template: template);
      gen(bravoMerchant(), template: template);
      expect(template.contentHash(), before);
      expect(template.paths.toList(), paths);
    });

    test('is not modified when generation fails either', () {
      final template = miniTemplate();
      final before = template.contentHash();
      final broken = acmeMerchant().manifestCopy();
      (broken['app'] as Map)['version'] = 'nope';
      gen(acmeMerchant(), template: template, manifest: broken);
      expect(template.contentHash(), before);
    });
  });

  group('determinism', () {
    test('two runs produce byte-identical trees', () {
      final a = gen(acmeMerchant()).tree!;
      final b = gen(acmeMerchant()).tree!;
      expect(b.paths.toList(), a.paths.toList());
      expect(b.contentHash(), a.contentHash());
      for (final p in a.paths) {
        expect(b.bytes(p), a.bytes(p), reason: p);
      }
    });

    test('the manifest key order does not change the output', () {
      final m = acmeMerchant();
      final shuffled = Map<String, Object?>.fromEntries(
          m.manifestCopy().entries.toList().reversed);
      expect(gen(m, manifest: shuffled).tree!.contentHash(),
          gen(m).tree!.contentHash());
    });

    test('the output carries no timestamp, host name or path of the machine',
        () {
      final tree = gen(acmeMerchant()).tree!;
      final meta = tree.text('merchant-export.json')!;
      expect(meta, isNot(contains('/home/')));
      expect(meta, isNot(matches(RegExp(r'20\d\d-\d\d-\d\d'))));
    });
  });

  group('isolation between merchants', () {
    final acme = acmeMerchant();
    final bravo = bravoMerchant();
    final outA = gen(acme).tree!;
    final outB = gen(bravo).tree!;

    String all(FileTree t) => t.paths
        .map((p) => '$p\n${utf8.decode(t.bytes(p)!, allowMalformed: true)}')
        .join('\n')
        .toLowerCase();

    test("none of A's identifiers appear in B's source", () {
      final text = all(outB);
      for (final id in acme.identifiers) {
        expect(text, isNot(contains(id.toLowerCase())),
            reason: 'identifier of A leaked into B');
      }
    });

    test("none of B's identifiers appear in A's source", () {
      final text = all(outA);
      for (final id in bravo.identifiers) {
        expect(text, isNot(contains(id.toLowerCase())),
            reason: 'identifier of B leaked into A');
      }
    });

    test('the two sources differ only in the merchant files', () {
      final diff = <String>{
        for (final p in {...outA.paths, ...outB.paths})
          if (outA.file(p) == null ||
              outB.file(p) == null ||
              outA.hashOf(p) != outB.hashOf(p))
            p,
      };
      expect(diff,
          containsAll(['white_label/merchant.defines.json', 'pubspec.yaml']));
      expect(diff, isNot(contains('lib/main.dart')));
    });
  });

  group('export metadata', () {
    final r = gen(acmeMerchant());
    final meta = jsonDecode(r.tree!.text('merchant-export.json')!)
        as Map<String, Object?>;

    test('identifies the generator, template and manifest', () {
      expect((meta['generator'] as Map)['version'], generatorVersion);
      expect((meta['template'] as Map)['id'], 'mini');
      expect((meta['template'] as Map)['tree_sha256'],
          miniTemplate().contentHash());
      expect((meta['manifest'] as Map)['revision'], 3);
      expect((meta['manifest'] as Map)['sha256'],
          sha256OfString(r.tree!.text('merchant.manifest.json')!));
    });

    test('the source tree hash covers every file except the metadata itself',
        () {
      final without = FileTree.from(r.tree!)..delete('merchant-export.json');
      expect(meta['source_tree_sha256'], without.contentHash());
    });

    test('says what the tree hash leaves out', () {
      expect(meta['source_tree_excludes'], 'merchant-export.json');
    });

    test('lists the merchant files', () {
      expect(meta['merchant_files'],
          containsAll(['white_label/merchant.defines.json', 'pubspec.yaml']));
      expect(meta['merchant_files'], isNot(contains('lib/main.dart')));
    });

    test('the build instructions name the toolchain and keep secrets out', () {
      final text = r.tree!.text('BUILD-INSTRUCTIONS.md')!;
      expect(text, contains('Flutter 9.9.9'));
      expect(
          text,
          contains(
              '--dart-define-from-file=white_label/merchant.defines.json'));
      expect(text, contains('You own this application'));
      expect(text, contains('not compiled or tested'));
    });

    test('the manifest copy is the canonical manifest', () {
      expect(r.tree!.text('merchant.manifest.json'),
          canonicalJson(acmeMerchant().manifestCopy()));
    });
  });

  group('failure modes', () {
    test('an invalid manifest yields its issues and no tree', () {
      final m = acmeMerchant().manifestCopy();
      (m['android'] as Map)['application_id'] = 'com.example.whitelabel';
      final r = gen(acmeMerchant(), manifest: m);
      expect(r.tree, isNull);
      expect(r.ok, isFalse);
      expect(r.issues.errors, isNotEmpty);
    });

    test('a missing bundle file is reported', () {
      final m = acmeMerchant();
      final bundle = m.bundleCopy()..remove('firebase/google-services.json');
      final r = generateMerchantSource(
        template: miniTemplate(),
        descriptor: miniDescriptor(),
        manifestJson: m.manifestCopy(),
        bundle: bundle,
        transforms: genericTransforms,
      );
      expect(r.tree, isNull);
      expect(
          r.issues.errors.map((i) => i.code), contains('bundle_file_missing'));
    });

    test("another merchant's Firebase file is refused", () {
      final a = acmeMerchant();
      final b = bravoMerchant();
      final bundle = a.bundleCopy()
        ..['firebase/google-services.json'] =
            b.bundle['firebase/google-services.json']!;
      final r = generateMerchantSource(
        template: miniTemplate(),
        descriptor: miniDescriptor(),
        manifestJson: a.manifestCopy(),
        bundle: bundle,
        transforms: genericTransforms,
      );
      expect(r.tree, isNull);
      expect(r.issues.errors, isNotEmpty);
    });

    test('a template without the version line is a template defect', () {
      final t = FileTree.from(miniTemplate())
        ..writeText('pubspec.yaml', 'name: x');
      final r = gen(acmeMerchant(), template: t);
      expect(codes(r), ['template_anchor_missing']);
    });

    test('a template with two version lines is ambiguous', () {
      final t = FileTree.from(miniTemplate())
        ..writeText('pubspec.yaml', 'version: 1.0.0+1\nversion: 1.0.0+2');
      expect(codes(gen(acmeMerchant(), template: t)),
          ['template_anchor_ambiguous']);
    });

    test('a template without pubspec.yaml is a template defect', () {
      final t = FileTree.from(miniTemplate())..delete('pubspec.yaml');
      expect(
          codes(gen(acmeMerchant(), template: t)), ['template_file_missing']);
    });

    test('no transform runs when the plan already has errors', () {
      var ran = false;
      final bundle = acmeMerchant().bundleCopy()
        ..remove('firebase/google-services.json');
      final r = generateMerchantSource(
        template: miniTemplate(),
        descriptor: miniDescriptor(),
        manifestJson: acmeMerchant().manifestCopy(),
        bundle: bundle,
        transforms: [(c) => ran = true],
      );
      expect(r.tree, isNull);
      expect(ran, isFalse);
    });

    test('generation stops at the first failing transform', () {
      var laterRan = false;
      final r = gen(acmeMerchant(), transforms: [
        (c) => c.fail('boom', 'first'),
        (c) => laterRan = true,
      ]);
      expect(r.tree, isNull);
      expect(codes(r), ['boom']);
      expect(laterRan, isFalse);
    });

    test('replaceOnce keeps the executable bit of the file it edits', () {
      final t = FileTree.from(miniTemplate())
        ..writeText('pubspec.yaml', 'version: 1.0.0+1', executable: true);
      expect(
          gen(acmeMerchant(), template: t)
              .tree!
              .file('pubspec.yaml')!
              .executable,
          isTrue);
    });
  });

  group('verification of the generated tree', () {
    final denylist = LegacyIdentityDenylist([
      DenylistEntry.fromPlain(
          'old_pkg', 'package_bundle_id', 'hard', 'com.oldshop.app'),
      DenylistEntry.fromPlain(
          'old_vendor', 'template_vendor', 'soft', 'oldvendor'),
    ]);

    test('a forbidden file the template carried is refused', () {
      final r = gen(acmeMerchant(), transforms: [
        ...genericTransforms,
        (c) => c.out.writeText('android/app/release.jks', 'x'),
      ]);
      expect(codes(r), ['forbidden_file_in_export']);
    });

    test('a private key under an innocent name is refused by its content', () {
      final pem = '-----BEGIN ${'PRIVATE'} KEY-----\n${'A' * 120}\n';
      final r = gen(acmeMerchant(), transforms: [
        ...genericTransforms,
        (c) => c.out.writeText('assets/notes.txt', pem),
      ]);
      expect(codes(r), ['private_key_material_in_export']);
      expect(r.issues.errors.single.message, isNot(contains('AAAA')));
    });

    test('a key file with a changed case or a backup suffix is refused', () {
      for (final name in [
        'android/app/Upload.JKS',
        'android/key.properties.bak'
      ]) {
        final r = gen(acmeMerchant(), transforms: [
          ...genericTransforms,
          (c) => c.out.writeText(name, 'x'),
        ]);
        expect(codes(r), ['forbidden_file_in_export'], reason: name);
      }
    });

    test('a forbidden path is allowed when the generator owns it', () {
      final r = gen(acmeMerchant(), transforms: [
        ...genericTransforms,
        (c) => c.out.writeText('android/app/google-services.json', '{}'),
      ]);
      expect(r.issues.errors, isEmpty);
    });

    test('a former-merchant identifier is reported by id, never by value', () {
      final r = gen(acmeMerchant(), denylist: denylist, transforms: [
        ...genericTransforms,
        (c) => c.out.writeText('lib/leak.dart', 'const x = "com.oldshop.app";'),
      ]);
      expect(codes(r), ['legacy_identity_in_output']);
      final message = r.issues.errors.single.message;
      expect(message, contains('old_pkg'));
      expect(message, contains('lib/leak.dart'));
      expect(message, isNot(contains('oldshop')));
    });

    test('a former-merchant identifier in a file NAME is found too', () {
      final r = gen(acmeMerchant(), denylist: denylist, transforms: [
        ...genericTransforms,
        (c) => c.out.writeText('lib/com.oldshop.app/x.dart', 'const x = 1;'),
      ]);
      expect(r.issues.errors.map((i) => i.code).toSet(),
          {'legacy_identity_in_output'});
      // The file itself, and the export metadata that lists its name.
      expect(r.issues.errors.map((i) => i.field),
          contains('lib/com.oldshop.app/x.dart'));
    });

    test(
        'a path-style entry (a Kotlin/Java package directory) matches a file name',
        () {
      final pathEntry = LegacyIdentityDenylist([
        DenylistEntry.fromPlain(
            'old_pkg_dir', 'package_path', 'hard', 'com/oldshop/app'),
      ]);
      final r = gen(acmeMerchant(), denylist: pathEntry, transforms: [
        ...genericTransforms,
        (c) => c.out.writeText(
            'android/app/src/main/kotlin/com/oldshop/app/Main.kt', 'class A'),
      ]);
      expect(r.issues.errors.map((i) => i.code).toSet(),
          {'legacy_identity_in_output'});
      // The file is reported under its own name, not only through the export
      // metadata that lists it.
      expect(r.issues.errors.map((i) => i.field),
          contains('android/app/src/main/kotlin/com/oldshop/app/Main.kt'));
      expect(r.issues.errors.map((i) => i.message).join(),
          contains('old_pkg_dir'));
      // Only the file's own path (what matched) names the value; the message
      // carries the entry id, not the value.
    });

    test('a soft finding does not fail the generation', () {
      final r = gen(acmeMerchant(), denylist: denylist, transforms: [
        ...genericTransforms,
        (c) => c.out.writeText('lib/ok.dart', '// oldvendor'),
      ]);
      expect(r.issues.errors, isEmpty);
    });

    test('the template placeholder identity left in a platform file is refused',
        () {
      for (final residue in [
        'com.example.whitelabel',
        'White Label App',
        'whitelabelapp',
        'https://api.template.invalid',
      ]) {
        final r = gen(acmeMerchant(), transforms: [
          ...genericTransforms,
          (c) =>
              c.out.writeText('android/app/src/main/res/values/x.xml', residue),
        ]);
        expect(codes(r), ['template_identity_in_output'], reason: residue);
      }
    });

    test('the residue scan is limited to the declared platform paths', () {
      final r = gen(acmeMerchant(), transforms: [
        ...genericTransforms,
        (c) => c.out.writeText(
            'lib/core/defaults.dart', 'const n = "White Label App";'),
      ]);
      expect(r.issues.errors, isEmpty);
    });
  });
}
