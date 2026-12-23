import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/safe_echo.dart';

import 'asset_slots.dart';
import 'generator.dart';
import 'png_info.dart';
import 'svg_info.dart';

/// The largest single image the generator accepts, so one upload cannot make an
/// export huge.
const int maxAssetBytes = 8 * 1024 * 1024;

void _place(
    GenerationContext c, AssetFile file, List<int> bytes, String field) {
  for (final dest in file.destinations) {
    if (!c.template.has(dest)) {
      c.fail('template_file_missing', 'the template has no "$dest" to replace',
          field: field);
      continue;
    }
    c.out.write(dest, bytes);
  }
}

/// Places the merchant's images (`branding.assets`) over the template's neutral
/// art. Every file is checked against the slot table first: a real PNG, the
/// exact pixel size the platform needs (or a minimum for scaled art), the alpha
/// rule, and a size limit. Nothing is resized or re-encoded: the bytes the
/// merchant supplied are the bytes in the export.
void applyAssets(GenerationContext c) {
  for (final slot in assetSlots.values) {
    final base = c.manifest.assets[slot.name];
    if (base == null) {
      // Required slots were enforced by the manifest; an optional one keeps the
      // template's neutral art.
      continue;
    }
    for (final file in slot.files) {
      final bundlePath = slot.isDirectory ? '$base/${file.relativePath}' : base;
      final field = 'branding.assets.${slot.name}';
      // The path is the merchant's input: capped and redacted in messages.
      final shown = safeEcho(bundlePath);
      final bytes = c.bundle[bundlePath];
      if (bytes == null) {
        c.fail(
            'asset_missing',
            slot.isDirectory
                ? 'the asset bundle has no "$shown" for ${slot.name}'
                : 'the asset bundle has no "$shown"',
            field: field);
        continue;
      }
      final limit = file.kind == AssetKind.svg ? maxSvgBytes : maxAssetBytes;
      if (bytes.length > limit) {
        c.fail('asset_too_large',
            '"$shown" is ${bytes.length} bytes; the limit is $limit',
            field: field);
        continue;
      }
      if (file.kind == AssetKind.svg) {
        final svg = inspectSvg(bytes);
        if (!svg.ok) {
          c.fail('asset_invalid', '"$shown": ${svg.problem}', field: field);
          continue;
        }
        _place(c, file, bytes, field);
        continue;
      }
      final r = inspectPng(bytes);
      if (!r.ok) {
        c.fail('asset_invalid', '"$shown": ${r.problem}', field: field);
        continue;
      }
      final info = r.info!;
      if (file.width != null &&
          file.height != null &&
          (info.width != file.width || info.height != file.height)) {
        c.fail(
            'asset_size_mismatch',
            '"$shown" is ${info.width}x${info.height}; '
                '${file.width}x${file.height} is required',
            field: field);
        continue;
      }
      if (file.minLongSide != null &&
          (info.width > info.height ? info.width : info.height) <
              file.minLongSide!) {
        c.fail('asset_too_small',
            '"$shown" must be at least ${file.minLongSide} px on its longer side',
            field: field);
        continue;
      }
      if (file.alpha == AlphaRule.required && !info.hasAlpha) {
        c.fail('asset_alpha_required',
            '"$shown" must have a transparent background (an alpha channel)',
            field: field);
        continue;
      }
      if (file.alpha == AlphaRule.forbidden && info.hasAlpha) {
        c.fail('asset_alpha_forbidden',
            '"$shown" must not have transparency (the App Store rejects it)',
            field: field);
        continue;
      }
      _place(c, file, bytes, field);
    }
  }
  // Bundle files nobody asked for are not exported; say so (a typo in a slot
  // directory would otherwise silently keep the template art).
  final used = <String>{
    c.manifest.androidClientFile,
    c.manifest.iosClientFile,
    for (final slot in assetSlots.values)
      if (c.manifest.assets[slot.name] != null)
        for (final file in slot.files)
          slot.isDirectory
              ? '${c.manifest.assets[slot.name]}/${file.relativePath}'
              : c.manifest.assets[slot.name]!,
  };
  final unused = c.bundle.keys.where((p) => !used.contains(p)).toList()..sort();
  for (final p in unused) {
    final shown = safeEcho(p);
    c.issues.add(ConfigIssue.warning('bundle_file_unused',
        'the asset bundle file "$shown" is not used by any manifest slot and is not exported',
        field: shown));
  }
}
