import 'dart:convert';
import 'dart:developer';
import 'dart:io';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/material.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:syriapharmacy/common/basewidget/demo_reset_dialog_widget.dart';
import 'package:syriapharmacy/features/restock/controllers/restock_controller.dart';
import 'package:syriapharmacy/features/restock/widgets/restock_bottom_sheet.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';
import 'package:syriapharmacy/di_container.dart' as di;
import 'package:syriapharmacy/features/dynamic_theme/controllers/dynamic_theme_controller.dart';
import 'package:syriapharmacy/features/wallet/controllers/wallet_controller.dart';
import 'package:syriapharmacy/helper/route_healper.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart'
    show BuildDefines;
import 'package:syriapharmacy/core/firebase/firebase_runtime.dart';
import 'package:syriapharmacy/main.dart';
import 'package:syriapharmacy/push_notification/models/notification_body.dart';
import 'package:syriapharmacy/utill/app_constants.dart';
import 'package:path_provider/path_provider.dart';
import 'package:http/http.dart' as http;
import 'package:provider/provider.dart';
import 'package:syriapharmacy/push_notification/block_message.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/push_notification/notification_routing.dart';

/// Whether a foreground push should also post a visible notification.
///
/// Two types are handled by the app itself in the same callback —
/// `maintenance_mode` switches the route and `product_restock_update` opens a
/// bottom sheet — so a tray notification for them is a duplicate. The guard
/// used to read `type != 'maintenance_mode' || type != 'product_restock_update'`,
/// and no value can equal both, so it was true for every push.
bool pushPostsVisibleNotification(String? type) =>
    type != 'maintenance_mode' && type != 'product_restock_update';

class NotificationHelper {
  // {is_read: 0, image: , body: new-messages.demo_data_is_being_reset_to_default., type: demo_reset, title: Demo reset alert, order_id: }

  /// Creates the app's default Android notification channel (id and name from
  /// the build defines; the importance and sound the foreground notifications
  /// use). Does nothing off Android, and never throws: a platform failure must
  /// not stop the rest of the notification setup.
  static Future<void> createDefaultAndroidChannel(
      FlutterLocalNotificationsPlugin plugin) async {
    try {
      final android = plugin.resolvePlatformSpecificImplementation<
          AndroidFlutterLocalNotificationsPlugin>();
      await android?.createNotificationChannel(const AndroidNotificationChannel(
        BuildDefines.notificationChannelId,
        BuildDefines.notificationChannelName,
        importance: Importance.max,
        playSound: true,
        sound: RawResourceAndroidNotificationSound('notification'),
      ));
    } catch (_) {}
  }

