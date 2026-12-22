/// The endpoint catalogue of the legacy backend of record (the 6Valley-style
/// API at `API_BASE_URL`; the template default is the unreachable `https://api.template.invalid`).
///
/// Paths are relative to the API host and are pinned by
/// `test/goldens/legacy_endpoints.txt` (the set of paths) and
/// `test/goldens/legacy_endpoint_names.txt` (every name -> its path), checked
/// by `test/legacy_endpoint_catalogue_test.dart`. A path that ends in `/`, `=`
/// or `?` is a prefix: the call site appends an id, a slug or a query value.
///
/// `AppConstants.*` forwards to these constants under the same names, so
/// existing call sites keep compiling; new code should use [LegacyEndpoints]
/// directly. Several names intentionally share one path (they name different
/// call-site meanings) and are kept apart.
///
/// Store Syria endpoints do **not** belong here: they enter the app only as a
/// separate adapter once `docs/integration/API-CONTRACT-MATRIX.md` marks them
/// `EXISTS_COMPATIBLE` at a recorded commit with a contract test
/// (`.claude/rules/backend-integration.md`).
library;

/// Functional area of an endpoint, for tooling (contract matrix, adapters).
enum EndpointGroup {
  auth,
  catalogue,
  cart,
  customer,
  orders,
  payments,
  platform,
}

/// One catalogue entry: the name used in `AppConstants`, the relative path and
/// its area.
class LegacyEndpoint {
  const LegacyEndpoint(this.name, this.path, this.group);

  final String name;
  final String path;
  final EndpointGroup group;

  /// Whether the call site must append a value (id, slug, query value).
  bool get takesSuffix =>
      path.endsWith('/') || path.endsWith('=') || path.endsWith('?');

  @override
  String toString() => '$name $path';
}

abstract final class LegacyEndpoints {
  // ---- Authentication and verification
  static const String registrationUri = '/api/v1/auth/register';
  static const String loginUri = '/api/v1/auth/login';
  static const String logOut = '/api/v1/auth/logout';
  static const String forgetPasswordUri = '/api/v1/auth/forgot-password';
  static const String sendOtpToPhone = '/api/v1/auth/check-phone';
  static const String resendPhoneOtpUri = '/api/v1/auth/resend-otp-check-phone';
  static const String verifyPhoneUri = '/api/v1/auth/verify-phone';
  static const String socialLoginUri = '/api/v1/auth/social-customer-login';
  static const String sendOtpToEmail = '/api/v1/auth/check-email';
  static const String resendEmailOtpUri = '/api/v1/auth/resend-otp-check-email';
  static const String verifyEmailUri = '/api/v1/auth/verify-email';
  static const String resetPasswordUri = '/api/v1/auth/reset-password';
  static const String verifyOtpUri = '/api/v1/auth/verify-otp';
  static const String verifyProfileInfo = '/api/v1/auth/verify-profile-info';
  static const String firebaseAuthTokenStore =
      '/api/v1/auth/firebase-auth-token-store';
  static const String checkEmailUri = '/api/v1/auth/check-email';
  static const String checkPhoneUri = '/api/v1/auth/check-phone?phone=';
  static const String firebaseAuthVerify = '/api/v1/auth/firebase-auth-verify';
  static const String registerWithOtp = '/api/v1/auth/registration-with-otp';
  static const String verifyTokenUri = '/api/v1/auth/verify-token';
  static const String existingAccountCheck =
      '/api/v1/auth/existing-account-check';
  static const String registerWithSocialMedia =
      '/api/v1/auth/registration-with-social-media';

