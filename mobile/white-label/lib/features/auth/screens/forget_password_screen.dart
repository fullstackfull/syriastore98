import 'package:country_code_picker/country_code_picker.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/data/model/response_model.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/helper/number_checker_helper.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';
import 'package:syriapharmacy/common/basewidget/custom_app_bar_widget.dart';
import 'package:syriapharmacy/common/basewidget/merchant_logo.dart';
import 'package:syriapharmacy/common/basewidget/custom_button_widget.dart';
import 'package:syriapharmacy/common/basewidget/custom_textfield_widget.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/features/auth/enums/from_page.dart';

class ForgetPasswordScreen extends StatefulWidget {
  const ForgetPasswordScreen({super.key});
  @override
  State<ForgetPasswordScreen> createState() => _ForgetPasswordScreenState();
}

class _ForgetPasswordScreenState extends State<ForgetPasswordScreen> {
  TextEditingController? _userInputController;
  String? _countryCode;

  final GlobalKey<ScaffoldMessengerState> _key = GlobalKey();

  final GlobalKey<FormState> forgetFormKey = GlobalKey<FormState>();

  final ConfigModel config =
      Provider.of<SplashController>(Get.context!, listen: false).configModel!;

  @override
  void initState() {
    _userInputController = TextEditingController();
    final AuthController authProvider =
        Provider.of<AuthController>(context, listen: false);

    authProvider.clearVerificationMessage();
    authProvider.setIsLoading = false;
    authProvider.setIsPhoneVerificationButttonLoading = false;
    authProvider.toggleIsNumberLogin(value: false, isUpdate: false);
    _countryCode = CountryCode.fromCountryCode(
            Provider.of<SplashController>(context, listen: false)
                .configModel!
                .countryCode!)
        .dialCode;
    super.initState();
  }

  @override
  Widget build(BuildContext context) {
    final ConfigModel configModel =
        Provider.of<SplashController>(context, listen: false).configModel!;
    return Scaffold(
      key: _key,
      appBar: CustomAppBar(title: getTranslated('forget_password', context)),
      body: Consumer<AuthController>(builder: (context, authProvider, _) {
        return Consumer<SplashController>(
            builder: (context, splashProvider, _) {
          return Form(
            key: forgetFormKey,
            child: ListView(
                padding: const EdgeInsets.all(Dimensions.paddingSizeDefault),
                children: [
                  Center(
                      child: Padding(
                          padding: const EdgeInsets.all(50),
                          child: const MerchantLogo(
                              height: 150, width: 150))),
                  Text(getTranslated('forget_password', context)!,
                      textAlign: TextAlign.center,
                      style: textBold.copyWith(
                          fontSize: Dimensions.fontSizeLarge,
                          color: Theme.of(context).textTheme.bodyLarge?.color)),
                  Text(
                      getTranslated(
                          'enter_phone_number_for_password_reset', context)!,
                      textAlign: TextAlign.center,
                      style: textRegular.copyWith(
                        color: Theme.of(context).hintColor,
                        fontSize: Dimensions.fontSizeDefault,
                      )),
                  const SizedBox(height: Dimensions.marginSizeAuthSmall),
                  Selector<AuthController, bool>(
                    selector: (context, authProvider) =>
                        authProvider.isNumberLogin,
                    builder: (_, isNumberLogin, ___) {
                      return CustomTextFieldWidget(
                        countryDialCode: isNumberLogin ? _countryCode : null,
                        showCodePicker: isNumberLogin,
                        onCountryChanged: (CountryCode value) {
                          _countryCode = value.dialCode;
                        },
                        onChanged: (String text) {
                          final numberRegExp = RegExp(r'^[+-]?[0-9]+$');

                          if (text.isEmpty && authProvider.isNumberLogin) {
                            authProvider.toggleIsNumberLogin();
                          }
                          if (text.startsWith(numberRegExp) &&
                              !authProvider.isNumberLogin) {
                            authProvider.toggleIsNumberLogin();
                          }

                          final emailRegExp = RegExp(r'@');

                          if (text.contains(emailRegExp) &&
                              authProvider.isNumberLogin) {
                            authProvider.toggleIsNumberLogin();
                          }
                        },
                        hintText: '',
                        isShowBorder: true,
                        controller: _userInputController,
                        inputType: TextInputType.number,
                        labelText: getTranslated('phone', context),
                      );
                    },
                  ),
                  const SizedBox(height: Dimensions.bannerPadding),
                  CustomButton(
                    isLoading: (authProvider.isLoading ||
                        authProvider.isForgotPasswordLoading ||
                        authProvider.resendButtonLoading),
                    buttonText: getTranslated('send', context),
                    onTap: () async {
                      if (forgetFormKey.currentState?.validate() ?? false) {
                        // التحقق من forgotPasswordVerification
                        // إذا كان 'phone'، نسمح به دائماً بغض عن customerVerification
                        if (config.forgotPasswordVerification == null ||
                            config.forgotPasswordVerification == 'off') {
                          showCustomSnackBarWidget(
                              getTranslated(
                                  'forgot_password_configuration_is_not',
                                  context),
                              context,
                              snackBarType: SnackBarType.warning);
                        } else if (_userInputController!.text.isEmpty) {
                          showCustomSnackBarWidget(
                              getTranslated('enter_email_or_phone', context),
                              context,
                              snackBarType: SnackBarType.warning);
                        } else if (!NumberCheckerHelper.isNumber(
                            _userInputController!.text.trim())) {
                          showCustomSnackBarWidget(
                              getTranslated('enter_phone_number', context),
                              context,
                              snackBarType: SnackBarType.warning);
                        } else if (config.customerVerification?.phone == 0 &&
                                   config.customerVerification?.firebase == 0 &&
                                   config.customerVerification?.email == 0) {
                          // توضيح للمستخدم أن الـ Backend بحاجة إلى تفعيل طريقة تحقق
                          showCustomSnackBarWidget(
                              'يرجى تفعيل طريقة التحقق في إعدادات النظام للسماح بإعادة تعيين كلمة المرور',
                              context,
                              snackBarType: SnackBarType.warning);
                        } else {
                          String userInput = _userInputController!.text.trim();
                          bool isNumber =
                              NumberCheckerHelper.isNumber(userInput);

                          if (isNumber) {
                            userInput = _countryCode! + userInput;
                          }

                          ResponseModel? response =
                              await authProvider.forgetPassword(
                                  config: configModel,
                                  phoneOrEmail: userInput,
                                  type: isNumber ? 'phone' : 'email');

                          if (response != null && response.isSuccess) {
                            if (isNumber && !authProvider.sendToEmail) {
                              RouterHelper.getVerificationRoute(
                                userInput: userInput,
                                fromPage: FromPage.forgetPassword,
                                action: RouteAction.push,
                              );
                            } else {
                              if (context.mounted) {
                                showCustomSnackBarWidget(
                                    response.message, context,
                                    snackBarType: SnackBarType.warning);
                              }
                            }
                          } else if (response != null && !response.isSuccess) {
                            if (context.mounted) {
                              showCustomSnackBarWidget(
                                  response.message, context,
                                  snackBarType: SnackBarType.warning);
                            }
                          }
                        }
                      }
                    },
                  ),
                ]),
          );
        });
      }),
    );
  }
}
