import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import 'package:syriapharmacy/core/config/config_issue.dart';

import '../../tool/merchant_generator/build_plan.dart';
import '../../tool/merchant_generator/ios_usage_descriptions.dart';
import '../../tool/merchant_generator/manifest.dart';
import 'synthetic_merchants.dart';

/// A small validator for the subset of JSON Schema the manifest schema uses
/// (no network, no package): type, const, enum, pattern, min/max length,
/// minimum, maximum, maxItems, uniqueItems, items, properties, required,
/// min/maxProperties, propertyNames, additionalProperties (false or a schema),
/// anyOf, $ref into #/$defs. Returns the JSON paths that violate the schema.
List<String> violations(Map<String, Object?> root, Object? value,
    [Map<String, Object?>? schema, String path = r'$']) {
  final s = schema ?? root;
  final out = <String>[];
  if (s.containsKey(r'$ref')) {
    final ref = (s[r'$ref'] as String).replaceFirst('#/', '').split('/');
    Object? target = root;
    for (final part in ref) {
      target = (target as Map)[part];
    }
    return violations(root, value, target as Map<String, Object?>, path);
  }
  final anyOf = s['anyOf'];
  if (anyOf is List) {
    final branches = anyOf.cast<Map<String, Object?>>();
    if (!branches.any((b) => violations(root, value, b, path).isEmpty)) {
      out.add(path);
    }
  }
  if (s.containsKey('const') && value != s['const']) out.add(path);
  if (s.containsKey('enum') && !(s['enum'] as List).contains(value)) {
    out.add(path);
  }
  final type = s['type'];
  bool typeOk(String t) => switch (t) {
        'string' => value is String,
        'integer' => value is int,
        'boolean' => value is bool,
        'object' => value is Map,
        'array' => value is List,
        _ => throw StateError('unsupported type $t'),
      };
  if (type != null && !typeOk(type as String)) {
    return [...out, path];
  }
  if (value is String) {
    if (s['pattern'] != null &&
        !RegExp(s['pattern'] as String).hasMatch(value)) {
      out.add(path);
    }
    if (s['minLength'] != null && value.length < (s['minLength'] as int)) {
      out.add(path);
    }
    if (s['maxLength'] != null && value.length > (s['maxLength'] as int)) {
      out.add(path);
    }
  }
  if (value is int && s['minimum'] != null && value < (s['minimum'] as int)) {
    out.add(path);
  }
  if (value is int && s['maximum'] != null && value > (s['maximum'] as int)) {
    out.add(path);
  }
  if (value is List) {
    if (s['maxItems'] != null && value.length > (s['maxItems'] as int)) {
      out.add(path);
    }
    if (s['uniqueItems'] == true && value.toSet().length != value.length) {
      out.add(path);
    }
    final items = s['items'];
    if (items is Map<String, Object?>) {
      for (var i = 0; i < value.length; i++) {
        out.addAll(violations(root, value[i], items, '$path[$i]'));
      }
    }
  }
  if (value is Map) {
    final props = (s['properties'] as Map<String, Object?>?) ?? const {};
    for (final r in (s['required'] as List?) ?? const []) {
      if (!value.containsKey(r)) out.add('$path.$r');
    }
    if (s['minProperties'] != null &&
        value.length < (s['minProperties'] as int)) {
      out.add(path);
    }
    if (s['maxProperties'] != null &&
        value.length > (s['maxProperties'] as int)) {
      out.add(path);
    }
    final names = s['propertyNames'];
    final extra = s['additionalProperties'];
    value.forEach((k, v) {
      if (names is Map<String, Object?>) {
        out.addAll(violations(root, k, names, '$path.$k'));
      }
      final child = props[k];
      if (child is Map<String, Object?>) {
        out.addAll(violations(root, v, child, '$path.$k'));
      } else if (extra == false) {
        out.add('$path.$k');
      } else if (extra is Map<String, Object?>) {
        out.addAll(violations(root, v, extra, '$path.$k'));
      }
    });
  }
  return out;
}

