import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_product_details_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/product_details/domain/models/product_details_model.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 PRODUCT-DETAIL
/// adapter (B11). No network, MockClient. detail reuses the B01 slug door
/// `GET products/by-slug/{slug}` (body == `CatalogueController@show`).
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
  });

  StoreSyriaProductDetailsRepository repoWith(http.Client httpClient) =>
      StoreSyriaProductDetailsRepository(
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
      'get(slug) hits the by-slug door and the body parses into '
      'ProductDetailsModel with pinned types + variant ids', () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      return envelope(1, {
        'product': {
          'id': 11,
          'name': 'Aspirin',
          'slug': 'p-11',
          'price': 10.0,
          'sale_price': 8.0,
          'final_price': 8.0,
          'cover_image_url': 'https://cdn/a.png',
          'average_rating': 4.5,
          'stock_status': 'in_stock',
          'product_stock': 12,
          'description': 'desc',
          'detail': 'full detail',
          'variant_product': 1,
          'images': [
            {'id': 1, 'image_url': 'https://cdn/1.png'},
          ],
          'variants': [
            {
              'id': 55,
              'variant': 'Large',
              'sku': 'A-L',
              'price': 9.0,
              'product_stock': 3
            },
          ],
          'pricing_note': 'display_only_authoritative_at_checkout',
        },
      });
    });

    final ApiResponseModel res = await repoWith(mock).get('p-11');
    expect(res.isSuccess, true);
    expect(seen.path, '/api/v1/$slug/products/by-slug/p-11');

    final d = ProductDetailsModel.fromJson(res.response!.data);
    expect(d.id, 11);
    expect(d.name, 'Aspirin');
    expect(d.unitPrice, 10.0);
    expect(d.discount, closeTo(2.0, 1e-9)); // 10 - 8
    expect(d.currentStock, 12);
    expect(d.variantProduct, 1);
    // the variant carries the numeric v1 id for a later add-to-cart (GAP-V1-09)
    expect(d.variation!.single.type, 'Large');
    expect(d.variation!.single.price, 9.0);
  });

  test('a not-found slug maps to an error', () async {
    final mock = MockClient((req) async =>
        envelope(0, {'code': 'not_found'}, message: 'Product not found.'));
    final res = await repoWith(mock).get('ghost');
    expect(res.isSuccess, false);
    expect(res.response, isNull);
  });
}
