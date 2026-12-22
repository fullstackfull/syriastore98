import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/order/domain/models/order_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 ORDERS adapter
/// (B09). No network, MockClient. The server answers a Laravel paginator, one
/// tab at a time.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(
        <String, Object>{AppConstants.userLoginToken: 'tok-xyz'});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaOrderRepository repoWith(http.Client httpClient) =>
      StoreSyriaOrderRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = ''}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}), 200,
          headers: {'content-type': 'application/json'});

  // WorkDo order_list returns a Laravel paginator as `data`.
  Map<String, dynamic> paginator(List<Map<String, dynamic>> rows) => {
        'current_page': 1,
        'per_page': 10,
        'total': rows.length,
        'data': rows,
      };

  Map<String, dynamic> order(int id, double amount, int deliveredStatus) => {
        'id': id,
        'amount': amount,
        'delivered_status': deliveredStatus,
        'return_status': 0,
        'reward_points': 5,
        'order_date': '2026-12-21',
        'product_order_id': 'ORD-$id',
        'items_count': 3,
        'payment_type': 'COD',
        'payment_status': 'Paid',
      };

  test('each tab is asked of the server and every state keeps its own name',
      () async {
    final seen = <http.Request>[];
    final repo = repoWith(MockClient((req) async {
      seen.add(req);
      return envelope(
          1,
          paginator([
            for (var code = 0; code <= 9; code++) order(code + 1, 90.5, code)
          ]));
    }));

    final res = await repo.getOrderList(2, 'delivered');
    expect(seen.single.url.path, '/api/v1/$slug/orders');
    expect(
        seen.single.url.queryParameters, {'page': '2', 'status': 'delivered'});
    expect(seen.single.headers['authorization'], 'Bearer tok-xyz');

    final model = OrderModel.fromJson(res.response!.data);
    expect(model.totalSize, 10);
    expect(model.orders!.map((o) => o.orderStatus), [
      'pending', 'delivered', 'canceled', 'returned', 'confirmed', //
      'picked_up', 'shipped', 'partially_paid', 'pre_order', 'processing',
    ]);
    final first = model.orders!.first;
    expect(first.orderAmount, 90.5);
    expect(first.displayNumber, 'ORD-1');
    expect(first.orderDetailsCount, 3);
    expect(first.paymentStatus, 'paid');
    expect(first.createdAt, '2026-12-21');
  });

  test('an empty history is an empty list; a refused read is an error',
      () async {
    final empty =
        await repoWith(MockClient((_) async => envelope(1, paginator([]))))
            .getOrderList(1, 'ongoing');
    expect(OrderModel.fromJson(empty.response!.data).orders, isEmpty);

    final refused = await repoWith(MockClient((_) async =>
            envelope(0, {'code': 'x'}, message: 'Try again later.')))
        .getOrderList(1, 'ongoing');
    expect(refused.isSuccess, false);
    expect(refused.error, 'Try again later.');
  });

  test('a session that is over is reported as one', () async {
    final res = await repoWith(MockClient((_) async => http.Response(
            jsonEncode({'status': 0, 'message': 'Unauthenticated.'}), 401)))
        .getOrderList(1, 'ongoing');
    expect(res.error, 'Failed to load data - status code: 401');
  });

  test('a refused cancellation carries the reason and no response', () async {
    final res = await repoWith(MockClient((_) async =>
            envelope(0, {}, message: 'This order can no longer be cancelled.')))
        .cancelOrder(101);
    expect(res.response, isNull);
    expect(res.error, 'This order can no longer be cancelled.');
  });

  test('cancelOrder posts order_id with the bearer', () async {
    Map<String, dynamic>? body;
    final mock = MockClient((req) async {
      expect(req.url.path, '/api/v1/$slug/orders/cancel');
      body = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(1, {'cancelled': true}, message: 'Order cancelled.');
    });
    final res = await repoWith(mock).cancelOrder(101);
    expect(res.isSuccess, true);
    expect(body!['order_id'], 101);
  });
}
