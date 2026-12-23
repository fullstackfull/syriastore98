import 'package:app_tracking_transparency/app_tracking_transparency.dart';
import 'package:facebook_app_events/facebook_app_events.dart';
import 'package:flutter/foundation.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';

/// مساعد للحصول على إذن التتبع على iOS 14.5+
///
/// iOS 14.5+ يتطلب إذن صريح من المستخدم لتتبع النشاط عبر التطبيقات.
/// هذا الإذن ضروري لـ Meta App Events ليعمل بكفاءة.
class TrackingPermissionHelper {

  /// طلب إذن التتبع
  ///
  /// iOS only, and only when the build opted in (`ATT_REQUEST_ENABLED`):
  /// anywhere else no plugin is called and [TrackingStatus.notSupported] is
  /// returned. On Android the Facebook SDK keeps what the manifest says
  /// (`advertiser_id_collection`, written natively by the generator); a launch
  /// call must not override it, which is what the unconditional
  /// `setAdvertiserTracking(enabled: false)` used to do.
  ///
  /// With `META_TRACKING_ENABLED` the Facebook SDK is told the outcome:
  /// advertiser tracking is on only when the user consented AND the build
  /// collects the advertising id (`META_ADVERTISER_ID_ENABLED`), and the id
  /// switch is passed explicitly, so the plugin's `collectId: true` default
  /// never widens what the manifest allows.
  ///
  /// [gates] and [platform] default to this binary's; tests pass their own.
  static Future<TrackingStatus> requestTrackingPermission({
    CapabilityGates? gates,
    TargetPlatform? platform,
  }) async {
    final effectiveGates = gates ?? CapabilityGates.fromBuild();
    final effectivePlatform = platform ?? defaultTargetPlatform;
    if (effectivePlatform != TargetPlatform.iOS) {
      return TrackingStatus.notSupported;
    }
    if (!effectiveGates.showsTrackingPrompt(platform: effectivePlatform)) {
      return TrackingStatus.notDetermined;
    }
    try {
      // التحقق من الحالة الحالية
      final status = await AppTrackingTransparency.trackingAuthorizationStatus;

      if (kDebugMode) {
        print('[TRACKING_PERMISSION] Current status: $status');
      }

      TrackingStatus finalStatus = status;
      if (status == TrackingStatus.notDetermined) {
        // طلب الإذن
        finalStatus = await AppTrackingTransparency.requestTrackingAuthorization();

        if (kDebugMode) {
          print('[TRACKING_PERMISSION] New status: $finalStatus');
        }
      }

      // Tell Meta the outcome (iOS 14.5+), but only for a build that started
      // Meta tracking at all.
      if (effectiveGates.startsMetaTracking) {
        final collectId = effectiveGates.collectsAdvertiserId;
        final consented = finalStatus == TrackingStatus.authorized;
        await FacebookAppEvents().setAdvertiserTracking(
          enabled: consented && collectId,
          collectId: collectId,
        );
        if (kDebugMode) {
          print('[TRACKING_PERMISSION] Meta AdvertiserTrackingEnabled: '
              '${consented && collectId}');
        }
      }

      return finalStatus;
    } catch (e) {
      if (kDebugMode) {
        print('[TRACKING_PERMISSION] Error: $e');
      }
      return TrackingStatus.notDetermined;
    }
  }

  /// الحصول على معرّف الإعلان (IDFA على iOS، GAID على Android)
  static Future<String?> getAdvertisingId() async {
    try {
      final uuid = await AppTrackingTransparency.getAdvertisingIdentifier();
      return uuid;
    } catch (e) {
      if (kDebugMode) {
        print('[TRACKING_PERMISSION] Failed to get ID: $e');
      }
      return null;
    }
  }

  /// التحقق مما إذا كان التتبع مسموحًا
  static Future<bool> isTrackingAllowed() async {
    final status = await AppTrackingTransparency.trackingAuthorizationStatus;
    return status == TrackingStatus.authorized;
  }
}