/// Every schema property path (`a.b.c`) that is declared with `properties`.
Set<String> propertyPaths(Map<String, Object?> root,
    [Map<String, Object?>? schema, String prefix = '']) {
  final s = schema ?? root;
  if (s.containsKey(r'$ref')) {
    final ref = (s[r'$ref'] as String).replaceFirst('#/', '').split('/');
    Object? target = root;
    for (final part in ref) {
      target = (target as Map)[part];
    }
    return propertyPaths(root, target as Map<String, Object?>, prefix);
  }
  final out = <String>{};
  final props = s['properties'];
  if (props is Map<String, Object?>) {
    props.forEach((k, v) {
      final path = prefix.isEmpty ? k : '$prefix.$k';
      out.add(path);
      if (v is Map<String, Object?>) out.addAll(propertyPaths(root, v, path));
    });
  }
  return out;
}

/// Paths of the properties the schema marks `deprecated` — keys accepted only
/// so a document written before a retirement still validates.
Set<String> deprecatedPaths(Map<String, Object?> root,
    [Map<String, Object?>? schema, String prefix = '']) {
  final s = schema ?? root;
  final out = <String>{};
  final props = s['properties'];
  if (props is Map<String, Object?>) {
    props.forEach((k, v) {
      final path = prefix.isEmpty ? k : '$prefix.$k';
      if (v is Map<String, Object?>) {
        if (v['deprecated'] == true) out.add(path);
        out.addAll(deprecatedPaths(root, v, path));
      }
    });
  }
  return out;
}

/// Required paths of every object node, as full dotted paths.
Set<String> requiredPaths(Map<String, Object?> root,
    [Map<String, Object?>? schema, String prefix = '']) {
  final s = schema ?? root;
  final out = <String>{};
  for (final r in (s['required'] as List?) ?? const []) {
    out.add(prefix.isEmpty ? r as String : '$prefix.$r');
  }
  final props = s['properties'];
  if (props is Map<String, Object?>) {
    props.forEach((k, v) {
      if (v is Map<String, Object?> && !v.containsKey(r'$ref')) {
        out.addAll(requiredPaths(root, v, prefix.isEmpty ? k : '$prefix.$k'));
      }
    });
  }
  return out;
}

Object? _at(Map<String, Object?> m, String dotted) {
  Object? cur = m;
  for (final part in dotted.split('.')) {
    if (cur is Map && cur.containsKey(part)) {
      cur = cur[part];
    } else {
      return null;
    }
  }
  return cur;
}

bool _has(Map<String, Object?> m, String dotted) {
  Object? cur = m;
  for (final part in dotted.split('.')) {
    if (cur is Map && cur.containsKey(part)) {
      cur = cur[part];
    } else {
      return false;
    }
  }
  return true;
}

void _remove(Map<String, Object?> m, String dotted) {
  final parts = dotted.split('.');
  Object? cur = m;
  for (final part in parts.take(parts.length - 1)) {
    cur = (cur as Map)[part];
  }
  (cur as Map).remove(parts.last);
}

/// The generator's front half: the manifest parser and the build plan (which
/// runs the host, Firebase and release rules).
bool generatorAccepts(Map<String, Object?> m) {
  final r = parseMerchantManifest(m);
  if (!r.ok) return false;
  return planMerchantBuild(r.manifest!, acmeMerchant().bundleCopy()).ok;
}

