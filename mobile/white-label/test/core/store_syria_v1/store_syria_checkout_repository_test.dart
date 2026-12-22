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

  Map<String, dynamic> addressesData() => {
        'addresses': [
          {
            'id': 2,
            'full_name': 'Sam Shopper',
            'phone': '0999',
            'country_id': 5,
            'state_id': 9,
            'city_id': 20,
            'address': '12 Main St',
          },
        ],
      };

  test(
      'COD resolves the address into billing_info ids, posts payment_type cod '
      'with NO amount, and returns order_ids', () async {
    Map<String, dynamic>? checkoutBody;
    final mock = MockClient((req) async {
      if (req.method == 'GET' && req.url.path == '/api/v1/$slug/addresses') {
        return envelope(1, addressesData());
      }
      expect(req.url.path, '/api/v1/$slug/checkout');
      checkoutBody = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(1, {'order_id': 123, 'slug': slug},
          message: 'Order placed.');
    });

    final ApiResponseModel res = await repoWith(mock).cashOnDeliveryPlaceOrder(
        addressID: '2', orderNote: 'leave at door', couponCode: 'SAVE20');

    expect(res.isSuccess, true);
    expect(res.response!.data['order_ids'], 123);
    expect(res.response!.data['new_user'], false);

    // billing_info carries the address GEO IDS; payment is cod; NO amount sent.
    expect(checkoutBody!['payment_type'], 'cod');
    final bi = checkoutBody!['billing_info'] as Map<String, dynamic>;
    expect(bi['delivery_country'], 5);
    expect(bi['delivery_state'], 9);
    expect(bi['delivery_city'], 20);
    expect(bi['billing_user_telephone'], '0999');
    expect(bi['firstname'], 'Sam Shopper');
    expect(checkoutBody!.containsKey('amount'), false);
    expect(checkoutBody!.containsKey('total'), false);
    expect(checkoutBody!['coupon_code'], 'SAVE20');
    expect(checkoutBody!['order_note'], 'leave at door');
  });

  test(
      'an unknown/missing delivery address asks the shopper to choose one '
      '(no checkout POST)', () async {
    var postedCheckout = false;
    final mock = MockClient((req) async {
      if (req.method == 'GET') return envelope(1, addressesData());
      postedCheckout = true;
      return envelope(1, {'order_id': 1});
    });
    final res = await repoWith(mock).cashOnDeliveryPlaceOrder(addressID: '999');
    expect(res.isSuccess, false);
    expect(postedCheckout, false);
  });

  test('a place_order refusal maps to an error (shown by ApiChecker)',
      () async {
    final mock = MockClient((req) async {
      if (req.method == 'GET') return envelope(1, addressesData());
      return envelope(0, {'code': 'out_of_stock'},
          message: 'Product has out of stock.');
    });
    final res = await repoWith(mock).cashOnDeliveryPlaceOrder(addressID: '2');
    expect(res.isSuccess, false);
    expect(res.error.toString(), contains('out of stock'));
  });
}
