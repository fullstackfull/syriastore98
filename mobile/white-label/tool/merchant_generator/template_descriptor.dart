import 'dart:convert';
import 'dart:io';

import 'package:syriapharmacy/core/config/config_issue.dart';

import 'file_tree.dart';
import 'forbidden_files.dart';

/// What the master template exports and promises (`template.json`).
///
/// The export is an ALLOW-LIST: only paths matched by [include] can reach a
/// merchant, minus [exclude], and [neverExport] is a second, independent
/// barrier (key material, environment files, machine-local files). Project
/// documents, security evidence, tests of the template's own state and the
/// repository tooling are deliberately not in the allow-list.
class TemplateDescriptor {
  const TemplateDescriptor({
    required this.templateId,
    required this.templateVersion,
    required this.include,
    required this.exclude,
    required this.neverExport,
    required this.generatorOwned,
    required this.markers,
    this.residueScan = const <String>[],
    this.residueAllow = const <String>[],
    this.preserveLineEndings = const <String>[],
    this.toolchain = const <String, String>{},
  });

  factory TemplateDescriptor.fromJson(Object? json) {
    if (json is! Map || json['schema'] != 1) {
      throw const FormatException('template descriptor schema 1 expected');
    }
    List<String> strings(String key) {
      final v = json[key];
      if (v is! List || v.any((e) => e is! String)) {
        throw FormatException(
            'template descriptor: "$key" must be a string list');
      }
      return List<String>.unmodifiable(v.cast<String>());
    }

    final id = json['template_id'];
    final version = json['template_version'];
    if (id is! String ||
        id.isEmpty ||
        version is! String ||
        !RegExp(r'^\d+\.\d+\.\d+$').hasMatch(version)) {
      throw const FormatException(
          'template descriptor: template_id / template_version invalid');
    }
    final rawMarkers = json['markers'];
    final markers = <TemplateMarker>[];
    if (rawMarkers is List) {
      for (final m in rawMarkers) {
        if (m is Map && m['file'] is String && m['name'] is String) {
          markers.add(TemplateMarker(m['file'] as String, m['name'] as String,
              style: (m['style'] as String?) ?? 'xml'));
        } else {
          throw const FormatException(
              'template descriptor: a marker needs file and name');
        }
      }
    }
    return TemplateDescriptor(
      templateId: id,
      templateVersion: version,
      include: strings('include'),
      exclude: strings('exclude'),
      neverExport: strings('never_export'),
      generatorOwned: strings('generator_owned'),
      markers: markers,
      residueScan:
          json.containsKey('residue_scan') ? strings('residue_scan') : const [],
      residueAllow: json.containsKey('residue_allow')
          ? strings('residue_allow')
          : const [],
      preserveLineEndings: json.containsKey('preserve_line_endings')
          ? strings('preserve_line_endings')
          : const [],
      toolchain: _toolchain(json['toolchain']),
    );
  }

  static Map<String, String> _toolchain(Object? v) {
    if (v == null) {
      return const <String, String>{};
    }
    if (v is! Map || v.values.any((e) => e is! String)) {
      throw const FormatException(
          'template descriptor: "toolchain" must map names to strings');
    }
    return Map<String, String>.unmodifiable(v.cast<String, String>());
  }

  final String templateId;
  final String templateVersion;
  final List<String> include;
  final List<String> exclude;
  final List<String> neverExport;

  /// Files the generator writes whole (they may or may not exist in the
  /// template).
  final List<String> generatorOwned;

  /// Marker pairs the generator fills; each must occur exactly once.
  final List<TemplateMarker> markers;

  /// Paths the output is scanned in for the template's own placeholder
  /// identity (a merchant export must carry none of it there), minus
  /// [residueAllow].
  final List<String> residueScan;
  final List<String> residueAllow;

  /// Path prefixes whose files keep their bytes exactly as committed. Every
  /// other text file is read with LF endings (see [FileTree.read]), so a CRLF
  /// checkout gives the same tree; upstream licence texts, which are published
  /// with CRLF and checked in unconverted, are the exception.
  final List<String> preserveLineEndings;

  /// Tool versions the template is built with (`flutter`, `dart`).
  final Map<String, String> toolchain;

  bool residueScanned(String path) =>
      residueScan.any((p) => _matches(p, path)) &&
      !residueAllow.any((p) => _matches(p, path));

