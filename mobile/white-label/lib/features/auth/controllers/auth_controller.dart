import 'dart:async';
import 'dart:convert';
import 'dart:developer';
import 'package:firebase_auth/firebase_auth.dart';
import 'package:syriapharmacy/core/firebase/firebase_runtime.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart' show kPushUnavailable;
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/features/auth/domain/models/register_model.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/data/model/error_response.dart';
import 'package:syriapharmacy/data/model/response_model.dart';
import 'package:syriapharmacy/features/auth/domain/models/signup_model.dart';
import 'package:syriapharmacy/features/auth/domain/models/social_login_model.dart';
import 'package:syriapharmacy/features/auth/domain/models/user_log_data.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/features/auth/enums/from_page.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:syriapharmacy/helper/country_code_helper.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/app_localization.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/localization/controllers/localization_controller.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:go_router/go_router.dart';
import 'package:google_sign_in/google_sign_in.dart';
import 'package:provider/provider.dart';
import 'package:sign_in_with_apple/sign_in_with_apple.dart';

import '../../../services/meta_tracking_service.dart';

/// Starts Firebase phone verification. The default is the Firebase SDK; a test
/// passes a fake so no platform channel or network is involved.
typedef FirebasePhoneVerifier = Future<void> Function({
  required String phoneNumber,
  required PhoneVerificationCompleted verificationCompleted,
  required PhoneVerificationFailed verificationFailed,
  required PhoneCodeSent codeSent,
  required PhoneCodeAutoRetrievalTimeout codeAutoRetrievalTimeout,
});

Future<void> _verifyWithFirebase({
  required String phoneNumber,
  required PhoneVerificationCompleted verificationCompleted,
  required PhoneVerificationFailed verificationFailed,
  required PhoneCodeSent codeSent,
  required PhoneCodeAutoRetrievalTimeout codeAutoRetrievalTimeout,
}) =>
    FirebaseAuth.instance.verifyPhoneNumber(
      phoneNumber: phoneNumber,
      verificationCompleted: verificationCompleted,
      verificationFailed: verificationFailed,
      codeSent: codeSent,
      codeAutoRetrievalTimeout: codeAutoRetrievalTimeout,
    );

class AuthController with ChangeNotifier {
  final AuthServiceInterface authServiceInterface;
  final FirebasePhoneVerifier _verifyPhone;
  AuthController(
      {required this.authServiceInterface, FirebasePhoneVerifier? phoneVerifier})
      : _verifyPhone = phoneVerifier ?? _verifyWithFirebase;

  bool _isLoading = false;
  bool? _isRemember = false;

  bool _isAcceptTerms = false;
  bool get isAcceptTerms => _isAcceptTerms;

  bool _isNumberLogin = false;
  bool get isNumberLogin => _isNumberLogin;

  bool _isNumberLoginScreenText = false;
  bool get isNumberLoginScreenText => _isNumberLoginScreenText;

  bool _isActiveRememberMe = false;
  bool get isActiveRememberMe => _isActiveRememberMe;

  String? _loginErrorMessage = '';
  String? get loginErrorMessage => _loginErrorMessage;

  set setIsLoading(bool value) => _isLoading = value;
  set setIsPhoneVerificationButttonLoading(bool value) =>
      _isPhoneNumberVerificationButtonLoading = value;

  bool _resendButtonLoading = false;
  bool get resendButtonLoading => _resendButtonLoading;

  bool _sendToEmail = false;
  bool get sendToEmail => _sendToEmail;

  String? _verificationMsg = '';
  String? get verificationMessage => _verificationMsg;

  bool _isForgotPasswordLoading = false;
  bool get isForgotPasswordLoading => _isForgotPasswordLoading;
  set setForgetPasswordLoading(bool value) => _isForgotPasswordLoading = value;

  String countryDialCode = '+880';
  void setCountryCode(String countryCode, {bool notify = true}) {
    countryDialCode = countryCode;
    if (notify) {
      notifyListeners();
    }
  }

  String? _verificationID = '';
  String? get verificationID => _verificationID;

  bool get isLoading => _isLoading;
  bool? get isRemember => _isRemember;

  void updateRemember() {
    _isRemember = !_isRemember!;
    notifyListeners();
  }

