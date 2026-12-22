import 'package:facebook_app_events/facebook_app_events.dart' show channelName;
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/services/meta_tracking_service.dart';

/// META_TRACKING_ENABLED is the build's opt-in: without it the service never
/// reaches the Facebook SDK, whatever the shop's configuration says.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  final calls = <String>[];

  setUp(() {
    calls.clear();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(const MethodChannel(channelName),
            (call) async {
      calls.add(call.method);
      return null;
    });
  });

  tearDown(() {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(const MethodChannel(channelName), null);
  });

  test('not opted in: initialize and every event are silent', () async {
    final service =
        MetaTrackingService.forTesting(gates: const CapabilityGates());

    expect(service.isTrackingEnabled, isFalse);
    await service.initialize();
    await service.logEvent(eventName: 'anything');
    await service.logLogin(loginMethod: 'google');
    await service.logCompleteRegistration(registrationMethod: 'phone');
    await service.logSearch(searchString: 'aspirin');

    expect(calls, isEmpty, reason: 'the Facebook SDK was never called');
  });

  test('opted in: the service starts and logs the app-open event', () async {
    final service = MetaTrackingService.forTesting(
        gates: const CapabilityGates(metaTrackingEnabled: true));

    expect(service.isTrackingEnabled, isTrue);
    await service.initialize();

    expect(calls, contains('logEvent'));
  });

  test('the template build is not opted in (singleton)', () async {
    expect(MetaTrackingService().isTrackingEnabled, isFalse);
    await MetaTrackingService().initialize();
    expect(calls, isEmpty);
  });
}
