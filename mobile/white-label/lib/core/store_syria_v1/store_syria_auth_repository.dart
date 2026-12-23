import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` AUTH adapter.
///
/// A config-selected implementation behind the existing `AuthRepoInterface`:
/// it EXTENDS the legacy [AuthRepository] and overrides only the network methods
/// it serves, inheriting every local token/guest/email storage method unchanged.
/// It is wired by the DI container ONLY when the merchant document selects
/// `api.backend == 'store_syria_v1'`; otherwise the legacy adapter stays in
/// place (`.claude/rules/backend-integration.md` — adapters are separate
/// implementations selected by configuration, not edits to the legacy ones).
///
/// It translates the `api/v1` envelope (`{status,message,data}`, HTTP 200 even on
/// refusal) into the flat body the auth controllers already parse (`token`,
/// `email`, `phone`, `is_phone_verified`, `is_email_verified`, `message`), so no
/// controller changes. A successful login means the credentials are valid for
/// this store, which the `api/v1` backend treats as an authenticated account with
/// no separate phone/email verification gate — so the verified flags are true and
/// the controller's verification sub-flows (unsupported on this backend) do not
/// fire.
///
/// Scope of THIS slice: login + logout (the complete sign-in / sign-out journey).
/// registration, password recovery, catalogue, cart, checkout, orders and loyalty
/// adapters are added in subsequent slices, each mapped to the real controller
/// shapes; until then those methods remain inherited (legacy) and the doc records
/// the contract-matrix status.
class StoreSyriaAuthRepository extends AuthRepository {
  StoreSyriaAuthRepository({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required super.sessionTeardown,
    required this.client,
  }) : super(
          dioClient: dioClient,
          sharedPreferences: sharedPreferences,
        );

  final StoreSyriaV1Client client;

  /// Build a Dio [Response] carrying the legacy-shaped body the controllers read.
  Response _legacy(Map<String, dynamic> data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  @override
  Future<ApiResponseModel> login(
      String? userInput, String? password, String? type) async {
    try {
      final env = await client
          .post('auth/login', body: {'email': userInput, 'password': password});
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Invalid login details.');
      }
      final customer = env.data['customer'];
      final c = customer is Map ? customer : const <String, dynamic>{};
      return ApiResponseModel.withSuccess(_legacy({
        'token': env.data['token'],
        'temporary_token': null,
        'message': env.message,
        'email': c['email'],
        'phone': c['mobile'],
        // A valid sign-in is an authenticated account on this backend, which has
        // no separate verification gate; true keeps the controller on the success
        // path rather than routing into an unsupported verify sub-flow.
        'is_phone_verified': true,
        'is_email_verified': true,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> registration(Map<String, dynamic> register) async {
    try {
      // Map the legacy 6amMart register body (f_name/l_name/phone) onto the
      // api/v1 register fields (first_name/last_name/mobile). store_id and
      // created_by are set server-side from the route store; social_id /
      // login_medium / referral_code have no api/v1 equivalent and are dropped.
      final env = await client.post('auth/register', body: {
        'first_name': register['f_name'],
        'last_name': register['l_name'],
        'email': register['email'],
        'mobile': register['phone'],
        'password': register['password'],
      });
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Registration failed.');
      }
      final customer = env.data['customer'];
      final c = customer is Map ? customer : const <String, dynamic>{};
      return ApiResponseModel.withSuccess(_legacy({
        'token': env.data['token'],
        'temporary_token': null,
        'message': env.message,
        'email': c['email'],
        'phone': c['mobile'],
        'is_phone_verified': true,
        'is_email_verified': true,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> logout() async {
    try {
      // The presented shopper's own token; the backend ends only its own v1 token.
      final token = getUserToken();
      final env = await client.post('auth/logout', token: token);
      return ApiResponseModel.withSuccess(
          _legacy({'message': env.message, 'logout': env.ok}));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  /// Convenience factory used by the DI container.
  static StoreSyriaAuthRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required SessionTeardown sessionTeardown,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaAuthRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        sessionTeardown: sessionTeardown,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
