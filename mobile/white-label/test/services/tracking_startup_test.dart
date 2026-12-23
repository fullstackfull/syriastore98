import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/services/tracking_startup.dart';

void main() {
  Future<List<String>> run(CapabilityGates gates) async {
    final steps = <String>[];
    await startTrackingServices(
      gates: gates,
      startMetaTracking: () async => steps.add('meta'),
      requestTrackingPermission: () async => steps.add('att'),
    );
    return steps;
  }

  test('a template build starts nothing and asks for nothing', () async {
    expect(await run(const CapabilityGates()), isEmpty);
    expect(await run(CapabilityGates.fromBuild()), isEmpty);
  });

  test('the ATT prompt needs ATT_REQUEST_ENABLED, not Meta tracking', () async {
    expect(
        await run(const CapabilityGates(metaTrackingEnabled: true)), ['meta']);
    expect(await run(const CapabilityGates(attRequestEnabled: true)), ['att']);
  });

  test('both on: Meta first, then the prompt', () async {
    expect(
        await run(const CapabilityGates(
            metaTrackingEnabled: true, attRequestEnabled: true)),
        ['meta', 'att']);
  });
}
