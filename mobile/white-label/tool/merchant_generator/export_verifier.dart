import 'dart:convert';

import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import 'delivery.dart';
import 'file_tree.dart';
import 'forbidden_files.dart';

/// The two Firebase client files the generator writes from the merchant's own
/// project; any other Firebase client file in an export is somebody else's.
const Set<String> exportClientFiles = <String>{
  'android/app/google-services.json',
  'ios/Runner/GoogleService-Info.plist',
};

/// Checks an export tree against its own `merchant-export.json`:
///  * the metadata exists, decodes and is schema 1 (anything malformed is an
///    issue, never an exception);
///  * `source_tree_sha256` equals the hash of every file except the metadata
///    and, when [expectedTreeSha256] is given, the value the caller recorded
///    when the export was made;
///  * `merchant.manifest.json` matches the manifest hash;
///  * every file the metadata lists as merchant-specific exists, and no file
///    listed as removed is present;
///  * no key material, environment file, credential, `key.properties`,
///    `local.properties` or foreign Firebase client file is present (by name,
///    without regard to case or backup suffix), and no file contains a PEM
///    private key.
///
/// WHAT THIS PROVES: the files are consistent with the metadata that came with
/// them. The metadata is inside the export, so someone who edits files and
/// rewrites `source_tree_sha256` produces a tree that verifies; only
/// [expectedTreeSha256], taken from where the export was recorded (the
/// platform's database), turns "unchanged since the metadata was written" into
/// "unchanged since generation". Names are compared byte for byte, so an
/// extractor that rewrites file names into another Unicode normal form shows
/// up as a mismatch. It does not build anything.
List<ConfigIssue> verifyExportTree(FileTree tree,
    {String? expectedTreeSha256}) {
  final issues = <ConfigIssue>[];
  void err(String code, String message, {String? field}) =>
      issues.add(ConfigIssue.error(code, message, field: field));

  String? read(String path) {
    final bytes = tree.bytes(path);
    if (bytes == null) {
      return null;
    }
    try {
      return utf8.decode(bytes);
    } on FormatException {
      err('export_metadata_invalid', '$path is not valid UTF-8 text',
          field: path);
      return null;
    }
  }

  if (!tree.has('merchant-export.json')) {
    err('export_metadata_missing', 'merchant-export.json is missing');
    return issues;
  }
  final metaText = read('merchant-export.json');
  if (metaText == null) {
    return issues;
  }
  final Object? meta;
  try {
    meta = jsonDecode(metaText);
  } on FormatException {
    err('export_metadata_invalid', 'merchant-export.json is not valid JSON');
    return issues;
  }
  if (meta is! Map || meta['schema'] != 1) {
    err('export_metadata_invalid', 'merchant-export.json is not schema 1');
    return issues;
  }

  final without = FileTree.from(tree)..delete('merchant-export.json');
  final treeHash = without.contentHash();
  if (meta['source_tree_sha256'] != treeHash) {
    err(
        'export_tree_hash_mismatch',
        'the files are not the ones the generator wrote (the tree hash differs): '
            'something was added, removed or changed after generation');
  }
  if (expectedTreeSha256 != null &&
      expectedTreeSha256.trim().toLowerCase() != treeHash) {
    err(
        'export_tree_hash_unexpected',
        'the tree hash is not the one recorded when the export was made '
            '(the metadata inside the export may have been rewritten)');
  }

  final manifestText = read('merchant.manifest.json');
  final recorded =
      (meta['manifest'] is Map) ? (meta['manifest'] as Map)['sha256'] : null;
  if (!tree.has('merchant.manifest.json')) {
    err('export_manifest_missing', 'merchant.manifest.json is missing');
  } else if (manifestText != null && recorded != sha256OfString(manifestText)) {
    err('export_manifest_hash_mismatch',
        'merchant.manifest.json is not the manifest the export was generated from');
  }

  for (final key in const ['merchant_files', 'removed_files']) {
    final value = meta[key];
    if (value != null && (value is! List || value.any((e) => e is! String))) {
      err(
          'export_metadata_invalid',
          'merchant-export.json: "$key" must be a '
              'list of file names');
    }
  }
  final listed = meta['merchant_files'];
  if (listed is List) {
    for (final p in listed.whereType<String>()) {
      if (!tree.has(p)) {
        err('export_file_listed_missing',
            'the metadata lists "$p" as generated, but it is not in the tree',
            field: p);
      }
    }
  }
  final removed = meta['removed_files'];
  if (removed is List) {
    for (final p in removed.whereType<String>()) {
      if (tree.has(p)) {
        err('export_removed_file_present',
            'the metadata lists "$p" as removed, but it is in the tree',
            field: p);
      }
    }
  }

  // `merchant-export.json` is the one file no hash covers — it carries the
  // hash — so what it says about the delivery is only as good as something
  // inside the tree that agrees with it. The statement in
  // `BUILD-INSTRUCTIONS.md` is inside the tree hash, so rebuilding it from the
  // metadata and comparing makes the channel and the authorization record as
  // hard to rewrite as any other file: change the statement and the hash
  // moves; change only the metadata and the two contradict each other.
  final intent = DeliveryIntent.fromJson(meta['delivery']);
  final instructions = read('BUILD-INSTRUCTIONS.md');
  if (intent == null) {
    err(
        'export_delivery_mismatch',
        'merchant-export.json has no readable "delivery" block; every export '
            'this generator writes states its channel');
  } else if (instructions == null) {
    err('export_delivery_mismatch',
        'BUILD-INSTRUCTIONS.md is missing, so the delivery claim cannot be checked');
  } else if (!instructions.contains(intent.statement)) {
    err(
        'export_delivery_mismatch',
        'merchant-export.json says this is a ${intent.channel.id} delivery, '
            'but BUILD-INSTRUCTIONS.md — which the tree hash covers — does not '
            'say so: the metadata was rewritten after generation');
  }

  for (final p in tree.paths) {
    if (isSecretFileName(p) && !exportClientFiles.contains(p)) {
      err('forbidden_file_in_export',
          'the tree contains "$p", which an export must never carry',
          field: p);
    }
  }
  for (final p in filesWithPrivateKeyMaterial(tree)) {
    err('private_key_material_in_export',
        '"$p" contains a private key, which an export must never carry',
        field: p);
  }
  return issues;
}