  // ---- Catalogue and discovery (categories, brands, products, deals, shops, content pages)
  static const String categoriesUri = '/api/v1/categories';
  static const String categoryPageHeaderUri = '/api/v1/categories/page-header/';
  static const String brandUri = '/api/v1/brands?guest_id=1';
  static const String brandProductUri = '/api/v1/brands/products/';
  static const String categoryProductUri = '/api/v1/categories/products/';
  static const String latestProductUri =
      '/api/v1/products/latest?guest_id=1&limit=10&&offset=';
  static const String newArrivalProductUri =
      '/api/v1/products/new-arrival?guest_id=1&limit=10&&offset=';
  static const String topProductUri =
      '/api/v1/products/top-rated?guest_id=1&limit=10&&offset=';
  static const String bestSellingProductUri =
      '/api/v1/products/best-sellings?guest_id=1&limit=10&offset=';
  static const String discountedProductUri =
      '/api/v1/products/discounted-product?guest_id=1&limit=10&&offset=';
  static const String featuredProductUri =
      '/api/v1/products/featured?guest_id=1&limit=10&&offset=';
  static const String homeCategoryProductUri =
      '/api/v1/products/home-categories?guest_id=1';
  static const String productDetailsUri = '/api/v1/products/details/';
  static const String productReviewUri = '/api/v1/products/reviews/';
  static const String searchUri = '/api/v1/products/filter';
  static const String getSuggestionProductName =
      '/api/v1/products/suggestion-product?guest_id=1&name=';
  static const String getBannerList = '/api/v1/banners';
  static const String relatedProductUri = '/api/v1/products/related-products/';
  static const String sellerUri = '/api/v1/seller?slug=';
  static const String sellerProductUri = '/api/v1/seller/';
  static const String sellerList = '/api/v1/seller/list/';
  static const String submitReviewUri = '/api/v1/products/reviews/submit';
  static const String getOrderWiseReview = '/api/v1/products/review/';
  static const String updateOrderWiseReview = '/api/v1/products/review/update';
  static const String deleteOrderWiseReviewImage =
      '/api/v1/products/review/delete-image';
  static const String flashDealUri = '/api/v1/flash-deals';
  static const String featuredDealUri = '/api/v1/deals/featured';
  static const String flashDealProductUri = '/api/v1/flash-deals/products/';
  static const String counterUri = '/api/v1/products/counter/';
  static const String socialLinkUri = '/api/v1/products/social-share-link/';
  static const String dealOfTheDay = '/api/v1/dealsoftheday/deal-of-the-day';
  static const String sellerWiseBestSellingProduct = '/api/v1/seller/';
  static const String sellerWiseCategoryList = '/api/v1/categories?shop_slug=';
  static const String sellerWiseBrandList = '/api/v1/brands?shop_slug=';
  static const String getDigitalAuthorList =
      '/api/v1/products/digital-author-list?guest_id=1';
  static const String getDigitalPublishingHouse =
      '/api/v1/products/digital-publishing-house-list?guest_id=1';
  static const String clearanceAllProductUri =
      '/api/v1/products/clearance-sale';
  static const String clearanceShopProductUri = '/api/v1/seller/';
  static const String clearanceShopSearchProductUri = '/api/v1/seller/';
  static const String businessPagesUri = '/api/v1/business-pages?type=';
  static const String mostDemandedProduct =
      '/api/v1/products/most-demanded-product?guest_id=1';
  static const String shopAgainFromRecentStore =
      '/api/v1/products/shop-again-product';
  static const String findWhatYouNeed =
      '/api/v1/categories/find-what-you-need?guest_id=1';
  static const String moreStore = '/api/v1/seller/more';
  static const String justForYou = '/api/v1/products/just-for-you?guest_id=1';
  static const String mostSearching = '/api/v1/products/most-searching';
  static const String attributeUri = '/api/v1/attributes';

  // ---- Cart, shipping methods and coupons
  static const String shippingUri = '/api/v1/products/shipping-methods';
  static const String couponUri = '/api/v1/coupon/apply?code=';
  static const String getCartDataUri = '/api/v1/cart';
  static const String addToCartUri = '/api/v1/cart/add';
  static const String updateCartQuantityUri = '/api/v1/cart/update';
  static const String removeFromCartUri = '/api/v1/cart/remove';
  static const String getShippingMethod = '/api/v1/shipping-method/by-seller';
  static const String chooseShippingMethod =
      '/api/v1/shipping-method/choose-for-order';
  static const String chosenShippingMethod = '/api/v1/shipping-method/chosen';
  static const String getSelectedShippingTypeUri =
      '/api/v1/shipping-method/check-shipping-type';
  static const String couponListApi = '/api/v1/coupon/list?limit=100&offset=';
  static const String sellerWiseCouponListApi = '/api/v1/coupons/';
  static const String productRestockRequest =
      '/api/v1/cart/product-restock-request';
  static const String mergeGuestCart = '/api/v1/cart/get-merge-guest-cart';
  static const String availableCoupon = '/api/v1/coupon/applicable-list';
  static const String selectCartItemsUri = '/api/v1/cart/select-cart-items';
  static const String referralAmountUri =
      '/api/v1/cart/get-referral-discount-redeem';

