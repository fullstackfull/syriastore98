import 'dart:collection';
import 'dart:convert';

import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';
import 'package:syriapharmacy/core/security/legacy_identity_scan.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import 'build_plan.dart';
import 'delivery.dart';
import 'file_tree.dart';
import 'forbidden_files.dart';
import 'manifest.dart';
import 'template_descriptor.dart';

/// Version of the generator itself; recorded in every export.
const String generatorVersion = '1.0.0';

/// The canonical JSON form of a document: the same document always serialises
/// to the same bytes, and the exported files are hashed over these bytes (a
/// producer in another language, PHP for Store Syria, must reproduce them).
///
///  * objects: keys sorted at every level by UTF-16 code unit order; `{}` for an
///    empty object, `[]` for an empty array; list order is kept;
///  * layout: two-space indent, `"key": value`, `,` at the end of a line, LF
///    line ends, one trailing newline;
///  * strings: UTF-8; `"` and `\` escaped, `\b \t \n \f \r` for those five
///    control characters, `\u00xx` (lower-case hex) for every other character
///    below U+0020, a lone surrogate as `\udxxx`; everything else, including
///    `/`, DEL and non-ASCII text (U+2028 too), is written as it is;
///  * numbers: ONLY integers whose magnitude is at most 2^53 (9007199254740992,
///    so a JavaScript or PHP-float consumer also reads them exactly), written as
///    plain decimal digits with an optional leading `-`: no `+`, no leading
///    zeros, no fraction, no exponent, and `-0` is `0`. Any other number (a
///    fraction, `2.0`, `1e21`, `-0.0`, NaN, infinity, an integer beyond 2^53)
///    has no single portable spelling and is refused with an [ArgumentError]
///    instead of being rewritten (`9223372036854775808` used to come out as
///    `9223372036854776000.0`) or crashing the encoder. A merchant manifest never
///    gets this far: the parser refuses such a number with
///    `manifest_number_unsupported` and its field path first;
///  * `true`, `false` and `null` as literals.
String canonicalJson(Object? value) =>
    '${const JsonEncoder.withIndent('  ').convert(_sorted(value))}\n';

Object? _sorted(Object? v) {
  if (v is Map) {
    final out = SplayTreeMap<String, Object?>();
    v.forEach((k, value) {
      if (k is! String) {
        throw ArgumentError('canonicalJson: an object key is not a string');
      }
      out[k] = _sorted(value);
    });
    return out;
  }
  if (v is List) {
    return v.map(_sorted).toList();
  }
  if (v is num &&
      !(v is int && v >= -maxCanonicalInteger && v <= maxCanonicalInteger)) {
    throw ArgumentError('canonicalJson: a number other than an integer of at '
        'most 2^53 in magnitude has no canonical form');
  }
  return v;
}

/// The working state of one generation. A transform reads the merchant's
/// validated inputs and edits [out], the copy of the template; it reports
/// problems through [fail] and never throws for bad merchant data.
class GenerationContext {
  GenerationContext({
    required this.template,
    required this.descriptor,
    required this.manifest,
    required this.manifestJson,
    required this.plan,
    required this.bundle,
    this.delivery = const DeliveryIntent.internal(),
  }) : out = FileTree.from(template);

  /// The pristine template (read-only by convention: nothing writes to it).
  final FileTree template;
  final FileTree out;
  final TemplateDescriptor descriptor;
  final MerchantManifest manifest;
  final Map<String, Object?> manifestJson;
  final MerchantBuildPlan plan;

  /// The merchant's asset bundle: bundle-relative path -> bytes.
  final Map<String, List<int>> bundle;

  /// What this export claims to be (internal by default). A record of what the
  /// operator asserted, never a licence check: see `delivery.dart`.
  final DeliveryIntent delivery;

  final List<ConfigIssue> issues = <ConfigIssue>[];

  void fail(String code, String message, {String? field}) =>
      issues.add(ConfigIssue.error(code, message, field: field));

  /// Writes generator-owned text.
  void write(String path, String text) => out.writeText(path, text);

  /// Replaces the single match of [anchor] in the template file [path] with
  /// [replacement]. A missing file, or an anchor that is absent or ambiguous,
  /// is a template defect reported as an issue, never a silent no-op.
  bool replaceOnce(String path, Pattern anchor, String replacement,
      {String what = 'place to fill'}) {
    final text = out.text(path);
    if (text == null) {
      fail('template_file_missing', 'the template has no "$path"');
      return false;
    }
    final matches = anchor.allMatches(text).toList();
    if (matches.length != 1) {
      fail(
          matches.isEmpty
              ? 'template_anchor_missing'
              : 'template_anchor_ambiguous',
          '"$path" must contain exactly one $what, found ${matches.length}');
      return false;
    }
    final m = matches.single;
    out.writeText(path, text.replaceRange(m.start, m.end, replacement),
        executable: out.file(path)!.executable);
    return true;
  }
}

