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
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order/domain/models/order_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 ORDERS adapter
/// (B09). No network, MockClient. orders reuse WorkDo `ApiController@order_list`
/// (a Laravel paginator) + `DashboardController@orderCancel`.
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
      };

  test(
      'getOrderList maps the paginator into OrderModel; the ongoing tab keeps '
      'non-delivered orders with the real total on order_amount', () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.url.path, '/api/v1/$slug/orders');
      return envelope(
          1,
          paginator([
            order(101, 150.0, 1), // ongoing
            order(102, 90.0, 3), // delivered
          ]));
    });

    final ApiResponseModel res =
        await repoWith(mock).getOrderList(1, 'ongoing');
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');

    final model = OrderModel.fromJson(res.response!.data);
    expect(model.totalSize, 2);
    expect(model.orders!.length, 1); // only the ongoing one
    expect(model.orders!.single.id, 101);
    expect(model.orders!.single.orderAmount, 150.0);
    expect(model.orders!.single.orderStatus, 'pending');
    expect(
        model.orders!.single.discountAmount, 0.0); // breakdown on detail door
  });

  test('the delivered tab keeps delivered_status == 3 orders', () async {
    final mock = MockClient((req) async => envelope(
        1,
        paginator([
          order(101, 150.0, 1),
          order(102, 90.0, 3),
        ])));
    final res = await repoWith(mock).getOrderList(1, 'delivered');
    final model = OrderModel.fromJson(res.response!.data);
    expect(model.orders!.single.id, 102);
    expect(model.orders!.single.orderStatus, 'delivered');
  });

  test('an empty history is an empty order list, not an error', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'not_found'}, message: 'Order not found.'));
    final res = await repoWith(mock).getOrderList(1, 'ongoing');
    expect(res.isSuccess, true);
    expect(OrderModel.fromJson(res.response!.data).orders, isEmpty);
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
