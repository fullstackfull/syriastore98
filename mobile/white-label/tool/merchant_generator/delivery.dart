/// What an export *claims to be*: a developer's test run, or the source
/// package a merchant downloads and publishes.
///
/// This is a record, not a permission. A generator cannot verify anyone's
/// licence, and a flag that claimed to would be worse than no flag at all.
/// What this type does is narrower and useful:
///
/// * every export states its channel, so a test artefact cannot be mistaken
///   for a delivery later;
/// * a **commercial** export names the authorization record the supplier holds
///   — a purchase record, a licence certificate, a written confirmation — and
///   carries that record's name, size and SHA-256, never its contents;
/// * the wording in the export says plainly that the generator does not verify
///   the record, so a reader asks for the record itself rather than trusting a
///   flag.
///
/// The default is [DeliveryChannel.internal], so every existing run, test and
/// pipeline keeps the behaviour it had.
library;

import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

enum DeliveryChannel {
  /// Development, testing, review, CI. The default.
  internal,

  /// An export produced to be handed to a merchant.
  commercial;

  String get id => name;
}

/// The authorization record an operator attached to a commercial export:
/// identified, never reproduced.
class AuthorizationRecord {
  const AuthorizationRecord({
    required this.name,
    required this.bytes,
    required this.sha256,
  });

  /// The file's base name. The operator's directory layout is not the
  /// merchant's business, and a full path can carry a person's name.
  final String name;
  final int bytes;
  final String sha256;

  Map<String, Object?> toJson() => <String, Object?>{
        'name': name,
        'bytes': bytes,
        'sha256': sha256,
      };
}

class DeliveryIntent {
  const DeliveryIntent.internal()
      : channel = DeliveryChannel.internal,
        authorization = null;

  const DeliveryIntent.commercial(AuthorizationRecord record)
      : channel = DeliveryChannel.commercial,
        authorization = record;

  /// The intent an export's `merchant-export.json` describes, or null when the
  /// block is missing or not one this generator could have written.
  ///
  /// Used by the export verifier to rebuild the statement and compare it with
  /// the one inside the hashed tree: the metadata file is the only file no
  /// hash covers, so its claim has to be checked against something that is.
  static DeliveryIntent? fromJson(Object? json) {
    if (json is! Map) return null;
    final channel = json['channel'];
    if (channel == DeliveryChannel.internal.id) {
      return const DeliveryIntent.internal();
    }
    if (channel != DeliveryChannel.commercial.id) return null;
    final record = json['authorization'];
    if (record is! Map) return null;
    final name = record['name'];
    final bytes = record['bytes'];
    final digest = record['sha256'];
    if (name is! String || bytes is! int || digest is! String) return null;
    return DeliveryIntent.commercial(
        AuthorizationRecord(name: name, bytes: bytes, sha256: digest));
  }

  final DeliveryChannel channel;
  final AuthorizationRecord? authorization;

  bool get isCommercial => channel == DeliveryChannel.commercial;

  Map<String, Object?> toJson() => <String, Object?>{
        'channel': channel.id,
        if (authorization != null) 'authorization': authorization!.toJson(),
        'note': isCommercial
            ? 'The operator asserted a commercial delivery and attached the '
                'authorization record identified above. The generator records '
                'that assertion; it does not verify the record, its contents '
                'or its legal effect.'
            : 'Generated for internal development and testing. Not a '
                'commercial delivery.',
      };

  /// The paragraph that goes into `BUILD-INSTRUCTIONS.md`.
  String get statement => isCommercial
      ? '> **Commercial delivery.** This package was generated as a commercial '
          'delivery, against the authorization record `${authorization!.name}` '
          '(${authorization!.bytes} bytes, SHA-256 '
          '`${authorization!.sha256}`), which the supplier holds. The '
          'generator **does not verify** that record, its contents or its '
          'legal effect: it records what the operator asserted, so that a '
          'reader can ask for the record itself.'
      : '> **Internal export.** This package was generated for internal '
          'development and testing. It is **not** a commercial delivery and '
          'must not be handed to a merchant as one.';
}

/// Builds the intent from what the command line asked for.
///
/// [channel] and [authorizationPath] are what the operator typed (either may be
/// null); [readRecord] returns the record's bytes, or null when the file
/// cannot be read, so this stays testable without a filesystem. Returns either
/// an intent or the issues that refuse the run — never both.
({DeliveryIntent? intent, List<ConfigIssue> issues}) resolveDeliveryIntent({
  String? channel,
  String? authorizationPath,
  required List<int>? Function(String path) readRecord,
  required String Function(String path) baseName,
}) {
  final issues = <ConfigIssue>[];
  final name = (channel ?? DeliveryChannel.internal.id).trim();
  final known = DeliveryChannel.values.map((c) => c.id).toList();
  if (!known.contains(name)) {
    issues.add(ConfigIssue.error(
        'delivery_unknown', '--delivery must be one of ${known.join(', ')}',
        field: '--delivery'));
    return (intent: null, issues: issues);
  }
  final selected = DeliveryChannel.values.firstWhere((c) => c.id == name);

  if (selected == DeliveryChannel.internal) {
    if (authorizationPath != null) {
      issues.add(ConfigIssue.error(
          'delivery_authorization_unexpected',
          '--authorization belongs to --delivery commercial; attaching '
              'evidence to an export that does not claim to be a delivery can '
              'only mislead whoever reads it later',
          field: '--authorization'));
      return (intent: null, issues: issues);
    }
    return (intent: const DeliveryIntent.internal(), issues: issues);
  }

  if (authorizationPath == null) {
    issues.add(ConfigIssue.error(
        'delivery_authorization_missing',
        '--delivery commercial requires --authorization <file>: the record '
            'under which this package is delivered (a purchase record, a '
            'licence certificate or a written confirmation). The generator '
            'records its name and digest; it does not verify it',
        field: '--authorization'));
    return (intent: null, issues: issues);
  }

  final bytes = readRecord(authorizationPath);
  if (bytes == null) {
    issues.add(ConfigIssue.error('delivery_authorization_unreadable',
        'cannot read the file given with --authorization',
        field: '--authorization'));
    return (intent: null, issues: issues);
  }
  if (bytes.isEmpty) {
    issues.add(ConfigIssue.error('delivery_authorization_empty',
        'the file given with --authorization is empty',
        field: '--authorization'));
    return (intent: null, issues: issues);
  }

  return (
    intent: DeliveryIntent.commercial(AuthorizationRecord(
      name: baseName(authorizationPath),
      bytes: bytes.length,
      sha256: sha256Hex(bytes),
    )),
    issues: issues,
  );
}
