import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart';

/// The push topics **this session** subscribed the device to (OI-034).
///
/// Two of the app's subscriptions belong to a person rather than to the
/// install: one per product on their restock list, and one more when they ask
/// to be told about a cart item. `unsubscribeFromTopic` has been on the
/// gateway from the start and was called from nowhere, so those subscriptions
/// outlived the session — after a logout, and after somebody else signed in
/// on the same phone, "the thing you wanted is back in stock" kept arriving.
/// One person's wish list, announced to whoever is holding the device.
///
/// The merchant's own broadcast topics are a different thing: every install
/// gets them and they must survive a logout. They go through [PushGateway]
/// directly and are never recorded here — only what is recorded is released.
///
/// The record is on the device, so a process that dies before the logout does
/// not orphan a subscription: the next session releases it.
class SessionTopicRegistry {
  SessionTopicRegistry({
    required SharedPreferences preferences,
    required PushGateway gateway,
  })  : _preferences = preferences,
        _gateway = gateway;

  final SharedPreferences _preferences;
  final PushGateway _gateway;

  /// Topic names are not secret and are not somebody's identity: they are the
  /// backend's own product keys.
  static const String preferenceKey = 'push_session_topics_v1';

  /// What this device is subscribed to on this session's behalf.
  List<String> get remembered =>
      _preferences.getStringList(preferenceKey) ?? const <String>[];

  /// Subscribes to each topic and records the ones that took, so the session
  /// ending can undo exactly them. Returns how many succeeded.
  ///
  /// A topic the gateway refuses — null, malformed, or Firebase unconfigured —
  /// is not recorded: a row that can never be released is worse than none.
  Future<int> subscribe(Iterable<String?> topics) async {
    final recorded = <String>[...remembered];
    var done = 0;
    for (final topic in topics) {
      if (!await _gateway.subscribeToTopic(topic)) continue;
      done++;
      if (!recorded.contains(topic)) recorded.add(topic!);
    }
    if (done > 0) await _preferences.setStringList(preferenceKey, recorded);
    return done;
  }

  /// Unsubscribes everything this session subscribed to. Returns how many
  /// were released.
  ///
  /// A topic whose unsubscribe fails **stays recorded**: the device is still
  /// subscribed to it, so the next logout or the next start-up tries again.
  /// Forgetting it would leave the leak with nothing pointing at it.
  Future<int> releaseAll() async {
    final topics = remembered;
    if (topics.isEmpty) return 0;
    final failed = <String>[];
    var released = 0;
    for (final topic in topics) {
      if (await _gateway.unsubscribeFromTopic(topic)) {
        released++;
      } else {
        failed.add(topic);
      }
    }
    if (failed.isEmpty) {
      await _preferences.remove(preferenceKey);
    } else {
      await _preferences.setStringList(preferenceKey, failed);
      debugPrint('push: ${failed.length} topic(s) still subscribed');
    }
    return released;
  }
}

/// The process-wide registry, like [PushGateways]: the controllers that
/// subscribe a person's own topics reach it without a constructor change, and
/// a test replaces it.
///
/// Unconfigured — before `di_container` has run, or in a test that does not
/// care — [current] is null and the call sites subscribe through the gateway
/// as they always did. That is the pre-existing behaviour, not a new silent
/// failure; the wiring is asserted by a ratchet test.
abstract final class SessionTopics {
  static SessionTopicRegistry? current;

  static void reset() => current = null;
}