  bool isExported(String path) =>
      include.any((p) => _matches(p, path)) &&
      !exclude.any((p) => _matches(p, path)) &&
      !isForbidden(path);

  /// True when [path] must never be part of any export, whatever else says:
  /// a `never_export` pattern (matched without regard to case) or a key,
  /// environment, credential or Firebase client file name (`forbidden_files.dart`).
  bool isForbidden(String path) =>
      neverExport.any((p) => _matches(p, path, ignoreCase: true)) ||
      isSecretFileName(path);

  /// Pattern forms, all anchored at the repository root unless they start
  /// with `**/`: `dir/` is a directory prefix; `**/dir/` is a directory of that
  /// name at any depth; any other pattern is a glob over the whole path in
  /// which `*` matches within one path segment and a leading `**/` matches any
  /// number of directories (so `**/*.jks` is every `.jks` file and
  /// `pubspec.yaml` only the root one).
  static bool _matches(String pattern, String path, {bool ignoreCase = false}) {
    final p = ignoreCase ? pattern.toLowerCase() : pattern;
    final v = ignoreCase ? path.toLowerCase() : path;
    if (p.endsWith('/')) {
      if (p.startsWith('**/')) {
        return '/$v'.contains('/${p.substring(3)}');
      }
      return v.startsWith(p);
    }
    return _glob(p).hasMatch(v);
  }

  static final Map<String, RegExp> _globs = <String, RegExp>{};

  static RegExp _glob(String pattern) => _globs.putIfAbsent(pattern, () {
        var rest = pattern;
        var prefix = '';
        if (rest.startsWith('**/')) {
          rest = rest.substring(3);
          prefix = '(?:.*/)?';
        }
        final body = rest.split('*').map(RegExp.escape).join('[^/]*');
        return RegExp('^$prefix$body\$', dotAll: true);
      });
}

class TemplateMarker {
  const TemplateMarker(this.file, this.name, {this.style = 'xml'});
  final String file;
  final String name;

  /// `xml` (`<!-- >>> merchant:name -->`) or `gradle` (`// >>> merchant:name`).
  final String style;

  String get begin =>
      style == 'xml' ? '<!-- >>> merchant:$name -->' : '// >>> merchant:$name';
  String get end =>
      style == 'xml' ? '<!-- <<< merchant:$name -->' : '// <<< merchant:$name';
}

/// Loads `template.json` from the generator directory.
TemplateDescriptor loadTemplateDescriptor(File file) =>
    TemplateDescriptor.fromJson(jsonDecode(file.readAsStringSync()));

