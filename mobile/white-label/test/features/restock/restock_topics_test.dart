import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/firebase/push_gateway.dart';
import 'package:syriapharmacy/features/restock/controllers/restock_controller.dart';
import 'package:syriapharmacy/features/restock/domain/models/restock_product_model.dart';
import 'package:syriapharmacy/features/restock/domain/services/restock_service_interface.dart';

class _Gateway implements PushGateway {
  final topics = <String?>[];
  @override
  bool get isAvailable => false;
  @override
  Future<String?> deviceToken() async => null;
  @override
  Future<bool> subscribeToTopic(String? topic) async {
    topics.add(topic);
    return false;
  }

  @override
  Future<bool> unsubscribeFromTopic(String? topic) async => false;
  @override
  Future<int> subscribeToTopics(Iterable<String?> t) async {
    topics.addAll(t);
    return 0;
  }
}

class _NoService implements RestockServiceInterface {
  @override
  dynamic noSuchMethod(Invocation invocation) => throw UnimplementedError();
}

void main() {
  tearDown(PushGateways.reset);

  test(
      'the restock topics go through the gateway and never throw without Firebase',
      () async {
    final gateway = _Gateway();
    PushGateways.current = gateway;
    final controller = RestockController(restockServiceInterface: _NoService());

    // A product without an fcm_topic used to hit a null-bang inside a loop.
    controller
        .subscribeTopic([Data(fcmTopic: 'restock_1'), Data(fcmTopic: null)]);
    await Future<void>.delayed(Duration.zero);

    expect(gateway.topics, ['restock_1', null]);
  });
}
