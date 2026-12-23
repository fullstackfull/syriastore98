/// Phase 07 (Amendment 04) — shared Store Syria `api/v1` catalogue mapping.
///
/// One source of truth for translating a v1 product list envelope into the
/// legacy `ProductModel` body the product/search controllers parse. Both the
/// catalogue browse adapter and the search adapter use these, so the strict-type
/// rules below live in exactly one place (a second copy of this mapping would be
/// the "duplicated figure/logic" hazard the project records — a divergent copy
/// that still passes its own test).
///
/// Every field is emitted in the exact type `Product.fromJson` /
/// `ProductModel.fromJson` parse strictly (verified against
/// `features/product/domain/models/product_model.dart`):
///  * only display fields are emitted; all others are OMITTED (null-guarded in
///    the model), keeping display-only reads away from the fields a wrong type
///    would crash on;
///  * `unit_price` is coerced to `double` (the model calls `.toDouble()`); the
///    v1 `price`/`final_price` can arrive as int or double, so `(x as num)`;
///  * `discount` = `price - final_price` with `discount_type: 'amount'`, so the
///    card renders the backend's final price (the authoritative total is still
///    the server's at cart/checkout);
///  * `reviews_avg_rating` is STRINGIFIED — the model assigns it to a `String?`
///    field, so a raw numeric value throws at parse time;
///  * `thumbnail_full_url` is the `{key,path,status}` shape `ImageFullUrl` reads
///    (`status: 200` keeps the path; a non-200 blanks it by design).
library;

import 'store_syria_cart_mapping.dart';

const int kStoreSyriaLegacyPageSize = 10;

double storeSyriaNum(dynamic v) =>
    v is num ? v.toDouble() : (double.tryParse('$v') ?? 0.0);

/// Translate one v1 `productArray` into the legacy display map.
Map<String, dynamic> storeSyriaProductToLegacy(Map<String, dynamic> v) {
  final price = storeSyriaNum(v['price']);
  final finalPrice =
      v['final_price'] != null ? storeSyriaNum(v['final_price']) : price;
  final delta = price - finalPrice;
  final discount = delta > 0 ? delta : 0.0;

  return <String, dynamic>{
    'id': v['id'],
    'name': v['name'],
    'slug': v['slug'],
    'unit_price': price,
    'discount': discount,
    'discount_type': 'amount',
    'current_stock': storeSyriaStock(v),
    'thumbnail_full_url': <String, dynamic>{
      'key': 'cover',
      'path': v['cover_image_url'],
      'status': 200,
    },
    'reviews_avg_rating': v['average_rating']?.toString(),
    'status': 1,
  };
}

/// Translate a v1 `{products, pagination, is_search}` payload (the envelope
/// `data`) into the legacy `ProductModel` body `{total_size, limit, offset,
/// products}`.
Map<String, dynamic> storeSyriaProductListToLegacy(
  Map<String, dynamic> data, {
  int defaultPerPage = kStoreSyriaLegacyPageSize,
}) {
  final rawProducts = data['products'];
  final products = (rawProducts is List ? rawProducts : const <dynamic>[])
      .whereType<Map>()
      .map((p) => storeSyriaProductToLegacy(p.cast<String, dynamic>()))
      .toList();

  final pagination = data['pagination'];
  final page = pagination is Map ? pagination : const <String, dynamic>{};

  return <String, dynamic>{
    'total_size': page['total'] ?? products.length,
    'limit': page['per_page'] ?? defaultPerPage,
    'offset': page['current_page'] ?? 1,
    'products': products,
  };
}
