import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo_interface.dart';
import 'package:syriapharmacy/features/product/domain/repositories/product_repository.dart';

import 'store_syria_catalogue_mapping.dart';
import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` CATALOGUE adapter.
///
/// Config-selected implementation behind the existing `ProductRepositoryInterface`
/// (it EXTENDS the legacy [ProductRepository]), wired by the DI container only when
/// the merchant document selects `api.backend == 'store_syria_v1'`; the legacy
/// 6amMart adapter stays the default. The base URL and store slug come from
/// `MerchantRuntimeConfig` through [StoreSyriaV1Client] — never hard-coded.
///
/// This slice overrides the CATEGORY / BRAND product browse
/// ([getBrandOrCategoryProductList]) onto `GET api/v1/{slug}/products`
/// (`category_id` | `brand_id`, `q`, `per_page`, `page`) and translates the v1
/// list envelope
/// (`{products:[{id,name,slug,category_id,price,sale_price,final_price,
/// cover_image_url,average_rating,stock_status,product_stock}], pagination:{total,
/// per_page,current_page,last_page}, is_search}`) into the legacy paged body the
/// product controller parses with `ProductModel.fromJson` (`{total_size, limit,
/// offset, products:[...]}`).
///
/// MAPPING NOTES (each verified against `product_model.dart`):
///  * The map is BUILT IN DART so every field carries the exact type the strict
///    parses require. Only display fields are emitted; every other field is
///    OMITTED (all null-guarded in `Product.fromJson`), which keeps the display-
///    only reads away from the fields a bad type would crash on.
///  * `unit_price` is coerced to a Dart `double` (the model calls `.toDouble()`,
///    which a String would crash); the v1 `price`/`final_price` can arrive as an
///    int or a double on the wire, so both are normalised with `(x as num)`.
///  * `discount` carries the `price - final_price` delta with `discount_type:
///    'amount'`, so the card renders the same final price the backend computed.
///    The AUTHORITATIVE line/cart total is still the server's at cart/checkout
///    (the backend tags detail `pricing_note: display_only_authoritative_at_checkout`).
///  * `reviews_avg_rating` is a `String?` field assigned directly by the model, so
///    the numeric v1 `average_rating` is STRINGIFIED — a raw num there throws a
///    `type 'double' is not a subtype of type 'String?'` at parse time.
///  * `thumbnail_full_url` is the `{key,path,status}` shape `ImageFullUrl` reads;
///    `status: 200` keeps the path (a non-200 blanks it by design).
///
/// Paging: the legacy controller passes a 1-based `offset` as the page it wants
/// and reads back `total_size`/`offset` to decide whether more pages exist, so
/// `offset -> page` and the legacy `limit` (10) -> `per_page`; the translated
/// body echoes `offset = pagination.current_page` and `total_size =
/// pagination.total`.
class StoreSyriaCatalogueRepository extends ProductRepository {
  StoreSyriaCatalogueRepository({
    required super.dioClient,
    required super.dataSyncRepoInterface,
    required this.client,
  });

  final StoreSyriaV1Client client;

  static const int _legacyPageSize = kStoreSyriaLegacyPageSize;

  Response _legacy(Map<String, dynamic> data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  @override
  Future<ApiResponseModel> getBrandOrCategoryProductList({
    required bool isBrand,
    required int id,
    String searchProduct = '',
    required int offset,
  }) async {
    try {
      final env = await client.get('products', query: {
        if (isBrand) 'brand_id': id else 'category_id': id,
        if (searchProduct.trim().isNotEmpty) 'q': searchProduct.trim(),
        'per_page': _legacyPageSize,
        'page': offset,
      });
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Could not load products.');
      }
      return ApiResponseModel.withSuccess(
          _legacy(storeSyriaProductListToLegacy(env.data)));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaCatalogueRepository build({
    required DioClient dioClient,
    required DataSyncRepoInterface dataSyncRepoInterface,
    required String apiBaseUrl,
    required String storeSlug,
    SharedPreferences? sharedPreferences,
    http.Client? httpClient,
  }) =>
      StoreSyriaCatalogueRepository(
        dioClient: dioClient,
        dataSyncRepoInterface: dataSyncRepoInterface,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
