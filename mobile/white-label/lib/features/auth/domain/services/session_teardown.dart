import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// "The signed-in session has ended" (logout, 401, a deleted account; the
/// block push too, in every build since C-0048). Controllers that hold the previous user's data listen to this and
/// forget it; see `SessionResetListener`.
class SessionEvents {
  final StreamController<void> _controller =
      StreamController<void>.broadcast(sync: true);

  Stream<void> get ended => _controller.stream;

  void notifyEnded() {
    if (!_controller.isClosed) _controller.add(null);
  }
}

/// Everything that must stop belonging to the previous user when a session
/// ends, in the order that matters:
///
/// 1. credentials and identity first - the bearer token held by [DioClient]
///    (headers and field), the stored login token, the account id and the
///    guest id, so no request sent from this point on can carry them and
///    nothing can decide that this session's local data belongs to the next
///    one (OI-067);
/// 2. cached responses - the client's memory/disk caches and in-flight
///    requests (inside [DioClient.clearSession]) and the local database rows
///    that are not public ([clearLocalCache]);
/// 3. a notification, so in-memory controller state is reset too.
///
/// Every step after the first is best effort: a failing database must not
/// leave the token in place, and must not stop the notification.
class SessionTeardown {
  SessionTeardown({
    required this.dioClient,
    required this.sharedPreferences,
    this.clearLocalCache,
    this.releaseScopedStores,
    this.releaseSessionTopics,
    SessionEvents? events,
  }) : events = events ?? SessionEvents();

  final DioClient? dioClient;
  final SharedPreferences? sharedPreferences;
  final Future<void> Function()? clearLocalCache;

  /// Ends the previous user's access to local stores that are scoped to them
  /// rather than cached from the server.
  ///
  /// **No store needs it today**: the one that did belonged to the Health
  /// Tools module, retired by D-044, and `di_container.dart` leaves this
  /// unset. The hook stays because the guarantee is the hard part and the
  /// next account-scoped store will need it: it is called early and its
  /// synchronous part matters — it must invalidate the handles the previous
  /// session is holding before anything here awaits, so a login that begins
  /// during a logout cannot reach them. Unlike [clearLocalCache] it is
  /// expected to **delete nothing**: a person's own records are still theirs
  /// when they sign back in. The ordering is pinned by
  /// `test/session_teardown_test.dart`.
  final Future<void> Function()? releaseScopedStores;

  /// Unsubscribes the device from the push topics this session subscribed to
  /// on the person's behalf — their restock list (OI-034).
  ///
  /// Not the merchant's broadcast topics: every install has those and they
  /// outlive a logout. Only what the session recorded is released.
  final Future<void> Function()? releaseSessionTopics;

  final SessionEvents events;

  /// Whether anyone is signed in: a bearer token in the client or in storage.
  bool get _wasSignedIn =>
      (dioClient?.token?.isNotEmpty ?? false) ||
      (sharedPreferences?.getString(AppConstants.userLoginToken)?.isNotEmpty ??
          false);

  Future<void> run() async {
    // The 401 handler runs for every unauthorised answer, including a failed
    // login by a guest. Nobody to sign out then: keep the legacy behaviour
    // (forget the guest id) and leave the guest's caches and screens alone.
    if (!_wasSignedIn) {
      await sharedPreferences?.remove(AppConstants.userLoginToken);
      await sharedPreferences?.remove(AppConstants.guestId);
      return;
    }

    dioClient?.clearSession();

    // Before the first await below: the scoped stores' handles must stop
    // working now, not when this future completes.
    final releasing = releaseScopedStores?.call();

    await sharedPreferences?.remove(AppConstants.userLoginToken);
    await sharedPreferences?.remove(AppConstants.userId);
    await sharedPreferences?.remove(AppConstants.guestId);

    try {
      await releasing;
    } catch (error) {
      debugPrint(
          'session teardown: scoped stores not closed (${error.runtimeType})');
    }

    try {
      await releaseSessionTopics?.call();
    } catch (error) {
      debugPrint(
          'session teardown: topics not released (${error.runtimeType})');
    }

    try {
      await clearLocalCache?.call();
    } catch (error) {
      // Only the type: database errors can quote row contents.
      debugPrint(
          'session teardown: local cache not cleared (${error.runtimeType})');
    }
    events.notifyEnded();
  }
}
