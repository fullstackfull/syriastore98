import 'dart:convert';

import 'config_issue.dart';
import 'safe_echo.dart';
import 'secret_shapes.dart';

export 'secret_shapes.dart' show looksLikeSecretValue;

/// The non-secret publishing identity of one merchant (owner decision D-020):
/// the merchant publishes with their **own** Google Play and Apple Developer
/// accounts, and this document only names that identity so a build can be
/// checked against it.
///
/// What it holds: the Android upload-key *alias* and upload-certificate
/// SHA-256 fingerprint (both public), the Apple Team ID, the provisioning
/// profile *name*, the push environment and **references** (`secret:<name>`)
/// to secrets that live in a build runner's secret store.
///
/// What it must never hold, and refuses: passwords, keystores, certificates,
/// provisioning profiles, App Store Connect or service-account keys, an Apple
/// ID password, and the Google-managed Play app-signing key (Google keeps it;
/// nobody else needs it). A refusal never echoes the offending value.
///
/// Pure Dart (no Flutter imports) so `tool/validate_build_config.dart` can use
/// it. Nothing here reads a file, signs anything or talks to a store.
class AndroidPublishing {
  const AndroidPublishing({
    this.applicationId,
    this.uploadKeyAlias,
    this.uploadCertificateSha256,
    this.uploadKeystoreRef,
  });

  final String? applicationId;
  final String? uploadKeyAlias;

  /// Upper-case, colon-separated (`AA:BB:...`), 32 groups.
  final String? uploadCertificateSha256;

  /// `secret:<name>`; the keystore and its passwords are never in this file.
  final String? uploadKeystoreRef;
}

class IosPublishing {
  const IosPublishing({
    this.bundleId,
    this.teamId,
    this.provisioningProfileName,
    this.pushEnvironment,
    this.signingRef,
  });

  final String? bundleId;
  final String? teamId;
  final String? provisioningProfileName;

  /// `development` or `production` (the `aps-environment` entitlement).
  final String? pushEnvironment;

  /// `secret:<name>`; certificates and profiles are never in this file.
  final String? signingRef;
}

class PublishingIdentity {
  const PublishingIdentity({this.android, this.ios});

  static const PublishingIdentity empty = PublishingIdentity();

  final AndroidPublishing? android;
  final IosPublishing? ios;
}

class PublishingReport {
  const PublishingReport({required this.identity, required this.issues});

  /// Only the values that passed validation.
  final PublishingIdentity identity;
  final List<ConfigIssue> issues;
}

const _androidKeys = <String>{
  'application_id',
  'upload_key_alias',
  'upload_certificate_sha256',
  'upload_keystore_ref',
};
const _iosKeys = <String>{
  'bundle_id',
  'team_id',
  'provisioning_profile_name',
  'push_environment',
  'signing_ref',
};
const _topKeys = <String>{r'$comment', 'schema', 'android', 'ios'};