  // ---- Customer account (profile, addresses, wish list, wallet, loyalty, chat, support, compare, restock)
  static const String addWishListUri =
      '/api/v1/customer/wish-list/add?product_id=';
  static const String removeWishListUri =
      '/api/v1/customer/wish-list/remove?product_id=';
  static const String updateProfileUri = '/api/v1/customer/update-profile';
  static const String customerUri = '/api/v1/customer/info';
  static const String addressListUri = '/api/v1/customer/address/list';
  static const String removeAddressUri = '/api/v1/customer/address';
  static const String addAddressUri = '/api/v1/customer/address/add';
  static const String getWishListUri = '/api/v1/customer/wish-list';
  static const String supportTicketUri =
      '/api/v1/customer/support-ticket/create';
  static const String getSupportTicketUri =
      '/api/v1/customer/support-ticket/get';
  static const String supportTicketConversationUri =
      '/api/v1/customer/support-ticket/conv/';
  static const String supportTicketReplyUri =
      '/api/v1/customer/support-ticket/reply/';
  static const String closeSupportTicketUri =
      '/api/v1/customer/support-ticket/close/';
  static const String messageUri = '/api/v1/customer/chat/get-messages/';
  static const String chatInfoUri = '/api/v1/customer/chat/list/';
  static const String searchChat = '/api/v1/customer/chat/search/';
  static const String sendMessageUri = '/api/v1/customer/chat/send-message/';
  static const String seenMessageUri = '/api/v1/customer/chat/seen-message/';
  static const String tokenUri = '/api/v1/customer/cm-firebase-token';
  static const String walletTransactionUri = '/api/v1/customer/wallet/list';
  static const String loyaltyPointUri = '/api/v1/customer/loyalty/list';
  static const String loyaltyPointConvert =
      '/api/v1/customer/loyalty/loyalty-exchange-currency';
  static const String deleteCustomerAccount = '/api/v1/customer/account-delete';
  static const String deliveryRestrictedCountryList =
      '/api/v1/customer/get-restricted-country-list';
  static const String deliveryRestrictedZipList =
      '/api/v1/customer/get-restricted-zip-list';
  static const String productRestockList =
      '/api/v1/customer/restock-requests/list?';
  static const String productRestockDelete =
      '/api/v1/customer/restock-requests/delete';
  static const String updateAddressUri = '/api/v1/customer/address/update';
  static const String walletBonusList = '/api/v1/customer/wallet/bonus-list';
  static const String getCompareList = '/api/v1/customer/compare/list';
  static const String addToCompareList =
      '/api/v1/customer/compare/product-store';
  static const String removeAllFromCompareList =
      '/api/v1/customer/compare/clear-all';
  static const String replaceFromCompareList =
      '/api/v1/customer/compare/product-replace';
  static const String setCurrentLanguage = '/api/v1/customer/language-change';

  // ---- Orders, tracking, refunds and reviews of an order
  static const String orderUri = '/api/v1/customer/order/list?limit=10&offset=';
  static const String orderDetailsUri =
      '/api/v1/customer/order/details?order_id=';
  static const String orderPlaceUri = '/api/v1/customer/order/place';
  static const String trackingUri = '/api/v1/order/track?order_id=';
  static const String refundRequestUri = '/api/v1/customer/order/refund-store';
  static const String refundRequestPreReqUri = '/api/v1/customer/order/refund';
  static const String refundResultUri = '/api/v1/customer/order/refund-details';
  static const String cancelOrderUri = '/api/v1/order/cancel-order';
  static const String getOrderFromOrderId =
      '/api/v1/customer/order/get-order-by-id?order_id=';
  static const String getDeliveryManReview =
      '/api/v1/customer/order/deliveryman-review?order_id=';
  static const String submitDeliveryManReview =
      '/api/v1/customer/order/deliveryman-review/update?order_id=';
  static const String orderDetailsTrack =
      '/api/v1/order/track-order-details?order_id=';
  static const String orderTrack = '/api/v1/order/track-order';
  static const String reorder = '/api/v1/customer/order/again';
  static const String downloadDigitalProduct =
      '/api/v1/customer/order/digital-product-download/';
  static const String otpVResendForDigitalProduct =
      '/api/v1/customer/order/digital-product-download-otp-resend';
  static const String otpVerificationForDigitalProduct =
      '/api/v1/customer/order/digital-product-download-otp-verify';
  static const String generateInvoice =
      '/api/v1/customer/order/generate-invoice?order_id=';

