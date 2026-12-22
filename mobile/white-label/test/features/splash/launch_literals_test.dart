import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The launch surfaces take every colour from the build (`LAUNCH_BACKGROUND`,
/// through `LaunchColors` / `LaunchPalette`). A colour literal creeping back
/// into `lib/features/splash/` would be a former brand's (or a merchant's)
/// colour baked into the reusable template and would seam against the native
/// launch screen (D-023), while the suite stayed green: widget tests with the
/// default colour cannot tell a literal from the configured value.
///
/// Allowed: white and transparent (colour-neutral). The template's own default
/// (`#1A237E`) is NOT allowed here: it lives once, in `TemplateIdentity` /
/// `LaunchColors`, and a copy in a launch surface is exactly the literal that
/// would hide a configured colour.
void main() {
  final root = Directory('lib/features/splash');

  /// Source without comments and string-free of nothing else: a literal in a
  /// comment is documentation, not a colour.
  String code(String source) => source
      .replaceAll(RegExp(r'/\*[\s\S]*?\*/'), '')
      .split('\n')
      .map((l) => l.replaceFirst(RegExp(r'//.*$'), ''))
      .join('\n');

  const allowedHex = <int>{
    0xFFFFFFFF, // white
    0x00FFFFFF, // transparent white
    0x00000000, // transparent
  };
  const allowedNamed = <String>{'white', 'transparent'};

  List<String> findings(String path, String source) {
    final out = <String>[];
    final text = code(source);
    for (final m in RegExp(r'0x([0-9A-Fa-f]{6,8})\b').allMatches(text)) {
      var v = int.parse(m.group(1)!, radix: 16);
      if (m.group(1)!.length == 6) v |= 0xFF000000;
      if (!allowedHex.contains(v)) out.add('$path: hex literal ${m.group(0)}');
    }
    for (final m in RegExp(r'#[0-9A-Fa-f]{6}\b').allMatches(text)) {
      out.add('$path: hex string ${m.group(0)}');
    }
    for (final m in RegExp(r'Color\.from(?:ARGB|RGBO)\s*\(').allMatches(text)) {
      out.add('$path: ${m.group(0)}');
    }
    for (final m in RegExp(r'\bColors\.([A-Za-z]\w*)').allMatches(text)) {
      if (!allowedNamed.contains(m.group(1))) {
        out.add('$path: Colors.${m.group(1)}');
      }
    }
    return out;
  }

  test('lib/features/splash has colour-literal-free launch surfaces', () {
    expect(root.existsSync(), isTrue, reason: 'run from the repository root');
    final files = root
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))
        .toList()
      ..sort((a, b) => a.path.compareTo(b.path));
    expect(files, isNotEmpty);

    final all = <String>[
      for (final f in files) ...findings(f.path, f.readAsStringSync()),
    ];
    expect(all, isEmpty,
        reason: 'derive colours from LaunchColors / LaunchPalette instead');
  });

  group('the scanner itself', () {
    test('flags a hex literal, a named colour and a hex string', () {
      expect(findings('x.dart', 'const a = Color(0xFF7B3FE4);'), hasLength(1));
      expect(findings('x.dart', 'final b = Colors.red;'), hasLength(1));
      expect(findings('x.dart', "const c = '#26ABF2';"), hasLength(1));
      expect(findings('x.dart', 'final d = Color.fromARGB(255, 1, 2, 3);'),
          hasLength(1));
      expect(findings('x.dart', 'const e = Color(0x4D26ABF2);'), hasLength(1));
    });

    test('allows white and transparent only', () {
      expect(findings('x.dart', 'final a = Colors.white;'), isEmpty);
      expect(findings('x.dart', 'final b = Colors.transparent;'), isEmpty);
      expect(findings('x.dart', 'const d = Color(0xFFFFFFFF);'), isEmpty);
      expect(findings('x.dart', 'const e = Color(0x00000000);'), isEmpty);
    });

    test('the template default is a literal like any other here', () {
      // The cases the second review's mutants used: the default colour back
      // in a launch surface would pass every default-colour widget test.
      expect(
          findings('x.dart', 'const a = ColoredBox(color: Color(0xFF1A237E));'),
          hasLength(1));
      expect(findings('x.dart', 'final b = Color(0x1A237E);'), hasLength(1));
      expect(findings('x.dart', "const c = '#1A237E';"), hasLength(1));
    });

    test('ignores comments', () {
      expect(
          findings('x.dart', '// Color(0xFF7B3FE4) and Colors.red\n'), isEmpty);
      expect(findings('x.dart', '/* Colors.green */ final a = 1;'), isEmpty);
    });
  });
}