/// Validates the text of a publishing-identity document.
///
/// [androidApplicationId] and [iosBundleId] are the build's own identifiers
/// (`ANDROID_APPLICATION_ID`, `IOS_BUNDLE_ID`); a document naming different
/// ones belongs to another application. With [release] (store builds) the
/// upload-key alias and the Team ID are required, unknown fields are errors and
/// the push environment must be `production`. With [required] a missing
/// document is an error.
PublishingReport checkPublishingIdentity(
  String? jsonText, {
  required String androidApplicationId,
  required String iosBundleId,
  bool release = false,
  bool required = false,
}) {
  final issues = <ConfigIssue>[];

  if (jsonText == null) {
    if (required) {
      issues.add(const ConfigIssue.error(
          'publishing_identity_required',
          'a merchant build needs the publishing identity document '
              '(Android upload-key alias, Apple Team ID; identifiers only)'));
    }
    return PublishingReport(identity: PublishingIdentity.empty, issues: issues);
  }

  final Object? decoded;
  try {
    decoded = jsonDecode(jsonText);
  } on FormatException {
    return _unreadable(issues);
  }
  if (decoded is! Map) return _unreadable(issues);
  final doc = decoded.map((k, v) => MapEntry(k.toString(), v));

  _scanForInlineSecrets(doc, '', issues);
  _checkKeys(doc, _topKeys, '', release, issues);

  final schema = doc['schema'];
  if (doc.containsKey('schema') && schema != 1) {
    issues.add(const ConfigIssue.error(
        'publishing_schema_unsupported', 'only "schema": 1 is understood',
        field: 'schema'));
  }

  final android = _section(doc, 'android', issues);
  final ios = _section(doc, 'ios', issues);
  if (android == null && ios == null && !_hasBadSection(issues)) {
    if (required) {
      issues.add(const ConfigIssue.error('publishing_identity_empty',
          'the publishing identity names neither an android nor an ios section'));
    }
  } else if (required) {
    if (android == null && !_hasBadSection(issues)) {
      issues.add(const ConfigIssue.warning(
          'publishing_android_missing',
          'no android section: an Android build cannot be checked against '
              'the merchant\'s upload key',
          field: 'android'));
    }
    if (ios == null && !_hasBadSection(issues)) {
      issues.add(const ConfigIssue.warning(
          'publishing_ios_missing',
          'no ios section: an iOS build cannot be checked against the '
              'merchant\'s Apple team',
          field: 'ios'));
    }
  }

  final androidResult = android == null
      ? null
      : _android(android, androidApplicationId, release, issues);
  final iosResult =
      ios == null ? null : _ios(ios, iosBundleId, release, issues);

  return PublishingReport(
    identity: PublishingIdentity(android: androidResult, ios: iosResult),
    issues: issues,
  );
}

PublishingReport _unreadable(List<ConfigIssue> issues) {
  issues.add(const ConfigIssue.error(
      'publishing_unreadable', 'the publishing identity is not a JSON object'));
  return PublishingReport(identity: PublishingIdentity.empty, issues: issues);
}

bool _hasBadSection(List<ConfigIssue> issues) =>
    issues.any((i) => i.code == 'publishing_section_invalid');

Map<String, Object?>? _section(
    Map<String, Object?> doc, String name, List<ConfigIssue> issues) {
  if (!doc.containsKey(name)) return null;
  final value = doc[name];
  if (value is! Map) {
    issues.add(ConfigIssue.error(
        'publishing_section_invalid', '"$name" must be a JSON object',
        field: name));
    return null;
  }
  return value.map((k, v) => MapEntry(k.toString(), v));
}

// ---------------------------------------------------------------- Android

