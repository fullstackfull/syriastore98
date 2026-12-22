import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_catalogue_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo.dart';
import 'package:syriapharmacy/features/product/domain/models/product_model.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 CATALOGUE adapter.
///
/// Proves the adapter speaks the api/v1 `GET /products` contract and translates
/// its list envelope into the legacy paged body the product controller parses
/// with `ProductModel.fromJson` — with no network, using package:http MockClient.
/// The endpoint + wrapper shape match `app/Http/Controllers/Api/V1/
/// CatalogueController@products` and `tests/Contract/CustomerApiV1ContractTest`
/// on the backend.
void main() {
  const base = 'https://api.example.test';
  const slug = 'acme';

  late SharedPreferences prefs;
  late DioClient dioClient;
  late DataSyncRepo dataSync;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    prefs = await SharedPreferences.getInstance();
    dioClient = DioClient(base, Dio(),
        loggingInterceptor: LoggingInterceptor(), sharedPreferences: prefs);
    dataSync = DataSyncRepo(dioClient: dioClient, sharedPreferences: prefs);
  });

  StoreSyriaCatalogueRepository repoWith(http.Client httpClient) =>
      StoreSyriaCatalogueRepository(
        dioClient: dioClient,
        dataSyncRepoInterface: dataSync,
        client: StoreSyriaV1Client(
            httpClient: httpClient, apiBaseUrl: base, storeSlug: slug),
      );

  http.Response envelope(int status, Map<String, dynamic> data,
          {String message = '', int httpStatus = 200}) =>
      http.Response(
          jsonEncode({'status': status, 'message': message, 'data': data}),
          httpStatus,
          headers: {'content-type': 'application/json'});

  Map<String, dynamic> listPayload(List<Map<String, dynamic>> products,
          {int total = 0,
          int perPage = 10,
          int currentPage = 1,
          bool isSearch = false}) =>
      {
        'products': products,
        'pagination': {
          'total': total,
          'per_page': perPage,
          'current_page': currentPage,
          'last_page': (total / perPage).ceil(),
        },
        'is_search': isSearch,
      };

  Map<String, dynamic> v1Product({
    required int id,
    required String name,
    required double price,
    double? finalPrice,
    int? stock,
    String? cover,
    num rating = 0,
  }) =>
      {
        'id': id,
        'name': name,
        'slug': 'p-$id',
        'category_id': 5,
        'price': price,
        'sale_price': finalPrice ?? 0,
        'final_price': finalPrice ?? price,
        'cover_image_url': cover,
        'average_rating': rating,
        'stock_status': 'in_stock',
        'product_stock': stock,
      };

  test(
      'category browse hits GET products with category_id/per_page/page and '
      'the body parses into ProductModel with pinned types', () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      expect(req.method, 'GET');
      expect(req.url.path, '/api/v1/$slug/products');
      return envelope(
          1,
          listPayload([
            v1Product(
                id: 11,
                name: 'Aspirin',
                price: 10.0,
                finalPrice: 8.5,
                stock: 4,
                cover: 'https://cdn.test/a.png',
                rating: 4.5),
            v1Product(id: 12, name: 'Bandage', price: 3.0, stock: 0),
          ], total: 2, perPage: 10, currentPage: 1),
          message: 'Products loaded.');
    });

    final ApiResponseModel res = await repoWith(mock)
        .getBrandOrCategoryProductList(isBrand: false, id: 5, offset: 1);

    expect(res.isSuccess, true);
    expect(seen.queryParameters['category_id'], '5');
    expect(seen.queryParameters.containsKey('brand_id'), false);
    expect(seen.queryParameters['per_page'], '10');
    expect(seen.queryParameters['page'], '1');

    final model = ProductModel.fromJson(res.response!.data);
    expect(model.totalSize, 2);
    expect(model.offset, 1);
    expect(model.limit, 10);
    expect(model.products!.length, 2);

    final p = model.products!.first;
    expect(p.id, 11);
    expect(p.name, 'Aspirin');
    expect(p.unitPrice, 10.0);
    // discount = price - final_price = 10.0 - 8.5
    expect(p.discount, closeTo(1.5, 1e-9));
    expect(p.discountType, 'amount');
    expect(p.currentStock, 4);
    expect(p.thumbnailFullUrl!.path, 'https://cdn.test/a.png');
    expect(p.reviewsAvgRating, '4.5'); // numeric rating stringified
    expect(p.status, 1);

    // A product with no final price and no stock maps to zero discount / 0 stock.
    final q = model.products![1];
    expect(q.discount, 0.0);
    expect(q.currentStock, 0);
  });

  test(
      'brand browse sends brand_id (not category_id) and forwards the search '
      'term + requested page', () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      return envelope(1, listPayload([], total: 0, currentPage: 3));
    });

    await repoWith(mock).getBrandOrCategoryProductList(
        isBrand: true, id: 9, searchProduct: 'cough', offset: 3);

    expect(seen.queryParameters['brand_id'], '9');
    expect(seen.queryParameters.containsKey('category_id'), false);
    expect(seen.queryParameters['q'], 'cough');
    expect(seen.queryParameters['page'], '3');
  });

  test(
      'a price that arrives as an integer on the wire is coerced to a double '
      'so ProductModel.fromJson(.toDouble()) does not crash', () async {
    final mock = MockClient((req) async => envelope(
        1,
        listPayload([
          // price/final_price as JSON integers (num -> int after decode)
          {
            'id': 20,
            'name': 'IntPriced',
            'slug': 'p-20',
            'price': 12,
            'final_price': 12,
            'cover_image_url': null,
            'average_rating': 0,
            'product_stock': 2,
          }
        ], total: 1)));

    final res = await repoWith(mock)
        .getBrandOrCategoryProductList(isBrand: false, id: 1, offset: 1);
    final model = ProductModel.fromJson(res.response!.data);
    expect(model.products!.single.unitPrice, 12.0);
    expect(model.products!.single.unitPrice, isA<double>());
    expect(model.products!.single.discount, 0.0);
  });

  test(
      'a v1 business refusal (HTTP 200 status:0) maps to an error response, '
      'never a success', () async {
    final mock = MockClient((req) async => envelope(
        0, {'code': 'store_unavailable'},
        message: 'Store unavailable.'));

    final res = await repoWith(mock)
        .getBrandOrCategoryProductList(isBrand: false, id: 1, offset: 1);

    expect(res.isSuccess, false);
    expect(res.response, isNull);
    expect(res.error.toString(), contains('Store unavailable.'));
  });
}
