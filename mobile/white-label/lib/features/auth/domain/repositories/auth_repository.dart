import 'dart:async';
import 'dart:convert';
import 'package:dio/dio.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/exception/api_error_handler.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository_interface.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

class AuthRepository implements AuthRepoInterface {
  final DioClient? dioClient;
  final SharedPreferences? sharedPreferences;

  /// Ends a session completely (see [SessionTeardown]).
  ///
  /// **Required**, and deliberately so. This used to be optional with a local
  /// fallback, and that fallback carried no `clearLocalCache`, no `events`
  /// and none of the release hooks — so a caller who forgot the dependency
  /// got a *partial* sign-out: the token went, while the cached responses,
  /// the non-public database rows, the in-memory controllers and the push
  /// topics stayed. Making it required turns that into a compile error.
  final SessionTeardown sessionTeardown;

  AuthRepository(
      {required this.dioClient,
      required this.sharedPreferences,
      required this.sessionTeardown});

  @override
  Future<ApiResponseModel> socialLogin(Map<String, dynamic> socialLogin) async {
    try {
      Response response =
          await dioClient!.post(AppConstants.socialLoginUri, data: socialLogin);
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> registration(Map<String, dynamic> register) async {
    try {
      Response response =
          await dioClient!.post(AppConstants.registrationUri, data: register);
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> login(
      String? userInput, String? password, String? type) async {
    try {
      Response response = await dioClient!.post(
        AppConstants.loginUri,
        data: {"email_or_phone": userInput, "password": password, "type": type},
      );
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> verifyProfileInfo(
      String userInput, String token, String type) async {
    try {
      Response response = await dioClient!.post(AppConstants.verifyProfileInfo,
          data: {"email_or_phone": userInput, "token": token, "type": type});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> firebaseAuthTokenStore(
      String userInput, String token) async {
    try {
      Response response = await dioClient!.post(
          AppConstants.firebaseAuthTokenStore,
          data: {"identity": userInput, "token": token});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> logout() async {
    try {
      Response response = await dioClient!.get(AppConstants.logOut);
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> updateDeviceToken() async {
    try {
      // Firebase unconfigured, or no token obtainable now (APNs not ready):
      // nothing to register, and not an error the shopper should see (D-023).
      final gateway = PushGateways.current;
      final String? deviceToken = await gateway.deviceToken();
      if (deviceToken == null) {
        return ApiResponseModel.withError(kPushUnavailable);
      }
      // Not awaited: the FCM topic call can stay pending while FCM is
      // unreachable, and the token must still be registered with the shop. The
      // gateway answers false instead of throwing; the catch is for a gateway
      // that does not.
      unawaited(gateway
          .subscribeToTopic(AppConstants.topic)
          .then<void>((_) {}, onError: (_) {}));
      Response response = await dioClient!.post(
        AppConstants.tokenUri,
        data: {
          "_method": "put",
          'guest_id': Provider.of<AuthController>(Get.context!, listen: false)
              .getGuestToken(),
          "cm_firebase_token": deviceToken
        },
      );
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<void> saveUserToken(String token) async {
    dioClient!.updateHeader(token, null);
    try {
      await sharedPreferences!.setString(AppConstants.userLoginToken, token);
    } catch (e) {
      rethrow;
    }
  }

  @override
  Future<ApiResponseModel> setLanguageCode(String languageCode) async {
    try {
      final response = await dioClient!.post(AppConstants.setCurrentLanguage,
          data: {
            'current_language': languageCode,
            // The route sits behind apiGuestCheck; pre-login switches carry no token.
            'guest_id': getGuestIdToken(),
            '_method': 'put',
          });
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  String getUserToken() {
    return sharedPreferences!.getString(AppConstants.userLoginToken) ?? "";
  }

  @override
  Future<void> saveGuestId(String guestId) async {
    try {
      await sharedPreferences!.setString(AppConstants.guestId, guestId);
    } catch (e) {
      rethrow;
    }
  }

  @override
  String? getGuestIdToken() {
    return sharedPreferences!.getString(AppConstants.guestId) ?? "1";
  }

  @override
  bool isGuestIdExist() {
    return sharedPreferences!.containsKey(AppConstants.guestId);
  }

  @override
  Future<bool> clearGuestId() async {
    sharedPreferences!.remove(AppConstants.guestId);
    return true;
  }

  @override
  bool isLoggedIn() {
    return sharedPreferences!.containsKey(AppConstants.userLoginToken);
  }

  @override
  Future<bool> clearSharedData() async {
    // Every sign-out path funnels through here: the logout buttons, the 401
    // handlers, account deletion, and the "block" push — which ends the
    // session in every build since C-0048, not only in debug.
    await sessionTeardown.run();
    return true;
  }

  @override
  Future<ApiResponseModel> sendOtpToEmail(
      String email, String temporaryToken) async {
    try {
      Response response = await dioClient!.post(AppConstants.sendOtpToEmail,
          data: {"email": email, "temporary_token": temporaryToken});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> resendEmailOtp(
      String email, String temporaryToken) async {
    try {
      Response response = await dioClient!.post(AppConstants.resendEmailOtpUri,
          data: {"email": email, "temporary_token": temporaryToken});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> verifyEmail(
      String email, String token, String tempToken) async {
    try {
      Response response =
          await dioClient!.post(AppConstants.verifyEmailUri, data: {
        "email": email,
        "token": token,
      });
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> sendOtpToPhone(
      String phone, String temporaryToken) async {
    try {
      Response response = await dioClient!.post(AppConstants.sendOtpToPhone,
          data: {"phone": phone, "temporary_token": temporaryToken});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> resendPhoneOtp(
      String phone, String temporaryToken) async {
    try {
      Response response = await dioClient!.post(AppConstants.resendPhoneOtpUri,
          data: {"phone": phone, "temporary_token": temporaryToken});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> verifyPhone(
      String phone, String token, String otp) async {
    try {
      Response response = await dioClient!.post(AppConstants.verifyPhoneUri,
          data: {"phone": phone.trim(), "token": otp});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> verifyOtp(String identity, String otp) async {
    try {
      Response response = await dioClient!.post(AppConstants.verifyOtpUri,
          data: {"phone": identity, "token": otp});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> resetPassword(String identity, String otp,
      String password, String confirmPassword) async {
    try {
      Response response =
          await dioClient!.post(AppConstants.resetPasswordUri, data: {
        "_method": "put",
        "identity": identity.trim(),
        "otp": otp,
        "password": password,
        "confirm_password": confirmPassword
      });
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> firebaseAuthVerify(
      {required String phoneNumber,
      required String session,
      required String otp,
      required bool isForgetPassword}) async {
    try {
      Response response = await dioClient!.post(
        AppConstants.firebaseAuthVerify,
        data: {
          'sessionInfo': session,
          'phoneNumber': phoneNumber,
          'code': otp,
          'is_reset_token': isForgetPassword ? 1 : 0,
        },
      );
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> registerWithOtp(String name,
      {String? email, required String phone}) async {
    try {
      Response response = await dioClient!.post(
        AppConstants.registerWithOtp,
        data: {"name": name, "email": email, "phone": phone},
      );
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> registerWithSocialMedia(String name,
      {required String email, String? phone}) async {
    try {
      Response response = await dioClient!.post(
        AppConstants.registerWithSocialMedia,
        data: {"name": name, "email": email, "phone": phone},
      );
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> existingAccountCheck(
      {required String email,
      required int userResponse,
      required String medium}) async {
    try {
      Response response = await dioClient!.post(
        AppConstants.existingAccountCheck,
        data: {"email": email, "user_response": userResponse, "medium": medium},
      );
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<void> saveUserEmailAndPassword(String userData) async {
    try {
      await sharedPreferences!.setString(AppConstants.userLogData, userData);
    } catch (e) {
      rethrow;
    }
  }

  /// The stored remember-me record without a `password` key, or `null` when
  /// there is nothing to remove (empty, not JSON, or already clean).
  static String? _withoutLegacyPassword(String stored) {
    if (stored.isEmpty) return null;
    try {
      final decoded = jsonDecode(stored);
      if (decoded is Map && decoded.containsKey('password')) {
        decoded.remove('password');
        return jsonEncode(decoded);
      }
    } catch (_) {
      // Not JSON: leave it; callers already tolerate that.
    }
    return null;
  }

  /// Removes a plaintext password that an older build stored in the
  /// remember-me record. Runs once at startup (di_container) so that a user
  /// who stays signed in, and never opens the login screen, is scrubbed too.
  ///
  /// Never throws: di.init() awaits it before `runApp`, and a preference of
  /// the wrong type (written by another app version or a corrupt store) or a
  /// failing write must not stop every launch. In that case the record is
  /// left as it is.
  static Future<void> scrubLegacyLoginRecord(SharedPreferences prefs) async {
    try {
      final stored = prefs.get(AppConstants.userLogData);
      final scrubbed = stored is String ? _withoutLegacyPassword(stored) : null;
      if (scrubbed != null) {
        await prefs.setString(AppConstants.userLogData, scrubbed);
      }
    } catch (_) {
      // Best effort by design; see above.
    }
  }

  @override
  String getUserEmail() {
    final stored = sharedPreferences!.getString(AppConstants.userLogData) ?? "";
    // A record written by an older build may still carry the password:
    // rewrite it without and never hand it to the caller.
    final scrubbed = _withoutLegacyPassword(stored);
    if (scrubbed != null) {
      sharedPreferences!.setString(AppConstants.userLogData, scrubbed);
      return scrubbed;
    }
    return stored;
  }

  @override
  String getUserPassword() {
    return sharedPreferences!.getString(AppConstants.userPassword) ?? "";
  }

  @override
  Future<bool> clearUserEmailAndPassword() async {
    await sharedPreferences!.remove(AppConstants.userPassword);
    return await sharedPreferences!.remove(AppConstants.userEmail);
  }

  @override
  Future<ApiResponseModel> forgetPassword(String identity, String type) async {
    try {
      Response response = await dioClient!.post(AppConstants.forgetPasswordUri,
          data: {"email_or_phone": identity, "type": type});

      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> verifyToken(String email, String token) async {
    try {
      Response response = await dioClient!.post(AppConstants.verifyTokenUri,
          data: {"email_or_phone": email, "reset_token": token});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> getGuestId() async {
    try {
      final response = await dioClient!.get(AppConstants.getGuestIdUri);
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> checkEmail(String email) async {
    try {
      Response response = await dioClient!
          .post(AppConstants.checkEmailUri, data: {"email": email});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<ApiResponseModel> checkPhone(String phone) async {
    try {
      Response response = await dioClient!.post(
          AppConstants.baseUrl + AppConstants.checkPhoneUri + phone,
          data: {"phone": phone});
      return ApiResponseModel.withSuccess(response);
    } catch (e) {
      return ApiResponseModel.withError(ApiErrorHandler.getMessage(e));
    }
  }

  @override
  Future<void> setAppleLoginEmail(String email) async {
    try {
      await sharedPreferences!.setString(AppConstants.appleLoginEmail, email);
    } catch (e) {
      rethrow;
    }
  }

  @override
  String getAppleLoginEmail() {
    return sharedPreferences!.getString(AppConstants.appleLoginEmail) ?? "";
  }

  @override
  Future<void> saveGuestCartId(String guestId) async {
    try {
      await sharedPreferences!.setString(AppConstants.guestCartId, guestId);
    } catch (e) {
      rethrow;
    }
  }

  @override
  String? getGuestCartId() {
    return sharedPreferences!.getString(AppConstants.guestCartId) ?? "-1";
  }

  @override
  Future getList({int? offset}) {
    // TODO: implement getList
    throw UnimplementedError();
  }

  @override
  Future add(value) {
    // TODO: implement add
    throw UnimplementedError();
  }

  @override
  Future delete(int id) {
    // TODO: implement delete
    throw UnimplementedError();
  }

  @override
  Future get(String id) {
    // TODO: implement get
    throw UnimplementedError();
  }

  @override
  Future update(Map<String, dynamic> body, int id) {
    // TODO: implement update
    throw UnimplementedError();
  }
}