AndroidPublishing _android(Map<String, Object?> section, String expectedId,
    bool release, List<ConfigIssue> issues) {
  _checkKeys(section, _androidKeys, 'android.', release, issues);

  final applicationId = _string(section, 'android', 'application_id', issues);
  if (applicationId != null && applicationId != expectedId) {
    issues.add(ConfigIssue.error(
        'publishing_android_application_id_mismatch',
        'android.application_id (${safeEcho(applicationId)}) is not ANDROID_APPLICATION_ID '
            '(${safeEcho(expectedId)}): this document belongs to another application',
        field: 'android.application_id'));
  }

  String? alias = _string(section, 'android', 'upload_key_alias', issues);
  if (alias == null && !section.containsKey('upload_key_alias') && release) {
    issues.add(const ConfigIssue.error(
        'publishing_android_alias_missing',
        'a store build needs the merchant\'s upload-key alias '
            '(the alias is public; the keystore and passwords are not)',
        field: 'android.upload_key_alias'));
  }
  if (alias != null) {
    if (_isPlaceholder(alias)) {
      issues.add(const ConfigIssue.error('publishing_placeholder',
          'android.upload_key_alias still holds placeholder text',
          field: 'android.upload_key_alias'));
      alias = null;
    } else if (!RegExp(r'^[A-Za-z0-9._-]{1,64}$').hasMatch(alias)) {
      issues.add(const ConfigIssue.error('publishing_android_alias_invalid',
          'android.upload_key_alias must be 1-64 letters, digits, ".", "_" or "-"',
          field: 'android.upload_key_alias'));
      alias = null;
    }
  }

  String? fingerprint;
  final rawFingerprint =
      _string(section, 'android', 'upload_certificate_sha256', issues);
  if (rawFingerprint == null) {
    if (!section.containsKey('upload_certificate_sha256')) {
      issues.add(const ConfigIssue.warning(
          'publishing_android_fingerprint_missing',
          'no upload-certificate SHA-256 fingerprint: a pipeline cannot check '
              'that the keystore it was handed is the one Google Play expects',
          field: 'android.upload_certificate_sha256'));
    }
  } else {
    final hex = rawFingerprint.replaceAll(RegExp(r'[\s:-]'), '').toUpperCase();
    if (RegExp(r'^[0-9A-F]{40}$').hasMatch(hex)) {
      issues.add(const ConfigIssue.error(
          'publishing_android_fingerprint_sha1',
          'the fingerprint is a SHA-1 (40 hex digits); Google Play and this '
              'project use the SHA-256 of the upload certificate',
          field: 'android.upload_certificate_sha256'));
    } else if (!RegExp(r'^[0-9A-F]{64}$').hasMatch(hex) ||
        RegExp(r'^0+$').hasMatch(hex)) {
      issues.add(const ConfigIssue.error(
          'publishing_android_fingerprint_invalid',
          'the upload-certificate fingerprint must be 64 hex digits '
              '(SHA-256, optionally colon-separated) and not all zeros',
          field: 'android.upload_certificate_sha256'));
    } else {
      fingerprint = [
        for (var i = 0; i < 64; i += 2) hex.substring(i, i + 2),
      ].join(':');
    }
  }

  final keystoreRef =
      _secretRef(section, 'android', 'upload_keystore_ref', issues);

  return AndroidPublishing(
    applicationId: applicationId,
    uploadKeyAlias: alias,
    uploadCertificateSha256: fingerprint,
    uploadKeystoreRef: keystoreRef,
  );
}

// -------------------------------------------------------------------- iOS

