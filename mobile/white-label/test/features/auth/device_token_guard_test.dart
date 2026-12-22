import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/auth/controllers/auth_controller.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository.dart';
import 'package:syriapharmacy/features/auth/domain/services/auth_service_interface.dart';
import 'package:syriapharmacy/main.dart' show navigatorKey;
import 'package:syriapharmacy/utill/app_constants.dart';

import '../../helpers/fake_network.dart';

/// D-023: with Firebase unconfigured (or no token obtainable) registering the
/// device token is a silent "not available", never a thrown `no-app` that the
/// shopper sees as "Unexpected error occured" on every launch.
class _Gateway implements PushGateway {
  _Gateway({this.available = false, this.token});
  final bool available;
  final String? token;
  final topics = <String?>[];

  @override
  bool get isAvailable => available;

  @override
  Future<String?> deviceToken() async => available ? token : null;

  @override
  Future<bool> subscribeToTopic(String? topic) async {
    topics.add(topic);
    return available;
  }

  @override
  Future<bool> unsubscribeFromTopic(String? topic) async => available;

  @override
  Future<int> subscribeToTopics(Iterable<String?> t) async {
    topics.addAll(t);
    return available ? t.length : 0;
  }
}

/// Never answers: stands for FCM being unreachable (no network, no Play
/// services), where the SDK's topic call can stay pending for a long time.
class _HangingTopicGateway extends _Gateway {
  _HangingTopicGateway() : super(available: true, token: 'device-token');

  @override
  Future<bool> subscribeToTopic(String? topic) {
    topics.add(topic);
    return Completer<bool>().future;
  }
}

/// A gateway that violates its "never throws" contract.
class _ThrowingTopicGateway extends _Gateway {
  _ThrowingTopicGateway() : super(available: true, token: 'device-token');

  @override
  Future<bool> subscribeToTopic(String? topic) async {
    topics.add(topic);
    throw StateError('fcm unreachable');
  }
}

class _GuestService implements AuthServiceInterface {
  @override
  String? getGuestIdToken() => 'guest-1';

  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

Future<({AuthRepository repo, FakeNetwork net})> _make() async {
  SharedPreferences.setMockInitialValues({});
  final prefs = await SharedPreferences.getInstance();
  final net = FakeNetwork();
  final client = DioClient(
    'https://shop.test',
    Dio()..httpClientAdapter = net,
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: prefs,
  );
  return (
    repo: AuthRepository(
      dioClient: client,
      sharedPreferences: prefs,
      sessionTeardown:
          SessionTeardown(dioClient: client, sharedPreferences: prefs),
    ),
    net: net
  );
}

void main() {
  tearDown(PushGateways.reset);

  test(
      'without Firebase nothing is requested and the answer is the silent code',
      () async {
    final gateway = _Gateway(available: false);
    PushGateways.current = gateway;
    final t = await _make();

    final result = await t.repo.updateDeviceToken();

    expect(result.isSuccess, isFalse);
    expect(result.error, kPushUnavailable);
    expect(t.net.requests, isEmpty, reason: 'no token, no request');
    expect(gateway.topics, isEmpty);
  });

  test('Firebase ready but no token yet (APNs): the same silent answer',
      () async {
    PushGateways.current = _Gateway(available: true, token: null);
    final t = await _make();
    final result = await t.repo.updateDeviceToken();
    expect(result.error, kPushUnavailable);
    expect(
        t.net.requests.where((r) => r.path == AppConstants.tokenUri), isEmpty);
  });

  for (final entry in <String, PushGateway Function()>{
    'hangs': _HangingTopicGateway.new,
    'throws': _ThrowingTopicGateway.new,
  }.entries) {
    testWidgets(
        'the token is posted without depending on a topic subscription that '
        '${entry.key}', (tester) async {
      final gateway = entry.value() as _Gateway;
      PushGateways.current = gateway;
      // The repository reads the guest id through the app's navigator context.
      await tester.pumpWidget(ChangeNotifierProvider<AuthController>(
        create: (_) => AuthController(authServiceInterface: _GuestService()),
        child: MaterialApp(
            navigatorKey: navigatorKey, home: const SizedBox.shrink()),
      ));

      await tester.runAsync(() async {
        final t = await _make();

        final result = await t.repo.updateDeviceToken().timeout(
            const Duration(seconds: 5),
            onTimeout: () => throw StateError(
                'updateDeviceToken waited for the topic subscription'));
        await Future<void>.delayed(Duration.zero);

        expect(result.isSuccess, isTrue);
        final posts =
            t.net.requests.where((r) => r.path == AppConstants.tokenUri);
        expect(posts, hasLength(1), reason: 'the token is registered');
        expect(gateway.topics, [AppConstants.topic],
            reason: 'the subscription is still started');
      });
    });
  }
}
