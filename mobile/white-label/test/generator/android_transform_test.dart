import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';

import '../../tool/merchant_generator/android_transform.dart';
import '../../tool/merchant_generator/file_tree.dart';
import '../../tool/merchant_generator/generator.dart';
import '../../tool/merchant_generator/manifest.dart';
import 'real_template.dart';
import 'synthetic_merchants.dart';

const _manifest = 'android/app/src/main/AndroidManifest.xml';
const _strings = 'android/app/src/main/res/values/strings.xml';
const _colors = 'android/app/src/main/res/values/colors.xml';

final _scan = descriptorScanning(['android/']);

List<GeneratorTransform> get _androidOnly =>
    [...genericTransforms, applyAndroid];

/// A tag-balance check for the XML files the transform edits (no XML package
/// is a direct dependency): comments are skipped, self-closing and declaration
/// tags are neutral.
bool balanced(String xml) {
  final tag = RegExp(
      r'<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<(/?)([A-Za-z][\w:.-]*)[^>]*?(/?)>');
  final stack = <String>[];
  for (final m in tag.allMatches(xml)) {
    if (m.group(2) == null) continue;
    if (m.group(3) == '/') continue;
    if (m.group(1) == '/') {
      if (stack.isEmpty || stack.removeLast() != m.group(2)) return false;
    } else {
      stack.add(m.group(2)!);
    }
  }
  return stack.isEmpty;
}

Set<String> permissions(String manifest) =>
    RegExp(r'<uses-permission android:name="([^"]+)"')
        .allMatches(manifest)
        .map((m) => m.group(1)!)
        .toSet();

String block(String manifest, String name) {
  final begin = '<!-- >>> merchant:$name -->';
  final end = '<!-- <<< merchant:$name -->';
  final i = manifest.indexOf(begin) + begin.length;
  return manifest.substring(i, manifest.indexOf(end));
}

Map<String, Object?> withFacebook(SyntheticMerchant m,
    {bool? autoInit, bool? autoLog, bool? advertiser}) {
  final manifest = m.manifestCopy();
  final signIn =
      (manifest['sign_in'] as Map<String, Object?>?) ?? <String, Object?>{};
  signIn['facebook'] = {
    'app_id': '123456789012345',
    'client_token': 'fbclienttokenplaceholder',
    if (autoInit != null) 'auto_init': autoInit,
    if (autoLog != null) 'auto_log_app_events': autoLog,
    if (advertiser != null) 'advertiser_id_collection': advertiser,
  };
  manifest['sign_in'] = signIn;
  return manifest;
}

