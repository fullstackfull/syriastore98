import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/push_notification/block_message.dart';

/// A `block` push is the server saying this account may no longer use the app
/// (SEC-8, OI-048). Until now the branch that ended the session sat inside an
/// `if (kDebugMode)` guard, so a blocked shopper kept a usable session in every
/// released build. The handler below runs in every build and is testable
/// without Firebase, a context or a real push.
void main() {
  late List<String> steps;

  Future<BlockMessageOutcome> run(Map<String, dynamic> data,
          {bool teardownThrows = false, bool navigationThrows = false}) =>
      handleBlockMessage(
        data,
        teardown: () async {
          steps.add('teardown');
          if (teardownThrows) throw StateError('no network');
        },
        toLogin: () {
          steps.add('login');
          if (navigationThrows) throw StateError('no router');
        },
        refreshAddresses: () async => steps.add('addresses'),
      );

  setUp(() => steps = <String>[]);

  test('a block message tears the session down and sends the user to login',
      () async {
    final outcome = await run(<String, dynamic>{'type': 'block'});
    expect(outcome, BlockMessageOutcome.handled);
    expect(steps, ['teardown', 'addresses', 'login'],
        reason: 'the session ends before the shopper is moved');
  });

  test('any other message is left alone', () async {
    for (final type in <Object?>[
      'order_status',
      'referral_code_used',
      'maintenance_mode',
      '',
      null,
      42,
    ]) {
      final outcome = await run(<String, dynamic>{'type': type});
      expect(outcome, BlockMessageOutcome.notABlock, reason: '$type');
    }
    expect(steps, isEmpty);
  });

  test('the type is matched exactly, not by prefix or case', () async {
    for (final type in <String>['Block', 'BLOCK', 'blocked', 'unblock']) {
      expect(await run(<String, dynamic>{'type': type}),
          BlockMessageOutcome.notABlock,
          reason: type);
    }
    expect(steps, isEmpty);
  });

  test('the shopper is still signed out when the teardown fails', () async {
    final outcome =
        await run(<String, dynamic>{'type': 'block'}, teardownThrows: true);
    expect(outcome, BlockMessageOutcome.handledWithProblem,
        reason: 'the caller may log that a step failed');
    expect(steps, ['teardown', 'addresses', 'login'],
        reason: 'a failed cache wipe must not leave the app signed in');
  });

  test('a failing navigation is reported, not thrown at the push listener',
      () async {
    final outcome =
        await run(<String, dynamic>{'type': 'block'}, navigationThrows: true);
    expect(outcome, BlockMessageOutcome.handledWithProblem);
    expect(steps, ['teardown', 'addresses', 'login']);
  });

  test('the address refresh is optional', () async {
    final outcome = await handleBlockMessage(
      <String, dynamic>{'type': 'block'},
      teardown: () async => steps.add('teardown'),
      toLogin: () => steps.add('login'),
    );
    expect(outcome, BlockMessageOutcome.handled);
    expect(steps, ['teardown', 'login']);
  });
}
