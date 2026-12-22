import 'package:flutter/material.dart';
import 'package:syriapharmacy/common/enums/local_caches_type_enum.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/network/legacy_endpoints.dart';
import 'package:syriapharmacy/localization/models/language_model.dart';
import 'package:syriapharmacy/utill/images.dart';

class AppConstants {
  // App identity is injected at build time (lib/core/config/app_build_config.dart,
  // `--dart-define` / `--dart-define-from-file=white_label/<merchant>.json`).
  // The defaults equal the historical constants, so a plain build is unchanged.
  static const String appName = BuildDefines.appName;
  static const String slogan = BuildDefines.slogan;
  /// This build's version. MUST match `version:` in pubspec.yaml (currently 1.0.0+1; the generator sets it per merchant) — it is what
  /// the app tells the shop in X-App-Version, what Monitoring groups crashes and traffic by, and
  /// what the forced-update check compares against the shop's configured minimum.
  ///
  /// Two corrections live in this one line. It sat at '16.2.1' — the marketplace template's own
  /// numbering, never this app's — reporting a version no build ever had. Corrected to the
  /// pubspec's 2.0.1, it then sat BELOW the floor the live shop publishes (user_app_version_control
  /// requires 2.1), so every build made from this branch was held at the update screen. The repo
  /// now carries the release its own shop asks for.
  static const String appVersion = BuildDefines.appVersion;

  ///Flutter SDK 3.41.9
  static const bool demo = false;

  static Function(GlobalKey)? runAddToCartAnimation;

  static const int imageQuality = 100;
  static const LocalCachesTypeEnum cachesType = LocalCachesTypeEnum.all;

  static const String baseUrl = BuildDefines.apiBaseUrl;

  static const String googleServerClientId = BuildDefines.googleServerClientId;
  static const String userId = 'userId';

  static const String name = 'name';
  static const String categoriesUri = LegacyEndpoints.categoriesUri;
  static const String categoryPageHeaderUri =
      LegacyEndpoints.categoryPageHeaderUri;
  static const String brandUri = LegacyEndpoints.brandUri;

  static const String brandProductUri = LegacyEndpoints.brandProductUri;
  static const String categoryProductUri = LegacyEndpoints.categoryProductUri;
  static const String registrationUri = LegacyEndpoints.registrationUri;
  static const String loginUri = LegacyEndpoints.loginUri;

  static const String themeHomeUri = LegacyEndpoints.themeHomeUri;
  static const String themeVersionUri = LegacyEndpoints.themeVersionUri;
  static const String themeSectionsUri = LegacyEndpoints.themeSectionsUri;

  static const String appHealthUri = LegacyEndpoints.appHealthUri;

  static const String deepLinkResolveUri = LegacyEndpoints.deepLinkResolveUri;

  static const String analyticsEventsUri = LegacyEndpoints.analyticsEventsUri;

  static const String pendingCrashCount = 'pending_crash_count';

