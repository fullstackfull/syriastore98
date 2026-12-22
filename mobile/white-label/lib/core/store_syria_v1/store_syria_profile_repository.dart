import 'dart:convert';
import 'dart:io';

import 'package:dio/dio.dart';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';
import 'package:syriapharmacy/features/profile/domain/repositories/profile_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

import 'store_syria_v1_client.dart';

/// Phase 07 (Amendment 04) — the Store Syria `api/v1` PROFILE adapter.
///
/// Config-selected implementation behind the existing `ProfileRepositoryInterface`
/// (it EXTENDS the legacy [ProfileRepository]), wired by the DI container only when
/// the merchant document selects `api.backend == 'store_syria_v1'`; the legacy
/// adapter stays the default. It overrides the profile READ (`getProfileInfo`) to
/// hit `GET api/v1/{slug}/profile` and translate the envelope into the flat body
/// `ProfileModel.fromJson` reads (`id`, `f_name`, `l_name`, `name`, `phone`,
/// `email`, `image`). `ProfileModel` is lenient on absent fields
/// (wallet/loyalty/etc.), so an api/v1 profile parses cleanly.
///
/// It also overrides the profile UPDATE onto `PUT api/v1/{slug}/profile` (JSON),
/// which updates `first_name`/`last_name`/`mobile` only, and synthesises the
/// `http.StreamedResponse` the controller consumes (`stream.bytesToString()` then
/// a 200-status check; `{message}` on success, `{errors:[{message}]}` on refusal).
/// TWO legacy concerns have NO v1 door and are recorded in BACKEND-GAP-REGISTER:
/// a profile-IMAGE upload (the legacy multipart `image` field) and a PASSWORD
/// change from the signed-in profile (the legacy `password` field). A typed
/// password is surfaced as unsupported rather than silently dropped.
class StoreSyriaProfileRepository extends ProfileRepository {
  StoreSyriaProfileRepository({
    required super.dioClient,
    required super.sharedPreferences,
    required this.client,
  });

  final StoreSyriaV1Client client;

  String _token() =>
      sharedPreferences?.getString(AppConstants.userLoginToken) ?? '';

  Response _legacy(Map<String, dynamic> data, {int status = 200}) => Response(
        requestOptions: RequestOptions(path: 'store_syria_v1'),
        statusCode: status,
        data: data,
      );

  @override
  Future<ApiResponseModel> getProfileInfo() async {
    try {
      final env = await client.get('profile', token: _token());
      if (!env.ok) {
        return ApiResponseModel.withError(
            env.message.isNotEmpty ? env.message : 'Could not load profile.');
      }
      final customer = env.data['customer'];
      final c = customer is Map ? customer : const <String, dynamic>{};
      return ApiResponseModel.withSuccess(_legacy({
        'id': c['id'],
        'name': c['name'],
        'f_name': c['first_name'],
        'l_name': c['last_name'],
        'phone': c['mobile'],
        'email': c['email'],
        'image': null,
        'is_phone_verified': true,
      }));
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  http.StreamedResponse _streamed(Map<String, dynamic> body, int status) =>
      http.StreamedResponse(
        Stream.value(utf8.encode(jsonEncode(body))),
        status,
        reasonPhrase: status == 200 ? 'OK' : 'Bad Request',
      );

  @override
  Future<http.StreamedResponse> updateProfile(
      ProfileModel userInfoModel, String pass, File? file, String token) async {
    // A password change from the signed-in profile has no v1 door (only the
    // forgot-password OTP flow exists). Surface it rather than drop it silently.
    if (pass.isNotEmpty) {
      return _streamed({
        'errors': [
          {'message': 'Changing your password here is not available yet.'}
        ]
      }, 422);
    }
    // The IMAGE upload (`file`) also has no v1 door; the text fields still save.
    try {
      final bearer = token.isNotEmpty ? token : _token();
      final env = await client.put('profile', token: bearer, body: {
        'first_name': userInfoModel.fName ?? '',
        'last_name': userInfoModel.lName ?? '',
        'mobile': userInfoModel.phone ?? '',
      });
      if (env.ok) {
        return _streamed({
          'message': env.message.isNotEmpty ? env.message : 'Profile updated.'
        }, 200);
      }
      return _streamed({
        'errors': [
          {
            'message': env.message.isNotEmpty
                ? env.message
                : 'Could not update your profile.'
          }
        ]
      }, 400);
    } catch (e) {
      return _streamed({
        'errors': [
          {'message': ApiErrorHandler.getMessage(e).toString()}
        ]
      }, 400);
    }
  }

  static StoreSyriaProfileRepository build({
    required DioClient dioClient,
    required SharedPreferences sharedPreferences,
    required String apiBaseUrl,
    required String storeSlug,
    http.Client? httpClient,
  }) =>
      StoreSyriaProfileRepository(
        dioClient: dioClient,
        sharedPreferences: sharedPreferences,
        client: StoreSyriaV1Client(
          httpClient: httpClient ?? http.Client(),
          apiBaseUrl: apiBaseUrl,
          storeSlug: storeSlug,
        ),
      );
}
