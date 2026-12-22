// Fails when the reusable core, or a generated merchant source tree, still
// carries an identifier of a former merchant or of the template vendor
// (owner directive D-023). The list is HASHED (tool/merchant_generator/
// legacy_identity_denylist.json): nothing here ever prints a matched value,
// only the file, the line, the entry id and a four-character mask.
//
//   dart run tool/scan_legacy_identity.dart [--root <dir>] [--denylist <file>]
//       [--soft] [--exclude <path-prefix>]...
//
//   --root       tree to scan (default: this repository). In a git work tree
//                only TRACKED files are scanned (untracked machine files such
//                as ios/Flutter/Generated.xcconfig are not part of the source);
//                elsewhere (a generated export) every file is.
//   --soft       also list `soft` findings (template-vendor vocabulary)
//   --exclude    skip paths under this prefix (repeatable)
//
// Exit codes: 0 no hard finding · 1 hard finding(s) · 2 usage error / unreadable
// denylist.
import 'dart:convert';
import 'dart:io';

import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

import 'merchant_generator/file_tree.dart' show listRegularFiles;

void main(List<String> args) => exit(_run(args));

int _run(List<String> args) {
  final scriptDir = File.fromUri(Platform.script).parent;
  var root = scriptDir.parent.path;
  var denylistPath =
      '${scriptDir.path}/merchant_generator/legacy_identity_denylist.json';
  var soft = false;
  final excludes = <String>[];
  for (var i = 0; i < args.length; i++) {
    switch (args[i]) {
      case '--root':
        if (i + 1 >= args.length) return _usage('--root needs a directory');
        root = args[++i];
      case '--denylist':
        if (i + 1 >= args.length) return _usage('--denylist needs a file');
        denylistPath = args[++i];
      case '--soft':
        soft = true;
      case '--exclude':
        if (i + 1 >= args.length) {
          return _usage('--exclude needs a path prefix');
        }
        excludes.add(args[++i]);
      default:
        return _usage('unknown argument ${args[i]}');
    }
  }

  final LegacyIdentityDenylist denylist;
  try {
    denylist = LegacyIdentityDenylist.fromJson(
        jsonDecode(File(denylistPath).readAsStringSync()));
  } on FileSystemException {
    stderr.writeln('cannot read the denylist $denylistPath');
    return 2;
  } on FormatException catch (e) {
    stderr.writeln('the denylist is malformed: ${e.message}');
    return 2;
  }

  final files = _files(root);
  if (files == null) {
    stderr.writeln('cannot list the files under $root');
    return 2;
  }
  var hard = 0;
  var softCount = 0;
  var scanned = 0;
  for (final relative in files) {
    if (excludes.any(relative.startsWith)) continue;
    // File and directory NAMES are identity too (a Kotlin package path).
    final all = <LegacyIdentityHit>[
      ...denylist.scanText(relative).map((h) => LegacyIdentityHit(
          id: h.id,
          category: h.category,
          scope: h.scope,
          line: 0,
          mask: h.mask)),
    ];
    final file = File('$root/$relative');
    try {
      if (file.existsSync()) {
        all.addAll(denylist.scanBytes(file.readAsBytesSync()));
      }
    } on FileSystemException {
      stderr.writeln('cannot read $relative');
      return 2;
    }
    scanned++;
    for (final hit in all) {
      if (hit.isHard) {
        hard++;
        stdout.writeln(
            'HARD  $relative:${hit.line}: ${hit.id} (${hit.category}) ${hit.mask}');
      } else {
        softCount++;
        if (soft) {
          stdout.writeln(
              'soft  $relative:${hit.line}: ${hit.id} (${hit.category}) ${hit.mask}');
        }
      }
    }
  }
  stdout.writeln(
      'scanned $scanned file(s): $hard hard finding(s), $softCount soft finding(s)');
  return hard == 0 ? 0 : 1;
}

/// Relative paths (forward slashes), sorted. Tracked files in a git work tree,
/// every file otherwise.
List<String>? _files(String root) {
  if (Directory('$root/.git').existsSync() || File('$root/.git').existsSync()) {
    final r = Process.runSync('git', ['-C', root, 'ls-files', '-z'],
        stdoutEncoding: utf8);
    if (r.exitCode != 0) return null;
    return (r.stdout as String)
        .split('\u0000')
        .where((p) => p.isNotEmpty)
        .toList()
      ..sort();
  }
  final dir = Directory(root);
  if (!dir.existsSync()) return null;
  // Links are not followed (and so not scanned): a link could lead out of the
  // tree. directoryBase makes `tree`, `tree/` and `./tree/` the same root.
  return listRegularFiles(dir, onLink: (_) {});
}

int _usage(String message) {
  stderr.writeln(message);
  stderr
      .writeln('usage: dart run tool/scan_legacy_identity.dart [--root <dir>] '
          '[--denylist <file>] [--soft] [--exclude <prefix>]...');
  return 2;
}