extension MarkerFilling on GenerationContext {
  /// Replaces what lies between the begin and end lines of the declared marker
  /// pair [name] (see `markers` in template.json) with [content], indented like
  /// the begin line. The pair must occur exactly once, begin before end;
  /// anything else is a template defect reported as an issue.
  bool fillMarker(String name, String content) {
    final declared = descriptor.markers.where((m) => m.name == name).toList();
    if (declared.length != 1) {
      fail('marker_undeclared',
          'template.json must declare the marker "$name" exactly once');
      return false;
    }
    final marker = declared.single;
    final text = out.text(marker.file);
    if (text == null) {
      fail('template_file_missing', 'the template has no "${marker.file}"');
      return false;
    }
    final lines = text.split('\n');
    final begins = <int>[
      for (var i = 0; i < lines.length; i++)
        if (lines[i].trim() == marker.begin) i,
    ];
    final ends = <int>[
      for (var i = 0; i < lines.length; i++)
        if (lines[i].trim() == marker.end) i,
    ];
    if (begins.length != 1 ||
        ends.length != 1 ||
        begins.single >= ends.single) {
      fail(
          'template_marker_invalid',
          '"${marker.file}" must contain the marker pair "$name" exactly once, '
              'begin before end (found ${begins.length} begin, ${ends.length} end)');
      return false;
    }
    final line = lines[begins.single];
    final indent = line.substring(0, line.length - line.trimLeft().length);
    final body = content.isEmpty
        ? <String>[]
        : content
            .trimRight()
            .split('\n')
            .map((l) => l.isEmpty ? l : '$indent$l')
            .toList();
    lines.replaceRange(begins.single + 1, ends.single, body);
    out.writeText(marker.file, lines.join('\n'),
        executable: out.file(marker.file)!.executable);
    return true;
  }
}

typedef GeneratorTransform = void Function(GenerationContext c);

/// The generic (platform independent) transforms, in order.
final List<GeneratorTransform> genericTransforms = <GeneratorTransform>[
  writeBuildDefines,
  writeRuntimeConfig,
  writePublishingIdentity,
  stampPubspecVersion,
];

class GenerationResult {
  const GenerationResult({
    required this.issues,
    this.tree,
    this.plan,
    this.changedFiles = const <String>[],
    this.removedFiles = const <String>[],
  });

  /// The generated source tree, or null when generation failed.
  final FileTree? tree;
  final MerchantBuildPlan? plan;
  final List<ConfigIssue> issues;

  /// Paths added or modified relative to the template, sorted.
  final List<String> changedFiles;
  final List<String> removedFiles;

  bool get ok => tree != null && !issues.hasErrors;
}

/// Applies a merchant manifest and asset bundle to a copy of the master
/// [template] tree. Deterministic: the same inputs always produce the same
/// tree, and [template] is never modified.
///
/// [transforms] default to [genericTransforms] plus the platform transforms the
/// caller passes in `platform`; tests inject their own.
GenerationResult generateMerchantSource({
  required FileTree template,
  required TemplateDescriptor descriptor,
  required Object? manifestJson,
  required Map<String, List<int>> bundle,
  required List<GeneratorTransform> transforms,
  LegacyIdentityDenylist? denylist,
  DeliveryIntent delivery = const DeliveryIntent.internal(),
}) {
  final parsed = parseMerchantManifest(manifestJson);
  final manifest = parsed.manifest;
  if (manifest == null || parsed.issues.hasErrors) {
    return GenerationResult(issues: parsed.issues);
  }
  final plan = planMerchantBuild(manifest, bundle);
  final issues = <ConfigIssue>[...parsed.issues, ...plan.issues];
  if (issues.hasErrors) {
    return GenerationResult(issues: issues, plan: plan);
  }

  final c = GenerationContext(
    template: template,
    descriptor: descriptor,
    manifest: manifest,
    manifestJson: (manifestJson as Map).cast<String, Object?>(),
    plan: plan,
    bundle: bundle,
    delivery: delivery,
  );
  for (final t in transforms) {
    t(c);
    // Stop at the first transform that reports an error: later ones would
    // only pile up consequences of the same defect.
    if (c.issues.hasErrors) {
      break;
    }
  }
  issues.addAll(c.issues);
  if (issues.hasErrors) {
    return GenerationResult(issues: issues, plan: plan);
  }

  final changed = <String>[];
  for (final p in c.out.paths) {
    if (!template.has(p) || template.hashOf(p) != c.out.hashOf(p)) {
      changed.add(p);
    }
  }
  final removed = template.paths.where((p) => !c.out.has(p)).toList();

  _writeExportMetadata(c, changed, removed);
  changed
    ..add('merchant-export.json')
    ..add('BUILD-INSTRUCTIONS.md')
    ..add('merchant.manifest.json')
    ..sort();

  issues.addAll(verifyGeneratedTree(c.out, descriptor,
      denylist: denylist, manifest: manifest));
  if (issues.hasErrors) {
    return GenerationResult(issues: issues, plan: plan);
  }
  return GenerationResult(
    issues: issues,
    tree: c.out,
    plan: plan,
    changedFiles: List<String>.unmodifiable(changed.toSet().toList()..sort()),
    removedFiles: List<String>.unmodifiable(removed),
  );
}

