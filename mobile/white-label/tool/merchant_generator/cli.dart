import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

import 'assets_transform.dart' show maxAssetBytes;
import 'file_tree.dart';
import 'delivery.dart';
import 'generator.dart';
import 'template_descriptor.dart';
import 'transforms.dart';
import 'zip_writer.dart';

const String _usage = '''
Generates a merchant-specific source tree from the master template.

  dart run tool/generate_merchant_source.dart --manifest <merchant.manifest.json>
      --bundle <dir> --out <dir> [--zip <file.zip>] [--check]
      [--template-root <dir>] [--denylist <file>] [--report-json <file>]
      [--delivery internal|commercial] [--authorization <file>]

  --manifest       the merchant manifest (schema 1)
  --bundle         the merchant's asset bundle: logos, icons and the two
                   Firebase client files the manifest names
  --out            output directory; must not exist or be empty. It, --zip and
                   --report-json must lie outside the template, outside every
                   input (manifest, bundle, denylist) and outside each other
  --zip            also write the source package as a deterministic ZIP
  --check          validate and generate in memory, write nothing
  --delivery       what the export claims to be: "internal" (the default:
                   development, testing, review) or "commercial" (a package to
                   hand to a merchant). It is recorded in merchant-export.json
                   and stated in BUILD-INSTRUCTIONS.md
  --authorization  required by --delivery commercial: the record the supplier
                   holds for this delivery (a purchase record, a licence
                   certificate, a written confirmation). Its base name, size
                   and SHA-256 are recorded; its CONTENTS never enter the
                   export, and the generator does not verify it
  --template-root  the master template checkout (default: this repository)
  --denylist       hashed former-merchant denylist (default: the one shipped
                   with the template, when present)
  --report-json    write a machine-readable result (ok, issues, changed files,
                   source tree hash) for a pipeline. An older report at that
                   path is deleted first and the report is written on failure
                   too (ok false, with a coded issue); a report that cannot be
                   written is exit 2

Exit codes: 0 generated (or valid with --check) · 1 the inputs or the template
failed validation · 2 usage or I/O error. Nothing is written on failure: what a
failed run created is removed again.
''';

/// Runs the generator CLI; returns the process exit code. Whatever goes wrong
/// that the checks below do not name is exit 2 with the exception's TYPE only:
/// a stack trace or a message could carry a path or a value from the inputs.
int runGenerator(
  List<String> args, {
  StringSink? out,
  StringSink? err,
  List<GeneratorTransform>? transforms,
}) {
  final e = err ?? stderr;
  try {
    return _run(args, out ?? stdout, e, transforms);
  } on Object catch (ex) {
    e.writeln('unexpected error (${ex.runtimeType}); generation stopped');
    return 2;
  }
}

/// The command line, parsed without printing anything.
class _Args {
  String? manifest;
  String? bundle;
  String? out;
  String? zip;
  String? templateRoot;
  String? denylist;
  String? report;
  String? delivery;
  String? authorization;
  bool check = false;
  bool help = false;

  /// The first problem with the command line, if any.
  String? error;

  _Args.parse(List<String> args) {
    for (var i = 0; i < args.length && error == null && !help; i++) {
      String? value(String flag) {
        if (i + 1 >= args.length) {
          error = '$flag needs a value';
          return null;
        }
        return args[++i];
      }

      switch (args[i]) {
        case '--manifest':
          manifest = value('--manifest');
        case '--bundle':
          bundle = value('--bundle');
        case '--out':
          out = value('--out');
        case '--zip':
          zip = value('--zip');
        case '--template-root':
          templateRoot = value('--template-root');
        case '--denylist':
          denylist = value('--denylist');
        case '--report-json':
          report = value('--report-json');
        case '--delivery':
          delivery = value('--delivery');
        case '--authorization':
          authorization = value('--authorization');
        case '--check':
          check = true;
        case '-h' || '--help':
          help = true;
        default:
          // A flag-shaped argument is echoed; anything else is not, because
          // it could be a value that must not reach a log.
          error = RegExp(r'^--?[A-Za-z][A-Za-z0-9-]{0,40}$').hasMatch(args[i])
              ? 'unknown argument ${args[i]}'
              : 'unexpected argument';
      }
    }
    if (error == null && !help) {
      if (manifest == null || bundle == null) {
        error = '--manifest and --bundle are required';
      } else if (!check && out == null) {
        error = '--out is required unless --check is given';
      }
    }
  }
}

