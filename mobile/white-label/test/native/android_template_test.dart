import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

/// Text-level contract tests for the Android part of the master template
/// (docs/architecture/TEMPLATE-CONTRACT.md, section 4; owner directive D-023).
///
/// Nothing here builds an APK: there is no Android SDK in CI for this suite, so
/// every check reads the committed native files. They prove the template is
/// shaped the way the generator expects (markers, placeholders, names, no
/// merchant identity); they do not prove that Gradle, the manifest merger or a
/// device accept the result. The pure-Gradle part of the properties loader runs
/// against a toy project in tool/test_merchant_properties_block.sh.
void main() {
  group('merchant-config block (properties loader)', () {
    late final String gradle;
    late final String block;
    setUpAll(() {
      gradle = _read('android/app/build.gradle.kts');
      block =
          _between(gradle, '// >>> merchant-config', '// <<< merchant-config');
    });

    test('its markers occur exactly once each, open before close', () {
      expect('// >>> merchant-config'.allMatches(gradle), hasLength(1));
      expect('// <<< merchant-config'.allMatches(gradle), hasLength(1));
      expect(gradle.indexOf('// >>> merchant-config'),
          lessThan(gradle.indexOf('// <<< merchant-config')));
    });

    test('it sits outside the byte-stable release-signing-guard block', () {
      expect('// >>> release-signing-guard'.allMatches(gradle), hasLength(1));
      expect('// <<< release-signing-guard'.allMatches(gradle), hasLength(1));
      final guardOpen = gradle.indexOf('// >>> release-signing-guard');
      final guardClose = gradle.indexOf('// <<< release-signing-guard');
      final open = gradle.indexOf('// >>> merchant-config');
      final close = gradle.indexOf('// <<< merchant-config');
      expect(open > guardClose || close < guardOpen, isTrue,
          reason: 'the two blocks must not overlap');
    });

    test('the block is free of Android and Flutter types (toy-project safe)',
        () {
      final code = _stripComments(block);
      for (final forbidden in [
        'android {',
        'defaultConfig',
        'flutter.',
        'BaseExtension',
        'com.android.',
      ]) {
        expect(code, isNot(contains(forbidden)), reason: forbidden);
      }
    });

    test('the template defaults are the contract constants', () {
      expect(_gradleDefaults(block), _templateDefaults);
    });

    test('the application id is validated with the contract expression', () {
      expect(block,
          contains(r'Regex("""^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$""")'));
      expect(block, contains('throw GradleException('));
    });

    test('the id and placeholders reach defaultConfig, not a literal', () {
      final code = _stripComments(gradle);
      expect(RegExp(r'applicationId\s*=\s*"').hasMatch(code), isFalse,
          reason: 'no applicationId string literal anywhere');
      expect('applicationId = merchantApplicationId'.allMatches(code),
          hasLength(1));
      expect(
          'manifestPlaceholders.putAll(merchantManifestPlaceholders)'
              .allMatches(code),
          hasLength(1));
      // The placeholders the block prepares are exactly the contract's
      // properties, minus the application id.
      expect(_placeholderKeys(block),
          _templateDefaults.keys.toSet()..remove('applicationId'));
    });
  });

  group('CI wiring', () {
    test('the workflow runs the merchant-config shell test as its own step',
        () {
      final workflow = _read('.github/workflows/flutter-ci.yml');
      expect(workflow, contains('- name: Merchant-config block scenarios'));
      expect(
          workflow, contains('run: ./tool/test_merchant_properties_block.sh'));
      // The signing-guard step it sits next to is still there, untouched.
      expect(workflow, contains('run: ./tool/test_release_signing_guard.sh'));
    });

    test('the script is executable in the index (CI runs it directly)', () {
      final r = Process.runSync(
          'git', ['ls-files', '-s', 'tool/test_merchant_properties_block.sh']);
      if (r.exitCode != 0) return; // not a git checkout: nothing to ask
      expect((r.stdout as String).startsWith('100755'), isTrue);
    });
  });

  group('android/merchant.properties', () {
    late final List<int> raw;
    late final String text;
    late final Map<String, String> entries;
    setUpAll(() {
      raw = File('android/merchant.properties').readAsBytesSync();
      text = utf8.decode(raw);
      entries = {
        for (final l in text.split('\n'))
          if (l.trim().isNotEmpty && !l.trimLeft().startsWith('#'))
            l.substring(0, l.indexOf('=')): l.substring(l.indexOf('=') + 1),
      };
    });

    test('is UTF-8 without a BOM, LF line endings, one trailing newline', () {
      expect(raw.take(3).toList(), isNot([0xEF, 0xBB, 0xBF]));
      expect(text.contains('\r'), isFalse);
      expect(text.endsWith('\n') && !text.endsWith('\n\n'), isTrue);
    });

    test('has exactly the contract keys, sorted', () {
      expect(entries.keys.toList(), _templateDefaults.keys.toList()..sort());
      expect(entries.keys.toList(), [...entries.keys]..sort());
    });

    test('carries the template values (and the Gradle defaults agree)', () {
      expect(entries, _templateDefaults);
    });

    test('is tracked, not ignored: the template builds without a generator',
        () {
      for (final ignore in ['.gitignore', 'android/.gitignore']) {
        final lines = _read(ignore).split('\n').map((l) => l.trim());
        expect(lines.where((l) => l.contains('merchant.properties')), isEmpty,
            reason: ignore);
      }
    });
  });

  group('google-services is conditional', () {
    test('the template ships no google-services.json anywhere under android/',
        () {
      final found = Directory('android')
          .listSync(recursive: true, followLinks: false)
          .whereType<File>()
          .where((f) => _name(f.path) == 'google-services.json')
          .map((f) => f.path)
          .toList();
      expect(found, isEmpty);
    });

    test('settings.gradle.kts still declares the plugin, not applied', () {
      expect(
        _read('android/settings.gradle.kts'),
        matches(RegExp(
            r'id\("com\.google\.gms\.google-services"\) version "[0-9.]+" apply false')),
      );
    });

    test('the app module applies it only if the file exists', () {
      final gradle = _stripComments(_read('android/app/build.gradle.kts'));
      // Not in the unconditional plugins block ...
      final plugins = RegExp(r'plugins\s*\{([^}]*)\}').firstMatch(gradle)!;
      expect(plugins.group(1), isNot(contains('google-services')));
      // ... but applied, by id, behind an existence check on the module file.
      expect(
        gradle,
        matches(
            RegExp(r'if \(file\("google-services\.json"\)\.exists\(\)\) \{\s*'
                r'apply\(plugin = "com\.google\.gms\.google-services"\)\s*\}')),
      );
      expect('com.google.gms.google-services'.allMatches(gradle), hasLength(1));
    });
  });

  group('namespace and MainActivity', () {
    const namespace = TemplateIdentity.androidNamespace;
    const activity =
        'android/app/src/main/kotlin/app/whitelabel/core/MainActivity.kt';

    test('the namespace is the fixed constant, declared once', () {
      final code = _stripComments(_read('android/app/build.gradle.kts'));
      expect(RegExp(r'\bnamespace\s*=').allMatches(code), hasLength(1));
      expect(code, contains('namespace = "$namespace"'));
    });

    test('MainActivity.kt: package == namespace == its directory', () {
      final file = File(activity);
      expect(file.existsSync(), isTrue, reason: activity);
      final pkg = RegExp(r'^package\s+([\w.]+)\s*$', multiLine: true)
          .firstMatch(file.readAsStringSync());
      expect(pkg, isNotNull);
      expect(pkg!.group(1), namespace);
      expect(
          file.parent.path
              .replaceFirst('android/app/src/main/kotlin/', '')
              .replaceAll('/', '.'),
          namespace);
    });

    test('it is the only hand-written Kotlin or Java source of the app', () {
      final sources = Directory('android/app/src')
          .listSync(recursive: true, followLinks: false)
          .whereType<File>()
          .map((f) => f.path)
          .where((p) => p.endsWith('.kt') || p.endsWith('.java'))
          // Written by the Flutter tool and git-ignored, not part of the template.
          .where((p) => !p.endsWith('GeneratedPluginRegistrant.java'))
          .toList();
      expect(sources, [activity]);
    });

    test('the manifest names the activity relative to the namespace', () {
      final manifest = _stripXmlComments(_read(_manifest));
      expect(manifest, contains('android:name=".MainActivity"'));
      expect(RegExp(r'<manifest[^>]*\spackage=').hasMatch(manifest), isFalse,
          reason: 'the namespace lives in Gradle only');
    });
  });

  group('AndroidManifest.xml', () {
    late final String raw;
    late final String manifest; // comments removed
    setUpAll(() {
      raw = _read(_manifest);
      manifest = _stripXmlComments(raw);
    });

    test('the label is a string resource, never a literal', () {
      expect(manifest, contains('android:label="@string/app_name"'));
      final labels = RegExp(r'android:label="([^"]*)"')
          .allMatches(manifest)
          .map((m) => m.group(1))
          .toList();
      expect(labels, everyElement(startsWith('@string/')));
    });

    test(
        'every placeholder in the manifest is defined (loader, AGP or Flutter)',
        () {
      final loader = _templateDefaults.keys.toSet()..remove('applicationId');
      const builtIn = {'applicationId', 'applicationName'};
      final used = RegExp(r'\$\{([A-Za-z0-9_.]+)\}')
          .allMatches(manifest)
          .map((m) => m.group(1)!)
          .toSet();
      expect(used.difference({...loader, ...builtIn}), isEmpty,
          reason: 'a placeholder nothing defines fails the manifest merge');
      // ... and the loader supplies nothing the manifest ignores.
      expect(loader.difference(used), isEmpty);
    });

    test('the contract bindings of the placeholders', () {
      void bound(String name, String value) => expect(
          RegExp('android:name="${RegExp.escape(name)}"\\s+android:value="'
                  '${RegExp.escape(value)}"')
              .hasMatch(manifest),
          isTrue,
          reason: '$name -> $value');
      bound('com.google.android.geo.API_KEY', r'${mapsApiKey}');
      bound('com.facebook.sdk.AutoInitEnabled', r'${metaAutoInit}');
      bound(
          'com.facebook.sdk.AutoLogAppEventsEnabled', r'${metaAutoLogEvents}');
      bound('com.facebook.sdk.AdvertiserIDCollectionEnabled',
          r'${metaAdvertiserId}');
      bound('com.google.firebase.messaging.default_notification_channel_id',
          r'${fcmChannelId}');
      expect(manifest, contains(r'android:authorities="${applicationId}.'));
      // FCM defaults that are resources, not placeholders.
      expect(
          manifest,
          contains('com.google.firebase.messaging.default_notification_icon"\n'
              '            android:resource="@drawable/notification_icon"'));
      expect(
          manifest,
          contains('com.google.firebase.messaging.default_notification_color"\n'
              '            android:resource="@color/notification_color"'));
    });

    test('no literal key, id or host where a placeholder belongs', () {
      expect(manifest, isNot(contains('YOUR_')));
      for (final name in [
        'com.google.android.geo.API_KEY',
        'com.facebook.sdk.ApplicationId',
        'com.facebook.sdk.ClientToken',
      ]) {
        final value = RegExp('android:name="${RegExp.escape(name)}"\\s+'
                r'android:value="([^"]*)"')
            .firstMatch(manifest)!
            .group(1)!;
        expect(value, matches(RegExp(r'^(\$\{\w+\}|@string/\w+)$')),
            reason: name);
      }
    });

    test('meta-data names are unique (no duplicate declaration to merge)', () {
      final names = RegExp(r'<meta-data\s+android:name="([^"]+)"')
          .allMatches(manifest)
          .map((m) => m.group(1)!)
          .toList();
      expect(names, isNotEmpty);
      expect(names.toSet().length, names.length,
          reason:
              'duplicates: ${names.where((n) => names.where((x) => x == n).length > 1).toSet()}');
    });

    test('no http scheme, no cleartext, anywhere in the manifest', () {
      expect(manifest, isNot(contains('android:scheme="http"')));
      expect(manifest, contains('android:usesCleartextTraffic="false"'));
      expect(manifest, isNot(contains('usesCleartextTraffic="true"')));
      expect(
          manifest,
          contains(
              'android:networkSecurityConfig="@xml/network_security_config"'));
    });

    test('dead permissions of the former app stay removed', () {
      for (final dead in [
        'BLUETOOTH',
        'BLUETOOTH_ADMIN',
        'READ_MEDIA_AUDIO',
      ]) {
        expect(manifest, isNot(contains('android.permission.$dead"')),
            reason: dead);
      }
      // A plugin-contributed permission the app must never request is stripped.
      expect(
          manifest,
          contains('android.permission.REQUEST_INSTALL_PACKAGES" '
              'tools:node="remove"'));
    });

    test('the old per-merchant extras are not in the template', () {
      expect(manifest, isNot(contains('android:pathPattern')));
      expect(manifest, isNot(contains('android:pathPrefix')));
      expect(manifest, isNot(contains('android:host=')));
      expect(manifest, isNot(contains('autoVerify')));
    });

    group('marker pairs', () {
      const names = ['permissions', 'deeplinks', 'url-scheme', 'queries'];

      test('each pair occurs exactly once and is balanced', () {
        for (final n in names) {
          final open = '<!-- >>> merchant:$n -->';
          final close = '<!-- <<< merchant:$n -->';
          expect(open.allMatches(raw), hasLength(1), reason: open);
          expect(close.allMatches(raw), hasLength(1), reason: close);
          expect(raw.indexOf(open), lessThan(raw.indexOf(close)), reason: n);
          // The marker text must not appear anywhere else (e.g. in a comment).
          expect('merchant:$n'.allMatches(raw), hasLength(2), reason: n);
        }
        expect(RegExp(r'merchant:[a-z-]+').allMatches(raw).length, 8);
      });

      test('the pairs do not overlap or nest', () {
        final spans = [
          for (final n in names)
            (
              raw.indexOf('<!-- >>> merchant:$n -->'),
              raw.indexOf('<!-- <<< merchant:$n -->')
            ),
        ]..sort((a, b) => a.$1.compareTo(b.$1));
        for (var i = 1; i < spans.length; i++) {
          expect(spans[i].$1, greaterThan(spans[i - 1].$2));
        }
      });

      test('permissions: directly under <manifest>, uses-permission only', () {
        final body = _between(raw, '<!-- >>> merchant:permissions -->',
            '<!-- <<< merchant:permissions -->');
        expect(raw.indexOf('<!-- <<< merchant:permissions -->'),
            lessThan(raw.indexOf('<application')));
        final elements = RegExp(r'<([A-Za-z-]+)')
            .allMatches(_stripXmlComments(body))
            .map((m) => m.group(1))
            .toSet();
        expect(elements, {'uses-permission'});
        // The four permissions every build needs sit outside the pair.
        for (final base in [
          'INTERNET',
          'WAKE_LOCK',
          'ACCESS_WIFI_STATE',
          'ACCESS_NETWORK_STATE',
        ]) {
          expect(body, isNot(contains('android.permission.$base"')));
          expect(raw, contains('android.permission.$base"'));
        }
      });

      test('deeplinks: inside MainActivity, empty in the template', () {
        final body = _between(raw, '<!-- >>> merchant:deeplinks -->',
            '<!-- <<< merchant:deeplinks -->');
        expect(body.trim(), isEmpty,
            reason: 'no filter and no host until a merchant has a domain');
        expect(_insideMainActivity(raw, '<!-- >>> merchant:deeplinks -->'),
            isTrue);
      });

      test('url-scheme: one VIEW/BROWSABLE filter for the template scheme', () {
        final body = _between(raw, '<!-- >>> merchant:url-scheme -->',
            '<!-- <<< merchant:url-scheme -->');
        expect('<intent-filter>'.allMatches(body), hasLength(1));
        expect('</intent-filter>'.allMatches(body), hasLength(1));
        expect(body, contains('android.intent.action.VIEW'));
        expect(body, contains('android.intent.category.DEFAULT'));
        expect(body, contains('android.intent.category.BROWSABLE'));
        expect(
            RegExp(r'android:scheme="([^"]*)"')
                .allMatches(body)
                .map((m) => m.group(1))
                .toList(),
            [_templateUrlScheme]);
        expect(body, isNot(contains('android:host')));
        expect(_insideMainActivity(raw, '<!-- >>> merchant:url-scheme -->'),
            isTrue);
      });
    });
  });

  group('resources', () {
    late final Map<String, Set<String>> defined; // type -> names
    setUpAll(() => defined = _definedResources());

    test('every @type/name the manifest and resources use is defined', () {
      final missing = <String>[];
      for (final f in _resourceXmlFiles()) {
        final text = _stripXmlComments(f.readAsStringSync());
        for (final m in RegExp(
                r'(?<![\w:])@(string|color|drawable|mipmap|style|xml|raw)/(\w+)')
            .allMatches(text)) {
          final type = m.group(1)!;
          final name = m.group(2)!;
          if (type == 'xml' && _pluginProvidedXml.contains(name)) continue;
          if (!(defined[type] ?? const {}).contains(name)) {
            missing.add('${f.path}: @$type/$name');
          }
        }
      }
      expect(missing, isEmpty);
    });

    test('resource names other code relies on keep existing', () {
      // The manifest and the FCM defaults look these up by name; the art
      // behind them is owned by the assets package. `launcher_icon` is the
      // exception: nothing resolves it since D-044 (see
      // tool/generate_template_assets.py), and the generator still writes a
      // merchant's icon there, so the name has to keep existing.
      for (final entry in {
        'mipmap': ['ic_launcher', 'launcher_icon'],
        'drawable': [
          'notification_icon',
          'launch_background',
          'launch_logo',
          'launch_icon'
        ],
        'color': ['launch_background', 'notification_color'],
        'raw': ['notification'],
      }.entries) {
        for (final name in entry.value) {
          expect(defined[entry.key], contains(name),
              reason: '@${entry.key}/$name');
        }
      }
    });

    group('strings.xml (generator-owned, neutral)', () {
      late final Map<String, String> strings;
      setUpAll(() => strings = _valueResources('string', 'values/strings.xml'));

      test('declares exactly the names the manifest and plugins read', () {
        expect(strings.keys.toSet(), {
          'app_name',
          'facebook_app_id',
          'facebook_client_token',
          'fb_login_protocol_scheme',
        });
      });

      test('the app name is the template name', () {
        expect(strings['app_name'], _templateAppName);
      });

      test('the Facebook values are inert placeholders, consistent', () {
        expect(strings['facebook_app_id'], '0');
        expect(strings['facebook_client_token'], '0');
        expect(strings['fb_login_protocol_scheme'],
            'fb${strings['facebook_app_id']}');
      });
    });

    test('colors.xml: the three generator-owned colours, opaque ARGB', () {
      final colors = _valueResources('color', 'values/colors.xml');
      // ic_launcher_background is the adaptive icon's background layer, which
      // the generator rewrites from the merchant's branding (P3-6).
      expect(colors.keys.toSet(), {
        'launch_background',
        'ic_launcher_background',
        'notification_color',
      });
      for (final e in colors.entries) {
        expect(e.value, matches(RegExp(r'^#FF[0-9A-F]{6}$')), reason: e.key);
      }
    });

    test('the launch themes use the colour resource, not a literal colour', () {
      for (final f in _resourceXmlFiles()) {
        if (!f.path.contains('/values')) continue;
        if (f.path.endsWith('/colors.xml')) continue;
        expect(
            RegExp(r'>\s*#[0-9A-Fa-f]{3,8}\s*<')
                .hasMatch(_stripXmlComments(f.readAsStringSync())),
            isFalse,
            reason: f.path);
      }
    });
  });

  group('network security', () {
    String config(String set) =>
        _read('android/app/src/$set/res/xml/network_security_config.xml');

    test('main: cleartext is off for every domain and the app agrees', () {
      final xml = _stripXmlComments(config('main'));
      final values = RegExp(r'cleartextTrafficPermitted="([^"]*)"')
          .allMatches(xml)
          .map((m) => m.group(1))
          .toList();
      expect(values, ['false']);
      expect(xml, isNot(contains('<domain-config')));
      expect(xml, isNot(contains('debug-overrides')));
      expect(xml, contains('<certificates src="system" />'));
      expect(xml, isNot(contains('src="user"')));
    });

    test('debug: only loopback names may use cleartext', () {
      final xml = _stripXmlComments(config('debug'));
      expect(
          RegExp(r'<base-config cleartextTrafficPermitted="false">')
              .hasMatch(xml),
          isTrue);
      final domains = RegExp(
              r'<domain-config cleartextTrafficPermitted="true">'
              r'(.*?)</domain-config>',
              dotAll: true)
          .allMatches(xml)
          .expand((m) => RegExp(r'>([^<]+)</domain>').allMatches(m.group(1)!))
          .map((m) => m.group(1))
          .toSet();
      expect(domains, {'localhost', '127.0.0.1', '10.0.2.2'});
      expect('cleartextTrafficPermitted="true"'.allMatches(xml), hasLength(1));
    });

    test('no other source set carries its own network security config', () {
      final found = Directory('android/app/src')
          .listSync(recursive: true, followLinks: false)
          .whereType<File>()
          .where((f) => _name(f.path) == 'network_security_config.xml')
          .map((f) => f.path)
          .toList()
        ..sort();
      expect(found, [
        'android/app/src/debug/res/xml/network_security_config.xml',
        'android/app/src/main/res/xml/network_security_config.xml',
      ]);
    });
  });

  group('no former-merchant identity in the Android files', () {
    test('hashed denylist scan of every tracked Android text file', () {
      final denylist = _denylist();
      final hits = <String>[];
      for (final path in _androidTextFiles()) {
        // File and directory names are identity too (a Kotlin package path).
        for (final h in denylist.scanText(path.replaceAll('/', '\n'))) {
          if (h.isHard) hits.add('$path (name): ${h.id}');
        }
        for (final h in denylist.scanBytes(File(path).readAsBytesSync())) {
          if (h.isHard) hits.add('$path:${h.line}: ${h.id}');
        }
      }
      // Only ids and locations are reported, never the matched value.
      expect(hits, isEmpty);
    });

    test('the scan sees the files (guards against an empty file list)', () {
      final files = _androidTextFiles();
      for (final must in [
        'android/app/build.gradle.kts',
        'android/app/src/main/AndroidManifest.xml',
        'android/app/src/main/res/values/strings.xml',
        'android/merchant.properties',
        'android/app/src/main/kotlin/app/whitelabel/core/MainActivity.kt',
      ]) {
        expect(files, contains(must));
      }
    });
  });
}

