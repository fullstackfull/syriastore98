import 'package:syriapharmacy/core/config/capability_gates.dart';

/// Launch-time tracking steps, each only when the build opted in
/// (`META_TRACKING_ENABLED`, `ATT_REQUEST_ENABLED`). A plain template build
/// does neither: no Facebook SDK start and no App Tracking Transparency prompt.
///
/// The callbacks are the real [MetaTrackingService.initialize] and
/// [TrackingPermissionHelper.requestTrackingPermission] in `main()`; they are
/// parameters so the decision can be tested without a platform.
Future<void> startTrackingServices({
  required CapabilityGates gates,
  required Future<void> Function() startMetaTracking,
  required Future<void> Function() requestTrackingPermission,
}) async {
  if (gates.startsMetaTracking) {
    await startMetaTracking();
  }
  // iOS 14.5+ prompt, after Meta tracking is configured, as before.
  if (gates.requestsTrackingPermission) {
    await requestTrackingPermission();
  }
}
