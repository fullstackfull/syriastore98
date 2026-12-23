import 'dart:convert';
import 'dart:io';
import '../../tool/merchant_generator/sample_bundle.dart';

// The artwork builder is shared with the committed tool that writes a bundle
// to disk for CI, so the tests and that tool cannot drift (OI-058).
export '../../tool/merchant_generator/sample_bundle.dart'
    show pngBytes, svgMarkBytes, BrandingSet, brandingSet;

/// Two fictional merchants with isolated identities, for the generator tests
/// (D-023): everything about "Acme Shop" and "Bravo Mart" differs, so a value of
/// one found in the other's generated source is a leak.
///
/// No real merchant data and no secret: API keys are assembled at run time from
/// fragments so the secret scanner has nothing to flag.
class SyntheticMerchant {
  SyntheticMerchant({
    required this.name,
    required this.manifest,
    required this.bundle,
    required this.identifiers,
  });

  final String name;

  /// The manifest document (mutable: tests derive broken variants).
  final Map<String, Object?> manifest;

  /// Asset bundle: relative path -> bytes.
  final Map<String, List<int>> bundle;

  /// Strings that identify this merchant and must never appear in another
  /// merchant's output (compared case-insensitively).
  final List<String> identifiers;

  Map<String, Object?> manifestCopy() =>
      jsonDecode(jsonEncode(manifest)) as Map<String, Object?>;

  Map<String, List<int>> bundleCopy() =>
      {for (final e in bundle.entries) e.key: List<int>.of(e.value)};

  /// Writes the bundle under [dir] (for CLI tests).
  void writeBundle(Directory dir) {
    for (final e in bundle.entries) {
      final f = File('${dir.path}/${e.key}')..createSync(recursive: true);
      f.writeAsBytesSync(e.value);
    }
  }
}

String _fixture(String name) => File('test/fixtures/$name').readAsStringSync();