/// The template values of android/merchant.properties (contract section 2),
/// taken from the Dart template identity so the two can never drift apart.
const _templateDefaults = <String, String>{
  'applicationId': TemplateIdentity.androidApplicationId,
  'fcmChannelId': TemplateIdentity.notificationChannelId,
  'mapsApiKey': '',
  'metaAdvertiserId': 'false',
  'metaAutoInit': 'false',
  'metaAutoLogEvents': 'false',
};

/// Text between two marker lines, markers excluded.
String _between(String text, String open, String close) {
  final a = text.indexOf(open);
  final b = text.indexOf(close);
  expect(a, isNonNegative, reason: open);
  expect(b, greaterThan(a), reason: close);
  return text.substring(a + open.length, b);
}

/// `"key" to "value"` pairs of `merchantTemplateDefaults = mapOf(...)`.
Map<String, String> _gradleDefaults(String block) {
  final body = RegExp(r'val merchantTemplateDefaults = mapOf\(([^)]*)\)')
      .firstMatch(block)!
      .group(1)!;
  return {
    for (final m in RegExp(r'"([A-Za-z]+)" to "([^"]*)"').allMatches(body))
      m.group(1)!: m.group(2)!,
  };
}

/// Keys of `merchantManifestPlaceholders = mapOf(...)`.
Set<String> _placeholderKeys(String block) {
  final body = RegExp(
          r'val merchantManifestPlaceholders[^=]*= mapOf\(\n(.*?)\n\)',
          dotAll: true)
      .firstMatch(block)!
      .group(1)!;
  return RegExp(r'"([A-Za-z]+)" to merchantValue')
      .allMatches(body)
      .map((m) => m.group(1)!)
      .toSet();
}

