// Validates the build defines a pipeline is about to pass to `flutter build`.
//
//   dart run tool/validate_build_config.dart [--release] [--strict] \
//       [--firebase-android google-services.json] \
//       [--firebase-ios GoogleService-Info.plist] \
//       [--publishing publishing.json] \
//       [--forbid-project <firebase project id>]... \
//       [--pubspec pubspec.yaml] <defines.json>
//
//   --release   store-build rules: APP_ENV=production stated explicitly, no
//               unknown keys, no local/private API host (OI-030, BLD-2)
//   --strict    merchant build: STORE_KEY, both Firebase client files and the
//               publishing identity are required
//   --firebase-android / --firebase-ios
//               the merchant's own Firebase client files (D-019): they must
//               agree with each other, with FIREBASE_PROJECT_ID, the native
//               ids and the Firebase defines, and must hold no server-side
//               credentials. The retired legacy project is always refused.
//   --publishing
//               the merchant's non-secret publishing identity (D-020): Android
//               upload-key alias and certificate fingerprint, Apple Team ID,
//               secret *references* only. Passwords, keystores, certificates,
//               provisioning profiles, an Apple ID password and Google's
//               Play app-signing key are refused, and never echoed.
//   --forbid-project
//               another Firebase project id that this merchant must not use
//               (other merchants' projects); repeatable
//   --denylist  hashed denylist of a former merchant's identifiers (D-023);
//               default: tool/merchant_generator/legacy_identity_denylist.json
//               when present. A hit in any define or file is an error
//               (legacy_identity_present, reported by entry id only). Without
//               a denylist the check is skipped and a warning says so.
//   --pubspec   require APP_VERSION to equal the pubspec `version:` (default:
//               this repository's pubspec.yaml, wherever the tool is run from;
//               --release / --strict fail when the version cannot be read)
//
// Exit codes: 0 no errors · 1 errors found · 2 usage error or unreadable file.
// Output is one line per issue (code, field, message); defines are never
// printed except where a message quotes a non-secret value (URL, environment).
import 'dart:convert';
import 'dart:io';

import 'package:syriapharmacy/core/config/build_config_validator.dart'
    show readPubspecVersion;
import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/firebase/merchant_build_check.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';

void main(List<String> args) => exit(_run(args));

int _run(List<String> args) {
  var release = false;
  var strict = false;
  String? pubspecPath;
  String? file;
  String? androidFile;
  String? iosFile;
  String? publishingFile;
  String? denylistPath;
  final forbidden = <String>{};

  for (var i = 0; i < args.length; i++) {
    switch (args[i]) {
      case '--release':
        release = true;
      case '--strict':
        strict = true;
      case '--pubspec':
        if (i + 1 >= args.length) return _usage('--pubspec needs a path');
        pubspecPath = args[++i];
      case '--firebase-android':
        if (i + 1 >= args.length) {
          return _usage('--firebase-android needs a path');
        }
        androidFile = args[++i];
      case '--firebase-ios':
        if (i + 1 >= args.length) return _usage('--firebase-ios needs a path');
        iosFile = args[++i];
      case '--publishing':
        if (i + 1 >= args.length) return _usage('--publishing needs a path');
        publishingFile = args[++i];
      case '--denylist':
        if (i + 1 >= args.length) return _usage('--denylist needs a path');
        denylistPath = args[++i];
      case '--forbid-project':
        if (i + 1 >= args.length) {
          return _usage('--forbid-project needs a project id');
        }
        forbidden.add(args[++i]);
      default:
        if (args[i].startsWith('-')) return _usage('unknown option ${args[i]}');
        if (file != null) return _usage('only one defines file is accepted');
        file = args[i];
    }
  }
  if (file == null) return _usage('missing the defines JSON file');

  final Object? decoded;
  try {
    decoded = jsonDecode(File(file).readAsStringSync());
  } on FileSystemException {
    stderr.writeln('cannot read $file');
    return 2;
  } on FormatException {
    stderr.writeln('$file is not valid JSON');
    return 2;
  }
  if (decoded is! Map) {
    stderr.writeln('$file must contain a JSON object of defines');
    return 2;
  }

  // The repository's own pubspec, found from this script rather than from the
  // working directory, so the APP_VERSION comparison cannot be skipped by
  // running the tool from somewhere else.
  pubspecPath ??=
      File.fromUri(Platform.script.resolve('../pubspec.yaml')).existsSync()
          ? File.fromUri(Platform.script.resolve('../pubspec.yaml')).path
          : null;
  String? pubspecVersion;
  if (pubspecPath != null) {
    try {
      pubspecVersion = readPubspecVersion(File(pubspecPath).readAsStringSync());
    } on FileSystemException {
      stderr.writeln('cannot read $pubspecPath');
      return 2;
    }
  }

  String? androidText;
  String? iosText;
  String? publishingText;
  try {
    if (androidFile != null) {
      androidText = File(androidFile).readAsStringSync();
    }
    if (iosFile != null) {
      iosText = File(iosFile).readAsStringSync();
    }
    if (publishingFile != null) {
      publishingText = File(publishingFile).readAsStringSync();
    }
  } on FileSystemException catch (e) {
    stderr.writeln('cannot read ${e.path}');
    return 2;
  }

  // The hashed denylist of a former merchant's identifiers: the template
  // repository carries it, a generated export does not (the generator has
  // already scanned the export), so its absence is announced, not silent.
  LegacyIdentityDenylist? denylist;
  final denyFile = denylistPath != null
      ? File(denylistPath)
      : File.fromUri(Platform.script
          .resolve('merchant_generator/legacy_identity_denylist.json'));
  var denylistSkipped = false;
  if (denyFile.existsSync()) {
    try {
      denylist = LegacyIdentityDenylist.fromJson(
          jsonDecode(denyFile.readAsStringSync()));
    } on FormatException {
      stderr.writeln('the denylist ${denyFile.path} is malformed');
      return 2;
    }
  } else if (denylistPath != null) {
    stderr.writeln('cannot read ${denyFile.path}');
    return 2;
  } else {
    denylistSkipped = true;
  }

  final report = checkMerchantBuild(
    defines: decoded.map((k, v) => MapEntry(k.toString(), v)),
    release: release,
    requireStoreKey: strict,
    requireFirebaseFiles: strict,
    requirePublishingIdentity: strict,
    pubspecVersion: pubspecVersion,
    requirePubspecVersion: release || strict,
    androidGoogleServicesJson: androidText,
    iosGoogleServiceInfoPlist: iosText,
    publishingIdentityJson: publishingText,
    forbiddenProjectIds: forbidden,
    legacyDenylist: denylist,
  );

  for (final issue in report.issues) {
    stdout.writeln(issue);
  }
  if (denylistSkipped) {
    stdout.writeln(const ConfigIssue.warning(
        'legacy_identity_check_skipped',
        'no legacy-identity denylist found next to this tool; that check was '
            'not run (pass --denylist <file> to run it)'));
  }
  final errors = report.issues.errors.length;
  final warnings = report.issues.warnings.length;
  stdout.writeln('$file: $errors error(s), $warnings warning(s)'
      '${release ? ' [release rules]' : ''}${strict ? ' [strict]' : ''}');
  return errors == 0 ? 0 : 1;
}

int _usage(String problem) {
  stderr
    ..writeln(problem)
    ..writeln('usage: dart run tool/validate_build_config.dart [--release] '
        '[--strict] [--firebase-android <json>] [--firebase-ios <plist>] '
        '[--publishing <json>] [--denylist <json>] [--pubspec <path>] <defines.json>');
  return 2;
}
