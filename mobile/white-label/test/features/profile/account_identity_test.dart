import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/model/api_response.dart';
import 'package:syriapharmacy/features/profile/controllers/profile_contrroller.dart';
import 'package:syriapharmacy/features/profile/domain/services/profile_service_interface.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// OI-067. Who the signed-in account *is* was computed and then dropped:
/// `getUserInfo` assigned `userID` to a field on a controller that
/// `di_container.dart` registers as a **factory**, so the value died with the
/// widget that asked for it and nothing on the device ever recorded it.
///
/// `AppConstants.userId` was declared and never written. User-scoped local
/// storage needs a stable account identity that survives a screen, a restart
/// and a controller instance, so persisting it is the first half of the fix —
/// the half without which every health store is refused.
class _Profile implements ProfileServiceInterface {
  _Profile(this._answer);
  final ApiResponseModel Function() _answer;

  @override
  Future<dynamic> getProfileInfo() async => _answer();

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      throw UnsupportedError('not used by this test: ${invocation.memberName}');
}

ApiResponseModel _profileResponse(Map<String, dynamic> body) =>
    ApiResponseModel.withSuccess(
      Response<dynamic>(
        requestOptions: RequestOptions(path: '/api/v1/customer/info'),
        statusCode: 200,
        data: body,
      ),
    );

void main() {
  // The failure path reports through `ApiChecker`, which reads a GlobalKey's
  // currentContext; reading it at all needs the binding.
  TestWidgetsFlutterBinding.ensureInitialized();

  late SharedPreferences prefs;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    prefs = await SharedPreferences.getInstance();
  });

  ProfileController controllerFor(ApiResponseModel answer) => ProfileController(
        profileServiceInterface: _Profile(() => answer),
        sharedPreferences: prefs,
      );

  group('the account identity is recorded on the device', () {
    test('a profile that arrives stores its account id', () async {
      final c = controllerFor(_profileResponse(<String, dynamic>{
        'id': 4213,
        'f_name': 'Test',
      }));
      await c.getUserInfo();
      expect(prefs.getString(AppConstants.userId), '4213',
          reason: 'user-scoped storage has nothing to key on otherwise');
    });

    test('the stored id outlives the controller instance', () async {
      // The DI container registers this controller as a factory, so a field
      // on it is not where an account identity can live.
      await controllerFor(_profileResponse(<String, dynamic>{'id': 77}))
          .getUserInfo();
      controllerFor(ApiResponseModel.withError('not called'));
      expect(prefs.getString(AppConstants.userId), '77',
          reason: 'the identity must live on the device, not on a controller');
    });

    test('a profile without an id stores nothing', () async {
      // `ProfileModel.id` is nullable and `id.toString()` would write the
      // literal "null", which is a perfectly good store name and the wrong
      // owner for everybody. Fail closed instead.
      final c = controllerFor(_profileResponse(<String, dynamic>{
        'f_name': 'Test',
      }));
      await c.getUserInfo();
      expect(prefs.getString(AppConstants.userId), isNull);
      expect(prefs.containsKey(AppConstants.userId), isFalse);
    });

    test('a failed request leaves a previously stored id alone', () async {
      await prefs.setString(AppConstants.userId, '4213');
      final c = controllerFor(ApiResponseModel.withError('no route'));
      await c.getUserInfo();
      expect(prefs.getString(AppConstants.userId), '4213',
          reason: 'a dropped request is not an account switch');
    });
  });
}
