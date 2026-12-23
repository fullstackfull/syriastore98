// Verifies a generated merchant source tree against its own merchant-export.json
// (tree hash, manifest hash, listed files, no key material). No network, no
// build; it proves the tree is the one the generator wrote.
//
//   dart run tool/verify_merchant_export.dart [--expect-tree-sha256 <hex>] <extracted export directory>
//
// Without --expect-tree-sha256 this proves the files are consistent with the
// metadata inside the export (it catches accidental or careless change; whoever
// edits files and also rewrites merchant-export.json passes). Give the tree
// hash recorded when the export was made (the platform stores it) to prove the
// tree is unchanged since generation.
//
// Exit codes: 0 verified · 1 the tree does not match its metadata · 2 usage or
// I/O error.
import 'dart:io';

import 'package:syriapharmacy/core/config/config_issue.dart';

import 'merchant_generator/export_verifier.dart';
import 'merchant_generator/file_tree.dart';

void main(List<String> args) => exit(_run(args));

int _run(List<String> args) {
  String? expected;
  final rest = <String>[];
  for (var i = 0; i < args.length; i++) {
    if (args[i] == '--expect-tree-sha256') {
      if (i + 1 >= args.length ||
          !RegExp(r'^[0-9a-fA-F]{64}$').hasMatch(args[i + 1])) {
        stderr.writeln('--expect-tree-sha256 needs a 64-digit hex SHA-256');
        return 2;
      }
      expected = args[++i];
    } else {
      rest.add(args[i]);
    }
  }
  if (rest.length != 1 || rest.single.startsWith('-')) {
    stderr.writeln('usage: dart run tool/verify_merchant_export.dart '
        '[--expect-tree-sha256 <hex>] <directory>');
    return 2;
  }
  final dir = Directory(rest.single);
  if (!dir.existsSync()) {
    stderr.writeln('${rest.single} is not a directory');
    return 2;
  }
  final FileTree tree;
  try {
    tree = FileTree.readDirectory(dir);
  } on StateError catch (e) {
    stderr.writeln(e.message);
    return 2;
  } on FileSystemException catch (e) {
    stderr.writeln('cannot read ${e.path}');
    return 2;
  } on Object catch (e) {
    stderr.writeln('unexpected error (${e.runtimeType}); verification stopped');
    return 2;
  }
  final List<ConfigIssue> issues;
  try {
    issues = verifyExportTree(tree, expectedTreeSha256: expected);
  } on Object catch (e) {
    stderr.writeln('unexpected error (${e.runtimeType}); verification stopped');
    return 2;
  }
  for (final i in issues) {
    stdout.writeln(i);
  }
  if (issues.isEmpty) {
    stdout.writeln('verified: ${tree.length} files match merchant-export.json');
    return 0;
  }
  stdout.writeln('${issues.length} problem(s)');
  return 1;
}
