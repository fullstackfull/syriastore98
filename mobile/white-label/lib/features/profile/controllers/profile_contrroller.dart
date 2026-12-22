import 'dart:convert';
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/model/response_model.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';
import 'package:syriapharmacy/features/profile/domain/services/profile_service_interface.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:http/http.dart' as http;
import 'package:syriapharmacy/utill/app_constants.dart';

class ProfileController extends ChangeNotifier {
  final ProfileServiceInterface? profileServiceInterface;
  final SharedPreferences _sharedPreferences;
  ProfileController({
    required this.profileServiceInterface,
    required SharedPreferences sharedPreferences,
  }) : _sharedPreferences = sharedPreferences;

  ProfileModel? _userInfoModel;
  bool _isLoading = false;
  bool _isDeleting = false;
  bool get isDeleting => _isDeleting;
  double? _balance;
  double? get balance => _balance;
  ProfileModel? get userInfoModel => _userInfoModel;
  bool get isLoading => _isLoading;
  double? loyaltyPoint = 0;
  String userID = '-1';

  /// [context] is unused — the error path reports through [ApiChecker], which
  /// resolves its own context — and stays in the signature only so the
  /// sixteen inherited call sites are not rewritten for nothing.
  Future<String> getUserInfo([BuildContext? context]) async {
    ApiResponseModel apiResponse =
        await profileServiceInterface!.getProfileInfo();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _userInfoModel = ProfileModel.fromJson(apiResponse.response!.data);
      userID = _userInfoModel!.id.toString();
      await _recordAccountIdentity(_userInfoModel!.id);
      _balance = _userInfoModel?.walletBalance ?? 0;
      loyaltyPoint = _userInfoModel?.loyaltyPoint ?? 0;
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return userID;
  }

  /// Closes the screen, resolving the context at the point of use (see the
  /// note on the other controllers' `_snack`).
  void _popScreen() {
    final context = Get.context;
    if (context == null) return;
    Navigator.of(context).pop();
  }

  /// What the user is told when the upload itself failed. The translation
  /// catalogues already carry this key.
  static const String _uploadFailed = 'something_went_wrong';

  /// `{"message": "..."}`, or null for any other shape.
  String? _messageIn(String body) {
    try {
      final dynamic decoded = jsonDecode(body);
      if (decoded is Map && decoded['message'] is String) {
        return decoded['message'] as String;
      }
    } catch (_) {
      // Not JSON; the caller falls back.
    }
    return null;
  }

  /// `{"errors": [{"message": "..."}]}`, or null for any other shape.
  String? _errorIn(String body) {
    try {
      final dynamic decoded = jsonDecode(body);
      if (decoded is Map) {
        final dynamic errors = decoded['errors'];
        if (errors is List && errors.isNotEmpty) {
          final dynamic first = errors.first;
          if (first is Map && first['message'] is String) {
            return first['message'] as String;
          }
        }
      }
    } catch (_) {
      // Not JSON; the caller falls back.
    }
    return null;
  }

  /// Records *which account* this session belongs to, for any part of the app
  /// that keeps local data per user (OI-067). Nothing reads it since D-044
  /// retired the health tools; the record and the clearing on logout stay,
  /// because the next account-scoped store needs exactly this and because an
  /// install upgraded from an older version still has the key.
  ///
  /// This controller is a factory in `di_container.dart`, so [userID] dies
  /// with the widget that asked for it; the identity has to be on the device.
  /// It is the account id, not the bearer token: the token changes on every
  /// login, and a value derived from a credential has no business in a file
  /// name. A profile that arrives without an id writes nothing — `"null"` is
  /// a perfectly usable store name and the wrong owner for everybody — so the
  /// storage that depends on it stays closed rather than guessing.
  Future<void> _recordAccountIdentity(int? id) async {
    if (id == null) return;
    await _sharedPreferences.setString(AppConstants.userId, id.toString());
  }

  Future<ApiResponseModel> deleteCustomerAccount(
      BuildContext context, int customerId) async {
    _isDeleting = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await profileServiceInterface!.delete(customerId);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      _isDeleting = false;
      Map map = apiResponse.response!.data;
      String message = map['message'];
      showCustomSnackBarWidget(message, Get.context!,
          snackBarType: SnackBarType.error);
    } else {
      _isDeleting = false;

      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ResponseModel> updateUserInfo(ProfileModel updateUserModel,
      String pass, File? file, String token) async {
    _isLoading = true;
    notifyListeners();

    // Nothing used to catch any of this (OI-043): the upload itself, the
    // `jsonDecode` of a body that is not JSON (an HTML error page, a WAF
    // block), the `[0]` on an errors array that is absent, or the
    // `Get.context!` for the pop. Each throws past the `_isLoading = false`
    // below, so the spinner turned for the rest of the app's life and the
    // user was told nothing.
    ResponseModel responseModel;
    try {
      final http.StreamedResponse response = await profileServiceInterface!
          .updateProfile(updateUserModel, pass, file, token);
      final String body = await response.stream.bytesToString();
      if (response.statusCode == 200) {
        _userInfoModel = updateUserModel;
        responseModel = ResponseModel(_messageIn(body), true);
        _popScreen();
      } else {
        responseModel = ResponseModel(
            _errorIn(body) ?? response.reasonPhrase ?? _uploadFailed, false);
      }
    } catch (error) {
      // Only the type: the text can carry a host or a path.
      debugPrint('profile upload failed (${error.runtimeType})');
      responseModel = ResponseModel(_uploadFailed, false);
    } finally {
      _isLoading = false;
    }
    notifyListeners();
    return responseModel;
  }

  void clearProfileData() {
    _userInfoModel = null;
    notifyListeners();
  }
}
