import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/di_container.dart' as di;
import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'package:syriapharmacy/helper/api_checker.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// A 401 is the backend saying the session is over, and `ApiChecker.checkApi`
/// is where the app acts on it.
///
/// It did so through `Provider.of<AuthController>(Get.context!)`: a
/// `GlobalKey`'s `currentContext`, dereferenced with `!`, with a provider
/// lookup on top. Both can fail — before the first frame, after the tree is
/// torn down, or in a tree that has no `AuthController` above it — and the
/// failure is a thrown error *instead of* the session ending, which is the
/// wrong way round for a security path: the token stays on the device and the
/// app goes on using it.
///
/// The teardown is a registered service (SEC-6) and needs no widget tree.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late SharedPreferences prefs;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{
      AppConstants.userLoginToken: 'a-token',
      AppConstants.userId: '4213',
    });
    prefs = await SharedPreferences.getInstance();
    if (di.sl.isRegistered<SessionTeardown>()) {
      await di.sl.unregister<SessionTeardown>();
    }
    di.sl.registerSingleton<SessionTeardown>(SessionTeardown(
      dioClient: DioClient(
        'https://api.template.invalid',
        Dio(),
        loggingInterceptor: LoggingInterceptor(),
        sharedPreferences: prefs,
      ),
      sharedPreferences: prefs,
      events: SessionEvents(),
    ));
  });

  tearDown(() async {
    if (di.sl.isRegistered<SessionTeardown>()) {
      await di.sl.unregister<SessionTeardown>();
    }
  });

  test('a 401 ends the session with no BuildContext in sight', () async {
    // There is no app and no navigator here: `Get.context` is null, which is
    // exactly the case that used to throw.
    ApiChecker.checkApi(
        ApiResponseModel.withError('Failed to load data - status code: 401'));

    // The teardown is asynchronous; let it finish.
    await Future<void>.delayed(Duration.zero);

    expect(prefs.containsKey(AppConstants.userLoginToken), isFalse,
        reason: 'the token must be gone, whatever the widget tree is doing');
    expect(prefs.containsKey(AppConstants.userId), isFalse);
  });

  test('any other error without a context is reported, not thrown', () {
    // The snackbar needs a context and there is none. Nothing to show is not
    // an error: the caller's own `notifyListeners()` runs on the next line
    // and the screen must not lose its state over a missing toast.
    expect(
        () => ApiChecker.checkApi(ApiResponseModel.withError('server is out')),
        returnsNormally);
  });

  test('an empty error is still nothing to do', () {
    expect(() => ApiChecker.checkApi(ApiResponseModel.withError('')),
        returnsNormally);
  });
}