  static Future<void> initialize(
      FlutterLocalNotificationsPlugin flutterLocalNotificationsPlugin) async {
    var androidInitialize =
        const AndroidInitializationSettings('notification_icon');
    var iOSInitialize = const DarwinInitializationSettings();
    var initializationsSettings =
        InitializationSettings(android: androidInitialize, iOS: iOSInitialize);
    flutterLocalNotificationsPlugin
        .resolvePlatformSpecificImplementation<
            AndroidFlutterLocalNotificationsPlugin>()
        ?.requestNotificationsPermission();
    flutterLocalNotificationsPlugin.initialize(
        settings: initializationsSettings,
        onDidReceiveNotificationResponse: (NotificationResponse load) async {
          try {
            log("tyyuuyypee88=11=>$load");
            log("==Payload=11=>${load.payload}");
            NotificationBody payload;

            if (load.payload!.isNotEmpty) {
              payload = NotificationBody.fromJson(jsonDecode(load.payload!));
              log("-----------tyyuuyypee88==>${payload.type}");
              log("=============Payload==>${load.payload}");
              if (payload.type == 'order') {
                RouterHelper.getOrderDetailsScreenRoute(
                    action: RouteAction.pushReplacement,
                    orderId: payload.orderId!,
                    isNotification: true);
              } else if (payload.type == 'wallet') {
                RouterHelper.getWalletRoute(
                    action: RouteAction.pushReplacement,
                    isBackButtonExist: true);
              } else if (payload.type == 'chatting') {
                RouterHelper.getInboxScreenRoute(
                  action: RouteAction.pushReplacement,
                  isBackButtonExist: true,
                  initIndex:
                      payload.messageKey == 'message_from_delivery_man' ? 0 : 1,
                  fromNotification: true,
                );
              } else if (payload.type == 'product_restock_update') {
                RouterHelper.getProductDetailsRoute(
                    action: RouteAction.pushReplacement,
                    productId: int.parse(payload.productId!),
                    slug: payload.slug,
                    isNotification: true);
              } else if (payload.type == 'referral_code_used') {
              } else {
                RouterHelper.getNotificationRoute(
                    action: RouteAction.pushReplacement,
                    fromNotification: true);
              }
            }
          } catch (_) {}
          return;
        });

    // FCM's default channel (AndroidManifest `default_notification_channel_id`
    // = NOTIFICATION_CHANNEL_ID) must exist before the first push arrives, not
    // only after the first foreground local notification.
    await createDefaultAndroidChannel(flutterLocalNotificationsPlugin);

    // Everything below listens to Firebase Cloud Messaging. Without a configured
    // Firebase (D-023) no push can arrive, so there is nothing to attach; local
    // notifications (initialised above) keep working.
    if (!FirebaseRuntime.isReady) return;

    FirebaseMessaging.onMessage.listen((RemoteMessage message) async {
      // The theme publish beacon is a sync trigger, not a message for the shopper: run the same
      // cheap version-check-then-fetch the app runs on resume, show nothing, and stop before any
      // notification path below can touch it.
      if (message.data['type'] == AppConstants.themeVersionChangedType) {
        try {
          await di.sl<DynamicThemeController>().sync();
        } catch (_) {}
        return;
      }

      // The payload is whatever the backend sent this customer — an order
      // number, a name, the text of a chat message — and `message.data`
      // logged whole was the worst of it. A debug guard is not a licence
      // (D-013): debug APKs circulate and logcat is world-readable. What is
      // useful for debugging is the shape, not the content.
      debugPrint('push: onMessage (notification: '
          '${message.notification != null}, keys: ${message.data.length})');

      // The server blocked this account: end the session in EVERY build
      // (SEC-8, OI-048 — this used to happen only in debug builds).
      if (isBlockMessage(message.data)) {
        await endBlockedSession(message.data);
        return;
      }

      if (message.data['type'] == 'referral_code_used') {
        await Provider.of<WalletController>(Get.context!, listen: false)
            .getTransactionList(1);
      }

      if (message.data['type'] == 'maintenance_mode') {
        final SplashController splashProvider =
            Provider.of<SplashController>(Get.context!, listen: false);
        await splashProvider.initConfig(Get.context!, null, null);

        ConfigModel? config =
            Provider.of<SplashController>(Get.context!, listen: false)
                .configModel;

        bool isMaintenanceRoute =
            Provider.of<SplashController>(Get.context!, listen: false)
                .isMaintenanceModeScreen();

        if (config?.maintenanceModeData?.maintenanceStatus == 1 &&
            (config?.maintenanceModeData?.selectedMaintenanceSystem
                    ?.customerApp ==
                1)) {
          RouterHelper.getMaintenanceRoute(action: RouteAction.pushReplacement);
        } else if (config?.maintenanceModeData?.maintenanceStatus == 0 &&
            isMaintenanceRoute) {
          RouterHelper.getDashboardRoute(action: RouteAction.pushReplacement);
        }
      }

      if (pushPostsVisibleNotification(message.data['type'] as String?)) {
        NotificationHelper.showNotification(
            message, flutterLocalNotificationsPlugin, false);
      }

      if (message.data['type'] == 'product_restock_update' &&
          !Provider.of<RestockController>(Get.context!, listen: false)
              .isBottomSheetOpen) {
        NotificationBody notificationBody = convertNotification(message.data);
        Provider.of<RestockController>(Get.context!, listen: false)
            .setBottomSheetOpen(true);
        final result = await showModalBottomSheet(
          context: Get.context!,
          isScrollControlled: true,
          backgroundColor:
              Theme.of(Get.context!).primaryColor.withValues(alpha: 0),
          builder: (con) =>
              RestockSheetWidget(notificationBody: notificationBody),
        );

        if (result == null) {
          Provider.of<RestockController>(Get.context!, listen: false)
              .setBottomSheetOpen(false);
        } else {}
      }
    });

    FirebaseMessaging.onMessageOpenedApp.listen((RemoteMessage message) async {
      // Shape only, not content (D-013). The `message.notification!` this
      // line used to dereference also throws on a data-only push, which is
      // the kind the app itself sends — so in a debug build this handler
      // could die before `isBlockMessage` below ever ran.
      debugPrint('push: onOpenApp (notification: '
          '${message.notification != null}, keys: ${message.data.length})');
      if (isBlockMessage(message.data)) {
        await endBlockedSession(message.data);
        return;
      }
      if (message.data['type'] == 'demo_reset') {
        showDialog(
            context: Get.context!,
            builder: (context) => const Dialog(
                backgroundColor: Colors.transparent,
                child: DemoResetDialogWidget()));
      }
      try {
        if (message.data.isNotEmpty) {
          // The same decision the cold start uses (NTF-1): one mapping, so a
          // tap leads to the same screen whether the app was running or not.
          openNotificationRoute(
              routeForNotification(convertNotification(message.data)));
        }
      } catch (_) {}

      if (message.data['type'] == 'maintenance_mode') {
        final SplashController splashProvider =
            Provider.of<SplashController>(Get.context!, listen: false);
        await splashProvider.initConfig(Get.context!, null, null);

        ConfigModel? config =
            Provider.of<SplashController>(Get.context!, listen: false)
                .configModel;

        bool isMaintenanceRoute =
            Provider.of<SplashController>(Get.context!, listen: false)
                .isMaintenanceModeScreen();

        if (config?.maintenanceModeData?.maintenanceStatus == 1 &&
            (config?.maintenanceModeData?.selectedMaintenanceSystem
                    ?.customerApp ==
                1)) {
          RouterHelper.getMaintenanceRoute(action: RouteAction.pushReplacement);
        } else if (config?.maintenanceModeData?.maintenanceStatus == 0 &&
            isMaintenanceRoute) {
          RouterHelper.getDashboardRoute(action: RouteAction.pushReplacement);
        }
      }
    });
  }

