import 'package:syriapharmacy/utill/app_constants.dart';

/// Keys of `cache_response` rows that hold the same data for every shopper and
/// therefore may survive a sign-out. Every other row is treated as private and
/// deleted when a session ends (`AppDatabase.deleteUserScopedCache`), so a new
/// cached endpoint is private by default.
///
/// The keys are `<uri>#<language>` for the generic sync layer and
/// `<themeHomeUri>::<page>` for the dynamic theme.
final List<String> publicCachePrefixes = <String>[
  '${AppConstants.configUri}#',
  '${AppConstants.themeHomeUri}::',
];

/// Rows kept by exact key. The shop configuration is stored by
/// `SplashController` under the bare endpoint (no language suffix), so the
/// prefix list above never matched it; a prefix such as `/api/v1/config` would
/// also keep unrelated longer paths.
final List<String> publicCacheKeys = <String>[
  AppConstants.configUri,
];
