import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_coupon_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 COUPON adapter
/// (B05). No network, MockClient. Apply reuses WorkDo `ApiController@apply_coupon`
/// (server-authoritative).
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

  StoreSyriaCouponRepository repoWith(http.Client httpClient) =>
      StoreSyriaCouponRepository(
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

  test(
      'apply reads the server sub_total then posts the coupon, returning the '
      'server-calculated discount', () async {
    Map<String, dynamic>? applyBody;
    final mock = MockClient((req) async {
      if (req.method == 'GET' && req.url.path == '/api/v1/$slug/cart') {
        return envelope(1, {'sub_total': '180.00', 'product_list': []});
      }
      expect(req.url.path, '/api/v1/$slug/cart/apply-coupon');
      applyBody = jsonDecode(req.body) as Map<String, dynamic>;
      return envelope(
          1,
          {
            // A 10% coupon: its own number is the rate, `amount` is the money.
            'coupon_discount_amount': '10.00',
            'amount': '20.00',
            'coupon_code': 'SAVE20',
          },
          message: 'Coupon code applied successfully.');
    });

    final ApiResponseModel res = await repoWith(mock).get('SAVE20');
    expect(res.isSuccess, true);
    expect(res.response!.statusCode, 200);
    expect(res.response!.data['coupon_discount'], 20.0);
    expect(applyBody!['coupon_code'], 'SAVE20');
    expect(applyBody!['sub_total'],
        180.0); // the server's subtotal, not a client figure
  });

  test(
      'a coupon refusal is surfaced as a non-200 carrying the server message '
      '(no invented discount)', () async {
    final mock = MockClient((req) async {
      if (req.method == 'GET' && req.url.path == '/api/v1/$slug/cart') {
        return envelope(1, {'sub_total': '50.00', 'product_list': []});
      }
      return envelope(0, {'code': 'expired'},
          message: 'This coupon has expired.');
    });

    final res = await repoWith(mock).get('OLD');
    expect(res.isSuccess,
        true); // the controller inspects statusCode, not isSuccess
    expect(res.response!.statusCode, 403);
    expect(res.response!.data, 'This coupon has expired.');
  });

  test('getAvailableCouponList returns an honest empty list (no v1 promo list)',
      () async {
    final mock = MockClient((req) async => envelope(1, {}));
    final res = await repoWith(mock).getAvailableCouponList();
    expect(res.isSuccess, true);
    expect(res.response!.data['coupons'], isEmpty);
  });
}
