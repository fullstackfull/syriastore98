import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/common/basewidget/merchant_logo.dart';
import 'package:syriapharmacy/common/basewidget/show_custom_snakbar_widget.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/controllers/google_login_controller.dart';
import 'package:syriapharmacy/features/auth/widgets/existing_account_bottom_sheet.dart';
import 'package:syriapharmacy/features/auth/widgets/social_login_widget.dart';
import 'package:syriapharmacy/features/profile/domain/models/profile_model.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/helper/responsive_helper.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/localization/language_constrants.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/utill/custom_themes.dart';
import 'package:syriapharmacy/utill/dimensions.dart';
import 'package:syriapharmacy/utill/images.dart';
import 'package:provider/provider.dart';
import 'package:syriapharmacy/core/config/merchant_scope.dart';

class OnlySocialLoginWidget extends StatefulWidget {
  final bool fromLogout;
  final String? fromPage;
  final VoidCallback? onLoginSuccess;

  /// The capability decisions of this build; tests pass their own.
  final CapabilityGates? gates;
  const OnlySocialLoginWidget(
      {super.key,
      this.fromLogout = false,
      this.fromPage,
      this.onLoginSuccess,
      this.gates});

  @override
  State<OnlySocialLoginWidget> createState() => _OnlySocialLoginWidgetState();
}

class _OnlySocialLoginWidgetState extends State<OnlySocialLoginWidget> {
  Future<void> route(
      bool isRoute,
      String? token,
      String? temporaryToken,
      ProfileModel? profileModel,
      String? errorMessage,
      String? loginMedium) async {
    if (isRoute) {
      if (token != null) {
        RouterHelper.getDashboardRoute(
            action: RouteAction.pushNamedAndRemoveUntil);
      } else if (temporaryToken != null && temporaryToken.isNotEmpty) {
        RouterHelper.getOtpRegistrationRoute(
          tempToken: temporaryToken,
          userInput:
              Provider.of<GoogleSignInController>(Get.context!, listen: false)
                      .googleAccount
                      ?.email ??
                  '',
          userName:
              Provider.of<GoogleSignInController>(Get.context!, listen: false)
                      .googleAccount
                      ?.displayName ??
                  '',
          action: RouteAction.pushNamedAndRemoveUntil,
        );
      } else if (profileModel != null) {
        showModalBottomSheet(
            context: context,
            isScrollControlled: true,
            backgroundColor:
                Theme.of(context).primaryColor.withValues(alpha: 0),
            builder: (con) => ExistingAccountBottomSheet(
                  profileModel: profileModel,
                  socialLoginMedium: loginMedium!,
                  con: con,
                ));
      } else {
        showCustomSnackBarWidget(errorMessage, Get.context!,
            snackBarType: SnackBarType.error);
      }
    } else {
      showCustomSnackBarWidget(errorMessage, Get.context!,
          snackBarType: SnackBarType.error);
    }
  }