  static const String logOut = LegacyEndpoints.logOut;
  static const String latestProductUri = LegacyEndpoints.latestProductUri;
  static const String newArrivalProductUri =
      LegacyEndpoints.newArrivalProductUri;
  static const String topProductUri = LegacyEndpoints.topProductUri;
  static const String bestSellingProductUri =
      LegacyEndpoints.bestSellingProductUri;
  static const String discountedProductUri =
      LegacyEndpoints.discountedProductUri;
  static const String featuredProductUri = LegacyEndpoints.featuredProductUri;
  static const String homeCategoryProductUri =
      LegacyEndpoints.homeCategoryProductUri;
  static const String productDetailsUri = LegacyEndpoints.productDetailsUri;
  static const String productReviewUri = LegacyEndpoints.productReviewUri;
  static const String searchUri = LegacyEndpoints.searchUri;
  static const String getSuggestionProductName =
      LegacyEndpoints.getSuggestionProductName;
  static const String configUri = LegacyEndpoints.configUri;
  static const String cacheDurationUri = LegacyEndpoints.cacheDurationUri;
  static const String addWishListUri = LegacyEndpoints.addWishListUri;
  static const String removeWishListUri = LegacyEndpoints.removeWishListUri;
  static const String updateProfileUri = LegacyEndpoints.updateProfileUri;
  static const String customerUri = LegacyEndpoints.customerUri;
  static const String addressListUri = LegacyEndpoints.addressListUri;
  static const String removeAddressUri = LegacyEndpoints.removeAddressUri;
  static const String addAddressUri = LegacyEndpoints.addAddressUri;
  static const String getWishListUri = LegacyEndpoints.getWishListUri;
  static const String supportTicketUri = LegacyEndpoints.supportTicketUri;
  static const String getBannerList = LegacyEndpoints.getBannerList;
  static const String relatedProductUri = LegacyEndpoints.relatedProductUri;
  static const String orderUri = LegacyEndpoints.orderUri;
  static const String orderDetailsUri = LegacyEndpoints.orderDetailsUri;
  static const String orderPlaceUri = LegacyEndpoints.orderPlaceUri;
  static const String sellerUri = LegacyEndpoints.sellerUri;
  static const String sellerProductUri = LegacyEndpoints.sellerProductUri;
  static const String sellerList = LegacyEndpoints.sellerList;
  static const String trackingUri = LegacyEndpoints.trackingUri;
  static const String forgetPasswordUri = LegacyEndpoints.forgetPasswordUri;
  static const String getSupportTicketUri = LegacyEndpoints.getSupportTicketUri;
  static const String supportTicketConversationUri =
      LegacyEndpoints.supportTicketConversationUri;
  static const String supportTicketReplyUri =
      LegacyEndpoints.supportTicketReplyUri;
  static const String closeSupportTicketUri =
      LegacyEndpoints.closeSupportTicketUri;
  static const String submitReviewUri = LegacyEndpoints.submitReviewUri;
  static const String getOrderWiseReview = LegacyEndpoints.getOrderWiseReview;
  static const String updateOrderWiseReview =
      LegacyEndpoints.updateOrderWiseReview;
  static const String deleteOrderWiseReviewImage =
      LegacyEndpoints.deleteOrderWiseReviewImage;
  static const String flashDealUri = LegacyEndpoints.flashDealUri;
  static const String featuredDealUri = LegacyEndpoints.featuredDealUri;
  static const String flashDealProductUri = LegacyEndpoints.flashDealProductUri;
  static const String counterUri = LegacyEndpoints.counterUri;
  static const String socialLinkUri = LegacyEndpoints.socialLinkUri;
  static const String shippingUri = LegacyEndpoints.shippingUri;
  static const String couponUri = LegacyEndpoints.couponUri;
  static const String messageUri = LegacyEndpoints.messageUri;
  static const String chatInfoUri = LegacyEndpoints.chatInfoUri;
  static const String searchChat = LegacyEndpoints.searchChat;
  static const String sendMessageUri = LegacyEndpoints.sendMessageUri;
  static const String seenMessageUri = LegacyEndpoints.seenMessageUri;
  static const String tokenUri = LegacyEndpoints.tokenUri;
  static const String notificationUri = LegacyEndpoints.notificationUri;
  static const String seenNotificationUri = LegacyEndpoints.seenNotificationUri;
  static const String getCartDataUri = LegacyEndpoints.getCartDataUri;
  static const String addToCartUri = LegacyEndpoints.addToCartUri;
  static const String updateCartQuantityUri =
      LegacyEndpoints.updateCartQuantityUri;
  static const String removeFromCartUri = LegacyEndpoints.removeFromCartUri;
  static const String getShippingMethod = LegacyEndpoints.getShippingMethod;
  static const String chooseShippingMethod =
      LegacyEndpoints.chooseShippingMethod;
  static const String chosenShippingMethod =
      LegacyEndpoints.chosenShippingMethod;
  static const String sendOtpToPhone = LegacyEndpoints.sendOtpToPhone;
  static const String resendPhoneOtpUri = LegacyEndpoints.resendPhoneOtpUri;
  static const String verifyPhoneUri = LegacyEndpoints.verifyPhoneUri;
  static const String socialLoginUri = LegacyEndpoints.socialLoginUri;
  static const String sendOtpToEmail = LegacyEndpoints.sendOtpToEmail;
  static const String resendEmailOtpUri = LegacyEndpoints.resendEmailOtpUri;
  static const String verifyEmailUri = LegacyEndpoints.verifyEmailUri;
  static const String resetPasswordUri = LegacyEndpoints.resetPasswordUri;
  static const String verifyOtpUri = LegacyEndpoints.verifyOtpUri;
  static const String refundRequestUri = LegacyEndpoints.refundRequestUri;
  static const String refundRequestPreReqUri =
      LegacyEndpoints.refundRequestPreReqUri;
  static const String refundResultUri = LegacyEndpoints.refundResultUri;
  static const String cancelOrderUri = LegacyEndpoints.cancelOrderUri;
  static const String getSelectedShippingTypeUri =
      LegacyEndpoints.getSelectedShippingTypeUri;
  static const String dealOfTheDay = LegacyEndpoints.dealOfTheDay;
  static const String walletTransactionUri =
      LegacyEndpoints.walletTransactionUri;
  static const String loyaltyPointUri = LegacyEndpoints.loyaltyPointUri;
  static const String loyaltyPointConvert = LegacyEndpoints.loyaltyPointConvert;
  static const String deleteCustomerAccount =
      LegacyEndpoints.deleteCustomerAccount;
  static const String deliveryRestrictedCountryList =
      LegacyEndpoints.deliveryRestrictedCountryList;
  static const String deliveryRestrictedZipList =
      LegacyEndpoints.deliveryRestrictedZipList;
  static const String getOrderFromOrderId = LegacyEndpoints.getOrderFromOrderId;
  static const String offlinePayment = LegacyEndpoints.offlinePayment;
  static const String walletPayment = LegacyEndpoints.walletPayment;
  static const String couponListApi = LegacyEndpoints.couponListApi;
  static const String sellerWiseCouponListApi =
      LegacyEndpoints.sellerWiseCouponListApi;
  static const String sellerWiseBestSellingProduct =
      LegacyEndpoints.sellerWiseBestSellingProduct;
  static const String digitalPayment = LegacyEndpoints.digitalPayment;
  static const String offlinePaymentList = LegacyEndpoints.offlinePaymentList;
  static const String sellerWiseCategoryList =
      LegacyEndpoints.sellerWiseCategoryList;
  static const String sellerWiseBrandList = LegacyEndpoints.sellerWiseBrandList;
  static const String getDigitalAuthorList =
      LegacyEndpoints.getDigitalAuthorList;
  static const String getDigitalPublishingHouse =
      LegacyEndpoints.getDigitalPublishingHouse;
  static const String verifyProfileInfo = LegacyEndpoints.verifyProfileInfo;
  static const String firebaseAuthTokenStore =
      LegacyEndpoints.firebaseAuthTokenStore;
  static const String productRestockRequest =
      LegacyEndpoints.productRestockRequest;
  static const String productRestockList = LegacyEndpoints.productRestockList;
  static const String productRestockDelete =
      LegacyEndpoints.productRestockDelete;
  static const String clearanceAllProductUri =
      LegacyEndpoints.clearanceAllProductUri;
  static const String clearanceShopProductUri =
      LegacyEndpoints.clearanceShopProductUri;
  static const String clearanceShopSearchProductUri =
      LegacyEndpoints.clearanceShopSearchProductUri;
  static const String businessPagesUri = LegacyEndpoints.businessPagesUri;
  static const String getDeliveryManReview =
      LegacyEndpoints.getDeliveryManReview;
  static const String submitDeliveryManReview =
      LegacyEndpoints.submitDeliveryManReview;
  static const String mergeGuestCart = LegacyEndpoints.mergeGuestCart;
  static const String orderDetailsTrack = LegacyEndpoints.orderDetailsTrack;