/// The value after `--report-json` wherever it stands, so that a run that
/// fails on another flag can still say so in the report.
String? _scanReportFlag(List<String> args) {
  for (var i = 0; i + 1 < args.length; i++) {
    if (args[i] == '--report-json') {
      return args[i + 1];
    }
  }
  return null;
}

int _run(List<String> args, StringSink o, StringSink e,
    List<GeneratorTransform>? transforms) {
  final a = _Args.parse(args);
  if (a.help && a.error == null) {
    o.writeln(_usage);
    return 0;
  }
  final reportPath = a.report ?? _scanReportFlag(args);

  final root = Directory(
      a.templateRoot ?? File.fromUri(Platform.script).parent.parent.path);
  final rootPath = root.existsSync() ? _canonical(directoryBase(root)) : null;

  // Every output is resolved ONCE, to a canonical absolute path, and that path
  // is what is checked and later written. Nothing the operator typed is echoed
  // below: a message names the flag.
  final guard = _guardOutputs(
    rootPath: rootPath,
    inputs: {
      '--manifest': a.manifest,
      '--bundle': a.bundle,
      '--denylist': a.denylist,
      '--authorization': a.authorization,
    },
    outputs: {
      '--out': a.out,
      '--zip': a.zip,
      '--report-json': reportPath,
    },
  );

  // From here on no failing run may leave an older report behind: it is
  // deleted first, and replaced by an ok:false one on every failure below.
  // (A report path the guard refused is neither deleted nor written.)
  String? reportFile;
  if (reportPath != null && !guard.problems.containsKey('--report-json')) {
    reportFile = guard.paths['--report-json'];
  }
  if (reportFile != null) {
    final type = FileSystemEntity.typeSync(reportFile, followLinks: false);
    if (type == FileSystemEntityType.file ||
        type == FileSystemEntityType.link) {
      try {
        File(reportFile).deleteSync();
      } on FileSystemException {
        // the writability check below reports it
      }
    }
    try {
      _prepareFile(reportFile, null);
    } on _OutputProblem catch (ex) {
      e.writeln('cannot write the report: ${ex.message}');
      return 2;
    }
  }

  LegacyIdentityDenylist? denylist;

  /// Stops the run before generation: the message (withheld and cut like every
  /// other) goes to stderr and, when a report was asked for, into an ok:false
  /// report under a stage code.
  int stop(String code, String message,
      {int exitCode = 2, bool usage = false}) {
    final say = _say(message, denylist);
    e.writeln(say);
    if (usage) {
      e.writeln(_usage);
    }
    if (reportFile != null) {
      _writeReport(reportFile, [ConfigIssue.error(code, say)], null, e,
          denylistApplied: denylist != null, checkOnly: a.check);
    }
    return exitCode;
  }

  if (a.error != null) {
    return stop('usage_error', a.error!, usage: true);
  }
  if (guard.problems.isNotEmpty) {
    for (final p in guard.problems.entries) {
      e.writeln('${p.key}: ${p.value}');
    }
    if (reportFile != null) {
      _writeReport(
          reportFile,
          const [
            ConfigIssue.error(
                'output_path_refused',
                'an output path is inside the template or overlaps an input '
                    'or another output'),
          ],
          null,
          e,
          checkOnly: a.check);
    }
    return 2;
  }
  if (rootPath == null) {
    return stop('template_root_missing', 'the template root does not exist');
  }

  // The denylist comes first: every message below that could carry a name
  // from the operator's inputs is filtered through it.
  final deny = File(a.denylist ??
      '${root.path}/tool/merchant_generator/legacy_identity_denylist.json');
  if (deny.existsSync()) {
    try {
      denylist =
          LegacyIdentityDenylist.fromJson(jsonDecode(deny.readAsStringSync()));
    } on FormatException catch (ex) {
      return stop(
          'denylist_malformed', 'the denylist is malformed: ${ex.message}');
    } on FileSystemException {
      return stop('denylist_unreadable', 'cannot read the denylist');
    } on Object {
      return stop('denylist_malformed', 'the denylist is malformed');
    }
  } else if (a.denylist != null) {
    return stop('denylist_unreadable',
        'cannot read the denylist given with --denylist');
  } else {
    o.writeln('note: no legacy-identity denylist found; that scan is skipped');
  }

  final Object? manifestJson;
  try {
    manifestJson = jsonDecode(File(a.manifest!).readAsStringSync());
  } on FileSystemException {
    return stop('manifest_unreadable', 'cannot read the manifest');
  } on FormatException catch (ex) {
    e.writeln(_say('the manifest is not valid JSON: ${ex.message}', denylist));
    if (reportFile != null) {
      _writeReport(
          reportFile,
          const [
            ConfigIssue.error(
                'manifest_not_json', 'the manifest is not valid JSON'),
          ],
          null,
          e,
          denylistApplied: denylist != null,
          checkOnly: a.check);
    }
    return 1;
  }

  final bundle = _readBundle(Directory(a.bundle!));
  if (bundle.problem != null) {
    return stop(bundle.problem!.code, bundle.problem!.message);
  }

  final TemplateDescriptor descriptor;
  try {
    descriptor = loadTemplateDescriptor(
        File('${root.path}/tool/merchant_generator/template.json'));
  } on FileSystemException {
    return stop('template_descriptor_missing',
        'the template has no tool/merchant_generator/template.json');
  } on FormatException catch (ex) {
    return stop('template_descriptor_malformed',
        'template.json is malformed: ${ex.message}');
  }

  final FileTree template;
  final templateIssues = <ConfigIssue>[];
  try {
    template = loadTemplateTree(root, descriptor, issues: templateIssues);
  } on StateError catch (ex) {
    return stop('template_load_failed', ex.message);
  } on FileSystemException {
    return stop('template_load_failed', 'the template could not be read');
  }

  // What this export claims to be. A refused channel stops the run before any
  // file is written: an export that cannot say what it is would be worse than
  // no export. The record's CONTENTS are read only to size and hash them.
  final intent = resolveDeliveryIntent(
    channel: a.delivery,
    authorizationPath: a.authorization,
    readRecord: (path) {
      try {
        return File(path).readAsBytesSync();
      } on FileSystemException {
        return null;
      }
    },
    baseName: (path) => path.split(Platform.pathSeparator).last.split('/').last,
  );
  if (intent.intent == null) {
    final first = intent.issues.first;
    // The code leads the line: a pipeline greps for it, and a person reads the
    // sentence after it.
    return stop(first.code, '${first.code}: ${first.message}', exitCode: 1);
  }

  final result = generateMerchantSource(
    template: template,
    descriptor: descriptor,
    manifestJson: manifestJson,
    bundle: bundle.files!,
    transforms: transforms ?? allTransforms,
    denylist: denylist,
    delivery: intent.intent!,
  );
  // Nothing the operator typed (a key, a group, a file name) is echoed if it
  // matches the denylist: the output of this tool ends up in CI logs.
  final issues = _withheld([...templateIssues, ...result.issues], denylist);
  final scanned = denylist != null;
  _print(issues, o);
  if (!result.ok) {
    final written = reportFile == null ||
        _writeReport(reportFile, issues, result, e,
            denylistApplied: scanned, checkOnly: a.check);
    o.writeln('generation failed: ${issues.errors.length} error(s); '
        'nothing was written');
    return written ? 1 : 2;
  }
  final tree = result.tree!;
  o.writeln('generated ${tree.length} files '
      '(${result.changedFiles.length} merchant-specific, '
      '${result.removedFiles.length} removed from the template)');
  if (a.check) {
    if (reportFile != null &&
        !_writeReport(reportFile, issues, result, e,
            denylistApplied: scanned, checkOnly: true)) {
      return 2;
    }
    o.writeln('--check: nothing written');
    return 0;
  }

  // Everything is validated before the tree is written, and whatever this run
  // creates is removed again when a later step fails, so a retry is never
  // refused as "not empty" and no half package is left behind.
  final created = _Created();
  final done = <String>[];
  String? writeFailure;
  try {
    final outDir = guard.paths['--out'];
    final zipFile = guard.paths['--zip'];
    if (outDir != null) {
      _prepareDirectory(outDir, created);
    }
    if (zipFile != null) {
      _prepareFile(zipFile, created);
    }
    if (outDir != null) {
      tree.writeTo(Directory(outDir));
      done.add('source tree: ${a.out}');
    }
    if (zipFile != null) {
      _writeAtomic(zipFile, writeZip(tree));
      done.add('source package: ${a.zip}');
    }
  } on _OutputProblem catch (ex) {
    writeFailure = ex.message;
  } on StateError catch (ex) {
    writeFailure = ex.message;
  } on FileSystemException catch (ex) {
    writeFailure = 'cannot write the output: ${ex.message}';
  } on Object {
    created.rollback();
    rethrow;
  }
  if (writeFailure != null) {
    created.rollback();
    e.writeln(_say(writeFailure, denylist));
    if (reportFile != null) {
      _writeReport(
          reportFile,
          [
            ...issues,
            const ConfigIssue.error(
                'output_write_failed', 'the output could not be written'),
          ],
          null,
          e,
          denylistApplied: scanned);
    }
    return 2;
  }

  // The report is written last, after the outputs, so `ok` never says a
  // package exists that could not be written. A report that was asked for and
  // cannot be written is a failed run: the outputs are removed again.
  if (reportFile != null &&
      !_writeReport(reportFile, issues, result, e, denylistApplied: scanned)) {
    created.rollback();
    return 2;
  }
  for (final line in done) {
    o.writeln(_say(line, denylist));
  }
  return 0;
}