IosPublishing _ios(Map<String, Object?> section, String expectedId,
    bool release, List<ConfigIssue> issues) {
  _checkKeys(section, _iosKeys, 'ios.', release, issues);

  final bundleId = _string(section, 'ios', 'bundle_id', issues);
  if (bundleId != null && bundleId != expectedId) {
    issues.add(ConfigIssue.error(
        'publishing_ios_bundle_id_mismatch',
        'ios.bundle_id (${safeEcho(bundleId)}) is not IOS_BUNDLE_ID (${safeEcho(expectedId)}): '
            'this document belongs to another application',
        field: 'ios.bundle_id'));
  }

  String? teamId = _string(section, 'ios', 'team_id', issues);
  if (teamId == null && !section.containsKey('team_id') && release) {
    issues.add(const ConfigIssue.error(
        'publishing_ios_team_id_missing',
        'a store build needs the merchant\'s Apple Team ID (ten characters, '
            'public; never an Apple ID password)',
        field: 'ios.team_id'));
  }
  if (teamId != null) {
    // A Team ID is ten arbitrary characters, so a run of one character
    // (XXXXXXXXXX, 0000000000) or a keyboard walk is a stand-in, not an ID.
    if (_isPlaceholder(teamId) ||
        RegExp(r'^(.)\1+$').hasMatch(teamId) ||
        const {'ABCDE12345', '1234567890'}.contains(teamId)) {
      issues.add(const ConfigIssue.error(
          'publishing_placeholder', 'ios.team_id still holds placeholder text',
          field: 'ios.team_id'));
      teamId = null;
    } else if (!RegExp(r'^[A-Z0-9]{10}$').hasMatch(teamId)) {
      issues.add(const ConfigIssue.error('publishing_ios_team_id_invalid',
          'ios.team_id must be exactly ten upper-case letters or digits',
          field: 'ios.team_id'));
      teamId = null;
    }
  }

  String? profile =
      _string(section, 'ios', 'provisioning_profile_name', issues);
  if (profile != null) {
    if (_isPlaceholder(profile)) {
      issues.add(const ConfigIssue.error('publishing_placeholder',
          'ios.provisioning_profile_name still holds placeholder text',
          field: 'ios.provisioning_profile_name'));
      profile = null;
    } else if (!RegExp(r'^[^<>&"\x00-\x1F]{1,100}$').hasMatch(profile)) {
      issues.add(const ConfigIssue.error(
          'publishing_ios_profile_name_invalid',
          'ios.provisioning_profile_name must be 1-100 characters without '
              '< > & " or control characters (it is written into a plist)',
          field: 'ios.provisioning_profile_name'));
      profile = null;
    }
  }

  String? push = _string(section, 'ios', 'push_environment', issues);
  if (push != null) {
    if (push != 'development' && push != 'production') {
      issues.add(const ConfigIssue.error(
          'publishing_ios_push_environment_invalid',
          'ios.push_environment must be "development" or "production"',
          field: 'ios.push_environment'));
      push = null;
    } else if (push == 'development') {
      issues.add(ConfigIssue(
          release ? ConfigSeverity.error : ConfigSeverity.warning,
          'publishing_ios_push_not_production',
          'ios.push_environment is "development": App Store builds need the '
              '"production" aps-environment entitlement (OI-013)',
          field: 'ios.push_environment'));
    }
  } else if (release && !section.containsKey('push_environment')) {
    issues.add(const ConfigIssue.warning(
        'publishing_ios_push_environment_missing',
        'ios.push_environment is not stated; a store build needs "production"',
        field: 'ios.push_environment'));
  }

  final signingRef = _secretRef(section, 'ios', 'signing_ref', issues);

  return IosPublishing(
    bundleId: bundleId,
    teamId: teamId,
    provisioningProfileName: profile,
    pushEnvironment: push,
    signingRef: signingRef,
  );
}

// ---------------------------------------------------------------- helpers

/// A required-type string, or null (and an issue when it is present but not a
/// string).
String? _string(Map<String, Object?> section, String sectionName, String key,
    List<ConfigIssue> issues) {
  if (!section.containsKey(key)) return null;
  final value = section[key];
  if (value is String) return value;
  issues.add(ConfigIssue.error(
      'publishing_value_invalid', '$sectionName.$key must be a string',
      field: '$sectionName.$key'));
  return null;
}

/// `secret:<name>`: a name in the runner's secret store, never a path, an
/// environment value or the secret itself.
String? _secretRef(Map<String, Object?> section, String sectionName, String key,
    List<ConfigIssue> issues) {
  final value = _string(section, sectionName, key, issues);
  if (value == null) return null;
  final ok =
      RegExp(r'^secret:[A-Za-z0-9][A-Za-z0-9_./-]{0,127}$').hasMatch(value) &&
          !value.contains('..');
  if (!ok) {
    issues.add(ConfigIssue.error(
        'publishing_secret_ref_invalid',
        '$sectionName.$key must be a reference of the form "secret:<name>" '
            '(a name in the build runner\'s secret store, not a path or a value)',
        field: '$sectionName.$key'));
    return null;
  }
  return value;
}

bool _isPlaceholder(String value) {
  final v = value.trim();
  if (v.isEmpty) return false;
  if (RegExp(r'[<>]|__').hasMatch(v)) return true;
  return RegExp(
          r'^(changeme|change-me|todo|tbd|fixme|example|placeholder|your[-_ ].*|.*[-_ ]here)$',
          caseSensitive: false)
      .hasMatch(v);
}

