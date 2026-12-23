import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';

import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/ios_transform.dart';
import '../../tool/merchant_generator/ios_usage_descriptions.dart';
import '../native/helpers/ios_pbxproj.dart';
import '../native/helpers/ios_plist.dart';
import '../native/helpers/ios_xcconfig.dart';
import 'real_template.dart';
import 'synthetic_merchants.dart';

final _scan = descriptorScanning(['ios/']);

List<GeneratorTransform> get _iosOnly => [...genericTransforms, applyIos];

PlistDict _plist(FileTree t, String path) => parsePlistXml(t.text(path)!).root;

Map<String, String> _resolved(FileTree out, String config) {
  final merchant = out.text('ios/Flutter/Merchant.xcconfig')!;
  return XcconfigResolver(
    // Profile builds use Release.xcconfig.
    root: 'ios/Flutter/${config == 'Debug' ? 'Debug' : 'Release'}.xcconfig',
    virtualFiles: const {
      'Generated.xcconfig': '',
      'Pods/Target Support Files/Pods-Runner/Pods-Runner.release.xcconfig':
          null,
      'Pods/Target Support Files/Pods-Runner/Pods-Runner.debug.xcconfig': null,
    },
    overrides: {'Merchant.xcconfig': merchant},
  ).resolve(config: config);
}

Map<String, Object?> _withFacebook(SyntheticMerchant m) {
  final manifest = m.manifestCopy();
  final signIn =
      (manifest['sign_in'] as Map<String, Object?>?) ?? <String, Object?>{};
  signIn['facebook'] = <String, Object?>{
    'app_id': '123456789012345',
    'client_token': 'fbclienttokenplaceholder',
  };
  manifest['sign_in'] = signIn;
  return manifest;
}

