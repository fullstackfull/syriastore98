import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/app_build_config.dart';
import 'package:syriapharmacy/core/firebase/firebase_runtime.dart';
import 'package:syriapharmacy/push_notification/notification_helper.dart';

/// The manifest points FCM's default channel at NOTIFICATION_CHANNEL_ID. A
/// push that arrives before the first local notification must find that
/// channel, so it is created when the helper starts (Android only).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const channel = MethodChannel('dexterous.com/flutter/local_notifications');
  final calls = <MethodCall>[];
  Object? createFailure;

  setUp(() {
    calls.clear();
    createFailure = null;
    FirebaseRuntime.reset(); // not ready: initialize stops before FCM listeners
    FlutterLocalNotificationsPlatform.instance =
        AndroidFlutterLocalNotificationsPlugin();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(channel, (call) async {
      calls.add(call);
      if (call.method == 'createNotificationChannel' && createFailure != null) {
        throw createFailure!;
      }
      return call.method == 'initialize' ? true : null;
    });
  });

  tearDown(() {
    debugDefaultTargetPlatformOverride = null;
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(channel, null);
  });

  Iterable<MethodCall> created() =>
      calls.where((c) => c.method == 'createNotificationChannel');

  test('Android: the default channel exists after initialisation', () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.android;

    await NotificationHelper.initialize(FlutterLocalNotificationsPlugin());

    expect(created(), hasLength(1));
    final args = Map<String, Object?>.from(created().single.arguments as Map);
    expect(args['id'], BuildDefines.notificationChannelId);
    expect(args['name'], BuildDefines.notificationChannelName);
    // The same importance and sound the foreground notifications use.
    expect(args['importance'], Importance.max.value);
    expect(args['playSound'], isTrue);
    expect(args['sound'], 'notification');
  });

  test('Android: a platform failure creating the channel is swallowed',
      () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.android;
    createFailure = PlatformException(code: 'boom');

    await NotificationHelper.initialize(FlutterLocalNotificationsPlugin());

    expect(created(), hasLength(1), reason: 'it was attempted');
  });

  test('iOS: no channel is created', () async {
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    FlutterLocalNotificationsPlatform.instance =
        IOSFlutterLocalNotificationsPlugin();

    await NotificationHelper.initialize(FlutterLocalNotificationsPlugin());

    expect(created(), isEmpty);
  });
}
