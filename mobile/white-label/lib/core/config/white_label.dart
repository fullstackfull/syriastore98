/// White-label configuration foundation.
///
/// Three categories, kept apart on purpose
/// (docs/architecture/CONFIGURATION-CONTRACT.md):
///
/// * build time   -> [AppBuildConfig] / [BuildDefines] / [PlatformConfiguration]
/// * runtime      -> [MerchantRuntimeConfig] (+ [FeatureCapabilities])
/// * server-only  -> never represented here; secrets stay on the server.
library;

export 'app_build_config.dart';
export 'app_environment.dart';
export 'app_version.dart';
export 'config_issue.dart';
export 'feature_capabilities.dart';
export 'merchant_config_bootstrap.dart';
export 'merchant_config_source.dart';
export 'merchant_palette.dart';
export 'merchant_presentation.dart';
export 'merchant_scope.dart';
export 'merchant_typography.dart';
export 'merchant_runtime_config.dart';
export 'platform_configuration.dart';
export 'template_identity.dart';
