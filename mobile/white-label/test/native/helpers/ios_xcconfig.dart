/// A reader and layered resolver for Xcode `.xcconfig` files.
///
/// Text-level model of what `xcodebuild` does with the template's
/// `Debug.xcconfig` / `Release.xcconfig` chain, enough to prove which layer
/// wins. The conditional-setting rule is the documented Xcode behaviour as far
/// as it can be known without a Mac (INFERRED, never run on Xcode): among the
/// assignments of one key whose conditions all match, the one with the most
/// conditions wins, and the later one wins a tie.
library;

import 'dart:io';

class XcAssignment {
  XcAssignment({
    required this.key,
    required this.conditions,
    required this.value,
    required this.file,
    required this.line,
  });

  final String key;

  /// `{'config': 'Release', 'sdk': 'iphoneos*'}` for `KEY[config=Release][sdk=iphoneos*]`.
  final Map<String, String> conditions;
  final String value;
  final String file;
  final int line;

  @override
  String toString() =>
      '$file:$line $key${conditions.entries.map((e) => '[${e.key}=${e.value}]').join()} = $value';
}

class XcInclude {
  XcInclude({required this.path, required this.optional, required this.line});
  final String path;
  final bool optional;
  final int line;
}

class XcconfigFile {
  XcconfigFile(this.name, this.text) {
    _parse();
  }

  final String name;
  final String text;
  final List<Object> items = []; // XcAssignment | XcInclude, in file order
  final List<String> unparsedLines = [];

  Iterable<XcAssignment> get assignments => items.whereType<XcAssignment>();
  Iterable<XcInclude> get includes => items.whereType<XcInclude>();

  static final RegExp _include = RegExp(r'^#include(\?)?\s+"([^"]+)"\s*$');
  static final RegExp _assign = RegExp(
      r'^([A-Za-z_][A-Za-z0-9_]*)((?:\[[A-Za-z]+=[^\]]+\])*)\s*=\s*(.*)$');

  void _parse() {
    final lines = text.split('\n');
    for (var i = 0; i < lines.length; i++) {
      final raw = lines[i];
      final line = raw.trim();
      if (line.isEmpty || line.startsWith('//')) continue;
      final inc = _include.firstMatch(line);
      if (inc != null) {
        items.add(XcInclude(
            path: inc.group(2)!, optional: inc.group(1) != null, line: i + 1));
        continue;
      }
      final a = _assign.firstMatch(line);
      if (a != null) {
        final conditions = <String, String>{};
        for (final c
            in RegExp(r'\[([A-Za-z]+)=([^\]]+)\]').allMatches(a.group(2)!)) {
          conditions[c.group(1)!] = c.group(2)!;
        }
        items.add(XcAssignment(
          key: a.group(1)!,
          conditions: conditions,
          value: a.group(3)!.trim(),
          file: name,
          line: i + 1,
        ));
        continue;
      }
      unparsedLines.add('$name:${i + 1}: $raw');
    }
  }
}

/// Reasons [text] does not follow the grammar the generator promises for the
/// files it writes (and the template follows for the file it owns): UTF-8
/// without BOM, LF endings, one final newline, no tabs or trailing blanks, no
/// quotes in values, no `//` inside a value (it would start a comment).
List<String> xcconfigGrammarProblems(String name, String text) {
  final problems = <String>[];
  if (text.startsWith('﻿')) problems.add('$name: BOM');
  if (text.contains('\r')) problems.add('$name: CR in line endings');
  if (text.isNotEmpty && !text.endsWith('\n')) {
    problems.add('$name: no final newline');
  }
  if (text.endsWith('\n\n')) problems.add('$name: blank line at the end');
  final lines = text.split('\n');
  for (var i = 0; i < lines.length; i++) {
    final l = lines[i];
    final where = '$name:${i + 1}';
    if (l.contains('\t')) problems.add('$where: tab');
    if (l != l.trimRight()) problems.add('$where: trailing blank');
    final t = l.trim();
    if (t.isEmpty || t.startsWith('//')) continue;
    if (t.startsWith('#include')) {
      if (!XcconfigFile._include.hasMatch(t)) {
        problems.add('$where: malformed #include');
      }
      continue;
    }
    final m = XcconfigFile._assign.firstMatch(t);
    if (m == null) {
      problems.add('$where: not an assignment, include or comment');
      continue;
    }
    final value = m.group(3)!;
    if (value.contains('"')) problems.add('$where: quote in value');
    if (value.contains('//')) problems.add('$where: "//" in value');
  }
  return problems;
}

/// Resolves a chain of xcconfig files (`#include` followed depth first, in
/// order) for one build configuration and SDK.
class XcconfigResolver {
  XcconfigResolver({
    required this.root,
    this.virtualFiles = const {},
    this.overrides = const {},
  });

  /// The xcconfig to start from, e.g. `ios/Flutter/Release.xcconfig`.
  final String root;

