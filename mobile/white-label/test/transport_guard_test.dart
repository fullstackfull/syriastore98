import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// Where network traffic is allowed to leave the app (API-2). Everything that
/// talks to the shop goes through DioClient, so it carries the token, the
/// identification headers, the timeouts, the logging and the TLS policy, and a
/// session end (SEC-6) can drop its caches. Repositories must not read the
/// token through `Get.context`/Provider either (that needs a mounted widget
/// tree and reaches into main.dart).
void main() {
  final sources = Directory('lib')
      .listSync(recursive: true)
      .whereType<File>()
      .where((f) => f.path.endsWith('.dart'))
      .toList();

  String code(File f) => f
      .readAsLinesSync()
      .where((l) => !l.trimLeft().startsWith('//'))
      .join('\n');

  test('no package:http request is sent directly: uploads use sendMultipart',
      () {
    for (final f in sources) {
      if (f.path.endsWith('dio/multipart_upload.dart')) continue;
      expect(RegExp(r'\b(request|req)\.send\(\)').hasMatch(code(f)), isFalse,
          reason: '${f.path} sends an http request itself; use sendMultipart');
    }
  });

  test('the only direct http.get call is the documented one', () {
    final callers = sources
        .where((f) => RegExp(r'\bhttp\.(get|post|put|delete|patch|head)\(')
            .hasMatch(code(f)))
        .map((f) => f.path)
        .toList()
      ..sort();
    expect(callers, [
      // Downloads a notification image from an arbitrary URL: deliberately NOT
      // through DioClient, which would attach the customer's bearer token.
      'lib/push_notification/notification_helper.dart',
    ]);
  });

  test('no new repository reaches into main.dart or the widget tree (ratchet)',
      () {
    // Pre-existing offenders, to be cleaned up feature by feature. The list may
    // only shrink: a repository that stops offending must be removed from it,
    // and a new one must not appear. The five upload repositories are clean.
    const known = <String>{
      'lib/features/address/domain/repositories/address_repository.dart',
      'lib/features/auth/domain/repositories/auth_repository.dart',
      'lib/features/cart/domain/repositories/cart_repository.dart',
      'lib/data/reposotories/data_sync_repo.dart', // (sic) the directory's spelling
      'lib/features/category/domain/repositories/category_repo.dart',
      'lib/features/checkout/domain/repositories/checkout_repository.dart',
      'lib/features/dynamic_theme/domain/repositories/dynamic_theme_repository.dart',
      'lib/features/onboarding/domain/repositories/onboarding_repository.dart',
      'lib/features/order/domain/repositories/order_repository.dart',
      'lib/features/order_details/domain/repositories/order_details_repository.dart',
      'lib/features/shipping/domain/repositories/shipping_repository.dart',
      'lib/features/wallet/domain/repositories/wallet_repository.dart',
    };
    final offenders = sources
        // The directories are spelled three ways in this code base.
        .where((f) => RegExp(r'/(repositories|repository|reposotories)/')
            .hasMatch(f.path))
        .where((f) {
          final text = code(f);
          return text.contains('package:syriapharmacy/main.dart') ||
              text.contains('Get.context');
        })
        .map((f) => f.path)
        .toSet();
    expect(offenders.difference(known), isEmpty,
        reason: 'new repository coupling to main.dart / Get.context');
    expect(known.difference(offenders), isEmpty,
        reason: 'fixed: remove these from the known list');
  });
}