  //address
  static const String updateAddressUri = LegacyEndpoints.updateAddressUri;
  static const String geocodeUri = LegacyEndpoints.geocodeUri;
  static const String searchLocationUri = LegacyEndpoints.searchLocationUri;
  static const String placeDetailsUri = LegacyEndpoints.placeDetailsUri;
  static const String distanceMatrixUri = LegacyEndpoints.distanceMatrixUri;
  static const String chatWithDeliveryMan = LegacyEndpoints.chatWithDeliveryMan;

  static const String getGuestIdUri = LegacyEndpoints.getGuestIdUri;
  static const String mostDemandedProduct = LegacyEndpoints.mostDemandedProduct;
  static const String shopAgainFromRecentStore =
      LegacyEndpoints.shopAgainFromRecentStore;
  static const String findWhatYouNeed = LegacyEndpoints.findWhatYouNeed;
  static const String orderTrack = LegacyEndpoints.orderTrack;
  static const String addFundToWallet = LegacyEndpoints.addFundToWallet;
  static const String reorder = LegacyEndpoints.reorder;
  static const String walletBonusList = LegacyEndpoints.walletBonusList;
  static const String moreStore = LegacyEndpoints.moreStore;
  static const String justForYou = LegacyEndpoints.justForYou;
  static const String mostSearching = LegacyEndpoints.mostSearching;
  static const String contactUsUri = LegacyEndpoints.contactUsUri;
  static const String attributeUri = LegacyEndpoints.attributeUri;
  static const String availableCoupon = LegacyEndpoints.availableCoupon;
  static const String downloadDigitalProduct =
      LegacyEndpoints.downloadDigitalProduct;
  static const String otpVResendForDigitalProduct =
      LegacyEndpoints.otpVResendForDigitalProduct;
  static const String otpVerificationForDigitalProduct =
      LegacyEndpoints.otpVerificationForDigitalProduct;
  static const String selectCartItemsUri = LegacyEndpoints.selectCartItemsUri;
  static const String generateInvoice = LegacyEndpoints.generateInvoice;

