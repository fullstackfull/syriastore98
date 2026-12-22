import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';

import '../../tool/merchant_generator/ios_usage_descriptions.dart';
import 'helpers/ios_pbxproj.dart';
import 'helpers/ios_plist.dart';
import 'helpers/ios_xcconfig.dart';

/// Contract tests for the iOS side of the white-label template
/// (`docs/architecture/TEMPLATE-CONTRACT.md` section 5, owner directive D-023).
///
/// Everything here is text-level. There is no Xcode, `plutil` or macOS in the
/// environments that run it, so it proves that the committed files are
/// well formed, free of merchant identity and consistent with each other. It
/// does NOT prove that Xcode opens, builds, signs or runs the result; that
/// stays UNVERIFIED until a Mac builds the template.

const _pbxPath = 'ios/Runner.xcodeproj/project.pbxproj';

String _read(String path) => File(path).readAsStringSync();

/// 0 = the ignore rules cover [path], 1 = they do not, null = git cannot answer
/// here (no executable, not a repository). `--no-index` evaluates the rules
/// even for a path git already tracks, which plain `check-ignore` skips.
int? _gitCheckIgnore(String path) {
  try {
    final code =
        Process.runSync('git', ['check-ignore', '-q', '--no-index', path])
            .exitCode;
    return code == 0 || code == 1 ? code : null;
  } on ProcessException {
    return null;
  }
}

/// Whether git tracks [path]: true/false, or null when git cannot answer.
bool? _gitTracks(String path) {
  try {
    final r = Process.runSync('git', ['ls-files', '--error-unmatch', path]);
    if (r.exitCode == 0) return true;
    if (r.exitCode == 1) return false;
    return null;
  } on ProcessException {
    return null;
  }
}

/// The merchant-facing build variables of `Merchant.xcconfig` (contract
/// section 5) and the neutral value the committed `Template.xcconfig` gives
/// each. Empty means "not configured": a feature that needs it stays inert.
final Map<String, String> _templateValues = {
  'APPLE_TEAM_ID': '',
  'APP_DISPLAY_NAME': TemplateIdentity.appName,
  'APS_ENVIRONMENT': 'development',
  'DEEP_LINK_HOST': '',
  'FACEBOOK_APP_ID': '',
  'FACEBOOK_CLIENT_TOKEN': '',
  'GMS_API_KEY': '',
  'GOOGLE_IOS_CLIENT_ID': '',
  'GOOGLE_REVERSED_CLIENT_ID': '',
  'GOOGLE_SERVER_CLIENT_ID': '',
  'IOS_BUNDLE_ID': TemplateIdentity.iosBundleId,
  'PROVISIONING_PROFILE_NAME': '',
  'URL_SCHEME': TemplateIdentity.urlScheme,
};

/// Provided by Xcode, Flutter's untracked `Generated.xcconfig` or CocoaPods,
/// so no committed file defines them.
const _builtInVariables = {
  'CONFIGURATION',
  'DERIVED_FILE_DIR',
  'DEVELOPMENT_LANGUAGE',
  'EXECUTABLE_NAME',
  'FLUTTER_BUILD_NAME',
  'FLUTTER_BUILD_NUMBER',
  'INFOPLIST_PATH',
  'PODS_PODFILE_DIR_PATH',
  'PODS_ROOT',
  'PROJECT_DIR',
  'TARGET_BUILD_DIR',
  'TARGET_NAME',
  'inherited',
};

/// Every name `$(NAME)` may legitimately refer to in the template: the
/// template layer, a build setting the app target itself defines, or a built-in.
Set<String> _definedVariables() {
  final pbx = PbxProject(_read(_pbxPath));
  final names = {
    ..._builtInVariables,
    ..._templateValues.keys,
    ...XcconfigFile('Template.xcconfig', _read('ios/Flutter/Template.xcconfig'))
        .assignments
        .map((a) => a.key),
  };
  for (final c in ['Debug', 'Release', 'Profile']) {
    for (final k in _stringSettings(pbx.buildSettings(c, target: true)).keys) {
      names.add(splitSettingKey(k).$1);
    }
  }
  return names;
}

/// Tokens that look like a reverse-DNS id, a host, a Google client id, an API
/// key, a team id or a long numeric app id, except the template's own and
/// Apple's/Flutter's. A generic net under the hashed legacy-value scan: it
/// needs no knowledge of any former merchant.
List<String> _identityOffenders(String text) {
  final out = <String>[];
  final reverseDns = RegExp(
      r'\b(?:com|net|org|io|app|me|co|dev|xyz)\.[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)+\b');
  const allowedPrefixes = [
    'com.apple.',
    'io.flutter.',
    'com.example.whitelabel'
  ];
  for (final m in reverseDns.allMatches(text)) {
    final t = m.group(0)!;
    if (!allowedPrefixes.any(t.startsWith)) out.add('id-like token "$t"');
  }
  final host = RegExp(
      r'\b[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.(?:com|net|org|io|xyz|app|dev|shop|store)\b');
  const allowedHosts = {
    'www.apple.com',
    'apple.com',
    'Runner.app',
    'template.invalid'
  };
  for (final m in host.allMatches(text)) {
    final t = m.group(0)!;
    if (!allowedHosts.contains(t) && !allowedPrefixes.any(t.startsWith)) {
      out.add('host-like token "$t"');
    }
  }
  if (RegExp(r'\b\d{6,}-[a-z0-9]{20,}\.apps\.googleusercontent\.com\b')
      .hasMatch(text)) {
    out.add('Google client id');
  }
  if (RegExp(r'AIza[0-9A-Za-z_\-]{30,}').hasMatch(text)) out.add('API key');
  if (RegExp(r'DEVELOPMENT_TEAM\s*=\s*"?[A-Z0-9]{10}\b').hasMatch(text)) {
    out.add('team id');
  }
  for (final m in RegExp(r'(?<![\w.])\d{10,}(?![\w.])').allMatches(text)) {
    if (m.group(0) != '2147483647') out.add('long number "${m.group(0)}"');
  }
  return out;
}

