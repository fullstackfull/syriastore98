import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/address/domain/models/address_model.dart';
import 'package:syriapharmacy/features/address/domain/repositories/address_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` ADDRESS adapter (B07 prereq).
///
/// Config-selected implementation behind `AddressRepositoryInterface` (it EXTENDS
/// the legacy [AddressRepository]); the legacy 6amMart adapter is the default.
///
/// `GET/POST/PUT/DELETE api/v1/{slug}/addresses`
/// (`ProfileController`, keyed to the signed-in customer). The store keeps
/// country, state and city by id and sends their names along; the ids come from
/// its `geo/*` lists, chosen in `StoreSyriaAddressFormScreen`. The
/// delivery-restricted country/zip lists have no v1 door and return empty.
class StoreSyriaAddressRepository extends AddressRepository {
  StoreSyriaAddressRepository({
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
  Future<ApiResponseModel> getList({int? offset}) async {
    try {
      final env = await client.get('addresses', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Could not load addresses.');
      }
      final raw = env.data['addresses'];
      final rows = (raw is List ? raw : const <dynamic>[])
          .whereType<Map>()
          .map((a) => _toLegacyAddress(a.cast<String, dynamic>()))
          .toList();
      return ApiResponseModel.withSuccess(_legacy(rows));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  Map<String, dynamic> _toLegacyAddress(Map<String, dynamic> a) =>
      <String, dynamic>{
        'id': a['id'],
        'contact_person_name': a['full_name'],
        'address_type': a['title'],
        'address': a['address'],
        'zip': a['postcode']?.toString(),
        'phone': a['phone'],
        'country': a['country'],
        'state': a['state'],
        'city': a['city'],
        'country_id': a['country_id'],
        'state_id': a['state_id'],
        'city_id': a['city_id'],
        'is_billing': (a['default_address'] == 1),
        'email': null,
      };

  @override
  Future<ApiResponseModel> delete(int? id) async {
    try {
      final env = await client.delete('addresses/$id', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(env.message.isNotEmpty
            ? env.message
            : 'Could not remove the address.');
      }
      return ApiResponseModel.withSuccess(_legacy({'message': 'Removed.'}));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> add(AddressModel addressModel) => _write(() => client
      .post('addresses', token: _token(), body: _body(addressModel.toJson())));

  @override
  Future<ApiResponseModel> update(
          Map<String, dynamic> addressModel, int addressId) =>
      _write(() => client.put('addresses/$addressId',
          token: _token(), body: _body(addressModel)));

  static Map<String, dynamic> _body(Map<String, dynamic> a) =>
      <String, dynamic>{
        'title': a['address_type'],
        'full_name': a['contact_person_name'],
        'phone': a['phone'],
        'address': a['address'],
        'postcode': a['zip'],
        'country': a['country_id'],
        'state': a['state_id'],
        'city': a['city_id'],
        'default_address': a['is_billing'] == true ? 1 : 0,
      };

  Future<ApiResponseModel> _write(Future<V1Envelope> Function() send) async {
    try {
      final env = await send();
      return env.ok
          ? ApiResponseModel.withSuccess(_legacy({'message': env.message}))
          : ApiResponseModel.withError(env.message.isNotEmpty
              ? env.message
              : 'Could not save the address.');
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> getDeliveryRestrictedCountryList() async =>
      ApiResponseModel.withSuccess(_legacy(const <dynamic>[]));

  @override
  Future<ApiResponseModel> getDeliveryRestrictedZipList() async =>
      ApiResponseModel.withSuccess(_legacy(const <dynamic>[]));

  static StoreSyriaAddressRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaAddressRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
