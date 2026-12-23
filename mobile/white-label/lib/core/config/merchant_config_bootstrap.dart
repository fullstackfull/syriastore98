import 'package:flutter/foundation.dart';

import 'app_build_config.dart';
import 'config_issue.dart';
import 'merchant_config_source.dart';
import 'merchant_runtime_config.dart';

/// Reads a bundled asset as text (`rootBundle.loadString` in the app).
typedef AssetTextLoader = Future<String> Function(String path);

/// Resolves the merchant runtime configuration once, at startup.
///
/// Sources, in order: the bundled document named by `MERCHANT_CONFIG_ASSET`
/// (nothing is read when the define is empty), then the build-time fallback
/// that reproduces today's single-shop behaviour. A remote source will join
/// the front of this list when Store Syria publishes a per-store endpoint
/// (docs/integration/INTEGRATION-DEFERRED-WORK.md).
///
/// Never throws: whatever goes wrong the app starts with the legacy
/// configuration. Only issue codes are logged, and only in verbose builds.
Future<MerchantConfigResolution> resolveMerchantConfig(
  AppBuildConfig build, {
  required AssetTextLoader loadAsset,
}) async {
  try {
    final resolution = await MerchantConfigResolver(
      build: build,
      sources: <MerchantConfigSource>[
        if (build.merchantConfigAsset.isNotEmpty)
          JsonMerchantConfigSource(
            location: build.merchantConfigAsset,
            loadString: loadAsset,
            origin: MerchantConfigOrigin.bundled,
          ),
      ],
    ).resolve();
    _log(build, resolution);
    return resolution;
  } catch (error) {
    // The resolver does not throw on data; this is the belt for a programmer
    // error. The type only: messages can quote the document.
    debugPrint('merchant config: resolver failed (${error.runtimeType}); '
        'using the legacy configuration');
    return MerchantConfigResolution(
      config: MerchantRuntimeConfig.fallback(build),
      issues: const <ConfigIssue>[],
      rejected: const [],
    );
  }
}

void _log(AppBuildConfig build, MerchantConfigResolution resolution) {
  if (!build.environment.isDevelopment || !kDebugMode) return;
  debugPrint('merchant config: ${resolution.config.source.name}'
      '${resolution.rejected.isEmpty ? '' : ' (rejected: ${resolution.rejected.map((e) => '${e.key.name}:${e.value.errors.map((i) => i.code).join('+')}').join(', ')})'}');
}