String _read(String path) => File(path).readAsStringSync();

String _name(String path) => path.split(Platform.pathSeparator).last;

/// Removes `//` line comments from Gradle/Kotlin text (none of the Gradle
/// snippets under test holds a string literal containing `//`).
String _stripComments(String source) => source
    .split('\n')
    .map((l) => l.replaceFirst(RegExp(r'\s*//.*$'), ''))
    .join('\n');

const _manifest = 'android/app/src/main/AndroidManifest.xml';

String _stripXmlComments(String xml) =>
    xml.replaceAll(RegExp(r'<!--.*?-->', dotAll: true), '');

const _templateUrlScheme = TemplateIdentity.urlScheme;

/// True when [marker] lies inside the `.MainActivity` element.
bool _insideMainActivity(String manifest, String marker) {
  final start = manifest.indexOf('android:name=".MainActivity"');
  final end = manifest.indexOf('</activity>', start);
  final at = manifest.indexOf(marker);
  return start >= 0 && end > start && at > start && at < end;
}

const _templateAppName = TemplateIdentity.appName;

/// Resources a plugin merges into the app; the manifest may point at them.
/// (flutter_downloader ships `xml/provider_paths.xml` for its file provider.)
const _pluginProvidedXml = {'provider_paths'};

/// XML files whose `@type/name` references must resolve: the manifests and
/// every XML under the main resource directory.
List<File> _resourceXmlFiles() {
  final out = <File>[
    File(_manifest),
    File('android/app/src/debug/AndroidManifest.xml'),
    File('android/app/src/profile/AndroidManifest.xml'),
  ];
  for (final e in Directory('android/app/src/main/res')
      .listSync(recursive: true, followLinks: false)) {
    if (e is File && e.path.endsWith('.xml')) out.add(e);
  }
  return out..sort((a, b) => a.path.compareTo(b.path));
}

