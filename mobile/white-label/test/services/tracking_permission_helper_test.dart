import 'package:app_tracking_transparency/app_tracking_transparency.dart';
import 'package:facebook_app_events/facebook_app_events.dart' show channelName;
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/services/tracking_permission_helper.dart';
import 'package:syriapharmacy/services/tracking_startup.dart';

/// The helper drives two plugins: the ATT prompt and the Facebook SDK's
/// advertiser switch. Both channels are faked here; nothing reaches a device.
///
/// What the build says (the manifest's `advertiser_id_collection`, via
/// META_ADVERTISER_ID_ENABLED) must reach the Facebook SDK unchanged: the prompt
/// can only narrow it, never widen it, and Android (no prompt) is not touched.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const attChannel = MethodChannel('app_tracking_transparency');
  const fbChannel = MethodChannel(channelName);
  final messenger =
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;

  final attCalls = <String>[];
  final fbCalls = <MethodCall>[];

  /// A fake ATT plugin: [before] is the status the device reports, [answer]
  /// the status after the user answered the prompt. (The Dart side maps the
  /// returned int onto TrackingStatus.values.)
  void fakePlugins({
    TrackingStatus before = TrackingStatus.notDetermined,
    TrackingStatus answer = TrackingStatus.authorized,
  }) {
    attCalls.clear();
    fbCalls.clear();
    messenger.setMockMethodCallHandler(attChannel, (call) async {
      attCalls.add(call.method);
      switch (call.method) {
        case 'getTrackingAuthorizationStatus':
          return before.index;
        case 'requestTrackingAuthorization':
          return answer.index;
      }
      return null;
    });
    messenger.setMockMethodCallHandler(fbChannel, (call) async {
      fbCalls.add(call);
      return null;
    });
  }

  tearDown(() {
    debugDefaultTargetPlatformOverride = null;
    messenger.setMockMethodCallHandler(attChannel, null);
    messenger.setMockMethodCallHandler(fbChannel, null);
  });

  Future<TrackingStatus> run(
    CapabilityGates gates,
    TargetPlatform platform,
  ) {
    // The ATT plugin reads defaultTargetPlatform itself.
    debugDefaultTargetPlatformOverride = platform;
    return TrackingPermissionHelper.requestTrackingPermission(
        gates: gates, platform: platform);
  }

  Map<Object?, Object?> onlyFacebookCall() {
    expect(fbCalls, hasLength(1), reason: 'exactly one Facebook SDK call');
    expect(fbCalls.single.method, 'setAdvertiserTracking');
    return fbCalls.single.arguments as Map<Object?, Object?>;
  }

  group('the manifest advertiser_id_collection reaches the SDK unchanged', () {
    test('iOS, consent given, advertiser id OFF: collection stays off',
        () async {
      fakePlugins();
      await run(
          const CapabilityGates(
              attRequestEnabled: true, metaTrackingEnabled: true),
          TargetPlatform.iOS);
      // The finding: collectId used to default to true here, which switched
      // collection ON in a build whose manifest says off.
      expect(onlyFacebookCall(), {'enabled': false, 'collectId': false});
    });

    test('iOS, consent given, advertiser id ON: tracking and collection on',
        () async {
      fakePlugins();
      await run(
          const CapabilityGates(
              attRequestEnabled: true,
              metaTrackingEnabled: true,
              metaAdvertiserIdEnabled: true),
          TargetPlatform.iOS);
      expect(onlyFacebookCall(), {'enabled': true, 'collectId': true});
    });

    test('iOS, consent refused, advertiser id ON: tracking off, id as built',
        () async {
      fakePlugins(answer: TrackingStatus.denied);
      await run(
          const CapabilityGates(
              attRequestEnabled: true,
              metaTrackingEnabled: true,
              metaAdvertiserIdEnabled: true),
          TargetPlatform.iOS);
      // enabled=false wins natively (enabled && collectId), so nothing is
      // collected; collectId still reports what the build says.
      expect(onlyFacebookCall(), {'enabled': false, 'collectId': true});
    });

    test('iOS, consent decided on an earlier launch: no second prompt',
        () async {
      fakePlugins(before: TrackingStatus.authorized);
      await run(
          const CapabilityGates(
              attRequestEnabled: true,
              metaTrackingEnabled: true,
              metaAdvertiserIdEnabled: true),
          TargetPlatform.iOS);
      expect(attCalls, ['getTrackingAuthorizationStatus']);
      expect(onlyFacebookCall(), {'enabled': true, 'collectId': true});
    });
  });

  group('Android is left to the manifest', () {
    for (final adId in [false, true]) {
      for (final meta in [false, true]) {
        test('advertiser id=$adId meta=$meta: no plugin is called', () async {
          fakePlugins();
          final status = await run(
              CapabilityGates(
                  attRequestEnabled: true,
                  metaTrackingEnabled: meta,
                  metaAdvertiserIdEnabled: adId),
              TargetPlatform.android);
          expect(status, TrackingStatus.notSupported);
          expect(attCalls, isEmpty, reason: 'no ATT plugin call off iOS');
          // The finding: setAdvertiserTracking(enabled: false) used to run
          // here and switch off a manifest advertiser_id_collection=true.
          expect(fbCalls, isEmpty, reason: 'the manifest value is not touched');
        });
      }
    }
  });

  group('Meta tracking gates the Facebook call', () {
    test('iOS, consent given, META_TRACKING_ENABLED off: SDK untouched',
        () async {
      fakePlugins();
      final status = await run(
          const CapabilityGates(
              attRequestEnabled: true, metaAdvertiserIdEnabled: true),
          TargetPlatform.iOS);
      expect(status, TrackingStatus.authorized,
          reason: 'the prompt itself still runs');
      expect(attCalls, contains('requestTrackingAuthorization'));
      expect(fbCalls, isEmpty);
    });
  });

  group('the prompt needs ATT_REQUEST_ENABLED', () {
    test('iOS, ATT off: neither plugin is called', () async {
      fakePlugins();
      await run(
          const CapabilityGates(
              metaTrackingEnabled: true, metaAdvertiserIdEnabled: true),
          TargetPlatform.iOS);
      expect(attCalls, isEmpty);
      expect(fbCalls, isEmpty);
    });
  });

  // Every combination, against an expectation written out independently of the
  // helper (not a copy of its code path).
  group('all combinations', () {
    final answers = <TrackingStatus>[
      TrackingStatus.authorized,
      TrackingStatus.denied,
    ];
    for (final platform in [TargetPlatform.iOS, TargetPlatform.android]) {
      for (final att in [false, true]) {
        for (final adId in [false, true]) {
          for (final meta in [false, true]) {
            for (final answer in answers) {
              final name = '$platform att=$att advertiserId=$adId meta=$meta '
                  'user=${answer.name}';
              test(name, () async {
                fakePlugins(answer: answer);
                await run(
                    CapabilityGates(
                        attRequestEnabled: att,
                        metaTrackingEnabled: meta,
                        metaAdvertiserIdEnabled: adId),
                    platform);

                final prompts = platform == TargetPlatform.iOS && att;
                expect(
                    attCalls,
                    prompts
                        ? [
                            'getTrackingAuthorizationStatus',
                            'requestTrackingAuthorization'
                          ]
                        : isEmpty);

                if (!(prompts && meta)) {
                  expect(fbCalls, isEmpty);
                  return;
                }
                final consent = answer == TrackingStatus.authorized;
                expect(onlyFacebookCall(),
                    {'enabled': consent && adId, 'collectId': adId});
              });
            }
          }
        }
      }
    }
  });

  test('through startTrackingServices, as main() runs it', () async {
    fakePlugins();
    const gates = CapabilityGates(
        attRequestEnabled: true,
        metaTrackingEnabled: true,
        metaAdvertiserIdEnabled: false);
    debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
    await startTrackingServices(
      gates: gates,
      startMetaTracking: () async {},
      requestTrackingPermission: () async {
        await TrackingPermissionHelper.requestTrackingPermission(gates: gates);
      },
    );
    expect(onlyFacebookCall(), {'enabled': false, 'collectId': false});
  });

  test('a plugin failure is reported as "not determined", never thrown',
      () async {
    messenger.setMockMethodCallHandler(attChannel, (call) async {
      throw PlatformException(code: 'boom');
    });
    expect(
        await run(
            const CapabilityGates(attRequestEnabled: true), TargetPlatform.iOS),
        TrackingStatus.notDetermined);
  });
}