void main() {
  final acme = acmeMerchant();
  final bravo = bravoMerchant();
  final outA = generateReal(acme, transforms: _iosOnly, descriptor: _scan);
  final outB = generateReal(bravo, transforms: _iosOnly, descriptor: _scan);

  test('the generation succeeds for both synthetic merchants', () {
    expect(outA.issues.errors, isEmpty);
    expect(outB.issues.errors, isEmpty);
  });

  group('the launch screen storyboard', () {
    const path = 'ios/Runner/Base.lproj/LaunchScreen.storyboard';
    final colorTag = RegExp(
        r'<color key="backgroundColor" red="([0-9.]+)" green="([0-9.]+)" '
        r'blue="([0-9.]+)" alpha="1" colorSpace="custom" '
        r'customColorSpace="sRGB"/>');

    List<int> background(FileTree t) {
      final m = colorTag.allMatches(t.text(path)!).single;
      return [
        for (var i = 1; i <= 3; i++) (double.parse(m.group(i)!) * 255).round(),
      ];
    }

    test('takes the merchant launch colour (#1455AC)', () {
      expect(background(outA.tree!), [0x14, 0x55, 0xAC]);
    });

    test('differs between two merchants with different colours', () {
      final m = bravo.manifestCopy();
      (m['branding'] as Map)['launch_background'] = '#0A8F3C';
      final r = generateReal(bravo,
          manifest: m, transforms: _iosOnly, descriptor: _scan);
      expect(background(r.tree!), [0x0A, 0x8F, 0x3C]);
      expect(background(r.tree!), isNot(background(outA.tree!)));
    });

    test('keeps the template storyboard when the manifest sets no colour', () {
      final m = acme.manifestCopy();
      final branding = m['branding']! as Map;
      branding.remove('launch_background');
      // And the adaptive slot with it: since Session 11 an adaptive icon
      // without a background colour is refused rather than half-written.
      (branding['assets']! as Map).remove('adaptive_icon_android');
      final r = generateReal(acme,
          manifest: m, transforms: _iosOnly, descriptor: _scan);
      expect(r.tree, isNotNull, reason: r.issues.join('\n'));
      expect(r.tree!.text(path), realTemplate.text(path));
    });

    test('changes nothing else in the storyboard', () {
      String withoutColor(FileTree t) =>
          t.text(path)!.replaceAll(colorTag, '<color/>');
      expect(withoutColor(outA.tree!), withoutColor(realTemplate));
    });

    test('the colour is reported as a merchant-specific change', () {
      expect(outA.changedFiles, contains(path));
    });
  });

  group('Merchant.xcconfig', () {
    test('sets exactly the variables Template.xcconfig declares', () {
      final declared = RegExp(r'^([A-Z][A-Z0-9_]*)\s*=', multiLine: true)
          .allMatches(realTemplate.text('ios/Flutter/Template.xcconfig')!)
          .map((m) => m.group(1)!)
          .where((n) => !n.startsWith('CODE_SIGN_'))
          .toSet();
      final merchant = outA.tree!.text('ios/Flutter/Merchant.xcconfig')!;
      final set = RegExp(r'^([A-Z][A-Z0-9_]*)\s*=', multiLine: true)
          .allMatches(merchant)
          .map((m) => m.group(1)!)
          .toList();
      expect(set.toSet(), declared);
      expect(set.length, set.toSet().length, reason: 'no variable twice');
    });

    test("carries the merchant's identity in Release", () {
      final r = _resolved(outA.tree!, 'Release');
      expect(r['IOS_BUNDLE_ID'], 'com.acme.shop');
      expect(r['URL_SCHEME'], 'acmeshop');
      expect(r['APP_DISPLAY_NAME'], 'Acme Shop');
      expect(r['APS_ENVIRONMENT'], 'production');
      expect(r['APPLE_TEAM_ID'], 'K3M9P2Q7ZX');
      expect(r['PROVISIONING_PROFILE_NAME'], 'Acme Shop App Store');
      expect(r['DEEP_LINK_HOST'], 'shop.acme-store.test');
      expect(r['GMS_API_KEY'], startsWith('AIza'));
    });

    test('nothing of the template identity survives in the resolved values',
        () {
      for (final config in ['Debug', 'Release', 'Profile']) {
        final values = _resolved(outA.tree!, config)
            .entries
            .where((e) => !e.key.startsWith('CODE_SIGN'))
            .map((e) => e.value)
            .join('\n');
        expect(values, isNot(contains('com.example')), reason: config);
        expect(values, isNot(contains('White Label App')), reason: config);
        expect(values, isNot(contains('whitelabelapp')), reason: config);
      }
    });

    test('the display name falls back to the app name, or is its own', () {
      final m = acme.manifestCopy();
      (m['ios'] as Map)['display_name'] = 'Acme';
      final r = generateReal(acme,
          manifest: m, transforms: _iosOnly, descriptor: _scan);
      expect(_resolved(r.tree!, 'Release')['APP_DISPLAY_NAME'], 'Acme');
    });

    test('a value that would break an xcconfig line is refused', () {
      // `$(` is caught when the manifest is parsed; `//` (an xcconfig comment)
      // only where the value is written, so the transform keeps its own check.
      for (final entry in {
        'Shop // Offers': 'xcconfig_value_unsafe',
        r'Shop $(HOME)': 'value_has_variable_reference',
      }.entries) {
        final m = acme.manifestCopy();
        (m['app'] as Map)['name'] = entry.key;
        final r = generateReal(acme,
            manifest: m, transforms: _iosOnly, descriptor: _scan);
        expect(r.tree, isNull, reason: entry.key);
        expect(r.issues.errors.map((i) => i.code), contains(entry.value),
            reason: entry.key);
      }
    });

    test(
        'a variable added to the template but not to the generator is a '
        'template defect, not a silent default', () {
      final t = FileTree.from(realTemplate)
        ..writeText(
            'ios/Flutter/Template.xcconfig',
            '${realTemplate.text('ios/Flutter/Template.xcconfig')}'
                'BRAND_NEW_SETTING =\n');
      final r = generateReal(acme,
          template: t, transforms: _iosOnly, descriptor: _scan);
      expect(r.tree, isNull);
      expect(r.issues.errors.map((i) => i.code),
          contains('template_variable_unhandled'));
    });

    test('a variable the generator sets but the template dropped is refused',
        () {
      final t = FileTree.from(realTemplate)
        ..writeText(
            'ios/Flutter/Template.xcconfig',
            realTemplate
                .text('ios/Flutter/Template.xcconfig')!
                .replaceAll(RegExp(r'^URL_SCHEME =.*\n', multiLine: true), ''));
      final r = generateReal(acme,
          template: t, transforms: _iosOnly, descriptor: _scan);
      expect(r.issues.errors.map((i) => i.code),
          contains('generator_variable_unknown_to_template'));
    });
  });

  group('Info.plist', () {
    test('the vendor app scheme is declared for canLaunchUrl', () {
      final a = _plist(outA.tree!, 'ios/Runner/Info.plist');
      expect(a['LSApplicationQueriesSchemes'] as List,
          containsAll([r'$(URL_SCHEME)', 'acmevendor']));
      final b = _plist(outB.tree!, 'ios/Runner/Info.plist');
      expect(b['LSApplicationQueriesSchemes'] as List, [r'$(URL_SCHEME)']);
    });

    test('stays a valid plist without duplicate keys', () {
      for (final out in [
        outA,
        outB,
        generateReal(acme,
            manifest: _withFacebook(acme),
            transforms: _iosOnly,
            descriptor: _scan)
      ]) {
        final d = _plist(out.tree!, 'ios/Runner/Info.plist');
        expect(d.duplicateKeys, isEmpty);
      }
    });

    test('a merchant without Facebook gets no Facebook key or scheme', () {
      final text = outA.tree!.text('ios/Runner/Info.plist')!;
      expect(text, isNot(contains('Facebook')));
      expect(text, isNot(contains('fbapi')));
      expect(text, isNot(contains(r'fb$(')));
    });

    test('Google sign-in keys appear with the client ids, only when present',
        () {
      final d = _plist(outA.tree!, 'ios/Runner/Info.plist');
      expect(d['GIDClientID'], r'$(GOOGLE_IOS_CLIENT_ID)');
      expect(d['GIDServerClientID'], r'$(GOOGLE_SERVER_CLIENT_ID)');
      final types = d['CFBundleURLTypes'] as List;
      final schemes =
          ((types.single as PlistDict)['CFBundleURLSchemes'] as List);
      expect(schemes, [r'$(URL_SCHEME)', r'$(GOOGLE_REVERSED_CLIENT_ID)']);
    });

    test('without a Google server client id there is no GIDServerClientID', () {
      final m = acme.manifestCopy();
      (m['sign_in'] as Map).remove('google');
      final d = _plist(
          generateReal(acme,
                  manifest: m, transforms: _iosOnly, descriptor: _scan)
              .tree!,
          'ios/Runner/Info.plist');
      expect(d.containsKey('GIDServerClientID'), isFalse);
    });

    test('the reversed client id is derived from the iOS client id', () {
      final r = _resolved(outA.tree!, 'Release');
      expect(
          r['GOOGLE_IOS_CLIENT_ID'], endsWith('.apps.googleusercontent.com'));
      final prefix = r['GOOGLE_IOS_CLIENT_ID']!
          .replaceAll('.apps.googleusercontent.com', '');
      expect(
          r['GOOGLE_REVERSED_CLIENT_ID'], 'com.googleusercontent.apps.$prefix');
    });

    test('Facebook adds its keys, schemes and privacy defaults', () {
      final out = generateReal(acme,
          manifest: _withFacebook(acme),
          transforms: _iosOnly,
          descriptor: _scan);
      expect(out.issues.errors, isEmpty);
      final d = _plist(out.tree!, 'ios/Runner/Info.plist');
      expect(d['FacebookAppID'], r'$(FACEBOOK_APP_ID)');
      expect(d['FacebookClientToken'], r'$(FACEBOOK_CLIENT_TOKEN)');
      expect(d['FacebookDisplayName'], r'$(APP_DISPLAY_NAME)');
      // Login needs the SDK initialised; the privacy switches default to off.
      expect(d['FacebookAutoInitEnabled'], true);
      expect(d['FacebookAutoLogAppEventsEnabled'], false);
      expect(d['FacebookAdvertiserIDCollectionEnabled'], false);
      final schemes = (((d['CFBundleURLTypes'] as List).single
          as PlistDict)['CFBundleURLSchemes']) as List;
      expect(schemes, contains(r'fb$(FACEBOOK_APP_ID)'));
      expect(
          d['LSApplicationQueriesSchemes'] as List,
          containsAll([
            r'$(URL_SCHEME)',
            'fbapi',
            'fb-messenger-share-api',
            'fbauth2',
            'fbshareextension',
          ]));
      final r = _resolved(out.tree!, 'Release');
      expect(r['FACEBOOK_APP_ID'], '123456789012345');
    });

    test('the merchant can switch the Meta SDK flags, iOS follows Android', () {
      final manifest = _withFacebook(acme);
      final fb = (manifest['sign_in'] as Map)['facebook'] as Map;
      fb['auto_init'] = false;
      fb['auto_log_app_events'] = true;
      fb['advertiser_id_collection'] = true;
      final d = _plist(
          generateReal(acme,
                  manifest: manifest, transforms: _iosOnly, descriptor: _scan)
              .tree!,
          'ios/Runner/Info.plist');
      expect(d['FacebookAutoInitEnabled'], false);
      expect(d['FacebookAutoLogAppEventsEnabled'], true);
      expect(d['FacebookAdvertiserIDCollectionEnabled'], true);
    });

    test('a tracking purpose string is written XML-escaped, never invented',
        () {
      expect(
          _plist(outA.tree!, 'ios/Runner/Info.plist')
              .containsKey('NSUserTrackingUsageDescription'),
          isFalse);
      final m = acme.manifestCopy();
      (m['ios'] as Map)['tracking_usage_description'] =
          'Offers <for you> & more';
      final out = generateReal(acme,
          manifest: m, transforms: _iosOnly, descriptor: _scan);
      final text = out.tree!.text('ios/Runner/Info.plist')!;
      expect(text, contains('Offers &lt;for you&gt; &amp; more'));
      expect(
          _plist(out.tree!, 'ios/Runner/Info.plist')[
              'NSUserTrackingUsageDescription'],
          'Offers <for you> & more');
    });

    test('the identity keys still come from variables', () {
      final d = _plist(outA.tree!, 'ios/Runner/Info.plist');
      expect(d['CFBundleDisplayName'], r'$(APP_DISPLAY_NAME)');
      expect(d['GMSApiKey'], r'$(GMS_API_KEY)');
    });
  });

  group('iOS values that differ from Android and optional Firebase ids', () {
    SyntheticMerchant withPlist(String Function(String plist) edit) {
      final bundle = acme.bundleCopy();
      bundle['firebase/GoogleService-Info.plist'] = utf8.encode(
          edit(utf8.decode(bundle['firebase/GoogleService-Info.plist']!)));
      return SyntheticMerchant(
          name: acme.name,
          manifest: acme.manifestCopy(),
          bundle: bundle,
          identifiers: acme.identifiers);
    }

    test('a plist without a client id writes no Google client keys or scheme',
        () {
      final m = withPlist((p) => p
          .replaceAll(
              RegExp(r'\t<key>CLIENT_ID</key>\n\t<string>[^<]*</string>\n'), '')
          .replaceAll(
              RegExp(
                  r'\t<key>REVERSED_CLIENT_ID</key>\n\t<string>[^<]*</string>\n'),
              ''));
      final out = generateReal(m, transforms: _iosOnly, descriptor: _scan);
      expect(out.issues.errors, isEmpty);
      final d = _plist(out.tree!, 'ios/Runner/Info.plist');
      expect(d.containsKey('GIDClientID'), isFalse);
      final schemes = ((d['CFBundleURLTypes'] as List).single
          as PlistDict)['CFBundleURLSchemes'];
      expect(schemes, [r'$(URL_SCHEME)']);
      expect(_resolved(out.tree!, 'Release')['GOOGLE_IOS_CLIENT_ID'], '');
    });

    test('the iOS bundle id is the iOS one, not the Android application id',
        () {
      final manifest = acme.manifestCopy();
      (manifest['ios'] as Map)['bundle_id'] = 'com.acme.shop.ios';
      ((manifest['publishing'] as Map)['ios'] as Map)['bundle_id'] =
          'com.acme.shop.ios';
      final m = SyntheticMerchant(
          name: acme.name,
          manifest: manifest,
          bundle: {
            ...acme.bundleCopy(),
            'firebase/GoogleService-Info.plist': utf8.encode(utf8
                .decode(acme.bundle['firebase/GoogleService-Info.plist']!)
                .replaceAll('<string>com.acme.shop</string>',
                    '<string>com.acme.shop.ios</string>')),
          },
          identifiers: acme.identifiers);
      final out = generateReal(m,
          manifest: manifest, transforms: _iosOnly, descriptor: _scan);
      expect(out.issues.errors, isEmpty);
      final r = _resolved(out.tree!, 'Release');
      expect(r['IOS_BUNDLE_ID'], 'com.acme.shop.ios');
    });

    test('a signing value with surrounding whitespace is refused', () {
      final manifest = acme.manifestCopy();
      ((manifest['publishing'] as Map)['ios']
          as Map)['provisioning_profile_name'] = 'Acme Shop App Store ';
      final out = generateReal(acme,
          manifest: manifest, transforms: _iosOnly, descriptor: _scan);
      expect(out.tree, isNull);
      expect(out.issues.errors.map((i) => i.code),
          contains('xcconfig_value_unsafe'));
    });
  });

  group('ExportOptions.plist', () {
    test('fills the three placeholders from the publishing identity', () {
      final d = _plist(outA.tree!, 'ios/ExportOptions.plist');
      expect(d['method'], 'app-store-connect');
      expect(d['teamID'], 'K3M9P2Q7ZX');
      expect((d['provisioningProfiles'] as PlistDict)['com.acme.shop'],
          'Acme Shop App Store');
      expect(outA.tree!.text('ios/ExportOptions.plist'), isNot(contains('__')));
    });

    test('values never reach the comment, and "--" cannot break the file', () {
      final manifest = acme.manifestCopy();
      ((manifest['publishing'] as Map)['ios']
          as Map)['provisioning_profile_name'] = 'Acme -- Store -- Profile';
      final out = generateReal(acme,
          manifest: manifest, transforms: _iosOnly, descriptor: _scan);
      expect(out.issues.errors, isEmpty, reason: out.issues.join('\n'));
      final text = out.tree!.text('ios/ExportOptions.plist')!;
      final comments =
          RegExp(r'<!--([\s\S]*?)-->').allMatches(text).map((m) => m.group(1)!);
      expect(comments, isNotEmpty);
      for (final c in comments) {
        expect(c, isNot(contains('--')), reason: 'XML forbids -- in comments');
        expect(c, isNot(contains('K3M9P2Q7ZX')));
        expect(c, isNot(contains('Acme')));
        expect(c, isNot(contains('__')));
      }
      final profiles =
          _plist(out.tree!, 'ios/ExportOptions.plist')['provisioningProfiles']
              as PlistDict;
      expect(profiles['com.acme.shop'], 'Acme -- Store -- Profile');
    });

    test('keeps its comment, its manual signing and "export only"', () {
      final d = _plist(outA.tree!, 'ios/ExportOptions.plist');
      expect(d['signingStyle'], 'manual');
      expect(d['destination'], 'export');
      expect(d['signingCertificate'], 'Apple Distribution');
    });

    test('a profile name that would need XML escaping is refused upstream', () {
      // The publishing rules already refuse < > & " because the name is written
      // into a plist; the generator escapes as a second layer.
      final manifest = acme.manifestCopy();
      ((manifest['publishing'] as Map)['ios']
          as Map)['provisioning_profile_name'] = 'Acme & Sons';
      final out = generateReal(acme,
          manifest: manifest, transforms: _iosOnly, descriptor: _scan);
      expect(out.tree, isNull);
      expect(out.issues.errors.map((i) => i.code),
          contains('publishing_ios_profile_name_invalid'));
    });

    test('a missing profile name or team id stops the export', () {
      for (final key in ['provisioning_profile_name', 'team_id']) {
        final manifest = acme.manifestCopy();
        ((manifest['publishing'] as Map)['ios'] as Map).remove(key);
        final out = generateReal(acme,
            manifest: manifest, transforms: _iosOnly, descriptor: _scan);
        expect(out.tree, isNull, reason: key);
        expect(out.issues.errors, isNotEmpty, reason: key);
      }
    });

    test('the other merchant gets its own values', () {
      final d = _plist(outB.tree!, 'ios/ExportOptions.plist');
      expect(d['teamID'], 'W4N8R2T6YD');
      expect(
          (d['provisioningProfiles'] as PlistDict)
              .containsKey('com.bravo.mart'),
          isTrue);
    });

    test('a placeholder the generator does not know is a template defect', () {
      final t = FileTree.from(realTemplate)
        ..writeText(
            'ios/ExportOptions.plist.template',
            realTemplate
                .text('ios/ExportOptions.plist.template')!
                .replaceFirst('<true/>', '<string>__NEW_TOKEN__</string>'));
      final r = generateReal(acme,
          template: t, transforms: _iosOnly, descriptor: _scan);
      expect(r.tree, isNull);
      expect(r.issues.errors.map((i) => i.code),
          contains('export_options_token_unresolved'));
    });

    test('a template without the file is a template defect', () {
      final t = FileTree.from(realTemplate)
        ..delete('ios/ExportOptions.plist.template');
      final r = generateReal(acme,
          template: t, transforms: _iosOnly, descriptor: _scan);
      expect(r.issues.errors.map((i) => i.code),
          contains('template_file_missing'));
    });
  });

  group('Runner.entitlements', () {
    test('Sign in with Apple and the associated domain follow the manifest',
        () {
      final d = _plist(outA.tree!, 'ios/Runner/Runner.entitlements');
      expect(d['aps-environment'], r'$(APS_ENVIRONMENT)');
      expect(d['com.apple.developer.applesignin'], ['Default']);
      expect(d['com.apple.developer.associated-domains'],
          ['applinks:shop.acme-store.test']);
    });

    test(
        'a merchant without Apple sign-in does not get the entitlement; '
        'every deep-link host is associated', () {
      final d = _plist(outB.tree!, 'ios/Runner/Runner.entitlements');
      expect(d.containsKey('com.apple.developer.applesignin'), isFalse);
      expect(d['com.apple.developer.associated-domains'],
          ['applinks:www.bravo-mart.test', 'applinks:m.bravo-mart.test']);
    });

    test('a merchant with neither gets the push entitlement only', () {
      final m = bravo.manifestCopy();
      (m['links'] as Map).remove('deep_link_hosts');
      final d = _plist(
          generateReal(bravo,
                  manifest: m, transforms: _iosOnly, descriptor: _scan)
              .tree!,
          'ios/Runner/Runner.entitlements');
      expect(d.keys.toList(), ['aps-environment']);
    });
  });

  group("the merchant's Firebase file", () {
    test('is written where the build phase copies it from', () {
      expect(
          outA.tree!.text('ios/Runner/GoogleService-Info.plist'),
          acme.bundle['firebase/GoogleService-Info.plist'] == null
              ? isNull
              : equals(String.fromCharCodes(
                  acme.bundle['firebase/GoogleService-Info.plist']!)));
    });

    test('is no longer ignored by git in the export', () {
      expect(realTemplate.text('ios/.gitignore'),
          contains('Runner/GoogleService-Info.plist'));
      expect(outA.tree!.text('ios/.gitignore'),
          isNot(contains('Runner/GoogleService-Info.plist')));
      expect(
          outA.tree!.text('ios/.gitignore'), contains('ExportOptions.plist'));
    });

    test("another merchant's plist never ends up in this one's tree", () {
      expect(outB.tree!.text('ios/Runner/GoogleService-Info.plist'),
          isNot(contains('acme')));
    });
  });

  group('isolation', () {
    test(
        "none of A's identifiers appear in what B's generation wrote, and "
        'vice versa', () {
      final b = merchantSpecificText(outB, prefix: 'ios/');
      for (final id in acme.identifiers) {
        expect(b, isNot(contains(id.toLowerCase())), reason: id);
      }
      final a = merchantSpecificText(outA, prefix: 'ios/');
      for (final id in bravo.identifiers) {
        expect(a, isNot(contains(id.toLowerCase())), reason: id);
      }
    });

    test('the iOS part is deterministic', () {
      final again = generateReal(acme, transforms: _iosOnly, descriptor: _scan);
      for (final p in outA.tree!.paths.where((p) => p.startsWith('ios/'))) {
        expect(again.tree!.bytes(p), outA.tree!.bytes(p), reason: p);
      }
    });

    test('only the declared iOS files differ from the template', () {
      final changed =
          outA.changedFiles.where((p) => p.startsWith('ios/')).toList();
      expect(changed, [
        'ios/.gitignore',
        'ios/ExportOptions.plist',
        'ios/Flutter/Merchant.xcconfig',
        'ios/Runner.xcodeproj/project.pbxproj',
        'ios/Runner/Base.lproj/LaunchScreen.storyboard',
        'ios/Runner/GoogleService-Info.plist',
        'ios/Runner/Info.plist',
        'ios/Runner/Runner.entitlements',
        'ios/Runner/ar.lproj/InfoPlist.strings',
        'ios/Runner/en.lproj/InfoPlist.strings',
      ]);
    });

    test('a merchant that localizes nothing touches no further iOS file', () {
      final changed =
          outB.changedFiles.where((p) => p.startsWith('ios/')).toList();
      expect(changed, [
        'ios/.gitignore',
        'ios/ExportOptions.plist',
        'ios/Flutter/Merchant.xcconfig',
        'ios/Runner/Base.lproj/LaunchScreen.storyboard',
        'ios/Runner/GoogleService-Info.plist',
        'ios/Runner/Info.plist',
        'ios/Runner/Runner.entitlements',
      ]);
    });
  });

  group('permission purpose strings', () {
    const infoPath = 'ios/Runner/Info.plist';
    const pbxPath = 'ios/Runner.xcodeproj/project.pbxproj';

    /// The five purpose-string keys the inherited template carries.
    const templateKeys = [
      'NSCameraUsageDescription',
      'NSLocationAlwaysAndWhenInUseUsageDescription',
      'NSLocationAlwaysUsageDescription',
      'NSLocationWhenInUseUsageDescription',
      'NSPhotoLibraryUsageDescription',
    ];

    GenerationResult generateWith(Object? block,
        {SyntheticMerchant? merchant}) {
      final who = merchant ?? acme;
      final m = who.manifestCopy();
      if (block == null) {
        (m['ios']! as Map).remove('usage_descriptions');
      } else {
        (m['ios']! as Map)['usage_descriptions'] = block;
      }
      return generateReal(who,
          manifest: m, transforms: _iosOnly, descriptor: _scan);
    }

    group('a merchant that configures none', () {
      test('keeps the template purpose strings exactly as they are', () {
        final info = outB.tree!.text(infoPath)!;
        final template = _plist(realTemplate, infoPath);
        for (final key in templateKeys) {
          expect(_plist(outB.tree!, infoPath)[key], template[key], reason: key);
          expect(info, contains('\t<string>${template[key]}</string>'),
              reason: key);
        }
      });

      test('adds no purpose-string key and no CFBundleLocalizations', () {
        final keys = _plist(outB.tree!, infoPath).keys.toSet();
        expect(
            keys.where((k) => k.endsWith('UsageDescription')).toList()..sort(),
            templateKeys);
        expect(keys, isNot(contains('CFBundleLocalizations')));
      });

      test('writes no .lproj file and leaves the Xcode project untouched', () {
        expect(outB.tree!.paths.where((p) => p.contains('.lproj/InfoPlist')),
            isEmpty);
        expect(outB.tree!.bytes(pbxPath), realTemplate.bytes(pbxPath));
      });

      test(
          'and the template keys are the inherited English text, which is '
          'exactly why a merchant must be able to replace them', () {
        // The sentences are not asserted word for word (they are inherited
        // text, not a contract); what matters is that they are the same for
        // every merchant until one configures the slot.
        final a = _plist(generateWith(null).tree!, infoPath);
        final b = _plist(outB.tree!, infoPath);
        for (final key in templateKeys) {
          expect(a[key], b[key], reason: key);
        }
      });
    });

    group('Info.plist', () {
      test('carries the merchant sentence for every configured slot', () {
        final block = <String, Object?>{
          for (final slot in iosUsageDescriptionSlots.keys)
            slot: 'Acme Shop asks for $slot.',
        };
        final d = _plist(generateWith(block).tree!, infoPath);
        for (final e in iosUsageDescriptionSlots.entries) {
          for (final key in e.value) {
            expect(d[key], 'Acme Shop asks for ${e.key}.', reason: key);
          }
        }
        expect(d.duplicateKeys, isEmpty);
      });

      test('writes the modern and the legacy always-location key alike', () {
        final d = _plist(
            generateWith(<String, Object?>{
              'location_always': 'Acme Shop tracks your delivery.',
            }).tree!,
            infoPath);
        expect(d['NSLocationAlwaysAndWhenInUseUsageDescription'],
            'Acme Shop tracks your delivery.');
        expect(d['NSLocationAlwaysUsageDescription'],
            'Acme Shop tracks your delivery.');
        // The when-in-use key is a different slot and keeps the template text.
        expect(
            d['NSLocationWhenInUseUsageDescription'],
            _plist(
                realTemplate, infoPath)['NSLocationWhenInUseUsageDescription']);
      });

      test('adds a key the template does not carry, at the GMSApiKey anchor',
          () {
        final out = generateWith(<String, Object?>{
          'microphone': 'Acme Shop records your voice note.',
        });
        final text = out.tree!.text(infoPath)!;
        expect(
            text,
            contains('\t<key>GMSApiKey</key>\n'
                '\t<string>\$(GMS_API_KEY)</string>\n'
                '\t<key>NSMicrophoneUsageDescription</key>\n'
                '\t<string>Acme Shop records your voice note.</string>\n'));
        expect(_plist(out.tree!, infoPath).duplicateKeys, isEmpty);
      });

      test('stays a valid plist with one string per key', () {
        final block = <String, Object?>{
          for (final slot in iosUsageDescriptionSlots.keys)
            slot: 'Acme Shop asks for $slot.',
        };
        final text = generateWith(block).tree!.text(infoPath)!;
        // parsePlistXml throws on an unbalanced or malformed document.
        final doc = parsePlistXml(text);
        expect(doc.root.duplicateKeys, isEmpty);
        expect(doc.commentCount, 0);
        final keys = RegExp(r'^\t<key>', multiLine: true).allMatches(text);
        final values = RegExp(r'^\t(<string>|<array>|<true/>|<false/>|<dict>)',
                multiLine: true)
            .allMatches(text);
        expect(values.length, keys.length);
      });

      test('escapes XML and keeps the sentence readable back', () {
        final out = generateWith(<String, Object?>{
          'camera': 'Photos of <you> & "your" order',
        });
        final text = out.tree!.text(infoPath)!;
        expect(text,
            contains('Photos of &lt;you&gt; &amp; &quot;your&quot; order'));
        expect(_plist(out.tree!, infoPath)['NSCameraUsageDescription'],
            'Photos of <you> & "your" order');
      });

      test('takes the merchant default language for a localized slot', () {
        final d = _plist(outA.tree!, infoPath);
        expect(d['NSCameraUsageDescription'],
            'يستخدم متجر أكمي الكاميرا لصورة ملفك الشخصي.');
      });

      test('follows the default language when it changes', () {
        final m = acme.manifestCopy();
        ((m['runtime']! as Map)['locales']! as Map)['default'] = 'en';
        final d = _plist(
            generateReal(acme,
                    manifest: m, transforms: _iosOnly, descriptor: _scan)
                .tree!,
            infoPath);
        expect(d['NSCameraUsageDescription'],
            'Acme Shop uses the camera for your profile photo.');
      });

      test('falls back to the alphabetically first locale', () {
        final m = acme.manifestCopy();
        // A default the slot has no sentence for.
        ((m['runtime']! as Map)['locales']! as Map)['default'] = 'ar';
        (m['ios']! as Map)['usage_descriptions'] = <String, Object?>{
          'camera': <String, Object?>{
            'fr': 'Pour votre photo de profil.',
            'de': 'Für Ihr Profilbild.',
          },
        };
        final d = _plist(
            generateReal(acme,
                    manifest: m, transforms: _iosOnly, descriptor: _scan)
                .tree!,
            infoPath);
        expect(d['NSCameraUsageDescription'], 'Für Ihr Profilbild.');
      });

      test('lists the localized locales in CFBundleLocalizations, sorted', () {
        final out = generateWith(<String, Object?>{
          'camera': <String, Object?>{
            'pt-BR': 'Para a sua foto.',
            'en': 'For your photo.',
            'ar': 'لصورتك.',
          },
          'microphone': <String, Object?>{'de': 'Für Ihre Sprachnotiz.'},
          'contacts': 'A plain sentence needs no localization.',
        });
        expect(_plist(out.tree!, infoPath)['CFBundleLocalizations'],
            ['ar', 'de', 'en', 'pt-BR']);
      });
    });

    group('the localized InfoPlist.strings files', () {
      test('hold one line per key, sorted, and nothing else', () {
        expect(
            outA.tree!.text('ios/Runner/ar.lproj/InfoPlist.strings'),
            '/* InfoPlist.strings (ar): generated from\n'
            ' * merchant.manifest.json by the merchant source generator.\n'
            ' * Do not edit by hand: change the merchant settings and\n'
            ' * generate a new export. */\n'
            '"NSCameraUsageDescription" = '
            '"يستخدم متجر أكمي الكاميرا لصورة ملفك الشخصي.";\n');
        expect(
            outA.tree!.text('ios/Runner/en.lproj/InfoPlist.strings'),
            contains('"NSCameraUsageDescription" = '
                '"Acme Shop uses the camera for your profile photo.";\n'));
      });

      test('are UTF-8', () {
        final bytes =
            outA.tree!.bytes('ios/Runner/ar.lproj/InfoPlist.strings')!;
        expect(utf8.decode(bytes), contains('الكاميرا'));
        expect(bytes.any((b) => b > 0x7f), isTrue, reason: 'non-ASCII present');
      });

      test('escape the quote and the backslash, and nothing else', () {
        final out = generateWith(<String, Object?>{
          'camera': <String, Object?>{
            'en': r'Say "cheese" \ smile & <wave>',
          },
        });
        expect(
            out.tree!.text('ios/Runner/en.lproj/InfoPlist.strings'),
            endsWith('"NSCameraUsageDescription" = '
                r'"Say \"cheese\" \\ smile & <wave>";'
                '\n'));
      });

      test('are written for every locale of every localized slot', () {
        final out = generateWith(<String, Object?>{
          'camera': <String, Object?>{
            'ar': 'لصورتك.',
            'en': 'For your photo.',
          },
          'microphone': <String, Object?>{'en': 'For your voice note.'},
          'contacts': 'Plain.',
        });
        final files = out.tree!.paths
            .where((p) => p.contains('.lproj/InfoPlist.strings'))
            .toList();
        expect(files, [
          'ios/Runner/ar.lproj/InfoPlist.strings',
          'ios/Runner/en.lproj/InfoPlist.strings',
        ]);
        final en = out.tree!.text(files[1])!;
        expect(en, contains('"NSCameraUsageDescription" = "For your photo.";'));
        expect(
            en,
            contains(
                '"NSMicrophoneUsageDescription" = "For your voice note.";'));
        // A plain slot is the Info.plist fallback, not a localized entry.
        expect(en, isNot(contains('NSContactsUsageDescription')));
        expect(out.tree!.text(files[0]), isNot(contains('Microphone')));
      });

      test('write both plist keys of the always-location slot', () {
        final out = generateWith(<String, Object?>{
          'location_always': <String, Object?>{'de': 'Für die Lieferung.'},
        });
        final de = out.tree!.text('ios/Runner/de.lproj/InfoPlist.strings')!;
        expect(
            de,
            contains('"NSLocationAlwaysAndWhenInUseUsageDescription" = '
                '"Für die Lieferung.";'));
        expect(
            de,
            contains(
                '"NSLocationAlwaysUsageDescription" = "Für die Lieferung.";'));
      });
    });

    group('the Xcode project registration', () {
      final pbx = PbxProject(outA.tree!.text(pbxPath)!);

      test('leaves the project well formed', () {
        expect(pbx.problems(), isEmpty);
      });

      test('every object id the file mentions is defined', () {
        for (final m in RegExp(r'\b[0-9A-F]{24}\b').allMatches(pbx.text)) {
          expect(pbx.object(m.group(0)!), isNotNull, reason: m.group(0));
        }
      });

      test('every comment is closed, none is nested, and it names its object',
          () {
        expect(pbx.text.split('/*').length, pbx.text.split('*/').length);
        var i = 0;
        while (true) {
          final open = pbx.text.indexOf('/*', i);
          if (open < 0) break;
          final close = pbx.text.indexOf('*/', open + 2);
          expect(close, greaterThan(open), reason: 'unterminated at $open');
          final next = pbx.text.indexOf('/*', open + 2);
          expect(next < 0 || next > close, isTrue, reason: 'nested at $open');
          i = close + 2;
        }
        for (final m
            in RegExp(r'([0-9A-F]{24}) /\* (.*?) \*/').allMatches(pbx.text)) {
          final o = pbx.object(m.group(1)!);
          expect(o, isNotNull, reason: m.group(0));
          final label = o!.string('name') ?? o.string('path');
          if (label != null) {
            expect(m.group(2), label, reason: m.group(0));
          }
        }
      });

      test(
          'one variant group named InfoPlist.strings holds one file per '
          'locale', () {
        final groups = pbx
            .objectsOf('PBXVariantGroup')
            .where((e) => e.value.string('name') == 'InfoPlist.strings')
            .toList();
        expect(groups, hasLength(1));
        final children =
            (groups.single.value.list('children') ?? const []).cast<String>();
        expect(children, hasLength(2));
        final refs = [
          for (final id in children) pbx.object(id)!,
        ];
        expect(refs.map((r) => r.string('name')).toList(), ['ar', 'en']);
        expect(refs.map((r) => r.string('path')).toList(),
            ['ar.lproj/InfoPlist.strings', 'en.lproj/InfoPlist.strings']);
        for (final r in refs) {
          expect(r.string('isa'), 'PBXFileReference');
          expect(r.string('lastKnownFileType'), 'text.plist.strings');
          expect(r.string('fileEncoding'), '4', reason: 'UTF-8');
          expect(r.string('sourceTree'), '<group>');
        }
      });

      test('the variant group is in the Runner target Resources phase', () {
        final groupId = pbx
            .objectsOf('PBXVariantGroup')
            .firstWhere((e) => e.value.string('name') == 'InfoPlist.strings')
            .key;
        final phaseId = pbx.appBuildPhaseIds.singleWhere(
            (id) => pbx.object(id)!.string('isa') == 'PBXResourcesBuildPhase');
        final buildFiles =
            (pbx.object(phaseId)!.list('files') ?? const []).cast<String>();
        final mine = buildFiles
            .where((id) => pbx.object(id)!.string('fileRef') == groupId)
            .toList();
        expect(mine, hasLength(1), reason: 'copied exactly once');
        expect(pbx.object(mine.single)!.string('isa'), 'PBXBuildFile');
        expect(pbx.text,
            contains('${mine.single} /* InfoPlist.strings in Resources */,'));
      });

      test('the variant group is a child of the Runner group', () {
        final groupId = pbx
            .objectsOf('PBXVariantGroup')
            .firstWhere((e) => e.value.string('name') == 'InfoPlist.strings')
            .key;
        final owners = pbx
            .objectsOf('PBXGroup')
            .where(
                (e) => (e.value.list('children') ?? const []).contains(groupId))
            .toList();
        expect(owners, hasLength(1));
        expect(owners.single.value.string('path'), 'Runner');
      });

      test('knownRegions gains the locales and keeps the template ones', () {
        final root = pbx.object(pbx.root.string('rootObject')!)!;
        final regions = (root.list('knownRegions') ?? const []).cast<String>();
        expect(regions, containsAll(['ar', 'en', 'Base']));
        expect(regions.where((r) => r == 'en'), hasLength(1),
            reason: 'a region the template already has is not repeated');
      });

      test('a locale with a region is quoted and reaches knownRegions', () {
        final out = generateWith(<String, Object?>{
          'camera': <String, Object?>{'pt-BR': 'Para a sua foto.'},
        });
        final text = out.tree!.text(pbxPath)!;
        expect(text, contains('path = "pt-BR.lproj/InfoPlist.strings";'));
        expect(text, contains('\t\t\t\t"pt-BR",\n'));
        final project = PbxProject(text);
        expect(project.problems(), isEmpty);
        final root = project.object(project.root.string('rootObject')!)!;
        expect((root.list('knownRegions') ?? const []).cast<String>(),
            contains('pt-BR'));
      });

      test('the object ids are derived from the path, not from the merchant',
          () {
        // Two merchants with the same locales get the same ids: the ids depend
        // on the project file and the paths only.
        final again = generateWith(<String, Object?>{
          'camera': <String, Object?>{
            'ar': 'نص آخر.',
            'en': 'Another sentence.',
          },
        }, merchant: bravo);
        final ids = RegExp(r'^\t\t([0-9A-F]{24}) ', multiLine: true);
        List<String> idsOf(String text) =>
            ids.allMatches(text).map((m) => m.group(1)!).toList();
        expect(idsOf(again.tree!.text(pbxPath)!), idsOf(pbx.text));
        // A different locale set gives different ids, and none of the
        // template's own.
        final other = generateWith(<String, Object?>{
          'camera': <String, Object?>{'de': 'Für Ihr Profilbild.'},
        });
        final templateIds = idsOf(realTemplate.text(pbxPath)!);
        final newIds = idsOf(other.tree!.text(pbxPath)!)
            .toSet()
            .difference(templateIds.toSet());
        expect(newIds, hasLength(3),
            reason: 'file ref, variant group, build file');
        expect(newIds.intersection(templateIds.toSet()), isEmpty);
        expect(newIds.every((id) => RegExp(r'^[0-9A-F]{24}$').hasMatch(id)),
            isTrue);
      });

      test('an id the project already uses is never reused', () {
        const locale = 'de';
        const path = 'ios/Runner/$locale.lproj/InfoPlist.strings';
        final first = sha256OfString(path).substring(0, 24).toUpperCase();
        final second = sha256OfString('$path#1').substring(0, 24).toUpperCase();
        // Planted in the file's leading comment: taken by the file, invisible
        // to the object graph, so the project stays well formed.
        final text = realTemplate.text(pbxPath)!;
        expect(text, contains('// !\$*UTF8*\$!\n'));
        expect(text, isNot(contains(first)));
        final t = FileTree.from(realTemplate)
          ..writeText(
              pbxPath,
              text.replaceFirst('// !\$*UTF8*\$!\n',
                  '// !\$*UTF8*\$!\n// reserved $first\n'));
        final out = generateReal(acme,
            manifest: (acme.manifestCopy()
              ..['ios'] = {
                ...acme.manifestCopy()['ios']! as Map<String, Object?>,
                'usage_descriptions': <String, Object?>{
                  'camera': <String, Object?>{locale: 'Für Ihr Profilbild.'},
                },
              }),
            template: t,
            transforms: _iosOnly,
            descriptor: _scan);
        final project = PbxProject(out.tree!.text(pbxPath)!);
        expect(project.problems(), isEmpty);
        expect(project.object(first), isNull,
            reason: 'the taken id is not an object');
        final ref = project.object(second);
        expect(ref, isNotNull, reason: 'the next derived id is used instead');
        expect(ref!.string('path'), '$locale.lproj/InfoPlist.strings');
      });

      test('nothing is removed and every added line is the registration', () {
        final before = realTemplate.text(pbxPath)!.split('\n');
        final after = pbx.text.split('\n');
        expect(before.where((l) => !after.contains(l)), isEmpty,
            reason: 'the registration only inserts');
        final added = after.where((l) => !before.contains(l)).toList();
        // The strings file itself, the two file references and the group
        // children / knownRegions entries that name a locale.
        final allowed = RegExp(r'InfoPlist\.strings'
            r'|^\t\t\t\t[0-9A-F]{24} /\* (ar|en) \*/,$'
            r'|^\t\t\t\tar,$');
        for (final line in added) {
          expect(allowed.hasMatch(line), isTrue, reason: line);
        }
        expect(added, contains('\t\t\t\tar,'));
        expect(added, hasLength(10));
      });

      test('two runs write the same project file and the same strings files',
          () {
        final again =
            generateReal(acme, transforms: _iosOnly, descriptor: _scan);
        for (final p in [
          pbxPath,
          'ios/Runner/ar.lproj/InfoPlist.strings',
          'ios/Runner/en.lproj/InfoPlist.strings',
          infoPath,
        ]) {
          expect(again.tree!.bytes(p), outA.tree!.bytes(p), reason: p);
        }
      });
    });

    group('template defects of the purpose-string plumbing', () {
      test('Info.plist with the camera key twice is ambiguous, not guessed',
          () {
        const pair = '\t<key>NSCameraUsageDescription</key>\n';
        final text = realTemplate.text(infoPath)!;
        final t = FileTree.from(realTemplate)
          ..writeText(
              infoPath,
              text.replaceFirst(
                  pair,
                  '$pair\t<string>duplicate</string>\n'
                  '$pair'));
        final r = generateReal(acme,
            template: t, transforms: _iosOnly, descriptor: _scan);
        expect(r.tree, isNull);
        expect(r.issues.errors.map((i) => i.code),
            contains('template_anchor_ambiguous'));
      });

      for (final section in [
        'PBXVariantGroup',
        'PBXFileReference',
        'PBXBuildFile'
      ]) {
        test('a project file without its $section section is reported', () {
          final text = realTemplate.text(pbxPath)!;
          final t = FileTree.from(realTemplate)
            ..writeText(pbxPath,
                text.replaceFirst('/* Begin $section section */\n', ''));
          final r = generateReal(acme,
              template: t, transforms: _iosOnly, descriptor: _scan);
          expect(r.tree, isNull);
          expect(r.issues.errors.map((i) => i.code),
              contains('template_anchor_missing'));
        });
      }

      for (final anchor in [
        'knownRegions = (',
        'isa = PBXResourcesBuildPhase;',
        'isa = PBXGroup;\n\t\t\tchildren = (\n'
            '\t\t\t\tB98C27E026CBC6A7005C35DC /* Runner.entitlements */,',
      ]) {
        test('a project file without "${anchor.split('\n').first}" is reported',
            () {
          final text = realTemplate.text(pbxPath)!;
          expect(text, contains(anchor));
          final t = FileTree.from(realTemplate)
            ..writeText(pbxPath, text.replaceFirst(anchor, 'removed = ('));
          final r = generateReal(acme,
              template: t, transforms: _iosOnly, descriptor: _scan);
          expect(r.tree, isNull);
          expect(
              r.issues.errors.map((i) => i.code),
              anyOf(contains('template_anchor_missing'),
                  contains('template_anchor_ambiguous')));
        });
      }
    });
  });

  group('template defects are reported, not skipped', () {
    for (final entry in {
      'ios/Runner/Info.plist': 'GMSApiKey',
      'ios/Runner/Runner.entitlements': 'aps-environment',
      'ios/.gitignore': 'GoogleService-Info',
      'ios/Runner/Base.lproj/LaunchScreen.storyboard': 'backgroundColor',
    }.entries) {
      test('${entry.key} without its anchor', () {
        final t = FileTree.from(realTemplate)
          ..writeText(entry.key,
              realTemplate.text(entry.key)!.replaceAll(entry.value, 'removed'));
        final r = generateReal(acme,
            template: t, transforms: _iosOnly, descriptor: _scan);
        expect(r.tree, isNull);
        expect(r.issues.errors.map((i) => i.code),
            contains('template_anchor_missing'));
      });
    }
  });
}
