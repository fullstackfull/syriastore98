import 'dart:convert';

/// The largest SVG the generator accepts: a launch mark is a handful of paths.
const int maxSvgBytes = 256 * 1024;

/// The result of [inspectSvg]: ok, or the [problem] with the file.
class SvgInspection {
  const SvgInspection.ok() : problem = null;
  const SvgInspection.bad(String this.problem);
  final String? problem;
  bool get ok => problem == null;
}

const String _svgNamespace = 'http://www.w3.org/2000/svg';

/// Elements that run code, load other content, link out or animate an
/// attribute (which could swap a reference at run time). Matched on the LOCAL
/// name, lower-cased: `<s:script xmlns:s="...svg">` is the same element as
/// `<script>` for an XML reader, whatever prefix it is written with.
const Set<String> _refusedElements = {
  'script',
  'foreignobject',
  'image',
  'iframe',
  'embed',
  'object',
  'style',
  'a',
  'animate',
  'set',
  'animatetransform',
  'animatemotion',
  'handler',
  // resource-loading elements of the XHTML vocabulary
  'img',
  'video',
  'audio',
  'source',
  'link',
};

final RegExp _comment = RegExp(r'<!--[\s\S]*?-->');
final RegExp _declaration = RegExp(r'<\?[\s\S]*?\?>');
// The XML declaration itself: `<?xml` then white space (or the end), never
// `<?xml-stylesheet` or any other target.
final RegExp _xmlDeclaration = RegExp(r'<\?xml(?:\s[\s\S]*?)?\?>');
// One of the five predefined entities, or any other reference.
final RegExp _predefinedEntity = RegExp(r'&(?:amp|lt|gt|quot|apos);');
final RegExp _cdata = RegExp(r'<!\[CDATA\[[\s\S]*?\]\]>');
final RegExp _tag = RegExp(r'<(/?)([A-Za-z_][\w.:-]*)'
    r'((?:\s+[A-Za-z_][\w.:-]*\s*=\s*(?:"[^"]*"|'
    "'[^']*'"
    r'))*)'
    r'\s*(/?)>');
final RegExp _attribute =
    RegExp(r'([A-Za-z_][\w.:-]*)\s*=\s*(?:"([^"]*)"|' "'([^']*)')");
final RegExp _urlReference =
    RegExp(r'url\(\s*(?:"|' "'" r')?\s*([^)"' "'" r']*)', caseSensitive: false);

