import '../config/build_config_validator.dart';
import '../config/config_issue.dart';
import '../config/publishing_identity.dart';
import '../security/legacy_identity_scan.dart';
import 'firebase_client_config.dart';

/// Result of checking everything a merchant build is made of.
class MerchantBuildReport {
  const MerchantBuildReport({
    required this.defines,
    required this.issues,
    this.publishing = PublishingIdentity.empty,
  });
  final BuildDefinesReport defines;
  final List<ConfigIssue> issues;

  /// The validated, non-secret publishing identity (D-020), when one was given.
  final PublishingIdentity publishing;
}

/// One call for a pipeline (and `tool/validate_build_config.dart`): the build
/// defines with the rules of [validateBuildDefines], and, when the merchant's
/// Firebase client files are given, their consistency with those defines
/// ([checkFirebaseFiles]), and the merchant's publishing identity
/// ([checkPublishingIdentity]: identifiers and secret references only). With
/// [requireFirebaseFiles] / [requirePublishingIdentity] (merchant builds) a
/// missing file is an error.
///
/// Nothing is read from disk and nothing is printed here; secrets are never
/// echoed. The retired legacy Firebase projects are always refused.
MerchantBuildReport checkMerchantBuild({
  required Map<String, Object?> defines,
  bool release = false,
  bool requireStoreKey = false,
  bool requireFirebaseFiles = false,
  bool requirePublishingIdentity = false,
  String? pubspecVersion,
  bool requirePubspecVersion = false,
  String? androidGoogleServicesJson,
  String? iosGoogleServiceInfoPlist,
  String? publishingIdentityJson,
  Set<String> forbiddenProjectIds = const <String>{},
  LegacyIdentityDenylist? legacyDenylist,
}) {
  final report = validateBuildDefines(
    defines,
    release: release,
    requireStoreKey: requireStoreKey,
    pubspecVersion: pubspecVersion,
    requirePubspecVersion: requirePubspecVersion,
  );
  final issues = <ConfigIssue>[...report.issues];

  final provided =
      androidGoogleServicesJson != null || iosGoogleServiceInfoPlist != null;
  if (provided || requireFirebaseFiles) {
    String? explicit(String key) {
      final v = defines[key];
      return v is String || v is num || v is bool ? v.toString() : null;
    }

    final platform = report.config.platform;
    // A define that is left out is not compared (null): in a release build the
    // required ones are demanded by [validateBuildDefines], and the optional
    // ones (bucket, OAuth client ids) are empty by default, never another
    // project's value.
    final check = checkFirebaseFiles(
      androidGoogleServicesJson: androidGoogleServicesJson,
      iosGoogleServiceInfoPlist: iosGoogleServiceInfoPlist,
      expectedProjectId: platform.firebaseProjectId,
      androidApplicationId: platform.androidApplicationId,
      iosBundleId: platform.iosBundleId,
      googleServerClientId: report.config.googleServerClientId,
      forbiddenProjectIds: forbiddenProjectIds,
      release: release || requireFirebaseFiles,
      expectedAndroidAppId: explicit('FIREBASE_ANDROID_APP_ID'),
      expectedIosAppId: explicit('FIREBASE_IOS_APP_ID'),
      expectedMessagingSenderId: explicit('FIREBASE_MESSAGING_SENDER_ID'),
      expectedAndroidApiKey: explicit('FIREBASE_ANDROID_API_KEY'),
      expectedIosApiKey: explicit('FIREBASE_IOS_API_KEY'),
      expectedStorageBucket: explicit('FIREBASE_STORAGE_BUCKET'),
      expectedAndroidClientId: explicit('FIREBASE_ANDROID_CLIENT_ID'),
      expectedIosClientId: explicit('FIREBASE_IOS_CLIENT_ID'),
    );
    issues.addAll(check.issues);
  }

  var publishing = PublishingIdentity.empty;
  if (publishingIdentityJson != null || requirePublishingIdentity) {
    final platform = report.config.platform;
    final result = checkPublishingIdentity(
      publishingIdentityJson,
      androidApplicationId: platform.androidApplicationId,
      iosBundleId: platform.iosBundleId,
      release: release || requirePublishingIdentity,
      required: requirePublishingIdentity,
    );
    issues.addAll(result.issues);
    publishing = result.identity;
  }
  if (legacyDenylist != null && legacyDenylist.entries.isNotEmpty) {
    // Another check may have quoted a value from a file that turns out to be a
    // former merchant's (a mismatch message names the package it found): such
    // a message is withheld, so no log ever echoes a denylisted identifier.
    for (var i = 0; i < issues.length; i++) {
      final hits = legacyDenylist
          .scanText(issues[i].message)
          .where((h) => h.scope == 'hard')
          .map((h) => h.id)
          .toSet();
      if (hits.isNotEmpty) {
        issues[i] = ConfigIssue(
            issues[i].severity,
            issues[i].code,
            'message withheld: it quoted a former-merchant identifier '
            '(${hits.join(', ')})',
            field: issues[i].field);
      }
    }
    issues.addAll(_legacyIdentityIssues(legacyDenylist, {
      for (final e in defines.entries) 'define ${e.key}': '${e.value}',
      if (androidGoogleServicesJson != null)
        'the Android Firebase file': androidGoogleServicesJson,
      if (iosGoogleServiceInfoPlist != null)
        'the iOS Firebase file': iosGoogleServiceInfoPlist,
      if (publishingIdentityJson != null)
        'the publishing identity': publishingIdentityJson,
    }));
  }
  return MerchantBuildReport(
      defines: report, issues: issues, publishing: publishing);
}

/// A merchant build must not carry an identifier of a former merchant (owner
/// directive D-023). Only the entry id is reported, never the value.
List<ConfigIssue> _legacyIdentityIssues(
    LegacyIdentityDenylist denylist, Map<String, String> sources) {
  final issues = <ConfigIssue>[];
  sources.forEach((where, text) {
    final seen = <String>{};
    for (final hit in denylist.scanText(text)) {
      if (hit.scope == 'hard' && seen.add(hit.id)) {
        issues.add(ConfigIssue.error(
            'legacy_identity_present',
            'a former-merchant identifier (${hit.id}) is present in $where; '
                'a merchant build must carry only its own identity',
            field: where));
      }
    }
  });
  return issues;
}
