import 'package:country_code_picker/country_code_picker.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/common/basewidget/custom_button_widget.dart';
import 'package:syriapharmacy/common/basewidget/merchant_logo.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/common/basewidget/custom_textfield_widget.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/enums/from_page.dart';
import 'package:syriapharmacy/features/auth/widgets/condition_check_box_widget.dart';
import 'package:syriapharmacy/features/auth/widgets/social_login_widget.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/controllers/localization_controller.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';
import 'package:provider/provider.dart';

class OtpLoginScreen extends StatefulWidget {
  final bool fromLogout;
  final String? fromPage;
  final VoidCallback? onLoginSuccess;
  const OtpLoginScreen(
      {super.key, this.fromLogout = false, this.fromPage, this.onLoginSuccess});

  @override
  State<OtpLoginScreen> createState() => _OtpLoginScreenState();
}

class _OtpLoginScreenState extends State<OtpLoginScreen> {
  String? countryCode;
  TextEditingController? _phoneNumberController;

  @override
  void initState() {
    super.initState();
    _phoneNumberController = TextEditingController();

    final ConfigModel configModel =
        Provider.of<SplashController>(context, listen: false).configModel!;
    countryCode ??=
        CountryCode.fromCountryCode(configModel.countryCode!).dialCode;
  }

