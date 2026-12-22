import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/merchant_runtime_config.dart';

/// Phase 07 (Amendment 04) — Stream B / B11: backend-selection invariant.
///
/// A generated Store Syria application must select the Store Syria `api/v1`
/// adapters ONLY when its merchant manifest declares `api.backend ==
/// store_syria_v1`; every other value (absent, legacy, unknown) must keep the
/// legacy 6amMart adapters, which stay registered and are the default. This is
/// the single flag (`MerchantRuntimeConfig.useStoreSyriaV1`) that the DI
/// container gates all eleven config-selected adapters on, so it is the
/// backend-selection contract for the whole app.
void main() {
  MerchantRuntimeConfig cfg(Object? backend) => MerchantRuntimeConfig.fromJson({
        'store': {'slug': 'acme', 'display_name': 'Acme'},
        'api': {
          'base_url': 'https://api.example.test',
          if (backend != null) 'backend': backend,
        },
      });

  test('api.backend == store_syria_v1 selects the Store Syria v1 adapters', () {
    expect(cfg('store_syria_v1').useStoreSyriaV1, true);
  });

  test('an absent api.backend keeps the legacy adapters (default)', () {
    expect(cfg(null).useStoreSyriaV1, false);
  });

  test('any other api.backend value keeps the legacy adapters', () {
    expect(cfg('legacy').useStoreSyriaV1, false);
    expect(cfg('6ammart').useStoreSyriaV1, false);
    expect(cfg('').useStoreSyriaV1, false);
  });

  test('the fallback config is legacy (never selects v1 by accident)', () {
    // A config with no api block at all must not accidentally select v1.
    final noApi = MerchantRuntimeConfig.fromJson({
      'store': {'slug': 'acme'},
    });
    expect(noApi.useStoreSyriaV1, false);
  });
}
