import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/features/splash/controllers/splash_controller.dart';
import 'package:syriapharmacy/push_notification/notification_helper.dart';

/// Session 11, Task E. Two defects on the foreground-push path, both of which
/// a reader walks straight past.
///
/// 1. The guard that decides whether a push also posts a **visible**
///    notification read
///    `type != 'maintenance_mode' || type != 'product_restock_update'`.
///    No value can be equal to both, so that condition is true for every
///    push — the `&&` it wanted. A maintenance push therefore both switched
///    the app to the maintenance screen and posted a tray notification, and a
///    restock push both opened its bottom sheet and posted one.
/// 2. `SplashController._startTimer` armed a `Timer.periodic` and kept no
///    reference to it. `initConfig` calls it whenever the shop is in
///    scheduled maintenance, and `initConfig` runs on every launch, on every
///    foreground push and from the splash screen — so the timers accumulated,
///    each firing every 30 seconds for the life of the process, and none of
///    them could be cancelled.
void main() {
  // The controller's constructor reads SharedPreferences, which needs the
  // binding and a mock channel.
  TestWidgetsFlutterBinding.ensureInitialized();
  SharedPreferences.setMockInitialValues(<String, Object>{});

  group('which pushes post a visible notification', () {
    test('an ordinary push does', () {
      for (final type in <String?>[
        null,
        '',
        'order',
        'wallet',
        'chatting',
        'notification',
        'something_new',
      ]) {
        expect(pushPostsVisibleNotification(type), isTrue, reason: '$type');
      }
    });

    test('the two the app handles itself do not', () {
      // Both are handled in-app in the same callback: maintenance_mode
      // switches the route, product_restock_update opens a bottom sheet.
      // Posting a tray notification as well is the duplicate the `||` caused.
      expect(pushPostsVisibleNotification('maintenance_mode'), isFalse);
      expect(pushPostsVisibleNotification('product_restock_update'), isFalse);
    });
  });

  group('the maintenance countdown', () {
    /// The controller's constructor kicks off asynchronous preference reads
    /// that end in `notifyListeners`; let them finish before disposing, or
    /// the disposal assertion fires for an unrelated reason.
    Future<SplashController> fresh() async {
      final controller = SplashController(splashServiceInterface: null);
      await Future<void>.delayed(Duration.zero);
      return controller;
    }

    test('arms one timer, not one per call, and can be cancelled', () async {
      final controller = await fresh();
      final future = DateTime.now().add(const Duration(hours: 1));

      expect(controller.maintenanceCountdownActive, isFalse);
      controller.startMaintenanceCountdown(future);
      expect(controller.maintenanceCountdownActive, isTrue);
      controller.startMaintenanceCountdown(future);
      controller.startMaintenanceCountdown(future);
      expect(controller.maintenanceCountdownActive, isTrue,
          reason: 'three calls, one timer');

      controller.dispose();
      expect(controller.maintenanceCountdownActive, isFalse,
          reason: 'a periodic timer nobody holds fires for the life of the '
              'process; disposing the controller must stop it');
      await Future<void>.delayed(Duration.zero);
    });

    test('a time already past arms nothing', () async {
      final controller = await fresh();
      controller.startMaintenanceCountdown(
          DateTime.now().subtract(const Duration(days: 1)));
      expect(controller.maintenanceCountdownActive, isFalse,
          reason: 'the moment has passed; there is nothing to wait for');
      controller.dispose();
      await Future<void>.delayed(Duration.zero);
    });
  });
}
