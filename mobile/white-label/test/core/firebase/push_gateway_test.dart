import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/firebase/firebase_runtime.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart';

class _FakeMessaging implements MessagingClient {
  final calls = <String>[];
  String? token = 'token-1';
  Object? failWith;

  @override
  Future<String?> getToken() async {
    calls.add('getToken');
    if (failWith != null) throw failWith!;
    return token;
  }

  @override
  Future<void> subscribeToTopic(String topic) async {
    calls.add('subscribe:$topic');
    if (failWith != null) throw failWith!;
  }

  @override
  Future<void> unsubscribeFromTopic(String topic) async {
    calls.add('unsubscribe:$topic');
    if (failWith != null) throw failWith!;
  }
}

void main() {
  late _FakeMessaging client;
  var ready = false;
  late FirebasePushGateway gateway;

  setUp(() {
    client = _FakeMessaging();
    ready = false;
    gateway = FirebasePushGateway(client: client, isReady: () => ready);
  });

  group('Firebase unconfigured (nothing is called, nothing throws)', () {
    test('there is no token and subscriptions report false', () async {
      expect(gateway.isAvailable, isFalse);
      expect(await gateway.deviceToken(), isNull);
      expect(await gateway.subscribeToTopic('news'), isFalse);
      expect(await gateway.unsubscribeFromTopic('news'), isFalse);
      expect(await gateway.subscribeToTopics(['a', 'b']), 0);
      expect(client.calls, isEmpty);
    });
  });

  group('Firebase ready', () {
    setUp(() => ready = true);

    test('forwards the token and the subscriptions', () async {
      expect(gateway.isAvailable, isTrue);
      expect(await gateway.deviceToken(), 'token-1');
      expect(await gateway.subscribeToTopic('shop_news'), isTrue);
      expect(await gateway.unsubscribeFromTopic('shop_news'), isTrue);
      expect(client.calls,
          ['getToken', 'subscribe:shop_news', 'unsubscribe:shop_news']);
    });

    test('a topic outside the FCM grammar is refused before the SDK sees it',
        () async {
      for (final bad in ['', ' ', 'has space', 'a/b', 'x' * 901, '/topics/x']) {
        expect(await gateway.subscribeToTopic(bad), isFalse, reason: '"$bad"');
      }
      expect(await gateway.subscribeToTopic(null), isFalse);
      expect(client.calls, isEmpty);
    });

    test('an SDK failure is a false / null, never an exception', () async {
      client.failWith = StateError('apns-token-not-set');
      expect(await gateway.deviceToken(), isNull);
      expect(await gateway.subscribeToTopic('news'), isFalse);
      expect(await gateway.unsubscribeFromTopic('news'), isFalse);
    });

    test('subscribeToTopics counts the ones that worked and skips bad ones',
        () async {
      expect(await gateway.subscribeToTopics(['a', null, 'b c', 'd']), 2);
      expect(client.calls, ['subscribe:a', 'subscribe:d']);
    });

    test('an empty token from the SDK is no token', () async {
      client.token = '';
      expect(await gateway.deviceToken(), isNull);
    });
  });

  test('the process-wide gateway can be replaced and restored', () {
    final before = PushGateways.current;
    final fake = FirebasePushGateway(client: client, isReady: () => true);
    PushGateways.current = fake;
    expect(identical(PushGateways.current, fake), isTrue);
    PushGateways.reset();
    expect(identical(PushGateways.current, fake), isFalse);
    expect(PushGateways.current.runtimeType, before.runtimeType);
  });

  group('FirebaseRuntime', () {
    tearDown(FirebaseRuntime.reset);

    test('starts pending, which is not ready', () {
      FirebaseRuntime.reset();
      expect(FirebaseRuntime.status, FirebaseStatus.pending);
      expect(FirebaseRuntime.isReady, isFalse);
    });

    test('only "ready" is ready; unconfigured and failed are not', () {
      FirebaseRuntime.update(FirebaseStatus.ready);
      expect(FirebaseRuntime.isReady, isTrue);
      FirebaseRuntime.update(FirebaseStatus.unconfigured);
      expect(FirebaseRuntime.isReady, isFalse);
      FirebaseRuntime.update(FirebaseStatus.failed);
      expect(FirebaseRuntime.isReady, isFalse);
    });

    test('the default gateway follows the runtime status', () async {
      final live = FirebasePushGateway(client: client);
      FirebaseRuntime.update(FirebaseStatus.unconfigured);
      expect(live.isAvailable, isFalse);
      FirebaseRuntime.update(FirebaseStatus.ready);
      expect(live.isAvailable, isTrue);
    });
  });
}