  static const String checkEmailUri = LegacyEndpoints.checkEmailUri;
  static const String checkPhoneUri = LegacyEndpoints.checkPhoneUri;
  static const String firebaseAuthVerify = LegacyEndpoints.firebaseAuthVerify;
  static const String registerWithOtp = LegacyEndpoints.registerWithOtp;
  static const String verifyTokenUri = LegacyEndpoints.verifyTokenUri;
  static const String existingAccountCheck =
      LegacyEndpoints.existingAccountCheck;
  static const String referralAmountUri = LegacyEndpoints.referralAmountUri;

  static const String duePaymentByCodUri = LegacyEndpoints.duePaymentByCodUri;
  static const String duePaymentByDigitalPayment =
      LegacyEndpoints.duePaymentByDigitalPayment;
  static const String duePaymentByWallet = LegacyEndpoints.duePaymentByWallet;
  static const String duePaymentByOfflinePayment =
      LegacyEndpoints.duePaymentByOfflinePayment;

  static const String getCompareList = LegacyEndpoints.getCompareList;
  static const String addToCompareList = LegacyEndpoints.addToCompareList;
  static const String removeAllFromCompareList =
      LegacyEndpoints.removeAllFromCompareList;
  static const String replaceFromCompareList =
      LegacyEndpoints.replaceFromCompareList;
  static const String setCurrentLanguage = LegacyEndpoints.setCurrentLanguage;
  static const String registerWithSocialMedia =
      LegacyEndpoints.registerWithSocialMedia;