/// Reads the exported subset of the template at [root] into a [FileTree].
///
/// In a git work tree only TRACKED files are candidates (untracked machine
/// files such as `ios/Flutter/Generated.xcconfig` are not part of the source)
/// and git's recorded mode decides the executable flag, so the tree hash does
/// not depend on file permissions of the checkout. Without git every regular
/// file below the root is a candidate and none is executable; the descriptor's
/// `exclude` keeps build output out. A tracked symbolic link or submodule that
/// the descriptor would export is refused: reading it would pull in a file
/// from outside the template. Text files are read with LF endings.
///
/// In a git work tree the export is built from the **tracked** files as they
/// are on disk, which is not necessarily the commit. When [issues] is given:
/// a modified, deleted or renamed file under the exported paths adds a
/// `template_dirty` warning (it is in the export, read from the work tree, or
/// visibly absent from the export's own file list), and an **untracked** one
/// adds a `template_untracked` **error** — the export is built from
/// `git ls-files`, so such a file would be missing from it while the tracked
/// files that reference it are not. (Nothing about the commit goes into the
/// export: its identity stays a pure function of content.)
FileTree loadTemplateTree(Directory root, TemplateDescriptor descriptor,
    {List<ConfigIssue>? issues}) {
  final base = directoryBase(root);
  final modes = <String, String>{};
  final specials = <String>[];
  final inGit =
      Directory('$base/.git').existsSync() || File('$base/.git').existsSync();
  if (inGit) {
    final r = Process.runSync('git', ['-C', base, 'ls-files', '-s', '-z'],
        stdoutEncoding: utf8);
    if (r.exitCode != 0) {
      throw StateError('git ls-files failed in $base');
    }
    for (final entry in (r.stdout as String).split('\u0000')) {
      final tab = entry.indexOf('\t');
      if (tab <= 0) {
        continue;
      }
      modes[entry.substring(tab + 1)] = entry.substring(0, entry.indexOf(' '));
    }
  } else {
    for (final p
        in listRegularFiles(root, onLink: (_) {}, onSpecial: specials.add)) {
      modes[p] = '100644';
    }
  }
  final exported = modes.keys.where(descriptor.isExported).toList()..sort();
  if (issues != null && inGit) {
    final status = _dirtyExportedPaths(base, descriptor);
    if (status.dirty.isNotEmpty) {
      issues.add(ConfigIssue.warning(
          'template_dirty',
          '${status.dirty.length} file(s) under the exported paths differ from '
              'the last commit (${_describe(status.dirty)}); the export is '
              'built from the work tree as it is, not from a commit'));
    }
    // An untracked file is not a shade of dirty: the export is built from
    // `git ls-files`, so the file is **missing** from it, while the tracked
    // files that reference it are not — and the merchant receives source that
    // does not compile. (That happened: a merchant's release build failed in
    // Session 8 on a widget that had not been committed yet.) `git add` is
    // enough to clear this; a commit is not required.
    if (status.untracked.isNotEmpty) {
      issues.add(ConfigIssue.error(
          'template_untracked',
          '${status.untracked.length} file(s) under the exported paths are not '
              'tracked by git (${_describe(status.untracked)}); the export is '
              'built from the tracked files, so these would be missing from it '
              '— stage or commit them first'));
    }
  }
  // A pipe, socket or device is never read. One outside the exported paths
  // (build output) is none of our business; one the export would have carried
  // is refused by name.
  for (final p in specials.where(descriptor.isExported)) {
    throw StateError(
        '"${clipName(p)}" is not a regular file (a pipe, socket or device); '
        'the template cannot be exported while it is there');
  }
  for (final p in exported) {
    if (modes[p] == '120000' || modes[p] == '160000') {
      throw StateError('the template tracks a symbolic link or submodule at '
          '"${clipName(p)}"; it would export a file from outside the template');
    }
  }
  return FileTree.read(root, exported,
      executable: {for (final p in exported) p: modes[p] == '100755'},
      normalizeLineEndings: true,
      preserveLineEndings: descriptor.preserveLineEndings);
}

/// The paths (relative to [base], sorted) that `git status` reports as
/// modified, deleted, added or untracked and that the export would carry.
/// The exported paths git reports as changed, split by kind: `.dirty` is
/// modified, deleted or renamed (the export reads the work tree, so those are
/// in it, or visibly absent from its own file list), `.untracked` is new and
/// **not** in `git ls-files` — which means the export would not contain it at
/// all while the tracked files may reference it.
class _TemplateStatus {
  const _TemplateStatus(this.dirty, this.untracked);
  final List<String> dirty;
  final List<String> untracked;
}

_TemplateStatus _dirtyExportedPaths(
    String base, TemplateDescriptor descriptor) {
  final status = Process.runSync('git',
      ['-C', base, 'status', '--porcelain=v1', '-z', '--untracked-files=all'],
      stdoutEncoding: utf8);
  if (status.exitCode != 0) {
    throw StateError('git status failed in $base');
  }
  // [base] holds the `.git` entry, so it is the top of the repository and the
  // paths git prints are relative to it.
  final entries = (status.stdout as String).split('\u0000');
  final dirty = <String>{};
  final untracked = <String>{};
  for (var i = 0; i < entries.length; i++) {
    final entry = entries[i];
    if (entry.length < 4) {
      continue;
    }
    final candidates = <String>[entry.substring(3)];
    // A rename or copy is followed by its origin as an entry of its own,
    // without a status prefix.
    if ((entry[0] == 'R' || entry[0] == 'C' || entry[1] == 'R') &&
        i + 1 < entries.length) {
      candidates.add(entries[++i]);
    }
    final exportedCandidates = candidates.where(descriptor.isExported);
    if (entry.startsWith('??')) {
      untracked.addAll(exportedCandidates);
    } else {
      dirty.addAll(exportedCandidates);
    }
  }
  return _TemplateStatus(dirty.toList()..sort(), untracked.toList()..sort());
}

/// Up to five names of [paths], each at most 80 characters.
String _describe(List<String> paths) {
  String clip(String p) => p.length <= 80 ? p : '${p.substring(0, 77)}...';
  final shown = paths.take(5).map(clip).join(', ');
  return paths.length > 5 ? '$shown, ...' : shown;
}