  Future<void> socialLogin(SocialLoginModel socialLogin, Function callback,
      String? fromPage, VoidCallback? onLoginSuccess) async {
    _isLoading = true;
    notifyListeners();

    ApiResponseModel apiResponse =
        await authServiceInterface.socialLogin(socialLogin.toJson());
    if (apiResponse.response != null &&
        apiResponse.response?.statusCode == 200) {
      final CustomerVerification? customerVerification =
          Provider.of<SplashController>(Get.context!, listen: false)
              .configModel!
              .customerVerification;

      _isLoading = false;
      Map map = apiResponse.response!.data;

      String? message = '',
          token = '',
          temporaryToken = '',
          email = '',
          phone = '';
      ProfileModel? profileModel;
      bool isPhoneVerified = false;
      bool isMailVerified = false;

      try {
        message = map['error_message'];
        token = map['token'];
        temporaryToken = map['temp_token'];
        if (map["user"] != null) {
          email = map["user"]["email"];
          phone = map["user"]["phone"];
          isPhoneVerified = map["user"]["is_phone_verified"] ?? false;
          isMailVerified = map["user"]["is_email_verified"] ?? false;
        }
      } catch (e) {
        message = null;
        token = null;
        temporaryToken = null;
      }

      if (token != null) {
        authServiceInterface.saveUserToken(token);
        await authServiceInterface.updateDeviceToken();
        setCurrentLanguage(
            Provider.of<LocalizationController>(Get.context!, listen: false)
                    .getCurrentLanguage() ??
                'en');
      }

      if (map.containsKey('user')) {
        try {
          profileModel = ProfileModel.fromJson(map['user']);
          callback(true, null, null, profileModel, message, socialLogin.medium,
              null, socialLogin.email, socialLogin.name);
        } catch (e) {
          if (kDebugMode) {
            print('----------$e------------');
          }
        }
      }

      if (token != null && token.isNotEmpty) {
        authServiceInterface.saveUserToken(token);
        await authServiceInterface.updateDeviceToken();
        setCurrentLanguage(
            Provider.of<LocalizationController>(Get.context!, listen: false)
                    .getCurrentLanguage() ??
                'en');
        callback(true, token, null, null, message, socialLogin.medium, null,
            socialLogin.email, socialLogin.name, fromPage, onLoginSuccess);
      }

      if (temporaryToken != null && temporaryToken.isNotEmpty) {
        callback(
            true,
            null,
            temporaryToken,
            null,
            message,
            socialLogin.medium,
            null,
            socialLogin.email,
            socialLogin.name,
            fromPage,
            onLoginSuccess);
      }

      if (phone != null &&
          phone.isNotEmpty &&
          !isPhoneVerified &&
          (customerVerification?.phone == 1 ||
              customerVerification?.firebase == 1)) {
        callback(true, null, null, null, message, socialLogin.medium, phone,
            socialLogin.email, socialLogin.name, fromPage, onLoginSuccess);
      }
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    _isLoading = false;
    notifyListeners();
  }

  Future<String> onConfigurationAppleEmail(
      AuthorizationCredentialAppleID credential) async {
    final email = credential.email;

    if (email != null && email.isNotEmpty && email != 'null') {
      await authServiceInterface.setAppleLoginEmail(email);
      return email;
    }

    return authServiceInterface.getAppleLoginEmail();
  }

  Future registration(
      RegisterModel register,
      Function callback,
      ConfigModel config,
      String? fromPage,
      VoidCallback? onLoginSuccess) async {
    _isLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await authServiceInterface.registration(register.toJson());

    _isLoading = false;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Map map = apiResponse.response!.data;
      String? tempToken = '', token = '', message = '';

      if (map.containsKey('temporary_token')) {
        tempToken = map["temporary_token"];
      } else if (map.containsKey('token')) {
        token = map["token"];
      }
      message = map["message"];

      if (token != null && token.isNotEmpty) {
        authServiceInterface.saveUserToken(token);
        await authServiceInterface.updateDeviceToken();
        navigateToHome(fromPage, onLoginSuccess);
        // ✅ Meta Tracking: Registration event
        MetaTrackingService().logCompleteRegistration(
          registrationMethod: 'email', // أو 'facebook', 'google', 'apple'
        );
      } else if (tempToken != null && tempToken.isNotEmpty) {
        String type;
        if (config.customerVerification?.firebase == 1) {
          type = 'phone';
        } else if (config.customerVerification?.phone == 1) {
          type = 'phone';
        } else {
          type = 'email';
        }
        sendVerificationCode(
            config, SignUpModel(email: register.email, phone: register.phone),
            type: type, fromPage: FromPage.login);
      }
      notifyListeners();
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
  }

  Future logOut() async {
    ApiResponseModel apiResponse = await authServiceInterface.logout();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {}
  }

  Future<void> setCurrentLanguage(String currentLanguage) async {
    ApiResponseModel apiResponse =
        await authServiceInterface.setLanguageCode(currentLanguage);
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
    } else {
      ApiChecker.checkApi(apiResponse);
    }
  }