  // ---- Payments and wallet top-up
  static const String offlinePayment =
      '/api/v1/customer/order/place-by-offline-payment';
  static const String walletPayment = '/api/v1/customer/order/place-by-wallet';
  static const String digitalPayment = '/api/v1/digital-payment';
  static const String offlinePaymentList =
      '/api/v1/customer/order/offline-payment-method-list';
  static const String addFundToWallet = '/api/v1/add-to-fund';
  static const String duePaymentByCodUri =
      '/api/v1/edit-order/due-payment-by-cod';
  static const String duePaymentByDigitalPayment =
      '/api/v1/edit-order/due-payment-by-digital-payment';
  static const String duePaymentByWallet =
      '/api/v1/edit-order/due-payment-by-wallet';
  static const String duePaymentByOfflinePayment =
      '/api/v1/edit-order/due-payment-by-offline-payment';

  // ---- Platform (config, theme, health, analytics, deep links, maps, notifications, guest id, contact)
  /// The server-driven home page. `themeVersionUri` is the cheap "has anything changed" check
  /// asked on every cold start and resume; `themeHomeUri` is the page itself, fetched only when
  /// the revision moved. `themeSectionsUri` is the older unversioned endpoint, kept for reference.
  static const String themeHomeUri = '/api/v1/theme/home';
  static const String themeVersionUri = '/api/v1/theme/version';
  static const String themeSectionsUri = '/api/v1/theme/sections';

  /// Self-reported app health: sessions/crashes counters only — no ids, no stack traces. The
  /// server's Monitoring panel cannot see a crash (a crash produces no request), so the app says
  /// "I ran" once per launch and owns up to any crash the previous run recorded.
  static const String appHealthUri = '/api/v1/app-health';

  /// Deep links resolved server-side: campaign short links (/go/x) become native targets and the
  /// click is counted against its campaign — the app's side of the Analytics attribution.
  static const String deepLinkResolveUri = '/api/v1/deep-link/resolve';

  /// What only the app can see. The web reports the same events from its own beacon; in the app a
  /// banner tap is not a navigation the server could ever observe.
  static const String analyticsEventsUri = '/api/v1/analytics/events';
  static const String configUri = '/api/v1/config';

  /// How long (milliseconds) the app may keep catalogue responses; answered as a
  /// bare number. Asked once per session by `ApiResponseCache`.
  static const String cacheDurationUri = '/api/v1/cash';
  static const String notificationUri = '/api/v1/notifications';
  static const String seenNotificationUri = '/api/v1/notifications/seen';
  static const String geocodeUri = '/api/v1/mapapi/geocode-api';
  static const String searchLocationUri =
      '/api/v1/mapapi/place-api-autocomplete';
  static const String placeDetailsUri = '/api/v1/mapapi/place-api-details';
  static const String distanceMatrixUri = '/api/v1/mapapi/distance-api';
  static const String chatWithDeliveryMan = '/api/v1/mapapi/distance-api';
  static const String getGuestIdUri = '/api/v1/get-guest-id';
  static const String contactUsUri = '/api/v1/contact-us';

