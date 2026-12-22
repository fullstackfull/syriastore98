import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/publishing_identity.dart';

/// Merchant-owned publishing (D-020): the file holds non-secret identifiers
/// and secret *references* only. These tests pin what is accepted, what is
/// refused, and that a refused value is never echoed back.
void main() {
  final fixture =
      File('test/fixtures/publishing/acme.publishing.json').readAsStringSync();

  Map<String, Object?> base() =>
      (jsonDecode(fixture) as Map).cast<String, Object?>();

  Map<String, Object?> section(Map<String, Object?> m, String name) =>
      (m[name] as Map).cast<String, Object?>();

  PublishingReport check(
    Object? doc, {
    bool release = false,
    bool required = false,
    String androidApplicationId = 'com.acme.shop',
    String iosBundleId = 'com.acme.shop',
  }) =>
      checkPublishingIdentity(
        doc is String || doc == null ? doc as String? : jsonEncode(doc),
        androidApplicationId: androidApplicationId,
        iosBundleId: iosBundleId,
        release: release,
        required: required,
      );

  List<String> errors(List<ConfigIssue> i) =>
      i.where((e) => e.isError).map((e) => e.code).toList();
  List<String> warnings(List<ConfigIssue> i) =>
      i.where((e) => !e.isError).map((e) => e.code).toList();

  group('the fictional merchant fixture', () {
    test('is accepted for a release build, without a single issue', () {
      final r = check(fixture, release: true, required: true);
      expect(r.issues, isEmpty, reason: r.issues.join('\n'));
    });

    test('is parsed into typed, normalised values', () {
      final id = check(fixture).identity;
      expect(id.android!.applicationId, 'com.acme.shop');
      expect(id.android!.uploadKeyAlias, 'acme-upload');
      expect(id.android!.uploadCertificateSha256,
          startsWith('5A:1C:9E:03:B7:44:D2:F8'));
      expect(
          id.android!.uploadKeystoreRef, 'secret:acme/android-upload-keystore');
      expect(id.ios!.teamId, 'K3M9P2Q7ZX');
      expect(id.ios!.pushEnvironment, 'production');
      expect(id.ios!.signingRef, 'secret:acme/ios-distribution');
    });
  });

  group('looksLikeSecretValue finds secret material inside a string', () {
    // Every secret-shaped sample is assembled at run time so this file holds
    // no key-shaped literal (gitleaks stays clean).
    String b64url(String text) =>
        base64Url.encode(utf8.encode(text)).replaceAll('=', '');
    final jwt = '${b64url('{"alg":"HS256","typ":"JWT"}')}.'
        '${b64url('{"sub":"1234567890","name":"Zephyr"}')}.'
        '${b64url('signature-bytes')}';
    final jwtLike = 'ey${'J'}${jwt.substring(3)}'; // starts with the JWT marker
    final blob =
        base64.encode(List<int>.generate(300, (i) => (i * 37 + 11) & 0xff));
    String wrapped(String s, int width) => [
          for (var i = 0; i < s.length; i += width)
            s.substring(i, i + width > s.length ? s.length : i + width)
        ].join('\n');
    final aws = ['AK', 'IA', 'IOSFODNN7', 'EXAMPLE'].join();
    final awsTemp = ['AS', 'IA', 'ZEPHYR0123456789'].join();
    final stripe = ['sk', '_live_', '4eC39HqLyjWDarjtT1zdp7dc'].join();
    final stripeRestricted = ['rk', '_test_', '51H8aBcDeFgHiJkLmNoPqRs'].join();
    final stripeHook =
        ['whsec', '_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ012345'].join();
    final github = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();
    final githubPat =
        ['github', '_pat_', '11ABCDEFG0aBcDeFgHiJkLmN_oPqRsTuVwXyZ'].join();
    final slack =
        ['xo', 'xb-', '123456789012-1234567890123-aBcDeFgHiJkLmNoP'].join();
    final googleSecret = ['GOC', 'SPX-', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ01'].join();
    final pem = '${'-' * 5}BEGIN RSA PRIVATE KEY${'-' * 5}\nQUJD\n';

    final secrets = <String, String>{
      'a bare JWT': jwtLike,
      'a JWT after text': 'Bearer $jwtLike',
      'a JWT in a sentence': 'use $jwtLike to sign in',
      'a JWT on its own line': 'note\n$jwtLike\nend',
      'an unbroken base64 blob': blob.replaceAll('\n', ''),
      'a long token after text': 'key ${'QUJD' * 30}',
      'a MIME-wrapped base64 block (76 columns)': wrapped(blob, 76),
      'a short-line wrapped block': wrapped(blob.substring(0, 140), 48),
      'a wrapped block after text': 'Certificate:\n${wrapped(blob, 64)}',
      'a wrapped block with CRLF': wrapped(blob, 64).replaceAll('\n', '\r\n'),
      'an AWS access key id': aws,
      'an AWS key id in a sentence': 'access $aws and more',
      'a temporary AWS key id': awsTemp,
      'a Stripe secret key': stripe,
      'a Stripe restricted key': stripeRestricted,
      'a Stripe webhook secret': stripeHook,
      'a GitHub token after text': 'token $github',
      'a GitHub fine-grained token': githubPat,
      'a Slack token': slack,
      'a Google OAuth client secret': googleSecret,
      'an armoured key': pem,
      'an armoured key after text': 'see below\n$pem',
      'URL credentials': 'https://user:pass@host.test/x',
      'URL credentials with a query': 'https://deploy:p4ss@host.test/x?a=1',
      'URL credentials in text': 'fetch from https://u:p@h.test now',
      'URL credentials on another scheme': 'ftp://user:secret@files.test',
      'URL credentials, token as password': 'https://u:$github@h.test',
    };

    // Texts that look unusual but are not secrets.
    final fine = <String, String>{
      'empty': '',
      'a plain name': 'Zephyr Mart',
      'an Arabic name': 'متجر الأمل للصيدلة',
      'a 30 character app name': 'Zephyr Mart Pharmacy Plus 0123',
      'a long slogan without punctuation':
          'Everything your family needs from the pharmacy delivered to your door the same day',
      'a long description (400 characters, prose)':
          '${'Zephyr Mart brings medicine, baby care and health products to your door. ' * 5}'
              'Order in the app and we deliver the same day.',
      'a multi-line description': 'Open daily.\nDelivery all week.\n'
          'Pay on delivery or by card.\nQuestions? Ask us in the app.',
      'a poem of long words': 'Pharmaceutical\nAccountability\n'
          'Responsibilities\nUnderstandings\nCharacteristics',
      'an https URL': 'https://shop.example-shop.test',
      'an https URL with a path and query':
          'https://news.example-shop.test/wp-json/wp/v2/posts?_embed',
      'an https URL with a port': 'https://shop.example-shop.test:8443/api',
      'an @ in a path': 'https://shop.example-shop.test/a@b',
      'a URL with an @ in the query':
          'https://shop.example-shop.test/x?mail=a@b.test',
      'an e-mail address': 'support@example-shop.test',
      'a custom scheme link': 'zephyrmart://open/orders',
      'a Google Maps client key (public)':
          ['AI', 'za', 'SyA-0123456789abcdefghijklmnopqrstu'].join(),
      'a Firebase app id': '1:123456789012:android:0a1b2c3d4e5f6a7b',
      'a SHA-256 fingerprint with colons': List.filled(32, 'AB').join(':'),
      'a SHA-256 fingerprint in hex': 'AB' * 32,
      'a UUID': '123e4567-e89b-12d3-a456-426614174000',
      'a secret reference': 'secret:zephyr_upload_keystore',
      'a Facebook client token (32 hex)': 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
      'a package name': 'com.zephyr.mart.vendor',
      'a 79 character unbroken word': 'a' * 79,
      'two short base64-like lines':
          'QUJDREVGR0hJSktMTU5PUA==\nQUJDREVGR0hJSktMTU5PUA==',
      'a word that merely starts like a token': 'ghost_town_of_pharmacy',
      'a key-like word in a sentence': 'the sk_ prefix is not a key',
      'an AWS-like word that is too short': ['AK', 'IA', 'SHORT'].join(),
      'JSON-ish text': '{"a": 1, "b": [1, 2, 3]}',
    };

    secrets.forEach((name, value) {
      test('flags $name', () => expect(looksLikeSecretValue(value), isTrue));
    });
    fine.forEach((name, value) {
      test('passes $name', () => expect(looksLikeSecretValue(value), isFalse));
    });

    test('a hostile 30 KB string is scanned in linear time', () {
      // A pattern that retries from every position of a long run of one
      // character is quadratic: a manifest string can be that long (the runtime
      // subtree has no length cap), so none may be.
      const n = 30000;
      final inputs = <String>[
        'x' * n,
        '-' * n,
        'a' * n + '://',
        'eyJ' * (n ~/ 3),
        ('A' * 15 + '\n') * (n ~/ 16),
        'xapp-' * (n ~/ 5),
        '://' * (n ~/ 3),
        '://:' * (n ~/ 4),
        'a:' * (n ~/ 2),
        '${'sk_live_' * (n ~/ 8)}',
        'AKIA${'Z' * n}',
        '${'-' * 1000} BEGIN ${'-' * 1000}' * 500,
        ' ' * n,
        'a ' * (n ~/ 2),
      ];
      final clock = Stopwatch()..start();
      for (final s in inputs) {
        looksLikeSecretValue(s);
      }
      expect(clock.elapsed, lessThan(const Duration(seconds: 5)));
    });

    test('the publishing checker reports an embedded secret without echoing it',
        () {
      for (final entry in secrets.entries) {
        final doc = base();
        section(doc, 'ios')['provisioning_profile_name'] =
            'Profile\n${entry.value}';
        final r = check(doc);
        expect(errors(r.issues), contains('publishing_secret_value'),
            reason: entry.key);
        final text = r.issues.map((i) => '${i.message} ${i.field}').join('\n');
        for (final needle in [
          aws,
          stripe,
          github,
          jwtLike,
          'QUJD',
          'user:pass'
        ]) {
          expect(text, isNot(contains(needle)), reason: entry.key);
        }
      }
    });
  });

  group('what a message may echo of the document', () {
    test('a long application id is cut, an ordinary one stays readable', () {
      final doc = base();
      section(doc, 'android')['application_id'] = 'com.${'a' * 300}.app';
      section(doc, 'ios')['bundle_id'] = 'com.${'b' * 300}.app';
      final r = check(doc);
      final text = r.issues.map((i) => '${i.message} ${i.field}').join('\n');
      expect(errors(r.issues),
          contains('publishing_android_application_id_mismatch'));
      expect(text, isNot(contains('a' * 61)));
      expect(text, isNot(contains('b' * 61)));
      expect(text, contains('com.acme.shop'));
    });

    test('an unknown key is cut and a secret-shaped one is not echoed', () {
      final token = ['gh', 'p_', 'aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789'].join();
      final doc = base();
      section(doc, 'android')['k' * 300] = 1;
      section(doc, 'android')[token] = 1;
      final r = check(doc);
      final text = r.issues.map((i) => '${i.message} ${i.field}').join('\n');
      expect(text, isNot(contains('k' * 61)));
      expect(text, isNot(contains('aBcDeFgH')));
    });
  });

  group('absence and unreadable input', () {
    test('no file is fine unless the build requires one', () {
      expect(check(null).issues, isEmpty);
      expect(errors(check(null, required: true).issues),
          ['publishing_identity_required']);
    });

    test('not JSON, or not an object, is an error and is not echoed', () {
      for (final bad in ['{nope', '[1,2]', '"text"', '']) {
        final r = check(bad);
        expect(errors(r.issues), ['publishing_unreadable'], reason: bad);
      }
      expect(check('{token-ghp_abcdefabcdef}').issues.join('\n'),
          isNot(contains('ghp_')));
    });

    test('a file with neither platform is an error when required', () {
      final r = check({'schema': 1}, required: true);
      expect(errors(r.issues), contains('publishing_identity_empty'));
    });
  });

  group('secrets never belong in this file', () {
    const secretKeys = [
      'store_password',
      'storePassword',
      'keystore_password',
      'key_password',
      'private_key',
      'apple_id_password',
      'app_specific_password',
      'p12_base64',
      'client_secret',
      'api_token',
      'service_account',
      'provisioning_profile_base64',
    ];

    for (final key in secretKeys) {
      test('a "$key" field is refused, without echoing its value', () {
        final doc = base();
        section(doc, 'android')[key] = 'hunter2-DO-NOT-ECHO';
        final r = check(doc);
        expect(errors(r.issues), contains('publishing_secret_field'),
            reason: key);
        expect(r.issues.join('\n'), isNot(contains('hunter2')));
      });
    }

    test('Google-managed Play signing keys are never requested', () {
      for (final key in [
        'app_signing_key',
        'play_app_signing_key_file',
        'google_signing_key',
      ]) {
        final doc = base();
        section(doc, 'android')[key] = 'x';
        expect(errors(check(doc).issues),
            contains('publishing_google_managed_key'),
            reason: key);
      }
    });

    test('an Apple ID password gets its own explanation', () {
      final doc = base();
      section(doc, 'ios')['apple_id_password'] = 'pw';
      final issue = check(doc)
          .issues
          .firstWhere((i) => i.code == 'publishing_secret_field');
      expect(issue.message.toLowerCase(), contains('apple id'));
    });

    // Assembled at run time so this file holds no key-shaped literal.
    String pem() => '${'-' * 5}BEGIN PRIVATE KEY${'-' * 5}\nAAAA\n'
        '${'-' * 5}END PRIVATE KEY${'-' * 5}';

    test('an inline secret under a legitimate key is refused', () {
      final blobs = <String, String>{
        'armoured key': pem(),
        'base64 blob': 'QUJD' * 40,
        'jwt': 'eyJhbGciOiJFUzI1NiJ9.eyJpc3MiOiJhYmMifQ.c2lnbmF0dXJl',
      };
      blobs.forEach((name, blob) {
        final doc = base();
        section(doc, 'ios')['provisioning_profile_name'] = blob;
        final r = check(doc);
        expect(errors(r.issues), contains('publishing_secret_value'),
            reason: name);
        expect(r.issues.join('\n'), isNot(contains('QUJD')), reason: name);
        expect(r.issues.join('\n'), isNot(contains('eyJ')), reason: name);
        expect(r.issues.join('\n'), isNot(contains('BEGIN')), reason: name);
      });
    });

    test('a secret nested deeper than the known fields is still found', () {
      final doc = base();
      doc['extra'] = {
        'nested': [
          {'note': pem()}
        ]
      };
      expect(errors(check(doc).issues), contains('publishing_secret_value'));
    });

    test('a secret-named field is refused at any depth, without echoing it',
        () {
      for (final doc in <Map<String, Object?> Function()>[
        () => base()..['meta'] = {'password': 'hunter2-DO-NOT-ECHO'},
        () => base()
          ..['android'] = {
            ...section(base(), 'android'),
            'meta': {'password': 'hunter2-DO-NOT-ECHO'}
          },
        () => base()
          ..['extra'] = {
            'nested': [
              {'apiToken': 'hunter2-DO-NOT-ECHO'}
            ]
          },
        () => base()
          ..['ios'] = {
            ...section(base(), 'ios'),
            'deeper': {
              'a': {'p12_base64': 'hunter2-DO-NOT-ECHO'}
            }
          },
      ]) {
        final r = check(doc());
        expect(errors(r.issues), contains('publishing_secret_field'),
            reason: jsonEncode(doc()));
        expect(r.issues.join('\n'), isNot(contains('hunter2')));
      }
      final harmless = check(base()..['extra'] = {'note': 'hello'});
      expect(
          errors(harmless.issues), isNot(contains('publishing_secret_field')));
    });

    test('a reference must be a bare secret name, not a path or a value', () {
      for (final ref in [
        '/home/build/upload.jks',
        r'C:\keys\dist.p12',
        'env:STORE_PASSWORD',
        'secret:',
        'secret:../escape',
        'secret:acme/../other-tenant/key',
        'secret: with space',
        'plain-text',
      ]) {
        final doc = base();
        section(doc, 'android')['upload_keystore_ref'] = ref;
        expect(errors(check(doc).issues),
            contains('publishing_secret_ref_invalid'),
            reason: ref);
      }
    });
  });

  group('Android upload key identity', () {
    test('the application id must equal ANDROID_APPLICATION_ID', () {
      final doc = base();
      section(doc, 'android')['application_id'] = 'com.other.shop';
      expect(errors(check(doc).issues),
          contains('publishing_android_application_id_mismatch'));
    });

    test('alias grammar', () {
      for (final alias in ['', 'has space', 'a' * 65, 'quo"te', '../x']) {
        final doc = base();
        section(doc, 'android')['upload_key_alias'] = alias;
        expect(errors(check(doc, release: true).issues),
            contains('publishing_android_alias_invalid'),
            reason: alias);
      }
    });

    test('the certificate fingerprint is SHA-256, in any common spelling', () {
      const hex =
          '5A1C9E03B744D2F86B900E71A53DC418E27F59AB06D38C21F46EB8129D0735CA';
      for (final spelling in [
        hex,
        hex.toLowerCase(),
        List.generate(32, (i) => hex.substring(i * 2, i * 2 + 2)).join(':'),
        List.generate(32, (i) => hex.substring(i * 2, i * 2 + 2))
            .join(' ')
            .toLowerCase(),
      ]) {
        final doc = base();
        section(doc, 'android')['upload_certificate_sha256'] = spelling;
        final r = check(doc);
        expect(r.issues, isEmpty, reason: spelling);
        expect(r.identity.android!.uploadCertificateSha256!.replaceAll(':', ''),
            hex);
        expect(r.identity.android!.uploadCertificateSha256,
            matches(RegExp(r'^([0-9A-F]{2}:){31}[0-9A-F]{2}$')));
      }
    });

    test('a SHA-1 fingerprint is refused with its own code', () {
      final doc = base();
      section(doc, 'android')['upload_certificate_sha256'] =
          'DA39A3EE5E6B4B0D3255BFEF95601890AFD80709';
      expect(errors(check(doc).issues),
          contains('publishing_android_fingerprint_sha1'));
    });

    test('malformed, short and all-zero fingerprints are refused', () {
      for (final bad in ['not-hex', 'AB:CD', '0' * 64, 'G' * 64]) {
        final doc = base();
        section(doc, 'android')['upload_certificate_sha256'] = bad;
        expect(errors(check(doc).issues),
            contains('publishing_android_fingerprint_invalid'),
            reason: bad);
      }
    });

    test('a missing fingerprint is only a warning (it is optional)', () {
      final doc = base();
      section(doc, 'android').remove('upload_certificate_sha256');
      final r = check(doc, release: true);
      expect(errors(r.issues), isEmpty);
      expect(warnings(r.issues), ['publishing_android_fingerprint_missing']);
    });

    test('a release build needs the alias; development does not', () {
      final doc = base();
      section(doc, 'android').remove('upload_key_alias');
      expect(errors(check(doc, release: true).issues),
          contains('publishing_android_alias_missing'));
      expect(errors(check(doc).issues), isEmpty);
    });
  });

  group('iOS team and signing identity', () {
    test('the bundle id must equal IOS_BUNDLE_ID', () {
      final doc = base();
      section(doc, 'ios')['bundle_id'] = 'com.other.shop';
      expect(errors(check(doc).issues),
          contains('publishing_ios_bundle_id_mismatch'));
    });

    test('Team ID is exactly ten upper-case letters or digits', () {
      for (final bad in [
        'k3m9p2q7zx',
        'K3M9P2Q7Z',
        'K3M9P2Q7ZXX',
        'K3M9P2Q7Z!',
        '',
      ]) {
        final doc = base();
        section(doc, 'ios')['team_id'] = bad;
        expect(errors(check(doc, release: true).issues),
            contains('publishing_ios_team_id_invalid'),
            reason: bad);
      }
    });

    test('placeholder Team IDs are refused', () {
      for (final bad in [
        'XXXXXXXXXX',
        '0000000000',
        'ABCDE12345',
        '1234567890'
      ]) {
        final doc = base();
        section(doc, 'ios')['team_id'] = bad;
        expect(errors(check(doc, release: true).issues),
            contains('publishing_placeholder'),
            reason: bad);
      }
    });

    test('a release build needs the Team ID; development does not', () {
      final doc = base();
      section(doc, 'ios').remove('team_id');
      expect(errors(check(doc, release: true).issues),
          contains('publishing_ios_team_id_missing'));
      expect(errors(check(doc).issues), isEmpty);
    });

    test('the push environment must be production for a store build', () {
      final doc = base();
      section(doc, 'ios')['push_environment'] = 'development';
      expect(errors(check(doc, release: true).issues),
          contains('publishing_ios_push_not_production'));
      expect(errors(check(doc).issues), isEmpty);
      expect(warnings(check(doc).issues),
          contains('publishing_ios_push_not_production'));
    });

    test('an unknown push environment spelling is refused', () {
      final doc = base();
      section(doc, 'ios')['push_environment'] = 'prod';
      expect(errors(check(doc).issues),
          contains('publishing_ios_push_environment_invalid'));
    });
  });

  group('shape of the file', () {
    test('an unknown field is a warning, an error in a release build', () {
      final doc = base();
      section(doc, 'ios')['team_nickname'] = 'x';
      expect(warnings(check(doc).issues), ['publishing_unknown_key']);
      expect(
          errors(check(doc, release: true).issues), ['publishing_unknown_key']);
    });

    test('placeholder text in any known field is refused', () {
      for (final bad in [
        'CHANGEME',
        'TODO',
        'your-alias-here',
        '<alias>',
        '__ALIAS__'
      ]) {
        final doc = base();
        section(doc, 'android')['upload_key_alias'] = bad;
        expect(errors(check(doc, release: true).issues),
            contains('publishing_placeholder'),
            reason: bad);
      }
    });

    test('values of the wrong JSON type are errors, never exceptions', () {
      for (final doc in <Map<String, Object?>>[
        {'android': 'oops'},
        {'ios': 5},
        {
          'android': {'upload_key_alias': 7}
        },
        {
          'ios': {'team_id': null, 'push_environment': []}
        },
      ]) {
        expect(() => check(doc, release: true), returnsNormally);
        expect(errors(check(doc, release: true).issues), isNotEmpty);
      }
    });
  });
}
