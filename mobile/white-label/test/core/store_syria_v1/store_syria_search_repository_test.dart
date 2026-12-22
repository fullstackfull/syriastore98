import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_search_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/product/domain/models/product_model.dart';

/// Phase 07 (Amendment 04) — Stream B: the Store Syria api/v1 SEARCH adapter.
///
/// Proves the adapter speaks `GET /search`, forwards the facets the v1 contract
/// supports (single `category_id`/`brand_id`, price range, a v1 `sort`), and
/// translates the list envelope into the legacy body the search controller
/// parses with `ProductModel.fromJson` — no network, MockClient. Endpoint +
/// wrapper match `CatalogueController@search`/`listProducts` and
/// `tests/Contract/CustomerApiV1ContractTest`.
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

  StoreSyriaSearchRepository repoWith(http.Client httpClient) =>
      StoreSyriaSearchRepository(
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

  Map<String, dynamic> listPayload(List<Map<String, dynamic>> products,
          {int total = 0, int perPage = 20, int currentPage = 1}) =>
      {
        'products': products,
        'pagination': {
          'total': total,
          'per_page': perPage,
          'current_page': currentPage,
          'last_page': 1,
        },
        'is_search': true,
      };

  Map<String, dynamic> v1Product(int id, String name, double price) => {
        'id': id,
        'name': name,
        'slug': 'p-$id',
        'category_id': 5,
        'price': price,
        'sale_price': 0,
        'final_price': price,
        'cover_image_url': null,
        'average_rating': 0,
        'product_stock': 3,
      };

  Future<ApiResponseModel> search(
    http.Client mock, {
    String query = 'aspirin',
    String? category,
    String? brand,
    String? sort,
    String? priceMin,
    String? priceMax,
    int offset = 1,
  }) =>
      repoWith(mock).getSearchProductList(query, category, brand, null, null,
          sort, priceMin, priceMax, offset, 'all');

  test('search hits GET search with q/per_page/page and parses the list body',
      () async {
    late Uri seen;
    final mock = MockClient((req) async {
      seen = req.url;
      expect(req.method, 'GET');
      expect(req.url.path, '/api/v1/$slug/search');
      return envelope(1, listPayload([v1Product(31, 'Aspirin', 9.0)], total: 1),
          message: 'Products loaded.');
    });

    final res = await search(mock, query: 'aspirin', offset: 1);
    expect(res.isSuccess, true);
    expect(seen.queryParameters['q'], 'aspirin');
    expect(seen.queryParameters['per_page'], '20');
    expect(seen.queryParameters['page'], '1');

    final model = ProductModel.fromJson(res.response!.data);
    expect(model.limit, 20);
    expect(model.products!.single.id, 31);
    expect(model.products!.single.unitPrice, 9.0);
  });

  test(
      'a single-id category facet is forwarded, a multi-id facet is omitted '
      '(GAP-V1-06)', () async {
    late Uri single;
    await search(MockClient((req) async {
      single = req.url;
      return envelope(1, listPayload([]));
    }), category: '[5]', brand: '[9]');
    expect(single.queryParameters['category_id'], '5');
    expect(single.queryParameters['brand_id'], '9');

    late Uri multi;
    await search(MockClient((req) async {
      multi = req.url;
      return envelope(1, listPayload([]));
    }), category: '[5,6]');
    expect(multi.queryParameters.containsKey('category_id'), false);
  });

  test(
      'sort is forwarded only when it is a v1 token; price range passes '
      'through', () async {
    late Uri v1sort;
    await search(MockClient((req) async {
      v1sort = req.url;
      return envelope(1, listPayload([]));
    }), sort: 'price_asc', priceMin: '5', priceMax: '50');
    expect(v1sort.queryParameters['sort'], 'price_asc');
    expect(v1sort.queryParameters['min_price'], '5');
    expect(v1sort.queryParameters['max_price'], '50');

    late Uri legacySort;
    await search(MockClient((req) async {
      legacySort = req.url;
      return envelope(1, listPayload([]));
    }), sort: 'low-high');
    expect(legacySort.queryParameters.containsKey('sort'), false);
  });

  test(
      'a v1 refusal (HTTP 200 status:0 query_required) maps to an error, never '
      'a success', () async {
    final mock = MockClient((req) async => envelope(
        0, {'code': 'query_required'},
        message: 'A search term is required.'));
    final res = await search(mock, query: '');
    expect(res.isSuccess, false);
    expect(res.response, isNull);
    expect(res.error.toString(), contains('search term'));
  });
}