// ---------------------------------------------------------------------------
// Generic transforms
// ---------------------------------------------------------------------------

/// `white_label/merchant.defines.json`: the `--dart-define-from-file` input of a
/// merchant build, derived from the manifest and the merchant's Firebase files.
void writeBuildDefines(GenerationContext c) {
  c.write(
      'white_label/merchant.defines.json',
      canonicalJson(<String, Object?>{
        r'$comment': 'Generated from merchant.manifest.json by the merchant '
            'source generator. Do not edit: change the merchant settings and '
            'regenerate. Use with flutter build ... '
            '--dart-define-from-file=white_label/merchant.defines.json',
        ...c.plan.defines,
      }));
}

/// `assets/config/merchant.json`: the runtime document bundled in the app.
void writeRuntimeConfig(GenerationContext c) {
  c.write(bundledRuntimeConfigAsset, canonicalJson(c.plan.runtimeDocument));
}

/// `white_label/publishing.json`: the publishing identity (identifiers and
/// secret REFERENCES only) that `tool/validate_build_config.dart --publishing`
/// reads.
void writePublishingIdentity(GenerationContext c) {
  c.write('white_label/publishing.json', canonicalJson(c.manifest.publishing));
}

final RegExp _pubspecVersionLine =
    RegExp(r'^version:[ \t]*\S.*$', multiLine: true);

/// `version: <name>+<build number>` in pubspec.yaml.
void stampPubspecVersion(GenerationContext c) {
  c.replaceOnce('pubspec.yaml', _pubspecVersionLine,
      'version: ${c.manifest.app.version}+${c.manifest.app.buildNumber}');
}

// ---------------------------------------------------------------------------
// Export metadata
// ---------------------------------------------------------------------------

void _writeExportMetadata(
    GenerationContext c, List<String> changed, List<String> removed) {
  final manifestText = canonicalJson(c.manifestJson);
  c.out.writeText('merchant.manifest.json', manifestText);
  c.out.writeText('BUILD-INSTRUCTIONS.md', buildInstructions(c));

  final merchantFiles = <String>{
    ...changed,
    'merchant.manifest.json',
    'BUILD-INSTRUCTIONS.md',
  }.toList()
    ..sort();
  // The tree hash covers every file except this one (it cannot contain its own
  // hash). It is the identity of the export; the archive's own bytes may vary
  // with the compression library.
  final treeHash = c.out.contentHash();
  c.out.writeText(
      'merchant-export.json',
      canonicalJson(<String, Object?>{
        'schema': 1,
        'generator': <String, Object?>{
          'name': 'store-syria-merchant-source-generator',
          'version': generatorVersion,
        },
        'template': <String, Object?>{
          'id': c.descriptor.templateId,
          'version': c.descriptor.templateVersion,
          'tree_sha256': c.template.contentHash(),
        },
        'manifest': <String, Object?>{
          'id': c.manifest.metaId,
          'revision': c.manifest.revision,
          'sha256': sha256OfString(manifestText),
        },
        'delivery': c.delivery.toJson(),
        'merchant_files': merchantFiles,
        'removed_files': removed,
        'source_tree_sha256': treeHash,
        'source_tree_excludes': 'merchant-export.json',
      }));
}

