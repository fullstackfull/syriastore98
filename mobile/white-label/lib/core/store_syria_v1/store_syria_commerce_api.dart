import 'package:get_it/get_it.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// What the Store Syria product sheet, address form, checkout and password
/// reset ask of `api/v1/{slug}`. Registered only when the merchant
/// document selects that backend, which is what [isSelected] reports.
class StoreSyriaCommerceApi {
  StoreSyriaCommerceApi({
    required this.sharedPreferences,
    required this.client,
  });

  factory StoreSyriaCommerceApi.build({
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaCommerceApi(
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );

  static bool get isSelected =>
      GetIt.instance.isRegistered<StoreSyriaCommerceApi>();

  static StoreSyriaCommerceApi get instance =>
      GetIt.instance<StoreSyriaCommerceApi>();

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  String get _token =>
      sharedPreferences.getString(AppConstants.userLoginToken) ?? '';

  Future<V1Envelope> product(int id) =>
      client.get('products/$id', token: _token);

  Future<V1Envelope> addToCart(
          {required int productId, int? variantId, required int quantity}) =>
      client.post('cart', token: _token, body: {
        'product_id': productId,
        if (variantId != null) 'variant_id': variantId,
        'qty': quantity,
      });

  Future<V1Envelope> countries() => client.get('geo/countries', token: _token);

  Future<V1Envelope> states(int countryId) =>
      client.get('geo/states', token: _token, query: {'country_id': countryId});

  Future<V1Envelope> cities(int stateId) =>
      client.get('geo/cities', token: _token, query: {'state_id': stateId});

  Future<V1Envelope> sendResetCode(String email) =>
      client.post('auth/forgot-password/send-otp', body: {'email': email});

  /// Answers with the `reset_token` that [resetPassword] needs.
  Future<V1Envelope> checkResetCode(String email, String code) =>
      client.post('auth/forgot-password/verify-otp',
          body: {'email': email, 'otp': code});

  Future<V1Envelope> resetPassword(
          {required String email,
          required String resetToken,
          required String password}) =>
      client.post('auth/forgot-password/reset', body: {
        'email': email,
        'reset_token': resetToken,
        'password': password,
      });

  Future<V1Envelope> quote({int? addressId, int? methodId, String? coupon}) =>
      client.post('checkout/quote', token: _token, body: {
        if (addressId != null) 'address_id': addressId,
        if (methodId != null) 'method_id': methodId,
        if (coupon != null) 'coupon_code': coupon,
      });

  /// [expectedTotal] is the total on screen: the store refuses to place the
  /// order at another one. The store answers a repeated submission with the
  /// order it already wrote, so this is sent once and never retried here.
  Future<V1Envelope> placeOrder({
    required int addressId,
    int? methodId,
    String? coupon,
    String? note,
    required double expectedTotal,
  }) =>
      client.post('checkout', token: _token, body: {
        'address_id': addressId,
        if (methodId != null) 'method_id': methodId,
        if (coupon != null) 'coupon_code': coupon,
        if (note != null && note.isNotEmpty) 'note': note,
        'expected_total': expectedTotal,
        'payment_type': 'cod',
      });
}