/// [message], or a note naming the legacy-identity entries it matches (never
/// the value) when it matches a hard denylist entry.
String _say(String message, LegacyIdentityDenylist? denylist) {
  if (denylist == null) {
    return message;
  }
  final ids = <String>{
    for (final h in denylist.scanText(message))
      if (h.scope == 'hard') h.id,
  };
  if (ids.isEmpty) {
    return message;
  }
  return 'the message names an identifier that matches legacy-identity '
      'entr${ids.length == 1 ? 'y' : 'ies'} ${ids.join(', ')}; withheld';
}

/// [issues] with every message or field that contains a hard denylist match
/// replaced by a note naming the entry (never the value).
List<ConfigIssue> _withheld(
    List<ConfigIssue> issues, LegacyIdentityDenylist? denylist) {
  if (denylist == null) {
    return issues;
  }
  return [
    for (final i in issues)
      () {
        final note = _say('${i.field ?? ''}\n${i.message}', denylist);
        return note.startsWith('the message names an identifier that matches')
            ? ConfigIssue(i.severity, i.code, note)
            : i;
      }(),
  ];
}

// ---------------------------------------------------------------------------
// Output paths
// ---------------------------------------------------------------------------

/// The absolute, canonical path of [target], even when it does not exist yet:
/// existing segments are resolved through symbolic links, `.` and `..` are
/// applied to the canonical path so far (a `..` after a missing directory
/// cannot hide a path inside the template, and a `..` at the root stays at the
/// root, as it does on POSIX), and the missing tail is appended as written. A
/// link that cannot be resolved (dangling) throws.
///
/// Path handling is POSIX: a Windows path (drive letter, backslashes) is not
/// supported, and neither is running the generator there.
String _resolveFuture(String target) {
  var resolved = '';
  for (final segment in Directory(target).absolute.path.split('/')) {
    if (segment.isEmpty || segment == '.') {
      continue;
    }
    if (segment == '..') {
      final slash = resolved.lastIndexOf('/');
      resolved = slash <= 0 ? '' : resolved.substring(0, slash);
      continue;
    }
    final candidate = '$resolved/$segment';
    resolved = FileSystemEntity.typeSync(candidate, followLinks: false) ==
            FileSystemEntityType.notFound
        ? candidate
        : File(candidate).resolveSymbolicLinksSync();
  }
  return resolved.isEmpty ? '/' : resolved;
}

