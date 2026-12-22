/// A small reader and structural validator for Xcode `project.pbxproj` files.
///
/// There is no `plutil`, `xcodeproj` or Xcode on the machines these tests run
/// on, so this parses the OpenStep property-list grammar directly and checks
/// the invariants Xcode relies on: every object id is defined exactly once,
/// every reference resolves, no object is orphaned, sections are id-sorted (as
/// Xcode writes them). It can prove the file is *well formed*; it cannot prove
/// Xcode accepts or builds it (that stays UNVERIFIED without a Mac).
library;

class PbxFormatException implements Exception {
  PbxFormatException(this.message);
  final String message;
  @override
  String toString() => 'PbxFormatException: $message';
}

/// A `{ key = value; ... }` dictionary that keeps order and duplicates.
class PbxDict {
  final List<MapEntry<String, Object?>> entries = [];

  Iterable<String> get keys => entries.map((e) => e.key);

  bool containsKey(String key) => entries.any((e) => e.key == key);

  Object? operator [](String key) {
    for (final e in entries) {
      if (e.key == key) return e.value;
    }
    return null;
  }

  String? string(String key) {
    final v = this[key];
    return v is String ? v : null;
  }

  PbxDict? dict(String key) {
    final v = this[key];
    return v is PbxDict ? v : null;
  }

  List<Object?>? list(String key) {
    final v = this[key];
    return v is List<Object?> ? v : null;
  }

  List<String> get duplicateKeys {
    final seen = <String>{};
    return [
      for (final k in keys)
        if (!seen.add(k)) k
    ];
  }
}

/// Parses the text of a pbxproj into [PbxDict] / `List<Object?>` / [String]
/// (strings are unquoted and unescaped).
Object? parsePbxproj(String text) {
  final p = _PbxParser(text);
  final v = p.value();
  p.skipTrivia();
  if (!p.atEnd) throw PbxFormatException('content after the root dict');
  return v;
}

class _PbxParser {
  _PbxParser(this.s);
  final String s;
  var i = 0;

  bool get atEnd => i >= s.length;

  void skipTrivia() {
    while (i < s.length) {
      final c = s[i];
      if (c == ' ' || c == '\t' || c == '\n' || c == '\r') {
        i++;
      } else if (s.startsWith('/*', i)) {
        final end = s.indexOf('*/', i + 2);
        if (end < 0) throw PbxFormatException('unterminated comment');
        i = end + 2;
      } else if (s.startsWith('//', i)) {
        final end = s.indexOf('\n', i);
        i = end < 0 ? s.length : end + 1;
      } else {
        break;
      }
    }
  }

  void expect(String ch) {
    skipTrivia();
    if (i >= s.length || s[i] != ch) {
      throw PbxFormatException('expected "$ch" at offset $i');
    }
    i++;
  }

  static final RegExp _unquoted = RegExp(r'[A-Za-z0-9_$/:.\-]+');