  // sharePreference
  static const String analyticsClientId = 'analytics_client_id';
  static const String userLoginToken = 'user_login_token';
  static const String guestId = 'guestId';
  static const String user = 'user';
  static const String userEmail = 'user_email';
  static const String userPassword = 'user_password';
  static const String homeAddress = 'home_address';
  static const String searchProductName = 'search_product';
  static const String officeAddress = 'office_address';
  static const String config = 'config';
  static const String guestMode = 'guest_mode';
  static const String currency = 'currency';
  static const String langKey = 'lang';
  static const String intro = 'intro';
  static const String userLogData = 'user_log_data';
  static const pi = 3.14;
  static const defaultSpread = 0.0872665;
  static const double minFilter = 0;
  static const double maxFilter = 1000000;
  static const String appleLoginEmail = 'apple_login_email';
  static const String guestCartId = 'guest_cart_id';

  // order status
  static const String pending = 'pending';
  static const String confirmed = 'confirmed';
  static const String processing = 'processing';
  static const String processed = 'processed';
  static const String delivered = 'delivered';
  static const String failed = 'failed';
  static const String returned = 'returned';
  static const String cancelled = 'canceled';
  static const String outForDelivery = 'out_for_delivery';
  static const String maintenanceModeTopic = 'maintenance_mode_start_user_app';

  /// The publish beacon: a silent data ping the backend sends when a merchant publishes a theme,
  /// so an open app re-syncs in seconds instead of on its next resume. Subscribed at startup,
  /// before login, so guests hear it too.
  static const String themeUpdatesTopic = 'theme_updates_user_app';
  static const String themeVersionChangedType = 'theme_version_changed';
  static const String countryCode = 'country_code';
  static const String languageCode = 'language_code';
  static const String theme = 'theme';

  /// The shopper's theme choice as `system` | `light` | `dark` (BR-4). The
  /// legacy bool above is kept in step for the code that still reads it.
  static const String themeModePreference = 'theme_mode_preference';
  static const String topic = BuildDefines.pushTopic;
  static const String demoTopic = BuildDefines.pushTopic;
  static const String userAddress = 'user_address';

  static List<LanguageModel> languages = [
    LanguageModel(
        imageUrl: Images.ar,
        languageName: 'Arabic',
        countryCode: 'SA',
        languageCode: 'ar'),
    LanguageModel(
        imageUrl: Images.en,
        languageName: 'English',
        countryCode: 'US',
        languageCode: 'en'),
  ];

  static const reviewList = ['very_bad', 'bad', 'good', 'very_good', 'best'];

  static const double maxSizeOfASingleFile = 10;
  static const double maxLimitOfTotalFileSent = 5;
  static const double maxLimitOfFileSentINConversation = 25;
  static const int fileImageMaxLimit = 2;

  static const List<String> filterTypeList = ['all', 'debit', 'credit'];

  static const List<String> loyaltyEarnTypeList = [
    'order_place',
    'point_to_wallet',
    'refund_order'
  ];

  static const List<String> walletEarnTypeList = [
    'add_fund_by_admin',
    'loyalty_point',
    'order_place',
    'order_refund',
    'added_via_payment_method',
    'earned_by_referral',
    'due_payment_for_order',
    'return_order_amount_by_admin'
  ];

  static const List<String> videoExtensions = [
    'mp4',
    'mkv',
    'avi',
    'mov',
    'wmv',
    'flv',
    'webm',
    'mpeg',
    'mpg',
    'm4v',
    '3gp',
    'ogv'
  ];

  static const List<String> imageExtensions = [
    'png',
    'jpg',
    'jpeg',
    'gif',
    'webp'
  ];

  static const List<String> documentExtensions = [
    'doc',
    'docx',
    'txt',
    'csv',
    'xls',
    'xlsx',
    'rar',
    'tar',
    'targz',
    'zip',
    'pdf'
  ];
}
