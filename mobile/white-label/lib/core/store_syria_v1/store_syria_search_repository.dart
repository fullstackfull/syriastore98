import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/search_product/domain/repositories/search_product_repository.dart';

import 'store_syria_catalogue_mapping.dart';
import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` SEARCH adapter.
///
/// Config-selected implementation behind the existing
/// `SearchProductRepositoryInterface` (it EXTENDS the legacy
/// [SearchProductRepository]), wired only when the merchant document selects
/// `api.backend == 'store_syria_v1'`; the legacy 6amMart adapter is the default.
///
/// Overrides the product search ([getSearchProductList]) onto
/// `GET api/v1/{slug}/search` (`q`, `per_page`, `page`, `min_price`, `max_price`,
/// `sort`, and a single `category_id`/`brand_id`), translating the same list
/// envelope the browse list returns into the legacy `ProductModel` body via the
/// shared [storeSyriaProductListToLegacy] mapping.
///
/// FIDELITY LIMITS (recorded as GAP-V1-06, degraded-but-honest):
///  * the legacy facets are JSON ARRAYS of ids; the v1 search takes a single
///    `category_id`/`brand_id`, so a facet is forwarded only when its array holds
///    exactly one id — a multi-select is omitted (the backend returns the
///    result unfiltered by that facet) rather than guessed at;
///  * author/publisher facets have no v1 equivalent and are dropped;
///  * `sort` is forwarded only when it is already a v1 token
///    (`price_asc`/`price_desc`/`rating`/`oldest`); any other legacy token is
///    omitted and the backend's default (newest) applies;
///  * name suggestions (`getSearchProductName`) have no v1 door and stay on the
///    legacy adapter (inherited).
class StoreSyriaSearchRepository extends SearchProductRepository {
  StoreSyriaSearchRepository({
    required super.dioClient,
    required super.sharedPreferences,
    required this.client,
  });

  final StoreSyriaV1Client client;

  static const int _searchPageSize = 20;
  static const Set<String> _v1SortTokens = {
    'price_asc',
    'price_desc',
    'rating',
    'oldest',
    'newest',
  };

  @override
  Future<ApiResponseModel> getSearchProductList(
    String query,
    String? categoryIds,
    String? brandIds,
    String? authorIds,
    String? publishingIds,
    String? sort,
    String? priceMin,
    String? priceMax,
    int offset,
    String? productType,
  ) async {
    try {
      final env = await client.get('search', query: {
        'q': query,
        'per_page': _searchPageSize,
        'page': offset,
        if (_singleId(categoryIds) != null)
          'category_id': _singleId(categoryIds),
        if (_singleId(brandIds) != null) 'brand_id': _singleId(brandIds),
        if (_nonEmpty(priceMin)) 'min_price': priceMin,
        if (_nonEmpty(priceMax)) 'max_price': priceMax,
        if (sort != null && _v1SortTokens.contains(sort)) 'sort': sort,
      });
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Search is unavailable.');
      }
      return ApiResponseModel.withSuccess(_legacy(storeSyriaProductListToLegacy(
          env.data,
          defaultPerPage: _searchPageSize)));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  Response _legacy(Map<String, dynamic> data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  /// A legacy facet is a JSON array string (e.g. `[5]`) or `'[]'`. Forward a
  /// single id; omit for empty or multi-valued (v1 takes one — GAP-V1-06).
  static int? _singleId(String? raw) {
    if (raw == null || raw.trim().isEmpty) return null;
    try {
      final decoded = jsonDecode(raw);
      if (decoded is List && decoded.length == 1) {
        final v = decoded.first;
        if (v is int) return v;
        return int.tryParse('$v');
      }
    } catch (_) {
      // Not a JSON array — a bare id string is also acceptable.
      return int.tryParse(raw.trim());
    }
    return null;
  }

  static bool _nonEmpty(String? s) => s != null && s.trim().isNotEmpty;

  static StoreSyriaSearchRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaSearchRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
