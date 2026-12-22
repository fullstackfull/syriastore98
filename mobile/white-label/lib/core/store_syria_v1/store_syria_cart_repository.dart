import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/common/enums/data_source_enum.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo_interface.dart';
import 'package:syriapharmacy/features/cart/domain/models/cart_model.dart';
import 'package:syriapharmacy/features/cart/domain/repositories/cart_repository.dart';
import 'package:syriapharmacy/features/product/domain/models/product_model.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_cart_mapping.dart';
import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` CART adapter (B03/B04).
///
/// Config-selected implementation behind `CartRepositoryInterface` (it EXTENDS
/// the legacy [CartRepository]); wired only when the merchant document selects
/// `api.backend == 'store_syria_v1'`; the legacy 6amMart adapter is the default.
///
/// The v1 cart routes DELEGATE to WorkDo's `ApiController@{cart_list,addtocart,
/// cart_qty}`, so the adapter translates between WorkDo's cart shape and the
/// app's `CartModel` using the shared `store_syria_cart_mapping.dart` contract.
/// All cart routes are behind `v1.customer`, so the cart is the signed-in
/// customer's (keyed server-side from the bearer token) — there is NO guest cart
/// and `mergeGuestCart` is a no-op (GAP-V1-08); nothing about identity is
/// invented here.
///
/// SERVER AUTHORITY: the per-line prices are the server's own values (parsed, not
/// rounded); the app's cart screen re-displays them and the binding total with
/// coupon/tax/shipping is the server's at checkout. No authoritative total is
/// recomputed in Flutter.
///
/// WRITE BRIDGE (GAP-V1-09): the app edits a line by its cart-row id with an
/// absolute quantity; WorkDo's `cart_qty` is relative (increase/decrease/remove)
/// keyed by product_id+variant_id. The adapter bridges this with a cache of cart
/// lines populated from each list read, and translates an absolute change into
/// the matching number of increase/decrease steps. Products with variants are
/// added from `StoreSyriaProductSheet`, which knows the store's variant ids; the
/// legacy call carries only a variant's text, so it is refused here.
class StoreSyriaCartRepository extends CartRepository {
  StoreSyriaCartRepository({
    required super.dioClient,
    required super.dataSyncRepoInterface,
    required this.sharedPreferences,
    required this.client,
  });

  final SharedPreferences sharedPreferences;
  final StoreSyriaV1Client client;

  /// cart-row id -> line reference, refreshed on every list read (GAP-V1-09 bridge).
  final Map<int, StoreSyriaCartLineRef> _byCartId = {};

  String _token() =>
      sharedPreferences.getString(AppConstants.userLoginToken) ?? '';

  /// WorkDo cart_qty validates customer_id as present but authenticates by the
  /// token (verified in the handler), so the stored id — or a safe non-empty
  /// fallback — is correct and carries no cross-customer risk.
  String _customerId() =>
      sharedPreferences.getString(AppConstants.userId) ?? '0';

  Response _legacy(dynamic data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  /// Fetch + translate the cart into the bare legacy list the controller parses,
  /// refreshing the write cache.
  Future<ApiResponseModel> _fetchCart(String? couponCode) async {
    try {
      final env = await client.get('cart', token: _token(), query: {
        if (couponCode != null && couponCode.isNotEmpty)
          'coupon_code': couponCode
      });
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Could not load the cart.');
      }
      final productList = env.data['product_list'];
      _byCartId
        ..clear()
        ..addEntries(
            storeSyriaCartRefs(productList).map((r) => MapEntry(r.cartId, r)));
      final rows = (productList is List ? productList : const <dynamic>[])
          .whereType<Map>()
          .map((l) => storeSyriaCartLineToLegacy(l.cast<String, dynamic>()))
          .toList();
      return ApiResponseModel.withSuccess(_legacy(rows));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> getCartList({String? couponCode}) =>
      _fetchCart(couponCode);

  @override
  Future<ApiResponseModel<T>> getCartData<T>(
      {required DataSourceEnum source}) async {
    final res = await _fetchCart(null);
    if (res.isSuccess) {
      return ApiResponseModel<T>.withSuccess(res.response as T?);
    }
    return ApiResponseModel<T>.withError(res.error);
  }

  @override
  Future<ApiResponseModel> mergeGuestCart() async =>
      // No guest cart on v1 (GAP-V1-08): nothing to merge.
      ApiResponseModel.withSuccess(_legacy({'message': 'ok'}));

  @override
  Future<ApiResponseModel> addToCartListData(
      CartModelBody cart,
      List<ChoiceOptions> choiceOptions,
      List<int>? variationIndexes,
      int? buyNow,
      int? shippingMethodExist,
      int? shippingMethodId) async {
    final hasVariant =
        cart.variation != null || (cart.variantKey?.isNotEmpty ?? false);
    if (hasVariant) {
      // A variant's text does not name the store's variant: refuse rather than
      // add a wrong line.
      return ApiResponseModel.withError(
          'Selecting a variant is not available on this store yet.');
    }
    try {
      final env = await client.post('cart', token: _token(), body: {
        'product_id': cart.productId,
        'qty': cart.quantity,
      });
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not add to the cart.');
      }
      return ApiResponseModel.withSuccess(_legacy({
        'message': env.message.isNotEmpty ? env.message : 'Added to cart.',
        ...env.data,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> updateQuantity(int? key, int quantity) async {
    final ref = key != null ? _byCartId[key] : null;
    if (ref == null) {
      return ApiResponseModel.withError(
          'Please refresh your cart and try again.');
    }
    final delta = quantity - ref.qty;
    if (delta == 0) {
      return ApiResponseModel.withSuccess(
          _legacy({'message': 'Cart updated.'}));
    }
    // The store changes a quantity by one at a time.
    Future<V1Envelope> step(int by) async {
      final env = await client.post('cart/qty', token: _token(), body: {
        'customer_id': _customerId(),
        'product_id': ref.productId,
        'variant_id': ref.variantId,
        'quantity_type': by > 0 ? 'increase' : 'decrease',
      });
      if (env.ok) ref.qty += by;
      return env;
    }

    final before = ref.qty;
    try {
      while (ref.qty != quantity) {
        final env = await step(delta.sign);
        if (!env.ok) {
          // A quantity the store cannot give is refused whole: the screen
          // still shows the old one, so the basket must hold it too.
          while (ref.qty != before && (await step(-delta.sign)).ok) {}
          return ApiResponseModel.withError(env.message.isNotEmpty
              ? env.message
              : 'Could not update the quantity.');
        }
      }
      return ApiResponseModel.withSuccess(
          _legacy({'message': 'Cart updated.'}));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> delete(int? key) async {
    final ref = key != null ? _byCartId[key] : null;
    if (ref == null) {
      return ApiResponseModel.withError(
          'Please refresh your cart and try again.');
    }
    try {
      final env = await client.post('cart/qty', token: _token(), body: {
        'customer_id': _customerId(),
        'product_id': ref.productId,
        'variant_id': ref.variantId,
        'quantity_type': 'remove',
      });
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not remove the item.');
      }
      return ApiResponseModel.withSuccess(_legacy({'message': 'Removed.'}));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> addRemoveCartSelectedItem(
          Map<String, dynamic> data) async =>
      // v1 checkout takes the whole cart; there is no per-line select door, so
      // treat every line as selected (no-op success) rather than fail the UI.
      ApiResponseModel.withSuccess(_legacy({'message': 'ok'}));

  @override
  Future<ApiResponseModel> restockRequest(
          CartModelBody cart,
          List<ChoiceOptions> choiceOptions,
          List<int>? variationIndexes,
          int? buyNow,
          int? shippingMethodExist,
          int? shippingMethodId) async =>
      // No v1 restock-request door; surface honestly rather than hit the inert host.
      ApiResponseModel.withError('Restock requests are not available yet.');

  static StoreSyriaCartRepository build({
    required DioClient dioClient,
    required DataSyncRepoInterface dataSyncRepoInterface,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaCartRepository(
        dioClient: dioClient,
        dataSyncRepoInterface: dataSyncRepoInterface,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