/// Checks that [bytes] are a small, well-formed SVG that cannot run code or
/// pull other content in: strict UTF-8, one `svg` root with its namespace and
/// a `viewBox`, balanced markup, no DTD/entities and no entity reference other
/// than the five predefined ones in an attribute value, no processing
/// instruction but a leading XML declaration (an `xml-stylesheet` pulls a
/// style sheet in), none of the elements in [_refusedElements] under any
/// namespace prefix, no `on*` event attribute, no CSS escape (a backslash) where
/// a CSS value could be spelled to dodge the checks, and no reference to
/// anything but a fragment of the same file. It is a structural gate, not a
/// security sandbox: the app renders the file with a renderer that does not
/// run scripts; the checks keep the export free of content nobody reviewed.
SvgInspection inspectSvg(List<int> bytes) {
  if (bytes.isEmpty) {
    return const SvgInspection.bad('the file is empty');
  }
  if (bytes.length > maxSvgBytes) {
    return const SvgInspection.bad(
        'the file is larger than the $maxSvgBytes byte limit');
  }
  var data = bytes;
  if (data.length >= 3 &&
      data[0] == 0xEF &&
      data[1] == 0xBB &&
      data[2] == 0xBF) {
    data = data.sublist(3);
  }
  final String text;
  try {
    text = utf8.decode(data);
  } on FormatException {
    return const SvgInspection.bad('the file is not valid UTF-8 text');
  }
  if (RegExp(r'<!(?!--|\[CDATA\[)', caseSensitive: false).hasMatch(text)) {
    return const SvgInspection.bad(
        'a DOCTYPE or ENTITY declaration is not allowed');
  }

  final stack = <String>[];
  var sawRoot = false;
  var sawDeclaration = false;
  var closedRoot = false;
  var pos = 0;
  while (pos < text.length) {
    final lt = text.indexOf('<', pos);
    final between = text.substring(pos, lt < 0 ? text.length : lt);
    final outside = stack.isEmpty;
    if (outside && between.trim().isNotEmpty) {
      return const SvgInspection.bad('text outside the svg element');
    }
    if (lt < 0) {
      break;
    }
    pos = lt;
    final comment = _comment.matchAsPrefix(text, pos);
    if (comment != null) {
      pos = comment.end;
      continue;
    }
    if (text.startsWith('<!--', pos)) {
      return const SvgInspection.bad('an unterminated comment');
    }
    final declaration = _declaration.matchAsPrefix(text, pos);
    if (declaration != null) {
      // Only the XML declaration, once, before everything else.
      final xmlDecl = _xmlDeclaration.matchAsPrefix(text, pos);
      if (sawRoot ||
          sawDeclaration ||
          xmlDecl == null ||
          xmlDecl.end != declaration.end ||
          text.substring(0, pos).trim().isNotEmpty) {
        return const SvgInspection.bad(
            'a processing instruction other than the XML declaration is not allowed');
      }
      sawDeclaration = true;
      pos = declaration.end;
      continue;
    }
    final cdata = _cdata.matchAsPrefix(text, pos);
    if (cdata != null) {
      if (outside) {
        return const SvgInspection.bad('text outside the svg element');
      }
      pos = cdata.end;
      continue;
    }
    final tag = _tag.matchAsPrefix(text, pos);
    if (tag == null) {
      return const SvgInspection.bad('malformed markup');
    }
    pos = tag.end;
    final closing = tag.group(1) == '/';
    final name = tag.group(2)!;
    final attributes = tag.group(3) ?? '';
    final selfClosing = tag.group(4) == '/';
    // `s:script` is a script: compare the local name, whatever the prefix.
    final lower = name.substring(name.lastIndexOf(':') + 1).toLowerCase();
    if (_refusedElements.contains(lower)) {
      return SvgInspection.bad('the <$name> element is not allowed');
    }
    if (closing) {
      if (attributes.trim().isNotEmpty || selfClosing) {
        return const SvgInspection.bad('malformed markup');
      }
      if (stack.isEmpty || stack.removeLast() != name) {
        return SvgInspection.bad('</$name> does not match an open element');
      }
      if (stack.isEmpty) {
        closedRoot = true;
      }
      continue;
    }
    if (closedRoot) {
      return const SvgInspection.bad('more than one root element');
    }
    final attrs = <String, String>{};
    for (final m in _attribute.allMatches(attributes)) {
      final value = m.group(2) ?? m.group(3) ?? '';
      final key = m.group(1)!;
      if (attrs.containsKey(key)) {
        return SvgInspection.bad('the attribute "$key" is repeated');
      }
      attrs[key] = value;
    }
    if (!sawRoot) {
      sawRoot = true;
      if (name != 'svg') {
        return const SvgInspection.bad('the root element must be <svg>');
      }
      if (attrs['xmlns'] != _svgNamespace) {
        return const SvgInspection.bad(
            'the svg element needs xmlns="$_svgNamespace" (SVG namespace)');
      }
      if (!attrs.containsKey('viewBox')) {
        return const SvgInspection.bad('the svg element needs a viewBox');
      }
    }
    for (final e in attrs.entries) {
      final key = e.key.toLowerCase();
      final local = key.substring(key.lastIndexOf(':') + 1);
      final prefixed = key.contains(':');
      // Only the five predefined entities exist here (a DOCTYPE cannot define
      // more); a numeric or named reference could spell "url(" past the checks.
      final rawValue = e.value;
      if (rawValue.replaceAll(_predefinedEntity, '').contains('&')) {
        return SvgInspection.bad(
            'the attribute "${e.key}" holds an entity reference other than '
            '&amp; &lt; &gt; &quot; &apos;');
      }
      final value = _decodePredefined(rawValue).trim();
      if (local.startsWith('on')) {
        return SvgInspection.bad(
            'the event attribute "${e.key}" is not allowed');
      }
      // CSS escapes (\75rl( is url() let a value dodge every text check below.
      // They only mean something where a CSS value can sit: an unprefixed
      // (presentation or style) attribute, or any value that has a url( in it.
      // A design tool's prefixed metadata (a Windows path in an inkscape:
      // attribute) is not CSS.
      if (value.contains(r'\') &&
          (!prefixed || value.toLowerCase().contains('url('))) {
        return SvgInspection.bad(
            'the attribute "${e.key}" holds a backslash (a CSS escape)');
      }
      if ((local == 'href' || local == 'src') && !value.startsWith('#')) {
        return SvgInspection.bad(
            'the reference "${e.key}" may only point to a fragment (#id) of the same file');
      }
      final lowerValue = value.toLowerCase();
      if (lowerValue.contains('@import') || lowerValue.contains('image-set(')) {
        return SvgInspection.bad(
            'the attribute "${e.key}" loads other content (@import or image-set)');
      }
      for (final u in _urlReference.allMatches(value)) {
        if (!(u.group(1) ?? '').trim().startsWith('#')) {
          return SvgInspection.bad(
              'a url(...) in "${e.key}" may only point to a fragment (#id)');
        }
      }
    }
    if (!selfClosing) {
      stack.add(name);
    } else if (stack.isEmpty) {
      closedRoot = true;
    }
  }
  if (!sawRoot) {
    return const SvgInspection.bad('there is no svg element');
  }
  if (stack.isNotEmpty) {
    return SvgInspection.bad('<${stack.last}> is never closed');
  }
  return const SvgInspection.ok();
}

/// [value] with the five predefined entities replaced, in a single pass (so
/// `&amp;quot;` becomes the text `&quot;`, not a quote).
String _decodePredefined(String value) =>
    value.replaceAllMapped(_predefinedEntity, (m) {
      switch (m[0]) {
        case '&amp;':
          return '&';
        case '&lt;':
          return '<';
        case '&gt;':
          return '>';
        case '&quot;':
          return '"';
        default:
          return "'";
      }
    });
