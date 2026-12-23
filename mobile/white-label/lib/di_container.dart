import 'package:syriapharmacy/core/firebase/push_gateway.dart';
import 'package:syriapharmacy/core/firebase/session_topics.dart';
import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:dio/dio.dart';
import 'package:flutter/services.dart' show rootBundle;
import 'package:syriapharmacy/core/config/white_label.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo.dart';
import 'package:syriapharmacy/data/reposotories/data_sync_repo_interface.dart';
import 'package:syriapharmacy/data/services/data_sync_service.dart';
import 'package:syriapharmacy/data/services/deep_link_resolver.dart';
import 'package:syriapharmacy/data/services/data_sync_service_interface.dart';
import 'package:syriapharmacy/features/address/domain/repositories/address_repository_interface.dart';
import 'package:syriapharmacy/features/address/domain/services/address_service.dart';
import 'package:syriapharmacy/features/address/domain/services/address_service_interface.dart';
import 'package:syriapharmacy/features/auth/controllers/facebook_login_controller.dart';
import 'package:syriapharmacy/features/auth/controllers/google_login_controller.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_address_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_auth_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_cart_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_catalogue_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_checkout_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_commerce_api.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_v1_client.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_coupon_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_loyalty_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_details_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_order_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_product_details_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_profile_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_review_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_search_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_shipping_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_splash_repository.dart';
import 'package:syriapharmacy/core/store_syria_v1/store_syria_wishlist_repository.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository_interface.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/helper/db_helper.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/features/banner/controllers/banner_controller.dart';
import 'package:syriapharmacy/features/banner/domain/repositories/banner_repository.dart';
import 'package:syriapharmacy/features/banner/domain/repositories/banner_repository_interface.dart';
import 'package:syriapharmacy/features/banner/domain/services/banner_service.dart';
import 'package:syriapharmacy/features/banner/domain/services/banner_service_interface.dart';
import 'package:syriapharmacy/features/brand/domain/repositories/brand_repo_interface.dart';
import 'package:syriapharmacy/features/brand/domain/repositories/brand_repository.dart';
import 'package:syriapharmacy/features/brand/domain/services/brand_service.dart';
import 'package:syriapharmacy/features/brand/domain/services/brand_service_interface.dart';
import 'package:syriapharmacy/features/cart/domain/repositories/cart_repository.dart';
import 'package:syriapharmacy/features/cart/domain/repositories/cart_repository_interface.dart';
import 'package:syriapharmacy/features/cart/domain/services/cart_service.dart';
import 'package:syriapharmacy/features/cart/domain/services/cart_service_interface.dart';
import 'package:syriapharmacy/features/category/domain/repositories/category_repo.dart';
import 'package:syriapharmacy/features/category/domain/repositories/category_repo_interface.dart';
import 'package:syriapharmacy/features/category/domain/services/category_service.dart';
import 'package:syriapharmacy/features/category/domain/services/category_service_interface.dart';
import 'package:syriapharmacy/features/chat/domain/repositories/chat_repository.dart';
import 'package:syriapharmacy/features/chat/domain/repositories/chat_repository_interface.dart';
import 'package:syriapharmacy/features/chat/domain/services/chat_service.dart';
import 'package:syriapharmacy/features/chat/domain/services/chat_service_interface.dart';
import 'package:syriapharmacy/features/checkout/controllers/checkout_controller.dart';
import 'package:syriapharmacy/features/checkout/domain/repositories/checkout_repository.dart';
import 'package:syriapharmacy/features/checkout/domain/repositories/checkout_repository_interface.dart';
import 'package:syriapharmacy/features/checkout/domain/services/checkout_service.dart';
import 'package:syriapharmacy/features/checkout/domain/services/checkout_service_interface.dart';
import 'package:syriapharmacy/features/compare/controllers/compare_controller.dart';
import 'package:syriapharmacy/features/compare/domain/repositories/compare_repository.dart';
import 'package:syriapharmacy/features/compare/domain/repositories/compare_repository_interface.dart';
import 'package:syriapharmacy/features/compare/domain/services/compare_service.dart';
import 'package:syriapharmacy/features/compare/domain/services/compare_service_interface.dart';
import 'package:syriapharmacy/features/contact_us/controllers/contact_us_controller.dart';
import 'package:syriapharmacy/features/contact_us/domain/repository/contact_us_repository.dart';
import 'package:syriapharmacy/features/contact_us/domain/repository/contact_us_repository_interface.dart';
import 'package:syriapharmacy/features/contact_us/domain/services/contact_us_service.dart';
import 'package:syriapharmacy/features/contact_us/domain/services/contact_us_service_interface.dart';
import 'package:syriapharmacy/features/coupon/domain/repositories/coupon_repository.dart';
import 'package:syriapharmacy/features/coupon/domain/repositories/coupon_repository_interface.dart';
import 'package:syriapharmacy/features/coupon/domain/services/coupon_service.dart';
import 'package:syriapharmacy/features/coupon/domain/services/coupon_service_interface.dart';
import 'package:syriapharmacy/features/address/domain/repositories/address_repository.dart';
import 'package:syriapharmacy/features/deal/controllers/featured_deal_controller.dart';
import 'package:syriapharmacy/features/deal/controllers/flash_deal_controller.dart';
import 'package:syriapharmacy/features/deal/domain/repositories/featured_deal_repository.dart';
import 'package:syriapharmacy/features/deal/domain/repositories/featured_deal_repository_interface.dart';
import 'package:syriapharmacy/features/deal/domain/repositories/flash_deal_repository.dart';
import 'package:syriapharmacy/features/deal/domain/repositories/flash_deal_repository_interface.dart';
import 'package:syriapharmacy/features/deal/domain/services/featured_deal_service.dart';
import 'package:syriapharmacy/features/deal/domain/services/featured_deal_service_interface.dart';
import 'package:syriapharmacy/features/deal/domain/services/flash_deal_service.dart';
import 'package:syriapharmacy/features/deal/domain/services/flash_deal_service_interface.dart';
import 'package:syriapharmacy/features/location/controllers/location_controller.dart';
import 'package:syriapharmacy/features/location/domain/repositories/location_repository.dart';
import 'package:syriapharmacy/features/location/domain/repositories/location_repository_interface.dart';
import 'package:syriapharmacy/features/location/domain/services/location_service.dart';
import 'package:syriapharmacy/features/location/domain/services/location_service_interface.dart';
import 'package:syriapharmacy/features/loyaltyPoint/controllers/loyalty_point_controller.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/repositories/loyalty_point_repository_interface.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/services/loyalty_poin_service.dart';
import 'package:syriapharmacy/features/loyaltyPoint/domain/services/loyalty_point_service_interface.dart';
import 'package:syriapharmacy/features/notification/controllers/notification_controller.dart';
import 'package:syriapharmacy/features/notification/domain/repositories/notification_repository.dart';
import 'package:syriapharmacy/features/notification/domain/repositories/notification_repository_interface.dart';
import 'package:syriapharmacy/features/notification/domain/services/notification_service.dart';
import 'package:syriapharmacy/features/notification/domain/services/notification_service_interface.dart';
import 'package:syriapharmacy/features/onboarding/controllers/onboarding_controller.dart';
import 'package:syriapharmacy/features/onboarding/domain/repositories/onboarding_repository.dart';
import 'package:syriapharmacy/features/onboarding/domain/repositories/onboarding_repository_interface.dart';
import 'package:syriapharmacy/features/onboarding/domain/services/onboarding_service.dart';
import 'package:syriapharmacy/features/onboarding/domain/services/onboarding_service_interface.dart';
import 'package:syriapharmacy/features/order/controllers/order_controller.dart';
import 'package:syriapharmacy/features/order/domain/repositories/order_repository.dart';
import 'package:syriapharmacy/features/order/domain/repositories/order_repository_interface.dart';
import 'package:syriapharmacy/features/order/domain/services/order_service.dart';
import 'package:syriapharmacy/features/order/domain/services/order_service_interface.dart';
import 'package:syriapharmacy/features/order_details/controllers/order_details_controller.dart';
import 'package:syriapharmacy/features/order_details/domain/repositories/order_details_repository.dart';
import 'package:syriapharmacy/features/order_details/domain/repositories/order_details_repository_interface.dart';
import 'package:syriapharmacy/features/order_details/domain/services/order_details_service.dart';
import 'package:syriapharmacy/features/order_details/domain/services/order_details_service_interface.dart';
import 'package:syriapharmacy/features/product/controllers/product_controller.dart';
import 'package:syriapharmacy/features/product/controllers/seller_product_controller.dart';
import 'package:syriapharmacy/features/product/domain/repositories/product_repository.dart';
import 'package:syriapharmacy/features/product/domain/repositories/product_repository_interface.dart';
import 'package:syriapharmacy/features/product/domain/repositories/seller_product_repository.dart';
import 'package:syriapharmacy/features/product/domain/repositories/seller_product_repository_interface.dart';
import 'package:syriapharmacy/features/product/domain/services/product_service.dart';
import 'package:syriapharmacy/features/product/domain/services/product_service_interface.dart';
import 'package:syriapharmacy/features/product/domain/services/seller_product_service.dart';
import 'package:syriapharmacy/features/product/domain/services/seller_product_service_interface.dart';
import 'package:syriapharmacy/features/product_details/controllers/product_details_controller.dart';
import 'package:syriapharmacy/features/product_details/domain/repositories/product_details_repository.dart';
import 'package:syriapharmacy/features/product_details/domain/repositories/product_details_repository_interface.dart';
import 'package:syriapharmacy/features/product_details/domain/services/product_details_service.dart';
import 'package:syriapharmacy/features/product_details/domain/services/product_details_service_interface.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/profile/domain/repositories/profile_repository.dart';
import 'package:syriapharmacy/features/profile/domain/repositories/profile_repository_interface.dart';
import 'package:syriapharmacy/features/profile/domain/services/profile_service.dart';
import 'package:syriapharmacy/features/profile/domain/services/profile_service_interface.dart';
import 'package:syriapharmacy/features/refund/controllers/refund_controller.dart';
import 'package:syriapharmacy/features/refund/domain/repositories/refund_repository.dart';
import 'package:syriapharmacy/features/refund/domain/repositories/refund_repository_interface.dart';
import 'package:syriapharmacy/features/refund/domain/services/refund_service.dart';
import 'package:syriapharmacy/features/refund/domain/services/refund_service_interface.dart';
import 'package:syriapharmacy/features/reorder/controllers/re_order_controller.dart';
import 'package:syriapharmacy/features/reorder/domain/repositories/re_order_repository.dart';
import 'package:syriapharmacy/features/reorder/domain/repositories/re_order_repository_interface.dart';
import 'package:syriapharmacy/features/reorder/domain/services/re_order_service.dart';
import 'package:syriapharmacy/features/reorder/domain/services/re_order_service_interface.dart';
import 'package:syriapharmacy/features/restock/controllers/restock_controller.dart';
import 'package:syriapharmacy/features/restock/domain/repositories/restock_repository.dart';
import 'package:syriapharmacy/features/restock/domain/repositories/restock_repository_interface.dart';
import 'package:syriapharmacy/features/restock/domain/services/restock_service.dart';
import 'package:syriapharmacy/features/restock/domain/services/restock_service_interface.dart';
import 'package:syriapharmacy/features/review/controllers/review_controller.dart';
import 'package:syriapharmacy/features/review/domain/repositories/review_repository.dart';
import 'package:syriapharmacy/features/review/domain/repositories/review_repository_interface.dart';
import 'package:syriapharmacy/features/review/domain/services/review_service.dart';
import 'package:syriapharmacy/features/review/domain/services/review_service_interface.dart';
import 'package:syriapharmacy/features/search_product/domain/repositories/search_product_repository_interface.dart';
import 'package:syriapharmacy/features/search_product/domain/services/search_product_service.dart';
import 'package:syriapharmacy/features/search_product/domain/services/search_product_service_interface.dart';
import 'package:syriapharmacy/features/shipping/controllers/shipping_controller.dart';
import 'package:syriapharmacy/features/shipping/domain/repositories/shipping_repository.dart';
import 'package:syriapharmacy/features/shipping/domain/repositories/shipping_repository_interface.dart';
import 'package:syriapharmacy/features/shipping/domain/services/shipping_service.dart';
import 'package:syriapharmacy/features/shipping/domain/services/shipping_service_interface.dart';
import 'package:syriapharmacy/features/shop/domain/repositories/shop_repository.dart';
import 'package:syriapharmacy/features/shop/domain/repositories/shop_repository_interface.dart';
import 'package:syriapharmacy/features/shop/domain/services/shop_service.dart';
import 'package:syriapharmacy/features/shop/domain/services/shop_service_interface.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/dynamic_theme/controllers/dynamic_theme_controller.dart';
import 'package:syriapharmacy/features/dynamic_theme/domain/repositories/dynamic_theme_repository.dart';
import 'package:syriapharmacy/features/dynamic_theme/domain/repositories/dynamic_theme_repository_interface.dart';
import 'package:syriapharmacy/features/dynamic_theme/domain/services/dynamic_theme_service.dart';
import 'package:syriapharmacy/features/dynamic_theme/domain/services/dynamic_theme_service_interface.dart';
import 'package:syriapharmacy/features/dynamic_theme/engine/section_renderer_registry.dart';
import 'package:syriapharmacy/features/dynamic_theme/engine/theme_engine.dart';
import 'package:syriapharmacy/features/splash/domain/repositories/splash_repository.dart';
import 'package:syriapharmacy/features/splash/domain/repositories/splash_repository_interface.dart';
import 'package:syriapharmacy/features/splash/domain/services/splash_service.dart';
import 'package:syriapharmacy/features/splash/domain/services/splash_service_interface.dart';
import 'package:syriapharmacy/features/support/controllers/support_ticket_controller.dart';
import 'package:syriapharmacy/features/support/domain/repositories/support_ticket_repository.dart';
import 'package:syriapharmacy/features/support/domain/repositories/support_ticket_repository_interface.dart';
import 'package:syriapharmacy/features/support/domain/services/support_ticket_service.dart';
import 'package:syriapharmacy/features/support/domain/services/support_ticket_service_interface.dart';
import 'package:syriapharmacy/features/wallet/controllers/wallet_controller.dart';
import 'package:syriapharmacy/features/wallet/domain/repositories/wallet_repository.dart';
import 'package:syriapharmacy/features/wallet/domain/repositories/wallet_repository_interface.dart';
import 'package:syriapharmacy/features/wallet/domain/services/wallet_service.dart';
import 'package:syriapharmacy/features/wallet/domain/services/wallet_service_interface.dart';
import 'package:syriapharmacy/features/wishlist/controllers/wishlist_controller.dart';
import 'package:syriapharmacy/features/wishlist/domain/repositories/wishlist_repository.dart';
import 'package:syriapharmacy/features/wishlist/domain/repositories/wishlist_repository_interface.dart';
import 'package:syriapharmacy/features/wishlist/domain/services/wishlist_service.dart';
import 'package:syriapharmacy/features/wishlist/domain/services/wishlist_service_interface.dart';
import 'package:syriapharmacy/helper/network_info.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/brand/controllers/brand_controller.dart';
import 'package:syriapharmacy/features/cart/controllers/cart_controller.dart';
import 'package:syriapharmacy/features/category/controllers/category_controller.dart';
import 'package:syriapharmacy/features/chat/controllers/chat_controller.dart';
import 'package:syriapharmacy/features/coupon/controllers/coupon_controller.dart';
import 'package:syriapharmacy/localization/controllers/localization_controller.dart';
import 'package:syriapharmacy/features/address/controllers/address_controller.dart';
import 'package:syriapharmacy/features/search_product/controllers/search_product_controller.dart';
import 'package:syriapharmacy/features/shop/controllers/shop_controller.dart';
import 'package:syriapharmacy/theme/controllers/theme_controller.dart';
import 'package:syriapharmacy/theme/custom_theme_colors.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'package:get_it/get_it.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'data/datasource/remote/dio/logging_interceptor.dart';
import 'features/loyaltyPoint/domain/repositories/loyalty_point_repository.dart';
import 'features/search_product/domain/repositories/search_product_repository.dart';