String? _canonical(String path) {
  try {
    return _resolveFuture(path);
  } on FileSystemException {
    return null;
  }
}

bool _inside(String path, String directory) =>
    path == directory ||
    path.startsWith(directory == '/' ? '/' : '$directory/');

bool _overlap(String a, String b) => _inside(a, b) || _inside(b, a);

class _Guard {
  /// flag -> why the output is refused (no path, no value).
  final Map<String, String> problems = <String, String>{};

  /// flag -> the canonical path of every output that was given and could be
  /// resolved.
  final Map<String, String> paths = <String, String>{};
}

/// Outputs must never land inside the template (it is read-only), over or
/// inside an input, or over each other. "Over" means equal, inside or
/// containing, in the canonical paths: a ZIP in the export directory would
/// make the export fail its own verification, a report on the manifest would
/// destroy it.
_Guard _guardOutputs({
  required String? rootPath,
  required Map<String, String?> inputs,
  required Map<String, String?> outputs,
}) {
  final guard = _Guard();
  final inputPaths = <String, String>{};
  inputs.forEach((flag, raw) {
    final c = raw == null ? null : _canonical(raw);
    if (c != null) {
      inputPaths[flag] = c;
    }
  });
  outputs.forEach((flag, raw) {
    if (raw == null) {
      return;
    }
    final c = _canonical(raw);
    if (c == null) {
      guard.problems[flag] = 'cannot resolve the path (a link that leads '
          'nowhere)';
    } else {
      guard.paths[flag] = c;
    }
  });
  for (final o in guard.paths.entries) {
    String? why;
    if (rootPath != null && _inside(o.value, rootPath)) {
      why = 'refusing to write inside the template';
    } else if (rootPath != null && _inside(rootPath, o.value)) {
      why = 'refusing: it would contain the template';
    }
    for (final i in inputPaths.entries) {
      if (why == null && _overlap(o.value, i.value)) {
        why = 'refusing: it overlaps the input given with ${i.key}';
      }
    }
    for (final other in guard.paths.entries) {
      if (why == null && other.key != o.key && _overlap(o.value, other.value)) {
        why = 'refusing: it overlaps ${other.key}';
      }
    }
    if (why != null) {
      guard.problems[o.key] = why;
    }
  }
  return guard;
}

