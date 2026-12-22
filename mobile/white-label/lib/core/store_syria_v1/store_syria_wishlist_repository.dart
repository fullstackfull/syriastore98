import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/wishlist/domain/repositories/wishlist_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_catalogue_mapping.dart';
import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` WISHLIST adapter.
///
/// Config-selected implementation behind `WishListRepositoryInterface` (it
/// EXTENDS the legacy [WishListRepository]), wired only when the merchant
/// document selects `api.backend == 'store_syria_v1'`; the legacy 6amMart
/// adapter is the default.
///
/// The v1 wishlist is keyed to the authenticated customer server-side (the
/// customer_id is NEVER sent — the backend reads it from the token), so the
/// adapter only carries the bearer token and the product id. It maps:
///  * `getWishList`/`getList` → `GET api/v1/{slug}/wishlist` → a bare list of
///    legacy `{product_id, product_full_info:{...}}` rows (the controller does
///    `response.data.forEach(WishlistModel.fromJson)`), each product built via
///    the shared [storeSyriaProductToLegacy] from the v1 item's
///    `{product_id,name,price,final_price,cover_image_url}`;
///  * `add(productId)` → `POST api/v1/{slug}/wishlist` `{product_id}`;
///  * `delete(productId)` → `DELETE api/v1/{slug}/wishlist/{productId}`.
///
/// The v1 wishlist has no server-side search; the legacy `search` argument is
/// honoured by a client-side name filter so the wishlist search box still works.
class StoreSyriaWishlistRepository extends WishListRepository {
  StoreSyriaWishlistRepository({
    required super.dioClient,
    required this.sharedPreferences,
    required this.client,
  });

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  String _token() =>
      sharedPreferences.getString(AppConstants.userLoginToken) ?? '';

  Response _legacy(dynamic data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  @override
  Future<ApiResponseModel> getWishList(
          {int? offset = 1, String? search = ''}) =>
      _fetch(search);

  @override
  Future<ApiResponseModel> getList({int? offset = 1, String? search = ''}) =>
      _fetch(search);

  Future<ApiResponseModel> _fetch(String? search) async {
    try {
      final env = await client.get('wishlist', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not load the wishlist.');
      }
      final raw = env.data['wishlist'];
      final items = (raw is List ? raw : const <dynamic>[]).whereType<Map>();
      final term = (search ?? '').trim().toLowerCase();

      final rows = <Map<String, dynamic>>[];
      for (final item in items) {
        final m = item.cast<String, dynamic>();
        final name = (m['name'] ?? '').toString();
        if (term.isNotEmpty && !name.toLowerCase().contains(term)) continue;
        rows.add(<String, dynamic>{
          'product_id': m['product_id'],
          'product_full_info': storeSyriaProductToLegacy(<String, dynamic>{
            'id': m['product_id'],
            'name': m['name'],
            'slug': m['slug'],
            'price': m['price'],
            'final_price': m['final_price'],
            'cover_image_url': m['cover_image_url'],
            'product_stock': m['product_stock'],
            'average_rating': m['average_rating'],
          }),
        });
      }
      return ApiResponseModel.withSuccess(_legacy(rows));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> add(int productID) async {
    try {
      final env = await client
          .post('wishlist', token: _token(), body: {'product_id': productID});
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not add to the wishlist.');
      }
      return ApiResponseModel.withSuccess(_legacy(env.data));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> delete(int productID) async {
    try {
      final env = await client.delete('wishlist/$productID', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not remove from the wishlist.');
      }
      return ApiResponseModel.withSuccess(_legacy(env.data));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaWishlistRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaWishlistRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
