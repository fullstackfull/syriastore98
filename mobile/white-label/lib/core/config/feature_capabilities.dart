/// Every commercially meaningful capability the app ships today.
///
/// This enum is a REGISTER, not a kill switch: a merchant build enables all
/// of them unless its runtime configuration says otherwise, and nothing in
/// Phase 1 reads these flags to hide a screen. The point is to give every
/// feature a stable name now, so that when Store Syria publishes per-store
/// capabilities the app can map them one-to-one instead of inventing names
/// under pressure. See docs/architecture/FEATURE-CAPABILITIES.md.
enum AppFeature {
  // Catalogue & discovery
  categories,
  brands,
  search,
  flashDeals,
  featuredDeals,
  dealOfTheDay,
  clearanceSale,
  productReviews,
  productCompare,
  wishlist,
  restockRequests,
  digitalProducts,
  multiVendor, // seller shops, seller lists, per-seller coupons/categories
  // Commerce
  cart,
  guestCheckout,
  coupons,
  shippingMethods,
  cashOnDelivery,
  digitalPayment,
  walletPayment,
  offlinePayment,
  orderTracking,
  orderCancellation,
  reorder,
  refunds,
  invoices,
  deliveryManReview,
  // Customer
  phoneOtp,
  emailOtp,
  firebaseAuth,
  socialLoginGoogle,
  socialLoginFacebook,
  socialLoginApple,
  addressBook,
  maps,
  accountDeletion,
  // Engagement & money
  wallet,
  loyaltyPoints,
  referral,
  chat,
  supportTickets,
  contactUs,
  notifications,
  pushNotifications,
  blog,
  businessPages,
  // Platform
  dynamicTheme,
  deepLinks,
  analyticsEvents,
  metaTracking,
  appHealthReporting,
  maintenanceMode,
  forcedUpdate;

  /// Wire name used in merchant configuration JSON (`snake_case`).
  String get key => _snake(name);

  static AppFeature? fromKey(String key) {
    final normalised = normaliseFeatureKey(key);
    for (final feature in values) {
      if (feature.key == normalised ||
          feature.name.toLowerCase() == normalised) {
        return feature;
      }
    }
    return null;
  }

  static String _snake(String camel) => camel.replaceAllMapped(
      RegExp(r'[A-Z]'), (m) => '_${m.group(0)!.toLowerCase()}');
}

/// Capability keys this app once had and an owner decision retired.
///
/// This map is the single source of truth, read by `FeatureCapabilities`, by
/// the manifest validator and by the generator, so a retired key cannot mean
/// two different things in two places. The value names the decision.
///
/// A retired key is **not** an unknown key. A merchant document written
/// before the decision may still carry it and must keep validating, so it is
/// read, recorded in [FeatureCapabilities.retiredKeys] and then ignored. What
/// it cannot do is come back: enabling one is refused by manifest validation
/// (`runtime_feature_retired`), and no feature is left for it to name.
const Map<String, String> retiredFeatureKeys = <String, String>{
  'health_tools': 'D-044',
};

/// Normalises a configuration key the way [AppFeature.fromKey] does, so a
/// retired key is recognised in every spelling a document may use.
String normaliseFeatureKey(String key) =>
    key.trim().toLowerCase().replaceAll('-', '_');

/// Where a capability decision came from, in increasing precedence.
enum CapabilitySource { buildDefault, legacyShopConfig, merchantConfig }

/// Immutable set of enabled features plus the provenance of the decision.
class FeatureCapabilities {
  const FeatureCapabilities._(
      this._disabled, this.source, this.unknownKeys, this.retiredKeys);

  /// Everything on. This is the Phase 1 behaviour and the fallback whenever
  /// no merchant configuration is available.
  const FeatureCapabilities.all()
      : this._(const <AppFeature>{}, CapabilitySource.buildDefault,
            const <String>[], const <String>[]);

  /// Build from explicit decisions; features not mentioned stay enabled.
  factory FeatureCapabilities.fromMap(
    Map<String, Object?> json, {
    CapabilitySource source = CapabilitySource.merchantConfig,
  }) {
    final disabled = <AppFeature>{};
    final unknown = <String>[];
    final retired = <String>[];
    json.forEach((key, value) {
      final feature = AppFeature.fromKey(key);
      if (feature == null) {
        final normalised = normaliseFeatureKey(key);
        // A key a decision retired is known and dead, which is not the same
        // thing as unrecognised: reporting it as unknown would read as "this
        // build is older than the server" and send someone looking for a
        // feature to implement.
        if (retiredFeatureKeys.containsKey(normalised)) {
          retired.add(normalised);
        } else {
          unknown.add(key);
        }
        return;
      }
      if (_isFalse(value)) disabled.add(feature);
    });
    return FeatureCapabilities._(Set.unmodifiable(disabled), source,
        List.unmodifiable(unknown), List.unmodifiable(retired));
  }

  final Set<AppFeature> _disabled;
  final CapabilitySource source;

  /// Keys in the configuration this build does not know. Kept so a newer
  /// server can be diagnosed instead of silently ignored.
  final List<String> unknownKeys;

  /// Keys the configuration carries that [retiredFeatureKeys] retired. They
  /// enable and disable nothing; they are recorded so a document can be told
  /// it is carrying something dead, rather than being told it is from the
  /// future.
  final List<String> retiredKeys;

  bool isEnabled(AppFeature feature) => !_disabled.contains(feature);
  bool isDisabled(AppFeature feature) => _disabled.contains(feature);

  Set<AppFeature> get enabled => AppFeature.values.where(isEnabled).toSet();
  Set<AppFeature> get disabled => Set.unmodifiable(_disabled);

  FeatureCapabilities copyWith({
    Iterable<AppFeature>? enable,
    Iterable<AppFeature>? disable,
    CapabilitySource? source,
  }) {
    final next = Set<AppFeature>.of(_disabled)
      ..removeAll(enable ?? const <AppFeature>[])
      ..addAll(disable ?? const <AppFeature>[]);
    return FeatureCapabilities._(Set.unmodifiable(next), source ?? this.source,
        unknownKeys, retiredKeys);
  }

  Map<String, bool> toJson() => <String, bool>{
        for (final feature in AppFeature.values)
          feature.key: isEnabled(feature),
      };

  static bool _isFalse(Object? value) {
    if (value is bool) return !value;
    if (value is num) return value == 0;
    if (value is String) {
      final v = value.trim().toLowerCase();
      return v == 'false' ||
          v == '0' ||
          v == 'off' ||
          v == 'no' ||
          v == 'disabled';
    }
    return false; // null or unknown types do not disable anything
  }

  @override
  String toString() =>
      'FeatureCapabilities(source: ${source.name}, disabled: ${_disabled.map((f) => f.key).toList()})';
}