/// Resource type -> names defined by the main source set: `values*` entries
/// by tag, every other directory by file stem (`drawable-xhdpi/a.png` is
/// `drawable/a`; `mipmap-anydpi-v26/ic_launcher.xml` is `mipmap/ic_launcher`).
Map<String, Set<String>> _definedResources() {
  final defined = <String, Set<String>>{};
  for (final dir in Directory('android/app/src/main/res').listSync()) {
    if (dir is! Directory) continue;
    final folder = _name(dir.path);
    final type = folder.split('-').first;
    for (final f in dir.listSync().whereType<File>()) {
      if (type == 'values') {
        final xml = _stripXmlComments(f.readAsStringSync());
        for (final m in RegExp(
                r'<(string|color|style|drawable|dimen|bool|integer)\s+name="(\w+)"')
            .allMatches(xml)) {
          defined.putIfAbsent(m.group(1)!, () => {}).add(m.group(2)!);
        }
      } else {
        final base = _name(f.path);
        final dot = base.indexOf('.');
        defined
            .putIfAbsent(type, () => {})
            .add(dot < 0 ? base : base.substring(0, dot));
      }
    }
  }
  return defined;
}

/// `<type name="x">value</type>` entries of one values file.
Map<String, String> _valueResources(String type, String relative) {
  final xml = _stripXmlComments(_read('android/app/src/main/res/$relative'));
  return {
    for (final m in RegExp('<$type\\s+name="(\\w+)"[^>]*>([^<]*)</$type>')
        .allMatches(xml))
      m.group(1)!: m.group(2)!,
  };
}

