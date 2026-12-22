import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import '../../tool/merchant_generator/export_verifier.dart';
import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/forbidden_files.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/template_descriptor.dart';

TemplateDescriptor _real() =>
    loadTemplateDescriptor(File('tool/merchant_generator/template.json'));

void main() {
  group('isSecretFileName', () {
    test('key and certificate material, in any case and at any depth', () {
      for (final p in [
        'a.jks',
        'android/app/upload.JKS',
        'x/y/release.keystore',
        'ios/cert.PEM',
        'ios/dist.p12',
        'ios/dist.PFX',
        'ios/AuthKey_ABC.p8',
        'ios/Runner/x.mobileprovision',
        'ios/x.cer',
        'android/app/server.key',
      ]) {
        expect(isSecretFileName(p), isTrue, reason: p);
      }
    });

    test('properties and environment files, with variants', () {
      for (final p in [
        'android/key.properties',
        'android/Key.properties',
        'android/app/release-key.properties',
        'android/local.properties',
        'android/key.properties.bak',
        'android/key.properties~',
        'android/key.properties.old',
        '.env',
        'android/app/.env.local',
        'android/app/.env.production',
        'android/.envrc',
        'config/prod.env',
      ]) {
        expect(isSecretFileName(p), isTrue, reason: p);
      }
    });

    test('service accounts, Admin SDK files and credentials', () {
      for (final p in [
        'android/app/serviceAccountKey.json',
        'android/app/service_account.json',
        'android/app/service-account-x.json',
        'android/app/p-firebase-adminsdk-abc-1234.json',
        'android/app/firebase-adminsdk.json',
        'android/app/Firebase-AdminSDK-key.json',
        'fastlane/play-api-key.json',
        'fastlane/play-api-key-prod.json',
        'android/app/credentials.json',
        'android/app/Credentials.JSON',
      ]) {
        expect(isSecretFileName(p), isTrue, reason: p);
      }
    });

    test('Firebase client files outside the two places the generator writes',
        () {
      for (final p in [
        'android/app/sub/google-services.json',
        'google-services.json',
        'android/app/google-services.json.bak',
        'ios/GoogleService-Info.plist',
        'ios/Other/GoogleService-Info.plist',
      ]) {
        expect(isSecretFileName(p), isTrue, reason: p);
      }
      // The two generator-owned paths are not a name problem; whether they are
      // allowed is decided by who wrote them.
      expect(isSecretFileName('android/app/google-services.json'), isTrue);
      expect(isSecretFileName('ios/Runner/GoogleService-Info.plist'), isTrue);
    });

    test('a Firebase client file is refused under any decorated name (F1)', () {
      // Browser duplicates, environment copies and renamed downloads are as
      // foreign as the canonical name: only the two generator-owned paths may
      // carry one, and those are allowed by who writes them, not by the name.
      for (final p in [
        'android/app/google-services (1).json',
        'android/app/google-services-prod.json',
        'android/app/Google-Services_2.JSON',
        'android/app/google-services.release.json',
        'android/app/google-services (1).json.bak',
        'ios/Runner/GoogleService-Info 2.plist',
        'ios/Runner/GoogleService-Info-prod.plist',
        'ios/Runner/googleservice-info (copy).PLIST',
        'GoogleService-Info.dev.plist',
      ]) {
        expect(isSecretFileName(p), isTrue, reason: p);
        expect(_real().isExported(p), isFalse, reason: p);
      }
    });

    test('names that only look similar are not Firebase client files', () {
      for (final p in [
        'lib/google_services_helper.dart',
        'lib/core/google-services.dart',
        'android/app/google-services.gradle',
        'ios/Runner/GoogleService-Info.md',
        'assets/language/google-services.txt',
      ]) {
        expect(isSecretFileName(p), isFalse, reason: p);
      }
    });

    test('ordinary names are not flagged', () {
      for (final p in [
        'lib/main.dart',
        'android/app/build.gradle.kts',
        'android/app/src/main/res/values/strings.xml',
        'assets/images/logo.png',
        'pubspec.yaml',
        'lib/core/firebase/firebase_client_config.dart',
        'lib/keys.dart',
        'assets/language/en.json',
        'lib/environment.dart',
        'lib/credentials_screen.dart',
        'android/gradle.properties',
        'assets/licenses/tajawal-OFL.txt',
      ]) {
        expect(isSecretFileName(p), isFalse, reason: p);
      }
    });

    test('a name with a newline cannot slip past a pattern', () {
      expect(isSecretFileName('android/a\nb/key.properties'), isTrue);
      expect(isSecretFileName('android/app/key\n.properties'), isFalse,
          reason: 'a different file name; only exact names count');
    });
  });

  group('filesWithPrivateKeyMaterial', () {
    final pem = '-----BEGIN ${'PRIVATE'} KEY-----\n'
        '${'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7' * 3}\n'
        '-----END ${'PRIVATE'} KEY-----\n';

    test('finds a PEM block in a file of any name', () {
      final t = FileTree()
        ..writeText('lib/notes.txt', 'header\n$pem')
        ..writeText('lib/ok.dart', 'void main() {}');
      expect(filesWithPrivateKeyMaterial(t), ['lib/notes.txt']);
    });

    test('finds a service-account JSON private_key with escaped newlines', () {
      final body = pem.replaceAll('\n', r'\n');
      final t = FileTree()
        ..writeText('assets/x.json', '{"type":"x","private_key":"$body"}');
      expect(filesWithPrivateKeyMaterial(t), ['assets/x.json']);
    });

    test('a legacy OpenSSL key with Proc-Type/DEK-Info headers is found (F2)',
        () {
      for (final kind in ['RSA', 'EC', 'DSA', 'ENCRYPTED']) {
        final key = '-----BEGIN $kind ${'PRIVATE'} KEY-----\n'
            'Proc-Type: 4,ENCRYPTED\n'
            'DEK-Info: AES-128-CBC,0123456789ABCDEF0123456789ABCDEF\n'
            '\n'
            '${'MIIEowIBAAKCAQEAuTzk7Qh0S1vV3Zq2lJ9x8wYb4c5d6e7f' * 2}\n'
            '-----END $kind ${'PRIVATE'} KEY-----\n';
        final t = FileTree()..writeText('deploy_key', key);
        expect(filesWithPrivateKeyMaterial(t), ['deploy_key'], reason: kind);
      }
    });

    test('the same legacy key inside JSON with escaped newlines is found', () {
      final body = ('-----BEGIN RSA ${'PRIVATE'} KEY-----\n'
              'Proc-Type: 4,ENCRYPTED\n'
              'DEK-Info: DES-EDE3-CBC,ABCDEF0123456789\n\n'
              '${'MIIEowIBAAKCAQEAuTzk7Qh0S1vV3Zq2lJ9x8wYb4c5d6e7f' * 2}\n')
          .replaceAll('\n', r'\n');
      final t = FileTree()..writeText('assets/x.json', '{"k":"$body"}');
      expect(filesWithPrivateKeyMaterial(t), ['assets/x.json']);
    });

    test('a PGP private key block with armour headers is found (F2)', () {
      final key = '-----BEGIN PGP ${'PRIVATE'} KEY BLOCK-----\n'
          'Version: GnuPG v2\n'
          'Comment: made up for a test\n'
          '\n'
          '${'lQOYBGQexample0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ' * 2}\n'
          '-----END PGP ${'PRIVATE'} KEY BLOCK-----\n';
      final t = FileTree()..writeText('docs/signing.asc', key);
      expect(filesWithPrivateKeyMaterial(t), ['docs/signing.asc']);
      // The same block with no armour headers at all.
      final bare = '-----BEGIN PGP ${'PRIVATE'} KEY BLOCK-----\n\n'
          '${'lQOYBGQexample0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ' * 2}\n';
      expect(filesWithPrivateKeyMaterial(FileTree()..writeText('b.asc', bare)),
          ['b.asc']);
    });

    test('a PGP public key block is not key material', () {
      final key = '-----BEGIN PGP PUBLIC KEY BLOCK-----\n\n'
          '${'mQENBGQexample0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ' * 2}\n';
      expect(filesWithPrivateKeyMaterial(FileTree()..writeText('k.asc', key)),
          isEmpty);
    });

    test('UTF-16 text (BOM, or NUL-interleaved without one) is decoded (F2)',
        () {
      final pem = '-----BEGIN ${'PRIVATE'} KEY-----\n'
          '${'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7' * 3}\n'
          '-----END ${'PRIVATE'} KEY-----\n';
      List<int> utf16(String s, {required bool le, required bool bom}) => [
            if (bom) ...(le ? [0xFF, 0xFE] : [0xFE, 0xFF]),
            for (final u in s.codeUnits)
              ...(le ? [u & 0xFF, u >> 8] : [u >> 8, u & 0xFF]),
          ];
      final t = FileTree()
        ..write('a/le_bom.txt', utf16(pem, le: true, bom: true))
        ..write('a/be_bom.txt', utf16(pem, le: false, bom: true))
        ..write('a/le_nobom.txt', utf16(pem, le: true, bom: false))
        ..write('a/be_nobom.txt', utf16(pem, le: false, bom: false))
        ..write('a/clean_le.txt',
            utf16('nothing to see here\n', le: true, bom: true));
      expect(filesWithPrivateKeyMaterial(t), [
        'a/be_bom.txt',
        'a/be_nobom.txt',
        'a/le_bom.txt',
        'a/le_nobom.txt',
      ]);
    });

    test('the template\'s own detection pattern is not key material', () {
      final t = FileTree()
        ..writeText(
            'lib/core/firebase/firebase_client_config.dart',
            "r'|\"private_key(_id)?\"\\s*:'\n"
                "r'|-----BEGIN [A-Z ]*PRIVATE KEY-----'\n"
                "r'|<key>\\s*(private_key|client_secret)\\s*</key>',");
      expect(filesWithPrivateKeyMaterial(t), isEmpty);
    });

    test('headers without a body are not key material, in any encoding', () {
      final t = FileTree()
        ..writeText(
            'a.md',
            '-----BEGIN RSA ${'PRIVATE'} KEY-----\nProc-Type: 4,ENCRYPTED\n'
                'DEK-Info: AES-128-CBC,0123456789ABCDEF\n\nshort\n')
        ..writeText('b.md', '-----BEGIN PGP ${'PRIVATE'} KEY BLOCK-----\n')
        ..write('c.txt', [
          0xFF,
          0xFE,
          for (final u in '-----BEGIN ${'PRIVATE'} KEY-----\nshort\n'
              .codeUnits) ...[u, 0],
        ]);
      expect(filesWithPrivateKeyMaterial(t), isEmpty);
    });

    test('a header with no body is not key material', () {
      final t = FileTree()
        ..writeText('a.md', '-----BEGIN ${'PRIVATE'} KEY-----\nshort\n');
      expect(filesWithPrivateKeyMaterial(t), isEmpty);
    });

    test('binary files are skipped, not decoded', () {
      final t = FileTree()
        ..write('a.png', [0x89, 0x50, 0x4e, 0x47, 0, 0, 0xff, 0xfe]);
      expect(filesWithPrivateKeyMaterial(t), isEmpty);
    });
  });

  /// Session 11, Task D. The content scan used to `continue` past any file
  /// over 2 MiB and record nothing — no issue, no warning, no list of what it
  /// skipped — while both callers treat it as their only content-based control
  /// and the CLI prints "no key material" with no size caveat.
  ///
  /// The blind spot is not hypothetical: `assets/` is exported whole and
  /// already contains a file over the limit, and a merchant's own slot file
  /// may be up to 8 MiB, four times it.
  group('a file larger than the full-text limit', () {
    final pem = '-----BEGIN ${'PRIVATE'} KEY-----\n'
        '${'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC7' * 3}\n'
        '-----END ${'PRIVATE'} KEY-----\n';

    /// Three megabytes of filler with [secret] buried in the middle, as a
    /// doctored asset would look.
    String padded(String secret) {
      const half = 1500 * 1024;
      return '${'a' * half}\n$secret\n${'b' * half}';
    }

    test('is still scanned for key material', () {
      final t = FileTree()..writeText('assets/music/loop.wav', padded(pem));
      expect(filesWithPrivateKeyMaterial(t), ['assets/music/loop.wav'],
          reason: 'skipping it silently is the one outcome the callers cannot '
              'distinguish from a clean file');
    });

    test('is scanned in UTF-16 too', () {
      final utf16 = <int>[0xFF, 0xFE];
      for (final unit in padded(pem).codeUnits) {
        utf16.addAll([unit & 0xFF, (unit >> 8) & 0xFF]);
      }
      final t = FileTree()..write('assets/doc.bin', utf16);
      expect(filesWithPrivateKeyMaterial(t), ['assets/doc.bin']);
    });

    test('a large file with no key material is not a finding', () {
      final t = FileTree()
        ..writeText('assets/music/loop.wav', padded('just audio bytes'));
      expect(filesWithPrivateKeyMaterial(t), isEmpty);
    });
  });

  group('the two barriers agree', () {
    final d = _real();

    test('every name-class pattern of never_export is also caught by name', () {
      for (final p in d.neverExport.where((p) => p.startsWith('**/'))) {
        final sample = p.substring(3).replaceAll('*', 'x');
        const machineOutput = ['.apk', '.aab', '.ipa', '.xcuserstate'];
        if (sample.startsWith('GeneratedPluginRegistrant') ||
            sample == '.DS_Store' ||
            machineOutput.any(sample.endsWith)) {
          // Machine output, not a secret: the descriptor alone owns it.
          expect(d.isForbidden('android/app/$sample'), isTrue, reason: sample);
          continue;
        }
        expect(isSecretFileName('android/app/$sample'), isTrue,
            reason: '$p -> $sample');
        expect(d.isForbidden('android/app/$sample'), isTrue, reason: sample);
      }
    });

    test('the descriptor refuses what the name rules refuse, in any case', () {
      for (final p in [
        'android/Key.properties',
        'android/app/upload.JKS',
        'ios/cert.PEM',
        'android/app/.env.local',
        'android/app/serviceAccountKey.json',
        'android/app/credentials.json',
        'android/app/sub/google-services.json',
      ]) {
        expect(d.isForbidden(p), isTrue, reason: p);
        expect(d.isExported(p), isFalse, reason: p);
      }
    });

    test('machine and build output below the platform folders is not exported',
        () {
      for (final p in [
        'android/app/build/outputs/apk/app.apk',
        'android/.gradle/8.0/x.bin',
        'android/build/x',
        'ios/Pods/Pods.xcodeproj/project.pbxproj',
        'ios/Flutter/ephemeral/flutter_lldb_helper.py',
        'ios/build/x',
        'lib/.dart_tool/x',
        'ios/.DS_Store',
        'ios/Runner.xcworkspace/xcuserdata/someone.xcuserdatad/x.xcuserstate',
        'android/app/release/app-release.apk',
        'android/app/release/app-release.aab',
        'ios/Runner.ipa',
      ]) {
        expect(d.isExported(p), isFalse, reason: p);
      }
      expect(
          d.isExported('android/app/src/main/res/values/strings.xml'), isTrue);
    });

    test('the verifier flags what the generator forbids, even re-sealed', () {
      for (final p in [
        'android/app/serviceAccountKey.json',
        'android/app/p-firebase-adminsdk-abc-1234.json',
        'android/app/upload.JKS',
        'android/key.properties.bak',
        'android/app/.env.local',
        'ios/cert.PEM',
      ]) {
        final t = FileTree()..writeText(p, 'x');
        expect(verifyExportTree(_seal(t)).map((i) => i.code),
            contains('forbidden_file_in_export'),
            reason: p);
      }
    });

    test('both output checks flag a decorated Firebase client file (F1)', () {
      for (final p in [
        'android/app/google-services (1).json',
        'ios/Runner/GoogleService-Info-prod.plist',
        'ios/Runner/GoogleService-Info 2.plist',
        'android/app/google-services-prod.json',
      ]) {
        final t = FileTree()..writeText(p, '{}');
        expect(verifyExportTree(_seal(t)).map((i) => i.code),
            contains('forbidden_file_in_export'),
            reason: 'verifier: $p');
        expect(verifyGeneratedTree(t, _real()).map((i) => i.code),
            contains('forbidden_file_in_export'),
            reason: 'generator: $p');
      }
    });

    test('both output checks flag a legacy encrypted key under any name (F2)',
        () {
      final key = '-----BEGIN RSA ${'PRIVATE'} KEY-----\n'
          'Proc-Type: 4,ENCRYPTED\n'
          'DEK-Info: AES-128-CBC,0123456789ABCDEF0123456789ABCDEF\n\n'
          '${'MIIEowIBAAKCAQEAuTzk7Qh0S1vV3Zq2lJ9x8wYb4c5d6e7f' * 2}\n';
      final t = FileTree()..writeText('lib/notes.txt', key);
      expect(verifyExportTree(_seal(t)).map((i) => i.code),
          contains('private_key_material_in_export'));
      expect(verifyGeneratedTree(t, _real()).map((i) => i.code),
          contains('private_key_material_in_export'));
    });

    test('the verifier flags key material hidden under an innocent name', () {
      final pem = '-----BEGIN ${'PRIVATE'} KEY-----\n${'A' * 120}\n';
      final t = FileTree()..writeText('assets/notes.txt', pem);
      expect(verifyExportTree(_seal(t)).map((i) => i.code),
          contains('private_key_material_in_export'));
    });

    test('the two files the generator writes are allowed in an export', () {
      final t = FileTree()
        ..writeText('android/app/google-services.json', '{}')
        ..writeText('ios/Runner/GoogleService-Info.plist', '<plist/>');
      expect(verifyExportTree(_seal(t)).map((i) => i.code),
          isNot(contains('forbidden_file_in_export')));
    });
  });
}

/// A tree with correct metadata around [files], so only the content rules fire.
FileTree _seal(FileTree files) {
  final out = FileTree.from(files)..writeText('merchant.manifest.json', '{}');
  final hash = out.contentHash();
  out.writeText(
      'merchant-export.json',
      jsonEncode({
        'schema': 1,
        'source_tree_sha256': hash,
        'manifest': {
          'sha256': sha256OfString(out.text('merchant.manifest.json')!)
        },
      }));
  return out;
}