// ---------------------------------------------------------------------------
// Writing, and undoing what a failed run wrote
// ---------------------------------------------------------------------------

class _OutputProblem implements Exception {
  _OutputProblem(this.message);
  final String message;
}

/// What a run created, so that a failure can remove exactly that.
class _Created {
  /// The top-most directory this run created for an output.
  final List<String> dirs = <String>[];

  /// Existing directories that were empty when the run started: their content
  /// is removed, the directory stays.
  final List<String> emptied = <String>[];

  void rollback() {
    for (final d in emptied) {
      try {
        for (final entry in Directory(d).listSync()) {
          entry.deleteSync(recursive: true);
        }
      } on FileSystemException {
        // best effort
      }
    }
    for (final d in dirs.reversed) {
      try {
        if (FileSystemEntity.typeSync(d, followLinks: false) ==
            FileSystemEntityType.directory) {
          Directory(d).deleteSync(recursive: true);
        }
      } on FileSystemException {
        // best effort
      }
    }
  }
}

String _parentOf(String path) {
  final slash = path.lastIndexOf('/');
  return slash <= 0 ? '/' : path.substring(0, slash);
}

/// The first directory of [path]'s ancestry that does not exist yet.
String _topMissing(String path) {
  var top = path;
  var parent = _parentOf(top);
  while (parent != top && !Directory(parent).existsSync()) {
    top = parent;
    parent = _parentOf(top);
  }
  return top;
}

/// The output directory [dir] (canonical) must not exist or be empty.
void _prepareDirectory(String dir, _Created created) {
  final type = FileSystemEntity.typeSync(dir, followLinks: false);
  if (type == FileSystemEntityType.notFound) {
    created.dirs.add(_topMissing(dir));
  } else if (type == FileSystemEntityType.directory) {
    if (Directory(dir).listSync().isNotEmpty) {
      throw _OutputProblem('the output directory is not empty');
    }
    created.emptied.add(dir);
  } else {
    throw _OutputProblem('the output path exists and is not a directory');
  }
}

/// Proves that a file can be written at [path] (canonical) before anything
/// else is: it is not a directory, its folder exists or can be created, and a
/// probe file can be created there. A folder it creates is recorded in
/// [created] when given.
void _prepareFile(String path, _Created? created) {
  if (FileSystemEntity.typeSync(path, followLinks: false) ==
      FileSystemEntityType.directory) {
    throw _OutputProblem('the path is a directory');
  }
  final parent = _parentOf(path);
  final top = Directory(parent).existsSync() ? null : _topMissing(parent);
  try {
    Directory(parent).createSync(recursive: true);
  } on FileSystemException {
    throw _OutputProblem('its folder cannot be created');
  }
  if (top != null) {
    created?.dirs.add(top);
  }
  final probe = File('$path.probe-$pid');
  try {
    probe.writeAsBytesSync(const [0]);
    probe.deleteSync();
  } on FileSystemException {
    throw _OutputProblem('its folder is not writable');
  }
}

/// Writes [bytes] to [path] through a temporary file in the same folder, so a
/// failure never leaves a partial file (or a damaged older one) behind.
void _writeAtomic(String path, List<int> bytes) {
  final temporary = File('$path.tmp-$pid');
  try {
    temporary.writeAsBytesSync(bytes);
    temporary.renameSync(path);
  } on FileSystemException {
    try {
      temporary.deleteSync();
    } on FileSystemException {
      // already gone
    }
    rethrow;
  }
}