/// The hand-maintained text files under ios/ (not asset catalogs, Pods or the
/// machine-written files Flutter and CocoaPods generate).
List<File> _iosTextSources() {
  const skipDirs = {
    'Assets.xcassets',
    'Pods',
    'ephemeral',
    'xcuserdata',
    '.symlinks',
    'DerivedData',
  };
  const skipNames = {'Generated.xcconfig', 'flutter_export_environment.sh'};
  const binary = {'.png', '.jpg', '.jpeg', '.a', '.gif'};
  final out = <File>[];
  void walk(Directory d) {
    for (final e in d.listSync()) {
      final name = e.path.split('/').last;
      if (e is Directory) {
        if (!skipDirs.contains(name)) walk(e);
      } else if (e is File) {
        if (skipNames.contains(name) ||
            name.startsWith('GeneratedPluginRegistrant.') ||
            binary.any(name.endsWith)) {
          continue;
        }
        out.add(e);
      }
    }
  }

  walk(Directory('ios'));
  return out..sort((a, b) => a.path.compareTo(b.path));
}

/// A synthetic, fictional merchant (never a real one) for resolver tests.
const _acmeMerchantXcconfig = '''
// synthetic merchant used by the tests
APPLE_TEAM_ID = ABCDE12345
APP_DISPLAY_NAME = Acme Shop
APS_ENVIRONMENT = development
APS_ENVIRONMENT[config=Release] = production
APS_ENVIRONMENT[config=Profile] = production
GMS_API_KEY = acme-maps-key
IOS_BUNDLE_ID = com.acme.shop
PROVISIONING_PROFILE_NAME = Acme AppStore
URL_SCHEME = acmeshop
''';

/// Stands in for Flutter's untracked, machine-written `Generated.xcconfig`.
const _generatedXcconfig =
    'FLUTTER_BUILD_NAME = 1.0.0\nFLUTTER_BUILD_NUMBER = 1\n';

XcconfigResolver _resolverFor(String config,
    {Map<String, String> overrides = const {}}) {
  return XcconfigResolver(
    root: 'ios/Flutter/$config.xcconfig',
    virtualFiles: {'Generated.xcconfig': _generatedXcconfig},
    overrides: overrides,
  );
}

/// String-valued build settings of one level (lists are not needed here).
Map<String, String> _stringSettings(PbxDict d) => {
      for (final e in d.entries)
        if (e.value is String) e.key: e.value as String,
    };

/// The winning value of every setting in [raw] under [env]: the most specific
/// matching condition wins, the later one breaks a tie.
Map<String, String> _pick(Map<String, String> raw, Map<String, String> env) {
  final best = <String, (int, String)>{};
  raw.forEach((rawKey, value) {
    final (name, conditions) = splitSettingKey(rawKey);
    if (!settingConditionsMatch(conditions, env)) return;
    final current = best[name];
    if (current == null || conditions.length >= current.$1) {
      best[name] = (conditions.length, value);
    }
  });
  return {for (final e in best.entries) e.key: e.value.$2};
}

/// What xcodebuild would use for the app target in [config] for [sdk]:
/// target-level pbxproj settings, then the target's xcconfig chain, then the
/// project-level pbxproj settings, with `$(NAME)` references expanded.
/// Built-ins that only Xcode knows stay as `$(NAME)`.
Map<String, String> _effectiveSettings(String config,
    {String sdk = 'iphoneos', Map<String, String> overrides = const {}}) {
  final env = {'config': config, 'sdk': sdk};
  final pbx = PbxProject(_read(_pbxPath));
  final target =
      _pick(_stringSettings(pbx.buildSettings(config, target: true)), env);
  final project =
      _pick(_stringSettings(pbx.buildSettings(config, target: false)), env);
  final base = pbx
      .targetBaseConfigPath(config)!
      .split('/')
      .last
      .replaceAll('.xcconfig', '');
  final xc = _resolverFor(base, overrides: overrides)
      .resolve(config: config, sdk: sdk);
  final merged = {...project, ...xc, ...target};
  return {
    for (final e in merged.entries) e.key: expandSettings(e.value, merged),
  };
}