final sl = GetIt.instance;

Future<void> init() async {
  // White-label configuration (lib/core/config). Build-time values are
  // compiled in. The runtime merchant config is resolved once here: the
  // bundled document named by MERCHANT_CONFIG_ASSET when there is one and it
  // validates, otherwise the legacy single-shop fallback (the default). Nothing
  // below reads these yet (CFG-3 maps the legacy ConfigModel onto them); they
  // are registered so new code resolves them from the locator, not globals.
  sl.registerLazySingleton<AppBuildConfig>(() => AppBuildConfig.current);
  final merchantConfig = await resolveMerchantConfig(AppBuildConfig.current,
      loadAsset: rootBundle.loadString);
  sl.registerSingleton<MerchantConfigResolution>(merchantConfig);
  sl.registerSingleton<MerchantRuntimeConfig>(merchantConfig.config);
  // P3-2: the chrome palette of THIS merchant, derived from the branding of
  // the resolved document (the template's own colour when there is none). No
  // brand colour is compiled into the reusable code (D-023, OI-057).
  BrandColors.apply(
      MerchantPalette.fromBranding(merchantConfig.config.branding));
  // P3-1: the merchant's name, languages, currency, contact channels, social
  // links and feature flags, for the screens that show them. The template's
  // values stay wherever this merchant's document is silent.
  final presentation = MerchantPresentation(
      config: merchantConfig.config, build: AppBuildConfig.current);
  sl.registerSingleton<MerchantPresentation>(presentation);
  MerchantScope.install(presentation);
  // BR-11: the bundled type family this merchant selected (a font is an
  // asset, so the document can only choose among the families the app
  // carries; anything else keeps the template's).
  MerchantTypography.apply(merchantConfig.config.branding.fontFamily);
  // The language picker and the localisation delegate read this list; a
  // merchant that named its languages narrows it to those.
  AppConstants.languages = presentation.languages;

  // Core
  final sharedPreferences = await SharedPreferences.getInstance();
  sl.registerLazySingleton(() => sharedPreferences);
  // Older builds kept the login password in the remember-me record.
  await AuthRepository.scrubLegacyLoginRecord(sharedPreferences);
  sl.registerLazySingleton(() => Dio());
  sl.registerLazySingleton(() => LoggingInterceptor());
  sl.registerLazySingleton(() => Connectivity());
  sl.registerLazySingleton(() => NetworkInfo(sl()));
  sl.registerLazySingleton(() => DioClient(AppConstants.baseUrl, sl(),
      loggingInterceptor: sl(), sharedPreferences: sl()));

  // Ends a signed-in session completely: token, client caches, non-public
  // database rows, then a notification that resets in-memory controller
  // state. No local store is account-scoped since D-044 retired the health
  // tools, so `releaseScopedStores` is left unset.
  // The push topics a signed-in person subscribes the device to (their
  // restock list) are released when the session ends (OI-034). The merchant's
  // broadcast topics are not recorded here and outlive a logout.
  final sessionTopics = SessionTopicRegistry(
    preferences: sharedPreferences,
    gateway: PushGateways.current,
  );
  SessionTopics.current = sessionTopics;

  sl.registerLazySingleton(() => SessionEvents());
  sl.registerLazySingleton(() => SessionTeardown(
      dioClient: sl(),
      sharedPreferences: sl(),
      clearLocalCache: DbHelper.clearUserScopedCache,
      releaseSessionTopics: sessionTopics.releaseAll,
      events: sl()));

  DataSyncRepoInterface dataSyncRepoInterface =
      DataSyncRepo(dioClient: sl(), sharedPreferences: sl());
  sl.registerLazySingleton(() => dataSyncRepoInterface);
  DataSyncServiceInterface dataSyncServiceInterface =
      DataSyncService(dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => dataSyncServiceInterface);

  // Repository
  sl.registerLazySingleton(
      () => DataSyncRepo(dioClient: sl(), sharedPreferences: sl()));
  sl.registerLazySingleton(
      () => CategoryRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(() => FlashDealRepository(dioClient: sl()));
  sl.registerLazySingleton(() =>
      FeaturedDealRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(
      () => BrandRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(
      () => ProductRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(
      () => BannerRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(() => OnBoardingRepository(dioClient: sl()));
  // Phase 07 (Amendment 04): the auth repository is config-selected. The legacy
  // 6amMart adapter is the default; the Store Syria api/v1 adapter is wired ONLY
  // when the merchant document set api.backend == 'store_syria_v1'. The adapter
  // extends AuthRepository, so it satisfies the same interface the services read.
  sl.registerLazySingleton<AuthRepository>(() =>
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaAuthRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              sessionTeardown: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : AuthRepository(
              dioClient: sl(), sharedPreferences: sl(), sessionTeardown: sl()));
  sl.registerLazySingleton(() => ProductDetailsRepository(dioClient: sl()));
  sl.registerLazySingleton(
      () => SearchProductRepository(dioClient: sl(), sharedPreferences: sl()));
  sl.registerLazySingleton(() => OrderRepository(dioClient: sl()));
  sl.registerLazySingleton(
      () => ShopRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(() => CouponRepository(dioClient: sl()));
  sl.registerLazySingleton(() => ChatRepository(dioClient: sl()));
  sl.registerLazySingleton(() => NotificationRepository(dioClient: sl()));
  // Phase 07 (Amendment 04): config-selected. Store Syria api/v1 profile adapter
  // only when the merchant document selects it; legacy adapter is the default.
  sl.registerLazySingleton<ProfileRepository>(
      () => sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaProfileRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : ProfileRepository(dioClient: sl(), sharedPreferences: sl()));
  sl.registerLazySingleton(() => WishListRepository(dioClient: sl()));
  sl.registerLazySingleton(
      () => CartRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(
      () => SplashRepository(sharedPreferences: sl(), dioClient: sl()));
  sl.registerLazySingleton(() => DynamicThemeRepository(dioClient: sl()));
  sl.registerLazySingleton(() => SupportTicketRepository(dioClient: sl()));
  sl.registerLazySingleton(() => AddressRepository(dioClient: sl()));
  sl.registerLazySingleton(() => WalletRepository(dioClient: sl()));
  sl.registerLazySingleton(() => CompareRepository(dioClient: sl()));
  sl.registerLazySingleton(() => LoyaltyPointRepository(dioClient: sl()));
  sl.registerLazySingleton(() => CheckoutRepository(dioClient: sl()));
  sl.registerLazySingleton(() => LocationRepository(dioClient: sl()));
  sl.registerLazySingleton(() => ShippingRepository(dioClient: sl()));
  sl.registerLazySingleton(() => ContactUsRepository(dioClient: sl()));
  sl.registerLazySingleton(() =>
      SellerProductRepository(dioClient: sl(), dataSyncRepoInterface: sl()));
  sl.registerLazySingleton(() => OrderDetailsRepository(dioClient: sl()));
  sl.registerLazySingleton(() => RefundRepository(dioClient: sl()));
  sl.registerLazySingleton(() => ReOrderRepository(dioClient: sl()));
  sl.registerLazySingleton(() => RestockRepository(dioClient: sl()));

  // Provider
  sl.registerFactory(() => CategoryController(categoryServiceInterface: sl()));
  sl.registerFactory(() => ShopController(shopServiceInterface: sl()));
  sl.registerFactory(
      () => FlashDealController(flashDealServiceInterface: sl()));
  sl.registerFactory(
      () => FeaturedDealController(featuredDealServiceInterface: sl()));
  sl.registerFactory(() => BrandController(brandRepo: sl()));
  sl.registerFactory(() => ProductController(productServiceInterface: sl()));
  sl.registerFactory(() => BannerController(bannerServiceInterface: sl()));
  sl.registerFactory(
      () => OnBoardingController(onBoardingServiceInterface: sl()));
  sl.registerFactory(() => AuthController(authServiceInterface: sl()));
  sl.registerFactory(
      () => ProductDetailsController(productDetailsServiceInterface: sl()));
  sl.registerFactory(
      () => SearchProductController(searchProductServiceInterface: sl()));
  sl.registerFactory(() => OrderController(orderServiceInterface: sl()));
  sl.registerFactory(() => CouponController(couponRepo: sl()));
  sl.registerFactory(() => ChatController(chatServiceInterface: sl()));
  sl.registerFactory(
      () => NotificationController(notificationServiceInterface: sl()));
  sl.registerFactory(() => ProfileController(
      profileServiceInterface: sl(), sharedPreferences: sl()));
  sl.registerFactory(() => WishListController(wishlistServiceInterface: sl()));
  sl.registerFactory(() => SplashController(splashServiceInterface: sl()));
  sl.registerLazySingleton(
      () => DynamicThemeController(dynamicThemeServiceInterface: sl()));
  sl.registerFactory(() => CartController(cartServiceInterface: sl()));
  sl.registerFactory(
      () => SupportTicketController(supportTicketServiceInterface: sl()));
  sl.registerFactory(
      () => LocalizationController(sharedPreferences: sl(), dioClient: sl()));
  sl.registerFactory(() => ThemeController(
      sharedPreferences: sl(),
      defaultThemeMode: ThemeController.modeFromBranding(
          sl<MerchantRuntimeConfig>().branding.themeModeConfigured
              ? sl<MerchantRuntimeConfig>().branding.themeMode
              : null)));
  sl.registerFactory(() => GoogleSignInController());
  sl.registerFactory(() => FacebookLoginController());
  sl.registerFactory(() => AddressController(addressServiceInterface: sl()));
  sl.registerFactory(() => WalletController(walletServiceInterface: sl()));
  sl.registerFactory(() => CompareController(compareServiceInterface: sl()));
  sl.registerFactory(
      () => LoyaltyPointController(loyaltyPointServiceInterface: sl()));
  sl.registerFactory(() => CheckoutController(checkoutServiceInterface: sl()));
  sl.registerFactory(() => LocationController(locationServiceInterface: sl()));
  sl.registerFactory(() => ShippingController(shippingServiceInterface: sl()));
  sl.registerFactory(
      () => ContactUsController(contactUsServiceInterface: sl()));
  sl.registerFactory(() => ReviewController(reviewServiceInterface: sl()));
  sl.registerFactory(
      () => SellerProductController(sellerProductServiceInterface: sl()));
  sl.registerFactory(
      () => OrderDetailsController(orderDetailsServiceInterface: sl()));
  sl.registerFactory(() => RefundController(refundServiceInterface: sl()));
  sl.registerFactory(() => ReOrderController(reOrderServiceInterface: sl()));
  sl.registerFactory(() => RestockController(restockServiceInterface: sl()));

  //interface
  // The Store Syria product sheet, address form and checkout exist only while
  // the merchant document selects that backend (StoreSyriaCommerceApi.isSelected).
  if (sl<MerchantRuntimeConfig>().useStoreSyriaV1) {
    StoreSyriaV1Client.language = () =>
        sl<SharedPreferences>().getString(AppConstants.languageCode) ??
        AppConstants.languages.first.languageCode;
    sl.registerLazySingleton(() => StoreSyriaCommerceApi.build(
          sharedPreferences: sl(),
          apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
          storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
        ));
  }

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 address adapter;
  // legacy adapter default.
  AddressRepoInterface addressRepoInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaAddressRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : AddressRepository(dioClient: sl());
  sl.registerLazySingleton(() => addressRepoInterface);
  AddressServiceInterface addressServiceInterface =
      AddressService(addressRepoInterface: sl());
  sl.registerLazySingleton(() => addressServiceInterface);

  AuthRepoInterface authRepoInterface = AuthRepository(
      dioClient: sl(), sharedPreferences: sl(), sessionTeardown: sl());
  sl.registerLazySingleton(() => authRepoInterface);
  AuthServiceInterface authServiceInterface =
      AuthService(authRepoInterface: sl());
  sl.registerLazySingleton(() => authServiceInterface);

  BannerRepositoryInterface bannerRepositoryInterface =
      BannerRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => bannerRepositoryInterface);
  BannerServiceInterface bannerServiceInterface =
      BannerService(bannerRepositoryInterface: sl());
  sl.registerLazySingleton(() => bannerServiceInterface);

  BrandRepoInterface brandRepoInterface =
      BrandRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => brandRepoInterface);
  BrandServiceInterface brandServiceInterface =
      BrandService(brandRepoInterface: sl());
  sl.registerLazySingleton(() => brandServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 cart adapter
  // (list/add/update/remove, server-authoritative prices); legacy 6amMart
  // adapter is the default.
  CartRepositoryInterface cartRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaCartRepository.build(
              dioClient: sl(),
              dataSyncRepoInterface: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : CartRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => cartRepositoryInterface);
  CartServiceInterface cartServiceInterface =
      CartService(cartRepositoryInterface: sl());
  sl.registerLazySingleton(() => cartServiceInterface);

  CategoryRepoInterface categoryRepoInterface =
      CategoryRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => categoryRepoInterface);
  CategoryServiceInterface categoryServiceInterface =
      CategoryService(categoryRepoInterface: sl());
  sl.registerLazySingleton(() => categoryServiceInterface);

  ChatRepositoryInterface chatRepositoryInterface =
      ChatRepository(dioClient: sl());
  sl.registerLazySingleton(() => chatRepositoryInterface);
  ChatServiceInterface chatServiceInterface =
      ChatService(chatRepositoryInterface: sl());
  sl.registerLazySingleton(() => chatServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 shipping adapter
  // (method list; charge computed at checkout); legacy adapter is the default.
  ShippingRepositoryInterface shippingRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaShippingRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : ShippingRepository(dioClient: sl());
  sl.registerLazySingleton(() => shippingRepositoryInterface);
  ShippingServiceInterface shippingServiceInterface =
      ShippingService(shippingRepositoryInterface: sl());
  sl.registerLazySingleton(() => shippingServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 checkout adapter
  // (COD via place_order; server-authoritative total); legacy adapter default.
  CheckoutRepositoryInterface checkoutRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaCheckoutRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : CheckoutRepository(dioClient: sl());
  sl.registerLazySingleton(() => checkoutRepositoryInterface);
  CheckoutServiceInterface checkoutServiceInterface =
      CheckoutService(checkoutRepositoryInterface: sl());
  sl.registerLazySingleton(() => checkoutServiceInterface);

  CompareRepositoryInterface compareRepositoryInterface =
      CompareRepository(dioClient: sl());
  sl.registerLazySingleton(() => compareRepositoryInterface);
  CompareServiceInterface compareServiceInterface =
      CompareService(compareRepositoryInterface: sl());
  sl.registerLazySingleton(() => compareServiceInterface);

  ContactUsRepositoryInterface contactUsRepositoryInterface =
      ContactUsRepository(dioClient: sl());
  sl.registerLazySingleton(() => contactUsRepositoryInterface);
  ContactUsServiceInterface contactUsServiceInterface =
      ContactUsService(contactUsRepositoryInterface: sl());
  sl.registerLazySingleton(() => contactUsServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 coupon adapter
  // (server-authoritative apply); legacy 6amMart adapter is the default.
  CouponRepositoryInterface couponRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaCouponRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : CouponRepository(dioClient: sl());
  sl.registerLazySingleton(() => couponRepositoryInterface);
  CouponServiceInterface couponServiceInterface =
      CouponService(couponRepositoryInterface: sl());
  sl.registerLazySingleton(() => couponServiceInterface);

  FlashDealRepositoryInterface flashDealRepositoryInterface =
      FlashDealRepository(dioClient: sl());
  sl.registerLazySingleton(() => flashDealRepositoryInterface);
  FlashDealServiceInterface flashDealServiceInterface =
      FlashDealService(flashDealRepositoryInterface: sl());
  sl.registerLazySingleton(() => flashDealServiceInterface);

  FeaturedDealRepositoryInterface featuredDealRepositoryInterface =
      FeaturedDealRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => featuredDealRepositoryInterface);
  FeaturedDealServiceInterface featuredDealServiceInterface =
      FeaturedDealService(featuredDealRepositoryInterface: sl());
  sl.registerLazySingleton(() => featuredDealServiceInterface);

  LocationRepositoryInterface locationRepositoryInterface =
      LocationRepository(dioClient: sl());
  sl.registerLazySingleton(() => locationRepositoryInterface);
  LocationServiceInterface locationServiceInterface =
      LocationService(locationRepoInterface: sl());
  sl.registerLazySingleton(() => locationServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 loyalty adapter
  // (balance + reward history; server rules); legacy adapter is the default.
  LoyaltyPointRepositoryInterface loyaltyPointRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaLoyaltyRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : LoyaltyPointRepository(dioClient: sl());
  sl.registerLazySingleton(() => loyaltyPointRepositoryInterface);
  LoyaltyPointServiceInterface loyaltyPointServiceInterface =
      LoyaltyPointService(loyaltyPointRepositoryInterface: sl());
  sl.registerLazySingleton(() => loyaltyPointServiceInterface);

  NotificationRepositoryInterface notificationRepositoryInterface =
      NotificationRepository(dioClient: sl());
  sl.registerLazySingleton(() => notificationRepositoryInterface);
  NotificationServiceInterface notificationServiceInterface =
      NotificationService(notificationRepositoryInterface: sl());
  sl.registerLazySingleton(() => notificationServiceInterface);

  OnBoardingRepositoryInterface onBoardingRepositoryInterface =
      OnBoardingRepository(dioClient: sl());
  sl.registerLazySingleton(() => onBoardingRepositoryInterface);
  OnBoardingServiceInterface onBoardingServiceInterface =
      OnBoardingService(onBoardingRepositoryInterface: sl());
  sl.registerLazySingleton(() => onBoardingServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 orders adapter
  // (history + cancel; customer-scoped server-side); legacy adapter is default.
  OrderRepositoryInterface orderRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaOrderRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : OrderRepository(dioClient: sl());
  sl.registerLazySingleton(() => orderRepositoryInterface);
  OrderServiceInterface orderServiceInterface =
      OrderService(orderRepositoryInterface: sl());
  sl.registerLazySingleton(() => orderServiceInterface);

  OrderDetailsRepositoryInterface orderDetailsRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaOrderDetailsRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : OrderDetailsRepository(dioClient: sl());
  sl.registerLazySingleton(() => orderDetailsRepositoryInterface);
  OrderDetailsServiceInterface orderDetailsServiceInterface =
      OrderDetailsService(orderDetailsRepositoryInterface: sl());
  sl.registerLazySingleton(() => orderDetailsServiceInterface);

  RefundRepositoryInterface refundRepositoryInterface =
      RefundRepository(dioClient: sl());
  sl.registerLazySingleton(() => refundRepositoryInterface);
  RefundServiceInterface refundServiceInterface =
      RefundService(refundRepositoryInterface: sl());
  sl.registerLazySingleton(() => refundServiceInterface);

  ReOrderRepositoryInterface reOrderRepositoryInterface =
      ReOrderRepository(dioClient: sl());
  sl.registerLazySingleton(() => reOrderRepositoryInterface);
  ReOrderServiceInterface reOrderServiceInterface =
      ReOrderService(reOrderRepositoryInterface: sl());
  sl.registerLazySingleton(() => reOrderServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 product-review
  // adapter (list + submit); the order-wise/delivery-man flows stay on the
  // inherited legacy adapter (GAP-V1-07). Legacy adapter is the default.
  ReviewRepositoryInterface reviewRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaReviewRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : ReviewRepository(dioClient: sl());
  sl.registerLazySingleton(() => reviewRepositoryInterface);
  ReviewServiceInterface reviewServiceInterface =
      ReviewService(reviewRepositoryInterface: sl());
  sl.registerLazySingleton(() => reviewServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 product-detail
  // adapter (by-slug door, B11); legacy adapter is the default.
  ProductDetailsRepositoryInterface productDetailsRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaProductDetailsRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : ProductDetailsRepository(dioClient: sl());
  sl.registerLazySingleton(() => productDetailsRepositoryInterface);
  ProductDetailsServiceInterface productDetailsServiceInterface =
      ProductDetailsService(productDetailsRepositoryInterface: sl());
  sl.registerLazySingleton(() => productDetailsServiceInterface);

  SellerProductRepositoryInterface sellerProductRepositoryInterface =
      SellerProductRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => sellerProductRepositoryInterface);
  SellerProductServiceInterface sellerProductServiceInterface =
      SellerProductService(sellerProductRepositoryInterface: sl());
  sl.registerLazySingleton(() => sellerProductServiceInterface);

  ShopRepositoryInterface shopRepositoryInterface =
      ShopRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => shopRepositoryInterface);
  ShopServiceInterface shopServiceInterface =
      ShopService(shopRepositoryInterface: sl());
  sl.registerLazySingleton(() => shopServiceInterface);

  // Phase 07 (Amendment 04): config-selected. The Store Syria api/v1 catalogue
  // adapter (product browse) is wired ONLY when the merchant document selects
  // api.backend == 'store_syria_v1'; the legacy 6amMart adapter is the default.
  // It extends ProductRepository, so it satisfies the same interface the service
  // reads; the home-section fetchData path stays on the legacy adapter until its
  // own slice.
  ProductRepositoryInterface productRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaCatalogueRepository.build(
              dioClient: sl(),
              dataSyncRepoInterface: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
              sharedPreferences: sl(),
            )
          : ProductRepository(dioClient: sl(), dataSyncRepoInterface: sl());
  sl.registerLazySingleton(() => productRepositoryInterface);
  ProductServiceInterface productServiceInterface =
      ProductService(productRepositoryInterface: sl());
  sl.registerLazySingleton(() => productServiceInterface);

  ProfileRepositoryInterface profileRepositoryInterface =
      ProfileRepository(dioClient: sl(), sharedPreferences: sl());
  sl.registerLazySingleton(() => profileRepositoryInterface);
  ProfileServiceInterface profileServiceInterface =
      ProfileService(profileRepositoryInterface: sl());
  sl.registerLazySingleton(() => profileServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 splash/config
  // adapter (foundational bootstrap + COD payment discovery, B08); legacy
  // adapter is the default.
  SplashRepositoryInterface splashRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaSplashRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : SplashRepository(dioClient: sl(), sharedPreferences: sl());
  sl.registerLazySingleton(() => splashRepositoryInterface);
  SplashServiceInterface splashServiceInterface =
      SplashService(splashRepositoryInterface: sl());
  sl.registerLazySingleton(() => splashServiceInterface);

  DynamicThemeRepositoryInterface dynamicThemeRepositoryInterface =
      DynamicThemeRepository(dioClient: sl());
  sl.registerLazySingleton(() => dynamicThemeRepositoryInterface);
  DynamicThemeServiceInterface dynamicThemeServiceInterface =
      DynamicThemeService(dynamicThemeRepositoryInterface: sl());
  sl.registerLazySingleton(() => dynamicThemeServiceInterface);

  // The renderer registry is a singleton: it is built once from the compiled-in renderer list and
  // read on every section render, and it accumulates the types that arrived with no renderer —
  // which is only useful as a running total for the whole session.
  sl.registerLazySingleton<SectionRendererRegistry>(ThemeEngine.buildRegistry);

  sl.registerLazySingleton(() => DeepLinkResolver(dioClient: sl()));

  SupportTicketRepositoryInterface supportTicketRepositoryInterface =
      SupportTicketRepository(dioClient: sl());
  sl.registerLazySingleton(() => supportTicketRepositoryInterface);
  SupportTicketServiceInterface supportTicketServiceInterface =
      SupportTicketService(supportTicketRepositoryInterface: sl());
  sl.registerLazySingleton(() => supportTicketServiceInterface);

  // Phase 07 (Amendment 04): config-selected Store Syria api/v1 wishlist adapter;
  // legacy 6amMart adapter is the default.
  WishListRepositoryInterface wishListRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaWishlistRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : WishListRepository(dioClient: sl());
  sl.registerLazySingleton(() => wishListRepositoryInterface);
  WishlistServiceInterface wishlistServiceInterface =
      WishListService(wishListRepositoryInterface: sl());
  sl.registerLazySingleton(() => wishlistServiceInterface);

  WalletRepositoryInterface walletRepositoryInterface =
      WalletRepository(dioClient: sl());
  sl.registerLazySingleton(() => walletRepositoryInterface);
  WalletServiceInterface walletServiceInterface =
      WalletService(walletRepositoryInterface: sl());
  sl.registerLazySingleton(() => walletServiceInterface);

  // Phase 07 (Amendment 04): config-selected. The Store Syria api/v1 search
  // adapter is wired only when the merchant document selects it; the legacy
  // 6amMart adapter is the default. Name suggestions stay on the legacy path.
  SearchProductRepositoryInterface searchProductRepositoryInterface =
      sl<MerchantRuntimeConfig>().useStoreSyriaV1
          ? StoreSyriaSearchRepository.build(
              dioClient: sl(),
              sharedPreferences: sl(),
              apiBaseUrl: sl<MerchantRuntimeConfig>().apiBaseUrl,
              storeSlug: sl<MerchantRuntimeConfig>().storeSlug,
            )
          : SearchProductRepository(dioClient: sl(), sharedPreferences: sl());
  sl.registerLazySingleton(() => searchProductRepositoryInterface);
  SearchProductServiceInterface searchProductServiceInterface =
      SearchProductService(searchProductRepositoryInterface: sl());
  sl.registerLazySingleton(() => searchProductServiceInterface);

  RestockRepositoryInterface restockRepositoryInterface =
      RestockRepository(dioClient: sl());
  sl.registerLazySingleton(() => restockRepositoryInterface);
  RestockServiceInterface restockServiceInterface =
      RestockService(restockRepositoryInterface: sl());
  sl.registerLazySingleton(() => restockServiceInterface);

  // DataSyncRepoInterface dataSyncRepoInterface = DataSyncRepo(dioClient: sl(), sharedPreferences: sl());
  // sl.registerLazySingleton(() => dataSyncRepoInterface);
  // DataSyncServiceInterface dataSyncServiceInterface = DataSyncService(dataSyncRepoInterface: sl());
  // sl.registerLazySingleton(() => dataSyncServiceInterface);

  //services
  sl.registerLazySingleton(() => AddressService(addressRepoInterface: sl()));
  sl.registerLazySingleton(() => AuthService(authRepoInterface: sl()));
  sl.registerLazySingleton(
      () => BannerService(bannerRepositoryInterface: sl()));
  sl.registerLazySingleton(() => BrandService(brandRepoInterface: sl()));
  sl.registerLazySingleton(() => CartService(cartRepositoryInterface: sl()));
  sl.registerLazySingleton(() => CategoryService(categoryRepoInterface: sl()));
  sl.registerLazySingleton(() => ChatService(chatRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ShippingService(shippingRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => CheckoutService(checkoutRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => CompareService(compareRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ContactUsService(contactUsRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => CouponService(couponRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => FlashDealService(flashDealRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => FeaturedDealService(featuredDealRepositoryInterface: sl()));
  sl.registerLazySingleton(() => LocationService(locationRepoInterface: sl()));
  sl.registerLazySingleton(
      () => LoyaltyPointService(loyaltyPointRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => NotificationService(notificationRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => OnBoardingService(onBoardingRepositoryInterface: sl()));
  sl.registerLazySingleton(() => OrderService(orderRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => OrderDetailsService(orderDetailsRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => RefundService(refundRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ReOrderService(reOrderRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ReviewService(reviewRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ProductDetailsService(productDetailsRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => SellerProductService(sellerProductRepositoryInterface: sl()));
  sl.registerLazySingleton(() => ShopService(shopRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ProductService(productRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => ProfileService(profileRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => SplashService(splashRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => DynamicThemeService(dynamicThemeRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => SupportTicketService(supportTicketRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => WishListService(wishListRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => WalletService(walletRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => SearchProductService(searchProductRepositoryInterface: sl()));
  sl.registerLazySingleton(
      () => RestockService(restockRepositoryInterface: sl()));
}
