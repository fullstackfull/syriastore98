import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import '../../tool/merchant_generator/generator.dart';
import 'synthetic_merchants.dart';

/// The stored manifests and their canonical JSON are the corpus a second
/// implementation (the PHP platform) is checked against: parsing is not enough,
/// the canonical form (sorted keys, two-space indent, LF, trailing newline,
/// unescaped Unicode) and its SHA-256 must agree byte for byte.
///
/// To refresh after a deliberate change to the synthetic merchants:
///   UPDATE_MANIFEST_FIXTURES=1 flutter test --no-pub test/generator/manifest_fixtures_test.dart
void main() {
  final update = Platform.environment['UPDATE_MANIFEST_FIXTURES'] == '1';
  const dir = 'test/fixtures/manifests';

  for (final merchant in [acmeMerchant(), bravoMerchant()]) {
    final name = merchant.name;
    final canonical = canonicalJson(merchant.manifest);

    test('$name: the stored manifest and its canonical form match the code',
        () {
      if (update) {
        Directory(dir).createSync(recursive: true);
        File('$dir/$name.manifest.json').writeAsStringSync(
            const JsonEncoder.withIndent('    ').convert(merchant.manifest));
        File('$dir/$name.canonical.json').writeAsStringSync(canonical);
        File('$dir/$name.canonical.sha256')
            .writeAsStringSync('${sha256OfString(canonical)}\n');
      }
      final stored =
          jsonDecode(File('$dir/$name.manifest.json').readAsStringSync());
      expect(stored, merchant.manifest, reason: 'the stored manifest drifted');
      expect(File('$dir/$name.canonical.json').readAsStringSync(), canonical);
      expect(File('$dir/$name.canonical.sha256').readAsStringSync().trim(),
          sha256OfString(canonical));
    });

    test('$name: canonicalising the stored manifest is a fixed point', () {
      final stored =
          jsonDecode(File('$dir/$name.manifest.json').readAsStringSync());
      expect(canonicalJson(stored), canonical);
      expect(canonicalJson(jsonDecode(canonical)), canonical);
    });
  }

  test('the corpus covers non-ASCII text and nesting', () {
    final text = File('$dir/acme.canonical.json').readAsStringSync();
    expect(text, contains('متجر أكمي'));
    expect(text, endsWith('}\n'));
    expect(text, isNot(contains('\r')));
  });

  test('the README explains what the corpus is for', () {
    expect(File('$dir/README.md').readAsStringSync(), contains('canonical'));
  });
}
