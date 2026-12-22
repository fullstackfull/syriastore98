import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order_details/domain/repositories/order_details_repository.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_order_mapping.dart';
import 'store_syria_v1_client.dart';

/// The Store Syria `api/v1` ONE-ORDER adapter, behind
/// `OrderDetailsRepositoryInterface`.
///
/// The order page asks for its lines, its header and its tracking separately;
/// all three are read from `POST api/v1/{slug}/orders/detail`, which answers
/// only for the signed-in shopper's own order. A guest has no such door, so
/// tracking by phone number asks them to sign in.
class StoreSyriaOrderDetailsRepository extends OrderDetailsRepository {
  StoreSyriaOrderDetailsRepository({
    required super.dioClient,
    required this.sharedPreferences,
    required this.client,
  });

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  @override
  Future<ApiResponseModel> get(String orderID) =>
      _read(orderID, storeSyriaOrderLinesToLegacy);

  @override
  Future<ApiResponseModel> getOrderFromOrderId(String orderID) =>
      _read(orderID, storeSyriaOrderToLegacy);

  @override
  Future<ApiResponseModel> getTrackOrderDetailsId(String orderID) =>
      _read(orderID, storeSyriaTrackingToLegacy);

  @override
  Future<ApiResponseModel> trackYourOrder(
          String orderId, String phoneNumber) async =>
      _signInFirst();

  ApiResponseModel _signInFirst() {
    const fallback = 'You need to login to view this feature';
    final context = Get.context;
    return ApiResponseModel.withError(context == null
        ? fallback
        : getTranslated('need_to_login', context) ?? fallback);
  }

  Future<ApiResponseModel> _read(
      String orderId, dynamic Function(Map<String, dynamic>) translate) async {
    final token = sharedPreferences.getString(AppConstants.userLoginToken);
    if (token == null || token.isEmpty) return _signInFirst();
    try {
      final env = await client.post('orders/detail',
          token: token, body: {'order_id': int.tryParse(orderId)});
      if (!env.ok) return storeSyriaRefusal(env, 'Order not found.');
      return ApiResponseModel.withSuccess(Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: 200,
        data: translate(env.data),
      ));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaOrderDetailsRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaOrderDetailsRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