/// Classifies a field that is not part of the schema. Secret-looking and
/// Google-managed-key names are always errors; anything else is an unknown
/// field (a warning, an error in a release build).
void _checkKeys(Map<String, Object?> map, Set<String> known, String prefix,
    bool release, List<ConfigIssue> issues) {
  for (final key in map.keys) {
    if (known.contains(key)) continue;
    final path = '$prefix${safeEcho(key)}';
    final secret = _secretNameIssue(key, path);
    if (secret != null) {
      issues.add(secret);
    } else {
      issues.add(ConfigIssue(
          release ? ConfigSeverity.error : ConfigSeverity.warning,
          'publishing_unknown_key',
          '"$path" is not a field of the publishing identity',
          field: path));
    }
    // A container the schema does not know can hide a secret-named field.
    _checkNestedNames(map[key], path, issues);
  }
}

/// The error for a field name that asks for secret material or for Google's
/// app-signing key, or null for any other name.
ConfigIssue? _secretNameIssue(String key, String path) {
  final norm = key.toLowerCase().replaceAll(RegExp(r'[^a-z0-9]'), '');
  if (RegExp(r'(appsigning|playappsigning|googlesigning|googlemanaged)')
      .hasMatch(norm)) {
    return ConfigIssue.error(
        'publishing_google_managed_key',
        '"$path": Google keeps the Play app-signing key and nobody else '
            'needs it; only the merchant\'s upload key is ever involved',
        field: path);
  }
  if (RegExp(r'(apple.*(password|passwd)|appspecificpassword)')
      .hasMatch(norm)) {
    return ConfigIssue.error(
        'publishing_secret_field',
        '"$path": an Apple ID password is never requested or stored; use '
            'the merchant\'s own signing or a limited App Store Connect API '
            'key held in the runner\'s secret store',
        field: path);
  }
  if (RegExp(
          r'(password|passwd|passphrase|privatekey|secret|token|credential|serviceaccount|p12|p8|jks|base64|mobileprovision|pem)')
      .hasMatch(norm)) {
    return ConfigIssue.error(
        'publishing_secret_field',
        '"$path" looks like a secret; this document holds identifiers and '
            '"secret:<name>" references only',
        field: path);
  }
  return null;
}

/// Applies [_secretNameIssue] to every field name below an unknown container,
/// at any depth (the container itself is already reported as unknown).
void _checkNestedNames(Object? node, String path, List<ConfigIssue> issues) {
  if (node is Map) {
    node.forEach((k, v) {
      final childPath = '$path.${safeEcho(k)}';
      final issue = _secretNameIssue(k.toString(), childPath);
      if (issue != null) issues.add(issue);
      _checkNestedNames(v, childPath, issues);
    });
  } else if (node is List) {
    for (var i = 0; i < node.length; i++) {
      _checkNestedNames(node[i], '$path[$i]', issues);
    }
  }
}

/// Walks the whole document, whatever its shape, and reports any string that
/// looks like secret material (armoured key, JWT, access token, long
/// base64 blob). The value is never quoted.
void _scanForInlineSecrets(
    Object? node, String path, List<ConfigIssue> issues) {
  if (node is Map) {
    node.forEach((k, v) => _scanForInlineSecrets(
        v, path.isEmpty ? safeEcho(k) : '$path.${safeEcho(k)}', issues));
  } else if (node is List) {
    for (var i = 0; i < node.length; i++) {
      _scanForInlineSecrets(node[i], '$path[$i]', issues);
    }
  } else if (node is String && looksLikeSecretValue(node)) {
    issues.add(ConfigIssue.error(
        'publishing_secret_value',
        '"$path" holds what looks like secret material (key, token or '
            'encoded file); reference it as "secret:<name>" instead',
        field: path));
  }
}
