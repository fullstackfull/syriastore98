import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_checkout_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 CHECKOUT adapter
/// (B07). No network, MockClient. COD reuses WorkDo `ApiController@place_order`.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{
      AppConstants.userLoginToken: 'tok-xyz',
      AppConstants.userId: '7',
    });
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaCheckoutRepository repoWith(http.Client httpClient) =>
      StoreSyriaCheckoutRepository(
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

  test('COD names the saved address and sends NO amount', () async {
    Map<String, dynamic>? body;
    final mock = MockClient((req) async {
      expect(req.method, 'POST');
      expect(req.url.path, '/api/v1/$slug/checkout');
      body = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(1, {'order_id': 123, 'slug': slug},
          message: 'Order placed.');
    });

    final ApiResponseModel res = await repoWith(mock).cashOnDeliveryPlaceOrder(
        addressID: '2', orderNote: 'leave at door', couponCode: 'SAVE20');

    expect(res.isSuccess, true);
    expect(res.response!.data['order_ids'], 123);
    expect(res.response!.data['new_user'], false);
    expect(body, {
      'address_id': 2,
      'payment_type': 'cod',
      'coupon_code': 'SAVE20',
      'note': 'leave at door',
    });
  });

  test('without a delivery address nothing is ordered', () async {
    var asked = false;
    final mock = MockClient((req) async {
      asked = true;
      return envelope(1, {'order_id': 1});
    });
    for (final id in [null, '']) {
      final res = await repoWith(mock).cashOnDeliveryPlaceOrder(addressID: id);
      expect(res.isSuccess, false);
    }
    expect(asked, false);
  });

  test('a place_order refusal maps to an error (shown by ApiChecker)',
      () async {
    final mock = MockClient((req) async {
      return envelope(0, {'code': 'out_of_stock'},
          message: 'Product has out of stock.');
    });
    final res = await repoWith(mock).cashOnDeliveryPlaceOrder(addressID: '2');
    expect(res.isSuccess, false);
    expect(res.error.toString(), contains('out of stock'));
  });
}
