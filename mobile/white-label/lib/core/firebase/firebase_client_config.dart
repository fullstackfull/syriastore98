import 'dart:convert';

import '../config/config_issue.dart';
import '../config/safe_echo.dart';

/// Which platform a Firebase app registration belongs to.
enum FirebasePlatformKind { android, ios }

/// One Firebase *client* app registration read from a merchant's
/// `google-services.json` or `GoogleService-Info.plist`.
///
/// Everything here is public mobile-client configuration that ships inside
/// the app. Server-side credentials (Admin service accounts, FCM HTTP v1
/// authentication, OAuth client secrets) are never part of it and are refused
/// when found (owner decision D-019).
class FirebaseAppRegistration {
  const FirebaseAppRegistration({
    required this.platform,
    required this.projectId,
    required this.projectNumber,
    required this.appId,
    required this.apiKey,
    required this.applicationId,
    this.storageBucket,
    this.oauthClientIds = const <String>[],
  });

  final FirebasePlatformKind platform;
  final String projectId;

  /// The numeric project number (also the FCM sender id).
  final String projectNumber;
  final String appId;
  final String apiKey;

  /// Android package name or iOS bundle identifier of this registration.
  final String applicationId;
  final String? storageBucket;
  final List<String> oauthClientIds;
}

class FirebaseParseResult {
  const FirebaseParseResult(this.registrations, this.issues);
  final List<FirebaseAppRegistration> registrations;
  final List<ConfigIssue> issues;
}

/// Outcome of [checkFirebaseFiles].
class FirebaseCheck {
  const FirebaseCheck({
    required this.android,
    required this.ios,
    required this.issues,
  });

  /// The registrations that matched the merchant's identifiers, when found.
  final FirebaseAppRegistration? android;
  final FirebaseAppRegistration? ios;
  final List<ConfigIssue> issues;
}

/// Markers of server-side credentials that must never be in a client file.
/// Matching is on the file text; messages never echo the matched content.
final RegExp _serverSideSecret = RegExp(
  r'"type"\s*:\s*"service_account"'
  r'|"private_key(_id)?"\s*:'
  r'|"client_secret"\s*:'
  r'|-----BEGIN [A-Z ]*PRIVATE KEY-----'
  r'|<key>\s*(private_key|client_secret)\s*</key>',
  caseSensitive: false,
);

final RegExp _placeholder =
    RegExp(r'YOUR_|REPLACE_ME|REPLACE-ME|TODO|xxxxxxxx', caseSensitive: false);
final RegExp _apiKey = RegExp(r'^AIza[0-9A-Za-z_-]{35}$');
final RegExp _appId = RegExp(r'^1:(\d+):(android|ios):[0-9a-fA-F]+$');

/// Shows the first four characters followed by an ellipsis (project numbers
/// and ids are masked in logs, `.claude/rules/security.md`).
String _mask(String value) =>
    value.length <= 4 ? value : '${value.substring(0, 4)}…';

const ConfigIssue _adminCredentials = ConfigIssue.error(
    'firebase_admin_credentials_present',
    'the file contains server-side credentials (service account, private key or client secret); '
        'a client file may hold public configuration only, and such credentials must never ship in an app');

