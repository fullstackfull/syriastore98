// Writes a complete, synthetic merchant asset bundle to disk, so a build
// pipeline can generate, verify and BUILD a merchant export instead of only
// the template (OI-058).
//
//   dart run tool/generate_sample_bundle.dart --out <dir> [--seed <n>]
//       [--manifest <manifest.json>] [--firebase <dir>] [--force]
//
//   --out       the bundle directory to write (created; must be empty unless
//               --force). The paths inside it are the ones the committed
//               manifest fixtures name (`branding/...`, `firebase/...`).
//   --seed      changes every pixel, so two merchants' art differs (default 1,
//               which is the artwork of synthetic merchant A).
//   --manifest  a manifest whose `firebase.*_client_file` paths are filled
//               from --firebase; default test/fixtures/manifests/acme.manifest.json.
//   --firebase  where the Firebase client fixtures live
//               (default test/fixtures/firebase; acme.google-services.json and
//               acme.GoogleService-Info.plist).
//
// The art is one flat colour per file and a triangle for the launch mark: the
// point is a bundle that satisfies every slot of the template contract with
// the exact sizes and alpha rules, not a design. Nothing in it belongs to any
// real merchant (D-023), and the same builder feeds the generator tests
// (`tool/merchant_generator/sample_bundle.dart`), so the two cannot drift.
//
// Exit codes: 0 written · 2 usage error / unreadable input / non-empty output.
import 'dart:convert';
import 'dart:io';

import 'merchant_generator/sample_bundle.dart';

void main(List<String> args) => exit(_run(args));

int _run(List<String> args) {
  String? out;
  var seed = 1;
  var force = false;
  var manifestPath = 'test/fixtures/manifests/acme.manifest.json';
  var firebaseDir = 'test/fixtures/firebase';
  for (var i = 0; i < args.length; i++) {
    switch (args[i]) {
      case '--out':
        if (i + 1 >= args.length) return _usage('--out needs a directory');
        out = args[++i];
      case '--seed':
        if (i + 1 >= args.length) return _usage('--seed needs a number');
        final value = int.tryParse(args[++i]);
        if (value == null || value < 0 || value > 255) {
          return _usage('--seed must be a number from 0 to 255');
        }
        seed = value;
      case '--manifest':
        if (i + 1 >= args.length) return _usage('--manifest needs a file');
        manifestPath = args[++i];
      case '--firebase':
        if (i + 1 >= args.length) return _usage('--firebase needs a directory');
        firebaseDir = args[++i];
      case '--force':
        force = true;
      default:
        return _usage('unknown argument ${args[i]}');
    }
  }
  if (out == null) return _usage('--out is required');

  final directory = Directory(out);
  if (directory.existsSync() && directory.listSync().isNotEmpty && !force) {
    stderr.writeln('$out is not empty (pass --force to write into it anyway)');
    return 2;
  }

  // The manifest decides which asset slots must be filled and where the
  // Firebase client files are expected, so the bundle is built for the
  // manifest it will be generated with, never guessed.
  final Map<String, Object?> manifest;
  try {
    manifest = jsonDecode(File(manifestPath).readAsStringSync())
        as Map<String, Object?>;
  } on FileSystemException {
    stderr.writeln('cannot read the manifest $manifestPath');
    return 2;
  } on FormatException catch (e) {
    stderr.writeln('the manifest is not JSON: ${e.message}');
    return 2;
  } on TypeError {
    stderr.writeln('the manifest is not a JSON object');
    return 2;
  }

  // The bundle must match the manifest it will be generated with: an optional
  // slot the manifest does not name must not be written, or the generator
  // reports a bundle file no slot asked for (P3-6).
  final declaredSlots = _assetSlotNames(manifest);
  final branding = brandingSet(seed,
      onboarding: declaredSlots.contains('onboarding_1'),
      adaptiveIcon: declaredSlots.contains('adaptive_icon_android'));
  final files = <String, List<int>>{...branding.files};

  // The slot paths the manifest names must be exactly the ones the builder
  // writes; a mismatch would only show up as a generator error later.
  final declared = _assetSlotPaths(manifest);
  final missing = <String>[];
  for (final path in declared) {
    final isDirectorySlot = files.keys.any((p) => p.startsWith('$path/'));
    if (!files.containsKey(path) && !isDirectorySlot) missing.add(path);
  }
  if (missing.isNotEmpty) {
    stderr.writeln('the manifest names asset paths this builder does not '
        'write: ${missing.join(', ')}');
    return 2;
  }

  for (final entry in _firebasePaths(manifest).entries) {
    final source = File('$firebaseDir/${entry.value}');
    if (!source.existsSync()) {
      stderr.writeln('cannot read the Firebase fixture ${source.path}');
      return 2;
    }
    files[entry.key] = source.readAsBytesSync();
  }

  directory.createSync(recursive: true);
  final written = files.keys.toList()..sort();
  for (final path in written) {
    if (path.contains('..') || path.startsWith('/')) {
      stderr.writeln('refusing to write outside the bundle: $path');
      return 2;
    }
    File('${directory.path}/$path')
      ..createSync(recursive: true)
      ..writeAsBytesSync(files[path]!);
  }
  stdout.writeln('wrote ${written.length} file(s) to ${directory.path} '
      '(seed $seed, manifest $manifestPath)');
  return 0;
}

/// Which committed Firebase fixture pair belongs to this manifest: the
/// `meta.merchant_slug`-style name when it names one of the fixtures that
/// exist, else acme's.
String _fixturePrefix(Map<String, Object?> manifest) {
  final android = manifest['android'];
  final id = android is Map ? android['application_id'] : null;
  if (id is String && id.contains('bravo')) return 'bravo';
  return 'acme';
}

/// The slot names `branding.assets` declares.
Set<String> _assetSlotNames(Map<String, Object?> manifest) {
  final branding = manifest['branding'];
  if (branding is! Map) return const <String>{};
  final assets = branding['assets'];
  if (assets is! Map) return const <String>{};
  return assets.keys.whereType<String>().toSet();
}

/// The bundle-relative paths of `branding.assets`.
List<String> _assetSlotPaths(Map<String, Object?> manifest) {
  final branding = manifest['branding'];
  if (branding is! Map) return const <String>[];
  final assets = branding['assets'];
  if (assets is! Map) return const <String>[];
  return assets.values.whereType<String>().toList(growable: false);
}

/// Bundle path -> fixture file name, for the two Firebase client files.
Map<String, String> _firebasePaths(Map<String, Object?> manifest) {
  final firebase = manifest['firebase'];
  if (firebase is! Map) return const <String, String>{};
  final out = <String, String>{};
  // The fixture set is chosen by the merchant the manifest describes, because
  // the generator cross-checks the Firebase file against the manifest's
  // application id: acme's file in bravo's export is a configuration error,
  // not a placeholder (OI-058, P3-6 era).
  final prefix = _fixturePrefix(manifest);
  final android = firebase['android_client_file'];
  final ios = firebase['ios_client_file'];
  if (android is String && android.isNotEmpty) {
    out[android] = '$prefix.google-services.json';
  }
  if (ios is String && ios.isNotEmpty) {
    out[ios] = '$prefix.GoogleService-Info.plist';
  }
  return out;
}

int _usage(String message) {
  stderr.writeln(message);
  stderr.writeln('usage: dart run tool/generate_sample_bundle.dart --out <dir> '
      '[--seed <0-255>] [--manifest <file>] [--firebase <dir>] [--force]');
  return 2;
}