void main() {
  final schema = jsonDecode(
      File('docs/architecture/merchant-manifest.schema.json')
          .readAsStringSync()) as Map<String, Object?>;

  /// A manifest that sets EVERY property the schema declares.
  Map<String, Object?> complete() {
    final m = acmeMerchant().manifestCopy();
    (m['android'] as Map)['permission_groups'] = ['notifications', 'location'];
    (m['ios'] as Map)['display_name'] = 'Acme';
    (m['ios'] as Map)['tracking_usage_description'] =
        'Used to measure the effect of our offers.';
    (m['ios'] as Map)['usage_descriptions'] = <String, Object?>{
      for (final slot in iosUsageDescriptionSlots.keys)
        slot: 'Acme Shop asks for $slot.',
    };
    (m['sign_in'] as Map)['facebook'] = {
      'app_id': '123456789012345',
      'client_token': 'fbclienttokenplaceholder',
      'auto_init': true,
      'auto_log_app_events': false,
      'advertiser_id_collection': false,
    };
    (m['branding'] as Map)['adaptive_icon_background'] = '#2D7D46';
    (m['branding'] as Map)['assets'] = {
      'app_logo': 'branding/logo.png',
      'app_logo_white': 'branding/logo_white.png',
      'launch_mark': 'branding/launch_mark.svg',
      'launcher_icon_android': 'branding/launcher.png',
      'adaptive_icon_android': 'branding/adaptive',
      'notification_icon_android': 'branding/notification.png',
      'app_icon_ios': 'branding/ios.png',
      'splash_android': 'branding/splash_a.png',
      'splash_ios': 'branding/splash_i.png',
      'onboarding_1': 'branding/o1.png',
      'onboarding_2': 'branding/o2.png',
      'onboarding_3': 'branding/o3.png',
    };
    m[r'$comment'] = 'a comment';
    return m;
  }

  test('the schema document itself is well-formed', () {
    expect(schema['title'], isNotNull);
    expect(schema['properties'], isA<Map>());
    expect(schema['additionalProperties'], false);
  });

  test('the schema declares exactly the iOS permission slots the parser knows',
      () {
    final declared = propertyPaths(schema)
        .where((p) => p.startsWith('ios.usage_descriptions.'))
        .map((p) => p.substring('ios.usage_descriptions.'.length))
        .toSet();
    expect(declared, iosUsageDescriptionSlots.keys.toSet());
  });

  test('the schema and the parser agree on the purpose-string limits', () {
    final text = (schema[r'$defs'] as Map)['usageDescriptionText'] as Map;
    expect(text['maxLength'], iosUsageDescriptionMaxLength);
    expect(text['minLength'], 1);
    final localized =
        (schema[r'$defs'] as Map)['usageDescriptionLocalized'] as Map;
    expect(localized['maxProperties'], iosUsageDescriptionMaxLocales);
    expect((localized['propertyNames'] as Map)['pattern'],
        iosUsageDescriptionLocalePattern.pattern);
  });

  group('the synthetic merchants', () {
    for (final merchant in [acmeMerchant(), bravoMerchant()]) {
      test('${merchant.name} satisfies the schema and the parser', () {
        expect(violations(schema, merchant.manifestCopy()), isEmpty);
        expect(parseMerchantManifest(merchant.manifestCopy()).ok, isTrue);
      });
    }

    test('a manifest that sets every declared property satisfies both', () {
      expect(violations(schema, complete()), isEmpty);
      final r = parseMerchantManifest(complete());
      expect(r.issues.errors, isEmpty);
    });

    test('and really sets every declared property', () {
      final m = complete();
      // A property the schema marks `deprecated` is kept only so older
      // manifests validate (D-044); a synthetic merchant must NOT set it, or
      // every export would carry the dead key it exists to tolerate.
      final retired = deprecatedPaths(schema);
      expect(retired, isNotEmpty,
          reason: 'drop this filter with the last deprecated property');
      final missing = propertyPaths(schema)
          .where((p) => !retired.contains(p) && !_has(m, p))
          .toList();
      // runtime/publishing sub-objects are open documents, checked elsewhere
      expect(missing, isEmpty, reason: 'extend complete() with: $missing');
      expect(retired.where((p) => _has(m, p)), isEmpty,
          reason: 'a synthetic merchant must not carry a retired key');
    });
  });

  group('required keys', () {
    final required = requiredPaths(schema);

    test('are the ones the schema declares', () {
      expect(
          required,
          containsAll([
            'schema_version',
            'meta',
            'store',
            'app',
            'android',
            'ios',
            'api',
            'links',
            'firebase',
            'publishing',
            'meta.id',
            'meta.revision',
            'store.key',
            'app.name',
            'app.version',
            'app.build_number',
            'android.application_id',
            'ios.bundle_id',
            'api.base_url',
            'links.url_scheme',
            'firebase.android_client_file',
            'firebase.ios_client_file',
          ]));
    });

    for (final path in requiredPaths(schema)) {
      test('removing "$path" is refused by the schema AND by the parser', () {
        final m = complete();
        if (!_has(m, path)) {
          // optional parent absent from the sample (e.g. sign_in.facebook)
          return;
        }
        _remove(m, path);
        expect(violations(schema, m), contains(r'$.' + path),
            reason: 'schema must flag the removal of $path');
        expect(generatorAccepts(m), isFalse,
            reason: 'the generator must refuse a manifest without $path');
      });
    }
  });

  group('closed objects', () {
    // An unknown key in any object node is refused by both.
    final nodes = <String>{
      '',
      ...propertyPaths(schema).where((p) {
        final v = _at(complete(), p);
        return v is Map &&
            p != 'runtime' &&
            p != 'publishing' &&
            p != 'publishing.android' &&
            p != 'publishing.ios';
      })
    };
    for (final node in nodes) {
      test('an unknown key under "${node.isEmpty ? '(root)' : node}"', () {
        final m = complete();
        final target = node.isEmpty ? m : _at(m, node) as Map;
        (target as Map<Object?, Object?>)['zz_unknown'] = 'x';
        expect(violations(schema, m), isNotEmpty);
        expect(generatorAccepts(m), isFalse);
      });
    }
  });

  group('values', () {
    void both(String name, void Function(Map<String, Object?> m) edit) {
      test(name, () {
        final m = complete();
        edit(m);
        expect(violations(schema, m), isNotEmpty, reason: 'schema');
        expect(generatorAccepts(m), isFalse, reason: 'generator');
      });
    }

    void bothAccept(String name, void Function(Map<String, Object?> m) edit) {
      test(name, () {
        final m = complete();
        edit(m);
        expect(violations(schema, m), isEmpty, reason: 'schema');
        expect(generatorAccepts(m), isTrue, reason: 'generator');
      });
    }

    both('an unknown schema version', (m) => m['schema_version'] = 2);
    bothAccept(
        'a mixed-case package for the third-party vendor app',
        (m) => ((m['integrations'] as Map)['vendor_portal']
            as Map)['android_package'] = 'com.Acme.Vendor');
    both(
        'a mixed-case application id for the app itself',
        (m) =>
            (m['android'] as Map)['application_id'] = 'com.Acme.zephyr_mart');
    both('a revision of zero', (m) => (m['meta'] as Map)['revision'] = 0);
    both('a version with a suffix',
        (m) => (m['app'] as Map)['version'] = '1.0.0-beta');
    both('a version component pub cannot parse',
        (m) => (m['app'] as Map)['version'] = '99999999999999999999.0.0');
    both('a version component of ten digits',
        (m) => (m['app'] as Map)['version'] = '1.0.1000000000');
    bothAccept('the largest version', (m) {
      (m['app'] as Map)['version'] = '999999999.999999999.999999999';
    });
    both('an app name over 30 characters',
        (m) => (m['app'] as Map)['name'] = 'x' * 31);
    both('a permission group that does not exist',
        (m) => (m['android'] as Map)['permission_groups'] = ['camera']);
    both('an unknown push environment',
        (m) => (m['ios'] as Map)['push_environment'] = 'staging');
    both(
        'an unknown asset slot',
        (m) =>
            ((m['branding'] as Map)['assets'] as Map)['wallpaper'] = 'a.png');
    both(
        'an asset path that climbs out of the bundle',
        (m) =>
            ((m['branding'] as Map)['assets'] as Map)['app_logo'] = '../x.png');
    both('a colour without the hash',
        (m) => (m['branding'] as Map)['launch_background'] = '1455AC');
    both(
        'a Google client id of the wrong shape',
        (m) => (((m['sign_in'] as Map)['google']) as Map)['server_client_id'] =
            'abc');
    both('a Facebook app id that is too short',
        (m) => (((m['sign_in'] as Map)['facebook']) as Map)['app_id'] = '123');
    both('a non-numeric Facebook app id',
        (m) => (((m['sign_in'] as Map)['facebook']) as Map)['app_id'] = 'abc');
    both(
        'more than five deep-link hosts',
        (m) => (m['links'] as Map)['deep_link_hosts'] =
            List.generate(6, (i) => 'h$i.example-shop.test'));
    both('a deep-link host with upper case or a path',
        (m) => (m['links'] as Map)['deep_link_hosts'] = ['Shop.Example.com/x']);
    both('a path prefix without the leading slash',
        (m) => (m['links'] as Map)['path_prefixes'] = ['product']);
    both('a variable reference in a path prefix',
        (m) => (m['links'] as Map)['path_prefixes'] = [r'/${applicationId}']);
    both('a variable reference in the app name',
        (m) => (m['app'] as Map)['name'] = r'Shop $(HOME)');
    both('a variable reference in the iOS purpose string',
        (m) => (m['ios'] as Map)['tracking_usage_description'] = r'Use ${X}');
    both(
        'an unknown iOS permission slot',
        (m) => ((m['ios'] as Map)['usage_descriptions']
            as Map)['health_records'] = 'Why not.');
    both('an empty iOS purpose string',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] = '');
    both(
        'an iOS purpose string over 200 characters',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] =
            'x' * 201);
    both(
        'a variable reference in an iOS permission purpose string',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] =
            r'Costs $(HOME)');
    both(
        'a control character in an iOS permission purpose string',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] =
            'First line.\nSecond line.');
    both('an empty iOS usage_descriptions block',
        (m) => (m['ios'] as Map)['usage_descriptions'] = <String, Object?>{});
    both(
        'an empty locale map for an iOS permission slot',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] =
            <String, Object?>{});
    both(
        'a locale key that is not a language code',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] =
            <String, Object?>{'ar_SY': 'نستخدم الكاميرا.'});
    both(
        'thirteen locales for an iOS permission slot',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] =
                <String, Object?>{
              for (var i = 0; i < 13; i++)
                String.fromCharCodes([0x61 + i, 0x61 + i]): 'Sentence $i.',
            });
    bothAccept(
        'a localized iOS permission purpose string',
        (m) => ((m['ios'] as Map)['usage_descriptions'] as Map)['camera'] = {
              'ar': 'نستخدم الكاميرا لصورة ملفك الشخصي.',
              'en': 'Used for your profile photo.',
            });
    both('a wildcard in a path prefix',
        (m) => (m['links'] as Map)['path_prefixes'] = ['/product/*']);
    both('a query in a path prefix',
        (m) => (m['links'] as Map)['path_prefixes'] = ['/product?x=1']);
    both('a backslash in a path prefix',
        (m) => (m['links'] as Map)['path_prefixes'] = [r'/a\b']);
    for (final bad in [
      'shop.acme-store.test',
      'javascript:alert(1)',
      'http://shop.acme-store.test',
      'file:///data/x',
      'https://user:pass@shop.acme-store.test/x',
      'https://shop.acme-store.test/x#frag',
      'https://shop.acme-store.test/a b',
      'https://[::1]/x',
      'https://',
    ]) {
      both('the API base URL $bad', (m) => (m['api'] as Map)['base_url'] = bad);
      both(
          'the vendor registration URL $bad',
          (m) => ((m['integrations'] as Map)['vendor_portal']
              as Map)['registration_url'] = bad);
    }
    both('an API base URL with a query',
        (m) => (m['api'] as Map)['base_url'] = 'https://a.acme-store.test?x=1');
    bothAccept('a portal URL with a path and a query', (m) {
      ((m['integrations'] as Map)['vendor_portal'] as Map)['registration_url'] =
          'https://vendors.acme-store.test/join?ref=app';
    });
    // D-044 retired the news feed. Both gates must now ACCEPT the key, with no
    // grammar: an older manifest carrying it is a valid manifest, and the
    // generator reports it instead of refusing it (manifest_test.dart).
    bothAccept('the retired news feed key, whatever its value', (m) {
      (m['integrations'] as Map)['health_news_feed_url'] = 'not even a url';
    });
    both('a build number above Android\'s versionCode limit',
        (m) => (m['app'] as Map)['build_number'] = 2100000001);
    both('a timestamp-style build number',
        (m) => (m['app'] as Map)['build_number'] = 20261021123045);
    both('an empty deep-link host',
        (m) => (m['links'] as Map)['deep_link_hosts'] = ['']);
    both(
        'a repeated deep-link host',
        (m) => (m['links'] as Map)['deep_link_hosts'] = [
              'shop.example-shop.test',
              'shop.example-shop.test'
            ]);
    for (final scheme in ['https', 'http', 'tel', 'mailto', 'file', 'intent']) {
      both('the reserved URL scheme $scheme',
          (m) => (m['links'] as Map)['url_scheme'] = scheme);
    }
    for (final id in ['10001', '0x10', '1.5', '-1', 'true', 'false', 'NaN']) {
      both(
          'the notification channel id $id (would be typed as a number or bool)',
          (m) => ((m['notifications'] as Map)['default_channel'] as Map)['id'] =
              id);
    }
  });
}
