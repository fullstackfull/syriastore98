import 'package:firebase_messaging/firebase_messaging.dart';

import 'firebase_runtime.dart';

/// The slice of `FirebaseMessaging` the app uses, so the gateway's behaviour is
/// testable without a platform.
abstract interface class MessagingClient {
  Future<String?> getToken();
  Future<void> subscribeToTopic(String topic);
  Future<void> unsubscribeFromTopic(String topic);
}

/// The real plugin behind [MessagingClient].
class FlutterFireMessagingClient implements MessagingClient {
  const FlutterFireMessagingClient();

  @override
  Future<String?> getToken() => FirebaseMessaging.instance.getToken();

  @override
  Future<void> subscribeToTopic(String topic) =>
      FirebaseMessaging.instance.subscribeToTopic(topic);

  @override
  Future<void> unsubscribeFromTopic(String topic) =>
      FirebaseMessaging.instance.unsubscribeFromTopic(topic);
}

/// The one place the app asks Firebase Messaging for anything (D-023).
///
/// With Firebase unconfigured, or when the SDK refuses (no APNs token yet, no
/// network, a malformed topic), every call answers "no" instead of throwing, so
/// no screen shows a stack trace and no un-awaited future ends as an uncaught
/// error. The UI decides what a "no" means.
abstract interface class PushGateway {
  /// Firebase is initialised for this build.
  bool get isAvailable;

  /// The device's FCM token, or null when unavailable or not obtainable now.
  Future<String?> deviceToken();

  /// True when the subscription was made.
  Future<bool> subscribeToTopic(String? topic);
  Future<bool> unsubscribeFromTopic(String? topic);

  /// Subscribes to each valid topic; returns how many succeeded.
  Future<int> subscribeToTopics(Iterable<String?> topics);
}

class FirebasePushGateway implements PushGateway {
  FirebasePushGateway({
    MessagingClient client = const FlutterFireMessagingClient(),
    bool Function()? isReady,
  })  : _client = client,
        _isReady = isReady ?? (() => FirebaseRuntime.isReady);

  final MessagingClient _client;
  final bool Function() _isReady;

  /// The FCM topic grammar (1-900 characters).
  static final RegExp _topic = RegExp(r'^[a-zA-Z0-9\-_.~%]{1,900}$');

  @override
  bool get isAvailable => _isReady();

  @override
  Future<String?> deviceToken() async {
    if (!isAvailable) return null;
    try {
      final token = await _client.getToken();
      return token == null || token.isEmpty ? null : token;
    } catch (_) {
      return null;
    }
  }

  @override
  Future<bool> subscribeToTopic(String? topic) =>
      _topicCall(topic, _client.subscribeToTopic);

  @override
  Future<bool> unsubscribeFromTopic(String? topic) =>
      _topicCall(topic, _client.unsubscribeFromTopic);

  @override
  Future<int> subscribeToTopics(Iterable<String?> topics) async {
    var done = 0;
    for (final topic in topics) {
      if (await subscribeToTopic(topic)) done++;
    }
    return done;
  }

  Future<bool> _topicCall(
      String? topic, Future<void> Function(String topic) call) async {
    if (!isAvailable || topic == null || !_topic.hasMatch(topic)) return false;
    try {
      await call(topic);
      return true;
    } catch (_) {
      return false;
    }
  }
}

/// The process-wide gateway used by controllers and repositories. Replaced in
/// tests.
abstract final class PushGateways {
  static PushGateway current = FirebasePushGateway();

  static void reset() => current = FirebasePushGateway();
}

/// The error text `AuthRepository.updateDeviceToken` returns when there is no
/// token to register; it is not shown to the shopper.
const String kPushUnavailable = 'push_unavailable';