  /// Every endpoint, in declaration order.
  static const List<LegacyEndpoint> all = <LegacyEndpoint>[
    LegacyEndpoint('registrationUri', registrationUri, EndpointGroup.auth),
    LegacyEndpoint('loginUri', loginUri, EndpointGroup.auth),
    LegacyEndpoint('logOut', logOut, EndpointGroup.auth),
    LegacyEndpoint('forgetPasswordUri', forgetPasswordUri, EndpointGroup.auth),
    LegacyEndpoint('sendOtpToPhone', sendOtpToPhone, EndpointGroup.auth),
    LegacyEndpoint('resendPhoneOtpUri', resendPhoneOtpUri, EndpointGroup.auth),
    LegacyEndpoint('verifyPhoneUri', verifyPhoneUri, EndpointGroup.auth),
    LegacyEndpoint('socialLoginUri', socialLoginUri, EndpointGroup.auth),
    LegacyEndpoint('sendOtpToEmail', sendOtpToEmail, EndpointGroup.auth),
    LegacyEndpoint('resendEmailOtpUri', resendEmailOtpUri, EndpointGroup.auth),
    LegacyEndpoint('verifyEmailUri', verifyEmailUri, EndpointGroup.auth),
    LegacyEndpoint('resetPasswordUri', resetPasswordUri, EndpointGroup.auth),
    LegacyEndpoint('verifyOtpUri', verifyOtpUri, EndpointGroup.auth),
    LegacyEndpoint('verifyProfileInfo', verifyProfileInfo, EndpointGroup.auth),
    LegacyEndpoint(
        'firebaseAuthTokenStore', firebaseAuthTokenStore, EndpointGroup.auth),
    LegacyEndpoint('checkEmailUri', checkEmailUri, EndpointGroup.auth),
    LegacyEndpoint('checkPhoneUri', checkPhoneUri, EndpointGroup.auth),
    LegacyEndpoint(
        'firebaseAuthVerify', firebaseAuthVerify, EndpointGroup.auth),
    LegacyEndpoint('registerWithOtp', registerWithOtp, EndpointGroup.auth),
    LegacyEndpoint('verifyTokenUri', verifyTokenUri, EndpointGroup.auth),
    LegacyEndpoint(
        'existingAccountCheck', existingAccountCheck, EndpointGroup.auth),
    LegacyEndpoint(
        'registerWithSocialMedia', registerWithSocialMedia, EndpointGroup.auth),
    LegacyEndpoint('categoriesUri', categoriesUri, EndpointGroup.catalogue),
    LegacyEndpoint('categoryPageHeaderUri', categoryPageHeaderUri,
        EndpointGroup.catalogue),
    LegacyEndpoint('brandUri', brandUri, EndpointGroup.catalogue),
    LegacyEndpoint('brandProductUri', brandProductUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'categoryProductUri', categoryProductUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'latestProductUri', latestProductUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'newArrivalProductUri', newArrivalProductUri, EndpointGroup.catalogue),
    LegacyEndpoint('topProductUri', topProductUri, EndpointGroup.catalogue),
    LegacyEndpoint('bestSellingProductUri', bestSellingProductUri,
        EndpointGroup.catalogue),
    LegacyEndpoint(
        'discountedProductUri', discountedProductUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'featuredProductUri', featuredProductUri, EndpointGroup.catalogue),
    LegacyEndpoint('homeCategoryProductUri', homeCategoryProductUri,
        EndpointGroup.catalogue),
    LegacyEndpoint(
        'productDetailsUri', productDetailsUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'productReviewUri', productReviewUri, EndpointGroup.catalogue),
    LegacyEndpoint('searchUri', searchUri, EndpointGroup.catalogue),
    LegacyEndpoint('getSuggestionProductName', getSuggestionProductName,
        EndpointGroup.catalogue),
    LegacyEndpoint('getBannerList', getBannerList, EndpointGroup.catalogue),
    LegacyEndpoint(
        'relatedProductUri', relatedProductUri, EndpointGroup.catalogue),
    LegacyEndpoint('sellerUri', sellerUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'sellerProductUri', sellerProductUri, EndpointGroup.catalogue),
    LegacyEndpoint('sellerList', sellerList, EndpointGroup.catalogue),
    LegacyEndpoint('submitReviewUri', submitReviewUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'getOrderWiseReview', getOrderWiseReview, EndpointGroup.catalogue),
    LegacyEndpoint('updateOrderWiseReview', updateOrderWiseReview,
        EndpointGroup.catalogue),
    LegacyEndpoint('deleteOrderWiseReviewImage', deleteOrderWiseReviewImage,
        EndpointGroup.catalogue),
    LegacyEndpoint('flashDealUri', flashDealUri, EndpointGroup.catalogue),
    LegacyEndpoint('featuredDealUri', featuredDealUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'flashDealProductUri', flashDealProductUri, EndpointGroup.catalogue),
    LegacyEndpoint('counterUri', counterUri, EndpointGroup.catalogue),
    LegacyEndpoint('socialLinkUri', socialLinkUri, EndpointGroup.catalogue),
    LegacyEndpoint('dealOfTheDay', dealOfTheDay, EndpointGroup.catalogue),
    LegacyEndpoint('sellerWiseBestSellingProduct', sellerWiseBestSellingProduct,
        EndpointGroup.catalogue),
    LegacyEndpoint('sellerWiseCategoryList', sellerWiseCategoryList,
        EndpointGroup.catalogue),
    LegacyEndpoint(
        'sellerWiseBrandList', sellerWiseBrandList, EndpointGroup.catalogue),
    LegacyEndpoint(
        'getDigitalAuthorList', getDigitalAuthorList, EndpointGroup.catalogue),
    LegacyEndpoint('getDigitalPublishingHouse', getDigitalPublishingHouse,
        EndpointGroup.catalogue),
    LegacyEndpoint('clearanceAllProductUri', clearanceAllProductUri,
        EndpointGroup.catalogue),
    LegacyEndpoint('clearanceShopProductUri', clearanceShopProductUri,
        EndpointGroup.catalogue),
    LegacyEndpoint('clearanceShopSearchProductUri',
        clearanceShopSearchProductUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'businessPagesUri', businessPagesUri, EndpointGroup.catalogue),
    LegacyEndpoint(
        'mostDemandedProduct', mostDemandedProduct, EndpointGroup.catalogue),
    LegacyEndpoint('shopAgainFromRecentStore', shopAgainFromRecentStore,
        EndpointGroup.catalogue),
    LegacyEndpoint('findWhatYouNeed', findWhatYouNeed, EndpointGroup.catalogue),
    LegacyEndpoint('moreStore', moreStore, EndpointGroup.catalogue),
    LegacyEndpoint('justForYou', justForYou, EndpointGroup.catalogue),
    LegacyEndpoint('mostSearching', mostSearching, EndpointGroup.catalogue),
    LegacyEndpoint('attributeUri', attributeUri, EndpointGroup.catalogue),
    LegacyEndpoint('shippingUri', shippingUri, EndpointGroup.cart),
    LegacyEndpoint('couponUri', couponUri, EndpointGroup.cart),
    LegacyEndpoint('getCartDataUri', getCartDataUri, EndpointGroup.cart),
    LegacyEndpoint('addToCartUri', addToCartUri, EndpointGroup.cart),
    LegacyEndpoint(
        'updateCartQuantityUri', updateCartQuantityUri, EndpointGroup.cart),
    LegacyEndpoint('removeFromCartUri', removeFromCartUri, EndpointGroup.cart),
    LegacyEndpoint('getShippingMethod', getShippingMethod, EndpointGroup.cart),
    LegacyEndpoint(
        'chooseShippingMethod', chooseShippingMethod, EndpointGroup.cart),
    LegacyEndpoint(
        'chosenShippingMethod', chosenShippingMethod, EndpointGroup.cart),
    LegacyEndpoint('getSelectedShippingTypeUri', getSelectedShippingTypeUri,
        EndpointGroup.cart),
    LegacyEndpoint('couponListApi', couponListApi, EndpointGroup.cart),
    LegacyEndpoint(
        'sellerWiseCouponListApi', sellerWiseCouponListApi, EndpointGroup.cart),
    LegacyEndpoint(
        'productRestockRequest', productRestockRequest, EndpointGroup.cart),
    LegacyEndpoint('mergeGuestCart', mergeGuestCart, EndpointGroup.cart),
    LegacyEndpoint('availableCoupon', availableCoupon, EndpointGroup.cart),
    LegacyEndpoint(
        'selectCartItemsUri', selectCartItemsUri, EndpointGroup.cart),
    LegacyEndpoint('referralAmountUri', referralAmountUri, EndpointGroup.cart),
    LegacyEndpoint('addWishListUri', addWishListUri, EndpointGroup.customer),
    LegacyEndpoint(
        'removeWishListUri', removeWishListUri, EndpointGroup.customer),
    LegacyEndpoint(
        'updateProfileUri', updateProfileUri, EndpointGroup.customer),
    LegacyEndpoint('customerUri', customerUri, EndpointGroup.customer),
    LegacyEndpoint('addressListUri', addressListUri, EndpointGroup.customer),
    LegacyEndpoint(
        'removeAddressUri', removeAddressUri, EndpointGroup.customer),
    LegacyEndpoint('addAddressUri', addAddressUri, EndpointGroup.customer),
    LegacyEndpoint('getWishListUri', getWishListUri, EndpointGroup.customer),
    LegacyEndpoint(
        'supportTicketUri', supportTicketUri, EndpointGroup.customer),
    LegacyEndpoint(
        'getSupportTicketUri', getSupportTicketUri, EndpointGroup.customer),
    LegacyEndpoint('supportTicketConversationUri', supportTicketConversationUri,
        EndpointGroup.customer),
    LegacyEndpoint(
        'supportTicketReplyUri', supportTicketReplyUri, EndpointGroup.customer),
    LegacyEndpoint(
        'closeSupportTicketUri', closeSupportTicketUri, EndpointGroup.customer),
    LegacyEndpoint('messageUri', messageUri, EndpointGroup.customer),
    LegacyEndpoint('chatInfoUri', chatInfoUri, EndpointGroup.customer),
    LegacyEndpoint('searchChat', searchChat, EndpointGroup.customer),
    LegacyEndpoint('sendMessageUri', sendMessageUri, EndpointGroup.customer),
    LegacyEndpoint('seenMessageUri', seenMessageUri, EndpointGroup.customer),
    LegacyEndpoint('tokenUri', tokenUri, EndpointGroup.customer),
    LegacyEndpoint(
        'walletTransactionUri', walletTransactionUri, EndpointGroup.customer),
    LegacyEndpoint('loyaltyPointUri', loyaltyPointUri, EndpointGroup.customer),
    LegacyEndpoint(
        'loyaltyPointConvert', loyaltyPointConvert, EndpointGroup.customer),
    LegacyEndpoint(
        'deleteCustomerAccount', deleteCustomerAccount, EndpointGroup.customer),
    LegacyEndpoint('deliveryRestrictedCountryList',
        deliveryRestrictedCountryList, EndpointGroup.customer),
    LegacyEndpoint('deliveryRestrictedZipList', deliveryRestrictedZipList,
        EndpointGroup.customer),
    LegacyEndpoint(
        'productRestockList', productRestockList, EndpointGroup.customer),
    LegacyEndpoint(
        'productRestockDelete', productRestockDelete, EndpointGroup.customer),
    LegacyEndpoint(
        'updateAddressUri', updateAddressUri, EndpointGroup.customer),
    LegacyEndpoint('walletBonusList', walletBonusList, EndpointGroup.customer),
    LegacyEndpoint('getCompareList', getCompareList, EndpointGroup.customer),
    LegacyEndpoint(
        'addToCompareList', addToCompareList, EndpointGroup.customer),
    LegacyEndpoint('removeAllFromCompareList', removeAllFromCompareList,
        EndpointGroup.customer),
    LegacyEndpoint('replaceFromCompareList', replaceFromCompareList,
        EndpointGroup.customer),
    LegacyEndpoint(
        'setCurrentLanguage', setCurrentLanguage, EndpointGroup.customer),
    LegacyEndpoint('orderUri', orderUri, EndpointGroup.orders),
    LegacyEndpoint('orderDetailsUri', orderDetailsUri, EndpointGroup.orders),
    LegacyEndpoint('orderPlaceUri', orderPlaceUri, EndpointGroup.orders),
    LegacyEndpoint('trackingUri', trackingUri, EndpointGroup.orders),
    LegacyEndpoint('refundRequestUri', refundRequestUri, EndpointGroup.orders),
    LegacyEndpoint(
        'refundRequestPreReqUri', refundRequestPreReqUri, EndpointGroup.orders),
    LegacyEndpoint('refundResultUri', refundResultUri, EndpointGroup.orders),
    LegacyEndpoint('cancelOrderUri', cancelOrderUri, EndpointGroup.orders),
    LegacyEndpoint(
        'getOrderFromOrderId', getOrderFromOrderId, EndpointGroup.orders),
    LegacyEndpoint(
        'getDeliveryManReview', getDeliveryManReview, EndpointGroup.orders),
    LegacyEndpoint('submitDeliveryManReview', submitDeliveryManReview,
        EndpointGroup.orders),
    LegacyEndpoint(
        'orderDetailsTrack', orderDetailsTrack, EndpointGroup.orders),
    LegacyEndpoint('orderTrack', orderTrack, EndpointGroup.orders),
    LegacyEndpoint('reorder', reorder, EndpointGroup.orders),
    LegacyEndpoint(
        'downloadDigitalProduct', downloadDigitalProduct, EndpointGroup.orders),
    LegacyEndpoint('otpVResendForDigitalProduct', otpVResendForDigitalProduct,
        EndpointGroup.orders),
    LegacyEndpoint('otpVerificationForDigitalProduct',
        otpVerificationForDigitalProduct, EndpointGroup.orders),
    LegacyEndpoint('generateInvoice', generateInvoice, EndpointGroup.orders),
    LegacyEndpoint('offlinePayment', offlinePayment, EndpointGroup.payments),
    LegacyEndpoint('walletPayment', walletPayment, EndpointGroup.payments),
    LegacyEndpoint('digitalPayment', digitalPayment, EndpointGroup.payments),
    LegacyEndpoint(
        'offlinePaymentList', offlinePaymentList, EndpointGroup.payments),
    LegacyEndpoint('addFundToWallet', addFundToWallet, EndpointGroup.payments),
    LegacyEndpoint(
        'duePaymentByCodUri', duePaymentByCodUri, EndpointGroup.payments),
    LegacyEndpoint('duePaymentByDigitalPayment', duePaymentByDigitalPayment,
        EndpointGroup.payments),
    LegacyEndpoint(
        'duePaymentByWallet', duePaymentByWallet, EndpointGroup.payments),
    LegacyEndpoint('duePaymentByOfflinePayment', duePaymentByOfflinePayment,
        EndpointGroup.payments),
    LegacyEndpoint('themeHomeUri', themeHomeUri, EndpointGroup.platform),
    LegacyEndpoint('themeVersionUri', themeVersionUri, EndpointGroup.platform),
    LegacyEndpoint(
        'themeSectionsUri', themeSectionsUri, EndpointGroup.platform),
    LegacyEndpoint('appHealthUri', appHealthUri, EndpointGroup.platform),
    LegacyEndpoint(
        'deepLinkResolveUri', deepLinkResolveUri, EndpointGroup.platform),
    LegacyEndpoint(
        'analyticsEventsUri', analyticsEventsUri, EndpointGroup.platform),
    LegacyEndpoint('configUri', configUri, EndpointGroup.platform),
    LegacyEndpoint(
        'cacheDurationUri', cacheDurationUri, EndpointGroup.platform),
    LegacyEndpoint('notificationUri', notificationUri, EndpointGroup.platform),
    LegacyEndpoint(
        'seenNotificationUri', seenNotificationUri, EndpointGroup.platform),
    LegacyEndpoint('geocodeUri', geocodeUri, EndpointGroup.platform),
    LegacyEndpoint(
        'searchLocationUri', searchLocationUri, EndpointGroup.platform),
    LegacyEndpoint('placeDetailsUri', placeDetailsUri, EndpointGroup.platform),
    LegacyEndpoint(
        'distanceMatrixUri', distanceMatrixUri, EndpointGroup.platform),
    LegacyEndpoint(
        'chatWithDeliveryMan', chatWithDeliveryMan, EndpointGroup.platform),
    LegacyEndpoint('getGuestIdUri', getGuestIdUri, EndpointGroup.platform),
    LegacyEndpoint('contactUsUri', contactUsUri, EndpointGroup.platform),
  ];
}