/// Merchant A: reuses the repository's fictional "Acme Shop" fixtures.
SyntheticMerchant acmeMerchant() {
  final acmeBranding = brandingSet(1, onboarding: true);
  final mapsKey = 'AIza${'Sy'}ACMEMAPSACMEMAPSACMEMAPSACMEMAPS0';
  final manifest = <String, Object?>{
    'schema_version': 1,
    'meta': {'id': 'mf_acme_0001', 'revision': 3},
    'store': {'key': 'st_01HZACME0001'},
    'app': {
      'name': 'Acme Shop',
      'slogan': 'Everything for your shop',
      'description': 'The Acme Shop customer app.',
      'version': '2.1.0',
      'build_number': 14,
      'launch_wordmark': 'ACME',
    },
    'android': {
      'application_id': 'com.acme.shop',
      'maps_api_key': mapsKey,
    },
    'ios': {
      'bundle_id': 'com.acme.shop',
      'push_environment': 'production',
      'maps_api_key': mapsKey,
      // Merchant A localizes one slot (its default language is Arabic) and
      // gives the rest one sentence; merchant B configures none, so both
      // paths are exercised end to end.
      'usage_descriptions': {
        'camera': {
          'ar': 'يستخدم متجر أكمي الكاميرا لصورة ملفك الشخصي.',
          'en': 'Acme Shop uses the camera for your profile photo.',
        },
        'photo_library':
            'Acme Shop uses your photos to set your profile picture.',
        'location_when_in_use':
            'Acme Shop uses your location to fill in a delivery address.',
        'face_id': 'Acme Shop unlocks your saved cards with Face ID.',
      },
    },
    'api': {'base_url': 'https://shop.acme-store.test'},
    'links': {
      'url_scheme': 'acmeshop',
      'deep_link_hosts': ['shop.acme-store.test'],
      'path_prefixes': ['/product/', '/track-order'],
    },
    'firebase': {
      'android_client_file': 'firebase/google-services.json',
      'ios_client_file': 'firebase/GoogleService-Info.plist',
    },
    'sign_in': {
      'google': {
        'server_client_id':
            '482915037264-webfakeclient.apps.googleusercontent.com',
      },
      'apple': {'enabled': true},
    },
    'notifications': {
      'broadcast_topic': 'acme_shop',
      'default_channel': {'id': 'acme_shop_default', 'name': 'Acme Shop'},
      'accent_color': '#FF8800',
    },
    'branding': {
      'launch_background': '#1455AC',
      'assets': acmeBranding.slots,
    },
    'integrations': {
      'vendor_portal': {
        'registration_url': 'https://vendors.acme-store.test/join',
        'android_package': 'com.acme.vendor',
        'app_scheme': 'acmevendor',
      },
    },
    'runtime': {
      'schema_version': 1,
      'store': {
        'key': 'st_01HZACME0001',
        'slug': 'acme-shop',
        'display_name': 'Acme Shop',
        'display_names': {'ar': 'متجر أكمي', 'en': 'Acme Shop'},
      },
      'api': {
        'base_url': 'https://shop.acme-store.test',
        'min_app_version': '2.1.0',
      },
      'branding': {
        'primary_color': '#1455AC',
        'secondary_color': '#FF8800',
        'theme_mode': 'system',
      },
      'locales': {
        'default': 'ar',
        'supported': [
          {'code': 'ar', 'name': 'العربية', 'country': 'SY', 'rtl': true},
          {'code': 'en', 'name': 'English', 'country': 'US', 'rtl': false},
        ],
      },
      'currencies': {
        'default': 'USD',
        'supported': [
          {'code': 'USD', 'symbol': r'$', 'decimals': 2, 'position': 'before'},
        ],
      },
      'contact': {'email': 'support@acme-store.test', 'phone': '+10000000001'},
      'social_links': {'instagram': 'https://instagram.com/acme-shop'},
      'features': {'multi_vendor': false},
    },
    'publishing': jsonDecode(_fixture('publishing/acme.publishing.json'))
      ..remove(r'$comment'),
  };
  return SyntheticMerchant(
    name: 'acme',
    manifest: manifest,
    bundle: {
      'firebase/google-services.json':
          utf8.encode(_fixture('firebase/acme.google-services.json')),
      'firebase/GoogleService-Info.plist':
          utf8.encode(_fixture('firebase/acme.GoogleService-Info.plist')),
      ...acmeBranding.files,
    },
    identifiers: const [
      'acme',
      'com.acme.shop',
      'acmeshop',
      'acme-shop-1a2b3',
      '482915037264',
      'st_01HZACME0001',
      'acme_shop',
      'acme-upload',
      'K3M9P2Q7ZX',
      'a1b2c3d4e5f60718',
    ],
  );
}

