import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/coupon/domain/repositories/coupon_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_cart_mapping.dart';
import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` COUPON adapter (B05).
///
/// Config-selected implementation behind `CouponRepositoryInterface` (it EXTENDS
/// the legacy [CouponRepository]); the legacy 6amMart adapter is the default.
///
/// Applying a coupon is server-authoritative: `get(code)` reads the current cart
/// to obtain the server `sub_total`, then POSTs `api/v1/{slug}/cart/apply-coupon`
/// (`ApiController@apply_coupon`, which validates eligibility / spend limits /
/// expiry server-side). The coupon controller expects `response.data` to be a
/// map with `coupon_discount` (a number) on success, and reads the response body
/// as the message string on a non-200 — so a refusal is surfaced as a non-200
/// Response carrying the server's message (eligibility/expiry text), never an
/// invented discount and never a client-side recalculation.
class StoreSyriaCouponRepository extends CouponRepository {
  StoreSyriaCouponRepository({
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
  Future<ApiResponseModel> get(dynamic coupon) async {
    final code = coupon?.toString() ?? '';
    try {
      // The server computes the coupon against the basket total, so read the
      // current cart's authoritative sub_total first (never a client figure).
      final cart = await client.get('cart', token: _token());
      final subTotal = storeSyriaMoneyOrNull(cart.data['sub_total']);

      final env =
          await client.post('cart/apply-coupon', token: _token(), body: {
        'coupon_code': code,
        if (subTotal != null) 'sub_total': subTotal,
        if (subTotal != null) 'final_sub_total': subTotal,
      });

      if (!env.ok) {
        // The controller shows response.data as the message on a non-200.
        return ApiResponseModel.withSuccess(_legacy(
            env.message.isNotEmpty ? env.message : 'Invalid coupon code.',
            status: 403));
      }

      // `amount` is the money taken off; `coupon_discount_amount` is the
      // coupon's own number, which is a rate for a percentage coupon.
      final discount = storeSyriaMoneyOrNull(env.data['amount']) ?? 0.0;
      return ApiResponseModel.withSuccess(_legacy({
        'coupon_discount': discount,
        'coupon_code': env.data['coupon_code'] ?? code,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> getAvailableCouponList() async =>
      // v1 surfaces no promotional available-coupon list; an empty list is
      // honest (the apply door still validates any code the shopper types).
      ApiResponseModel.withSuccess(_legacy({'total_size': 0, 'coupons': []}));

  @override
  Future<ApiResponseModel> getSellerCouponList(String slug, int offset) async =>
      ApiResponseModel.withSuccess(_legacy({'total_size': 0, 'coupons': []}));

  @override
  Future<ApiResponseModel> getList({int? offset}) async =>
      ApiResponseModel.withSuccess(_legacy({'total_size': 0, 'coupons': []}));

  static StoreSyriaCouponRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaCouponRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