  String _string() {
    skipTrivia();
    if (i >= s.length) throw PbxFormatException('unexpected end of file');
    if (s[i] == '"') {
      i++;
      final sb = StringBuffer();
      while (true) {
        if (i >= s.length) throw PbxFormatException('unterminated string');
        final c = s[i++];
        if (c == '"') break;
        if (c != r'\') {
          sb.write(c);
          continue;
        }
        if (i >= s.length) throw PbxFormatException('dangling backslash');
        final e = s[i++];
        switch (e) {
          case 'n':
            sb.write('\n');
          case 't':
            sb.write('\t');
          case '"':
            sb.write('"');
          case r'\':
            sb.write(r'\');
          case "'":
            sb.write("'");
          default:
            throw PbxFormatException('unsupported escape \\$e');
        }
      }
      return sb.toString();
    }
    final m = _unquoted.matchAsPrefix(s, i);
    if (m == null) {
      throw PbxFormatException('unexpected "${s[i]}" at offset $i');
    }
    i = m.end;
    return m.group(0)!;
  }

  Object? value() {
    skipTrivia();
    if (i >= s.length) throw PbxFormatException('unexpected end of file');
    if (s[i] == '{') {
      i++;
      final d = PbxDict();
      while (true) {
        skipTrivia();
        if (i < s.length && s[i] == '}') {
          i++;
          return d;
        }
        final key = _string();
        expect('=');
        final v = value();
        expect(';');
        d.entries.add(MapEntry(key, v));
      }
    }
    if (s[i] == '(') {
      i++;
      final l = <Object?>[];
      while (true) {
        skipTrivia();
        if (i < s.length && s[i] == ')') {
          i++;
          return l;
        }
        l.add(value());
        skipTrivia();
        if (i < s.length && s[i] == ',') i++;
      }
    }
    return _string();
  }
}

final RegExp pbxIdPattern = RegExp(r'^[0-9A-F]{24}$');

/// Escapes [raw] the way Xcode writes a quoted pbxproj string.
String pbxQuote(String raw) {
  final sb = StringBuffer('"');
  for (final c in raw.split('')) {
    switch (c) {
      case '"':
        sb.write(r'\"');
      case r'\':
        sb.write(r'\\');
      case '\n':
        sb.write(r'\n');
      case '\t':
        sb.write(r'\t');
      default:
        sb.write(c);
    }
  }
  return (sb..write('"')).toString();
}

class PbxProject {
  PbxProject(this.text) {
    final parsed = parsePbxproj(text);
    if (parsed is! PbxDict) throw PbxFormatException('root is not a dict');
    root = parsed;
    final objs = root.dict('objects');
    if (objs == null) throw PbxFormatException('no objects dict');
    objects = objs;
  }

  final String text;
  late final PbxDict root;
  late final PbxDict objects;

  PbxDict? object(String id) {
    final v = objects[id];
    return v is PbxDict ? v : null;
  }

  Iterable<MapEntry<String, PbxDict>> objectsOf(String isa) sync* {
    for (final e in objects.entries) {
      final v = e.value;
      if (v is PbxDict && v.string('isa') == isa) yield MapEntry(e.key, v);
    }
  }

  /// The single native target (the app).
  MapEntry<String, PbxDict> get appTarget {
    final targets = objectsOf('PBXNativeTarget').toList();
    if (targets.length != 1) {
      throw PbxFormatException('expected exactly one native target');
    }
    return targets.single;
  }

  List<String> get appBuildPhaseIds =>
      (appTarget.value.list('buildPhases') ?? const []).cast<String>();

  /// Raw build settings of a configuration object by name ("Debug", ...), for
  /// the project (`target: false`) or the app target.
  PbxDict buildSettings(String configName, {required bool target}) {
    final owner = target ? appTarget.value : object(root.string('rootObject')!);
    final listId = owner?.string('buildConfigurationList');
    final list = listId == null ? null : object(listId);
    if (list == null) throw PbxFormatException('no configuration list');
    for (final id
        in (list.list('buildConfigurations') ?? const []).cast<String>()) {
      final c = object(id);
      if (c != null && c.string('name') == configName) {
        final bs = c.dict('buildSettings');
        if (bs != null) return bs;
      }
    }
    throw PbxFormatException('no $configName configuration');
  }

  /// The xcconfig file reference path (e.g. `Flutter/Release.xcconfig`) that
  /// is the base configuration of the target's [configName] configuration.
  String? targetBaseConfigPath(String configName) {
    final list = object(appTarget.value.string('buildConfigurationList')!);
    for (final id
        in (list?.list('buildConfigurations') ?? const []).cast<String>()) {
      final c = object(id);
      if (c != null && c.string('name') == configName) {
        final ref = c.string('baseConfigurationReference');
        return ref == null ? null : object(ref)?.string('path');
      }
    }
    return null;
  }