  @override
  Widget build(BuildContext context) {
    final double width = MediaQuery.of(context).size.width;
    final Size size = MediaQuery.of(context).size;

    final socialLogin = Provider.of<SplashController>(context, listen: false)
        .configModel
        ?.customerLogin
        ?.socialMediaLoginOptions;

    // The build decides first (capability defines), the shop second.
    final gates = widget.gates ?? CapabilityGates.fromBuild();
    final bool showGoogle =
        gates.showGoogleSignIn(backendEnabled: socialLogin?.google == 1);
    final bool showApple = gates.showAppleSignIn(
        backendEnabled: socialLogin?.apple == 1,
        platform: defaultTargetPlatform);

    // The separator needs a button above it. A build with no social capability
    // (no Google client id, no Apple opt-in) gets a plain notice instead of a
    // lone "OR" divider; the guest link below stays.
    final bool hasSocialButtons = showGoogle || showApple;

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;

        Navigator.pop(context);
      },
      child: Scaffold(
        body: Column(children: [
          SizedBox(
            height: size.height * 0.08,
          ),
          Center(
            child: Container(
              width: width > 700 ? 450 : width,
              margin: const EdgeInsets.only(top: Dimensions.paddingSizeLarge),
              padding: width > 700
                  ? const EdgeInsets.all(Dimensions.paddingSizeDefault)
                  : null,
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
                            spreadRadius: 0,
                            offset: const Offset(0, 10)),
                      ],
                    )
                  : null,
              child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    SizedBox(height: size.height * 0.05),
                    const Directionality(
                      textDirection: TextDirection.ltr,
                      child: MerchantLogo(
                        height: 100,
                        width: 150,
                        // CustomAssetImageWidget's own default fit, spelled
                        // out so the lockup is inscribed exactly as before.
                        fit: BoxFit.contain,
                      ),
                    ),
                    SizedBox(
                      height: size.height * 0.07,
                    ),
                    Text(
                      "${getTranslated('on_boarding_title_one', context)!} ${MerchantScope.nameIn(context)}",
                      style: titilliumRegular.copyWith(
                        fontSize: Dimensions.fontSizeLarge,
                        color: Theme.of(context).textTheme.bodyMedium?.color,
                      ),
                    ),
                    const SizedBox(height: Dimensions.paddingSizeExtraLarge),
                    if (showGoogle) ...[
                      Row(children: [
                        Expanded(child: Container()),
                        Expanded(
                          flex: 4,
                          child: Consumer<AuthController>(
                              builder: (context, authProvider, child) {
                            return InkWell(
                              onTap: () => googleLogin(context, widget.fromPage,
                                  widget.onLoginSuccess),
                              child: Container(
                                padding: const EdgeInsets.symmetric(
                                    vertical: Dimensions.paddingSizeDefault),
                                decoration: BoxDecoration(
                                  color: Theme.of(context)
                                      .hintColor
                                      .withValues(alpha: 0.08),
                                  borderRadius: BorderRadius.circular(
                                      Dimensions.radiusSmall),
                                  border: Border.all(
                                      color: Theme.of(context)
                                          .primaryColor
                                          .withValues(alpha: 0.1)),
                                ),
                                child: Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: [
                                    Image.asset(
                                      Images.google,
                                      height: ResponsiveHelper.isTab(context)
                                          ? 20
                                          : 15,
                                      width: ResponsiveHelper.isTab(context)
                                          ? 20
                                          : 15,
                                    ),
                                    const SizedBox(
                                        width:
                                            Dimensions.paddingSizeExtraSmall),
                                    Text(
                                      getTranslated(
                                          "continue_with_google", context)!,
                                      style: robotoBold.copyWith(
                                        fontSize: Dimensions.fontSizeDefault,
                                        color: Theme.of(context)
                                            .textTheme
                                            .bodyMedium
                                            ?.color,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            );
                          }),
                        ),
                        Expanded(child: Container()),
                      ]),
                      const SizedBox(height: Dimensions.paddingSizeLarge),
                    ],
                    if (false /* socialLogin?.facebook == 1 */) ...[
                      Row(children: [
                        Expanded(child: Container()),
                        Expanded(
                          flex: 4,
                          child: Consumer<AuthController>(
                              builder: (context, authProvider, child) {
                            return InkWell(
                              onTap: () => facebookLogin(context,
                                  widget.fromPage, widget.onLoginSuccess),
                              child: Container(
                                padding: const EdgeInsets.symmetric(
                                    vertical: Dimensions.paddingSizeDefault),
                                decoration: BoxDecoration(
                                  color: Theme.of(context)
                                      .hintColor
                                      .withValues(alpha: 0.08),
                                  borderRadius: BorderRadius.circular(
                                      Dimensions.radiusSmall),
                                  border: Border.all(
                                      color: Theme.of(context)
                                          .primaryColor
                                          .withValues(alpha: 0.1)),
                                ),
                                child: Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: [
                                    Image.asset(
                                      Images.facebook,
                                      height: ResponsiveHelper.isTab(context)
                                          ? 20
                                          : 15,
                                      width: ResponsiveHelper.isTab(context)
                                          ? 20
                                          : 15,
                                    ),
                                    const SizedBox(
                                        width:
                                            Dimensions.paddingSizeExtraSmall),
                                    Text(
                                        getTranslated(
                                            "continue_with_facebook", context)!,
                                        style: robotoBold.copyWith(
                                          fontSize: Dimensions.fontSizeDefault,
                                          color: Theme.of(context)
                                              .textTheme
                                              .bodyMedium
                                              ?.color,
                                        )),
                                  ],
                                ),
                              ),
                            );
                          }),
                        ),
                        Expanded(child: Container()),
                      ]),
                      const SizedBox(height: Dimensions.paddingSizeLarge),
                    ],
                    if (showApple) ...[
                      Row(children: [
                        Expanded(child: Container()),
                        Expanded(
                          flex: 4,
                          child: Consumer<AuthController>(
                              builder: (context, authProvider, child) {
                            return InkWell(
                              onTap: () => appleLogin(context, widget.fromPage,
                                  widget.onLoginSuccess),
                              child: Container(
                                padding: const EdgeInsets.symmetric(
                                    vertical: Dimensions.paddingSizeDefault),
                                decoration: BoxDecoration(
                                  color: Theme.of(context)
                                      .hintColor
                                      .withValues(alpha: 0.08),
                                  borderRadius: BorderRadius.circular(
                                      Dimensions.radiusSmall),
                                  border: Border.all(
                                      color: Theme.of(context)
                                          .primaryColor
                                          .withValues(alpha: 0.1)),
                                ),
                                child: Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: [
                                    Image.asset(
                                      Images.appleLogo,
                                      color: Colors.black,
                                      height: ResponsiveHelper.isTab(context)
                                          ? 20
                                          : 15,
                                      width: ResponsiveHelper.isTab(context)
                                          ? 20
                                          : 15,
                                    ),
                                    const SizedBox(
                                        width:
                                            Dimensions.paddingSizeExtraSmall),
                                    Text(
                                        getTranslated(
                                            "continue_with_apple", context)!,
                                        style: robotoBold.copyWith(
                                          fontSize: Dimensions.fontSizeDefault,
                                          color: Colors.black,
                                        )),
                                  ],
                                ),
                              ),
                            );
                          }),
                        ),
                        Expanded(child: Container()),
                      ]),
                      const SizedBox(height: Dimensions.paddingSizeLarge),
                    ],
                    if (hasSocialButtons)
                        Padding(
                          padding: const EdgeInsets.symmetric(
                              horizontal: Dimensions.paddingSizeDefault),
                          child: Row(
                            children: [
                              Expanded(
                                  child:
                                      Divider(color: Theme.of(context).hintColor)),
                              const SizedBox(width: Dimensions.paddingSizeSmall),
                              Text(
                                getTranslated('OR', context)!,
                                style: Theme.of(context)
                                    .textTheme
                                    .displayMedium!
                                    .copyWith(
                                        fontSize: Dimensions.fontSizeDefault,
                                        color: Theme.of(context).hintColor,
                                        fontWeight: FontWeight.w400),
                              ),
                              const SizedBox(width: Dimensions.paddingSizeSmall),
                              Expanded(
                                  child:
                                      Divider(color: Theme.of(context).hintColor)),
                            ],
                          ),
                        )
                    else
                      const _SocialLoginUnavailableNotice(),
                    const SizedBox(height: Dimensions.paddingSizeSmall),
                    Center(
                      child: InkWell(
                        onTap: () => {
                          if (!Provider.of<AuthController>(context,
                                  listen: false)
                              .isLoading)
                            {
                              Provider.of<AuthController>(context,
                                      listen: false)
                                  .getGuestIdUrl(),
                              RouterHelper.getDashboardRoute(
                                  action: RouteAction.pushNamedAndRemoveUntil),
                            }
                        },
                        child: RichText(
                          text: TextSpan(
                            children: [
                              TextSpan(
                                text:
                                    '${getTranslated('continue_as', context)} ',
                                style: titilliumRegular.copyWith(
                                  fontSize: Dimensions.fontSizeDefault,
                                  color: Theme.of(context).hintColor,
                                ),
                              ),
                              TextSpan(
                                text: getTranslated('guest', context),
                                style: titilliumRegular.copyWith(
                                  fontSize: Dimensions.fontSizeDefault,
                                  color: Theme.of(context).primaryColor,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                    ),
                    SizedBox(height: size.height * 0.03),
                  ]),
            ),
          ),
          if (ResponsiveHelper.isDesktop(context)) const SizedBox(height: 50),
        ]),
      ),
    );
  }
}

/// What the social-only page shows when the build offers no sign-in provider:
/// a neutral notice rather than an empty page with a divider. Guest access
/// below it is unaffected.
class _SocialLoginUnavailableNotice extends StatelessWidget {
  const _SocialLoginUnavailableNotice();

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final isArabic = Localizations.localeOf(context).languageCode == 'ar';
    return Padding(
      key: const ValueKey('social-login-unavailable'),
      padding: const EdgeInsets.symmetric(
          horizontal: Dimensions.paddingSizeDefault),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(Icons.info_outline_rounded, color: theme.hintColor, size: 22),
          const SizedBox(width: Dimensions.paddingSizeSmall),
          Expanded(
            child: Text(
              isArabic
                  ? 'تسجيل الدخول غير متاح حالياً. يمكنك المتابعة كضيف.'
                  : 'Sign-in is not available right now. You can continue as a guest.',
              style: titilliumRegular.copyWith(
                fontSize: Dimensions.fontSizeDefault,
                color: theme.hintColor,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
