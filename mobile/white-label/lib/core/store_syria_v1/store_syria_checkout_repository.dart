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
/// The app's Store Syria checkout screen talks to the store through
/// `StoreSyriaCommerceApi`. This adapter keeps the legacy interface working on
/// the same door, `POST api/v1/{slug}/checkout`.
///
/// It sends the id of a saved address and the coupon, never an amount: the
/// store computes the total and writes the address on the order itself. A
/// repeated submission is answered with the order already written, so there is
/// exactly one POST and no retry here.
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

  Response _legacy(dynamic data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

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
      final address = int.tryParse(addressID ?? '');
      if (address == null) {
        return ApiResponseModel.withError(
            'Please choose a delivery address and try again.');
      }
      final env = await client.post('checkout', token: _token(), body: {
        'address_id': address,
        'payment_type': 'cod',
        if (couponCode != null && couponCode.isNotEmpty)
          'coupon_code': couponCode,
        if (orderNote != null && orderNote.isNotEmpty) 'note': orderNote,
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