/// Parses an Android `google-services.json`. Never throws.
FirebaseParseResult parseGoogleServicesJson(String text) {
  if (_serverSideSecret.hasMatch(text)) {
    return const FirebaseParseResult([], [_adminCredentials]);
  }
  final Object? decoded;
  try {
    decoded = jsonDecode(text);
  } on FormatException {
    return const FirebaseParseResult([], [
      ConfigIssue.error(
          'firebase_file_unreadable', 'google-services.json is not valid JSON')
    ]);
  }
  if (decoded is! Map) {
    return const FirebaseParseResult([], [
      ConfigIssue.error('firebase_file_unreadable',
          'google-services.json must be a JSON object')
    ]);
  }
  final info = decoded['project_info'];
  final clients = decoded['client'];
  if (info is! Map || clients is! List) {
    return const FirebaseParseResult([], [
      ConfigIssue.error('firebase_file_incomplete',
          'google-services.json lacks project_info or client entries')
    ]);
  }
  final projectId = _str(info['project_id']);
  final projectNumber = _str(info['project_number']);
  final bucket = _str(info['storage_bucket']);

  final apps = <FirebaseAppRegistration>[];
  final issues = <ConfigIssue>[];
  for (final client in clients) {
    if (client is! Map) continue;
    final clientInfo = client['client_info'];
    final appId = clientInfo is Map ? _str(clientInfo['mobilesdk_app_id']) : '';
    final android =
        clientInfo is Map ? clientInfo['android_client_info'] : null;
    final package = android is Map ? _str(android['package_name']) : '';
    final keys = client['api_key'];
    final apiKey = keys is List && keys.isNotEmpty && keys.first is Map
        ? _str((keys.first as Map)['current_key'])
        : '';
    final oauth = client['oauth_client'];
    final oauthIds = oauth is List
        ? [
            for (final o in oauth)
              if (o is Map && _str(o['client_id']).isNotEmpty)
                _str(o['client_id'])
          ]
        : <String>[];

    if (projectId.isEmpty ||
        projectNumber.isEmpty ||
        appId.isEmpty ||
        package.isEmpty ||
        apiKey.isEmpty) {
      issues.add(const ConfigIssue.error('firebase_file_incomplete',
          'a google-services.json client entry lacks the project id/number, app id, package name or API key'));
      continue;
    }
    apps.add(FirebaseAppRegistration(
      platform: FirebasePlatformKind.android,
      projectId: projectId,
      projectNumber: projectNumber,
      appId: appId,
      apiKey: apiKey,
      applicationId: package,
      storageBucket: bucket.isEmpty ? null : bucket,
      oauthClientIds: oauthIds,
    ));
  }
  if (apps.isEmpty && issues.isEmpty) {
    issues.add(const ConfigIssue.error('firebase_file_incomplete',
        'google-services.json has no client entries'));
  }
  return FirebaseParseResult(apps, issues);
}

/// Parses an iOS `GoogleService-Info.plist` (XML property list). Never throws.
FirebaseParseResult parseGoogleServiceInfoPlist(String text) {
  if (_serverSideSecret.hasMatch(text)) {
    return const FirebaseParseResult([], [_adminCredentials]);
  }
  final plist = _readPlist(text);
  if (plist == null) {
    return const FirebaseParseResult([], [
      ConfigIssue.error('firebase_file_unreadable',
          'GoogleService-Info.plist is not a well-formed XML property list')
    ]);
  }
  if (plist.duplicates.isNotEmpty) {
    return FirebaseParseResult(const [], [
      ConfigIssue.error(
          'firebase_plist_duplicate_key',
          'GoogleService-Info.plist names the key "${safeEcho(plist.duplicates.first)}" '
              'more than once at its top level; readers disagree about which one wins')
    ]);
  }
  final values = plist.values;
  final projectId = values['PROJECT_ID'] ?? '';
  final projectNumber = values['GCM_SENDER_ID'] ?? '';
  final appId = values['GOOGLE_APP_ID'] ?? '';
  final bundle = values['BUNDLE_ID'] ?? '';
  final apiKey = values['API_KEY'] ?? '';
  if (projectId.isEmpty ||
      projectNumber.isEmpty ||
      appId.isEmpty ||
      bundle.isEmpty ||
      apiKey.isEmpty) {
    return const FirebaseParseResult([], [
      ConfigIssue.error('firebase_file_incomplete',
          'GoogleService-Info.plist lacks PROJECT_ID, GCM_SENDER_ID, GOOGLE_APP_ID, BUNDLE_ID or API_KEY')
    ]);
  }
  return FirebaseParseResult([
    FirebaseAppRegistration(
      platform: FirebasePlatformKind.ios,
      projectId: projectId,
      projectNumber: projectNumber,
      appId: appId,
      apiKey: apiKey,
      applicationId: bundle,
      storageBucket: values['STORAGE_BUCKET'],
      oauthClientIds: [
        if ((values['CLIENT_ID'] ?? '').isNotEmpty) values['CLIENT_ID']!
      ],
    )
  ], const []);
}

String _str(Object? value) => value is String ? value.trim() : '';

