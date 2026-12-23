import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';

import '../../tool/merchant_generator/ios_usage_descriptions.dart';
import '../../tool/merchant_generator/manifest.dart';
import 'synthetic_merchants.dart';

List<String> _codes(ManifestParseResult r) =>
    r.issues.errors.map((i) => i.code).toList();

ManifestParseResult _parse(void Function(Map<String, Object?> m) edit,
    {SyntheticMerchant? merchant}) {
  final m = (merchant ?? acmeMerchant()).manifestCopy();
  edit(m);
  return parseMerchantManifest(m);
}

void main() {
  group('a key an owner decision retired (D-044)', () {
    test('is accepted, reported once, and keeps the manifest valid', () {
      // It was a valid key when an older manifest was written: refusing it now
      // would invalidate a correct document. Accepting it in silence would be
      // worse than either, because a producer would believe the setting still
      // does something.
      final r = _parse((m) =>
          (m['integrations']! as Map)['health_news_feed_url'] =
              'https://news.example.test/wp-json/v2');
      expect(r.manifest, isNotNull, reason: _codes(r).toString());
      expect(_codes(r), isEmpty);
      final retired = r.issues.where((i) => i.code == 'field_retired').toList();
      expect(retired, hasLength(1));
      expect(retired.single.severity, ConfigSeverity.warning);
      expect(retired.single.field, 'integrations.health_news_feed_url');
    });

    test('is not confused with an unknown key', () {
      final r = _parse((m) =>
          (m['integrations']! as Map)['health_news_feed_url'] = 'anything');
      expect(_codes(r), isNot(contains('unknown_key')),
          reason: 'the parser read the key; it just does nothing with it');
      // A value that was never a URL is accepted too: there is no grammar to
      // enforce for a field that reaches nothing.
      expect(r.manifest, isNotNull);
    });

    test('a manifest that does not carry it reports nothing', () {
      final r = _parse((_) {});
      expect(r.issues.map((i) => i.code), isNot(contains('field_retired')));
    });
  });

  group('characters that cannot be written into native files', () {
    // The bad character sits in the middle: trim() would drop it at an edge,
    // which is harmless because the stored value is then clean.
    final fields = <String, void Function(Map<String, Object?> m, String v)>{
      'app.name': (m, v) => (m['app']! as Map)['name'] = 'A${v}B',
      'app.slogan': (m, v) => (m['app']! as Map)['slogan'] = 'A${v}B',
      'ios.tracking_usage_description': (m, v) =>
          (m['ios']! as Map)['tracking_usage_description'] = 'A${v}B',
      'ios.display_name': (m, v) =>
          (m['ios']! as Map)['display_name'] = 'A${v}B',
      'a path prefix': (m, v) =>
          (m['links']! as Map)['path_prefixes'] = ['/x${v}y'],
      'the Facebook client token': (m, v) =>
          (m['sign_in']! as Map)['facebook'] = {
            'app_id': '123456789012345',
            'client_token': 'tok${v}en'
          },
    };
    for (final f in fields.entries) {
      for (final bad in ['\u0001', '\u000b', '\u000c', '\u001f', '\ufffe']) {
        test('${f.key} refuses U+${bad.codeUnitAt(0).toRadixString(16)}', () {
          final r = _parse((m) => f.value(m, bad));
          expect(_codes(r), contains('value_invalid_characters'));
          expect(r.issues.map((i) => i.message).join(), isNot(contains(bad)));
        });
      }
    }

    // A purpose string is one sentence iOS shows to the shopper, and it can
    // end up in an Apple `.strings` file where a raw line break ends the
    // entry, so the two iOS purpose fields refuse a line break and a tab as
    // well. Every other text field still accepts them.
    test('a line break or a tab is refused in a purpose string', () {
      for (final bad in <String>['\n', '\t']) {
        final tracking = _parse((m) =>
            (m['ios']! as Map)['tracking_usage_description'] =
                'First line.${bad}Second line.');
        expect(_codes(tracking), contains('value_invalid_characters'),
            reason: 'tracking: ${bad.codeUnits}');
        final usage = _parse((m) => (m['ios']! as Map)['usage_descriptions'] = {
              'camera': 'To take a photo.${bad}For your profile.'
            });
        expect(_codes(usage), contains('value_invalid_characters'),
            reason: 'usage_descriptions: ${bad.codeUnits}');
      }
    });

    test('a line break is still fine in a name or a slogan', () {
      final r = _parse((m) => (m['app']! as Map)['slogan'] = 'one\ntwo');
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
    });

    test('Arabic text and emoji are fine', () {
      final r = _parse((m) {
        (m['app']! as Map)['name'] = 'متجر 🛒';
        (m['app']! as Map)['slogan'] = 'كل ما تحتاجه';
      });
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
    });

    test('a lone surrogate is refused', () {
      final r = _parse((m) => (m['app']! as Map)['name'] = 'a\ud800b');
      expect(_codes(r), contains('value_invalid_characters'));
    });
  });

  group('values Xcode or aapt would interpret', () {
    for (final v in [r'costs $(HOME)', r'costs ${USER}', r'$(PRODUCT_NAME)']) {
      for (final field in ['app.name', 'app.slogan', 'ios.display_name']) {
        test('$field refuses "$v"', () {
          final r = _parse((m) {
            final key = field.split('.').last;
            (m[field.split('.').first]! as Map)[key] = v;
          });
          expect(_codes(r), contains('value_has_variable_reference'));
        });
      }
      test('the tracking purpose string refuses "$v"', () {
        final r = _parse((m) =>
            (m['ios']! as Map)['tracking_usage_description'] = 'Measure $v');
        expect(_codes(r), contains('value_has_variable_reference'));
      });
    }

    test('a dollar sign alone is fine', () {
      final r = _parse((m) =>
          (m['ios']! as Map)['tracking_usage_description'] = 'Save \$5 today');
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
    });
  });

  group('deep-link path prefixes', () {
    List<String> prefixCodes(List<String> prefixes) =>
        _codes(_parse((m) => (m['links']! as Map)['path_prefixes'] = prefixes));

    test('a variable reference is refused in a prefix, whatever the rest', () {
      // Gradle's manifest merger substitutes ${applicationId}; Xcode expands
      // $(NAME): the written prefix would not be the one the merchant meant.
      for (final bad in [
        r'/${applicationId}',
        r'/$(PRODUCT_NAME)',
        r'/product/${nope}/',
        r'/a$(b',
      ]) {
        final r = _parse(
            (m) => (m['links']! as Map)['path_prefixes'] = ['/product/', bad]);
        expect(_codes(r), contains('value_has_variable_reference'),
            reason: bad);
        expect(
            r.issues
                .where((i) => i.code == 'value_has_variable_reference')
                .map((i) => i.field),
            ['links.path_prefixes[1]'],
            reason: bad);
        expect(r.issues.map((i) => i.message).join(), isNot(contains(bad)));
      }
    });

    test('a character android:pathPrefix would not match literally is refused',
        () {
      for (final bad in [
        'product',
        '/a b',
        '/a\tb',
        '/a\nb',
        r'/a\b',
        '/product/*',
        '/product?x=1',
        '/a#b',
        '/a"b',
        '/a<b>',
        '/\u00e9',
        '/a..b',
        '/../x',
      ]) {
        expect(
            prefixCodes([bad]),
            anyOf(contains('deep_link_path_invalid'),
                contains('value_invalid_characters')),
            reason: bad);
      }
    });

    test('ordinary prefixes are fine', () {
      for (final good in [
        '/',
        '/product/',
        '/track-order',
        '/p/a-b_c.d~e%20f',
        "/a'b",
        '/a&b',
        '/a=b;c,d:e@f+g',
        r'/price$',
        '/(group)/x!',
      ]) {
        expect(prefixCodes([good]), isEmpty, reason: good);
      }
    });
  });

  group('every text field refuses a build-tool variable reference', () {
    // A string that reaches an Info.plist, an AndroidManifest, a resource file
    // or the build defines is expanded by Xcode/Gradle if it holds $( or ${.
    final fields = <String, void Function(Map<String, Object?> m, String v)>{
      'app.description': (m, v) => (m['app']! as Map)['description'] = v,
      'app.launch_wordmark': (m, v) =>
          (m['app']! as Map)['launch_wordmark'] = v,
      'android.maps_api_key': (m, v) =>
          (m['android']! as Map)['maps_api_key'] = v,
      'ios.maps_api_key': (m, v) => (m['ios']! as Map)['maps_api_key'] = v,
      'ios.bundle_id': (m, v) => (m['ios']! as Map)['bundle_id'] = v,
      'links.url_scheme': (m, v) => (m['links']! as Map)['url_scheme'] = v,
      'links.deep_link_hosts': (m, v) =>
          (m['links']! as Map)['deep_link_hosts'] = [v],
      'notifications.default_channel.name': (m, v) =>
          ((m['notifications']! as Map)['default_channel']! as Map)['name'] = v,
      'integrations.vendor_portal.app_scheme': (m, v) =>
          (m['integrations']! as Map)['vendor_portal'] = {'app_scheme': v},
      'integrations.vendor_portal.android_package': (m, v) =>
          (m['integrations']! as Map)['vendor_portal'] = {'android_package': v},
    };
    for (final f in fields.entries) {
      for (final bad in [r'a${b}c', r'a$(b)c']) {
        test('${f.key} refuses $bad', () {
          final r = _parse((m) => f.value(m, bad));
          expect(_codes(r), contains('value_has_variable_reference'));
          expect(r.issues.map((i) => i.message).join(), isNot(contains(bad)));
        });
      }
    }
  });

  group('numbers', () {
    test('the build number is a positive 31-bit value', () {
      for (final ok in [1, 14, 2100000000]) {
        expect(_codes(_parse((m) => (m['app']! as Map)['build_number'] = ok)),
            isEmpty,
            reason: '$ok');
      }
      for (final bad in [0, -1, 2100000001, 2147483648, 20261021123045]) {
        expect(_codes(_parse((m) => (m['app']! as Map)['build_number'] = bad)),
            contains('value_range'),
            reason: '$bad');
      }
    });
  });

  group('the app version', () {
    String? versionIssue(String v) {
      final r = _parse((m) => (m['app']! as Map)['version'] = v);
      return _codes(r).where((c) => c == 'app_version_invalid').firstOrNull;
    }

    test('x.y.z with components up to 999999999 is accepted', () {
      for (final ok in [
        '0.0.0',
        '1.0.0',
        '12.345.6789',
        '999999999.999999999.999999999',
      ]) {
        expect(versionIssue(ok), isNull, reason: ok);
      }
    });

    test('a component pub cannot parse is refused', () {
      // pub_semver reads each component with int.parse: a value above the
      // 64-bit range makes `flutter pub get` fail on the stamped pubspec.
      for (final bad in [
        '99999999999999999999.0.0',
        '1.99999999999999999999.0',
        '1.0.99999999999999999999',
        '1000000000.0.0',
        '0.1000000000.0',
        '0.0.1000000000',
        '9223372036854775808.0.0',
      ]) {
        expect(versionIssue(bad), 'app_version_invalid', reason: bad);
      }
    });

    test('every accepted version is a pubspec version pub can read', () {
      // The same grammar as pub_semver's version line, with its int.parse.
      final pubVersion = RegExp(r'^(\d+)\.(\d+)\.(\d+)(\+[0-9A-Za-z.-]+)?$');
      for (final v in ['0.0.0', '999999999.999999999.999999999', '3.20.1']) {
        final r = _parse((m) => (m['app']! as Map)['version'] = v);
        expect(r.ok, isTrue, reason: v);
        final stamped =
            '${r.manifest!.app.version}+${r.manifest!.app.buildNumber}';
        final m = pubVersion.firstMatch(stamped);
        expect(m, isNotNull, reason: stamped);
        for (var i = 1; i <= 3; i++) {
          expect(int.tryParse(m!.group(i)!), isNotNull, reason: stamped);
        }
      }
    });
  });

  group('deep links', () {
    test('an empty or blank host is refused', () {
      for (final hosts in [
        [''],
        ['  '],
        ['shop.acme-store.test', ''],
      ]) {
        final r =
            _parse((m) => (m['links']! as Map)['deep_link_hosts'] = hosts);
        expect(_codes(r), contains('deep_link_host_invalid'),
            reason: hosts.toString());
      }
    });

    test('a repeated host is refused', () {
      final r = _parse((m) => (m['links']! as Map)['deep_link_hosts'] = [
            'shop.acme-store.test',
            ' shop.acme-store.test ',
          ]);
      expect(_codes(r), contains('deep_link_host_duplicate'));
    });

    test('path prefixes with no host are reported, not silently dropped', () {
      final r = _parse((m) {
        (m['links']! as Map)['deep_link_hosts'] = <String>[];
        (m['links']! as Map)['path_prefixes'] = ['/product/'];
      });
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
      final w = r.issues.where((i) => i.code == 'deep_link_paths_without_host');
      expect(w.single.severity, ConfigSeverity.warning);
    });

    test('hosts with no path prefixes are fine (the whole host is claimed)',
        () {
      final r =
          _parse((m) => (m['links']! as Map)['path_prefixes'] = <String>[]);
      expect(r.issues, isEmpty, reason: r.issues.join('\n'));
    });
  });

  group('the notification channel id', () {
    test('must start with a letter and not read as a number or boolean', () {
      for (final bad in [
        '10001',
        '0x10',
        '1.5',
        '-1',
        '_x',
        'true',
        'False',
        'NaN',
        'Infinity',
        'inf',
        'null',
      ]) {
        final r = _parse((m) =>
            ((m['notifications']! as Map)['default_channel']! as Map)['id'] =
                bad);
        expect(_codes(r), contains('notification_channel_id_invalid'),
            reason: bad);
      }
      for (final good in [
        'a',
        'acme_shop_default',
        'orders.v2',
        'A-1',
        'nano'
      ]) {
        final r = _parse((m) =>
            ((m['notifications']! as Map)['default_channel']! as Map)['id'] =
                good);
        expect(_codes(r), isEmpty, reason: good);
      }
    });
  });

  group('the vendor app', () {
    ManifestParseResult vendor(Map<String, Object?> v) =>
        _parse((m) => (m['integrations']! as Map)['vendor_portal'] = {
              'registration_url': 'https://vendors.acme-store.test/join',
              ...v
            });

    test('a package and a scheme in the right grammar are accepted', () {
      final r = vendor(
          {'android_package': 'com.acme.vendor', 'app_scheme': 'acmevendor'});
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
    });

    test('a package that is not an Android application id is refused', () {
      for (final bad in [
        'vendor',
        'com.acme vendor',
        'com/acme.x',
        '1com.acme',
        'com.1acme',
        'com..acme',
        'com.acme.',
        '_com.acme',
        'com.acme-vendor',
      ]) {
        expect(_codes(vendor({'android_package': bad})),
            contains('vendor_app_package_invalid'),
            reason: bad);
      }
    });

    // The vendor app is somebody else's published app: Android allows upper
    // case in its id and the id is case-sensitive, so the manifest must be
    // able to name it exactly (the lower-case rule is for the app's OWN id).
    test('a mixed-case package of a third-party app is accepted', () {
      for (final good in [
        'com.Acme.Vendor',
        'Com.Acme',
        'com.acme.Vendor',
        'com.acme_x.vendor_app2',
      ]) {
        final r = vendor({'android_package': good});
        expect(r.ok, isTrue, reason: '$good: ${r.issues.join('\n')}');
        expect(r.manifest!.vendorPortal!.androidPackage, good);
      }
    });

    test('the app\'s own application id stays lower-case', () {
      for (final bad in ['com.Acme.shop', 'Com.acme.shop']) {
        final r = _parse((m) => (m['android']! as Map)['application_id'] = bad);
        expect(_codes(r), contains('android_application_id_unsupported'),
            reason: bad);
      }
    });

    test('the iOS bundle id has to be a bundle id', () {
      // Apple accepts alphanumerics, hyphens and dots in reverse-DNS form. The
      // Android id has been pattern-checked since P2-4; this one was read as a
      // free string, so "Runner", "com..shop" or a trailing dot reached
      // Merchant.xcconfig, the GoogleService cross-check and the publishing
      // document, and the first thing to complain would have been an App Store
      // upload.
      for (final bad in [
        'Runner',
        'com..shop',
        '.com.shop',
        'com.shop.',
        'com.-shop.app',
        'com.shop app',
        'com.shop_app',
      ]) {
        final r = _parse((m) => (m['ios']! as Map)['bundle_id'] = bad);
        expect(_codes(r), contains('ios_bundle_id_unsupported'), reason: bad);
      }
      for (final good in ['com.acme.shop', 'com.acme-shop.app', 'com.a1.b2']) {
        final r = _parse((m) => (m['ios']! as Map)['bundle_id'] = good);
        expect(r.ok, isTrue, reason: '$good: ${r.issues.join('\n')}');
      }
    });

    test('a scheme that is malformed or reserved is refused', () {
      for (final bad in ['Acme', 'acme vendor', '1acme', 'https', 'tel']) {
        expect(_codes(vendor({'app_scheme': bad})),
            contains('vendor_app_scheme_invalid'),
            reason: bad);
      }
    });
  });

  group('secret material inside a text field', () {
    // Assembled at run time: no key-shaped literal in this file.
    String b64url(String t) =>
        base64Url.encode(utf8.encode(t)).replaceAll('=', '');
    final jwt = 'ey${'J'}${b64url('{"alg":"HS256"}').substring(3)}.'
        '${b64url('{"sub":"zephyr"}')}.${b64url('sig')}';
    final aws = ['AK', 'IA', 'IOSFODNN7', 'EXAMPLE'].join();
    final stripe = ['sk', '_live_', '4eC39HqLyjWDarjtT1zdp7dc'].join();
    final blob =
        base64.encode(List<int>.generate(300, (i) => (i * 37 + 11) & 0xff));
    final wrapped = [
      for (var i = 0; i < blob.length; i += 76)
        blob.substring(i, i + 76 > blob.length ? blob.length : i + 76)
    ].join('\n');

    test('a JWT after other text in the slogan is refused', () {
      final r = _parse((m) => (m['app']! as Map)['slogan'] = 'key $jwt');
      expect(_codes(r), contains('manifest_secret_value'));
      expect(r.issues.map((i) => i.message).join(), isNot(contains(jwt)));
    });

    test('a MIME-wrapped base64 block in the description is refused', () {
      final r = _parse(
          (m) => (m['app']! as Map)['description'] = wrapped.substring(0, 380));
      expect(_codes(r), contains('manifest_secret_value'));
    });

    test('an AWS key id and a Stripe key in the runtime document are refused',
        () {
      for (final secret in ['$aws $stripe', 'id: $aws', stripe]) {
        final r = _parse((m) => (m['runtime']! as Map)['extra_note'] = {
              'deep': [secret]
            });
        expect(_codes(r), contains('manifest_secret_value'), reason: secret);
        expect(r.issues.map((i) => i.field).join(),
            contains('runtime.extra_note.deep[0]'));
        expect(r.issues.map((i) => i.message).join(), isNot(contains(aws)));
      }
    });

    test('credentials in a URL are refused wherever the URL sits', () {
      final r = _parse((m) => (m['runtime']! as Map)['extra_note'] =
          'see https://user:pass@host.test/x');
      expect(_codes(r), contains('manifest_secret_value'));
    });

    test('ordinary long texts and the synthetic merchants pass', () {
      final prose =
          'Zephyr Mart brings medicine and baby care to your door. ' * 8;
      final r = _parse((m) {
        (m['app']! as Map)['description'] = prose.substring(0, 400);
        (m['app']! as Map)['slogan'] =
            'Everything your family needs delivered the same day';
        (m['runtime']! as Map)['extra_note'] =
            'Open daily.\nDelivery all week.\nhttps://shop.acme-store.test/help';
      });
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
      for (final merchant in [acmeMerchant(), bravoMerchant()]) {
        expect(parseMerchantManifest(merchant.manifestCopy()).issues, isEmpty);
      }
    });
  });

  group('numbers anywhere in the document', () {
    // The runtime and publishing subtrees are open documents and the exported
    // copies are canonical JSON that other implementations (PHP) must
    // reproduce byte for byte. The one number form with a single, portable
    // spelling is an integer of at most 2^53 in magnitude; every other number is
    // refused, not rewritten (a double 9223372036854775808 used to be written
    // as 9223372036854776000.0) and not left to crash the encoder (1e999).
    const maxSafe = 9007199254740992; // 2^53

    ManifestParseResult withDecimals(Object? value) => _parse((m) {
          final rt = m['runtime']! as Map;
          final usd =
              ((rt['currencies']! as Map)['supported']! as List).first as Map;
          usd['decimals'] = value;
        });

    test('integers up to 2^53 in magnitude are kept', () {
      for (final ok in [0, 1, -1, 2, 1234567890123, maxSafe, -maxSafe]) {
        final r = withDecimals(ok);
        expect(r.ok, isTrue, reason: '$ok: ${r.issues.join('\n')}');
      }
    });

    test('anything else is refused with manifest_number_unsupported', () {
      final refused = <String, Object>{
        '2^53 + 1': maxSafe + 1,
        'int64 max': 0x7fffffffffffffff,
        'int64 min': -0x7fffffffffffffff - 1,
        'a fraction': 1.5,
        'an integral float': 2.0,
        'a large float': 1e21,
        '2^63 as a float': 9223372036854775808.0,
        'negative zero': -0.0,
        'NaN': double.nan,
        'infinity': double.infinity,
        'negative infinity': double.negativeInfinity,
      };
      refused.forEach((name, value) {
        final r = withDecimals(value);
        expect(_codes(r), contains('manifest_number_unsupported'),
            reason: name);
        expect(
            r.issues
                .where((i) => i.code == 'manifest_number_unsupported')
                .map((i) => i.field),
            ['runtime.currencies.supported[0].decimals'],
            reason: name);
        expect(r.manifest, isNull, reason: name);
        expect(r.issues.map((i) => i.message).join(), isNot(contains('$value')),
            reason: name);
      });
    });

    test('numbers as jsonDecode reads a manifest TEXT', () {
      Map<String, Object?> parseText(String number) {
        final m = acmeMerchant().manifestCopy();
        final text =
            jsonEncode(m).replaceFirst('"decimals":2', '"decimals":$number');
        return jsonDecode(text) as Map<String, Object?>;
      }

      for (final bad in [
        '9223372036854775808', // beyond int64: a double on the Dart VM
        '9007199254740993',
        '1e999',
        '-1e999',
        '2.0',
        '1E2',
        '0.1',
        '1.5e300',
      ]) {
        final r = parseMerchantManifest(parseText(bad));
        expect(_codes(r), contains('manifest_number_unsupported'), reason: bad);
      }
      for (final ok in [
        '0',
        '-0',
        '2',
        '9007199254740992',
        '-9007199254740992'
      ]) {
        final r = parseMerchantManifest(parseText(ok));
        expect(r.ok, isTrue, reason: '$ok: ${r.issues.join('\n')}');
      }
    });

    test('a number in the publishing subtree or at the root counts too', () {
      expect(_codes(_parse((m) => (m['publishing']! as Map)['schema'] = 1.0)),
          contains('manifest_number_unsupported'));
      expect(_codes(_parse((m) => m['schema_version'] = 1.0)),
          contains('manifest_number_unsupported'));
      expect(
          _codes(_parse((m) => (m['runtime']! as Map)['zz'] = [
                1,
                [2.5]
              ])),
          contains('manifest_number_unsupported'));
    });

    test('a document of many bad numbers reports a few and stays quick', () {
      final r = _parse((m) =>
          (m['runtime']! as Map)['zz'] = List<Object?>.filled(50000, 1.5));
      final n = r.issues.where((i) => i.code == 'manifest_number_unsupported');
      expect(n.length, inInclusiveRange(1, 20));
    });

    test('the field path of a hostile key is capped and redacted', () {
      final token = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();
      final r = _parse((m) => (m['runtime']! as Map)[token] = 1.5);
      final issue =
          r.issues.firstWhere((i) => i.code == 'manifest_number_unsupported');
      expect(issue.field, 'runtime.<redacted>');
      expect('${issue.message} ${issue.field}', isNot(contains('aBcDeFgH')));
    });
  });

  group('what a message may echo of the input', () {
    final github = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();
    String text(ManifestParseResult r) =>
        r.issues.map((i) => '${i.message} ${i.field}').join('\n');

    test('an unknown key is capped to 60 characters', () {
      final r = _parse((m) => m['k' * 300] = 1);
      expect(_codes(r), ['unknown_key']);
      expect(text(r), isNot(contains('k' * 61)));
      expect(r.issues.single.field!.runes.length, lessThanOrEqualTo(60));
    });

    test('a secret-shaped unknown key is not echoed', () {
      final r = _parse((m) => (m['app']! as Map)[github] = 1);
      expect(_codes(r), ['unknown_key']);
      expect(text(r), isNot(contains('aBcDeFgH')));
      expect(text(r), contains('app.<redacted>'));
    });

    test('a secret-shaped key name below an open subtree is not echoed', () {
      final r = _parse((m) => (m['runtime']! as Map)['deep'] = {
            github: ['Q' * 100]
          });
      expect(_codes(r), contains('manifest_secret_value'));
      expect(text(r), isNot(contains('aBcDeFgH')));
      expect(text(r), contains('runtime.deep.<redacted>[0]'));
    });

    test('an unknown asset slot and permission group are capped', () {
      final r = _parse((m) {
        ((m['branding']! as Map)['assets']! as Map)['s' * 300] =
            'branding/x.png';
        (m['android']! as Map)['permission_groups'] = ['g' * 300];
      });
      expect(text(r), isNot(contains('s' * 61)));
      expect(text(r), isNot(contains('g' * 61)));
      expect(_codes(r),
          containsAll(['asset_slot_unknown', 'permission_group_unknown']));
    });

    test('ordinary names stay readable', () {
      final r = _parse((m) => (m['app']! as Map)['colour'] = 'red');
      expect(r.issues.single.message, contains('"app.colour"'));
    });
  });

  group('URL fields', () {
    // field name -> how to put a value into a manifest
    final fields = <String, void Function(Map<String, Object?> m, String v)>{
      'api.base_url': (m, v) => (m['api']! as Map)['base_url'] = v,
      'integrations.vendor_portal.registration_url': (m, v) =>
          (m['integrations']! as Map)['vendor_portal'] = {
            'registration_url': v
          },
    };

    final refused = <String>[
      'vendors.acme-store.test/join', // no scheme
      'acme-store.test',
      'javascript:alert(1)',
      'intent://x#Intent;scheme=acme;end',
      'file:///data/data/x',
      'content://x/y',
      'tel:+1234567',
      'mailto:a@acme-store.test',
      'http://shop.acme-store.test', // cleartext
      'ftp://shop.acme-store.test',
      'http://[::1', // not even parseable
      'https://[::1]/x', // an IP literal is not a host name here
      'https:shop.acme-store.test',
      'https:/shop.acme-store.test',
      'https://',
      'https:///x',
      'https://:443/x',
      'https://user:pass@shop.acme-store.test/x', // credentials
      'https://user@shop.acme-store.test',
      'https://@shop.acme-store.test',
      'https://shop.acme-store.test\\@evil.test',
      'https://shop.acme-store.test/x#frag',
      'https://shop.acme-store.test/x#',
      'https://shop.acme-store.test/a b',
      'https://shop.acme-store.test/a\tb',
      'https://shop.acme-store.test/a\nb',
      'https://shop.acme-store.test/a\u00a0b',
      'https://shop.acme-store.test/a\\b',
      'https://shop.acme-store.test:99999/x',
      'https://shop.acme-store.test:0/x',
      'https://shop.acme-store.test:/x',
      'https://shop_acme.test/x',
      'https://-shop.acme-store.test',
      'https://shop..acme-store.test',
      'https://\u0645\u062b\u0627\u0644.test/x', // IDN must be punycode
    ];

    final accepted = <String>[
      'https://shop.acme-store.test',
      'https://shop.acme-store.test:8443',
      'https://203.0.113.7',
      'https://xn--mgbh0fb.test',
      'https://a.b-c.acme-store.test/path/to/x_y-z.json',
      'https://shop.acme-store.test/a@b',
    ];

    for (final f in fields.entries) {
      for (final bad in refused) {
        test('${f.key} refuses ${bad.replaceAll('\n', '\\n')}', () {
          final r = _parse((m) => f.value(m, bad));
          expect(_codes(r), contains('url_invalid'));
          expect(r.issues.where((i) => i.code == 'url_invalid').first.field,
              f.key);
          // the value (it may carry a password) is never echoed
          for (final i in r.issues.where((i) => bad.trim().length > 12)) {
            expect(i.message, isNot(contains(bad.trim())));
          }
        });
      }
      for (final bad in [r'${HOME}', r'$(HOME)']) {
        test('${f.key} refuses a variable reference ($bad)', () {
          final r = _parse((m) => f.value(m, 'https://a.acme-store.test/$bad'));
          expect(_codes(r), contains('value_has_variable_reference'));
        });
      }
      for (final good in accepted) {
        test('${f.key} accepts $good', () {
          final r = _parse((m) => f.value(m, good));
          expect(r.ok, isTrue, reason: r.issues.join('\n'));
        });
      }
    }

    test('a path and a query are fine for the portal and the news feed', () {
      for (final good in [
        'https://vendors.acme-store.test/join',
        'https://vendors.acme-store.test/join?ref=app&lang=ar',
        'https://news.acme-store.test/wp-json/wp/v2/posts?_embed',
        'https://news.acme-store.test/feed?author=3&per_page=10',
      ]) {
        for (final name in fields.keys.skip(1)) {
          final r = _parse((m) => fields[name]!(m, good));
          expect(r.ok, isTrue, reason: '$name $good: ${r.issues.join('\n')}');
        }
      }
    });

    test('an API base URL has no query (endpoints are appended to it)', () {
      final r = _parse((m) => fields['api.base_url']!(m, 'https://a.test?x=1'));
      expect(_codes(r), contains('url_invalid'));
    });

    test('a credential in the query is refused whatever its case', () {
      for (final q in [
        'token=abc123',
        'access_token=abc',
        'Access-Token=abc',
        'api_key=abc',
        'apikey=abc',
        'secret=abc',
        'password=abc',
        'x=1&auth=abc',
        'signature=abc',
        'sess%69onid=abc',
      ]) {
        for (final name in fields.keys.skip(1)) {
          final r = _parse(
              (m) => fields[name]!(m, 'https://news.acme-store.test/x?$q'));
          expect(_codes(r), contains('url_credentials'), reason: '$name $q');
          for (final i in r.issues) {
            expect(i.message, isNot(contains('abc')));
          }
        }
      }
    });

    test('a query that merely resembles a credential name is fine', () {
      for (final q in ['author=3', 'keyword=shoes', 'page_token_count=2']) {
        final r = _parse((m) =>
            fields['integrations.vendor_portal.registration_url']!(
                m, 'https://vendors.acme-store.test/x?$q'));
        expect(r.ok, isTrue, reason: '$q: ${r.issues.join('\n')}');
      }
    });

    test('an empty optional URL means "not set"', () {
      for (final name in fields.keys.skip(1)) {
        expect(_parse((m) => fields[name]!(m, '')).ok, isTrue, reason: name);
      }
    });
  });

  group('parsing is total', () {
    // The parser's contract: it returns issues, it never throws, whatever
    // shape a hostile or broken producer sends at any position.
    final hostile = <String, Object?>{
      'null': null,
      'true': true,
      'zero': 0,
      'negative': -1,
      'int64 max': 0x7fffffffffffffff,
      'a double': 1.5,
      'NaN': double.nan,
      'infinity': double.infinity,
      'negative zero': -0.0,
      'empty string': '',
      'blank string': '   ',
      'a long string': 'x' * 100000,
      'NUL': 'a\u0000b',
      'empty list': <Object?>[],
      'empty map': <String, Object?>{},
      'nested list': <Object?>[<Object?>[]],
      'list with null': <Object?>[null, 1],
      'map with a map': <String, Object?>{'a': <String, Object?>{}},
      'map with integer keys': <Object?, Object?>{1: 2, 3: 'x'},
      'malformed URL': 'http://[::1',
      'variable': r'${HOME}',
    };

    Iterable<List<Object>> paths(Object? node, List<Object> prefix) sync* {
      if (node is Map) {
        for (final k in node.keys) {
          yield [...prefix, k as Object];
          yield* paths(node[k], [...prefix, k]);
        }
      } else if (node is List) {
        for (var i = 0; i < node.length; i++) {
          yield [...prefix, i];
          yield* paths(node[i], [...prefix, i]);
        }
      }
    }

    void put(Object root, List<Object> path, Object? value) {
      Object? cur = root;
      for (final key in path.take(path.length - 1)) {
        cur = cur is Map ? cur[key] : (cur as List)[key as int];
      }
      final last = path.last;
      if (cur is Map) {
        cur[last] = value;
      } else {
        (cur as List)[last as int] = value;
      }
    }

    test('no value at any position makes parseMerchantManifest throw', () {
      final base = acmeMerchant().manifestCopy();
      var parsed = 0;
      final threw = <String>[];
      for (final path in paths(base, const <Object>[]).toList()) {
        // the runtime and publishing subtrees are open documents checked later
        if (path.first == 'runtime' || path.first == 'publishing') continue;
        for (final h in hostile.entries) {
          final m = acmeMerchant().manifestCopy();
          put(m, path, h.value);
          final ManifestParseResult r;
          try {
            r = parseMerchantManifest(m);
          } catch (e) {
            threw.add('${path.join('.')} = ${h.key}: ${e.runtimeType}');
            continue;
          }
          parsed++;
          // a manifest comes back only when nothing was wrong with it
          expect(r.manifest == null, r.issues.hasErrors || r.manifest == null,
              reason: '${path.join('.')} = ${h.key}');
          if (r.manifest != null) {
            expect(r.issues.hasErrors, isFalse,
                reason: '${path.join('.')} = ${h.key}');
          }
        }
      }
      expect(threw, isEmpty);
      expect(parsed, greaterThan(500));
    });

    test('the whole document hostile at the root', () {
      for (final h in hostile.entries) {
        expect(() => parseMerchantManifest(h.value), returnsNormally,
            reason: h.key);
      }
    });
  });

  group('hostile structure', () {
    test('a very deeply nested value is reported, not a stack overflow', () {
      Object? nest(int depth, Object? Function(Object?) wrap) {
        Object? v = 'x';
        for (var i = 0; i < depth; i++) {
          v = wrap(v);
        }
        return v;
      }

      for (final wrap in <Object? Function(Object?)>[
        (v) => [v],
        (v) => {'k': v},
      ]) {
        final m = acmeMerchant().manifestCopy();
        m['runtime'] = {'zz': nest(100000, wrap)};
        final r = parseMerchantManifest(m);
        expect(r.manifest, isNull);
        expect(_codes(r), ['manifest_too_deep']);
      }
    });

    test('a deep but reasonable runtime document is fine', () {
      final m = acmeMerchant().manifestCopy();
      Object? v = 'x';
      for (var i = 0; i < 20; i++) {
        v = {'k': v};
      }
      (m['runtime'] as Map?)?.remove('zz');
      m['runtime'] = {
        'features': {'health_tools': true},
        'extra_note': v
      };
      expect(_codes(parseMerchantManifest(m)),
          isNot(contains('manifest_too_deep')));
    });
  });

  group('valid manifests', () {
    for (final merchant in [acmeMerchant(), bravoMerchant()]) {
      test('${merchant.name} parses with no issue and typed values', () {
        final r = parseMerchantManifest(merchant.manifestCopy());
        expect(r.issues, isEmpty, reason: r.issues.join('\n'));
        expect(r.ok, isTrue);
        final m = r.manifest!;
        expect(m.storeKey, (merchant.manifest['store']! as Map)['key']);
        expect(m.revision, greaterThanOrEqualTo(1));
        expect(m.app.buildNumber, greaterThanOrEqualTo(1));
        expect(m.deepLinkHosts, isNotEmpty);
        expect(m.publishing['ios'], isA<Map>());
      });
    }

    test('Bravo narrows the Android permission groups, Acme keeps the default',
        () {
      expect(
          parseMerchantManifest(bravoMerchant().manifestCopy())
              .manifest!
              .android
              .permissionGroups,
          ['notifications', 'location']);
      expect(
          parseMerchantManifest(acmeMerchant().manifestCopy())
              .manifest!
              .android
              .permissionGroups,
          isNull);
    });

    test('documentation keys are ignored', () {
      final r = _parse((m) {
        m[r'$comment'] = 'hello';
        (m['store']! as Map)[r'$comment'] = 'x';
      });
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
    });
  });

  group('structure', () {
    test('not an object', () {
      for (final bad in <Object?>[null, 3, 'x', <Object?>[]]) {
        final r = parseMerchantManifest(bad);
        expect(_codes(r), ['manifest_not_object']);
        expect(r.manifest, isNull);
      }
    });

    test('an unsupported or missing schema version stops at once', () {
      expect(_codes(_parse((m) => m['schema_version'] = 2)),
          ['manifest_schema_unsupported']);
      expect(_codes(_parse((m) => m.remove('schema_version'))),
          ['manifest_schema_unsupported']);
    });

    test('every required section and field is reported', () {
      for (final path in [
        ['meta'],
        ['store'],
        ['app'],
        ['android'],
        ['ios'],
        ['api'],
        ['links'],
        ['firebase'],
        ['publishing'],
        ['store', 'key'],
        ['app', 'name'],
        ['app', 'version'],
        ['app', 'build_number'],
        ['meta', 'revision'],
        ['android', 'application_id'],
        ['ios', 'bundle_id'],
        ['api', 'base_url'],
        ['links', 'url_scheme'],
        ['firebase', 'android_client_file'],
        ['firebase', 'ios_client_file'],
      ]) {
        final r = _parse((m) {
          Object? node = m;
          for (final k in path.take(path.length - 1)) {
            node = (node! as Map)[k];
          }
          (node! as Map).remove(path.last);
        });
        expect(_codes(r), contains('missing_required'), reason: path.join('.'));
        expect(r.manifest, isNull, reason: path.join('.'));
      }
    });

    test('an unknown key anywhere is an error (a typo must not pass)', () {
      expect(_codes(_parse((m) => m['extra'] = 1)), ['unknown_key']);
      expect(_codes(_parse((m) => (m['app']! as Map)['nmae'] = 'x')),
          ['unknown_key']);
      expect(
          _codes(_parse((m) =>
              ((m['sign_in']! as Map)['google']! as Map)['client_id'] = 'x')),
          ['unknown_key']);
    });

    test('wrong types', () {
      expect(_codes(_parse((m) => m['app'] = 'Acme')), contains('wrong_type'));
      expect(_codes(_parse((m) => (m['app']! as Map)['build_number'] = '14')),
          contains('wrong_type'));
      expect(
          _codes(_parse((m) => (m['links']! as Map)['deep_link_hosts'] = 'a')),
          contains('wrong_type'));
      expect(
          _codes(_parse(
              (m) => (m['sign_in']! as Map)['apple'] = {'enabled': 'yes'})),
          contains('wrong_type'));
      expect(_codes(_parse((m) => m['runtime'] = 'x')), contains('wrong_type'));
    });
  });

  group('field rules', () {
    final cases = <String, (void Function(Map<String, Object?>), String)>{
      'store key too short': (
        (m) => (m['store']! as Map)['key'] = 'x',
        'store_key_invalid'
      ),
      'version not semver': (
        (m) => (m['app']! as Map)['version'] = '2.1',
        'app_version_invalid'
      ),
      'build number zero': (
        (m) => (m['app']! as Map)['build_number'] = 0,
        'value_range'
      ),
      'app name too long': (
        (m) => (m['app']! as Map)['name'] = 'x' * 31,
        'value_length'
      ),
      'push environment': (
        (m) => (m['ios']! as Map)['push_environment'] = 'sandbox',
        'push_environment_invalid'
      ),
      'unknown permission group': (
        (m) => (m['android']! as Map)['permission_groups'] = ['camera'],
        'permission_group_unknown'
      ),
      'google client id': (
        (m) => (((m['sign_in']! as Map)['google']) as Map)['server_client_id'] =
            'not-a-client-id',
        'google_server_client_id_invalid'
      ),
      'facebook app id': (
        (m) => (m['sign_in']! as Map)['facebook'] = {'app_id': 'abc'},
        'facebook_app_id_invalid'
      ),
      'topic grammar': (
        (m) => (m['notifications']! as Map)['broadcast_topic'] = 'has space',
        'push_topic_invalid'
      ),
      'channel id': (
        (m) => ((m['notifications']! as Map)['default_channel']! as Map)['id'] =
            'a b',
        'notification_channel_id_invalid'
      ),
      'accent colour': (
        (m) => (m['notifications']! as Map)['accent_color'] = 'orange',
        'color_invalid'
      ),
      'launch colour': (
        (m) => (m['branding']! as Map)['launch_background'] = '#12345',
        'color_invalid'
      ),
      'unknown asset slot': (
        (m) =>
            ((m['branding']! as Map)['assets']! as Map)['wallpaper'] = 'x.png',
        'asset_slot_unknown'
      ),
      'path traversal in an asset': (
        (m) => ((m['branding']! as Map)['assets']! as Map)['app_logo'] =
            '../secret.png',
        'bundle_path_unsafe'
      ),
      'absolute Firebase path': (
        (m) => (m['firebase']! as Map)['android_client_file'] = '/etc/passwd',
        'bundle_path_unsafe'
      ),
      'backslash path': (
        (m) => (m['firebase']! as Map)['ios_client_file'] = r'firebase\x.plist',
        'bundle_path_unsafe'
      ),
      'deep link path': (
        (m) => (m['links']! as Map)['path_prefixes'] = ['product'],
        'deep_link_path_invalid'
      ),
    };
    cases.forEach((name, c) {
      test(name, () {
        final r = _parse(c.$1);
        expect(_codes(r), contains(c.$2), reason: r.issues.join('\n'));
        expect(r.manifest, isNull);
      });
    });
  });

  group('secrets are refused wherever they hide', () {
    for (final key in [
      'password',
      'keystore_password',
      'private_key',
      'client_secret',
      'service_account',
      'p12_base64',
      'admin_sdk',
    ]) {
      test('a "$key" field', () {
        final r = _parse((m) {
          final integrations = (m['integrations'] ??= <String, Object?>{})
              as Map<String, Object?>;
          integrations['x'] = {key: 'hunter2-DO-NOT-ECHO'};
        });
        expect(_codes(r), contains('manifest_secret_field'));
        expect(r.issues.join('\n'), isNot(contains('hunter2')));
      });
    }
  });

  group('ios.usage_descriptions', () {
    ManifestParseResult parseUsage(Object? block) =>
        _parse((m) => (m['ios']! as Map)['usage_descriptions'] = block);

    Map<String, ManifestUsageDescription> accepted(Object? block) {
      final r = parseUsage(block);
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
      return r.manifest!.ios.usageDescriptions;
    }

    test('is optional: without it no slot is configured', () {
      final r = _parse((m) => (m['ios']! as Map).remove('usage_descriptions'));
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
      expect(r.manifest!.ios.usageDescriptions, isEmpty);
      final bravo = parseMerchantManifest(bravoMerchant().manifestCopy());
      expect(bravo.manifest!.ios.usageDescriptions, isEmpty);
    });

    test('every slot of the fixed set is accepted as a plain sentence', () {
      final block = <String, Object?>{
        for (final slot in iosUsageDescriptionSlots.keys)
          slot: 'Acme Shop needs $slot.',
      };
      final parsed = accepted(block);
      expect(parsed.keys.toList(), iosUsageDescriptionSlots.keys.toList());
      for (final e in parsed.entries) {
        expect(e.value.isLocalized, isFalse);
        expect(e.value.plain, 'Acme Shop needs ${e.key}.');
        expect(e.value.baseText('ar'), 'Acme Shop needs ${e.key}.');
      }
    });

    test('the slots come out sorted whatever order they were written in', () {
      final parsed = accepted(<String, Object?>{
        'microphone': 'For voice notes.',
        'camera': 'For your profile photo.',
        'bluetooth': 'For the in-store beacon.',
      });
      expect(parsed.keys.toList(), ['bluetooth', 'camera', 'microphone']);
    });

    test('a locale map is kept sorted and reports its base locale', () {
      final parsed = accepted(<String, Object?>{
        'camera': <String, Object?>{
          'pt-BR': 'Para a sua foto de perfil.',
          'en': 'For your profile photo.',
          'ar': 'لصورة ملفك الشخصي.',
        },
      });
      final camera = parsed['camera']!;
      expect(camera.isLocalized, isTrue);
      expect(camera.plain, isNull);
      expect(camera.byLocale.keys.toList(), ['ar', 'en', 'pt-BR']);
      expect(camera.baseLocale('ar'), 'ar');
      expect(camera.baseText('ar'), 'لصورة ملفك الشخصي.');
      expect(camera.baseLocale('en'), 'en');
      expect(camera.baseText('en'), 'For your profile photo.');
    });

    test('the base locale is the alphabetically first, not the first written',
        () {
      // The parser sorts, but the class must not depend on its caller doing so:
      // the Info.plist text may never depend on key order in the JSON.
      const value = ManifestUsageDescription.localized(<String, String>{
        'fr': 'Pour votre photo de profil.',
        'de': 'Für Ihr Profilbild.',
      });
      expect(value.baseLocale(null), 'de');
      expect(value.baseText('es'), 'Für Ihr Profilbild.');
    });

    test('the base locale falls back to the alphabetically first one', () {
      final camera = accepted(<String, Object?>{
        'camera': <String, Object?>{
          'en': 'For your profile photo.',
          'de': 'Für Ihr Profilbild.',
        },
      })['camera']!;
      expect(camera.baseLocale('fr'), 'de', reason: 'no text for the default');
      expect(camera.baseLocale(null), 'de');
      expect(camera.baseText(null), 'Für Ihr Profilbild.');
    });

    test('the default locale matches a locale key case-insensitively', () {
      final camera = accepted(<String, Object?>{
        'camera': <String, Object?>{
          'en': 'For your profile photo.',
          'pt-BR': 'Para a sua foto de perfil.',
        },
      })['camera']!;
      expect(camera.baseLocale('PT-br'), 'pt-BR');
    });

    test('the merchant default locale comes from the runtime document', () {
      final r = parseMerchantManifest(acmeMerchant().manifestCopy());
      expect(r.manifest!.defaultLocale, 'ar');
      final bravo = parseMerchantManifest(bravoMerchant().manifestCopy());
      expect(bravo.manifest!.defaultLocale, 'en');
    });

    test('a merchant without a runtime document has no default locale', () {
      final r = _parse((m) => m.remove('runtime'));
      expect(r.ok, isTrue, reason: r.issues.join('\n'));
      expect(r.manifest!.defaultLocale, isNull);
    });

    void refused(String name, Object? block, String code, {String? field}) {
      test(name, () {
        final r = parseUsage(block);
        expect(_codes(r), contains(code), reason: r.issues.join('\n'));
        expect(r.manifest, isNull);
        if (field != null) {
          expect(r.issues.errors.map((i) => i.field), contains(field));
        }
      });
    }

    refused('an unknown slot', <String, Object?>{'health_records': 'Why not.'},
        'ios_usage_slot_unknown',
        field: 'ios.usage_descriptions.health_records');
    refused(
        'a slot that differs only in case',
        <String, Object?>{'Camera': 'For your profile photo.'},
        'ios_usage_slot_unknown');
    refused(
        'an empty block', <String, Object?>{}, 'ios_usage_descriptions_empty',
        field: 'ios.usage_descriptions');
    refused('an empty locale map', <String, Object?>{'camera': {}},
        'ios_usage_descriptions_empty',
        field: 'ios.usage_descriptions.camera');
    refused('a block that is not an object', 'For your profile photo.',
        'wrong_type',
        field: 'ios.usage_descriptions');
    refused(
        'a slot that is a number', <String, Object?>{'camera': 7}, 'wrong_type',
        field: 'ios.usage_descriptions.camera');
    refused(
        'a slot that is a list',
        <String, Object?>{
          'camera': <Object?>['a']
        },
        'wrong_type');
    refused(
        'an empty sentence', <String, Object?>{'camera': ''}, 'value_length',
        field: 'ios.usage_descriptions.camera');
    refused('a sentence of only spaces', <String, Object?>{'camera': '   '},
        'value_length');
    refused('a sentence of 201 characters',
        <String, Object?>{'camera': 'x' * 201}, 'value_length');
    refused(
        'an empty sentence under a locale',
        <String, Object?>{
          'camera': <String, Object?>{'ar': ''}
        },
        'value_length',
        field: 'ios.usage_descriptions.camera.ar');
    refused(
        'a locale text that is not a string',
        <String, Object?>{
          'camera': <String, Object?>{'ar': true}
        },
        'wrong_type',
        field: 'ios.usage_descriptions.camera.ar');
    refused(
        'thirteen locales',
        <String, Object?>{
          'camera': <String, Object?>{
            for (var i = 0; i < 13; i++)
              String.fromCharCodes([0x61 + i, 0x61 + i]): 'Sentence $i.',
          },
        },
        'ios_usage_locale_count',
        field: 'ios.usage_descriptions.camera');

    test('exactly twelve locales are accepted', () {
      final parsed = accepted(<String, Object?>{
        'camera': <String, Object?>{
          for (var i = 0; i < 12; i++)
            String.fromCharCodes([0x61 + i, 0x61 + i]): 'Sentence $i.',
        },
      });
      expect(parsed['camera']!.byLocale, hasLength(12));
    });

    for (final bad in [
      'ar_SY',
      'AR',
      'ar-sy',
      'arab',
      'a',
      '',
      '../x',
      'en-'
    ]) {
      refused(
          'the locale key "$bad"',
          <String, Object?>{
            'camera': <String, Object?>{bad: 'For your profile photo.'}
          },
          'ios_usage_locale_invalid');
    }

    for (final good in ['ar', 'en', 'pt-BR', 'zh-CN']) {
      test('the locale key "$good" is accepted', () {
        final parsed = accepted(<String, Object?>{
          'camera': <String, Object?>{good: 'For your profile photo.'}
        });
        expect(parsed['camera']!.byLocale.keys, [good]);
      });
    }

    for (final bad in [r'Costs $(HOME)', r'Costs ${USER}']) {
      refused('a build variable reference in a sentence',
          <String, Object?>{'camera': bad}, 'value_has_variable_reference');
      refused(
          'a build variable reference in a localized sentence',
          <String, Object?>{
            'camera': <String, Object?>{'en': bad}
          },
          'value_has_variable_reference');
    }

    for (final bad in ['\u0001', '\u001f', '\t', '\n', '\u007f']) {
      final name = 'U+${bad.codeUnitAt(0).toRadixString(16).padLeft(4, '0')}';
      test('a sentence with $name is refused and never echoed', () {
        final r = parseUsage(<String, Object?>{'camera': 'A${bad}B'});
        expect(_codes(r), contains('value_invalid_characters'));
        expect(r.issues.map((i) => i.message).join(), isNot(contains(bad)));
      });
      test('a localized sentence with $name is refused', () {
        final r = parseUsage(<String, Object?>{
          'camera': <String, Object?>{'ar': 'A${bad}B'}
        });
        expect(_codes(r), contains('value_invalid_characters'));
      });
    }

    test('a lone surrogate in a sentence is refused', () {
      final r = parseUsage(<String, Object?>{'camera': 'a\ud800b'});
      expect(_codes(r), contains('value_invalid_characters'));
    });

    test('Arabic text, quotes and an ampersand are kept as written', () {
      final parsed = accepted(<String, Object?>{
        'camera': <String, Object?>{
          'ar': 'نستخدم الكاميرا لصورة "ملفك" & طلباتك.',
        },
      });
      expect(parsed['camera']!.byLocale['ar'],
          'نستخدم الكاميرا لصورة "ملفك" & طلباتك.');
    });

    test('a sentence is trimmed', () {
      expect(
          accepted(
                  <String, Object?>{'camera': '  For your photo.  '})['camera']!
              .plain,
          'For your photo.');
    });

    test('every problem of the block is reported at once', () {
      final r = parseUsage(<String, Object?>{
        'health_records': 'Unknown slot.',
        'camera': '',
        'microphone': <String, Object?>{'ar_SY': 'Bad locale.'},
      });
      expect(
          _codes(r),
          containsAll(<String>[
            'ios_usage_slot_unknown',
            'value_length',
            'ios_usage_locale_invalid',
          ]));
    });

    test('a slot the merchant does not name is simply absent', () {
      final parsed =
          accepted(<String, Object?>{'camera': 'For your profile photo.'});
      expect(parsed.keys.toList(), ['camera']);
      for (final slot in iosUsageDescriptionSlots.keys) {
        if (slot != 'camera') {
          expect(parsed.containsKey(slot), isFalse, reason: slot);
        }
      }
    });

    test('location_always writes the modern and the legacy plist key', () {
      expect(iosUsageDescriptionSlots['location_always'], [
        'NSLocationAlwaysAndWhenInUseUsageDescription',
        'NSLocationAlwaysUsageDescription',
      ]);
      final keys = iosUsageDescriptionSlots.values.expand((k) => k).toList();
      expect(keys.toSet(), hasLength(keys.length),
          reason: 'no plist key is written by two slots');
      expect(keys, everyElement(endsWith('UsageDescription')));
    });
  });

  // OI-004. The template ships with cleartext off (D-026): the Android network
  // security config forbids it and iOS App Transport Security is on. So a
  // merchant who configures an `http://` host does not get an insecure app —
  // they get a broken one, and only a device run shows it: a logo that never
  // loads, a social link that opens nothing. The manifest's own `api.base_url`
  // was already checked; the embedded runtime document was passed through
  // whole, and that is where the logo and the social links live.
  group('a cleartext URL anywhere in the embedded documents (OI-004)', () {
    Map<String, Object?> sub(Map<String, Object?> m, String a, String b) {
      final first = (m[a] ??= <String, Object?>{}) as Map<String, Object?>;
      return (first[b] ??= <String, Object?>{}) as Map<String, Object?>;
    }

    test('the merchant logo cannot be fetched over http', () {
      final r = _parse((m) => sub(m, 'runtime', 'branding')['logo_url'] =
          'http://cdn.acme.test/l.png');
      expect(_codes(r), contains('url_insecure'));
      // The path has to be in the message, or the merchant cannot find it.
      expect(r.issues.errors.map((i) => i.message).join(),
          contains('runtime.branding.logo_url'));
    });

    test('the dark logo is checked too, not only the first one', () {
      final r = _parse((m) => sub(m, 'runtime', 'branding')['dark_logo_url'] =
          'http://cdn.acme.test/d.png');
      expect(_codes(r), contains('url_insecure'));
    });

    test('a social link cannot be http either', () {
      final r = _parse((m) => sub(m, 'runtime', 'social_links')['facebook'] =
          'http://facebook.com/acme-shop');
      expect(_codes(r), contains('url_insecure'));
    });

    test('the runtime copy of the API base URL is checked as well', () {
      final r = _parse((m) =>
          sub(m, 'runtime', 'api')['base_url'] = 'http://shop.acme.test');
      expect(_codes(r), contains('url_insecure'));
    });

    test('a field nobody listed is still caught', () {
      // The walk is generic on purpose: the runtime document grows, and a URL
      // added to it later must not need this validator to be edited first.
      final r = _parse((m) => sub(m, 'runtime', 'store')['portal_url'] =
          'http://portal.acme.test/x');
      expect(_codes(r), contains('url_insecure'));
    });

    test('a malformed https URL is reported as malformed, not as insecure', () {
      final r = _parse((m) => sub(m, 'runtime', 'branding')['logo_url'] =
          'https://user:pass@cdn.acme.test/l.png');
      expect(_codes(r), contains('url_invalid'));
      // A URL can carry a password; the message must not echo it.
      expect(r.issues.map((i) => i.message).join(), isNot(contains('pass@')));
    });

    test('https URLs pass, including the ones the fixture already has', () {
      final r = _parse((m) {
        sub(m, 'runtime', 'branding')['logo_url'] =
            'https://cdn.acme.test/l.png';
        sub(m, 'runtime', 'social_links')['facebook'] =
            'https://facebook.com/acme-shop';
      });
      expect(r.issues.errors, isEmpty);
    });

    test('an upper-case scheme is still cleartext', () {
      // A URL scheme is case-insensitive, and Dart lower-cases it when it
      // parses: `Uri.parse('HTTP://x').scheme` is `http`. So a manifest written
      // with `HTTP://` reaches the app as cleartext and Android blocks it — the
      // silent breakage this check exists to prevent.
      final r = _parse((m) => sub(m, 'runtime', 'branding')['logo_url'] =
          'HTTP://cdn.acme.test/l.png');
      expect(_codes(r), contains('url_insecure'));
    });

    test('a value that merely contains "http://" is not a URL field', () {
      // Free text is not a URL: a slogan or an address may legitimately
      // mention one, and refusing it would be a validator that cries wolf.
      final r = _parse((m) => sub(m, 'runtime', 'contact')['address'] =
          'See http://x.test for a map');
      expect(_codes(r), isNot(contains('url_insecure')));
    });
  });
}
