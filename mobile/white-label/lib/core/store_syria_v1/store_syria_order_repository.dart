import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order/domain/repositories/order_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_order_mapping.dart';
import 'store_syria_v1_client.dart';

/// The Store Syria `api/v1` ORDERS adapter, behind `OrderRepositoryInterface`
/// (it EXTENDS the legacy [OrderRepository], which stays the default).
///
/// The shopper comes from the token on every call, so no customer id is sent.
///
///  * `getOrderList` → `GET api/v1/{slug}/orders?page&status`; the server picks
///    the tab (`ongoing` / `delivered` / `canceled`), so page counts and totals
///    belong to the tab being looked at;
///  * `getTrackingInfo` → `POST …/orders/detail`, the order's own header;
///  * `cancelOrder` → `POST …/orders/cancel`; the server allows it only for the
///    shopper's own order while it is still pending.
///
/// A refused read is an error, never an empty history.
class StoreSyriaOrderRepository extends OrderRepository {
  StoreSyriaOrderRepository({
    required super.dioClient,
    required this.sharedPreferences,
    required this.client,
  });

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  static const int _pageSize = 10;

  String _token() =>
      sharedPreferences.getString(AppConstants.userLoginToken) ?? '';

  Response _legacy(dynamic data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  @override
  Future<ApiResponseModel> getOrderList(int offset, String status,
      {String? type}) async {
    try {
      final env = await client.get('orders',
          token: _token(),
          query: {'page': offset, 'status': status.toLowerCase()});
      if (!env.ok) return storeSyriaRefusal(env, 'Could not load the orders.');
      final page = env.data; // Laravel paginator object
      final rows = page['data'];
      return ApiResponseModel.withSuccess(_legacy(<String, dynamic>{
        'total_size': storeSyriaInt(page['total']),
        'limit': '${page['per_page'] ?? _pageSize}',
        'offset': '${page['current_page'] ?? offset}',
        'orders': (rows is List ? rows : const <dynamic>[])
            .whereType<Map>()
            .map((row) =>
                storeSyriaOrderRowToLegacy(row.cast<String, dynamic>()))
            .toList(),
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> getTrackingInfo(String orderID) async {
    try {
      final env = await client.post('orders/detail',
          token: _token(), body: {'order_id': int.tryParse(orderID)});
      if (!env.ok) return storeSyriaRefusal(env, 'Order not found.');
      return ApiResponseModel.withSuccess(
          _legacy(storeSyriaOrderToLegacy(env.data)));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> cancelOrder(int? orderId) async {
    try {
      final env = await client
          .post('orders/cancel', token: _token(), body: {'order_id': orderId});
      if (!env.ok) return storeSyriaRefusal(env, 'Could not cancel the order.');
      return ApiResponseModel.withSuccess(_legacy({
        'message': env.message.isNotEmpty ? env.message : 'Order cancelled.'
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaOrderRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaOrderRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