/// The string values of the TOP-LEVEL dictionary of an XML property list, as a
/// real reader (plistlib, which FirebaseCore's loader agrees with) sees them.
class _Plist {
  _Plist(this.values, this.duplicates);
  final Map<String, String> values;

  /// Top-level keys that occur more than once.
  final Set<String> duplicates;
}

final RegExp _plistTag = RegExp(r'<(/?)([A-Za-z_][A-Za-z0-9_.:-]*)'
    r'((?:\s+[A-Za-z_][A-Za-z0-9_.:-]*\s*=\s*(?:"[^"]*"|'
    "'[^']*'"
    r'))*)'
    r'\s*(/?)>');
final RegExp _plistEntity =
    RegExp(r'&(#x[0-9A-Fa-f]{1,6}|#[0-9]{1,7}|amp|lt|gt|quot|apos);');

/// Deepest element nesting accepted; a real file has four levels.
const int _plistMaxDepth = 64;

/// Reads [text] as an XML property list, or returns null when it is not
/// well-formed. Comments, processing instructions and the DOCTYPE are skipped;
/// a CDATA section is text where text counts (inside a `key` or `string`) and
/// ignored elsewhere; entity references are decoded and an unknown one (all a
/// DOCTYPE could define) refuses the file; markup inside a `key` or `string` is
/// refused. Only `key`/`string` pairs directly inside the top-level `dict` are
/// returned, so nothing hidden in a comment, a nested dictionary or an array can
/// stand in for them. Linear in the size of [text]; never throws.
_Plist? _readPlist(String text) {
  final values = <String, String>{};
  final duplicates = <String>{};
  final stack = <String>[];
  final buffer = StringBuffer();
  var sawRoot = false;
  var closedRoot = false;
  var topDicts = 0;
  String? pendingKey;
  String? stringFor;
  var i = 0;

  bool inLeaf() =>
      stack.isNotEmpty && (stack.last == 'key' || stack.last == 'string');
  bool atTop() =>
      stack.length == 2 && stack[0] == 'plist' && stack[1] == 'dict';
  void store(String key, String value) {
    if (values.containsKey(key)) duplicates.add(key);
    values[key] = value;
  }

  while (i < text.length) {
    final lt = text.indexOf('<', i);
    final chunkEnd = lt < 0 ? text.length : lt;
    if (chunkEnd > i && inLeaf()) {
      final decoded = _decodeEntities(text.substring(i, chunkEnd));
      if (decoded == null) return null;
      buffer.write(decoded);
    }
    if (lt < 0) break;
    if (text.startsWith('<!--', lt)) {
      final end = text.indexOf('-->', lt + 4);
      if (end < 0) return null;
      i = end + 3;
    } else if (text.startsWith('<![CDATA[', lt)) {
      final end = text.indexOf(']]>', lt + 9);
      if (end < 0) return null;
      if (inLeaf()) buffer.write(text.substring(lt + 9, end));
      i = end + 3;
    } else if (text.startsWith('<?', lt)) {
      final end = text.indexOf('?>', lt + 2);
      if (end < 0) return null;
      i = end + 2;
    } else if (text.startsWith('<!DOCTYPE', lt)) {
      if (sawRoot) return null;
      final end = _skipDoctype(text, lt);
      if (end == null) return null;
      i = end;
    } else {
      final tag = _plistTag.matchAsPrefix(text, lt);
      if (tag == null) return null;
      i = tag.end;
      final closing = tag.group(1) == '/';
      final name = tag.group(2)!;
      final selfClosing = tag.group(4) == '/';
      if (closing) {
        if (selfClosing || (tag.group(3) ?? '').trim().isNotEmpty) return null;
        if (stack.isEmpty || stack.last != name) return null;
        stack.removeLast();
        if (name == 'key' && atTop()) {
          pendingKey = buffer.toString().trim();
        } else if (name == 'string' && atTop()) {
          final key = stringFor;
          stringFor = null;
          if (key != null) store(key, buffer.toString().trim());
        }
        if (name == 'key' || name == 'string') buffer.clear();
        if (stack.isEmpty) closedRoot = true;
        continue;
      }
      if (closedRoot || inLeaf()) return null;
      if (stack.isEmpty) {
        if (name != 'plist') return null;
        sawRoot = true;
      } else if (stack.length == 1) {
        // the top-level dictionary is the first and only child of the root
        if (name != 'dict' || ++topDicts > 1) return null;
      } else if (atTop()) {
        if (name == 'key') {
          pendingKey = null;
          if (selfClosing) pendingKey = '';
        } else {
          stringFor = name == 'string' ? pendingKey : null;
          pendingKey = null;
          if (selfClosing && name == 'string' && stringFor != null) {
            store(stringFor, '');
            stringFor = null;
          }
        }
      }
      if (stack.length >= _plistMaxDepth) return null;
      if (!selfClosing) {
        stack.add(name);
        if (name == 'key' || name == 'string') buffer.clear();
      } else if (stack.isEmpty) {
        // a self-closing root (<plist/>) is a complete, empty document
        closedRoot = true;
      }
    }
  }
  if (!sawRoot || stack.isNotEmpty) return null;
  return _Plist(values, duplicates);
}