  static Future<void> showNotification(RemoteMessage message,
      FlutterLocalNotificationsPlugin fln, bool data) async {
    if (!Platform.isIOS) {
      String? title;
      String? body;
      String? orderID;
      String? image;
      NotificationBody notificationBody = convertNotification(message.data);
      if (data) {
        title = message.data['title'];
        body = message.data['body'];
        orderID = message.data['order_id'];
        image = (message.data['image'] != null &&
                message.data['image'].isNotEmpty)
            ? message.data['image'].startsWith('http')
                ? message.data['image']
                : '${AppConstants.baseUrl}/storage/app/public/notification/${message.data['image']}'
            : null;
      } else {
        title = message.notification?.title;
        body = message.notification?.body;
        orderID = message.notification?.titleLocKey;
        if (Platform.isAndroid) {
          image = (message.notification?.android?.imageUrl != null &&
                  message.notification!.android!.imageUrl!.isNotEmpty)
              ? message.notification!.android!.imageUrl!.startsWith('http')
                  ? message.notification!.android!.imageUrl
                  : '${AppConstants.baseUrl}/storage/app/public/notification/${message.notification?.android?.imageUrl}'
              : null;
        } else if (Platform.isIOS) {
          image = (message.notification?.apple?.imageUrl != null &&
                  message.notification!.apple!.imageUrl!.isNotEmpty)
              ? message.notification!.apple!.imageUrl!.startsWith('http')
                  ? message.notification?.apple?.imageUrl
                  : '${AppConstants.baseUrl}/storage/app/public/notification/${message.notification!.apple!.imageUrl}'
              : null;
        }
      }

      if (image != null && image.isNotEmpty) {
        try {
          await showBigPictureNotificationHiddenLargeIcon(
              title, body, orderID, notificationBody, image, fln);
        } catch (e) {
          await showBigTextNotification(
              title, body!, orderID, notificationBody, fln);
        }
      } else {
        await showBigTextNotification(
            title, body!, orderID, notificationBody, fln);
      }
    }
  }