void main() {
  final acme = acmeMerchant();
  final bravo = bravoMerchant();
  final outA = generateReal(acme, transforms: _androidOnly, descriptor: _scan);
  final outB = generateReal(bravo, transforms: _androidOnly, descriptor: _scan);

  test('the generation succeeds for both synthetic merchants', () {
    expect(outA.issues.errors, isEmpty);
    expect(outB.issues.errors, isEmpty);
  });

  group('merchant.properties', () {
    test('holds the six keys, sorted, with the merchant values', () {
      final lines = outA.tree!
          .text('android/merchant.properties')!
          .split('\n')
          .where((l) => l.isNotEmpty && !l.startsWith('#'))
          .toList();
      expect(lines, [
        'applicationId=com.acme.shop',
        'fcmChannelId=acme_shop_default',
        startsWith('mapsApiKey=AIza'),
        'metaAdvertiserId=false',
        'metaAutoInit=false',
        'metaAutoLogEvents=false',
      ]);
    });

    test('is the same key set as the template file', () {
      Set<String> keys(String t) => t
          .split('\n')
          .where((l) => l.contains('=') && !l.startsWith('#'))
          .map((l) => l.split('=').first)
          .toSet();
      expect(keys(outA.tree!.text('android/merchant.properties')!),
          keys(realTemplate.text('android/merchant.properties')!));
    });

    test('carries no template identity', () {
      expect(outA.tree!.text('android/merchant.properties'),
          isNot(contains('whitelabel')));
    });

    test('Facebook sign-in switches the Meta SDK on, with privacy defaults',
        () {
      final out = generateReal(acme,
          manifest: withFacebook(acme),
          transforms: _androidOnly,
          descriptor: _scan);
      final p = out.tree!.text('android/merchant.properties')!;
      expect(p, contains('metaAutoInit=true'));
      expect(p, contains('metaAutoLogEvents=false'));
      expect(p, contains('metaAdvertiserId=false'));
    });

    test('the merchant can opt in to event logging and advertiser id', () {
      final out = generateReal(acme,
          manifest: withFacebook(acme,
              autoInit: false, autoLog: true, advertiser: true),
          transforms: _androidOnly,
          descriptor: _scan);
      final p = out.tree!.text('android/merchant.properties')!;
      expect(p, contains('metaAutoInit=false'));
      expect(p, contains('metaAutoLogEvents=true'));
      expect(p, contains('metaAdvertiserId=true'));
    });

    test('an application id the Gradle block would reject is refused here', () {
      for (final bad in ['com.Acme.Shop', 'Com.acme.shop', 'acme']) {
        final m = acme.manifestCopy();
        (m['android'] as Map)['application_id'] = bad;
        final out = generateReal(acme,
            manifest: m, transforms: _androidOnly, descriptor: _scan);
        expect(out.tree, isNull, reason: bad);
      }
    });
  });

  group('string and colour resources', () {
    test('the app name and the Facebook placeholders', () {
      final s = outA.tree!.text(_strings)!;
      expect(s, contains('<string name="app_name">Acme Shop</string>'));
      expect(s, contains('<string name="facebook_app_id">0</string>'));
      expect(
          s, contains('<string name="fb_login_protocol_scheme">fb0</string>'));
      expect(balanced(s), isTrue);
    });

    test('Facebook ids replace the placeholders', () {
      final s = generateReal(acme,
              manifest: withFacebook(acme),
              transforms: _androidOnly,
              descriptor: _scan)
          .tree!
          .text(_strings)!;
      expect(s,
          contains('<string name="facebook_app_id">123456789012345</string>'));
      expect(
          s,
          contains(
              '<string name="facebook_client_token">fbclienttokenplaceholder</string>'));
      expect(
          s,
          contains(
              '<string name="fb_login_protocol_scheme">fb123456789012345</string>'));
    });

    test('characters that are special in Android resources are escaped', () {
      final cases = {
        "Ahmad's": r"Ahmad\'s",
        'A & B': 'A &amp; B',
        'A <b> C': 'A &lt;b&gt; C',
        '@home': r'\@home',
        '?help': r'\?help',
        'Say "hi"': r'Say \"hi\"',
        r'back\slash': r'back\\slash',
      };
      for (final e in cases.entries) {
        final m = acme.manifestCopy();
        (m['app'] as Map)['name'] = e.key;
        final out = generateReal(acme,
            manifest: m, transforms: _androidOnly, descriptor: _scan);
        expect(out.issues.errors, isEmpty, reason: e.key);
        final s = out.tree!.text(_strings)!;
        expect(s, contains('<string name="app_name">${e.value}</string>'),
            reason: e.key);
        expect(balanced(s), isTrue, reason: e.key);
      }
    });

    test('Arabic names stay readable', () {
      final m = acme.manifestCopy();
      (m['app'] as Map)['name'] = 'متجر أكمي';
      final s = generateReal(acme,
              manifest: m, transforms: _androidOnly, descriptor: _scan)
          .tree!
          .text(_strings)!;
      expect(s, contains('>متجر أكمي<'));
    });

    test('colours become opaque ARGB', () {
      final c = outA.tree!.text(_colors)!;
      expect(c, contains('<color name="launch_background">#FF1455AC</color>'));
      expect(c, contains('<color name="notification_color">#FFFF8800</color>'));
    });

    test('colours the manifest does not set keep the neutral template value',
        () {
      final m = acme.manifestCopy();
      final branding = m['branding']! as Map;
      branding.remove('launch_background');
      // The adaptive slot goes with the colour: since Session 11 an adaptive
      // icon without a background is refused rather than half-written, so a
      // merchant that sets no colour sets no adaptive icon either.
      (branding['assets']! as Map).remove('adaptive_icon_android');
      (m['notifications'] as Map).remove('accent_color');
      final c = generateReal(acme,
              manifest: m, transforms: _androidOnly, descriptor: _scan)
          .tree!
          .text(_colors)!;
      expect(c, realTemplate.text(_colors));
    });
  });

  group('app visibility (<queries>)', () {
    test('the vendor app package and scheme are declared for canLaunchUrl', () {
      final q = block(outA.tree!.text(_manifest)!, 'queries');
      expect(q, contains('<package android:name="com.acme.vendor"/>'));
      expect(q, contains('<data android:scheme="acmevendor"/>'));
      expect(q, contains('android.intent.action.VIEW'));
    });

    test('a mixed-case vendor package is declared with its exact case', () {
      final manifest = acme.manifestCopy();
      ((manifest['integrations'] as Map)['vendor_portal']
          as Map)['android_package'] = 'com.Acme.Vendor';
      final out = generateReal(acme,
          manifest: manifest, transforms: _androidOnly, descriptor: _scan);
      expect(out.issues.errors, isEmpty);
      expect(block(out.tree!.text(_manifest)!, 'queries'),
          contains('<package android:name="com.Acme.Vendor"/>'));
    });

    test('a merchant without a vendor app declares nothing extra', () {
      final q = block(outB.tree!.text(_manifest)!, 'queries');
      expect(q.trim(), isEmpty);
    });

    test('the static visibility entries of the template stay', () {
      final m = outB.tree!.text(_manifest)!;
      expect(m, contains('android:scheme="tel"'));
      expect(m, contains('com.facebook.katana.provider.PlatformProvider'));
    });
  });

  group('manifest marker pairs', () {
    test('stay balanced, each pair exactly once, the XML well-formed', () {
      final m = outA.tree!.text(_manifest)!;
      expect(balanced(m), isTrue);
      for (final n in ['permissions', 'deeplinks', 'url-scheme', 'queries']) {
        expect('>>> merchant:$n'.allMatches(m).length, 1, reason: n);
        expect('<<< merchant:$n'.allMatches(m).length, 1, reason: n);
      }
    });

    test('everything outside the four pairs is the template, byte for byte',
        () {
      String outside(String manifest) {
        var t = manifest;
        for (final n in ['permissions', 'deeplinks', 'url-scheme', 'queries']) {
          final b = '<!-- >>> merchant:$n -->';
          final e = '<!-- <<< merchant:$n -->';
          t = t.substring(0, t.indexOf(b) + b.length) +
              t.substring(t.indexOf(e));
        }
        return t;
      }

      // Merchant A supplies adaptive icon layers, so its manifest is the
      // template's outside the pairs, byte for byte.
      expect(outside(outA.tree!.text(_manifest)!),
          outside(realTemplate.text(_manifest)!));

      // Merchant B supplies none, and that has exactly ONE further consequence
      // in the manifest: `android:roundIcon` must go with the adaptive icon,
      // because `@mipmap/ic_launcher_round` exists only as the adaptive XML and
      // aapt2 refuses a build that names a resource the export does not carry
      // (D-035's correction). Asserting it as the *only* difference is the
      // point: anything else edited outside the pairs still fails here.
      final roundIcon =
          RegExp(r'\n\s*android:roundIcon="@mipmap/ic_launcher_round"');
      expect(outside(realTemplate.text(_manifest)!), matches(roundIcon),
          reason: 'the template is expected to declare the round icon');
      expect(outside(outB.tree!.text(_manifest)!),
          outside(realTemplate.text(_manifest)!).replaceFirst(roundIcon, ''));
    });

    test('the default permission set equals what the template ships', () {
      expect(permissions(block(outA.tree!.text(_manifest)!, 'permissions')),
          permissions(block(realTemplate.text(_manifest)!, 'permissions')));
    });

    test('a permission group list narrows the block to those groups', () {
      // Bravo asks for notifications and location only.
      final p = permissions(block(outB.tree!.text(_manifest)!, 'permissions'));
      expect(p, {
        'android.permission.POST_NOTIFICATIONS',
        'android.permission.VIBRATE',
        'android.permission.ACCESS_COARSE_LOCATION',
        'android.permission.ACCESS_FINE_LOCATION',
      });
    });

    test('the retired group is in neither the table nor the defaults (D-044)',
        () {
      // Two layers stop it, and each needs its own assertion: the manifest
      // reader drops a retired group before the transform sees it, and the
      // transform has no permissions for it even if one arrives. Removing
      // either alone leaves the behaviour test below passing.
      expect(androidPermissionGroups.keys, isNot(contains('exact_alarms')));
      expect(androidDefaultPermissionGroups, isNot(contains('exact_alarms')));
      expect(androidPermissionGroups['notifications'],
          isNot(contains('android.permission.RECEIVE_BOOT_COMPLETED')),
          reason: 'nothing schedules a local notification since D-044');
    });

    test('a retired permission group grants nothing and is reported (D-044)',
        () {
      // Play restricts USE_EXACT_ALARM to alarm- and calendar-class apps, so
      // the group must not come back through a merchant's manifest — and a
      // manifest written while the group existed must still generate.
      expect(retiredPermissionGroups.keys, contains('exact_alarms'));
      final edited = acme.manifestCopy();
      (edited['android']! as Map)['permission_groups'] = [
        'notifications',
        'exact_alarms',
      ];
      final out = generateReal(acme,
          manifest: edited, transforms: _androidOnly, descriptor: _scan);
      expect(out.tree, isNotNull, reason: out.issues.join('\n'));
      final p = permissions(block(out.tree!.text(_manifest)!, 'permissions'));
      expect(p, {
        'android.permission.POST_NOTIFICATIONS',
        'android.permission.VIBRATE',
      });
      expect(
          out.issues
              .where((i) => i.code == 'permission_group_retired')
              .map((i) => i.severity),
          [ConfigSeverity.warning]);
      expect(out.issues.errors, isEmpty);
    });

    test('permissions outside the block are the fixed base ones', () {
      final m = outB.tree!.text(_manifest)!;
      final inside = permissions(block(m, 'permissions'));
      final all = permissions(m);
      expect(all.difference(inside), {
        'android.permission.INTERNET',
        'android.permission.WAKE_LOCK',
        'android.permission.ACCESS_WIFI_STATE',
        'android.permission.ACCESS_NETWORK_STATE',
        'android.permission.REQUEST_INSTALL_PACKAGES',
      });
    });

    test('bluetooth permissions are limited to Android 11 and older', () {
      final m = acme.manifestCopy();
      (m['android'] as Map)['permission_groups'] = ['bluetooth', 'media_audio'];
      final text = generateReal(acme,
              manifest: m, transforms: _androidOnly, descriptor: _scan)
          .tree!
          .text(_manifest)!;
      final b = block(text, 'permissions');
      expect(b,
          contains('android.permission.BLUETOOTH" android:maxSdkVersion="30"'));
      expect(
          b,
          contains(
              'android.permission.BLUETOOTH_ADMIN" android:maxSdkVersion="30"'));
      expect(b, contains('android.permission.READ_MEDIA_AUDIO"/>'));
      expect(b, isNot(contains('LOCATION')));
    });

    test('an empty permission group list removes the whole block content', () {
      final m = acme.manifestCopy();
      (m['android'] as Map)['permission_groups'] = <String>[];
      final text = generateReal(acme,
              manifest: m, transforms: _androidOnly, descriptor: _scan)
          .tree!
          .text(_manifest)!;
      expect(permissions(block(text, 'permissions')), isEmpty);
      expect(balanced(text), isTrue);
    });

    test('deep links: one verified HTTPS filter per host, with its paths', () {
      final b = block(outA.tree!.text(_manifest)!, 'deeplinks');
      expect(
          '<intent-filter android:autoVerify="true">'.allMatches(b).length, 1);
      expect(
          b,
          contains(
              'android:scheme="https" android:host="shop.acme-store.test"'));
      expect(b, contains('android:pathPrefix="/product/"'));
      expect(b, contains('android:pathPrefix="/track-order"'));
      expect(b, isNot(contains('http"')));
      final two = block(outB.tree!.text(_manifest)!, 'deeplinks');
      expect('<intent-filter android:autoVerify="true">'.allMatches(two).length,
          2);
      expect(two, contains('android:host="www.bravo-mart.test"'));
      expect(two, contains('android:host="m.bravo-mart.test"'));
      expect(two, isNot(contains('pathPrefix')));
    });

    test('a path prefix with a Gradle placeholder never reaches the manifest',
        () {
      // ${applicationId} would be substituted by the manifest merger, an
      // unknown ${name} would fail the merchant's build.
      for (final bad in [r'/${applicationId}', r'/${nope}', r'/$(NAME)']) {
        final m = acme.manifestCopy();
        (m['links'] as Map)['path_prefixes'] = ['/product/', bad];
        final out = generateReal(acme,
            manifest: m, transforms: _androidOnly, descriptor: _scan);
        expect(out.issues.errors.map((i) => i.code),
            contains('value_has_variable_reference'),
            reason: bad);
        expect(out.tree, isNull, reason: bad);
      }
    });

    test('no deep-link host means an empty block', () {
      final m = bravo.manifestCopy();
      (m['links'] as Map).remove('deep_link_hosts');
      final text = generateReal(bravo,
              manifest: m, transforms: _androidOnly, descriptor: _scan)
          .tree!
          .text(_manifest)!;
      expect(block(text, 'deeplinks').trim(), isEmpty);
    });

    test('the custom URL scheme is the merchant one', () {
      final b = block(outA.tree!.text(_manifest)!, 'url-scheme');
      expect(b, contains('<data android:scheme="acmeshop"/>'));
      expect(outA.tree!.text(_manifest), isNot(contains('whitelabelapp')));
    });

    test('inserted lines keep the indentation of the marker', () {
      final lines = outA.tree!.text(_manifest)!.split('\n');
      final i = lines.indexWhere((l) => l.contains('>>> merchant:permissions'));
      final indent =
          lines[i].substring(0, lines[i].length - lines[i].trimLeft().length);
      expect(lines[i + 1], startsWith(indent));
      expect(lines[i + 1].trimLeft(), isNot(startsWith(' ')));
    });

    test('a template without its markers is a template defect', () {
      final t = FileTree.from(realTemplate)
        ..writeText(
            _manifest,
            realTemplate
                .text(_manifest)!
                .replaceAll('merchant:deeplinks', 'gone'));
      final r = generateReal(acme,
          template: t, transforms: _androidOnly, descriptor: _scan);
      expect(r.tree, isNull);
      expect(r.issues.errors.map((i) => i.code),
          contains('template_marker_invalid'));
    });

    test('a marker pair twice is ambiguous', () {
      final text = realTemplate.text(_manifest)!;
      final t = FileTree.from(realTemplate)
        ..writeText(_manifest,
            '$text<!-- >>> merchant:deeplinks -->\n<!-- <<< merchant:deeplinks -->\n');
      final r = generateReal(acme,
          template: t, transforms: _androidOnly, descriptor: _scan);
      expect(r.issues.errors.map((i) => i.code),
          contains('template_marker_invalid'));
    });

    test('an end marker before the begin marker is refused', () {
      final text = realTemplate
          .text(_manifest)!
          .replaceAll('>>> merchant:deeplinks', 'TMP')
          .replaceAll('<<< merchant:deeplinks', '>>> merchant:deeplinks')
          .replaceAll('TMP', '<<< merchant:deeplinks');
      final t = FileTree.from(realTemplate)..writeText(_manifest, text);
      final r = generateReal(acme,
          template: t, transforms: _androidOnly, descriptor: _scan);
      expect(r.issues.errors.map((i) => i.code),
          contains('template_marker_invalid'));
    });
  });

  group("the merchant's Firebase file", () {
    test('is ignored in the master template and not in the export', () {
      expect(realTemplate.text('android/.gitignore'),
          contains('app/google-services.json'));
      expect(outA.tree!.text('android/.gitignore'),
          isNot(contains('google-services.json')));
      expect(outA.tree!.text('android/.gitignore'), contains('key.properties'));
    });

    test('a template without the ignore rule is a template defect', () {
      final t = FileTree.from(realTemplate)
        ..writeText(
            'android/.gitignore',
            realTemplate
                .text('android/.gitignore')!
                .replaceAll('app/google-services.json\n', ''));
      final r = generateReal(acme,
          template: t, transforms: _androidOnly, descriptor: _scan);
      expect(r.issues.errors.map((i) => i.code),
          contains('template_anchor_missing'));
    });

    test('is written to the app module', () {
      expect(outA.tree!.text('android/app/google-services.json'),
          contains('"project_id": "acme-shop-1a2b3"'));
      expect(outB.tree!.text('android/app/google-services.json'),
          isNot(contains('acme')));
    });
  });

  group('isolation and determinism', () {
    test(
        "none of A's identifiers appear in what B's generation wrote, and "
        'vice versa', () {
      final b = merchantSpecificText(outB, prefix: 'android/');
      for (final id in acme.identifiers) {
        expect(b, isNot(contains(id.toLowerCase())), reason: id);
      }
      final a = merchantSpecificText(outA, prefix: 'android/');
      for (final id in bravo.identifiers) {
        expect(a, isNot(contains(id.toLowerCase())), reason: id);
      }
    });

    test('the Android part is deterministic', () {
      final again =
          generateReal(acme, transforms: _androidOnly, descriptor: _scan);
      for (final p in outA.tree!.paths.where((p) => p.startsWith('android/'))) {
        expect(again.tree!.bytes(p), outA.tree!.bytes(p), reason: p);
      }
    });

    test('only the declared Android files differ from the template', () {
      expect(
          outA.changedFiles.where((p) => p.startsWith('android/')).toList(), [
        'android/.gitignore',
        'android/app/google-services.json',
        'android/app/src/main/AndroidManifest.xml',
        'android/app/src/main/res/values/colors.xml',
        'android/app/src/main/res/values/strings.xml',
        'android/merchant.properties',
      ]);
    });

    test('the signing guard and the merchant-config block are untouched', () {
      final g = realTemplate.text('android/app/build.gradle.kts')!;
      expect(outA.tree!.text('android/app/build.gradle.kts'), g);
      expect(outA.tree!.text('android/key.properties.example'),
          realTemplate.text('android/key.properties.example'));
    });
  });
}
