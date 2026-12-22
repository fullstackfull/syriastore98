import 'package:syriapharmacy/features/auth/domain/services/session_teardown.dart';
import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/dio_client.dart';
import 'package:syriapharmacy/data/datasource/remote/dio/logging_interceptor.dart';
import 'package:syriapharmacy/features/auth/domain/models/user_log_data.dart';
import 'package:syriapharmacy/features/auth/domain/repositories/auth_repository.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

Future<(AuthRepository, SharedPreferences)> _repo(
    Map<String, Object> initial) async {
  SharedPreferences.setMockInitialValues(initial);
  final prefs = await SharedPreferences.getInstance();
  final client = DioClient(
    'https://shop.test',
    Dio(),
    loggingInterceptor: LoggingInterceptor(),
    sharedPreferences: prefs,
  );
  return (
    AuthRepository(
      dioClient: client,
      sharedPreferences: prefs,
      sessionTeardown:
          SessionTeardown(dioClient: client, sharedPreferences: prefs),
    ),
    prefs
  );
}

void main() {
  group('UserLogData never serialises the password', () {
    test('toJson keeps the identifier and drops the password', () {
      final json = UserLogData(
        countryCode: '+963',
        phoneNumber: '912345678',
        email: 'a@b.test',
        password: 'hunter2-secret',
      ).toJson();
      expect(json.containsKey('password'), isFalse);
      expect(jsonEncode(json), isNot(contains('hunter2-secret')));
      expect(json['email'], 'a@b.test');
      expect(json['phone_number'], '912345678');
      expect(json['country_code'], '+963');
    });

    test('a legacy blob that still holds a password is read without it', () {
      final data = UserLogData.fromJson(<String, dynamic>{
        'email': 'a@b.test',
        'password': 'legacy-secret',
      });
      expect(data.email, 'a@b.test');
      expect(data.password, isNull);
    });
  });

  group('AuthRepository remember-me storage', () {
    test('saving a record produced by toJson stores no password', () async {
      final (repo, prefs) = await _repo({});
      await repo.saveUserEmailAndPassword(jsonEncode(
          UserLogData(email: 'a@b.test', password: 'hunter2-secret').toJson()));
      expect(prefs.getString(AppConstants.userLogData),
          isNot(contains('hunter2-secret')));
    });

    test('a password stored by an older build is scrubbed on first read',
        () async {
      final legacy = jsonEncode(<String, dynamic>{
        'country_code': null,
        'phone_number': null,
        'email': 'a@b.test',
        'password': 'legacy-secret',
      });
      final (repo, prefs) = await _repo({AppConstants.userLogData: legacy});

      final read = repo.getUserEmail();
      expect(read, isNot(contains('legacy-secret')));
      expect((jsonDecode(read) as Map)['email'], 'a@b.test');

      // The stored value itself is rewritten, not just the returned copy.
      await Future<void>.delayed(Duration.zero);
      expect(prefs.getString(AppConstants.userLogData),
          isNot(contains('legacy-secret')));
    });

    test('the legacy password is scrubbed at startup, without the login screen',
        () async {
      // A user who stays signed in never opens the login screen, so the
      // scrub must not depend on getUserEmail().
      final legacy = jsonEncode(<String, dynamic>{
        'email': 'a@b.test',
        'password': 'legacy-secret',
      });
      final (_, prefs) = await _repo({AppConstants.userLogData: legacy});

      await AuthRepository.scrubLegacyLoginRecord(prefs);

      final stored = prefs.getString(AppConstants.userLogData)!;
      expect(stored, isNot(contains('legacy-secret')));
      expect((jsonDecode(stored) as Map)['email'], 'a@b.test');
    });

    test('the startup scrub leaves a clean, absent or corrupt record alone',
        () async {
      final clean = jsonEncode(<String, dynamic>{'email': 'a@b.test'});
      final (_, cleanPrefs) = await _repo({AppConstants.userLogData: clean});
      await AuthRepository.scrubLegacyLoginRecord(cleanPrefs);
      expect(cleanPrefs.getString(AppConstants.userLogData), clean);

      final (_, emptyPrefs) = await _repo({});
      await AuthRepository.scrubLegacyLoginRecord(emptyPrefs);
      expect(emptyPrefs.containsKey(AppConstants.userLogData), isFalse);

      final (_, junkPrefs) =
          await _repo({AppConstants.userLogData: 'not json'});
      await AuthRepository.scrubLegacyLoginRecord(junkPrefs);
      expect(junkPrefs.getString(AppConstants.userLogData), 'not json');
    });

    test('the startup scrub never throws, whatever the preference holds',
        () async {
      // di.init() awaits it unguarded: a bad value must not stop the app.
      for (final value in <Object>[
        5,
        true,
        2.5,
        <String>['a', 'b']
      ]) {
        final (_, prefs) = await _repo({AppConstants.userLogData: value});
        await AuthRepository.scrubLegacyLoginRecord(prefs);
        expect(prefs.get(AppConstants.userLogData), value,
            reason: '$value is left untouched');
      }
    });

    test('an empty or corrupt record still reads as empty', () async {
      final (repo, _) = await _repo({});
      expect(repo.getUserEmail(), '');
      final (repo2, _) = await _repo({AppConstants.userLogData: 'not json'});
      expect(repo2.getUserEmail(), 'not json');
    });
  });
}
