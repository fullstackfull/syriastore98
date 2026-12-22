import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// pubspec.yaml of the reusable template (D-023, TEMPLATE-CONTRACT sections 6
/// and 7): it carries no generator configuration that would rewrite the native
/// identity of a build, no icon-generator block, and it declares the directory
/// that receives the merchant's generated runtime document.
void main() {
  late final String pubspec;
  setUpAll(() => pubspec = File('pubspec.yaml').readAsStringSync());

  group('no identity-rewriting configuration', () {
    test('there is no package_rename block (it hard-coded one app identity)',
        () {
      expect(
          RegExp(r'^package_rename(_config)?\s*:', multiLine: true)
              .hasMatch(pubspec),
          isFalse);
    });

    test('there are no application / bundle identity keys anywhere', () {
      final keys = RegExp(
              r'^\s*(application_name|application_label|package_name|bundle_name|bundle_identifier)\s*:',
              multiLine: true)
          .allMatches(pubspec)
          .map((m) => m.group(1))
          .toList();
      expect(keys, isEmpty);
    });

    test(
        'there is no flutter_launcher_icons block; the plugin stays a dev dependency',
        () {
      expect(
          RegExp(r'^flutter_launcher_icons\s*:', multiLine: true)
              .hasMatch(pubspec),
          isFalse,
          reason: 'icons come from tool/generate_template_assets.py as '
              'pre-sized sets (contract section 4 and 5)');
      expect(
          RegExp(r'^  flutter_launcher_icons:\s*\^', multiLine: true)
              .hasMatch(pubspec),
          isTrue,
          reason: 'dependencies are not this change\'s business');
      expect(
          RegExp(r'^  package_rename:\s*\^', multiLine: true).hasMatch(pubspec),
          isTrue);
    });
  });

  group('assets/config/ receives the generated merchant document', () {
    test('the directory is declared once and exists', () {
      final declared = RegExp(r'^\s*-\s+assets/config/\s*$', multiLine: true)
          .allMatches(pubspec)
          .length;
      expect(declared, 1);
      expect(Directory('assets/config').existsSync(), isTrue);
    });

    test('the template ships the explanation and no merchant document', () {
      final readme = File('assets/config/README.md');
      expect(readme.existsSync(), isTrue);
      final text = readme.readAsStringSync();
      expect(text, contains('merchant.json'));
      expect(text.toLowerCase(), contains('generated'));
      expect(File('assets/config/merchant.json').existsSync(), isFalse,
          reason: 'only a merchant build has one, written by the generator');
      final others = Directory('assets/config')
          .listSync()
          .whereType<File>()
          .map((f) => f.uri.pathSegments.last)
          .where((n) => n != 'README.md')
          .toList();
      expect(others, isEmpty);
    });

    test('every declared asset directory is unique and exists', () {
      final declared = RegExp(r'^\s*-\s+(assets/[^\s#]+/)\s*$', multiLine: true)
          .allMatches(pubspec)
          .map((m) => m.group(1)!)
          .toList();
      expect(declared.toSet().length, declared.length,
          reason: 'a directory declared twice');
      for (final dir in declared) {
        expect(Directory(dir).existsSync(), isTrue, reason: dir);
      }
    });
  });
}
