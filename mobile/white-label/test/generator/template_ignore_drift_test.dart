import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import '../../tool/merchant_generator/template_descriptor.dart';

// F16. Without git, every regular file below the template root is a candidate
// and only template.json keeps machine output out. The template's own ignore
// files say what the build tools write; this test derives paths from every
// rule of them and requires that the descriptor does not export those paths,
// so the two lists cannot drift apart. A rule the descriptor cannot express is
// an entry of [_exceptions] with its reason, and an exception that has become
// unnecessary fails too.

const List<String> _ignoreFiles = <String>[
  '.gitignore',
  'android/.gitignore',
  'ios/.gitignore',
];

/// The roots the descriptor includes whole, where a rule without a path can
/// match at any depth.
const List<String> _roots = <String>['lib', 'assets', 'android', 'ios'];

/// The first path segments that only exist at the repository root: a rule
/// that starts with one of them (after an optional `**/`) is at depth 0.
const Set<String> _platformRoots = <String>{
  'android',
  'ios',
  'macos',
  'windows',
  'linux',
};

class _Exception {
  const _Exception(this.reason, [this.checked = const <String>[]]);
  final String reason;

  /// What the descriptor DOES keep out of the export for this rule, asserted
  /// on its own.
  final List<String> checked;
}

const String _xcode3 = 'Xcode 3 era user files that no current tool writes; '
    'the ignore files re-include the default.* variants, which a descriptor '
    'pattern cannot express, so the descriptor leaves the whole class alone';

final Map<String, _Exception> _exceptions = <String, _Exception>{
  '.gitignore: *.lock': const _Exception(
      'pubspec.lock is kept on purpose (!pubspec.lock) and a descriptor '
      'pattern cannot negate; the CocoaPods lock file is excluded by name',
      ['ios/Podfile.lock']),
  '.gitignore: version': const _Exception(
      'a rule for the Flutter SDK repository itself, inherited; a file named '
      '"version" can be legitimate content'),
  'ios/.gitignore: pubspec.lock': const _Exception(
      'a descriptor glob for pubspec.lock at any depth would also match the '
      'root pubspec.lock, which is exported on purpose; the stray one that '
      'matters is excluded by name',
      ['ios/pubspec.lock']),
  for (final ext in ['mode1v3', 'mode2v3', 'pbxuser', 'perspectivev3']) ...{
    '.gitignore: **/ios/**/*.$ext': const _Exception(_xcode3),
    'ios/.gitignore: *.$ext': const _Exception(_xcode3),
  },
  for (final rule in [
    '.gitignore: **/ios/**/*sync/',
    'ios/.gitignore: **/*sync/',
  ])
    rule: const _Exception(
        'a wildcard inside a directory name, which the descriptor grammar '
        '(a fixed name after **/) cannot express; an Eclipse-era rule'),
  for (final rule in [
    '.gitignore: **/ios/**/Icon?',
    'ios/.gitignore: Icon?',
  ])
    rule: const _Exception(
        'the macOS custom-icon file "Icon" plus a carriage return; "?" is '
        'not a descriptor wildcard and the name is not content of this app'),
  for (final rule in [
    '.gitignore: **/ios/**/profile',
    'ios/.gitignore: profile',
  ])
    rule: const _Exception(
        'an Xcode profiling output of unknown shape (file or directory) that '
        'no build step of this template writes'),
};

TemplateDescriptor _real() =>
    loadTemplateDescriptor(File('tool/merchant_generator/template.json'));

/// The directory of the ignore file a `<file>: <rule>` key belongs to.
String _dirOf(String key) =>
    key.startsWith('.gitignore') ? '' : key.substring(0, key.indexOf('/'));

bool _included(TemplateDescriptor d, String path) =>
    d.include.any((i) => i.endsWith('/') ? path.startsWith(i) : path == i);

/// The rules of the three ignore files: `<file>: <rule>`, negations kept.
Map<String, String> _rules() {
  final out = <String, String>{};
  for (final f in _ignoreFiles) {
    for (final line in File(f).readAsLinesSync()) {
      final l = line.trim();
      if (l.isEmpty || l.startsWith('#')) continue;
      out['$f: $l'] = l;
    }
  }
  return out;
}

/// Paths the rule [rule] of the ignore file in directory [dir] ('' for the
/// root) matches. Each element is a group of alternatives: a rule that names
/// neither a wildcard nor a trailing slash can be a file or a directory, and
/// the descriptor may cover either form (a directory pattern covers what is
/// below, a file pattern the file itself).
List<List<String>> _groups(String dir, String rule) {
  var r = rule;
  final dirOnly = r.endsWith('/');
  if (dirOnly) r = r.substring(0, r.length - 1);
  var anyDepth = false;
  if (r.startsWith('/')) {
    r = r.substring(1);
  } else if (r.startsWith('**/')) {
    r = r.substring(3);
    anyDepth = !_platformRoots.contains(r.split('/').first);
  } else if (!r.contains('/')) {
    anyDepth = true;
  }
  final hasWildcard = r.split('/').last.contains(RegExp(r'[*?]'));
  r = r
      .replaceAll('/**/', '/x/')
      .replaceAll('**', 'x')
      .replaceAll('*', 'x')
      .replaceAll('?', 'x');
  final prefix = dir.isEmpty ? '' : '$dir/';
  final bases = <String>[
    prefix,
    if (anyDepth)
      for (final root in dir.isEmpty ? _roots : [dir]) ...[
        if (dir.isEmpty) '$root/',
        '$root/sub/',
      ],
  ];
  return [
    for (final b in bases.toSet())
      if (dirOnly)
        ['$b$r/x']
      else if (hasWildcard)
        ['$b$r']
      else
        ['$b$r', '$b$r/x'],
  ];
}

