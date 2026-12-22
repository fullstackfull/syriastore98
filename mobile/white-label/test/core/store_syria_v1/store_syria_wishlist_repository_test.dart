import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_wishlist_repository.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/wishlist/domain/models/wishlist_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 WISHLIST adapter.
///
/// Proves the adapter carries the bearer token (never a customer_id), speaks the
/// v1 wishlist contract, and translates the list into the bare `[{product_id,
/// product_full_info}]` the wishlist controller parses with
/// `WishlistModel.fromJson`. No network, MockClient. Matches
/// `WishlistReviewController@{wishlist,add,remove}`.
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

  StoreSyriaWishlistRepository repoWith(http.Client httpClient) =>
      StoreSyriaWishlistRepository(
        dioClient: dioClient,
        sharedPreferences: prefs,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = '', int httpStatus = 200}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}),
          httpStatus,
          headers: {'content-type': 'application/json'});

  Map<String, dynamic> wishItem(int id, String name, double price,
          {double? finalPrice, String? cover}) =>
      {
        'product_id': id,
        'name': name,
        'price': price,
        'final_price': finalPrice ?? price,
        'cover_image_url': cover,
      };

  test(
      'getWishList carries the bearer token and maps to the legacy '
      '[{product_id, product_full_info}] list', () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.method, 'GET');
      expect(req.url.path, '/api/v1/$slug/wishlist');
      return envelope(1, {
        'wishlist': [
          wishItem(11, 'Aspirin', 10.0,
              finalPrice: 8.0, cover: 'https://c/a.png'),
          wishItem(12, 'Bandage', 3.0),
        ],
        'count': 2,
      });
    });

    final ApiResponseModel res = await repoWith(mock).getWishList();
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');

    final list = (res.response!.data as List)
        .map((e) => WishlistModel.fromJson(e as Map<String, dynamic>))
        .toList();
    expect(list.length, 2);
    expect(list.first.productId, 11);
    expect(list.first.productFullInfo!.id, 11);
    expect(list.first.productFullInfo!.name, 'Aspirin');
    expect(list.first.productFullInfo!.unitPrice, 10.0);
    expect(list.first.productFullInfo!.discount, closeTo(2.0, 1e-9));
    expect(
        list.first.productFullInfo!.thumbnailFullUrl!.path, 'https://c/a.png');
  });

  test('a search term filters the wishlist by product name client-side',
      () async {
    final mock = MockClient((req) async => envelope(1, {
          'wishlist': [
            wishItem(11, 'Aspirin', 10.0),
            wishItem(12, 'Bandage', 3.0),
          ],
          'count': 2,
        }));

    final res = await repoWith(mock).getWishList(search: 'asp');
    final list = (res.response!.data as List);
    expect(list.length, 1);
    expect((list.first as Map)['product_id'], 11);
  });

  test('add posts product_id (no customer_id) with the bearer token', () async {
    late http.Request seen;
    final mock = MockClient((req) async {
      seen = req;
      expect(req.method, 'POST');
      expect(req.url.path, '/api/v1/$slug/wishlist');
      final body = jsonDecode(req.body) as Map<String, dynamic>;
      expect(body['product_id'], 11);
      expect(body.containsKey('customer_id'), false);
      return envelope(1, {'added': true, 'count': 1});
    });

    final res = await repoWith(mock).add(11);
    expect(res.isSuccess, true);
    expect(seen.headers['authorization'], 'Bearer tok-xyz');
  });

  test('delete targets wishlist/{productId}', () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      expect(req.method, 'DELETE');
      return envelope(1, {'removed': true, 'count': 0});
    });

    final res = await repoWith(mock).delete(11);
    expect(res.isSuccess, true);
    expect(seen.path, '/api/v1/$slug/wishlist/11');
  });

  test('a v1 refusal maps to an error, never a success', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'forbidden'}, message: 'Not allowed.'));
    final res = await repoWith(mock).getWishList();
    expect(res.isSuccess, false);
    expect(res.response, isNull);
  });
}