/// Text of `BUILD-INSTRUCTIONS.md`.
String buildInstructions(GenerationContext c) {
  final tool = c.descriptor.toolchain;
  final b = StringBuffer()
    ..writeln('# Building ${c.manifest.app.name}')
    ..writeln()
    ..writeln(c.delivery.statement)
    ..writeln()
    ..writeln('This source tree was generated from the merchant settings '
        '(manifest revision ${c.manifest.revision}). You own this application: '
        'you sign it with your own keys and publish it under your own store '
        'accounts. Nothing in this archive is a secret, and no signing '
        'material is, or may ever be, added to it.')
    ..writeln()
    ..writeln('## Toolchain')
    ..writeln()
    ..writeln(
        '- Flutter ${tool['flutter'] ?? '(see pubspec.lock)'} / Dart ${tool['dart'] ?? '(see pubspec.lock)'}')
    ..writeln('- Android: Android SDK and JDK ${tool['jdk'] ?? '(see '
        'android/build.gradle.kts)'}; iOS: macOS with Xcode')
    ..writeln()
    ..writeln('## Steps')
    ..writeln()
    ..writeln('1. `flutter pub get --enforce-lockfile`')
    ..writeln('2. Create your signing material yourself: Android '
        '`android/key.properties` (see `android/key.properties.example`), '
        'iOS signing in Xcode. These files stay on your machine.')
    ..writeln('3. Validate the release configuration:')
    ..writeln('   `dart run tool/validate_build_config.dart --release --strict '
        '--firebase-android android/app/google-services.json '
        '--firebase-ios ios/Runner/GoogleService-Info.plist '
        '--publishing white_label/publishing.json '
        'white_label/merchant.defines.json`')
    ..writeln('4. Build with the generated defines:')
    ..writeln('   `flutter build appbundle --release '
        '--dart-define-from-file=white_label/merchant.defines.json`')
    ..writeln('   `flutter build ipa --release '
        '--dart-define-from-file=white_label/merchant.defines.json`')
    ..writeln()
    ..writeln('## Changing settings')
    ..writeln()
    ..writeln('Build-time settings (application id, bundle id, name, icons, '
        'Firebase files, URL scheme, version) change only by generating a new '
        'source export from the updated merchant settings and rebuilding. '
        'Content, catalogue, enabled features and published branding sync at '
        'run time from your store backend and need no rebuild. Do not edit the '
        'generated files by hand.')
    ..writeln()
    ..writeln('This archive was produced by the generator; it was not compiled '
        'or tested on a device. Verify the build before publishing.');
  return b.toString();
}

// ---------------------------------------------------------------------------
// Verification of the generated tree
// ---------------------------------------------------------------------------

/// Checks the generated [tree] against what a merchant export may contain:
///  * no file the template forbids (key material, environment files, the
///    template's own Firebase client files) unless the generator wrote it;
///  * no identifier of a former merchant (hashed denylist, when given);
///  * no leftover template placeholder identity in the platform files.
List<ConfigIssue> verifyGeneratedTree(
  FileTree tree,
  TemplateDescriptor descriptor, {
  LegacyIdentityDenylist? denylist,
  MerchantManifest? manifest,
}) {
  final issues = <ConfigIssue>[];
  for (final p in tree.paths) {
    if ((descriptor.isForbidden(p) || isSecretFileName(p)) &&
        !descriptor.generatorOwned.contains(p)) {
      issues.add(ConfigIssue.error(
          'forbidden_file_in_export',
          'the generated tree contains "$p", which a merchant export must '
              'never carry',
          field: p));
    }
  }
  for (final p in filesWithPrivateKeyMaterial(tree)) {
    issues.add(ConfigIssue.error('private_key_material_in_export',
        'the generated tree contains a private key in "$p"',
        field: p));
  }
  if (denylist != null) {
    for (final p in tree.paths) {
      final hits = <LegacyIdentityHit>[
        // The path as one string: the scanner reads '/'-separated runs, so a
        // package-directory entry (com/shop/app) matches a file name.
        ...denylist.scanText(p),
        ...denylist.scanBytes(tree.bytes(p)!),
      ];
      // One finding per entry and file, by id and first line: never the value.
      final seen = <String>{};
      for (final h in hits.where((h) => h.scope == 'hard')) {
        if (seen.add(h.id)) {
          issues.add(ConfigIssue.error(
              'legacy_identity_in_output',
              'a former-merchant identifier (${h.id}) is present in "$p" '
                  'line ${h.line}',
              field: p));
        }
      }
    }
  }
  issues.addAll(_templateIdentityResidue(tree, descriptor));
  return issues;
}

List<ConfigIssue> _templateIdentityResidue(
    FileTree tree, TemplateDescriptor descriptor) {
  final needles = <String>[
    TemplateIdentity.appName,
    TemplateIdentity.androidApplicationId,
    TemplateIdentity.urlScheme,
    'template.invalid',
  ];
  final issues = <ConfigIssue>[];
  for (final p in tree.paths) {
    if (!descriptor.residueScanned(p)) {
      continue;
    }
    final text = utf8.decode(tree.bytes(p)!, allowMalformed: true);
    for (final n in needles) {
      if (text.contains(n)) {
        issues.add(ConfigIssue.error('template_identity_in_output',
            '"$p" still carries the template\'s placeholder identity',
            field: p));
        break;
      }
    }
  }
  return issues;
}