  /// Contents for includes that are not tracked files (Flutter's untracked
  /// `Generated.xcconfig`, CocoaPods' `Pods/...`), keyed by the path as
  /// written in the `#include` line. A key mapped to null means "absent".
  final Map<String, String?> virtualFiles;

  /// Replacement contents by file basename (used to swap in a synthetic
  /// `Merchant.xcconfig`).
  final Map<String, String> overrides;

  final List<String> problems = [];

  List<XcAssignment> flatten() {
    problems.clear();
    final out = <XcAssignment>[];
    final rootText = overrides[_base(root)] ?? File(root).readAsStringSync();
    _walk(root, rootText, out, <String>{});
    return out;
  }

  static String _base(String path) => path.split('/').last;

  static String _dir(String path) =>
      path.contains('/') ? path.substring(0, path.lastIndexOf('/')) : '.';

  /// Where the text of an include comes from: an override, a virtual file or
  /// the disk; null when the file does not exist.
  String? _load(String includingPath, String written) {
    if (overrides.containsKey(_base(written))) return overrides[_base(written)];
    if (virtualFiles.containsKey(written)) return virtualFiles[written];
    final file = File('${_dir(includingPath)}/$written');
    return file.existsSync() ? file.readAsStringSync() : null;
  }

  void _walk(
      String path, String text, List<XcAssignment> out, Set<String> stack) {
    if (!stack.add(path)) {
      problems.add('include cycle at $path');
      return;
    }
    for (final item in XcconfigFile(path, text).items) {
      if (item is XcAssignment) {
        out.add(item);
      } else if (item is XcInclude) {
        final content = _load(path, item.path);
        if (content == null) {
          if (!item.optional) {
            problems.add('$path:${item.line}: required include '
                '"${item.path}" does not exist');
          }
          continue;
        }
        _walk('${_dir(path)}/${item.path}', content, out, stack);
      }
    }
    stack.remove(path);
  }

  /// The effective xcconfig-level value of every key for [config] and [sdk].
  Map<String, String> resolve(
      {required String config, String sdk = 'iphoneos'}) {
    final env = {'config': config, 'sdk': sdk};
    ambiguities.clear();
    final best = <String, XcAssignment>{};
    final atBest = <String, List<XcAssignment>>{};
    for (final a in flatten()) {
      if (!settingConditionsMatch(a.conditions, env)) continue;
      final current = best[a.key];
      if (current == null || a.conditions.length > current.conditions.length) {
        best[a.key] = a;
        atBest[a.key] = [a];
      } else if (a.conditions.length == current.conditions.length) {
        best[a.key] = a;
        atBest[a.key]!.add(a);
      }
    }
    // Differently conditioned assignments with different values at the same,
    // highest specificity: which one Xcode picks is not something this model
    // (or the template) should rely on. Repeating the same conditions is an
    // ordinary override and is not reported.
    for (final e in atBest.entries) {
      final shapes = {for (final a in e.value) a.conditions.toString()};
      final values = {for (final a in e.value) a.value};
      if (shapes.length > 1 && values.length > 1) {
        ambiguities.add('${e.key}: ${e.value.join(' | ')}');
      }
    }
    return {for (final e in best.entries) e.key: e.value.value};
  }

  /// Keys whose winning value depended on a tie between differently
  /// conditioned assignments, found by the last [resolve].
  final List<String> ambiguities = [];
}

/// Splits a raw setting key such as `DEVELOPMENT_TEAM[sdk=iphoneos*]` or
/// `A[config=Release][sdk=iphoneos*]` into its name and its conditions.
(String, Map<String, String>) splitSettingKey(String raw) {
  final bracket = raw.indexOf('[');
  if (bracket < 0) return (raw, const {});
  return (
    raw.substring(0, bracket),
    {
      for (final c in RegExp(r'\[([A-Za-z]+)=([^\]]+)\]')
          .allMatches(raw.substring(bracket)))
        c.group(1)!: c.group(2)!,
    },
  );
}

bool _globMatch(String pattern, String value) =>
    RegExp('^${RegExp.escape(pattern).replaceAll(r'\*', '.*')}\$')
        .hasMatch(value);

/// True when every condition in [conditions] holds in [env] (a `*` in a
/// condition value matches anything).
bool settingConditionsMatch(
    Map<String, String> conditions, Map<String, String> env) {
  for (final c in conditions.entries) {
    final actual = env[c.key];
    if (actual == null || !_globMatch(c.value, actual)) return false;
  }
  return true;
}

/// Expands `$(NAME)` references in [value] using [settings]; unknown names are
/// left in place (so a test can see that a name is a built-in).
String expandSettings(String value, Map<String, String> settings,
    {int depth = 0}) {
  if (depth > 8) return value;
  return value.replaceAllMapped(RegExp(r'\$\(([A-Za-z_][A-Za-z0-9_]*)\)'), (m) {
    final v = settings[m.group(1)!];
    return v == null
        ? m.group(0)!
        : expandSettings(v, settings, depth: depth + 1);
  });
}