  static Future<void> showTextNotification(
      String title,
      String body,
      String orderID,
      NotificationBody? notificationBody,
      FlutterLocalNotificationsPlugin fln) async {
    const AndroidNotificationDetails androidPlatformChannelSpecifics =
        AndroidNotificationDetails(
      BuildDefines.notificationChannelId,
      BuildDefines.notificationChannelName,
      playSound: true,
      importance: Importance.max,
      priority: Priority.max,
      sound: RawResourceAndroidNotificationSound('notification'),
    );
    const NotificationDetails platformChannelSpecifics =
        NotificationDetails(android: androidPlatformChannelSpecifics);
    await fln.show(
        id: 0,
        title: title,
        body: body,
        notificationDetails: platformChannelSpecifics,
        payload: notificationBody != null
            ? jsonEncode(notificationBody.toJson())
            : null);
  }

  static Future<void> showBigTextNotification(
      String? title,
      String body,
      String? orderID,
      NotificationBody? notificationBody,
      FlutterLocalNotificationsPlugin fln) async {
    BigTextStyleInformation bigTextStyleInformation = BigTextStyleInformation(
      body,
      htmlFormatBigText: true,
      contentTitle: title,
      htmlFormatContentTitle: true,
    );
    AndroidNotificationDetails androidPlatformChannelSpecifics =
        AndroidNotificationDetails(
      BuildDefines.notificationChannelId,
      BuildDefines.notificationChannelName,
      importance: Importance.max,
      styleInformation: bigTextStyleInformation,
      priority: Priority.max,
      playSound: true,
      sound: const RawResourceAndroidNotificationSound('notification'),
    );
    NotificationDetails platformChannelSpecifics =
        NotificationDetails(android: androidPlatformChannelSpecifics);
    await fln.show(
        id: 0,
        title: title,
        body: body,
        notificationDetails: platformChannelSpecifics,
        payload: notificationBody != null
            ? jsonEncode(notificationBody.toJson())
            : null);
  }

  static Future<void> showBigPictureNotificationHiddenLargeIcon(
      String? title,
      String? body,
      String? orderID,
      NotificationBody? notificationBody,
      String image,
      FlutterLocalNotificationsPlugin fln) async {
    final String largeIconPath = await _downloadAndSaveFile(image, 'largeIcon');
    final String bigPicturePath =
        await _downloadAndSaveFile(image, 'bigPicture');
    final BigPictureStyleInformation bigPictureStyleInformation =
        BigPictureStyleInformation(
      FilePathAndroidBitmap(bigPicturePath),
      hideExpandedLargeIcon: true,
      contentTitle: title,
      htmlFormatContentTitle: true,
      summaryText: body,
      htmlFormatSummaryText: true,
    );
    final AndroidNotificationDetails androidPlatformChannelSpecifics =
        AndroidNotificationDetails(
      BuildDefines.notificationChannelId,
      BuildDefines.notificationChannelName,
      largeIcon: FilePathAndroidBitmap(largeIconPath),
      priority: Priority.max,
      playSound: true,
      styleInformation: bigPictureStyleInformation,
      importance: Importance.max,
      sound: const RawResourceAndroidNotificationSound('notification'),
    );
    final NotificationDetails platformChannelSpecifics =
        NotificationDetails(android: androidPlatformChannelSpecifics);
    await fln.show(
        id: 0,
        title: title,
        body: body,
        notificationDetails: platformChannelSpecifics,
        payload: notificationBody != null
            ? jsonEncode(notificationBody.toJson())
            : null);
  }