/// The end of the DOCTYPE declaration that starts at [start], or null when it
/// is not terminated. Quoted strings, comments and the internal subset
/// (`[ ... ]`) may hold a `>`.
int? _skipDoctype(String text, int start) {
  var i = start + '<!DOCTYPE'.length;
  var subset = false;
  while (i < text.length) {
    if (text.startsWith('<!--', i)) {
      final end = text.indexOf('-->', i + 4);
      if (end < 0) return null;
      i = end + 3;
      continue;
    }
    final c = text.codeUnitAt(i);
    if (c == 0x22 || c == 0x27) {
      final end = text.indexOf(String.fromCharCode(c), i + 1);
      if (end < 0) return null;
      i = end + 1;
      continue;
    }
    if (c == 0x5B) {
      subset = true;
    } else if (c == 0x5D) {
      subset = false;
    } else if (c == 0x3E && !subset) {
      return i + 1;
    }
    i++;
  }
  return null;
}

/// [chunk] with the five predefined entities and numeric character references
/// decoded, or null for any other `&` (a DOCTYPE-defined entity, a stray
/// ampersand) or a character XML cannot hold.
String? _decodeEntities(String chunk) {
  if (!chunk.contains('&')) return chunk;
  var bad = false;
  var references = 0;
  final out = chunk.replaceAllMapped(_plistEntity, (m) {
    references++;
    final ref = m.group(1)!;
    switch (ref) {
      case 'amp':
        return '&';
      case 'lt':
        return '<';
      case 'gt':
        return '>';
      case 'quot':
        return '"';
      case 'apos':
        return "'";
    }
    final code = ref.startsWith('#x')
        ? int.parse(ref.substring(2), radix: 16)
        : int.parse(ref.substring(1));
    final ok = code == 0x9 ||
        code == 0xA ||
        code == 0xD ||
        (code >= 0x20 && code <= 0xD7FF) ||
        (code >= 0xE000 && code <= 0xFFFD) ||
        (code >= 0x10000 && code <= 0x10FFFF);
    if (!ok) {
      bad = true;
      return '';
    }
    return String.fromCharCode(code);
  });
  // Every "&" of the input must have started a reference.
  final ampersands = '&'.allMatches(chunk).length;
  return bad || ampersands != references ? null : out;
}