  Future<ResponseModel> login(
      String? userInput, String? password, String? type, FromPage? fromPage,
      {String? toNavigateScreen, VoidCallback? onLoginSuccess}) async {
    _isLoading = true;
    _loginErrorMessage = '';
    notifyListeners();

    String? type0 = type;
    String? userInputData = userInput;

    ApiResponseModel apiResponse =
        await authServiceInterface.login(userInput, password, type0);

    ResponseModel responseModel;
    _isLoading = false;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      final ConfigModel config =
          Provider.of<SplashController>(Get.context!, listen: false)
              .configModel!;
      clearGuestId();
      Map map = apiResponse.response!.data;

      String? temporaryToken = '', token = '', message = '', email, phone;
      bool isPhoneVerified = false;
      bool isMailVerified = false;

      try {
        message = map["message"];
        token = map["token"];
        temporaryToken = map["temporary_token"];
        email = map["email"];
        phone = map["phone"];
        isPhoneVerified = map["is_phone_verified"] ?? false;
        isMailVerified = map["is_email_verified"] ?? false;
      } catch (e) {
        message = null;
        token = null;
        temporaryToken = null;
      }

      if (isPhoneVerified &&
          !isMailVerified &&
          config.customerVerification?.phone == 0 &&
          config.customerVerification?.email == 1 &&
          email != null) {
        type0 = 'email';
        userInputData = email;
      }

      if (!isPhoneVerified &&
          isMailVerified &&
          config.customerVerification?.phone == 1 &&
          config.customerVerification?.email == 0 &&
          phone != null) {
        type0 = 'phone';
        userInputData = phone;
      }

      if (!isPhoneVerified &&
          !isMailVerified &&
          config.customerVerification?.phone == 0 &&
          config.customerVerification?.email == 1 &&
          email != null) {
        type0 = 'email';
        userInputData = email;
      }

      if (!isPhoneVerified &&
          !isMailVerified &&
          config.customerVerification?.phone == 1 &&
          config.customerVerification?.email == 0 &&
          phone != null) {
        type0 = 'phone';
        userInputData = phone;
      }

      if (token != null && token.isNotEmpty) {
        authServiceInterface.saveUserToken(token);
        await authServiceInterface.updateDeviceToken();
        // ✅ Meta Tracking: Login event
        MetaTrackingService().logLogin(
          loginMethod: type ?? 'email', // 'email', 'phone', 'facebook', 'google', 'apple'
        );
      } else if (temporaryToken != null) {
        await sendVerificationCode(
            Provider.of<SplashController>(Get.context!, listen: false)
                .configModel!,
            SignUpModel(email: userInputData, phone: userInputData),
            type: type0,
            fromPage: fromPage,
            toNavigateScreen: toNavigateScreen,
            onLoginSuccess: onLoginSuccess);
      }

      responseModel = ResponseModel('verification', token != null);
      // callback(true, token, temporaryToken, message);
      notifyListeners();
    } else {
      notifyListeners();
      responseModel = ResponseModel(apiResponse.error, false);
      ApiChecker.checkApi(apiResponse);
    }

