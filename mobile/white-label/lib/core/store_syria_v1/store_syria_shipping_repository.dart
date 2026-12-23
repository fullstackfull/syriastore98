import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/shipping/domain/repositories/shipping_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` SHIPPING adapter (B06).
///
/// Config-selected implementation behind `ShippingRepositoryInterface` (it
/// EXTENDS the legacy [ShippingRepository]); the legacy 6amMart adapter is the
/// default.
///
/// `getShippingMethod` → `GET api/v1/{slug}/shipping-methods`
/// (`ApiController@delivery_list`, the store's `ShippingZone->shipping_methods`),
/// mapping each WorkDo method (`id`, `method_name`, `cost`) into the app's
/// `ShippingMethodModel` shape (`id`, `title`, `cost`). WorkDo is single-store,
/// so the per-seller `sellerId`/`type` arguments collapse to the one store list.
///
/// The app's choose/persist step has no v1 equivalent: WorkDo computes the
/// delivery charge at checkout from the chosen method + delivery country/state
/// (`delivery_charge`), so `addShippingMethod` is a no-op success (the chosen
/// method id travels into the checkout call) and `getChosenShippingMethod`
/// returns an empty list. TAX is cart-level in WorkDo (the cart totals carry it)
/// and is surfaced at checkout — there is no separate tax door to adapt here.
class StoreSyriaShippingRepository extends ShippingRepository {
  StoreSyriaShippingRepository({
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
  Future<ApiResponseModel> getShippingMethod(
      int? sellerId, String? type) async {
    try {
      final env = await client.get('shipping-methods', token: _token());
      if (!env.ok) {
        // delivery_list returns the whole list in data; on refusal the client
        // put the message there. An empty list is the honest "no methods" case.
        return ApiResponseModel.withSuccess(_legacy(const <dynamic>[]));
      }
      // delivery_list returns the methods as a top-level JSON array in `data`.
      final list = env.dataList
          .whereType<Map>()
          .map((m) => _toLegacyMethod(m.cast<String, dynamic>()))
          .toList();
      return ApiResponseModel.withSuccess(_legacy(list));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  Map<String, dynamic> _toLegacyMethod(Map<String, dynamic> m) =>
      <String, dynamic>{
        'id': m['id'],
        'title': m['method_name'] ?? m['title'],
        // cost is a string column in WorkDo; ShippingMethodModel tolerates both.
        'cost': m['cost'] ?? 0,
        'creator_type': null,
        'duration': null,
      };

  @override
  Future<ApiResponseModel> addShippingMethod(
          int? id, String? cartGroupId) async =>
      // v1 computes the delivery charge at checkout; there is no choose/persist
      // step. The chosen method id travels into the checkout call.
      ApiResponseModel.withSuccess(_legacy({'message': 'ok'}));

  @override
  Future<ApiResponseModel> getChosenShippingMethod() async =>
      ApiResponseModel.withSuccess(_legacy(const <dynamic>[]));

  static StoreSyriaShippingRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaShippingRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