/// The Android text files that carry (or could carry) identity: tracked files
/// under android/ plus the scripts and tests that belong to this package.
List<String> _androidTextFiles() {
  const textExt = {
    '.kts',
    '.kt',
    '.java',
    '.xml',
    '.properties',
    '.gradle',
    '.json',
    '.pro',
    '.example',
    '.gitignore',
    '.sh',
    '.dart',
  };
  List<String> listed;
  try {
    final r = Process.runSync(
        'git', ['ls-files', '-co', '--exclude-standard', '-z', 'android']);
    if (r.exitCode != 0) throw const ProcessException('git', []);
    listed = (r.stdout as String)
        .split('\u0000')
        .where((p) => p.isNotEmpty)
        .toList();
  } on ProcessException {
    listed = Directory('android')
        .listSync(recursive: true, followLinks: false)
        .whereType<File>()
        .map((f) => f.path)
        .where((p) => !p.contains('/build/') && !p.contains('/.gradle/'))
        .toList();
  }
  return [
    ...listed,
    'tool/test_merchant_properties_block.sh',
    'test/native/android_template_test.dart',
  ]
      .where((p) => File(p).existsSync())
      .where((p) => textExt.any(p.endsWith))
      .toSet()
      .toList()
    ..sort();
}

LegacyIdentityDenylist _denylist() => LegacyIdentityDenylist.fromJson(
    jsonDecode(_read('tool/merchant_generator/legacy_identity_denylist.json')));