/// Checks that one merchant's Firebase client files are internally consistent
/// and match the merchant's native identifiers, so a build can never carry
/// another merchant's (or a retired legacy) Firebase project (D-019).
///
/// [release] makes a missing platform file and a Google Sign-In client id from
/// another project errors instead of warnings. [forbiddenProjectIds] lists
/// projects that must not appear (other merchants', retired legacy ones).
FirebaseCheck checkFirebaseFiles({
  String? androidGoogleServicesJson,
  String? iosGoogleServiceInfoPlist,
  required String expectedProjectId,
  required String androidApplicationId,
  required String iosBundleId,
  String googleServerClientId = '',
  Set<String> forbiddenProjectIds = const <String>{},
  bool release = false,
  String? expectedAndroidAppId,
  String? expectedIosAppId,
  String? expectedMessagingSenderId,
  String? expectedAndroidApiKey,
  String? expectedIosApiKey,
  String? expectedStorageBucket,
  String? expectedAndroidClientId,
  String? expectedIosClientId,
}) {
  final issues = <ConfigIssue>[];

  FirebaseAppRegistration? pick(
    String? text,
    FirebasePlatformKind kind,
    String wantedId,
  ) {
    final label = kind == FirebasePlatformKind.android ? 'android' : 'ios';
    if (text == null) {
      final missing = ConfigIssue(
        release ? ConfigSeverity.error : ConfigSeverity.warning,
        'firebase_${label}_file_missing',
        kind == FirebasePlatformKind.android
            ? 'no google-services.json was provided'
            : 'no GoogleService-Info.plist was provided',
      );
      issues.add(missing);
      return null;
    }
    final parsed = kind == FirebasePlatformKind.android
        ? parseGoogleServicesJson(text)
        : parseGoogleServiceInfoPlist(text);
    issues.addAll(parsed.issues);
    if (parsed.registrations.isEmpty) return null;
    for (final app in parsed.registrations) {
      if (app.applicationId == wantedId) return app;
    }
    // The ids come from the file and from the build's inputs: capped and
    // redacted before they enter a message (the file is untrusted text).
    const shownMax = 5;
    final found = [
      for (final a in parsed.registrations.take(shownMax))
        safeEcho(a.applicationId)
    ].join(', ');
    final more = parsed.registrations.length - shownMax;
    issues.add(ConfigIssue.error(
        kind == FirebasePlatformKind.android
            ? 'firebase_android_package_mismatch'
            : 'firebase_ios_bundle_mismatch',
        'the ${kind == FirebasePlatformKind.android ? 'google-services.json' : 'GoogleService-Info.plist'} '
        'registers "$found"${more > 0 ? ' and $more more' : ''} but this build is "${safeEcho(wantedId)}"; it belongs to another application'));
    return null;
  }

  final android = pick(androidGoogleServicesJson, FirebasePlatformKind.android,
      androidApplicationId);
  final ios =
      pick(iosGoogleServiceInfoPlist, FirebasePlatformKind.ios, iosBundleId);

  for (final app in [android, ios].whereType<FirebaseAppRegistration>()) {
    final label =
        app.platform == FirebasePlatformKind.android ? 'Android' : 'iOS';
    if (app.projectId != expectedProjectId) {
      issues.add(ConfigIssue.error('firebase_project_id_mismatch',
          'the $label file is for Firebase project "${safeEcho(app.projectId)}" but FIREBASE_PROJECT_ID is "${safeEcho(expectedProjectId)}"',
          field: 'FIREBASE_PROJECT_ID'));
    }
    if (forbiddenProjectIds.contains(app.projectId)) {
      issues.add(ConfigIssue.error('firebase_project_forbidden',
          'the $label file uses Firebase project "${safeEcho(app.projectId)}", which must not be used by this merchant'));
    }
    final m = _appId.firstMatch(app.appId);
    if (m == null) {
      issues.add(ConfigIssue.error('firebase_app_id_invalid',
          'the $label app id is not of the form 1:<project number>:<platform>:<hash>'));
    } else {
      if (m.group(1) != app.projectNumber) {
        issues.add(ConfigIssue.error('firebase_app_id_project_mismatch',
            'the $label app id belongs to project number ${_mask(m.group(1)!)} but the file says ${_mask(app.projectNumber)}'));
      }
      if (m.group(2) !=
          (app.platform == FirebasePlatformKind.android ? 'android' : 'ios')) {
        issues.add(ConfigIssue.error('firebase_app_id_platform_mismatch',
            'the $label app id is registered for the "${m.group(2)}" platform'));
      }
    }
    if (!_apiKey.hasMatch(app.apiKey)) {
      issues.add(ConfigIssue.error('firebase_api_key_invalid',
          'the $label API key is not a Google API key (AIza… 39 characters)'));
    }
    if ([app.projectId, app.appId, app.apiKey, app.applicationId]
        .any(_placeholder.hasMatch)) {
      issues.add(ConfigIssue.error('firebase_placeholder',
          'the $label file still carries a template placeholder'));
    }
  }

  // The Dart-side options (build defines) must describe the same Firebase
  // apps as the native files, or push, sign-in and analytics would talk to
  // different projects depending on the layer.
  void expectEqual(String? expected, String actual, String what) {
    if (expected != null && expected != actual) {
      final issue = ConfigIssue.error(
          'firebase_defines_differ_from_files',
          '$what in the build defines differs from the Firebase file '
              '(defines: ${_mask(expected)}, file: ${_mask(actual)}); both must describe the same app',
          field: what);
      // The same value is checked against both platform files.
      if (!issues
          .any((i) => i.code == issue.code && i.message == issue.message)) {
        issues.add(issue);
      }
    }
  }

  if (android != null) {
    expectEqual(expectedAndroidAppId, android.appId, 'FIREBASE_ANDROID_APP_ID');
    expectEqual(expectedMessagingSenderId, android.projectNumber,
        'FIREBASE_MESSAGING_SENDER_ID');
    expectEqual(
        expectedAndroidApiKey, android.apiKey, 'FIREBASE_ANDROID_API_KEY');
  }
  if (ios != null) {
    expectEqual(expectedIosAppId, ios.appId, 'FIREBASE_IOS_APP_ID');
    expectEqual(expectedMessagingSenderId, ios.projectNumber,
        'FIREBASE_MESSAGING_SENDER_ID');
    expectEqual(expectedIosApiKey, ios.apiKey, 'FIREBASE_IOS_API_KEY');
    // The plist names the iOS OAuth client; the define must be that one (an
    // empty define means "none" and is a choice).
    if (ios.oauthClientIds.isNotEmpty &&
        (expectedIosClientId?.isNotEmpty ?? false)) {
      expectEqual(expectedIosClientId, ios.oauthClientIds.first,
          'FIREBASE_IOS_CLIENT_ID');
    }
  }
  for (final app in [android, ios].whereType<FirebaseAppRegistration>()) {
    final bucket = app.storageBucket;
    if (bucket != null) {
      expectEqual(expectedStorageBucket, bucket, 'FIREBASE_STORAGE_BUCKET');
    }
  }
  // An OAuth client id starts with its project number. An empty define is a
  // choice (no such client); a value from another project is the legacy shop's
  // (or another merchant's) client compiled into this binary.
  final clientReference = android ?? ios;
  if (clientReference != null) {
    void expectSameProject(String? clientId, String what) {
      if (clientId == null || clientId.isEmpty) return;
      final number = clientId.split('-').first;
      if (number != clientReference.projectNumber) {
        issues.add(ConfigIssue.error(
            'firebase_defines_differ_from_files',
            '$what in the build defines belongs to project number ${_mask(number)} '
                'but the Firebase files are for ${_mask(clientReference.projectNumber)}; both must describe the same app',
            field: what));
      }
    }

    expectSameProject(expectedAndroidClientId, 'FIREBASE_ANDROID_CLIENT_ID');
    expectSameProject(expectedIosClientId, 'FIREBASE_IOS_CLIENT_ID');
  }

  if (android != null && ios != null) {
    if (android.projectId != ios.projectId ||
        android.projectNumber != ios.projectNumber) {
      issues.add(ConfigIssue.error(
          'firebase_platform_projects_differ',
          'the Android and iOS files belong to different Firebase projects '
              '("${safeEcho(android.projectId)}" / "${safeEcho(ios.projectId)}"); one merchant uses one project for both platforms'));
    }
  }

  final reference = android ?? ios;
  if (googleServerClientId.isNotEmpty && reference != null) {
    final number = googleServerClientId.split('-').first;
    if (number != reference.projectNumber) {
      issues.add(ConfigIssue(
        release ? ConfigSeverity.error : ConfigSeverity.warning,
        'google_server_client_id_project_mismatch',
        'GOOGLE_SERVER_CLIENT_ID belongs to project number ${_mask(number)} but the Firebase files are for ${_mask(reference.projectNumber)}; '
            'Google Sign-In would authenticate against another project',
        field: 'GOOGLE_SERVER_CLIENT_ID',
      ));
    }
  }

  return FirebaseCheck(android: android, ios: ios, issues: issues);
}
