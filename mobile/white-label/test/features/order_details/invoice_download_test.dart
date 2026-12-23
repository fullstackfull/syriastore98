import 'dart:io';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/order_details/controllers/order_details_controller.dart';
import 'package:syriapharmacy/features/order_details/domain/services/order_details_service_interface.dart';

/// Session 11, Task E. `getOrderInvoice` set `_isInvoiceLoading = true`,
/// notified, and then ran an unguarded sequence: a hard-coded
/// `/storage/emulated/0/Download`, `List<int>.from(response.data)`, a
/// `writeAsBytes` and an `OpenFile.open`. The first three all throw in
/// ordinary conditions —
///
/// * the public Downloads directory is not writable by an app targeting
///   API 30+ (`targetSdk = 36`, and `requestLegacyExternalStorage` is a no-op
///   there), and does not exist at all on iOS;
/// * `List<int>.from` throws a `TypeError` when dio hands back a `String`,
///   which it does for any body whose content type is not JSON.
///
/// — and nothing caught them, so `_isInvoiceLoading = false` and the final
/// `notifyListeners()` never ran. The controller is created once for the whole
/// app session (`main.dart`), so the invoice spinner stayed turning for the
/// rest of the session, on every order, and the user was never told why.
class _Invoice implements OrderDetailsServiceInterface {
  _Invoice(this._answer);
  final ApiResponseModel Function() _answer;

  @override
  Future<dynamic> getOrderInvoice(String orderID) async => _answer();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('not used by this test: ${invocation.memberName}');
}

ApiResponseModel _ok(Object? body) => ApiResponseModel.withSuccess(
      Response<dynamic>(
        requestOptions: RequestOptions(path: '/api/v1/customer/order/invoice'),
        statusCode: 200,
        data: body,
      ),
    );

void main() {
  // `Get.context` reads a GlobalKey's currentContext, which needs the binding.
  TestWidgetsFlutterBinding.ensureInitialized();

  // The controller reaches for a BuildContext only to show a snackbar, and it
  // resolves one at the moment of use; a unit test has none, and that must not
  // be what decides whether the loading flag is cleared.
  OrderDetailsController controllerFor(ApiResponseModel answer) =>
      OrderDetailsController(
          orderDetailsServiceInterface: _Invoice(() => answer));

  group('the invoice spinner always stops', () {
    test('when the response body is not bytes at all', () async {
      final c = controllerFor(_ok('<html><body>not a pdf</body></html>'));
      await c.getOrderInvoice('1001');
      expect(c.isInvoiceLoading, isFalse,
          reason: 'a body that is not bytes made List<int>.from throw, and '
              'the flag stayed true for the rest of the app session');
    });

    test('when the file cannot be written', () async {
      // Bytes that are fine; a target directory that is not. This is what
      // every Android 11+ device does with the public Downloads path.
      final c = controllerFor(_ok(<int>[0x25, 0x50, 0x44, 0x46]));
      await c.getOrderInvoice('1002');
      expect(c.isInvoiceLoading, isFalse);
    });

    test('when the request itself failed', () async {
      final c = controllerFor(ApiResponseModel.withError('no route'));
      await c.getOrderInvoice('1003');
      expect(c.isInvoiceLoading, isFalse);
    });
  });

  group('where a file is written', () {
    final source = File(
            'lib/features/order_details/controllers/order_details_controller.dart')
        .readAsStringSync();

    String bodyOf(String signature) {
      final start = source.indexOf(signature);
      expect(start, greaterThan(0), reason: 'cannot find $signature');
      final end = source.indexOf('\n  Future<', start + signature.length);
      return source.substring(start, end > start ? end : source.length);
    }

    test('the invoice directory is not a hard-coded Android system path', () {
      final body = bodyOf('Future<Directory> invoiceDirectory()');
      expect(body, isNot(contains('/storage/emulated/0')),
          reason: 'that path is unwritable on API 30+ and absent on iOS; the '
              'directory must come from path_provider');
      expect(body, contains('getApplicationDocumentsDirectory'));
    });

    /// A digital product's download goes through flutter_downloader, where
    /// `/storage/emulated/0/Download` IS the right `savedDir` on Android —
    /// `saveInPublicStorage` makes the plugin write it through MediaStore.
    /// On iOS neither applies: that directory does not exist and the flag is
    /// Android-only, and both call sites take this branch (the `isIos`
    /// parameter defaults to false and nothing passes it), so the download
    /// had no working path on iOS at all.
    test('the product download picks its directory per platform', () {
      final start = source.indexOf('void productDownload(');
      expect(start, greaterThan(0));
      final body = source.substring(start);
      final publicStorage = body.indexOf('saveInPublicStorage:');
      expect(publicStorage, greaterThan(0));
      expect(body.substring(publicStorage, publicStorage + 60),
          isNot(contains('saveInPublicStorage: true')),
          reason: 'the flag is Android-only; on iOS it is a no-op at best');
      // Every use of the Android system path — this method has more than one —
      // must sit behind a platform check. An unconditional one leaves iOS
      // with no directory to download into.
      const needle = "Directory('/storage/emulated/0/Download')";
      var at = body.indexOf(needle);
      var checked = 0;
      while (at > 0) {
        final window = body.substring(at > 400 ? at - 400 : 0, at);
        expect(window, matches(RegExp(r'Platform\.is(Android|IOS)')),
            reason: 'the use at offset $at is not behind a platform check');
        checked++;
        at = body.indexOf(needle, at + 1);
      }
      expect(checked, greaterThan(0),
          reason: 'if the path is gone entirely this loop measures nothing; '
              'the flag assertion above still covers the rest');
    });
  });

  group('the failure is reported as a failure', () {
    test('the two invoice snackbars do not both say success', () {
      final source = File(
              'lib/features/order_details/controllers/order_details_controller.dart')
          .readAsStringSync();
      final failure = source.indexOf('invoice_download_failed');
      expect(failure, greaterThan(0));
      // The snackbar type that follows the failure message, within the same
      // call: it used to be SnackBarType.success, so a failed download was
      // announced in the success colour.
      final tail = source.substring(failure, failure + 220);
      expect(tail, contains('SnackBarType.error'),
          reason: 'a failed invoice download was shown as a success');
    });
  });
}