/// Merchant B: nothing in common with A (not even a shared prefix).
SyntheticMerchant bravoMerchant() {
  // Merchant B deliberately supplies NO adaptive foreground, so the
  // generator's removal path is exercised by a real fixture (P3-6).
  final bravoBranding = brandingSet(2, logoWidth: 640, adaptiveIcon: false);
  String bravoify(String s) => s
      .replaceAll('acme-shop-1a2b3', 'bravo-mart-7c8d9')
      .replaceAll('482915037264', '590173824461')
      .replaceAll('com.acme.shop', 'com.bravo.mart')
      .replaceAll('a1b2c3d4e5f60718', 'b7c8d9e0f1a2b3c4')
      .replaceAll('9f8e7d6c5b4a3210', '3c4d5e6f70819a2b')
      .replaceAll('AIzaSyFAKEFAKEFAKEFAKEFAKEFAKEFAKEFAKE0',
          'AIza${'Sy'}BRAVOBRAVOBRAVOBRAVOBRAVOBRAVOBRA')
      .replaceAll('androidfakeclient', 'androidbravoclient')
      .replaceAll('iosfakeclient', 'iosbravoclient')
      .replaceAll('webfakeclient', 'webbravoclient');

  final mapsKey = 'AIza${'Sy'}BRAVOMAPSBRAVOMAPSBRAVOMAPSBRAVOM1';
  final publishing = jsonDecode(_fixture('publishing/acme.publishing.json'))
      as Map<String, Object?>;
  publishing.remove(r'$comment');
  final android = publishing['android']! as Map<String, Object?>;
  android['application_id'] = 'com.bravo.mart';
  android['upload_key_alias'] = 'bravo-upload';
  android['upload_certificate_sha256'] =
      '0B:7D:21:E4:98:5C:AF:36:12:D0:73:4E:B9:C6:8A:5F:E1:2D:90:47:3B:A8:F6:1C:64:D5:09:7E:B2:CA:83:31';
  android['upload_keystore_ref'] = 'secret:bravo/android-upload-keystore';
  final ios = publishing['ios']! as Map<String, Object?>;
  ios['bundle_id'] = 'com.bravo.mart';
  ios['team_id'] = 'W4N8R2T6YD';
  ios['provisioning_profile_name'] = 'Bravo Mart App Store';
  ios['signing_ref'] = 'secret:bravo/ios-distribution';

  final manifest = <String, Object?>{
    'schema_version': 1,
    'meta': {'id': 'mf_bravo_0007', 'revision': 1},
    'store': {'key': 'st_01HZBRAVO0002'},
    'app': {
      'name': 'Bravo Mart',
      'slogan': 'Fresh every day',
      'description': 'The Bravo Mart customer app.',
      'version': '1.4.2',
      'build_number': 9,
    },
    'android': {
      'application_id': 'com.bravo.mart',
      'maps_api_key': mapsKey,
      'permission_groups': ['notifications', 'location'],
    },
    'ios': {
      'bundle_id': 'com.bravo.mart',
      'push_environment': 'production',
      'maps_api_key': mapsKey,
    },
    'api': {'base_url': 'https://api.bravo-mart.test'},
    'links': {
      'url_scheme': 'bravomart',
      'deep_link_hosts': ['www.bravo-mart.test', 'm.bravo-mart.test'],
    },
    'firebase': {
      'android_client_file': 'firebase/google-services.json',
      'ios_client_file': 'firebase/GoogleService-Info.plist',
    },
    'sign_in': {
      'google': {
        'server_client_id':
            '590173824461-webbravoclient.apps.googleusercontent.com',
      },
    },
    'notifications': {
      'broadcast_topic': 'bravo_mart',
      'default_channel': {'id': 'bravo_default', 'name': 'Bravo Mart'},
      'accent_color': '#2E7D32',
    },
    'branding': {
      'launch_background': '#0B3D2E',
      'assets': bravoBranding.slots,
    },
    'runtime': {
      'schema_version': 1,
      'store': {
        'key': 'st_01HZBRAVO0002',
        'slug': 'bravo-mart',
        'display_name': 'Bravo Mart',
      },
      'api': {'base_url': 'https://api.bravo-mart.test'},
      // A bundled family, so merchant B exercises BR-11's selection path and
      // merchant A keeps the template family (D-034).
      'branding': {
        'primary_color': '#2E7D32',
        'secondary_color': '#F9A825',
        'font_family': 'Tajawal',
      },
      'locales': {
        'default': 'en',
        'supported': [
          {'code': 'en', 'name': 'English', 'country': 'GB', 'rtl': false},
        ],
      },
      'currencies': {
        'default': 'GBP',
        'supported': [
          {'code': 'GBP', 'symbol': '£', 'decimals': 2, 'position': 'before'},
        ],
      },
      'contact': {'email': 'help@bravo-mart.test', 'phone': '+10000000002'},
      'features': {'blog': false},
    },
    'publishing': publishing,
  };
  return SyntheticMerchant(
    name: 'bravo',
    manifest: manifest,
    bundle: {
      'firebase/google-services.json':
          utf8.encode(bravoify(_fixture('firebase/acme.google-services.json'))),
      'firebase/GoogleService-Info.plist': utf8
          .encode(bravoify(_fixture('firebase/acme.GoogleService-Info.plist'))),
      ...bravoBranding.files,
    },
    identifiers: const [
      'bravo',
      'com.bravo.mart',
      'bravomart',
      'bravo-mart-7c8d9',
      '590173824461',
      'st_01HZBRAVO0002',
      'bravo_mart',
      'bravo-upload',
      'W4N8R2T6YD',
      'b7c8d9e0f1a2b3c4',
    ],
  );
}