  @override
  Widget build(BuildContext context) {
    final AuthController authProvider =
        Provider.of<AuthController>(context, listen: false);
    final double width = MediaQuery.of(context).size.width;
    final Size size = MediaQuery.of(context).size;
    final ConfigModel configModel =
        Provider.of<SplashController>(context, listen: false).configModel!;
    final SocialMediaLoginOptions? socialStatus =
        configModel.customerLogin?.socialMediaLoginOptions;

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;

        Navigator.pop(context);
      },
      child: Scaffold(
        resizeToAvoidBottomInset: true,
        body: SafeArea(
          child: Stack(children: [
            Positioned(
                top: Dimensions.paddingSizeThirtyFive,
                left:
                    Provider.of<LocalizationController>(context, listen: false)
                            .isLtr
                        ? Dimensions.paddingSizeLarge
                        : null,
                right:
                    Provider.of<LocalizationController>(context, listen: false)
                            .isLtr
                        ? null
                        : Dimensions.paddingSizeLarge,
                child: IconButton(
                  icon: Icon(Icons.arrow_back_ios,
                      size: 20, color: Theme.of(context).primaryColor),
                  onPressed: () {
                    if (widget.fromLogout) {
                      RouterHelper.getDashboardRoute(
                          action: RouteAction.pushNamedAndRemoveUntil);
                    } else {
                      Navigator.of(context).pop();
                    }
                  },
                )),
            Positioned.fill(
              child: SingleChildScrollView(
                child: Align(
                  alignment: Alignment.topCenter,
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Center(
                        child: Container(
                          width: width > 700 ? 450 : width,
                          margin: const EdgeInsets.only(
                              top: Dimensions.paddingSizeLarge),
                          // padding: width > 700 ? const EdgeInsets.all(Dimensions.paddingSizeDefault) : null,
                          decoration: width > 700
                              ? BoxDecoration(
                                  color: Theme.of(context).canvasColor,
                                  borderRadius: BorderRadius.circular(10),
                                  boxShadow: [
                                    BoxShadow(
                                      color: Theme.of(context)
                                          .textTheme
                                          .bodyMedium!
                                          .color!
                                          .withValues(alpha: 0.07),
                                      blurRadius: 30,
                                      offset: const Offset(0, 10),
                                      spreadRadius: 0,
                                    ),
                                  ],
                                )
                              : null,

                          child: Center(
                            child: Column(
                                mainAxisAlignment: MainAxisAlignment.center,
                                children: [
                                  const Directionality(
                                    textDirection: TextDirection.ltr,
                                    child: MerchantLogo(
                                      width: 150,
                                      height: 140,
                                      fit: BoxFit.scaleDown,
                                    ),
                                  ),
                                  SizedBox(height: size.height * 0.1),
                                  Row(children: [
                                    Expanded(child: Container()),
                                    Expanded(
                                      flex: 10,
                                      child: Column(children: [
                                        CustomTextFieldWidget(
                                          showCodePicker: true,
                                          countryDialCode: countryCode,
                                          onCountryChanged:
                                              (CountryCode value) {
                                            countryCode = value.dialCode;
                                          },
                                          // hintText: getTranslated('number_hint', context),
                                          isShowBorder: true,
                                          controller: _phoneNumberController,
                                          inputType: TextInputType.phone,
                                          labelText: getTranslated(
                                              'mobile_number', context),
                                        ),
                                        SizedBox(height: size.height * 0.03),
                                        Consumer<AuthController>(builder:
                                            (context, authProvider, child) {
                                          return Row(
                                            mainAxisAlignment:
                                                MainAxisAlignment.spaceBetween,
                                            crossAxisAlignment:
                                                CrossAxisAlignment.start,
                                            children: [
                                              ConditionCheckBoxTwoLine(),
                                              InkWell(
                                                onTap: () => authProvider
                                                    .toggleRememberMe(),
                                                child: Row(
                                                  children: [
                                                    Container(
                                                      width: 18,
                                                      height: 18,
                                                      decoration: BoxDecoration(
                                                          color: Colors.white,
                                                          border: Border.all(
                                                              color: Theme.of(
                                                                      context)
                                                                  .primaryColor),
                                                          borderRadius:
                                                              BorderRadius
                                                                  .circular(3)),
                                                      child: authProvider
                                                              .isActiveRememberMe
                                                          ? Icon(Icons.done,
                                                              color: Theme.of(
                                                                      context)
                                                                  .primaryColor,
                                                              size: 14)
                                                          : const SizedBox
                                                              .shrink(),
                                                    ),
                                                    const SizedBox(
                                                        width: Dimensions
                                                            .paddingSizeSmall),
                                                    Text(
                                                      getTranslated(
                                                          'remember', context)!,
                                                      style: titilliumRegular
                                                          .copyWith(
                                                              fontSize: Dimensions
                                                                  .fontSizeSmall,
                                                              color: Theme.of(
                                                                      context)
                                                                  .textTheme
                                                                  .bodyLarge
                                                                  ?.color,
                                                              fontWeight:
                                                                  FontWeight
                                                                      .w600),
                                                    ),
                                                    const SizedBox(
                                                        height: Dimensions
                                                            .paddingSizeSmall),
                                                  ],
                                                ),
                                              )
                                            ],
                                          );
                                        }),
                                        SizedBox(height: size.height * 0.03),
                                        Consumer<AuthController>(builder:
                                            (context, authProvider, child) {
                                          return !authProvider
                                                  .isPhoneNumberVerificationButtonLoading
                                              ? CustomButton(
                                                  buttonText: getTranslated(
                                                      'get_otp', context),
                                                  onTap:
                                                      authProvider.isAcceptTerms
                                                          ? () async {
                                                              if (_phoneNumberController!
                                                                  .text
                                                                  .isEmpty) {
                                                                showCustomSnackBarWidget(
                                                                    getTranslated(
                                                                        'enter_phone_number',
                                                                        context),
                                                                    context,
                                                                    snackBarType:
                                                                        SnackBarType
                                                                            .warning);
                                                              } else {
                                                                String
                                                                    phoneWithCountryCode =
                                                                    countryCode! +
                                                                        _phoneNumberController!
                                                                            .text
                                                                            .trim();

                                                                if (configModel
                                                                        .customerVerification
                                                                        ?.firebase ==
                                                                    1) {
                                                                  await authProvider.firebaseVerifyPhoneNumber(
                                                                      phoneWithCountryCode,
                                                                      FromPage
                                                                          .otpLogin,
                                                                      toNavigateScreen:
                                                                          widget
                                                                              .fromPage,
                                                                      onLoginSuccess:
                                                                          widget
                                                                              .onLoginSuccess);
                                                                } else {
                                                                  await authProvider.checkPhoneForOtp(
                                                                      phoneWithCountryCode,
                                                                      FromPage
                                                                          .otpLogin,
                                                                      toNavigateScreen:
                                                                          widget
                                                                              .fromPage,
                                                                      onLoginSuccess:
                                                                          widget
                                                                              .onLoginSuccess);
                                                                }
                                                              }
                                                            }
                                                          : null)
                                              : Center(
                                                  child: CircularProgressIndicator(
                                                      valueColor:
                                                          AlwaysStoppedAnimation<
                                                              Color>(Theme.of(
                                                                  context)
                                                              .primaryColor)));
                                        }),
                                        const SizedBox(
                                            height: Dimensions
                                                .paddingSizeExtraLarge),
                                      ]),
                                    ),
                                    Expanded(child: Container()),
                                  ]),
                                  if (isShowSocialLoginButton(
                                      configModel, socialStatus)) ...[
                                    Center(
                                      child: Text(
                                        getTranslated('or', context)!,
                                        style: titilliumRegular.copyWith(
                                          fontSize: Dimensions.fontSizeDefault,
                                          color: Theme.of(context).hintColor,
                                        ),
                                      ),
                                    ),
                                    const SizedBox(
                                        height: Dimensions.paddingSizeDefault),
                                    Padding(
                                        padding: EdgeInsets.symmetric(
                                            horizontal: Dimensions
                                                .paddingSizeExtraLarge),
                                        child: SocialLoginWidget(
                                            fromPage: widget.fromPage,
                                            onLoginSuccess:
                                                widget.onLoginSuccess)),
                                    const SizedBox(
                                        height: Dimensions.paddingSizeLarge),
                                  ],
                                  Center(
                                    child: InkWell(
                                      onTap: () {
                                        if (!authProvider.isLoading) {
                                          authProvider.removeGoogleLogIn();
                                          authProvider.getGuestIdUrl();
                                          RouterHelper.getDashboardRoute(
                                              action: RouteAction
                                                  .pushNamedAndRemoveUntil);
                                        }
                                      },
                                      child: RichText(
                                          text: TextSpan(children: [
                                        TextSpan(
                                          text:
                                              '${getTranslated('continue_as', context)} ',
                                          style: titilliumRegular.copyWith(
                                            fontSize:
                                                Dimensions.fontSizeDefault,
                                            color: Theme.of(context).hintColor,
                                          ),
                                        ),
                                        TextSpan(
                                          text: getTranslated('guest', context),
                                          style: titilliumRegular.copyWith(
                                            fontWeight: FontWeight.w600,
                                            fontSize:
                                                Dimensions.fontSizeDefault,
                                            color:
                                                Theme.of(context).primaryColor,
                                          ),
                                        ),
                                      ])),
                                    ),
                                  ),
                                ]),
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ]),
        ),
      ),
    );
  }
}

/// Whether the "or" separator and the social block are drawn: the shop allows
/// social login without manual login, and at least one button would follow
/// (Apple / Google, by the build's capability gates). The Facebook flag is not
/// counted: no Facebook button is ever drawn.
@visibleForTesting
bool isShowSocialLoginButton(
  ConfigModel configModel,
  SocialMediaLoginOptions? socialStatus, {
  CapabilityGates? gates,
  TargetPlatform? platform,
}) {
  return (configModel.customerLogin?.loginOption?.socialMediaLogin == 1) &&
      (configModel.customerLogin?.loginOption?.manualLogin != 1) &&
      (gates ?? CapabilityGates.fromBuild()).hasSocialSignIn(
          googleBackendEnabled: socialStatus?.google == 1,
          appleBackendEnabled: socialStatus?.apple == 1,
          platform: platform ?? defaultTargetPlatform);
}
