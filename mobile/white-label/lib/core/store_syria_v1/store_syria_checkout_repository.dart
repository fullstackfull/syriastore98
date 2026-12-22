import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/checkout/domain/repositories/checkout_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` CHECKOUT adapter (B07).
///
/// Config-selected implementation behind `CheckoutRepositoryInterface` (it
/// EXTENDS the legacy [CheckoutRepository]); the legacy 6amMart adapter is the
/// default.
///
/// COD placement maps onto `POST api/v1/{slug}/checkout`
/// (`ApiController@place_order`, the existing hardened order engine — no new
/// financial semantics). The app edits/selects by a saved address id, while
/// place_order wants a `billing_info` object of GEO IDS, so the adapter resolves
/// `addressID`/`billingAddressId` via `GET api/v1/{slug}/addresses` and builds
/// `billing_info` from the numeric `country_id`/`state_id`/`city_id` (the keys
/// place_order actually reads: firstname, email, billing_user_telephone,
/// delivery_country/state/city, billing_country/state/city).
///
/// AUTHORITY + SAFETY:
///  * NO amount is sent — place_order computes the authoritative total
///    server-side from the cart; the adapter sends only identifiers + coupon.
///  * `customer_id` is a validation formality the handler ignores (authz is the
///    token), so the stored id is supplied safely.
///  * Duplicate submits are guarded SERVER-SIDE (place_order's intake
///    fingerprint returns the same order_id on replay), so the adapter issues
///    exactly one POST and never retries a placement on timeout.
class StoreSyriaCheckoutRepository extends CheckoutRepository {
  StoreSyriaCheckoutRepository({
    required super.dioClient,
    required this.sharedPreferences,
    required this.client,
  });

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  String _token() =>
      sharedPreferences.getString(AppConstants.userLoginToken) ?? '';
  String _customerId() =>
      sharedPreferences.getString(AppConstants.userId) ?? '0';

  Response _legacy(dynamic data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  Future<Map<String, dynamic>?> _address(String? id, List<dynamic> rows) async {
    if (id == null || id.isEmpty) return null;
    for (final r in rows.whereType<Map>()) {
      if ('${r['id']}' == id) return r.cast<String, dynamic>();
    }
    return null;
  }

  @override
  Future<ApiResponseModel> cashOnDeliveryPlaceOrder({
    String? addressID,
    String? couponCode,
    String? couponDiscountAmount,
    String? billingAddressId,
    String? orderNote,
    bool? isCheckCreateAccount,
    String? password,
    double? cashChangeAmount,
    String? currentCurrencyCode,
  }) async {
    try {
      final addressesEnv = await client.get('addresses', token: _token());
      final rows = addressesEnv.data['addresses'];
      final rowList = rows is List ? rows : const <dynamic>[];
      final delivery = await _address(addressID, rowList);
      if (delivery == null) {
        return ApiResponseModel.withError(
            'Please choose a delivery address and try again.');
      }
      final billing = await _address(billingAddressId, rowList) ?? delivery;

      final billingInfo = <String, dynamic>{
        'firstname': delivery['full_name'] ?? '',
        'email': '', // v1 address carries no email; used only for optional mail
        'billing_user_telephone': delivery['phone'] ?? '',
        'delivery_country': delivery['country_id'],
        'delivery_state': delivery['state_id'],
        'delivery_city': delivery['city_id'],
        'billing_country': billing['country_id'],
        'billing_state': billing['state_id'],
        'billing_city': billing['city_id'],
      };

      final env = await client.post('checkout', token: _token(), body: {
        'customer_id': _customerId(),
        'billing_info': billingInfo,
        'payment_type': 'cod',
        if (couponCode != null && couponCode.isNotEmpty)
          'coupon_code': couponCode,
        if (orderNote != null && orderNote.isNotEmpty) 'order_note': orderNote,
      });

      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not place the order.');
      }
      return ApiResponseModel.withSuccess(_legacy({
        'new_user': false,
        'order_ids': env.data['order_id'],
        'slug': env.data['slug'],
        'message': env.message.isNotEmpty ? env.message : 'Order placed.',
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaCheckoutRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaCheckoutRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
