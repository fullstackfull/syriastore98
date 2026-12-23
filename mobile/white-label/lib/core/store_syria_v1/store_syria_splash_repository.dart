import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/splash/domain/repositories/splash_repository.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` SPLASH/CONFIG adapter (B08).
///
/// Config-selected implementation behind `SplashRepoInterface` (it EXTENDS the
/// legacy [SplashRepository]); the legacy 6amMart adapter is the default. This
/// is the FOUNDATIONAL bootstrap read — the app cannot boot under the v1 backend
/// without it — and it is also where PAYMENT-METHOD DISCOVERY lands for B08.
///
/// `getConfig` → `GET api/v1/{slug}/config` (`BootstrapController@config`, a
/// minimal secret-free bootstrap: store id/name/slug, currency code+name, image
/// base url). It is translated into the `ConfigModel` body the splash controller
/// parses, synthesising the fields the controller hard-requires so splash does
/// not crash: a one-entry `currency_list` whose id matches
/// `system_default_currency` (the controller iterates `currencyList!` to pick
/// the default), and a `base_urls` block for image resolution.
///
/// PAYMENT DISCOVERY (B08): `cash_on_delivery` is surfaced as **true** — COD is
/// the one approved live payment path — and `digital_payment` as **false**:
/// gateway (digital) payment stays owner-gated / sandbox-only, so no live
/// transaction is offered. The richer v1 `GET payment-methods` list is
/// authenticated + cart-scoped (not available at splash), so it is not called
/// here; COD selection is driven by this `cash_on_delivery` flag, and the COD
/// placement itself is `StoreSyriaCheckoutRepository` (B07).
class StoreSyriaSplashRepository extends SplashRepository {
  StoreSyriaSplashRepository({
    required super.dioClient,
    required super.sharedPreferences,
    required this.client,
  });

  final StoreSyriaV1Client client;

  Response _legacy(dynamic data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  @override
  Future<ApiResponseModel> getConfig() async {
    try {
      final env = await client.get('config');
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not load configuration.');
      }
      final store = env.data['store'] is Map
          ? (env.data['store'] as Map).cast<String, dynamic>()
          : const <String, dynamic>{};
      final currency = env.data['currency'] is Map
          ? (env.data['currency'] as Map).cast<String, dynamic>()
          : const <String, dynamic>{};
      final imageBase = (env.data['image_url'] ?? '').toString();

      final config = <String, dynamic>{
        'system_default_currency': 1,
        'currency_list': [
          <String, dynamic>{
            'id': 1,
            'name': currency['name'] ?? 'Currency',
            // Prices on this API are already in the store's one currency, so no
            // exchange rate is given: PriceConverter then converts nothing.
            'symbol': currency['symbol'] ?? currency['code'],
            'code': currency['code'] ?? '',
            'status': true,
          },
        ],
        if (currency['decimals'] != null)
          'decimal_point_settings': currency['decimals'],
        'currency_symbol_position':
            currency['symbol_position'] == 'after' ? 'right' : 'left',
        // B08 payment discovery: COD is the approved live path; gateways deferred.
        'cash_on_delivery': true,
        'digital_payment': false,
        // ConfigModel.fromJson hard-derefs json['unit'].cast<String>() (unguarded).
        'unit': <String>[],
        'company_name': store['name'] ?? '',
        'base_urls': <String, dynamic>{
          'product_image_url': imageBase,
          'product_thumbnail_url': imageBase,
          'category_image_url': imageBase,
          'customer_image_url': imageBase,
          'banner_image_url': imageBase,
          'brand_image_url': imageBase,
          'shop_image_url': imageBase,
          'review_image_url': imageBase,
          'notification_image_url': imageBase,
          'payment_method_image_url': imageBase,
        },
      };
      return ApiResponseModel.withSuccess(_legacy(config));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaSplashRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaSplashRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