  static Future<String> _downloadAndSaveFile(
      String url, String fileName) async {
    final Directory directory = await getApplicationDocumentsDirectory();
    final String filePath = '${directory.path}/$fileName';
    final http.Response response = await http.get(Uri.parse(url));
    final File file = File(filePath);
    await file.writeAsBytes(response.bodyBytes);
    return filePath;
  }

  /// Runs the block handler with the app's real effects: the session teardown
  /// registered in the locator and the login route. Resolving from `di.sl`
  /// keeps `Get.context` out of this path
  /// (`.claude/rules/flutter-architecture.md`).
  ///
  /// No address refresh is passed: the teardown already drops the cached rows
  /// and its `SessionEvents` notification makes `SessionResetListener` reset
  /// the live controllers, including the address list. (The debug-only branch
  /// this replaces called `getAddressList()` on the widget tree's controller;
  /// here `AddressController` is a factory, so a fresh instance would refresh
  /// nothing anyone is looking at.)
  static Future<BlockMessageOutcome> endBlockedSession(
          Map<String, dynamic> data) =>
      handleBlockMessage(
        data,
        teardown: () => di.sl<SessionTeardown>().run(),
        toLogin: () => RouterHelper.getLoginRoute(
            action: RouteAction.pushNamedAndRemoveUntil),
      );

  static NotificationBody convertNotification(Map<String, dynamic> data) {
    if (data['type'] == 'notification') {
      return NotificationBody(type: 'notification');
    } else if (data['type'] == 'order') {
      return NotificationBody(
          type: 'order', orderId: int.parse(data['order_id']));
    } else if (data['type'] == 'wallet') {
      return NotificationBody(type: 'wallet');
    } else if (data['type'] == 'block') {
      return NotificationBody(type: 'block');
    } else if (data['type'] == 'product_restock_update') {
      return NotificationBody(
          type: 'product_restock_update',
          title: data['title'],
          image: data['image'],
          productId: data['product_id'].toString(),
          slug: data['slug'],
          status: data['status']);
    } else if (data['type'] == 'referral_code_used') {
      return NotificationBody(
          type: 'referral_code_used',
          title: data['title'],
          messageKey: data['body'],
          image: data['image'],
          productId: data['product_id'].toString(),
          slug: data['slug'],
          status: data['status']);
    } else {
      return NotificationBody(
          type: 'chatting', messageKey: data['message_key']);
    }
  }
}

@pragma('vm:entry-point')
Future<dynamic> myBackgroundMessageHandler(RemoteMessage message) async {
  // Shape only, not content (D-013), and no `!`: this runs in the background
  // isolate, where a data-only push would have thrown before anything else
  // in the handler happened.
  debugPrint('push: onBackground (notification: '
      '${message.notification != null}, keys: ${message.data.length})');
  // var androidInitialize = new AndroidInitializationSettings('notification_icon');
  // var iOSInitialize = new IOSInitializationSettings();
  // var initializationsSettings = new InitializationSettings(android: androidInitialize, iOS: iOSInitialize);
  // FlutterLocalNotificationsPlugin flutterLocalNotificationsPlugin = FlutterLocalNotificationsPlugin();
  // flutterLocalNotificationsPlugin.initialize(initializationsSettings);
  // NotificationHelper.showNotification(message, flutterLocalNotificationsPlugin, true);
}
