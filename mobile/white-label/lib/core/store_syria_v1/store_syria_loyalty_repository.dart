import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/repositories/loyalty_point_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` LOYALTY adapter (B10).
///
/// Config-selected implementation behind `LoyaltyPointRepositoryInterface` (it
/// EXTENDS the legacy [LoyaltyPointRepository]); the legacy 6amMart adapter is
/// the default. `getList` → `GET api/v1/{slug}/loyalty`
/// (`ApiController@loyality_program_json`, customer-scoped server-side) returns
/// `{point: "balance", reward_history: paginator-of-reward-bearing-orders}`.
/// It is translated into the app's `LoyaltyPointModel`:
/// `total_loyalty_point` = the parsed balance, and each reward-history order row
/// becomes a `loyalty_point_list` entry (`credit` = that order's reward points,
/// `transaction_type` = `order_reward`). The existing loyalty RULES and
/// eligibility are the server's — nothing is recomputed here.
///
/// FIDELITY: v1 exposes order-based reward points, not a per-transaction running
/// ledger, so each row's `balance` is 0 (the model hard-derefs `balance`, so it
/// must be a number) while the aggregate balance is `total_loyalty_point`.
/// `convertPointToCurrency` has no v1 door (point→wallet conversion is not part
/// of the approved v1 surface) and is surfaced as unavailable, not faked.
class StoreSyriaLoyaltyRepository extends LoyaltyPointRepository {
  StoreSyriaLoyaltyRepository({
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

  double _num(dynamic v) => v is num
      ? v.toDouble()
      : (double.tryParse('${v ?? ''}'.replaceAll(',', '')) ?? 0.0);

  @override
  Future getList({
    int? offset = 1,
    String? filterBy,
    DateTime? startDate,
    DateTime? endDate,
    List<String>? transactionTypes,
  }) async {
    try {
      final env =
          await client.get('loyalty', token: _token(), query: {'page': offset});
      if (!env.ok) {
        return ApiResponseModel.withSuccess(_legacy(<String, dynamic>{
          'total_loyalty_point': 0,
          'total_size': 0,
          'limit': 10,
          'offset': offset,
          'loyalty_point_list': <dynamic>[],
        }));
      }
      final balance = _num(env.data['point']).round();
      final history = env.data['reward_history'];
      final page = history is Map
          ? history.cast<String, dynamic>()
          : const <String, dynamic>{};
      final rows = page['data'];

      final list = (rows is List ? rows : const <dynamic>[])
          .whereType<Map>()
          .map((r) => _toLegacyTxn(r.cast<String, dynamic>()))
          .toList();

      return ApiResponseModel.withSuccess(_legacy(<String, dynamic>{
        'total_loyalty_point': balance,
        'total_size': page['total'] ?? list.length,
        'limit': page['per_page'] ?? 10,
        'offset': page['current_page'] ?? offset,
        'loyalty_point_list': list,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  Map<String, dynamic> _toLegacyTxn(Map<String, dynamic> r) =>
      <String, dynamic>{
        'id': r['id'],
        'credit': _num(r['total_reward_points'] ?? r['reward_points']),
        'debit': 0.0,
        // v1 has no per-transaction running balance; the model hard-derefs it.
        'balance': 0.0,
        'transaction_type': 'order_reward',
        'reference': 'Order',
        'created_at': r['created_at'] ?? r['order_date'],
      };

  @override
  Future<ApiResponseModel> convertPointToCurrency(int point) async =>
      // No v1 point->wallet conversion door on the approved surface.
      ApiResponseModel.withError('Converting points is not available yet.');

  static StoreSyriaLoyaltyRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaLoyaltyRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
