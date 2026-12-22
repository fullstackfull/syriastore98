import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart';
import 'package:syriapharmacy/core/firebase/session_topics.dart';
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// OI-034. A signed-in shopper subscribes the **device** to a push topic per
/// product they want restocked, and to one more when they ask to be told about
/// a cart item. `unsubscribeFromTopic` existed on the gateway from the start
/// and was called from nowhere in `lib/`, so those subscriptions outlived the
/// session: after a logout, and after somebody else signed in on the same
/// phone, "the thing you wanted is back in stock" kept arriving — one
/// person's wish list announced to whoever was holding the device.
///
/// The merchant's own topics (the broadcast every install gets) are a
/// different thing and must survive a logout, so only what a session
/// subscribed to is recorded and released.
class _Messaging implements MessagingClient {
  final List<String> subscribed = <String>[];
  final List<String> unsubscribed = <String>[];
  Set<String> failOn = <String>{};

  @override
  Future<String?> getToken() async => 'token';

  @override
  Future<void> subscribeToTopic(String topic) async => subscribed.add(topic);

  @override
  Future<void> unsubscribeFromTopic(String topic) async {
    if (failOn.contains(topic)) throw StateError('no network');
    unsubscribed.add(topic);
  }
}

void main() {
  late _Messaging messaging;
  late SharedPreferences prefs;

  Future<SessionTopicRegistry> registry(
      {Map<String, Object> device = const <String, Object>{}}) async {
    SharedPreferences.setMockInitialValues(Map<String, Object>.of(device));
    prefs = await SharedPreferences.getInstance();
    return SessionTopicRegistry(
      preferences: prefs,
      gateway: FirebasePushGateway(client: messaging, isReady: () => true),
    );
  }

  setUp(() => messaging = _Messaging());

  group('what a session subscribed to', () {
    test('is subscribed and recorded', () async {
      final r = await registry();
      final done = await r.subscribe(<String?>['restock-1', 'restock-2']);

      expect(done, 2);
      expect(messaging.subscribed, <String>['restock-1', 'restock-2']);
      expect(r.remembered, <String>['restock-1', 'restock-2']);
    });

    test('is released when the session ends, and only that', () async {
      final r = await registry();
      await r.subscribe(<String?>['restock-1', 'restock-2']);
      // The merchant's broadcast topic goes through the gateway directly and
      // is never recorded here, so it must not be released.
      await FirebasePushGateway(client: messaging, isReady: () => true)
          .subscribeToTopic('all_customer');

      final released = await r.releaseAll();

      expect(released, 2);
      expect(
          messaging.unsubscribed..sort(), <String>['restock-1', 'restock-2']);
      expect(messaging.unsubscribed, isNot(contains('all_customer')));
      expect(r.remembered, isEmpty, reason: 'nothing left to release twice');
    });

    test('a topic is recorded once, however often it is subscribed', () async {
      final r = await registry();
      await r.subscribe(<String?>['restock-1']);
      await r.subscribe(<String?>['restock-1']);
      expect(r.remembered, <String>['restock-1']);
    });

    test('nothing invalid is recorded', () async {
      // The gateway refuses a null or malformed topic; recording one would
      // leave a row that can never be released.
      final r = await registry();
      final done = await r.subscribe(<String?>[null, '', 'has spaces', 'ok']);
      expect(done, 1);
      expect(r.remembered, <String>['ok']);
    });
  });

  group('across a restart', () {
    test('the record survives, so a crash does not orphan a subscription',
        () async {
      final first = await registry();
      await first.subscribe(<String?>['restock-1']);
      final carried = <String, Object>{
        for (final key in prefs.getKeys()) key: prefs.get(key)!,
      };

      // The process dies before the logout; the app starts again.
      final second = await registry(device: carried);
      expect(second.remembered, <String>['restock-1']);
      expect(await second.releaseAll(), 1);
      expect(messaging.unsubscribed, <String>['restock-1']);
    });

    test('a fresh install has nothing to release', () async {
      final r = await registry();
      expect(r.remembered, isEmpty);
      expect(await r.releaseAll(), 0);
      expect(messaging.unsubscribed, isEmpty);
    });
  });

  group('when Firebase will not cooperate', () {
    test('one failure does not strand the others', () async {
      final r = await registry();
      await r.subscribe(<String?>['restock-1', 'restock-2', 'restock-3']);
      messaging.failOn = <String>{'restock-2'};

      final released = await r.releaseAll();

      expect(released, 2);
      expect(
          messaging.unsubscribed..sort(), <String>['restock-1', 'restock-3']);
      // The one that failed stays recorded: the device is still subscribed to
      // it, so the next logout — or the next start-up — tries again. Dropping
      // it would mean the leak lives on with nothing left pointing at it.
      expect(r.remembered, <String>['restock-2']);
    });

    test('with Firebase unconfigured nothing is recorded or released',
        () async {
      SharedPreferences.setMockInitialValues(<String, Object>{});
      final prefs = await SharedPreferences.getInstance();
      final r = SessionTopicRegistry(
        preferences: prefs,
        gateway: FirebasePushGateway(client: messaging, isReady: () => false),
      );
      expect(await r.subscribe(<String?>['restock-1']), 0);
      expect(r.remembered, isEmpty);
      expect(await r.releaseAll(), 0);
    });
  });

  group('through the real session teardown', () {
    test('a logout unsubscribes the restock topics and nothing else', () async {
      SharedPreferences.setMockInitialValues(<String, Object>{
        AppConstants.userLoginToken: 'a-token',
        AppConstants.userId: '4213',
      });
      final prefs = await SharedPreferences.getInstance();
      final gateway =
          FirebasePushGateway(client: messaging, isReady: () => true);
      final topics = SessionTopicRegistry(preferences: prefs, gateway: gateway);

      // The merchant's broadcast topic, as the splash screen subscribes it.
      await gateway.subscribeToTopic('all_customer');
      // The signed-in person's own restock list.
      await topics.subscribe(<String?>['restock-9', 'restock-10']);

      await SessionTeardown(
        // No client here: the token in storage is enough to make this a real
        // sign-out, and the transport is somebody else's test.
        dioClient: null,
        sharedPreferences: prefs,
        releaseSessionTopics: topics.releaseAll,
        events: SessionEvents(),
      ).run();

      expect(
          messaging.unsubscribed..sort(), <String>['restock-10', 'restock-9']);
      expect(messaging.unsubscribed, isNot(contains('all_customer')),
          reason: 'the merchant broadcast belongs to the install, not the '
              'person, and must survive a logout');
      expect(topics.remembered, isEmpty);
      expect(prefs.containsKey(AppConstants.userLoginToken), isFalse);
    });

    test('the container wires the release', () {
      // Nothing else stands between a logout and the leak: one missing
      // argument in the container puts it back, and no other test would
      // notice.
      final di = File('lib/di_container.dart').readAsStringSync();
      final at = di.indexOf('SessionTeardown(');
      expect(at, greaterThan(0));
      expect(di.substring(at, di.indexOf(');', at)),
          contains('releaseSessionTopics:'));
      expect(di, contains('SessionTopics.current = '));
    });
  });
}
