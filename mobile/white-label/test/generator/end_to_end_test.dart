import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

import '../../tool/merchant_generator/cli.dart';
import '../../tool/merchant_generator/export_verifier.dart';
import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/transforms.dart';
import '../../tool/merchant_generator/zip_writer.dart';
import 'real_template.dart';
import 'synthetic_merchants.dart';

/// The whole pipeline (every transform) on the real master template and the two
/// synthetic merchants, with the hashed former-merchant denylist. This is the
/// test that says "the template plus a manifest gives a merchant source tree
/// that carries nothing of another merchant or of the former one".
void main() {
  final denylist = LegacyIdentityDenylist.fromJson(jsonDecode(
      File('tool/merchant_generator/legacy_identity_denylist.json')
          .readAsStringSync()));

  GenerationResult full(SyntheticMerchant m) => generateMerchantSource(
        template: realTemplate,
        descriptor: realDescriptor,
        manifestJson: m.manifestCopy(),
        bundle: m.bundleCopy(),
        transforms: allTransforms,
        denylist: denylist,
      );

  final acme = acmeMerchant();
  final bravo = bravoMerchant();
  final a = full(acme);
  final b = full(bravo);

  test('both merchants generate with the real template and the denylist', () {
    expect(a.issues.errors.map((i) => '${i.code} ${i.field}'), isEmpty);
    expect(b.issues.errors.map((i) => '${i.code} ${i.field}'), isEmpty);
  });

  test(
      'every file that carries the merchant\'s iOS identity agrees with the rest',
      () {
    // Four files in one export state the bundle id, and each is read by a
    // different tool: Xcode (the xcconfig), the Dart build (the defines),
    // FirebaseCore (the plist) and the store upload (the publishing record).
    // Two of them disagreeing is not a build failure — it is an app that
    // installs and then cannot reach Firebase, which is exactly the kind of
    // defect no machine without a device would see.
    for (final tree in [a.tree!, b.tree!]) {
      final xcconfig = tree.text('ios/Flutter/Merchant.xcconfig')!;
      final idLine = xcconfig
          .split('\n')
          .firstWhere((l) => l.trimLeft().startsWith('IOS_BUNDLE_ID'));
      final fromXcconfig = idLine.split('=')[1].trim();

      final defines =
          jsonDecode(tree.text('white_label/merchant.defines.json')!) as Map;
      final plist = tree.text('ios/Runner/GoogleService-Info.plist')!;
      final publishing =
          jsonDecode(tree.text('white_label/publishing.json')!) as Map;

      expect(defines['IOS_BUNDLE_ID'], fromXcconfig);
      expect((publishing['ios'] as Map)['bundle_id'], fromXcconfig);
      // The plist is the merchant's own file, copied in unchanged: the
      // registration it carries has to be the one this app will run as.
      expect(plist, contains('<string>$fromXcconfig</string>'),
          reason: 'the Firebase client file is for another bundle id');
      expect(defines['FIREBASE_IOS_APP_ID'], isNotEmpty,
          reason: 'no iOS registration matched the bundle id, so the defines '
              'would ship empty and iOS Firebase would never initialise');
    }
  });

  test('a Firebase client file for another app is refused at generation', () {
    // The merchant uploads this file; picking the wrong project or the wrong
    // app inside it is an ordinary human mistake, and it must not survive into
    // a source tree that a merchant then builds and submits.
    final wrong = acmeMerchant();
    final bundle = wrong.bundleCopy();
    bundle['firebase/GoogleService-Info.plist'] = utf8.encode(utf8
        .decode(bundle['firebase/GoogleService-Info.plist']!)
        .replaceAll('com.acme.shop', 'com.someone-else.app'));
    final result = generateMerchantSource(
      template: realTemplate,
      descriptor: realDescriptor,
      manifestJson: wrong.manifestCopy(),
      bundle: bundle,
      transforms: allTransforms,
      denylist: denylist,
    );
    expect(result.issues.errors, isNotEmpty,
        reason: 'a plist that names another bundle id must stop the export');
    expect(result.issues.errors.map((i) => i.code).join(' '),
        contains('firebase'));
  });

  test('the export carries no document, test, evidence or repository tooling',
      () {
    for (final tree in [a.tree!, b.tree!]) {
      for (final p in tree.paths) {
        expect(
            p.startsWith('test/') ||
                p.startsWith('.claude/') ||
                p.startsWith('.github/') ||
                p.startsWith('docs/discovery/') ||
                p.startsWith('docs/project/') ||
                p.startsWith('docs/integration/') ||
                p.startsWith('docs/architecture/') ||
                p == 'CLAUDE.md' ||
                p == 'AGENTS.md' ||
                p == 'README.md' ||
                p == 'firebase.json' ||
                p.startsWith('tool/merchant_generator/'),
            isFalse,
            reason: p);
      }
    }
  });

  test('no key material, environment file or machine-local file is exported',
      () {
    for (final tree in [a.tree!, b.tree!]) {
      for (final p in tree.paths) {
        expect(
            RegExp(r'\.(jks|keystore|p12|pfx|p8|pem|mobileprovision|cer|env)$')
                .hasMatch(p),
            isFalse,
            reason: p);
        expect(p.endsWith('key.properties'), isFalse, reason: p);
        expect(p.endsWith('local.properties'), isFalse, reason: p);
      }
    }
  });

  test(
      "none of A's identifiers appear in what B's generation wrote, and vice "
      'versa', () {
    final onlyB = merchantSpecificText(b);
    for (final id in acme.identifiers) {
      expect(onlyB, isNot(contains(id.toLowerCase())), reason: id);
    }
    final onlyA = merchantSpecificText(a);
    for (final id in bravo.identifiers) {
      expect(onlyA, isNot(contains(id.toLowerCase())), reason: id);
    }
  });

  test('every merchant identifier appears where it must', () {
    final text = merchantSpecificText(a);
    for (final needle in [
      'com.acme.shop',
      'acmeshop',
      'acme-shop-1a2b3',
      '482915037264',
      'st_01hzacme0001',
    ]) {
      expect(text, contains(needle), reason: needle);
    }
  });

  test('the two sources differ and each is internally consistent', () {
    expect(a.tree!.contentHash(), isNot(b.tree!.contentHash()));
    final defines =
        jsonDecode(a.tree!.text('white_label/merchant.defines.json')!)
            as Map<String, Object?>;
    expect(defines['ANDROID_APPLICATION_ID'], 'com.acme.shop');
    expect(a.tree!.text('android/merchant.properties'),
        contains('applicationId=com.acme.shop'));
    expect(a.tree!.text('ios/Flutter/Merchant.xcconfig'),
        contains('IOS_BUNDLE_ID = com.acme.shop'));
    expect(a.tree!.text('pubspec.yaml'), contains('version: 2.1.0+14'));
  });

  test('two runs give byte-identical trees and archives', () {
    final again = full(acme);
    expect(again.tree!.contentHash(), a.tree!.contentHash());
    expect(writeZip(again.tree!), writeZip(a.tree!));
  });

  test('the template is untouched by either generation', () {
    final before = realTemplate.contentHash();
    full(acme);
    full(bravo);
    expect(realTemplate.contentHash(), before);
  });

  test('the export metadata matches the tree it describes', () {
    final meta = jsonDecode(a.tree!.text('merchant-export.json')!)
        as Map<String, Object?>;
    expect(
        (meta['template'] as Map)['tree_sha256'], realTemplate.contentHash());
    expect(meta['merchant_files'], contains('android/merchant.properties'));
    expect(meta['merchant_files'], contains('ios/Flutter/Merchant.xcconfig'));
    expect(meta['merchant_files'], isNot(contains('lib/main.dart')));
  });

  test('a production build cannot start from the template identity', () {
    // The export has no APP_ENV=development profile and no template defines.
    final defines =
        jsonDecode(a.tree!.text('white_label/merchant.defines.json')!)
            as Map<String, Object?>;
    expect(defines['APP_ENV'], 'production');
    for (final v in defines.values) {
      expect('$v', isNot(contains('template.invalid')));
      expect('$v', isNot(contains('com.example')));
    }
    expect(a.tree!.has('white_label/dev.json'), isFalse);
  });

  test('warnings, if any, are not errors', () {
    expect(a.issues.where((i) => i.severity == ConfigSeverity.error), isEmpty);
  });

  test(
      'the command-line tool writes exactly the tree the library produces, '
      'and a ZIP of it', () {
    final tmp = Directory.systemTemp.createTempSync('e2e_cli');
    addTearDown(() => tmp.deleteSync(recursive: true));
    final bundle = Directory('${tmp.path}/bundle')..createSync();
    acme.writeBundle(bundle);
    final manifest = File('${tmp.path}/manifest.json')
      ..writeAsStringSync(jsonEncode(acme.manifest));
    final out = '${tmp.path}/out';
    final zip = '${tmp.path}/acme.zip';
    final log = StringBuffer();
    final code = runGenerator([
      '--manifest',
      manifest.path,
      '--bundle',
      bundle.path,
      '--out',
      out,
      '--zip',
      zip,
      '--template-root',
      Directory.current.path,
    ], out: log, err: log);
    expect(code, 0, reason: log.toString());
    final written = Directory(out)
        .listSync(recursive: true)
        .whereType<File>()
        .map((f) => f.path.substring(out.length + 1))
        .toList()
      ..sort();
    expect(written, a.tree!.paths.toList());
    expect(FileTree.read(Directory(out), written).contentHash(),
        a.tree!.contentHash());
    expect(File(zip).readAsBytesSync(), writeZip(a.tree!));
    // The CLI used the template's own denylist: nothing was skipped.
    expect(log.toString(), isNot(contains('denylist found')));
  });

  group('an unpacked template (no git), as a platform operator would hold it',
      () {
    late Directory tmp;
    setUpAll(() => tmp = Directory.systemTemp.createTempSync('e2e_unpacked'));
    tearDownAll(() => tmp.deleteSync(recursive: true));

    bool isUtf8(List<int> bytes) {
      try {
        utf8.decode(bytes);
        return true;
      } on FormatException {
        return false;
      }
    }

    /// The real template written to [name] as files: LF as committed, or the
    /// CRLF a Windows checkout without .gitattributes would write (every
    /// NUL-free UTF-8 file except the preserved licence texts).
    Directory unpack(String name,
        {bool crlf = false, Map<String, String> extra = const {}}) {
      final dir = Directory('${tmp.path}/$name')..createSync();
      for (final p in realTemplate.paths) {
        var bytes = realTemplate.bytes(p)!;
        if (crlf &&
            !realDescriptor.preserveLineEndings.any(p.startsWith) &&
            !bytes.contains(0) &&
            isUtf8(bytes)) {
          bytes = utf8.encode(utf8.decode(bytes).replaceAll('\n', '\r\n'));
        }
        File('${dir.path}/$p')
          ..createSync(recursive: true)
          ..writeAsBytesSync(bytes);
      }
      for (final f in [
        'tool/merchant_generator/template.json',
        'tool/merchant_generator/legacy_identity_denylist.json',
      ]) {
        File('${dir.path}/$f')
          ..createSync(recursive: true)
          ..writeAsBytesSync(File(f).readAsBytesSync());
      }
      extra.forEach((p, text) => File('${dir.path}/$p')
        ..createSync(recursive: true)
        ..writeAsStringSync(text));
      return dir;
    }

    String generate(Directory template, String name) {
      final bundle = Directory('${tmp.path}/bundle_$name')..createSync();
      acme.writeBundle(bundle);
      final manifest = File('${tmp.path}/manifest_$name.json')
        ..writeAsStringSync(jsonEncode(acme.manifest));
      final out = '${tmp.path}/out_$name';
      final log = StringBuffer();
      final code = runGenerator([
        '--manifest',
        manifest.path,
        '--bundle',
        bundle.path,
        '--out',
        out,
        '--template-root',
        template.path,
      ], out: log, err: log);
      expect(code, 0, reason: log.toString());
      return out;
    }

    test(
        'foreign Firebase client files and build output are not exported, and '
        'a CRLF checkout gives the same export (F1, F8, F16)', () {
      const foreign = {
        'ios/Runner/GoogleService-Info 2.plist': '<plist/>',
        'android/app/google-services (1).json': '{}',
        'android/app/google-services-prod.json': '{}',
        'ios/Flutter/App.framework/App': 'binary',
        'ios/Flutter/flutter_assets/AssetManifest.json': '{}',
        'ios/Flutter/app.zip': 'zip',
        'ios/ServiceDefinitions.json': '{}',
        'android/.kotlin/sessions/a.salive': 'x',
        'android/app/.cxx/a': 'x',
        'android/captures/a.png': 'x',
        'ios/Podfile.lock': 'x',
      };
      final lf = generate(unpack('lf', extra: foreign), 'lf');
      final crlf = generate(unpack('crlf', crlf: true, extra: foreign), 'crlf');
      final a = FileTree.readDirectory(Directory(lf));
      final b = FileTree.readDirectory(Directory(crlf));
      for (final tree in [a, b]) {
        for (final p in foreign.keys) {
          expect(tree.has(p), isFalse, reason: p);
        }
        // Both output checks agree with that.
        expect(
            verifyExportTree(tree).map((i) => '${i.code} ${i.field}'), isEmpty);
        expect(tree.has('android/app/google-services.json'), isTrue,
            reason: 'the generator\'s own Firebase files are still written');
      }
      expect(File('$crlf/merchant-export.json').readAsStringSync(),
          File('$lf/merchant-export.json').readAsStringSync(),
          reason: 'template.tree_sha256 and source_tree_sha256 must agree');
      expect(b.contentHash(), a.contentHash());
    });
  });
}
