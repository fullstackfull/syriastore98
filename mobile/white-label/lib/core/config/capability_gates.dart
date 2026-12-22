import 'package:flutter/foundation.dart' show TargetPlatform;

import 'app_build_config.dart';

/// Decides which build-time capabilities the app may use (owner decision
/// D-023: a capability that needs a store account, a native project and legal
/// text is a merchant's explicit opt-in, never a default).
///
/// One small pure object so every call site asks the same question the same
/// way and a test can build any combination:
///
/// * Sign in with Apple: `APPLE_SIGN_IN_ENABLED` AND the shop's own flag AND
///   iOS.
/// * Sign in with Google: a `GOOGLE_SERVER_CLIENT_ID` in this build AND the
///   shop's own flag.
/// * iOS App Tracking Transparency prompt: `ATT_REQUEST_ENABLED`.
/// * Meta (Facebook) App Events: `META_TRACKING_ENABLED`.
/// * Meta advertising-identifier collection: `META_ADVERTISER_ID_ENABLED` (the
///   manifest's `advertiser_id_collection`), only ever together with Meta
///   tracking and, on iOS, the user's ATT consent.
///
/// The shop's flags (`social_media_login_options` in the shop configuration)
/// can only narrow what the build allows; they never switch on a capability
/// the build did not opt into.
class CapabilityGates {
  const CapabilityGates({
    this.appleSignInEnabled = false,
    this.attRequestEnabled = false,
    this.metaTrackingEnabled = false,
    this.metaAdvertiserIdEnabled = false,
    this.googleServerClientId = '',
  });

  /// The gates of the running binary.
  factory CapabilityGates.fromBuild() {
    final config = AppBuildConfig.current;
    return CapabilityGates(
      appleSignInEnabled: config.appleSignInEnabled,
      attRequestEnabled: config.attRequestEnabled,
      metaTrackingEnabled: config.metaTrackingEnabled,
      metaAdvertiserIdEnabled: config.metaAdvertiserIdEnabled,
      googleServerClientId: config.googleServerClientId,
    );
  }

  final bool appleSignInEnabled;
  final bool attRequestEnabled;
  final bool metaTrackingEnabled;
  final bool metaAdvertiserIdEnabled;
  final String googleServerClientId;

  /// Whether to offer Sign in with Apple. [backendEnabled] is the shop's flag.
  bool showAppleSignIn({
    required bool backendEnabled,
    required TargetPlatform platform,
  }) =>
      appleSignInEnabled && backendEnabled && platform == TargetPlatform.iOS;

  /// Whether to offer Sign in with Google. [backendEnabled] is the shop's flag.
  bool showGoogleSignIn({required bool backendEnabled}) =>
      googleServerClientId.trim().isNotEmpty && backendEnabled;

  /// Whether at least one of the Apple / Google buttons would be offered.
  bool hasSocialSignIn({
    required bool googleBackendEnabled,
    required bool appleBackendEnabled,
    required TargetPlatform platform,
  }) =>
      showGoogleSignIn(backendEnabled: googleBackendEnabled) ||
      showAppleSignIn(backendEnabled: appleBackendEnabled, platform: platform);

  /// Whether to show the iOS App Tracking Transparency prompt at launch.
  bool get requestsTrackingPermission => attRequestEnabled;

  /// Whether the App Tracking Transparency prompt may be shown on [platform]:
  /// the build opted in AND the platform is iOS (the prompt does not exist
  /// anywhere else, and the plugin is never called off iOS).
  bool showsTrackingPrompt({required TargetPlatform platform}) =>
      attRequestEnabled && platform == TargetPlatform.iOS;

  /// Whether Meta (Facebook) App Events may start and log anything.
  bool get startsMetaTracking => metaTrackingEnabled;

  /// Whether Meta may collect the advertising identifier, as the merchant's
  /// manifest says (`advertiser_id_collection`). Off unless the build opts in;
  /// it is only ever honoured together with [startsMetaTracking].
  bool get collectsAdvertiserId => metaAdvertiserIdEnabled;
}