/// Groups of [rule] that lie inside the exported area and that the descriptor
/// still exports.
List<List<String>> _exposed(TemplateDescriptor d, String dir, String rule) => [
      for (final g in _groups(dir, rule))
        if (g.any((p) => _included(d, p)) && !g.any((p) => !d.isExported(p))) g,
    ];

void main() {
  final d = _real();
  final rules = _rules();

  test('the ignore files are where this test expects them', () {
    expect(rules, isNotEmpty);
    for (final f in _ignoreFiles) {
      expect(File(f).existsSync(), isTrue, reason: f);
    }
  });

  group('every ignore rule that concerns an exported path is in the descriptor',
      () {
    for (final entry in rules.entries) {
      final key = entry.key;
      final rule = entry.value;
      if (rule.startsWith('!') || _exceptions.containsKey(key)) continue;
      test(key, () {
        final dir = _dirOf(key);
        final exposed = _exposed(d, dir, rule);
        expect(exposed, isEmpty,
            reason: 'the ignore rule "$rule" of ${dir.isEmpty ? '.' : dir}/'
                '.gitignore matches these exported paths, which template.json '
                'does not keep out: add an exclude or never_export entry, or '
                'an _exceptions entry with its reason');
      });
    }
  });

  group('exceptions', () {
    test('every exception names a rule that exists', () {
      expect(_exceptions.keys.where((k) => !rules.containsKey(k)), isEmpty);
    });

    for (final entry in _exceptions.entries) {
      test('is still needed: ${entry.key}', () {
        final rule = rules[entry.key];
        if (rule == null) return;
        final dir = _dirOf(entry.key);
        expect(_exposed(d, dir, rule), isNotEmpty,
            reason: 'the descriptor now covers this rule: drop the exception');
        for (final p in entry.value.checked) {
          expect(d.isExported(p), isFalse, reason: p);
        }
      });
    }
  });

  test('the negations of the ignore files name files the template keeps', () {
    // The rules above cannot express "except"; what the ignore files re-include
    // and the template exports must still be exported.
    expect(rules.values, contains('!pubspec.lock'));
    expect(d.isExported('pubspec.lock'), isTrue);
    // `.env.example` is re-included by .gitignore; the descriptor refuses every
    // .env.* name (stricter on purpose: an example file has no place here).
    expect(rules.values, contains('!.env.example'));
    expect(d.isExported('android/app/.env.example'), isFalse);
  });

  test('output of the Android/Gradle toolchain that no ignore file lists', () {
    // Written by Gradle, Kotlin 2 and the IDE next to the sources of a
    // template that has been built once; the ignore files predate them.
    for (final p in [
      'android/app/.cxx/Debug/x86/build.ninja',
      'android/.cxx/x',
      'android/app/.externalNativeBuild/cmake/x',
      'android/.kotlin/sessions/kotlin-compiler-1.salive',
      'android/.kotlin/errors/errors-1.log',
      'android/syriapharmacy_android.iml',
      'android/app/app.iml',
      'ios/Runner.iml',
      'android/captures/a.png',
    ]) {
      expect(d.isExported(p), isFalse, reason: p);
    }
  });

  test('machine output of a built, unpacked template is not read (F16)', () {
    // Every path any covered ignore rule matches, written into a template
    // copy WITHOUT git, next to ordinary files: none of it is a candidate.
    final tmp = Directory.systemTemp.createTempSync('template_ignore_drift');
    addTearDown(() => tmp.deleteSync(recursive: true));
    void put(String rel) => File('${tmp.path}/$rel')
      ..createSync(recursive: true)
      ..writeAsStringSync('x');
    const keep = [
      'lib/main.dart',
      'pubspec.yaml',
      'pubspec.lock',
      'android/app/src/main/AndroidManifest.xml',
      'ios/Runner/Info.plist',
      'ios/ExportOptions.plist.template',
      'ios/Flutter/Merchant.xcconfig',
    ];
    keep.forEach(put);
    final machine = <String>{};
    for (final entry in rules.entries) {
      if (entry.value.startsWith('!') || _exceptions.containsKey(entry.key)) {
        continue;
      }
      for (final g in _groups(_dirOf(entry.key), entry.value)) {
        // Only the forms the descriptor covers can exist next to each other
        // on disk (an ambiguous rule is a file or a directory, not both).
        machine.addAll(g.where((p) => _included(d, p) && !d.isExported(p)));
      }
    }
    expect(machine.length, greaterThan(100));
    for (final p in machine) {
      put(p);
    }
    final ordinary = <String>{...keep};
    final tree = loadTemplateTree(tmp, d);
    final unexpected = tree.paths.where((p) => !ordinary.contains(p)).toList();
    expect(unexpected, isEmpty);
    expect(tree.paths.toSet(), ordinary);
  });
}
