import 'dart:convert';
import 'dart:io';

import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/template_descriptor.dart';
import '../../tool/merchant_generator/transforms.dart';
import 'synthetic_merchants.dart';

/// The real master template (the tracked files this repository would export),
/// loaded once per test process.
final TemplateDescriptor realDescriptor =
    loadTemplateDescriptor(File('tool/merchant_generator/template.json'));

final FileTree realTemplate =
    loadTemplateTree(Directory.current, realDescriptor);

/// Runs [transforms] (default: every transform) on the real template for
/// [merchant], with [manifest] overriding the merchant's own when given.
GenerationResult generateReal(
  SyntheticMerchant merchant, {
  Map<String, Object?>? manifest,
  List<GeneratorTransform>? transforms,
  FileTree? template,
  TemplateDescriptor? descriptor,
}) =>
    generateMerchantSource(
      template: template ?? realTemplate,
      descriptor: descriptor ?? realDescriptor,
      manifestJson: manifest ?? merchant.manifestCopy(),
      bundle: merchant.bundleCopy(),
      transforms: transforms ?? allTransforms,
    );

/// The text of the files a generation changed or added (lower-cased, with the
/// paths): what is specific to this merchant. The template's own files may
/// legitimately mention a fictional example such as the one the synthetic
/// merchants use, so isolation checks look at what the generator wrote, below
/// [prefix] when given.
String merchantSpecificText(GenerationResult r, {String prefix = ''}) {
  final tree = r.tree!;
  return r.changedFiles
      .where((p) => p.startsWith(prefix))
      .map((p) => '$p\n${utf8.decode(tree.bytes(p)!, allowMalformed: true)}')
      .join('\n')
      .toLowerCase();
}

/// The real descriptor, but with the placeholder-identity scan limited to
/// [prefixes]: for tests that run only one platform's transform, whose output
/// is by design incomplete elsewhere.
TemplateDescriptor descriptorScanning(List<String> prefixes) =>
    TemplateDescriptor(
      templateId: realDescriptor.templateId,
      templateVersion: realDescriptor.templateVersion,
      include: realDescriptor.include,
      exclude: realDescriptor.exclude,
      neverExport: realDescriptor.neverExport,
      generatorOwned: realDescriptor.generatorOwned,
      markers: realDescriptor.markers,
      residueScan: prefixes,
      residueAllow: realDescriptor.residueAllow,
      toolchain: realDescriptor.toolchain,
    );
