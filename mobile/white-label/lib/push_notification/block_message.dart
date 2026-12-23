import 'package:flutter/foundation.dart';

/// What [handleBlockMessage] did with a message.
enum BlockMessageOutcome {
  /// Not a `block` message: nothing was done.
  notABlock,

  /// The session was ended and the shopper was sent to the login route.
  handled,

  /// The session was ended, but a step after it failed (the caller may log it).
  handledWithProblem,
}

/// The server's `block` push means this account may no longer use the app, so
/// the app must end the session wherever it is: clear the token, the caches and
/// the in-memory controller state, then show the login route (SEC-8, OI-048).
///
/// It lives in its own file, takes its effects as callbacks and never touches
/// Firebase, `Get.context` or `kDebugMode`, so it is the same code in a debug
/// and in a release build — the defect this replaces was exactly that the
/// branch ran only in debug builds — and so a test can drive it without a real
/// push.
///
/// Nothing is logged here: a push payload may carry personal data
/// (`.claude/rules/security.md`).
Future<BlockMessageOutcome> handleBlockMessage(
  Map<String, dynamic> data, {
  required Future<void> Function() teardown,
  required void Function() toLogin,
  Future<void> Function()? refreshAddresses,
}) async {
  if (data['type'] != 'block') return BlockMessageOutcome.notABlock;
  var problem = false;

  // The teardown first, and its failure never stops the sign-out: a shopper
  // left on a signed-in screen with a dead token is the worse outcome.
  try {
    await teardown();
  } catch (_) {
    problem = true;
  }
  try {
    await refreshAddresses?.call();
  } catch (_) {
    problem = true;
  }
  try {
    toLogin();
  } catch (_) {
    problem = true;
  }
  return problem
      ? BlockMessageOutcome.handledWithProblem
      : BlockMessageOutcome.handled;
}

/// Whether a message is the server's block notification, for the places that
/// only have to decide whether to show it.
bool isBlockMessage(Map<String, dynamic> data) => data['type'] == 'block';

@visibleForTesting
const String blockMessageType = 'block';
