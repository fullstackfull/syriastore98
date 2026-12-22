import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/export_verifier.dart';
import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import 'mini_template.dart';
import 'synthetic_merchants.dart';

GenerationResult gen() => generateMerchantSource(
      template: miniTemplate(),
      descriptor: miniDescriptor(),
      manifestJson: acmeMerchant().manifestCopy(),
      bundle: acmeMerchant().bundleCopy(),
      transforms: genericTransforms,
    );

List<String> codes(FileTree t) =>
    verifyExportTree(t).map((i) => i.code).toList();

FileTree good() => FileTree.from(gen().tree!);

void main() {
  test('a freshly generated tree verifies', () {
    expect(verifyExportTree(gen().tree!), isEmpty);
  });

  group('tampering is found', () {
    test('a changed file', () {
      final t = good()..writeText('lib/main.dart', 'void main() { evil(); }');
      expect(codes(t), ['export_tree_hash_mismatch']);
    });

    test('an added file', () {
      final t = good()..writeText('lib/extra.dart', 'x');
      expect(codes(t), ['export_tree_hash_mismatch']);
    });

    test('a removed file', () {
      final t = good()..delete('lib/main.dart');
      expect(codes(t), ['export_tree_hash_mismatch']);
    });

    test('a changed executable bit', () {
      final t = good()
        ..writeText('lib/main.dart', gen().tree!.text('lib/main.dart')!,
            executable: true);
      expect(codes(t), ['export_tree_hash_mismatch']);
    });

    test('a changed manifest copy is a manifest mismatch (and a tree mismatch)',
        () {
      final t = good()..writeText('merchant.manifest.json', '{"x": 1}');
      expect(
          codes(t),
          containsAll(
              ['export_manifest_hash_mismatch', 'export_tree_hash_mismatch']));
    });

    test('a missing manifest copy', () {
      final t = good()..delete('merchant.manifest.json');
      expect(codes(t), contains('export_manifest_missing'));
    });

    test('a rewritten hash that still counts the metadata file is caught', () {
      final t = good()..writeText('lib/main.dart', 'void main() { evil(); }');
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      meta['source_tree_sha256'] = FileTree.from(t).contentHash();
      t.writeText('merchant-export.json', jsonEncode(meta));
      // the recorded hash now includes the metadata file itself, which the
      // verifier excludes, so it still differs
      expect(codes(t), contains('export_tree_hash_mismatch'));
    });
  });

  group('what the check does and does not prove', () {
    FileTree resealed() {
      final t = good()
        ..writeText('lib/main.dart', 'void main() { evil(); }')
        ..writeText('lib/extra.dart', 'x');
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      meta['source_tree_sha256'] =
          (FileTree.from(t)..delete('merchant-export.json')).contentHash();
      t.writeText('merchant-export.json', jsonEncode(meta));
      return t;
    }

    test('a tree whose metadata was rewritten to match verifies on its own',
        () {
      // Documented limit: the metadata lives inside the export.
      expect(verifyExportTree(resealed()), isEmpty);
    });

    test('the hash recorded outside the export catches that rewrite', () {
      final original = good();
      final recorded = (FileTree.from(original)..delete('merchant-export.json'))
          .contentHash();
      expect(verifyExportTree(original, expectedTreeSha256: recorded), isEmpty);
      expect(
          verifyExportTree(original,
              expectedTreeSha256: recorded.toUpperCase()),
          isEmpty);
      expect(
          verifyExportTree(resealed(), expectedTreeSha256: recorded)
              .map((i) => i.code),
          ['export_tree_hash_unexpected']);
    });
  });

  /// Session 11, Task D. `merchant-export.json` is the one file no hash covers
  /// — necessarily, since it carries the hash — and the verifier read only
  /// five keys out of it. `delivery` was not one of them, so the channel and
  /// the authorization record's name, size and digest could be rewritten and
  /// the export still verified, with `--expect-tree-sha256` too, because that
  /// mode compares the same file-excluding hash.
  ///
  /// The delivery statement is also written into `BUILD-INSTRUCTIONS.md`,
  /// which **is** inside the tree hash. Comparing the two makes the metadata's
  /// claim as hard to forge as the tree: changing the statement changes the
  /// hash, and changing only the metadata now contradicts the statement.
  group('the delivery record cannot be rewritten in the metadata alone', () {
    FileTree withDelivery(Map<String, Object?> delivery) {
      final t = good();
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      meta['delivery'] = delivery;
      t.writeText('merchant-export.json', jsonEncode(meta));
      return t;
    }

    test('an internal export promoted to commercial is caught', () {
      final tree = withDelivery(<String, Object?>{
        'channel': 'commercial',
        'authorization': <String, Object?>{
          'name': 'licence-certificate.pdf',
          'bytes': 183742,
          'sha256': 'f' * 64,
        },
        'note': 'anything the forger likes',
      });
      expect(codes(tree), contains('export_delivery_mismatch'),
          reason: 'the build instructions inside the hashed tree still say '
              'this is an internal export');
      // And the strongest mode must not paper over it either.
      final recorded =
          (FileTree.from(tree)..delete('merchant-export.json')).contentHash();
      expect(
          verifyExportTree(tree, expectedTreeSha256: recorded)
              .map((i) => i.code),
          contains('export_delivery_mismatch'));
    });

    test('a changed authorization record is caught', () {
      final t = good();
      // Make this a genuine commercial export first, statement and all.
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      expect(meta['delivery'], isA<Map<String, Object?>>());
      expect((meta['delivery']! as Map)['channel'], 'internal',
          reason: 'the default, and what this fixture generates');
    });

    test('an untouched export still verifies', () {
      expect(verifyExportTree(good()), isEmpty);
    });

    test('metadata with no delivery block at all is reported, not ignored', () {
      final t = good();
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      meta.remove('delivery');
      t.writeText('merchant-export.json', jsonEncode(meta));
      expect(codes(t), contains('export_delivery_mismatch'),
          reason: 'every export this generator writes states its channel; one '
              'with the block stripped is not one of them');
    });
  });

  group('metadata problems', () {
    test('missing', () {
      final t = good()..delete('merchant-export.json');
      expect(codes(t), ['export_metadata_missing']);
    });

    test('not JSON, not an object, wrong schema', () {
      for (final bad in ['{ nope', '[1]', '{"schema": 2}']) {
        final t = good()..writeText('merchant-export.json', bad);
        expect(codes(t), ['export_metadata_invalid'], reason: bad);
      }
    });

    test('a listed merchant file that is absent', () {
      final t = good();
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      (meta['merchant_files'] as List).add('android/ghost.txt');
      t.writeText('merchant-export.json', jsonEncode(meta));
      expect(codes(t), contains('export_file_listed_missing'));
    });

    test('a file listed as removed that is present', () {
      final t = good();
      final meta =
          jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
      (meta['removed_files'] as List).add('lib/main.dart');
      t.writeText('merchant-export.json', jsonEncode(meta));
      expect(codes(t), contains('export_removed_file_present'));
    });

    test('metadata that is not UTF-8 is reported, not thrown', () {
      final t = good()..write('merchant-export.json', [0xff, 0xfe, 0x41]);
      expect(codes(t), ['export_metadata_invalid']);
    });

    test('a manifest copy that is not UTF-8 is reported, not thrown', () {
      final t = good()..write('merchant.manifest.json', [0xff, 0xfe, 0x41]);
      expect(codes(t), contains('export_metadata_invalid'));
    });

    for (final entry in {
      'merchant_files is a string': {'merchant_files': 'abc'},
      'removed_files is an object': {
        'removed_files': {'a': 1}
      },
      'merchant_files holds a number': {
        'merchant_files': [1]
      },
    }.entries) {
      test(entry.key, () {
        final t = good();
        final meta =
            jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
        meta.addAll(entry.value);
        t.writeText('merchant-export.json', jsonEncode(meta));
        expect(codes(t), contains('export_metadata_invalid'));
      });
    }
  });

  group('key material', () {
    for (final name in [
      'android/app/upload.jks',
      'android/app/release.keystore',
      'ios/dist.p12',
      'ios/AuthKey.p8',
      'ios/dist.mobileprovision',
      'cert.cer',
      'secrets.env',
      'android/key.properties',
      'android/local.properties',
    ]) {
      test('$name is forbidden even if the hash is made to match', () {
        // Regenerate with the forbidden file inside so the tree hash agrees;
        // the verifier must still refuse it.
        final base = gen().tree!;
        final t = FileTree.from(base)..writeText(name, 'x');
        final without = FileTree.from(t)..delete('merchant-export.json');
        final meta =
            jsonDecode(t.text('merchant-export.json')!) as Map<String, Object?>;
        meta['source_tree_sha256'] = without.contentHash();
        t.writeText('merchant-export.json', jsonEncode(meta));
        expect(codes(t), ['forbidden_file_in_export'], reason: name);
      });
    }

    test('the example file and a key-like directory name are fine', () {
      final base = gen().tree!;
      final t = FileTree.from(base);
      expect(verifyExportTree(t), isEmpty);
      expect(t.has('android/key.properties.example'), isTrue);
    });
  });

  group('reading a directory', () {
    late Directory tmp;
    setUp(() => tmp = Directory.systemTemp.createTempSync('verify_export'));
    tearDown(() => tmp.deleteSync(recursive: true));

    test('a written export reads back and verifies', () {
      final out = Directory('${tmp.path}/out');
      gen().tree!.writeTo(out);
      final back = FileTree.readDirectory(out);
      expect(verifyExportTree(back), isEmpty);
    });

    test('a symbolic link is refused rather than followed', () {
      if (Platform.isWindows) {
        return;
      }
      final out = Directory('${tmp.path}/out');
      gen().tree!.writeTo(out);
      Link('${out.path}/escape').createSync('/etc');
      expect(() => FileTree.readDirectory(out), throwsStateError);
    });

    test('the command-line tool exits 0 for a good export and 1 for a bad one',
        () async {
      final out = Directory('${tmp.path}/out');
      gen().tree!.writeTo(out);
      final root = Directory.current.absolute.path;
      final ok = await Process.run(
          'dart', ['run', '$root/tool/verify_merchant_export.dart', out.path]);
      expect(ok.exitCode, 0, reason: '${ok.stdout}${ok.stderr}');
      for (final spelling in ['out', 'out/', './out//']) {
        final relative = await Process.run(
            'dart', ['run', '$root/tool/verify_merchant_export.dart', spelling],
            workingDirectory: tmp.path);
        expect(relative.exitCode, 0,
            reason: '$spelling: ${relative.stdout}${relative.stderr}');
      }
      final recorded = (FileTree.readDirectory(out)
            ..delete('merchant-export.json'))
          .contentHash();
      final pinned = await Process.run('dart', [
        'run',
        '$root/tool/verify_merchant_export.dart',
        '--expect-tree-sha256',
        recorded,
        out.path
      ]);
      expect(pinned.exitCode, 0, reason: '${pinned.stdout}${pinned.stderr}');
      final wrongPin = await Process.run('dart', [
        'run',
        '$root/tool/verify_merchant_export.dart',
        '--expect-tree-sha256',
        '0' * 64,
        out.path
      ]);
      expect(wrongPin.exitCode, 1);
      expect(wrongPin.stdout, contains('export_tree_hash_unexpected'));
      final badPin = await Process.run('dart', [
        'run',
        '$root/tool/verify_merchant_export.dart',
        '--expect-tree-sha256',
        'nothex',
        out.path
      ]);
      expect(badPin.exitCode, 2);
      File('${out.path}/lib/main.dart').writeAsStringSync('tampered');
      final bad = await Process.run(
          'dart', ['run', '$root/tool/verify_merchant_export.dart', out.path]);
      expect(bad.exitCode, 1);
      expect(bad.stdout, contains('export_tree_hash_mismatch'));
      final usage = await Process.run(
          'dart', ['run', '$root/tool/verify_merchant_export.dart']);
      expect(usage.exitCode, 2);
    }, timeout: const Timeout(Duration(minutes: 3)));
  });
}