    _isLoading = false;
    notifyListeners();
    return responseModel;
  }

  Future<void> updateToken(BuildContext context) async {
    ApiResponseModel apiResponse =
        await authServiceInterface.updateDeviceToken();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
    } else if (apiResponse.error == kPushUnavailable) {
      // Firebase is not configured (or has no token yet): not a shopper error.
    } else {
      ApiChecker.checkApi(apiResponse);
    }
  }

  Future<ApiResponseModel> sendOtpToEmail(String email, String temporaryToken,
      {bool resendOtp = false}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse;
    if (resendOtp) {
      apiResponse =
          await authServiceInterface.resendEmailOtp(email, temporaryToken);
    } else {
      apiResponse =
          await authServiceInterface.sendOtpToEmail(email, temporaryToken);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      resendTime = (apiResponse.response!.data["resend_time"]);
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<void> sendVerificationCode(ConfigModel config, SignUpModel signUpModel,
      {String? type,
      FromPage? fromPage,
      bool isResend = false,
      String? toNavigateScreen,
      VoidCallback? onLoginSuccess}) async {
    _resendButtonLoading = true;
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    if (config.customerVerification!.status == 1) {
      if (type == 'email' && config.customerVerification?.email == 1) {
        await checkEmail(signUpModel.email!, fromPage,
            toNavigateScreen: toNavigateScreen, onLoginSuccess: onLoginSuccess);
      } else if (type == 'phone' &&
          config.customerVerification?.firebase == 1) {
        await firebaseVerifyPhoneNumber(signUpModel.phone!, fromPage!,
            isResend: isResend,
            toNavigateScreen: toNavigateScreen,
            onLoginSuccess: onLoginSuccess);
      } else if (type == 'phone' && config.customerVerification?.phone == 1) {
        await checkPhone(signUpModel.phone!, fromPage,
            toNavigateScreen: toNavigateScreen, onLoginSuccess: onLoginSuccess);
      }
    }
    _resendButtonLoading = false;
    notifyListeners();
  }

  Future<ResponseModel> checkEmail(String email, FromPage? fromPage,
      {String? toNavigateScreen, VoidCallback? onLoginSuccess}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _resendButtonLoading = true;

    _verificationMsg = '';
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface.checkEmail(email);

    ResponseModel responseModel;

    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      responseModel = ResponseModel(apiResponse.response!.data["token"], true);

      bool callRoute = fromPage != FromPage.verification;

      if (fromPage != null &&
          (fromPage == FromPage.profile || fromPage == FromPage.login)) {
        if (callRoute) {
          RouterHelper.getVerificationRoute(
              userInput: email,
              fromPage: fromPage,
              action: RouteAction.push,
              toNavigateScreen: toNavigateScreen,
              onLoginSuccess: onLoginSuccess);
        }
      }
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.error);
      responseModel = ResponseModel(_verificationMsg, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    _resendButtonLoading = false;
    notifyListeners();

    return responseModel;
  }

  Future<void> firebaseVerifyPhoneNumber(
    String phoneNumber,
    FromPage fromPage, {
    bool isForgetPassword = false,
    bool isResend = false,
    String? toNavigateScreen,
    VoidCallback? onLoginSuccess,
  }) async {
    // Phone verification is a Firebase feature: without a configured Firebase
    // (D-023) return at once and leave the buttons usable.
    if (!FirebaseRuntime.isReady) {
      _isPhoneNumberVerificationButtonLoading = false;
      _resendButtonLoading = false;
      notifyListeners();
      final context = Get.context;
      if (context != null) {
        showCustomSnackBarWidget(getTranslated('not_available', context), context,
            snackBarType: SnackBarType.warning);
      }
      return;
    }

    final Completer<void> completer = Completer<void>();

    if (!isResend) {
      _isPhoneNumberVerificationButtonLoading = true;
    }

    _resendButtonLoading = true;
    notifyListeners();

    String? vID;


    // Future.sync: a verifier that throws before it returns a future is
    // handled like one that returns a failed future.
    await Future<void>.sync(() => _verifyPhone(
      phoneNumber: phoneNumber,
      verificationCompleted: (PhoneAuthCredential credential) {},
      verificationFailed: (FirebaseAuthException e) {
        _isPhoneNumberVerificationButtonLoading = false;
        _resendButtonLoading = true;
        notifyListeners();

        if (e.code == 'invalid-phone-number') {
          showCustomSnackBarWidget(
            getTranslated('please_submit_a_valid_phone_number', Get.context!),
            Get.context!,
            snackBarType: SnackBarType.warning,
          );
        } else {
          showCustomSnackBarWidget(
            getTranslated('${e.message}'.replaceAll('_', ' ').toCapitalized(),
                Get.context!),
            Get.context!,
            snackBarType: SnackBarType.warning,
          );
        }

        if (!completer.isCompleted) {
          completer.complete();
        }
      },
      codeSent: (String vId, int? resendToken) async {
        _isPhoneNumberVerificationButtonLoading = false;

        bool callRoute = fromPage != FromPage.verification;

        await callFirebaseStoretiken(phoneNumber, vId);

        _verificationID = vId;

        if (fromPage == FromPage.verification) {
          showCustomSnackBarWidget(
            getTranslated('resend_code_successful', Get.context!),
            Get.context!,
            snackBarType: SnackBarType.success,
          );
        }

        if (callRoute) {
          RouterHelper.getVerificationRoute(
            userInput: phoneNumber,
            fromPage: fromPage,
            session: vId,
            action: RouteAction.push,
            toNavigateScreen: toNavigateScreen,
            onLoginSuccess: onLoginSuccess,
          );
        }

        _resendButtonLoading = false;
        notifyListeners();

        if (!completer.isCompleted) {
          completer.complete();
        }
      },
      codeAutoRetrievalTimeout: (String verificationId) {
        _resendButtonLoading = false;
        _isPhoneNumberVerificationButtonLoading = false;
        notifyListeners();

        if (!completer.isCompleted) {
          completer.complete();
        }
      },
    ))
        .then((_) {
      _resendButtonLoading = false;
      notifyListeners();
    }).catchError((Object error) {
      // The SDK refused (no network, a bad request): never leave the buttons
      // spinning, never leave the awaited completer open, and tell the
      // shopper. Only the exception type is logged: its message can carry the
      // phone number.
      debugPrint('Phone verification refused: ${error.runtimeType}');
      _isPhoneNumberVerificationButtonLoading = false;
      _resendButtonLoading = false;
      notifyListeners();
      try {
        // No navigator context yet (or no Scaffold): nothing to show it on.
        showCustomSnackBarWidget(
            getTranslated('unexpectedError', Get.context!), Get.context!,
            snackBarType: SnackBarType.warning);
      } catch (_) {}
      if (!completer.isCompleted) {
        completer.complete();
      }
    });


    // 🔥 This makes the method truly await
    await completer.future;
  }

  Future<void> callFirebaseStoretiken(String phoneNumber, String vID) async {
    await authServiceInterface.firebaseAuthTokenStore(
        userInput: phoneNumber, token: vID);
  }

  Future<ResponseModel> checkPhoneForOtp(String phone, FromPage fromPage,
      {String? toNavigateScreen, VoidCallback? onLoginSuccess}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _verificationMsg = '';
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface.checkPhone(phone);
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      responseModel = ResponseModel(apiResponse.response!.data["token"], true);

      bool callRoute = fromPage != FromPage.verification;

      if (callRoute && apiResponse.response!.data["token"] != 'inactive') {
        RouterHelper.getVerificationRoute(
            userInput: phone,
            fromPage: fromPage,
            action: RouteAction.push,
            toNavigateScreen: toNavigateScreen,
            onLoginSuccess: onLoginSuccess);
      } else {
        showCustomSnackBarWidget(
            apiResponse.response!.data["message"], Get.context!,
            snackBarType: SnackBarType.error);
      }
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.error);
      responseModel = ResponseModel(_verificationMsg, false);
    }
    notifyListeners();
    return responseModel;
  }

  Future<ResponseModel> checkPhone(String phone, FromPage? fromPage,
      {String? toNavigateScreen, VoidCallback? onLoginSuccess}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _verificationMsg = '';
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface.checkPhone(phone);
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      responseModel = ResponseModel(apiResponse.response!.data["token"], true);

      bool callRoute = fromPage != FromPage.verification;

      if (callRoute) {
        RouterHelper.getVerificationRoute(
            userInput: phone,
            fromPage: fromPage!,
            action: RouteAction.push,
            toNavigateScreen: toNavigateScreen,
            onLoginSuccess: onLoginSuccess);
      }
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.error);
      responseModel = ResponseModel(_verificationMsg, false);
    }
    notifyListeners();
    return responseModel;
  }

  Future<ResponseModel> verifyEmail(String email) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _verificationMsg = '';
    notifyListeners();
    ApiResponseModel apiResponse =
        await authServiceInterface.verifyEmail(email, _verificationCode, '');

    notifyListeners();
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      String token = apiResponse.response!.data["token"];
      await authServiceInterface.saveUserToken(token);
      await authServiceInterface.updateDeviceToken();
      // final ProfileProvider profileProvider = Provider.of<ProfileProvider>(Get.context!, listen: false);
      // profileProvider.getUserInfo(true);
      responseModel =
          ResponseModel(apiResponse.response!.data["message"], true);
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.error);
      responseModel = ResponseModel(_verificationMsg, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return responseModel;
  }

  Future<void> firebaseOtpLogin(
      {required String phoneNumber,
      required String session,
      required String otp,
      bool isForgetPassword = false,
      String? toNavigateScreen,
      VoidCallback? onLoginSuccess}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await authServiceInterface.firebaseAuthVerify(
      session: session,
      phoneNumber: phoneNumber,
      otp: otp,
      isForgetPassword: isForgetPassword,
    );

    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Map map = apiResponse.response!.data;
      String? token;
      String? tempToken;

      try {
        token = map["token"];
        tempToken = map["temp_token"];
      } catch (error) {
        log('$error');
      }

      if (isForgetPassword) {
        RouterHelper.getResetPasswordRoute(
          mobileNumber: phoneNumber,
          otp: otp,
          action: RouteAction.push,
        );
      } else {
        String countryCode = CountryCodeHelper.getCountryCode(phoneNumber)!;
        if (_isActiveRememberMe) {
          saveUserEmailAndPassword(UserLogData(
              countryCode: countryCode,
              phoneNumber: CountryCodeHelper.extractPhoneNumber(
                  countryCode, phoneNumber),
              email: null,
              password: null));
        }
        if (token != null) {
          await authServiceInterface.saveUserToken(token);
          await authServiceInterface.updateDeviceToken();
          navigateToHome(toNavigateScreen, onLoginSuccess);
        } else if (tempToken != null) {
          RouterHelper.getOtpRegistrationRoute(
            tempToken: tempToken,
            userInput: phoneNumber,
            action: RouteAction.push,
            toNavigateScreen: toNavigateScreen,
            onLoginSuccess: onLoginSuccess,
          );
        }
      }
    } else {
      ApiChecker.checkApi(apiResponse, firebaseResponse: true);
    }

    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
  }

  Future<ResponseModel> registerWithOtp(String name,
      {String? email, required String phone}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _loginErrorMessage = '';
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface
        .registerWithOtp(name, email: email, phone: phone);
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      String? token;
      Map map = apiResponse.response!.data;
      if (map.containsKey('token')) {
        token = map["token"];
      }
      if (token != null) {
        await authServiceInterface.saveUserToken(token);
      }
      responseModel = ResponseModel('verification', token != null);
    } else {
      _loginErrorMessage = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.error);
      responseModel = ResponseModel(_loginErrorMessage, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return responseModel;
  }

  Future<(ResponseModel?, String?)> verifyPhoneForOtp(String phone) async {
    _isPhoneNumberVerificationButtonLoading = true;
    String phoneNumber = phone;
    if (phone.contains('++')) {
      phoneNumber = phone.replaceAll('++', '+');
    }
    _verificationMsg = '';
    notifyListeners();
    ApiResponseModel apiResponse =
        await authServiceInterface.verifyOtp(phoneNumber, _verificationCode);
    notifyListeners();
    ResponseModel? responseModel;
    String? token;
    String? tempToken;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Map map = apiResponse.response!.data;
      if (map.containsKey('temporary_token')) {
        tempToken = map["temporary_token"];
      } else if (map.containsKey('token')) {
        token = map["token"];
      }

      if (token != null) {
        await authServiceInterface.saveUserToken(token);
        responseModel = ResponseModel('verification', true);
      } else if (tempToken != null) {
        responseModel = ResponseModel('verification', true);
      }
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.warning);
      responseModel = ResponseModel(_verificationMsg, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return (responseModel, tempToken);
  }

  Future<(ResponseModel, String?)> registerWithSocialMedia(String name,
      {required String email, String? phone}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _loginErrorMessage = '';
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface
        .registerWithSocialMedia(name, email: email, phone: phone);
    ResponseModel responseModel;
    String? token;
    String? tempToken;

    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Map map = apiResponse.response!.data;
      if (map.containsKey('token')) {
        token = map["token"];
      }
      if (map.containsKey('temp_token')) {
        tempToken = map["temp_token"];
      }

      if (token != null) {
        authServiceInterface.saveUserToken(token);
        responseModel = ResponseModel('verification', true);
      } else if (tempToken != null) {
        responseModel = ResponseModel('verification', true);
      } else {
        responseModel = ResponseModel('', false);
      }
    } else {
      _loginErrorMessage = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_loginErrorMessage, Get.context!,
          snackBarType: SnackBarType.warning);
      responseModel = ResponseModel(_loginErrorMessage, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return (responseModel, tempToken);
  }

  int resendTime = 0;

  Future<ResponseModel> sendOtpToPhone(String phone, String temporaryToken,
      {bool fromResend = false}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse;
    if (fromResend) {
      apiResponse =
          await authServiceInterface.resendPhoneOtp(phone, temporaryToken);
    } else {
      apiResponse =
          await authServiceInterface.sendOtpToPhone(phone, temporaryToken);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response?.statusCode == 200) {
      responseModel = ResponseModel(apiResponse.response!.data["token"], true);
      // resendTime = (apiResponse.response!.data["resend_time"]);
    } else {
      String? errorMessage;
      if (apiResponse.error is String) {
        errorMessage = apiResponse.error.toString();
      } else {
        ErrorResponse errorResponse = apiResponse.error;
        errorMessage = errorResponse.errors![0].message;
      }
      responseModel = ResponseModel(errorMessage, false);
    }
    notifyListeners();
    return responseModel;
  }

  Future<ResponseModel> verifyProfileInfo(String userInput, String type) async {
    _isPhoneNumberVerificationButtonLoading = true;
    _verificationMsg = '';
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface.verifyProfileInfo(
        userInput: userInput, token: _verificationCode, type: type);
    ResponseModel? responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      final ProfileController profileProvider =
          Provider.of<ProfileController>(Get.context!, listen: false);
      profileProvider.getUserInfo(Get.context!);
      showCustomSnackBarWidget(
          apiResponse.response!.data['message'], Get.context!,
          snackBarType: SnackBarType.success);
      responseModel = ResponseModel('verification', true);
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.warning);
      responseModel = ResponseModel(_verificationMsg, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return (responseModel);
  }

  Future<ResponseModel> verifyPhone(String phone, String token) async {
    _isPhoneNumberVerificationButtonLoading = true;
    String phoneNumber = phone;
    if (phone.contains('++')) {
      phoneNumber = phone.replaceAll('++', '+');
    }
    _verificationMsg = '';
    notifyListeners();

    ApiResponseModel apiResponse = await authServiceInterface.verifyPhone(
        phoneNumber, token, _verificationCode);
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      responseModel =
          ResponseModel(apiResponse.response!.data["message"], true);
      String token = apiResponse.response!.data["token"];
      await authServiceInterface.saveUserToken(token);
      await authServiceInterface.updateDeviceToken();
    } else {
      _verificationMsg = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_verificationMsg, Get.context!,
          snackBarType: SnackBarType.error);
      responseModel = ResponseModel(_verificationMsg, false);
    }

    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return responseModel;
  }

  Future<ApiResponseModel> verifyOtpForResetPassword(String phone) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();

    ApiResponseModel apiResponse =
        await authServiceInterface.verifyOtp(phone, _verificationCode);
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
    } else {
      _isPhoneNumberVerificationButtonLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  Future<ApiResponseModel> resetPassword(String identity, String otp,
      String password, String confirmPassword) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse = await authServiceInterface.resetPassword(
        identity, otp, password, confirmPassword);
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      showCustomSnackBarWidget(
          getTranslated('password_reset_successfully', Get.context!),
          Get.context!,
          snackBarType: SnackBarType.success);
      RouterHelper.getLoginRoute(action: RouteAction.pushNamedAndRemoveUntil);
    } else {
      _isPhoneNumberVerificationButtonLoading = false;
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
    return apiResponse;
  }

  // for phone verification
  bool _isPhoneNumberVerificationButtonLoading = false;
  bool get isPhoneNumberVerificationButtonLoading =>
      _isPhoneNumberVerificationButtonLoading;
  String _email = '';
  String _phone = '';

  String get email => _email;
  String get phone => _phone;

  void updateEmail(String email) {
    _email = email;
    notifyListeners();
  }

  void updatePhone(String phone) {
    _phone = phone;
    notifyListeners();
  }

  String _verificationCode = '';
  String get verificationCode => _verificationCode;
  bool _isEnableVerificationCode = false;
  bool get isEnableVerificationCode => _isEnableVerificationCode;

  void updateVerificationCode(String query) {
    if (query.length == 6) {
      _isEnableVerificationCode = true;
    } else {
      _isEnableVerificationCode = false;
    }
    _verificationCode = query;
    notifyListeners();
  }

  String getUserToken() {
    return authServiceInterface.getUserToken();
  }

  String? getGuestToken() {
    return authServiceInterface.getGuestIdToken();
  }

  bool isLoggedIn() {
    return authServiceInterface.isLoggedIn();
  }

  bool isGuestIdExist() {
    return authServiceInterface.isGuestIdExist();
  }

  Future<bool> clearSharedData() {
    return authServiceInterface.clearSharedData();
  }

  Future<bool> clearGuestId() async {
    return await authServiceInterface.clearGuestId();
  }

  void saveUserEmailAndPassword(UserLogData userLogData) {
    authServiceInterface
        .saveUserEmailAndPassword(jsonEncode(userLogData.toJson()));
    _isActiveRememberMe = false;
  }

  UserLogData? getUserData() {
    UserLogData? userData;
    try {
      userData =
          UserLogData.fromJson(jsonDecode(authServiceInterface.getUserEmail()));
    } catch (error) {
      debugPrint('error ===> $error');
    }

    return userData;
  }

  Future<bool> clearUserEmailAndPassword() async {
    return authServiceInterface.clearUserEmailAndPassword();
  }

  String getUserPassword() {
    return authServiceInterface.getUserPassword();
  }

  Future<ResponseModel?> forgetPassword(
      {required ConfigModel config,
      required String phoneOrEmail,
      required String type,
      bool isResend = false}) async {
    ResponseModel? responseModel;
    if (isResend) {
      _resendButtonLoading = true;
    } else {
      _isForgotPasswordLoading = true;
    }

    isSentToMail(false);
    notifyListeners();

    if (type == 'phone' && config.customerVerification?.firebase == 1) {
      await firebaseVerifyPhoneNumber(phoneOrEmail,
          isResend ? FromPage.verification : FromPage.forgetPassword,
          isForgetPassword: true);
    } else {
      responseModel = await _forgetPassword(phoneOrEmail, type);
    }

    if (isResend) {
      _resendButtonLoading = false;
    } else {
      _isForgotPasswordLoading = false;
    }

    notifyListeners();
    return responseModel;
  }

  Future<ResponseModel> _forgetPassword(String email, String type) async {
    _isForgotPasswordLoading = true;
    _resendButtonLoading = true;
    notifyListeners();

    ApiResponseModel apiResponse =
        await authServiceInterface.forgetPassword(email, type);
    ResponseModel responseModel;

    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      responseModel =
          ResponseModel(apiResponse.response!.data["message"], true);
      isSentToMail(apiResponse.response!.data["type"] == 'sent_to_mail');
    } else {
      responseModel = ResponseModel(
          ApiChecker.getError(apiResponse).errors![0].message, false);
      ApiChecker.checkApi(apiResponse);
    }
    _resendButtonLoading = false;
    _isForgotPasswordLoading = false;
    notifyListeners();

    return responseModel;
  }

  void isSentToMail(bool value) {
    _sendToEmail = value;
    notifyListeners();
  }

  Future<ResponseModel> verifyToken(String email) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await authServiceInterface.verifyToken(email, _verificationCode);

    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    ResponseModel responseModel;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      responseModel =
          ResponseModel(apiResponse.response!.data["message"], true);
    } else {
      responseModel = ResponseModel(
          ApiChecker.getError(apiResponse).errors![0].message, false);
    }
    return responseModel;
  }

  Future<(ResponseModel?, String?)> existingAccountCheck(
      {required String email,
      required int userResponse,
      required String medium}) async {
    _isPhoneNumberVerificationButtonLoading = true;
    notifyListeners();
    ApiResponseModel apiResponse =
        await authServiceInterface.existingAccountCheck(
            email: email, userResponse: userResponse, medium: medium);
    ResponseModel responseModel;
    String? token;
    String? tempToken;
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      Map map = apiResponse.response!.data;

      if (map.containsKey('token')) {
        token = map["token"];
      }

      if (map.containsKey('temp_token')) {
        tempToken = map["temp_token"];
      }

      if (token != null) {
        await authServiceInterface.saveUserToken(token);
        responseModel = ResponseModel('token', true);
      } else if (tempToken != null) {
        responseModel = ResponseModel('tempToken', true);
      } else {
        responseModel = ResponseModel('', true);
      }
    } else {
      _loginErrorMessage = ApiChecker.getError(apiResponse).errors![0].message;
      showCustomSnackBarWidget(_loginErrorMessage, Get.context!,
          snackBarType: SnackBarType.warning);
      responseModel = ResponseModel(_loginErrorMessage, false);
    }
    _isPhoneNumberVerificationButtonLoading = false;
    notifyListeners();
    return (responseModel, tempToken);
  }

  Future<void> getGuestIdUrl() async {
    ApiResponseModel apiResponse = await authServiceInterface.getGuestId();
    if (apiResponse.response != null &&
        apiResponse.response!.statusCode == 200) {
      authServiceInterface
          .saveGuestId(apiResponse.response!.data['guest_id'].toString());
      authServiceInterface
          .saveGuestCartId(apiResponse.response!.data['guest_id'].toString());
    } else {
      ApiChecker.checkApi(apiResponse);
    }
    notifyListeners();
  }

  void toggleTermsCheck() {
    _isAcceptTerms = !_isAcceptTerms;
    notifyListeners();
  }

  void toggleIsNumberLogin({bool? value, bool isUpdate = true}) {
    if (value == null) {
      _isNumberLogin = !_isNumberLogin;
    } else {
      _isNumberLogin = value;
    }

    if (isUpdate) {
      notifyListeners();
    }
  }

  void toggleIsNumberLoginScreenText({bool? value, bool isUpdate = true}) {
    if (value == null) {
      _isNumberLoginScreenText = !_isNumberLoginScreenText;
    } else {
      _isNumberLoginScreenText = value;
    }

    if (isUpdate) {
      notifyListeners();
    }
  }

  void toggleRememberMe() {
    _isActiveRememberMe = !_isActiveRememberMe;
    notifyListeners();
  }

  void clearVerificationMessage() {
    _verificationMsg = '';
  }

  void removeGoogleLogIn() {
    final GoogleSignIn googleSignIn = GoogleSignIn.instance;
    googleSignIn.signOut();
    googleSignIn.disconnect();
  }

  String? getGuestCartId() {
    return authServiceInterface.getGuestCartId();
  }

  void navigateToHome(String? fromPage, VoidCallback? onLoginSuccess) {
    if (fromPage != null) {
      if (fromPage.startsWith('/dashboard')) {
        final uri = Uri.parse(fromPage);
        final pageParam = uri.queryParameters['page'];
        RouterHelper.getDashboardRoute(
            action: RouteAction.pushReplacement, page: pageParam ?? 'home');
      } else if (onLoginSuccess != null) {
        if (Navigator.of(Get.context!).canPop()) {
          GoRouter.of(Get.context!).pop();
        }
        onLoginSuccess();
      } else {
        if (Navigator.of(Get.context!).canPop()) {
          GoRouter.of(Get.context!).pop();
        }
        GoRouter.of(Get.context!).replace(fromPage);
      }
    } else {
      RouterHelper.getDashboardRoute(action: RouteAction.pushReplacement);
    }
  }
}