  /// Structural problems; empty means well formed.
  List<String> problems() {
    final out = <String>[];
    final dup = objects.duplicateKeys;
    if (dup.isNotEmpty) out.add('object ids defined more than once: $dup');

    final defined = <String>{};
    for (final e in objects.entries) {
      if (!pbxIdPattern.hasMatch(e.key)) {
        out.add('malformed object id ${e.key}');
      }
      defined.add(e.key);
      final v = e.value;
      if (v is! PbxDict || v.string('isa') == null) {
        out.add('object ${e.key} has no isa');
      }
    }

    final referenced = <String>{};
    void walk(Object? v, String where) {
      if (v is String) {
        if (pbxIdPattern.hasMatch(v)) {
          referenced.add(v);
          if (!defined.contains(v)) {
            out.add('$where references undefined id $v');
          }
        }
      } else if (v is List<Object?>) {
        for (final x in v) {
          walk(x, where);
        }
      } else if (v is PbxDict) {
        for (final e in v.entries) {
          walk(e.value, '$where.${e.key}');
        }
      }
    }

    for (final e in root.entries) {
      if (e.key != 'objects') walk(e.value, e.key);
    }
    for (final e in objects.entries) {
      final v = e.value;
      if (v is PbxDict) {
        for (final f in v.entries) {
          walk(f.value, '${e.key}.${f.key}');
        }
      }
    }

    final rootObject = root.string('rootObject');
    for (final id in defined) {
      if (id != rootObject && !referenced.contains(id)) {
        out.add('object $id is defined but never referenced (orphan)');
      }
    }

    // Typed references.
    void expectIsa(String owner, String field, Object? ids, Set<String> isas) {
      for (final id in (ids is List<Object?> ? ids : [ids])) {
        if (id is! String) continue;
        final o = object(id);
        if (o != null && !isas.contains(o.string('isa'))) {
          out.add('$owner.$field -> $id is ${o.string('isa')}, '
              'expected one of $isas');
        }
      }
    }

    const phases = {
      'PBXSourcesBuildPhase',
      'PBXFrameworksBuildPhase',
      'PBXResourcesBuildPhase',
      'PBXCopyFilesBuildPhase',
      'PBXShellScriptBuildPhase',
      'PBXHeadersBuildPhase',
    };
    for (final e in objects.entries) {
      final o = e.value;
      if (o is! PbxDict) continue;
      switch (o.string('isa')) {
        case 'PBXNativeTarget':
          expectIsa(e.key, 'buildPhases', o['buildPhases'], phases);
          expectIsa(e.key, 'buildConfigurationList',
              o['buildConfigurationList'], {'XCConfigurationList'});
        case 'PBXGroup':
          expectIsa(e.key, 'children', o['children'], {
            'PBXGroup',
            'PBXFileReference',
            'PBXVariantGroup',
            'XCVersionGroup',
          });
        case 'PBXVariantGroup':
          expectIsa(e.key, 'children', o['children'], {'PBXFileReference'});
        case 'XCConfigurationList':
          expectIsa(e.key, 'buildConfigurations', o['buildConfigurations'],
              {'XCBuildConfiguration'});
        case 'XCBuildConfiguration':
          expectIsa(e.key, 'baseConfigurationReference',
              o['baseConfigurationReference'], {'PBXFileReference'});
        case 'PBXBuildFile':
          expectIsa(e.key, 'fileRef', o['fileRef'],
              {'PBXFileReference', 'PBXVariantGroup', 'PBXGroup'});
        default:
          if (phases.contains(o.string('isa'))) {
            expectIsa(e.key, 'files', o['files'], {'PBXBuildFile'});
          }
      }
    }

    out.addAll(_sectionOrderProblems());
    return out;
  }

  /// Xcode writes every object section sorted by id; a hand edit that breaks
  /// that makes the next Xcode save reshuffle the file.
  List<String> _sectionOrderProblems() {
    final out = <String>[];
    String? section;
    String? previous;
    for (final line in text.split('\n')) {
      final begin = RegExp(r'^/\* Begin (\w+) section \*/$').firstMatch(line);
      if (begin != null) {
        section = begin.group(1);
        previous = null;
        continue;
      }
      if (line.startsWith('/* End ')) {
        section = null;
        continue;
      }
      if (section == null) continue;
      final m = RegExp(r'^\t\t([0-9A-F]{24}) ').firstMatch(line);
      if (m == null) continue;
      final id = m.group(1)!;
      if (previous != null && previous.compareTo(id) >= 0) {
        out.add('$section: $id is not after $previous');
      }
      previous = id;
    }
    return out;
  }
}