void main() {
  group('the readers used by these tests can fail', () {
    // A validator that cannot fail proves nothing, so every check the real
    // tests rely on is shown to trip on a hand-made defect of the real file.
    final good = _read(_pbxPath);

    List<String> problemsOf(String text) => PbxProject(text).problems();

    test('the committed pbxproj is the well formed baseline', () {
      expect(problemsOf(good), isEmpty);
    });

    test('an object id defined twice is reported', () {
      const line =
          '\t\t97C146FE1CF9000F007C117D /* Assets.xcassets in Resources */ = '
          '{isa = PBXBuildFile; fileRef = 97C146FD1CF9000F007C117D /* Assets.xcassets */; };\n';
      expect(good, contains(line));
      expect(problemsOf(good.replaceFirst(line, line + line)),
          contains(contains('defined more than once')));
    });

    test('a reference to an undefined id is reported', () {
      final bad = good.replaceFirst('fileRef = 74858FAE1ED2DC5600515810',
          'fileRef = 74858FAE1ED2DC5600515811');
      expect(problemsOf(bad), contains(contains('undefined id')));
    });

    test('an object nobody references is reported as an orphan', () {
      final bad = good.replaceFirst(
          '\t\t\t\tB98C27E026CBC6A7005C35DC /* Runner.entitlements */,\n', '');
      expect(problemsOf(bad), contains(contains('orphan')));
    });

    test('a section that is not sorted by id is reported', () {
      final lines = good.split('\n');
      final first = lines.indexWhere(
          (l) => l.contains('in Resources */ = {isa = PBXBuildFile'));
      final tmp = lines[first];
      lines[first] = lines[first + 1];
      lines[first + 1] = tmp;
      expect(problemsOf(lines.join('\n')), contains(contains('is not after')));
    });

    test('a reference to an object of the wrong kind is reported', () {
      final bad = good.replaceFirst(
          '\t\t\t\t97C146EC1CF9000F007C117D /* Resources */,\n',
          '\t\t\t\t97C146EC1CF9000F007C117D /* Resources */,\n'
              '\t\t\t\t97C146ED1CF9000F007C117D /* Runner */,\n');
      expect(problemsOf(bad), contains(contains('expected one of')));
    });

    test('unbalanced input does not parse', () {
      expect(() => parsePbxproj(good.substring(0, good.length - 3)),
          throwsA(isA<PbxFormatException>()));
    });

    test('the string reader unescapes what Xcode escapes', () {
      final v = parsePbxproj(r'{ s = "a\"b\\c\nd"; }') as PbxDict;
      expect(v.string('s'), 'a"b\\c\nd');
      expect(pbxQuote('a"b\\c\nd'), r'"a\"b\\c\nd"');
    });

    test('the plist reader rejects malformed and duplicate-key input', () {
      const head =
          '<?xml version="1.0" encoding="UTF-8"?>\n<plist version="1.0">\n';
      expect(
          () => parsePlistXml(
              '$head<dict><key>a</key><string>x</string></plist>'),
          throwsA(isA<PlistFormatException>()));
      expect(() => parsePlistXml('$head<dict><key>a</key></dict></plist>'),
          throwsA(isA<PlistFormatException>()));
      final doc = parsePlistXml(
          '$head<!-- c --><dict><key>a</key><true/><key>a</key><false/></dict></plist>');
      expect(doc.root.duplicateKeys, ['a']);
      expect(doc.commentCount, 1);
    });

    test('the xcconfig grammar check flags quotes, comments in values and CRLF',
        () {
      expect(xcconfigGrammarProblems('t', 'A = b\n'), isEmpty);
      expect(xcconfigGrammarProblems('t', 'A = "b"\n'), isNotEmpty);
      expect(xcconfigGrammarProblems('t', 'A = http://x\n'), isNotEmpty);
      expect(xcconfigGrammarProblems('t', 'A = b\r\n'), isNotEmpty);
      expect(xcconfigGrammarProblems('t', 'A = b '), isNotEmpty);
      expect(xcconfigGrammarProblems('t', 'garbage\n'), isNotEmpty);
    });

    test(
        'the xcconfig resolver: later wins, a conditional beats an unconditional',
        () {
      final r = XcconfigResolver(root: 'x/Root.xcconfig', overrides: {
        'Root.xcconfig': '#include "Base.xcconfig"\n'
            'A = root\n'
            'C[config=Release] = rel\n'
            'C = plain\n',
        'Base.xcconfig': 'A = base\nB = base\n',
      });
      final debug = r.resolve(config: 'Debug');
      expect(debug, {'A': 'root', 'B': 'base', 'C': 'plain'});
      final release = r.resolve(config: 'Release');
      expect(release['C'], 'rel');
      expect(r.problems, isEmpty);
    });

    test('the resolver reports a tie between differently conditioned values',
        () {
      XcconfigResolver with_(String extra) => XcconfigResolver(
            root: 'x/Root.xcconfig',
            overrides: {
              'Root.xcconfig':
                  'A[sdk=iphoneos*] = dev\nA[config=Release] = dist\n$extra',
            },
          );
      final tie = with_('');
      tie.resolve(config: 'Release');
      expect(tie.ambiguities, hasLength(1));
      final broken = with_('A[config=Release][sdk=iphoneos*] = dist\n');
      expect(broken.resolve(config: 'Release')['A'], 'dist');
      expect(broken.ambiguities, isEmpty);
      tie.resolve(config: 'Debug');
      expect(tie.ambiguities, isEmpty,
          reason: 'only one of the two conditions holds');
    });

    test(
        'a missing required include is a problem, a missing optional one is not',
        () {
      final r = XcconfigResolver(root: 'x/Root.xcconfig', overrides: {
        'Root.xcconfig':
            '#include? "Nope.xcconfig"\n#include "Gone.xcconfig"\n',
      });
      r.resolve(config: 'Debug');
      expect(r.problems, hasLength(1));
      expect(r.problems.single, contains('Gone.xcconfig'));
    });
  });

  group('xcconfig layering', () {
    const pods = 'Pods/Target Support Files/Pods-Runner/Pods-Runner';

    for (final config in ['Debug', 'Release']) {
      test(
          '$config.xcconfig includes Pods, Generated, Template, Merchant in order',
          () {
        final file = XcconfigFile(
            '$config.xcconfig', _read('ios/Flutter/$config.xcconfig'));
        expect(file.unparsedLines, isEmpty);
        expect(
          file.includes
              .map((i) => '${i.optional ? '#include?' : '#include'} ${i.path}'),
          [
            '#include? $pods.${config.toLowerCase()}.xcconfig',
            '#include Generated.xcconfig',
            '#include Template.xcconfig',
            '#include Merchant.xcconfig',
          ],
        );
        // The setting that follows the includes must not be lost or reordered.
        final lastInclude =
            file.includes.map((i) => i.line).reduce((a, b) => a > b ? a : b);
        final lib = file.assignments
            .singleWhere((a) => a.key == 'BUILD_LIBRARY_FOR_DISTRIBUTION');
        expect(lib.value, 'NO');
        expect(lib.line, greaterThan(lastInclude));
      });
    }

    test(
        'the app target uses Debug.xcconfig for Debug and Release.xcconfig '
        'for Release and Profile', () {
      final pbx = PbxProject(_read(_pbxPath));
      expect(pbx.targetBaseConfigPath('Debug'), 'Flutter/Debug.xcconfig');
      expect(pbx.targetBaseConfigPath('Release'), 'Flutter/Release.xcconfig');
      expect(pbx.targetBaseConfigPath('Profile'), 'Flutter/Release.xcconfig');
    });

    test('Template.xcconfig follows the xcconfig grammar', () {
      expect(
          xcconfigGrammarProblems(
              'Template.xcconfig', _read('ios/Flutter/Template.xcconfig')),
          isEmpty);
    });

    test(
        'Template.xcconfig gives every merchant variable its neutral default, '
        'unconditionally', () {
      final file = XcconfigFile(
          'Template.xcconfig', _read('ios/Flutter/Template.xcconfig'));
      expect(file.unparsedLines, isEmpty);
      expect(file.includes, isEmpty, reason: 'Template.xcconfig is a leaf');
      final merchant = {
        for (final a in file.assignments)
          if (_templateValues.containsKey(a.key)) a.key: a,
      };
      expect(merchant.keys.toSet(), _templateValues.keys.toSet());
      for (final a in merchant.values) {
        expect(a.value, _templateValues[a.key], reason: a.toString());
        // A conditional definition here could not be overridden by an
        // unconditional one in Merchant.xcconfig (the conditional is more
        // specific), so the merchant variables must be unconditional.
        expect(a.conditions, isEmpty, reason: a.toString());
      }
      // Each variable is defined once, so "which line wins" never matters.
      final keys =
          file.assignments.map((a) => '${a.key}${a.conditions}').toList();
      expect(keys.toSet(), hasLength(keys.length));
    });

    test('the template defaults are the template identity and nothing else',
        () {
      final v = _resolverFor('Release').resolve(config: 'Release');
      expect(v['IOS_BUNDLE_ID'], TemplateIdentity.iosBundleId);
      expect(v['APP_DISPLAY_NAME'], TemplateIdentity.appName);
      expect(v['URL_SCHEME'], TemplateIdentity.urlScheme);
      expect(TemplateIdentity.isTemplateValue(v['IOS_BUNDLE_ID']!), isTrue,
          reason: 'the bundle id must stay a value the release gate refuses');
      for (final key in [
        'APPLE_TEAM_ID',
        'PROVISIONING_PROFILE_NAME',
        'GMS_API_KEY',
        'GOOGLE_IOS_CLIENT_ID',
        'GOOGLE_REVERSED_CLIENT_ID',
        'GOOGLE_SERVER_CLIENT_ID',
        'FACEBOOK_APP_ID',
        'FACEBOOK_CLIENT_TOKEN',
        'DEEP_LINK_HOST',
      ]) {
        expect(v[key], '',
            reason: '$key is empty (not configured) in the template');
      }
    });

    test('Merchant.xcconfig holds comments only and is not git-ignored', () {
      final text = _read('ios/Flutter/Merchant.xcconfig');
      final file = XcconfigFile('Merchant.xcconfig', text);
      expect(file.items, isEmpty,
          reason: 'the master template carries no merchant assignment');
      expect(file.unparsedLines, isEmpty);
      expect(xcconfigGrammarProblems('Merchant.xcconfig', text), isEmpty);
      expect(text, startsWith('//'));
      final ignored = _gitCheckIgnore('ios/Flutter/Merchant.xcconfig');
      if (ignored != null) {
        expect(ignored, 1,
            reason: 'an export must keep the file the generator overwrites');
      }
    });

    for (final config in ['Debug', 'Release', 'Profile']) {
      test('a merchant file overrides the template in $config', () {
        // Profile builds through Release.xcconfig; the resolver only sees the
        // base file, so ask for the Profile configuration by name.
        final base = config == 'Debug' ? 'Debug' : 'Release';
        final r = _resolverFor(base,
            overrides: {'Merchant.xcconfig': _acmeMerchantXcconfig});
        final v = r.resolve(config: config);
        expect(r.problems, isEmpty);
        expect(v['IOS_BUNDLE_ID'], 'com.acme.shop');
        expect(v['APP_DISPLAY_NAME'], 'Acme Shop');
        expect(v['URL_SCHEME'], 'acmeshop');
        expect(v['APPLE_TEAM_ID'], 'ABCDE12345');
        expect(v['PROVISIONING_PROFILE_NAME'], 'Acme AppStore');
        expect(v['GMS_API_KEY'], 'acme-maps-key');
        // A variable the merchant does not set keeps the template default.
        expect(v['DEEP_LINK_HOST'], '');
        // A merchant's per-configuration setting applies to that one only.
        expect(v['APS_ENVIRONMENT'],
            config == 'Debug' ? 'development' : 'production');
      });
    }

    test(
        'no setting depends on a tie between differently conditioned '
        'definitions, for any configuration or sdk', () {
      for (final (base, config) in [
        ('Debug', 'Debug'),
        ('Release', 'Release'),
        ('Release', 'Profile'),
      ]) {
        for (final sdk in ['iphoneos', 'iphonesimulator']) {
          for (final merchant in [
            <String, String>{},
            {'Merchant.xcconfig': _acmeMerchantXcconfig}
          ]) {
            final r = _resolverFor(base, overrides: merchant);
            r.resolve(config: config, sdk: sdk);
            expect(r.ambiguities, isEmpty, reason: '$config on $sdk');
          }
        }
      }
    });

    test('without a merchant file the template defaults stand', () {
      final r = _resolverFor('Debug');
      final v = r.resolve(config: 'Debug');
      expect(r.problems, isEmpty);
      for (final e in _templateValues.entries) {
        expect(v[e.key], e.value, reason: e.key);
      }
    });

    test(
        'the precedence check can fail: with the order swapped the template wins',
        () {
      final swapped = _resolverFor('Release', overrides: {
        'Release.xcconfig': '#include "Generated.xcconfig"\n'
            '#include "Merchant.xcconfig"\n'
            '#include "Template.xcconfig"\n',
        'Merchant.xcconfig': _acmeMerchantXcconfig,
      }).resolve(config: 'Release');
      expect(swapped['IOS_BUNDLE_ID'], TemplateIdentity.iosBundleId);
    });
  });

  group('project.pbxproj build settings', () {
    final pbx = PbxProject(_read(_pbxPath));
    const configs = ['Debug', 'Release', 'Profile'];

    PbxDict targetSettings(String c) => pbx.buildSettings(c, target: true);
    PbxDict projectSettings(String c) => pbx.buildSettings(c, target: false);

    for (final c in configs) {
      test(
          '$c: the target carries variables, not identity, signing or '
          'Info.plist literals', () {
        final s = _stringSettings(targetSettings(c));
        expect(s['PRODUCT_BUNDLE_IDENTIFIER'], r'$(IOS_BUNDLE_ID)');
        expect(s['DEVELOPMENT_TEAM'], r'$(APPLE_TEAM_ID)');
        // Signing style and identity come from Template/Merchant.xcconfig: a
        // target-level literal would shadow that layer.
        final names = s.keys.map((k) => splitSettingKey(k).$1).toSet();
        expect(names, isNot(contains('CODE_SIGN_STYLE')));
        expect(names, isNot(contains('CODE_SIGN_IDENTITY')));
        expect(names.where((n) => n.startsWith('INFOPLIST_KEY_')), isEmpty,
            reason: 'Info.plist is a file; these keys only apply to a '
                'generated one and would carry a display name and category');
        expect(s.keys.where((k) => k.startsWith('DEVELOPMENT_TEAM[')), isEmpty);
        expect(s['CODE_SIGN_ENTITLEMENTS'], 'Runner/Runner.entitlements');
        expect(s['INFOPLIST_FILE'], 'Runner/Info.plist');
      });
    }

    test('only manual (Release, Profile) signing names a provisioning profile',
        () {
      for (final c in configs) {
        final s = _stringSettings(targetSettings(c));
        expect(s['PROVISIONING_PROFILE_SPECIFIER'], isNull,
            reason: '$c: no unconditional profile specifier');
        expect(
          s['PROVISIONING_PROFILE_SPECIFIER[sdk=iphoneos*]'],
          c == 'Debug' ? isNull : r'$(PROVISIONING_PROFILE_NAME)',
          reason: '$c: automatic signing (Debug) must not name a profile',
        );
      }
    });

    test('no setting that carries identity holds a literal at any level', () {
      const identityNames = {
        'PRODUCT_BUNDLE_IDENTIFIER',
        'DEVELOPMENT_TEAM',
        'PROVISIONING_PROFILE_SPECIFIER',
        'PROVISIONING_PROFILE',
        'CODE_SIGN_STYLE',
      };
      final literal = RegExp(r'^(|\$\([A-Z_]+\))$');
      for (final c in configs) {
        for (final level in [targetSettings(c), projectSettings(c)]) {
          for (final e in _stringSettings(level).entries) {
            if (!identityNames.contains(splitSettingKey(e.key).$1)) continue;
            expect(e.value, matches(literal), reason: '$c ${e.key}');
          }
        }
        // The one signing literal that remains is Flutter's own project-level
        // boilerplate, not a merchant value.
        final projectIdentity = _stringSettings(projectSettings(c))
            .entries
            .where((e) => splitSettingKey(e.key).$1 == 'CODE_SIGN_IDENTITY');
        expect({
          for (final e in projectIdentity) e.key: e.value
        }, {
          'CODE_SIGN_IDENTITY[sdk=iphoneos*]': 'iPhone Developer',
        });
      }
    });

    test('one deployment target everywhere, equal to the Podfile platform', () {
      final podfile = _read('ios/Podfile');
      final platform = RegExp(r"^platform :ios, '([0-9.]+)'", multiLine: true)
          .firstMatch(podfile)!
          .group(1);
      expect(platform, '15.0');
      for (final c in configs) {
        expect(
            _stringSettings(projectSettings(c))['IPHONEOS_DEPLOYMENT_TARGET'],
            platform,
            reason: '$c project level: Flutter would rewrite 13.0 on the first '
                'build, dirtying the template');
        expect(_stringSettings(targetSettings(c))['IPHONEOS_DEPLOYMENT_TARGET'],
            platform,
            reason: '$c target level');
      }
    });

    test(
        'with only the template layer the effective identity is the '
        'template identity and signing is explicit', () {
      for (final c in configs) {
        final e = _effectiveSettings(c);
        expect(e['PRODUCT_BUNDLE_IDENTIFIER'], TemplateIdentity.iosBundleId,
            reason: c);
        expect(e['DEVELOPMENT_TEAM'], '', reason: c);
        final release = c != 'Debug';
        expect(e['CODE_SIGN_STYLE'], release ? 'Manual' : 'Automatic',
            reason: c);
        expect(e['CODE_SIGN_IDENTITY'],
            release ? 'Apple Distribution' : 'Apple Development',
            reason: '$c on a device: the project-level "iPhone Developer" must '
                'not win');
        expect(e['PROVISIONING_PROFILE_SPECIFIER'] ?? '', '', reason: c);
      }
    });

    test('a merchant layer reaches the target settings in every configuration',
        () {
      for (final c in configs) {
        final e = _effectiveSettings(c,
            overrides: {'Merchant.xcconfig': _acmeMerchantXcconfig});
        expect(e['PRODUCT_BUNDLE_IDENTIFIER'], 'com.acme.shop', reason: c);
        expect(e['DEVELOPMENT_TEAM'], 'ABCDE12345', reason: c);
        expect(e['PROVISIONING_PROFILE_SPECIFIER'],
            c == 'Debug' ? isNull : 'Acme AppStore',
            reason: c);
      }
    });

    test('the simulator never gets a profile specifier', () {
      final e = _effectiveSettings('Release',
          sdk: 'iphonesimulator',
          overrides: {'Merchant.xcconfig': _acmeMerchantXcconfig});
      expect(e['PROVISIONING_PROFILE_SPECIFIER'], isNull);
    });

    test(
        'every variable the project reads is defined by the template layer '
        'or is an Xcode, Flutter or CocoaPods built-in', () {
      final used = buildSettingReferences(pbx.text);
      expect(used.difference(_definedVariables()), isEmpty);
      // ... and the template variables the target consumes are used for real.
      expect(
          used,
          containsAll(
              ['IOS_BUNDLE_ID', 'APPLE_TEAM_ID', 'PROVISIONING_PROFILE_NAME']));
    });

    test(
        'user script sandboxing is explicitly off at project level '
        '(the Flutter, CocoaPods and merchant-config phases read the tree)',
        () {
      for (final c in configs) {
        expect(
            _stringSettings(
                projectSettings(c))['ENABLE_USER_SCRIPT_SANDBOXING'],
            'NO',
            reason: c);
      }
    });
  });

  group('the merchant Firebase client file (GoogleService-Info.plist)', () {
    const phaseId = '9908BF54216228F416179949';
    const phaseName = 'Copy Merchant Firebase Config';
    final pbx = PbxProject(_read(_pbxPath));

    test('the template tracks no GoogleService-Info.plist anywhere under ios/',
        () {
      for (final path in [
        'ios/GoogleService-Info.plist',
        'ios/Runner/GoogleService-Info.plist',
      ]) {
        final tracked = _gitTracks(path);
        if (tracked != null) {
          expect(tracked, isFalse, reason: path);
        } else {
          expect(File(path).existsSync(), isFalse, reason: path);
        }
      }
    });

    test(
        'no project object (file reference, build file, group, resources '
        'phase) mentions a GoogleService-Info.plist', () {
      bool mentions(Object? v) => v is String
          ? v.contains('GoogleService')
          : v is List<Object?>
              ? v.any(mentions)
              : v is PbxDict
                  ? v.entries.any((e) => mentions(e.value))
                  : false;
      final offenders = [
        for (final e in pbx.objects.entries)
          if (e.key != phaseId && mentions(e.value)) e.key,
      ];
      expect(offenders, isEmpty);
      // Not even as a comment: the only line that names the file is the
      // script of the copy phase.
      final lines = pbx.text
          .split('\n')
          .where((l) => l.contains('GoogleService'))
          .toList();
      expect(lines, hasLength(1));
      expect(lines.single.trimLeft(), startsWith('shellScript = '));
    });

    test('the copy phase is in the target once, directly after Resources', () {
      final phases = pbx.appBuildPhaseIds;
      expect(phases.where((id) => id == phaseId), hasLength(1));
      final resources = phases.indexWhere(
          (id) => pbx.object(id)?.string('isa') == 'PBXResourcesBuildPhase');
      expect(resources, greaterThanOrEqualTo(0));
      expect(phases.indexOf(phaseId), resources + 1);
      expect(pbx.text, contains('$phaseId /* $phaseName */,'));
    });

    test('the copy phase is unconditional: no inputs, no outputs, always run',
        () {
      final p = pbx.object(phaseId)!;
      expect(p.string('isa'), 'PBXShellScriptBuildPhase');
      expect(p.string('name'), phaseName);
      expect(p.string('shellPath'), '/bin/sh');
      expect(p.string('alwaysOutOfDate'), '1');
      expect(p.string('buildActionMask'), '2147483647');
      expect(p.string('runOnlyForDeploymentPostprocessing'), '0');
      for (final k in ['files', 'inputPaths', 'outputPaths']) {
        expect(p.list(k), isEmpty, reason: k);
      }
    });

    test('the copy phase script is exactly the reviewed one', () {
      expect(pbx.object(phaseId)!.string('shellScript'), _copyScript);
    });

    group('the copy phase script, run under /bin/sh with Xcode-like variables',
        () {
      late Directory tmp;
      late String script;
      late Map<String, String> env;
      late String project, bundle;

      setUp(() {
        tmp = Directory.systemTemp.createTempSync('ios_copy_phase_');
        project = '${tmp.path}/ios';
        bundle = '${tmp.path}/build/Runner.app';
        Directory('$project/Runner').createSync(recursive: true);
        Directory(bundle).createSync(recursive: true);
        // plutil only exists on macOS; this stand-in fails on a marked file.
        final plutil = File('${tmp.path}/plutil')
          ..writeAsStringSync('#!/bin/sh\n[ "\$1" = "-lint" ] || exit 2\n'
              '! grep -q BROKEN "\$2"\n');
        Process.runSync('chmod', ['+x', plutil.path]);
        final real = pbx.object(phaseId)!.string('shellScript')!;
        expect(real, contains('/usr/bin/plutil -lint'));
        script = real.replaceAll('/usr/bin/plutil', plutil.path);
        File('${tmp.path}/phase.sh').writeAsStringSync(script);
        env = {
          'PATH': '/usr/bin:/bin',
          'SRCROOT': project,
          'TARGET_BUILD_DIR': '${tmp.path}/build',
          'UNLOCALIZED_RESOURCES_FOLDER_PATH': 'Runner.app',
        };
      });

      tearDown(() => tmp.deleteSync(recursive: true));

      ProcessResult run([Map<String, String> extra = const {}]) =>
          Process.runSync('/bin/sh', ['${tmp.path}/phase.sh'],
              environment: {...env, ...extra}, includeParentEnvironment: false);

      File dst() => File('$bundle/GoogleService-Info.plist');

      test('copies the merchant file into the bundle when it exists', () {
        File('$project/Runner/GoogleService-Info.plist')
            .writeAsStringSync('<plist>acme</plist>');
        final r = run();
        expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
        expect(dst().readAsStringSync(), '<plist>acme</plist>');
      });

      test('builds without the file and removes a stale copy from the bundle',
          () {
        dst().writeAsStringSync('stale');
        final r = run();
        expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
        expect(dst().existsSync(), isFalse);
        expect(r.stdout, contains('note: no GoogleService-Info.plist'));
      });

      test('MERCHANT_FIREBASE_PLIST selects another source file', () {
        File('$project/Runner/GoogleService-Info.plist')
            .writeAsStringSync('default');
        final other = File('${tmp.path}/elsewhere.plist')
          ..writeAsStringSync('override');
        final r = run({'MERCHANT_FIREBASE_PLIST': other.path});
        expect(r.exitCode, 0, reason: '${r.stdout}${r.stderr}');
        expect(dst().readAsStringSync(), 'override');
      });

      test('a file that is not a valid plist fails the build and is not copied',
          () {
        File('$project/Runner/GoogleService-Info.plist')
            .writeAsStringSync('BROKEN');
        final r = run();
        expect(r.exitCode, isNot(0));
        expect(dst().existsSync(), isFalse);
      });
    });
  });

  group('Info.plist', () {
    final doc = parsePlistXml(_read('ios/Runner/Info.plist'));
    final info = doc.root;

    test('is a well formed plist with no duplicate key and no dead comments',
        () {
      expect(info.duplicateKeys, isEmpty);
      expect(doc.commentCount, 0,
          reason: 'a commented-out key is dead text a plist writer drops');
    });

    test('has exactly the template key set', () {
      // Google sign-in, Facebook, tracking, associated-domain and App Transport
      // Security exception keys are absent on purpose: an undefined $(VAR)
      // expands to "", never to "absent", so the generator writes those keys
      // only for a merchant that enables the capability.
      expect(info.keys.toList()..sort(), [
        'CADisableMinimumFrameDurationOnPhone',
        'CFBundleDevelopmentRegion',
        'CFBundleDisplayName',
        'CFBundleExecutable',
        'CFBundleIdentifier',
        'CFBundleInfoDictionaryVersion',
        'CFBundleName',
        'CFBundlePackageType',
        'CFBundleShortVersionString',
        'CFBundleSignature',
        'CFBundleURLTypes',
        'CFBundleVersion',
        'FlutterDeepLinkingEnabled',
        'GMSApiKey',
        'LSApplicationQueriesSchemes',
        'LSRequiresIPhoneOS',
        'LSSupportsOpeningDocumentsInPlace',
        'NSCameraUsageDescription',
        'NSLocationAlwaysAndWhenInUseUsageDescription',
        'NSLocationAlwaysUsageDescription',
        'NSLocationWhenInUseUsageDescription',
        'NSPhotoLibraryUsageDescription',
        'UIApplicationSceneManifest',
        'UIApplicationSupportsIndirectInputEvents',
        'UIBackgroundModes',
        'UIFileSharingEnabled',
        'UILaunchStoryboardName',
        'UIMainStoryboardFile',
        'UISupportedInterfaceOrientations',
        'UISupportedInterfaceOrientations~ipad',
        'UIViewControllerBasedStatusBarAppearance',
      ]);
    });

    test('every inherited purpose string is one the generator can replace', () {
      // The five sentences in the template are inherited English text, the
      // same for every merchant. They are allowed to stay only because
      // `ios.usage_descriptions` can overwrite each of them (D-023, D-026): a
      // purpose-string key no slot covers would be merchant-visible text
      // nobody could change.
      final owned =
          iosUsageDescriptionSlots.values.expand((keys) => keys).toSet();
      final carried =
          info.keys.where((k) => k.endsWith('UsageDescription')).toSet();
      expect(carried.difference(owned), isEmpty,
          reason: 'add a slot in tool/merchant_generator/'
              'ios_usage_descriptions.dart for these keys');
      // The tracking purpose string is the one key the generator adds rather
      // than rewrites, so it must NOT be in the template.
      expect(carried, isNot(contains('NSUserTrackingUsageDescription')));
    });

    test('names the app, the bundle and the Maps key by variable', () {
      expect(info['CFBundleDisplayName'], r'$(APP_DISPLAY_NAME)');
      // CFBundleName is what Settings and some system sheets fall back to.
      // It used to be $(PRODUCT_NAME), and the project sets
      // PRODUCT_NAME = "$(TARGET_NAME)" in all three configurations, so every
      // merchant's build carried the template's own Xcode target name,
      // "Runner" (D-023: no template identity inside a merchant's app). The
      // product and executable names stay Runner on purpose — renaming the
      // target is churn no merchant needs — but the metadata a person reads is
      // the merchant's.
      expect(info['CFBundleName'], r'$(APP_DISPLAY_NAME)');
      expect(info['CFBundleIdentifier'], r'$(PRODUCT_BUNDLE_IDENTIFIER)');
      expect(info['GMSApiKey'], r'$(GMS_API_KEY)');
      expect(info['CFBundleShortVersionString'], r'$(MARKETING_VERSION)');
      expect(info['CFBundleVersion'], r'$(CURRENT_PROJECT_VERSION)');
    });

    test('registers the template URL scheme, and only it', () {
      final types = info['CFBundleURLTypes'] as List<Object?>;
      expect(types, hasLength(1));
      final type = types.single as PlistDict;
      expect(type['CFBundleTypeRole'], 'Editor');
      expect(type['CFBundleURLName'], r'$(PRODUCT_BUNDLE_IDENTIFIER)');
      expect(type['CFBundleURLSchemes'], [r'$(URL_SCHEME)']);
      expect(info['LSApplicationQueriesSchemes'], [r'$(URL_SCHEME)']);
    });

    test('keeps App Transport Security on and holds no Facebook or Google key',
        () {
      expect(info.containsKey('NSAppTransportSecurity'), isFalse,
          reason: 'absent means the platform default: ATS enforced');
      for (final key in info.keys) {
        expect(key, isNot(startsWith('Facebook')));
        expect(key, isNot(startsWith('GID')));
        expect(key, isNot(startsWith('FB')));
      }
      // Facebook's query schemes and the fb<id> / reversed-client-id URL
      // schemes are written together with the keys they belong to.
      final text = _read('ios/Runner/Info.plist');
      for (final needle in [
        'fbapi',
        'fbauth2',
        'fb-messenger',
        'googleusercontent'
      ]) {
        expect(text, isNot(contains(needle)), reason: needle);
      }
    });

    test('keeps the behaviour that is not merchant identity', () {
      expect(info['FlutterDeepLinkingEnabled'], isTrue);
      expect(info['CADisableMinimumFrameDurationOnPhone'], isTrue);
      expect(info['UIBackgroundModes'], ['fetch', 'remote-notification']);
      expect(info['UIFileSharingEnabled'], isTrue);
      expect(info['LSSupportsOpeningDocumentsInPlace'], isTrue);
      expect(info['UILaunchStoryboardName'], 'LaunchScreen');
      expect(info['UIMainStoryboardFile'], 'Main');
      expect(
          (info['UIApplicationSceneManifest']
              as PlistDict)['UISceneConfigurations'],
          isA<PlistDict>());
    });

    test('every variable it reads is defined or a built-in', () {
      final used = buildSettingReferences(_read('ios/Runner/Info.plist'));
      expect(used.difference(_definedVariables()), isEmpty);
    });
  });

  group('the launch screen', () {
    test('the storyboard colour is the template launch colour of Android', () {
      final colors = _read('android/app/src/main/res/values/colors.xml');
      final hex = RegExp(r'<color name="launch_background">#[0-9A-Fa-f]{2}'
              r'([0-9A-Fa-f]{6})</color>')
          .firstMatch(colors)!
          .group(1)!
          .toUpperCase();
      final m = RegExp(r'<color key="backgroundColor" red="([0-9.]+)" '
              r'green="([0-9.]+)" blue="([0-9.]+)" alpha="1"')
          .firstMatch(_read('ios/Runner/Base.lproj/LaunchScreen.storyboard'))!;
      final fromStoryboard = [
        for (var i = 1; i <= 3; i++)
          (double.parse(m.group(i)!) * 255)
              .round()
              .toRadixString(16)
              .padLeft(2, '0'),
      ].join().toUpperCase();
      expect(fromStoryboard, hex);
    });
  });

  group('Runner.entitlements', () {
    final doc = parsePlistXml(_read('ios/Runner/Runner.entitlements'));

    test('holds the push entitlement only, set from the build variable', () {
      expect(doc.root.duplicateKeys, isEmpty);
      expect(doc.commentCount, 0);
      expect(doc.root.keys.toList(), ['aps-environment']);
      expect(doc.root['aps-environment'], r'$(APS_ENVIRONMENT)');
    });

    test(
        'claims no associated domain and no Sign in with Apple capability '
        '(the generator adds them when the merchant has them)', () {
      final text = _read('ios/Runner/Runner.entitlements');
      expect(text, isNot(contains('associated-domains')));
      expect(text, isNot(contains('applinks')));
      expect(text, isNot(contains('applesignin')));
    });

    test('every variable it reads is defined or a built-in', () {
      final used =
          buildSettingReferences(_read('ios/Runner/Runner.entitlements'));
      expect(used, {'APS_ENVIRONMENT'});
      expect(used.difference(_definedVariables()), isEmpty);
    });
  });

  group('variables the generator writes for a merchant', () {
    // Declared in Template.xcconfig with a neutral value, but read only by keys
    // the generator adds to Info.plist or Runner.entitlements when the merchant
    // enables the capability. The template files must not read them: an empty
    // GIDClientID or FacebookAppID is worse than none.
    const generatorOnly = {
      'DEEP_LINK_HOST',
      'FACEBOOK_APP_ID',
      'FACEBOOK_CLIENT_TOKEN',
      'GOOGLE_IOS_CLIENT_ID',
      'GOOGLE_REVERSED_CLIENT_ID',
      'GOOGLE_SERVER_CLIENT_ID',
    };

    test(
        'the template files read every other template variable and none of '
        'these', () {
      final read = <String>{
        ...buildSettingReferences(_read('ios/Runner/Info.plist')),
        ...buildSettingReferences(_read('ios/Runner/Runner.entitlements')),
        ...buildSettingReferences(_read(_pbxPath)),
      };
      expect(read.intersection(generatorOnly), isEmpty);
      expect(_templateValues.keys.toSet().difference(read), generatorOnly,
          reason: 'a template variable nobody reads is stale');
    });
  });

  group('no identity-shaped literal is left in the iOS sources', () {
    test('the scan finds each kind of identifier it is meant to find', () {
      for (final sample in [
        'PRODUCT_BUNDLE_IDENTIFIER = com.acme.shop;',
        'applinks:shop.acme.net',
        '<string>12345678-abcdefghijklmnopqrstuvwxyz012345.apps.googleusercontent.com</string>',
        'GMSServices.provideAPIKey("AIza${'Sy'}A0123456789abcdefghijklmnopqrstuv")',
        'DEVELOPMENT_TEAM = ABCDE12345;',
        '<string>1234567890</string>',
      ]) {
        expect(_identityOffenders(sample), isNotEmpty, reason: sample);
      }
      for (final sample in [
        'PRODUCT_BUNDLE_IDENTIFIER = com.example.whitelabel;',
        'com.apple.product-type.application',
        'http://www.apple.com/DTDs/PropertyList-1.0.dtd',
        'buildActionMask = 2147483647;',
        'DEVELOPMENT_TEAM = "\$(APPLE_TEAM_ID)";',
        'path = Runner.app;',
      ]) {
        expect(_identityOffenders(sample), isEmpty, reason: sample);
      }
    });

    test(
        'Info.plist, entitlements, xcconfig, project, Swift, Podfile and '
        'export template carry none', () {
      final offenders = <String>[];
      for (final file in _iosTextSources()) {
        for (final o in _identityOffenders(file.readAsStringSync())) {
          offenders.add('${file.path}: $o');
        }
      }
      expect(offenders, isEmpty);
    });
  });

  group('files the generator writes for a merchant are ignored in the master',
      () {
    const written = [
      'ios/Runner/GoogleService-Info.plist',
      'ios/ExportOptions.plist',
    ];
    // Template files, and Merchant.xcconfig, which the generator overwrites
    // but an export must still carry.
    const committed = [
      'ios/ExportOptions.plist.template',
      'ios/Flutter/Template.xcconfig',
      'ios/Flutter/Merchant.xcconfig',
      'ios/Flutter/Debug.xcconfig',
      'ios/Flutter/Release.xcconfig',
      'ios/Runner/Info.plist',
      'ios/Runner/Runner.entitlements',
      'ios/Runner/AppDelegate.swift',
      'ios/Runner.xcodeproj/project.pbxproj',
    ];

    test('the ios/.gitignore names them and does not name the template files',
        () {
      final rules = _read('ios/.gitignore')
          .split('\n')
          .map((l) => l.trim())
          .where((l) => l.isNotEmpty && !l.startsWith('#'))
          .toSet();
      expect(
          rules,
          containsAll(
              ['Runner/GoogleService-Info.plist', 'ExportOptions.plist']));
      for (final r in rules) {
        expect(
            r,
            anyOf(isNot(contains('xcconfig')),
                equals('Flutter/Generated.xcconfig')),
            reason: 'no rule may hide Template.xcconfig or Merchant.xcconfig');
      }
    });

    test('git agrees (where git can answer)', () {
      for (final path in written) {
        final r = _gitCheckIgnore(path);
        if (r != null) expect(r, 0, reason: '$path must be ignored');
      }
      for (final path in committed) {
        final r = _gitCheckIgnore(path);
        if (r != null) expect(r, 1, reason: '$path must not be ignored');
      }
    });
  });
}

/// The reviewed text of the "Copy Merchant Firebase Config" phase. The
/// template carries no GoogleService-Info.plist and no reference to one (a
/// reference would make a missing file a build error); this phase puts the
/// merchant's file into the bundle when the generator wrote one, and removes
/// any stale copy otherwise. AppDelegate.swift configures Firebase natively
/// only when the file is in the bundle.
const _copyScript = r'''set -eu
src="${MERCHANT_FIREBASE_PLIST:-${SRCROOT}/Runner/GoogleService-Info.plist}"
dst="${TARGET_BUILD_DIR}/${UNLOCALIZED_RESOURCES_FOLDER_PATH}/GoogleService-Info.plist"
if [ -f "${src}" ]; then
  /usr/bin/plutil -lint "${src}" >/dev/null
  cp -f "${src}" "${dst}"
else
  rm -f "${dst}"
  echo "note: no GoogleService-Info.plist, Firebase stays unconfigured in this build"
fi
''';
