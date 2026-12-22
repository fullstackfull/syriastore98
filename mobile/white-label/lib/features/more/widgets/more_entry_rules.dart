import 'package:syriapharmacy/core/config/feature_capabilities.dart';
import 'package:syriapharmacy/core/config/merchant_scope.dart';

/// Which account entries the "more" screen offers.
///
/// Two conditions, both necessary (P3-1): the shop has the feature switched on
/// in its backend configuration — the legacy flags, which is what the app has
/// always read — and the merchant's own runtime configuration has not switched
/// the capability off. A merchant that did not buy the wallet therefore does
/// not show a wallet entry, while the wallet screens, routes and repositories
/// stay in the code (feature-preservation rule).
abstract final class MoreEntryRules {
  static bool showsWallet({required bool guest, required int? walletStatus}) =>
      !guest &&
      walletStatus == 1 &&
      MerchantScope.current.isEnabled(AppFeature.wallet);

  static bool showsLoyaltyPoints(
          {required bool guest, required int? loyaltyPointStatus}) =>
      !guest &&
      loyaltyPointStatus == 1 &&
      MerchantScope.current.isEnabled(AppFeature.loyaltyPoints);

  static bool showsReferral({required String? refEarningStatus}) =>
      refEarningStatus == '1' &&
      MerchantScope.current.isEnabled(AppFeature.referral);
}
