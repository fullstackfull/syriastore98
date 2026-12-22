import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order/domain/repositories/order_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` ORDERS adapter (B09).
///
/// Config-selected implementation behind `OrderRepositoryInterface` (it EXTENDS
/// the legacy [OrderRepository]); the legacy 6amMart adapter is the default. The
/// v1 order routes reuse WorkDo `ApiController@order_list` and
/// `DashboardController@orderCancel`, all customer-scoped server-side (the order
/// history is keyed to the authenticated customer from the token — the
/// request `customer_id` is not read).
///
/// `getOrderList(offset,status,type)` → `GET api/v1/{slug}/orders` returns a
/// Laravel PAGINATOR (`{data:[{id, amount (final_price), delivered_status,
/// return_status, reward_points, order_date}], total, per_page, current_page}`).
/// It is translated into the app's `OrderModel` body (`{total_size, limit,
/// offset, orders:[{id, order_amount, order_status, created_at, ...}]}`). The
/// per-order money BREAKDOWN (discount/shipping/extra) is not in the list door,
/// so those display fields are 0 while `order_amount` carries the real order
/// total (`final_price`) — the breakdown lives on the order-detail door. WorkDo
/// does not filter by the app's `status` tab, so the adapter filters by the
/// requested tab client-side (delivered = `delivered_status == 3`, else ongoing).
///
/// `cancelOrder(id)` → `POST api/v1/{slug}/orders/cancel` `{order_id}`.
/// Order detail (the order-details screen) and a dedicated tracking feed have no
/// standalone v1 doors wired here yet (order status travels on the list/detail);
/// those stay on the inherited legacy adapter and are recorded for a later slice.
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

  double _money(dynamic v) => v is num
      ? v.toDouble()
      : (double.tryParse('${v ?? ''}'.replaceAll(',', '')) ?? 0.0);

  @override
  Future<ApiResponseModel> getOrderList(int offset, String status,
      {String? type}) async {
    try {
      final env =
          await client.get('orders', token: _token(), query: {'page': offset});
      if (!env.ok) {
        // "no orders" is an empty page, not an error, for an empty history.
        return ApiResponseModel.withSuccess(_legacy(<String, dynamic>{
          'total_size': 0,
          'limit': '$_pageSize',
          'offset': '$offset',
          'orders': <dynamic>[],
        }));
      }
      final page = env.data; // Laravel paginator object
      final rawOrders = page['data'];
      final wantDelivered = status.toLowerCase() == 'delivered';

      final orders = <Map<String, dynamic>>[];
      for (final o in (rawOrders is List ? rawOrders : const <dynamic>[])
          .whereType<Map>()) {
        final m = o.cast<String, dynamic>();
        final delivered = int.tryParse('${m['delivered_status']}') ?? 0;
        final isDelivered = delivered == 3;
        if (wantDelivered != isDelivered) continue; // client-side tab filter
        orders.add(_toLegacyOrder(m, isDelivered));
      }

      return ApiResponseModel.withSuccess(_legacy(<String, dynamic>{
        'total_size': page['total'] ?? orders.length,
        'limit': '${page['per_page'] ?? _pageSize}',
        'offset': '${page['current_page'] ?? offset}',
        'orders': orders,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  Map<String, dynamic> _toLegacyOrder(
          Map<String, dynamic> m, bool isDelivered) =>
      <String, dynamic>{
        'id': m['id'],
        'order_amount':
            _money(m['amount']), // final_price — the real order total
        'paid_amount': 0.0,
        'discount_amount': 0.0, // breakdown not in the list door; on the detail
        'shipping_cost': 0.0,
        'extra_discount': 0.0,
        'order_status': isDelivered ? 'delivered' : 'pending',
        'payment_status': 'unpaid', // COD
        'payment_method': 'cash_on_delivery',
        'created_at': m['order_date'],
        'reward_points': m['reward_points'],
      };

  @override
  Future<ApiResponseModel> cancelOrder(int? orderId) async {
    try {
      final env = await client
          .post('orders/cancel', token: _token(), body: {'order_id': orderId});
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not cancel the order.');
      }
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
