import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/product_details/domain/repositories/product_details_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_cart_mapping.dart';
import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` PRODUCT-DETAIL adapter
/// (B11), unblocked by the B01 backend door `GET products/by-slug/{slug}`.
///
/// Config-selected implementation behind `ProductDetailsRepositoryInterface` (it
/// EXTENDS the legacy [ProductDetailsRepository]); the legacy 6amMart adapter is
/// the default. The app fetches detail by SLUG (`ProductDetailsController` calls
/// `get(slug)`), which the v1 id-based `show` door could not serve — B01 added
/// the slug door whose body is byte-identical to `show()`.
///
/// `get(slug)` → `GET api/v1/{slug}/products/by-slug/{slug}` → translate the v1
/// product (`productArray` + description/detail/specification/variant_product/
/// images/variants/pricing_note) into the `ProductDetailsModel` body. Every
/// field `ProductDetailsModel.fromJson` parses WITHOUT a null guard is supplied
/// in the exact type it requires: `variant_product` (int), `attributes`
/// (`cast<int>` → a list), `unit_price`/`discount` (double, from the v1 prices),
/// `purchase_price`/`shipping_cost` (0.0 — merchant cost/shipping are not
/// customer-facing on detail and the authoritative figures are the server's at
/// cart/checkout), `request_status` (1 — the product is status 1). Variants
/// carry the numeric v1 variant id so a later variant add-to-cart can send it
/// (GAP-V1-09). The authoritative price is still the server's at checkout
/// (`pricing_note: display_only_authoritative_at_checkout`).
class StoreSyriaProductDetailsRepository extends ProductDetailsRepository {
  StoreSyriaProductDetailsRepository({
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
  Future<ApiResponseModel> get(String productID,
      {int offset = 1, int limit = 10}) async {
    try {
      final env =
          await client.get('products/by-slug/$productID', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Product not found.');
      }
      final p = env.data['product'];
      final v =
          p is Map ? p.cast<String, dynamic>() : const <String, dynamic>{};

      final price = storeSyriaMoney(v['price']);
      final finalPrice =
          v['final_price'] != null ? storeSyriaMoney(v['final_price']) : price;
      final discount = (price - finalPrice) > 0 ? (price - finalPrice) : 0.0;

      final images = (v['images'] is List ? v['images'] : const <dynamic>[])
          .whereType<Map>()
          .map((i) => <String, dynamic>{
                'key': 'image',
                'path': (i.cast<String, dynamic>())['image_url'],
                'status': 200,
              })
          .toList();

      final variants =
          (v['variants'] is List ? v['variants'] : const <dynamic>[])
              .whereType<Map>()
              .map((raw) {
        final x = raw.cast<String, dynamic>();
        return <String, dynamic>{
          'type': x['variant'],
          'price': storeSyriaMoney(x['final_price'] ?? x['price']),
          'sku': x['sku'],
          'qty': storeSyriaStock(x),
          'variant_id': x['id'], // numeric v1 variant id (GAP-V1-09 bridge)
        };
      }).toList();

      final body = <String, dynamic>{
        'id': v['id'],
        'name': v['name'],
        'slug': v['slug'],
        'variant_product': v['variant_product'] ?? 0,
        'attributes': <int>[],
        'product_type': 'physical',
        'unit_price': price,
        'purchase_price': 0.0,
        'discount': discount,
        'discount_type': 'amount',
        'shipping_cost': 0.0,
        'request_status': 1,
        'current_stock': storeSyriaStock(v),
        'status': 1,
        'details': v['detail'] ?? v['description'],
        'thumbnail_full_url': <String, dynamic>{
          'key': 'cover',
          'path': v['cover_image_url'],
          'status': 200,
        },
        'images_full_url': images,
        'variation': variants,
        'reviews_avg_rating': v['average_rating']?.toString(),
      };
      return ApiResponseModel.withSuccess(_legacy({'product': body, ...body}));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  static StoreSyriaProductDetailsRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaProductDetailsRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
