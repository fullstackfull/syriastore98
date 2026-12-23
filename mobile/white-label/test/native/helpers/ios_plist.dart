/// A small reader for XML property lists (`Info.plist`, `*.entitlements`).
///
/// Text-level only, on purpose: the template tests must run on Linux with no
/// Xcode, no `plutil` and no extra package. It understands exactly the subset
/// the template files use (`dict`, `array`, `key`, `string`, `true`, `false`,
/// `integer`, `real`, `data`, `date`), keeps duplicate keys visible, and throws
/// a [PlistFormatException] on anything malformed, so "the file still parses"
/// is itself a check.
library;

class PlistFormatException implements Exception {
  PlistFormatException(this.message);
  final String message;
  @override
  String toString() => 'PlistFormatException: $message';
}

/// A `<dict>` with insertion order and duplicate-key tracking.
class PlistDict {
  final List<MapEntry<String, Object?>> entries = [];

  Iterable<String> get keys => entries.map((e) => e.key);

  bool containsKey(String key) => entries.any((e) => e.key == key);

  Object? operator [](String key) {
    for (final e in entries) {
      if (e.key == key) return e.value;
    }
    return null;
  }

  /// Keys that occur more than once (a plist writer would silently keep one).
  List<String> get duplicateKeys {
    final seen = <String>{};
    final dup = <String>[];
    for (final k in keys) {
      if (!seen.add(k)) dup.add(k);
    }
    return dup;
  }
}

class PlistDocument {
  PlistDocument(this.root, {required this.commentCount});

  final PlistDict root;

  /// `<!-- ... -->` comments anywhere in the file. A plist writer drops them,
  /// so dead commented-out keys are a smell in a generated-from-template file.
  final int commentCount;
}

final RegExp _token = RegExp(
  r'<\?xml[^>]*\?>'
  r'|<!DOCTYPE[^>]*>'
  r'|<!--[\s\S]*?-->'
  r'|<(/?)([A-Za-z]+)(?:\s[^>]*?)?(/?)>'
  r'|[^<]+',
);

String _decode(String s) => s
    .replaceAll('&lt;', '<')
    .replaceAll('&gt;', '>')
    .replaceAll('&quot;', '"')
    .replaceAll('&apos;', "'")
    .replaceAll('&amp;', '&');

PlistDocument parsePlistXml(String text) {
  final tokens = <_Tok>[];
  var comments = 0;
  var consumed = 0;
  for (final m in _token.allMatches(text)) {
    if (m.start != consumed) {
      throw PlistFormatException('unparseable text at offset $consumed');
    }
    consumed = m.end;
    final raw = m.group(0)!;
    if (raw.startsWith('<?xml') || raw.startsWith('<!DOCTYPE')) continue;
    if (raw.startsWith('<!--')) {
      comments++;
      continue;
    }
    if (m.group(2) != null) {
      final close = m.group(1) == '/';
      final selfClose = m.group(3) == '/';
      if (close && selfClose) {
        throw PlistFormatException('malformed tag $raw');
      }
      tokens.add(_Tok.tag(m.group(2)!, close: close, selfClose: selfClose));
    } else {
      tokens.add(_Tok.text(raw));
    }
  }
  if (consumed != text.length) {
    throw PlistFormatException('unparseable text at offset $consumed');
  }

  final p = _Parser(tokens);
  p.expectOpen('plist');
  final root = p.value();
  p.expectClose('plist');
  p.expectEnd();
  if (root is! PlistDict) {
    throw PlistFormatException('the root of the plist is not a dict');
  }
  return PlistDocument(root, commentCount: comments);
}

class _Tok {
  _Tok.tag(this.name, {required this.close, required this.selfClose})
      : text = null;
  _Tok.text(this.text)
      : name = null,
        close = false,
        selfClose = false;

  final String? name;
  final bool close;
  final bool selfClose;
  final String? text;

  bool get isText => text != null;
  bool get isBlank => isText && text!.trim().isEmpty;
}

class _Parser {
  _Parser(List<_Tok> all) : _t = all.where((t) => !t.isBlank).toList();

  final List<_Tok> _t;
  var _i = 0;

  _Tok _next() {
    if (_i >= _t.length) throw PlistFormatException('unexpected end of file');
    return _t[_i++];
  }

  _Tok _peek() {
    if (_i >= _t.length) throw PlistFormatException('unexpected end of file');
    return _t[_i];
  }

  void expectOpen(String name) {
    final t = _next();
    if (t.isText || t.close || t.selfClose || t.name != name) {
      throw PlistFormatException('expected <$name>');
    }
  }

  void expectClose(String name) {
    final t = _next();
    if (t.isText || !t.close || t.name != name) {
      throw PlistFormatException('expected </$name>');
    }
  }

  void expectEnd() {
    if (_i != _t.length) {
      throw PlistFormatException('content after </plist>');
    }
  }

  String _textElement(String name) {
    // <name>text</name>, or <name/> for the empty string.
    final sb = StringBuffer();
    while (!(_peek().close && _peek().name == name)) {
      final t = _next();
      if (!t.isText) {
        throw PlistFormatException('unexpected <${t.name}> inside <$name>');
      }
      sb.write(t.text);
    }
    expectClose(name);
    return _decode(sb.toString());
  }

  Object? value() {
    final t = _next();
    if (t.isText || t.close) {
      throw PlistFormatException('expected a value');
    }
    switch (t.name) {
      case 'true':
        return _selfClosed(t, true);
      case 'false':
        return _selfClosed(t, false);
      case 'string':
      case 'data':
      case 'date':
        return t.selfClose ? '' : _textElement(t.name!);
      case 'integer':
        return int.parse(_textElement('integer').trim());
      case 'real':
        return double.parse(_textElement('real').trim());
      case 'array':
        final list = <Object?>[];
        if (t.selfClose) return list;
        while (!(_peek().close && _peek().name == 'array')) {
          list.add(value());
        }
        expectClose('array');
        return list;
      case 'dict':
        final dict = PlistDict();
        if (t.selfClose) return dict;
        while (!(_peek().close && _peek().name == 'dict')) {
          expectOpen('key');
          final key = _textElement('key');
          dict.entries.add(MapEntry(key, value()));
        }
        expectClose('dict');
        return dict;
      default:
        throw PlistFormatException('unsupported element <${t.name}>');
    }
  }

  Object? _selfClosed(_Tok t, Object? v) {
    if (!t.selfClose) {
      throw PlistFormatException('<${t.name}> must be <${t.name}/>');
    }
    return v;
  }
}

/// Every `$(NAME)` / `$(NAME:modifier)` build-setting reference in [text].
Set<String> buildSettingReferences(String text) =>
    RegExp(r'\$\(([A-Za-z_][A-Za-z0-9_]*)(?::[^)]*)?\)')
        .allMatches(text)
        .map((m) => m.group(1)!)
        .toSet();
