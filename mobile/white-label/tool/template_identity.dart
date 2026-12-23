// Prints the identity of this template version: what App Builder records when it
// registers the version, and what every export of it must then match.
//
//   dart run tool/template_identity.dart [--root <clean copy>] [--write | --check]
//
// The hash covers every exported file on disk, so give --root a clean copy:
//   git archive HEAD mobile/white-label | tar -x -C <dir>
// `flutter pub get` writes files a clean copy does not have.
import 'dart:convert';
import 'dart:io';

import 'merchant_generator/generator.dart' show generatorVersion;
import 'merchant_generator/template_descriptor.dart';

void main(List<String> args) {
  final at = args.indexOf('--root');
  final root = Directory(at >= 0 ? args[at + 1] : '.');
  final descriptor = loadTemplateDescriptor(
      File('${root.path}/tool/merchant_generator/template.json'));
  final text = '${const JsonEncoder.withIndent('  ').convert({
        'template_id': descriptor.templateId,
        'template_version': descriptor.templateVersion,
        'tree_sha256': loadTemplateTree(root, descriptor).contentHash(),
        'generator_version': generatorVersion,
        'manifest_schemas': [1],
        'toolchain': descriptor.toolchain,
      })}\n';
  final file = File('template-identity.json');
  if (args.contains('--write')) {
    file.writeAsStringSync(text);
  } else if (args.contains('--check')) {
    if (!file.existsSync() || file.readAsStringSync() != text) {
      stderr.writeln('template-identity.json is not the identity of this tree. '
          'A changed template is a new version: raise template_version, then '
          'run this with --write.\n$text');
      exitCode = 1;
    }
  } else {
    stdout.write(text);
  }
}
