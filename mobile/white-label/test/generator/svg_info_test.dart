import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/svg_info.dart';

const String _ok =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">'
    '<path fill="#FFFFFF" d="M0 0L10 10"/></svg>';

String? problem(String svg) => inspectSvg(utf8.encode(svg)).problem;

void main() {
  group('accepts', () {
    test('the template\'s own launch marks', () {
      final marks = Directory('assets/launch')
          .listSync()
          .whereType<File>()
          .where((f) => f.path.endsWith('.svg'))
          .toList();
      expect(marks, isNotEmpty);
      for (final f in marks) {
        expect(inspectSvg(f.readAsBytesSync()).problem, isNull, reason: f.path);
      }
    });

    test('a minimal mark', () {
      expect(inspectSvg(utf8.encode(_ok)).ok, isTrue);
    });

    test('an XML declaration, comments, a BOM and surrounding whitespace', () {
      final text = '\n<?xml version="1.0" encoding="UTF-8"?>\n'
          '<!-- exported by a design tool -->\n$_ok\n<!-- end -->\n';
      expect(problem(text), isNull);
      expect(inspectSvg([0xEF, 0xBB, 0xBF, ...utf8.encode(text)]).ok, isTrue);
    });

    test('nested groups, a title, a local fragment reference and single quotes',
        () {
      expect(
          problem("<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 4 4'>"
              '<title>Mark &amp; more</title><defs><path id="p" d="M0 0"/></defs>'
              '<g><use href="#p"/><use xlink:href="#p"/></g></svg>'),
          isNull);
    });
  });

  group('accepts, continued', () {
    test('a design tool\'s metadata: extra namespaces, prefixed attributes',
        () {
      // Inkscape writes a Windows path into a prefixed, non-SVG attribute.
      expect(
          problem('<?xml version="1.0" encoding="UTF-8" standalone="no"?>\n'
              '<svg xmlns="http://www.w3.org/2000/svg" '
              'xmlns:xlink="http://www.w3.org/1999/xlink" '
              'xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" '
              'xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" '
              'viewBox="0 0 10 10" inkscape:version="1.3">'
              '<sodipodi:namedview id="nv" inkscape:export-filename="C:\\Users\\me\\mark.png"/>'
              '<metadata id="m"><title>mark</title></metadata>'
              '<path fill="#fff" d="M0 0L10 10"/></svg>'),
          isNull);
    });

    test('the five predefined entities in an attribute value', () {
      expect(
          problem('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">'
              '<path id="a&amp;b&lt;c&gt;d&quot;e&apos;f" d="M0 0"/></svg>'),
          isNull);
    });

    test('a prefixed element that is not on the refused list', () {
      expect(
          problem('<svg xmlns="http://www.w3.org/2000/svg" '
              'xmlns:s="http://www.w3.org/2000/svg" viewBox="0 0 1 1">'
              '<s:g><s:path d="M0 0"/></s:g></svg>'),
          isNull);
    });
  });

  group('refuses', () {
    const root = '<svg xmlns="http://www.w3.org/2000/svg" '
        'xmlns:s="http://www.w3.org/2000/svg" '
        'xmlns:h="http://www.w3.org/1999/xhtml" viewBox="0 0 1 1">';

    test('active or embedded content behind a namespace prefix', () {
      // A prefixed element in the SVG (or XHTML) namespace is the same element
      // for an XML reader, so the list is matched on the local name.
      for (final element in [
        'script',
        'foreignObject',
        'image',
        'iframe',
        'embed',
        'object',
        'style',
        'a',
        'animate',
        'set',
        'animateTransform',
        'animateMotion',
        'handler',
        'img',
        'video',
        'audio',
        'source',
        'link',
      ]) {
        for (final prefix in ['s', 'h', 'SVG', 'x', 'a1.b-c']) {
          for (final tag in [
            '<$prefix:$element/>',
            '<$prefix:${element.toUpperCase()}></$prefix:${element.toUpperCase()}>',
            '<$prefix:${element.toLowerCase()} href="#u" attributeName="href" to="https://e.example/a.svg#b"></$prefix:${element.toLowerCase()}>',
          ]) {
            expect(problem('$root$tag</svg>'), contains('not allowed'),
                reason: tag);
          }
        }
      }
    });

    test('a refused element nested inside a prefixed one', () {
      expect(
          problem('$root<s:foreignObject><h:iframe src="https://e.example/x"/>'
              '</s:foreignObject></svg>'),
          contains('not allowed'));
    });

    test('a processing instruction other than the leading XML declaration', () {
      for (final bad in [
        '<?xml-stylesheet type="text/css" href="https://e.example/a.css"?>$_ok',
        '<?xml version="1.0"?><?xml-stylesheet href="#s"?>$_ok',
        '<?php echo 1; ?>$_ok',
        '<?foo?><?xml version="1.0"?>$_ok',
        '<?xml version="1.0"?><?xml version="1.0"?>$_ok',
        '<?xml-stylesheet?>$_ok',
        '<?XML version="1.0"?>$_ok',
        '<?xmlfoo bar?>$_ok',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><?target data?></svg>',
        '$_ok<?xml version="1.0"?>',
      ]) {
        expect(problem(bad), contains('processing instruction'), reason: bad);
      }
    });

    test('an entity reference other than the five predefined ones', () {
      for (final value in [
        '&#117;rl(https://e.example/a.svg#f)',
        '&#x75;rl(https://e.example/a.svg#f)',
        '&#X75;rl(https://e.example/a.svg#f)',
        'a&#45;b',
        '&nbsp;',
        '&Tab;',
        '&amp',
        '&',
        'x & y',
        '&#;',
        '&amp;&foo;',
      ]) {
        expect(problem('$root<path fill="$value"/></svg>'), contains('entity'),
            reason: value);
      }
    });

    test('a predefined entity cannot hide a reference', () {
      for (final attribute in [
        'style="fill:url(&quot;https://e.example/a.svg#f&quot;)"',
        'fill="url(&apos;https://e.example/a.svg#f&apos;)"',
        'href="https://e.example/a.svg#f"',
      ]) {
        expect(problem('$root<use $attribute/></svg>'), isNotNull,
            reason: attribute);
      }
      // ... and decoding happens once: "&amp;quot;" is text, not a quote
      expect(problem('$root<use fill="a&amp;quot;b"/></svg>'), isNull);
    });

    test('a CSS escape in a presentation attribute or a style', () {
      for (final attribute in [
        r'fill="\75rl(https://e.example/a.svg#f)"',
        r'fill="\000075rl(https://e.example/a.svg#f)"',
        r'style="fill:\75 rl(https://e.example/a.svg#f)"',
        r'style="color:red\;"',
        r'stroke="url(\#a)"',
        r'inkscape:foo="url(\#a)"',
        r'filter="\75rl(#a)"',
      ]) {
        expect(problem('$root<path $attribute d="M0 0"/></svg>'),
            contains('backslash'),
            reason: attribute);
      }
    });

    test('an event handler or a reference on a prefixed attribute', () {
      for (final attribute in [
        'xlink:onclick="x()"',
        's:onload="x()"',
        'h:href="https://e.example/a.svg#b"',
        'any:href="//e.example/a.svg"',
        'src="https://e.example/a.png"',
        'xlink:src="https://e.example/a.png"',
        'style="@import url(#a)"',
        'style="fill:image-set(#a 1x)"',
        'fill="IMAGE-SET(#a 1x)"',
      ]) {
        expect(problem('$root<use $attribute/></svg>'), isNotNull,
            reason: attribute);
      }
    });

    test('a local fragment is still fine in every spelling', () {
      for (final attribute in [
        'href="#p"',
        'xlink:href="#p"',
        'h:href="#p"',
        'fill="url(#p)"',
        "style=\"fill:url('#p');stroke:URL( #q )\"",
        'src="#p"',
        // quotes spelled as predefined entities are quotes (decoded once)
        'fill="url(&quot;#p&quot;)"',
        'style="fill:url(&apos;#p&apos;)"',
      ]) {
        expect(problem('$root<use $attribute/></svg>'), isNull,
            reason: attribute);
      }
    });

    test('an empty file, bytes that are not UTF-8, and a PNG', () {
      expect(inspectSvg(const []).ok, isFalse);
      expect(inspectSvg(const [0x3C, 0xFF, 0xFE, 0x3E]).ok, isFalse);
      expect(
          inspectSvg(const [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]).ok,
          isFalse);
    });

    test('a file over the size limit', () {
      final padding = 'x' * (maxSvgBytes + 1);
      expect(problem('$_ok<!-- $padding -->'), contains('limit'));
    });

    test('a root element that is not svg', () {
      expect(
          problem(
              '<html xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"></html>'),
          contains('svg'));
    });

    test('a missing namespace or viewBox', () {
      expect(problem('<svg viewBox="0 0 1 1"></svg>'), contains('namespace'));
      expect(problem('<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
          contains('viewBox'));
      expect(
          problem(
              '<svg xmlns="http://www.w3.org/1999/xhtml" viewBox="0 0 1 1"></svg>'),
          contains('namespace'));
    });

    test('malformed markup', () {
      for (final bad in [
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><g></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"></g></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox=0 0 1 1></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><</svg>',
        '$_ok$_ok',
        '$_ok trailing text',
        'text before $_ok',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><!-- open</svg>',
      ]) {
        expect(problem(bad), isNotNull, reason: bad);
      }
    });

    test('declarations that can pull in other content', () {
      for (final bad in [
        '<!DOCTYPE svg SYSTEM "http://example.invalid/x.dtd">$_ok',
        '<!DOCTYPE svg [<!ENTITY a "b">]>$_ok',
        '<!ENTITY a "b">$_ok',
      ]) {
        expect(problem(bad), contains('DOCTYPE or ENTITY'), reason: bad);
      }
    });

    test('active or embedded content, in any letter case', () {
      for (final element in [
        'script',
        'SCRIPT',
        'foreignObject',
        'image',
        'iframe',
        'embed',
        'object',
        'style',
        'a',
        'animate',
        'set',
      ]) {
        expect(
            problem('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">'
                '<$element/></svg>'),
            isNotNull,
            reason: element);
      }
    });

    test('event handlers and external references', () {
      for (final attribute in [
        'onload="x()"',
        'onclick = \'x()\'',
        'ONMOUSEOVER="x()"',
        'href="https://example.invalid/a.svg#x"',
        'xlink:href="http://example.invalid/a.png"',
        'href="data:image/png;base64,AAAA"',
        'href="file:///etc/passwd"',
        'href="other.svg#frag"',
        'style="fill:url(https://example.invalid/p)"',
      ]) {
        expect(
            problem('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">'
                '<use $attribute/></svg>'),
            isNotNull,
            reason: attribute);
      }
    });
  });
}