// ---------------------------------------------------------------------------
// Inputs
// ---------------------------------------------------------------------------

class _Bundle {
  _Bundle.files(this.files) : problem = null;
  _Bundle.problem(String code, String message)
      : files = null,
        problem = ConfigIssue.error(code, message);
  final Map<String, List<int>>? files;
  final ConfigIssue? problem;
}

_Bundle _readBundle(Directory dir) {
  if (!dir.existsSync()) {
    return _Bundle.problem('bundle_missing',
        'the asset bundle ${clipName(dir.path)} does not exist');
  }
  try {
    String? link;
    String? special;
    final paths = listRegularFiles(dir,
        onLink: (rel) => link ??= rel, onSpecial: (rel) => special ??= rel);
    if (link != null) {
      return _Bundle.problem(
          'bundle_link',
          'the asset bundle contains a symbolic link (${clipName(link!)}); '
              'links are refused');
    }
    if (special != null) {
      return _Bundle.problem(
          'bundle_special_file',
          'the asset bundle entry ${clipName(special!)} is not a regular file '
              '(a pipe, socket or device); it is never read');
    }
    final base = directoryBase(dir);
    final out = <String, List<int>>{};
    for (final rel in paths) {
      // On POSIX a backslash is an ordinary file name character; mapping it to
      // a separator would let two files claim one name.
      if (rel.contains(r'\')) {
        return _Bundle.problem(
            'bundle_file_name_backslash',
            'the asset bundle has a file name with a backslash '
                '(${clipName(rel)}); rename it');
      }
      final file = File('$base/$rel');
      // Size first: a multi-gigabyte file must not be read just to be ignored.
      if (file.lengthSync() > maxAssetBytes) {
        return _Bundle.problem(
            'bundle_file_too_large',
            'the asset bundle file ${clipName(rel)} is larger than the '
                '$maxAssetBytes byte limit');
      }
      out[rel] = Uint8List.fromList(file.readAsBytesSync());
    }
    return _Bundle.files(out);
  } on FileSystemException {
    return _Bundle.problem(
        'bundle_unreadable', 'the asset bundle could not be read');
  }
}

// ---------------------------------------------------------------------------
// Report and issue output
// ---------------------------------------------------------------------------

/// The machine-readable result for a pipeline. It carries issue codes, fields
/// and messages (which by construction hold no secret and no denylisted value),
/// file paths and hashes, nothing from the file contents. Returns false (after
/// saying so on [err]) when the report could not be written.
///
/// `ok` is the verdict on the inputs; `checked_only` says that nothing was
/// written (--check), so `ok` does not promise that a package exists.
bool _writeReport(String path, List<ConfigIssue> issues,
    GenerationResult? result, StringSink err,
    {bool denylistApplied = false, bool checkOnly = false}) {
  String? treeHash;
  final metadata = result?.tree?.text('merchant-export.json');
  if (metadata != null) {
    treeHash = (jsonDecode(metadata) as Map)['source_tree_sha256'] as String?;
  }
  final report = <String, Object?>{
    'schema': 1,
    'ok': result?.ok ?? false,
    'checked_only': checkOnly,
    'generator_version': generatorVersion,
    // False when no denylist was found or the run stopped before it was
    // loaded: a pipeline that gates on `ok` can then tell the scan did not run.
    'legacy_denylist_applied': denylistApplied,
    'issues': [
      for (final i in issues)
        <String, Object?>{
          'severity': i.severity.name,
          'code': i.code,
          'field': i.field,
          'message': i.message,
        },
    ],
    'file_count': result?.tree?.length,
    'changed_files': result?.changedFiles ?? const <String>[],
    'removed_files': result?.removedFiles ?? const <String>[],
    'source_tree_sha256': treeHash,
  };
  try {
    File(path).parent.createSync(recursive: true);
    _writeAtomic(path, utf8.encode(canonicalJson(report)));
    return true;
  } on FileSystemException catch (ex) {
    err.writeln('cannot write the report: ${ex.message}');
    return false;
  }
}

void _print(List<ConfigIssue> issues, StringSink o) {
  for (final i in issues) {
    final where = i.field == null ? '' : ' [${i.field}]';
    o.writeln('${i.severity.name}: ${i.code}$where: ${i.message}');
  }
}
