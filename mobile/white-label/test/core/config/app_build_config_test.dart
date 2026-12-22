import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/white_label.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

AppBuildConfig _config({
  String appName = 'Shop',
  String appVersion = '2.1.0',
  String apiBaseUrl = 'https://shop.example',
  String googleServerClientId = '1-abc.apps.googleusercontent.com',
  String pushTopic = 'shop_topic',
  String storeKey = 'st_123',
  AppEnvironment environment = AppEnvironment.production,
  PlatformConfiguration platform = const PlatformConfiguration(
    androidApplicationId: 'com.acme.shop',
    iosBundleId: 'com.acme.shop',
    firebaseProjectId: 'acme-shop',
    deepLinkHost: 'shop.example',
    urlScheme: 'acmeshop',
  ),
}) =>
    AppBuildConfig(
      appName: appName,
      slogan: '',
      appVersion: appVersion,
      apiBaseUrl: apiBaseUrl,
      googleServerClientId: googleServerClientId,
      pushTopic: pushTopic,
      storeKey: storeKey,
      environment: environment,
      platform: platform,
    );

void main() {
  group('defaults are the neutral template identity (D-023)', () {
    test('AppConstants reads its identity from the build defines', () {
      expect(AppConstants.appName, BuildDefines.appName);
      expect(AppConstants.slogan, BuildDefines.slogan);
      expect(AppConstants.appVersion, BuildDefines.appVersion);
      expect(AppConstants.baseUrl, BuildDefines.apiBaseUrl);
      expect(
          AppConstants.googleServerClientId, BuildDefines.googleServerClientId);
      expect(AppConstants.topic, BuildDefines.pushTopic);
    });

    test('without --dart-define the build is the template, not a merchant', () {
      expect(BuildDefines.appName, TemplateIdentity.appName);
      expect(BuildDefines.slogan, TemplateIdentity.slogan);
      expect(BuildDefines.appVersion, TemplateIdentity.appVersion);
      expect(BuildDefines.apiBaseUrl, TemplateIdentity.apiBaseUrl);
      expect(Uri.parse(BuildDefines.apiBaseUrl).host, endsWith('.invalid'),
          reason: 'an un-generated build must not reach anybody\'s backend');
      expect(BuildDefines.androidApplicationId,
          TemplateIdentity.androidApplicationId);
      expect(BuildDefines.iosBundleId, TemplateIdentity.iosBundleId);
      expect(BuildDefines.urlScheme, TemplateIdentity.urlScheme);
      expect(BuildDefines.notificationChannelId,
          TemplateIdentity.notificationChannelId);
      expect(AppBuildConfig.current.environment, AppEnvironment.development);
    });

    test(
        'nothing that identifies a Firebase project, a login client, a topic '
        'or a store has a default', () {
      expect(BuildDefines.googleServerClientId, isEmpty);
      expect(BuildDefines.pushTopic, isEmpty);
      expect(BuildDefines.storeKey, isEmpty);
      expect(BuildDefines.firebaseProjectId, isEmpty);
      expect(BuildDefines.deepLinkHost, isEmpty);
      expect(BuildDefines.merchantConfigAsset, isEmpty);
    });

    test('appVersion default equals the pubspec version (shop compares it)',
        () {
      final pubspec = File('pubspec.yaml').readAsStringSync();
      final declared = RegExp(r'^version:\s*([0-9.]+)', multiLine: true)
          .firstMatch(pubspec)!
          .group(1);
      expect(BuildDefines.appVersion, declared);
    });

    test('the template build validates with warnings only (it is inert)', () {
      final issues = AppBuildConfig.current.validate();
      expect(issues.hasErrors, isFalse, reason: issues.join('\n'));
      expect(issues.warnings.map((i) => i.code),
          containsAll(['template_identity', 'firebase_project_id_missing']));
    });

    test('the same template build is refused as a production build', () {
      final prod = AppBuildConfig(
        appName: BuildDefines.appName,
        slogan: BuildDefines.slogan,
        appVersion: BuildDefines.appVersion,
        apiBaseUrl: BuildDefines.apiBaseUrl,
        googleServerClientId: BuildDefines.googleServerClientId,
        pushTopic: BuildDefines.pushTopic,
        storeKey: BuildDefines.storeKey,
        environment: AppEnvironment.production,
        platform: AppBuildConfig.current.platform,
      );
      final codes = prod.validate().errors.map((i) => i.code).toList();
      expect(codes, contains('template_identity_in_release'));
      expect(codes, contains('firebase_project_id_missing'));
    });
  });

  group('validation', () {
    test('a complete merchant build has no issues', () {
      expect(_config().validate(), isEmpty);
    });

    test('plain http is an error in production and a warning elsewhere', () {
      final prod = _config(apiBaseUrl: 'http://shop.example').validate();
      expect(
          prod.errors.map((i) => i.code), contains('api_base_url_not_https'));
      final dev = _config(
              apiBaseUrl: 'http://shop.example',
              environment: AppEnvironment.development)
          .validate();
      expect(dev.hasErrors, isFalse);
      expect(
          dev.warnings.map((i) => i.code), contains('api_base_url_not_https'));
    });

    test('a trailing slash would produce // in concatenated urls', () {
      final prod = _config(apiBaseUrl: 'https://shop.example/').validate();
      expect(prod.errors.map((i) => i.code),
          contains('api_base_url_trailing_slash'));
      final dev = _config(
              apiBaseUrl: 'https://shop.example/',
              environment: AppEnvironment.development)
          .validate();
      expect(dev.hasErrors, isFalse);
      expect(dev.warnings.map((i) => i.code),
          contains('api_base_url_trailing_slash'));
    });

    test('a relative or empty base url is always an error', () {
      expect(
          _config(apiBaseUrl: 'shop.example')
              .validate()
              .errors
              .map((i) => i.code),
          contains('api_base_url_invalid'));
      expect(_config(apiBaseUrl: '').validate().errors.map((i) => i.code),
          contains('api_base_url_invalid'));
    });

    test('version must be MAJOR.MINOR.PATCH', () {
      expect(_config(appVersion: '2.1').validate().errors.map((i) => i.code),
          contains('app_version_invalid'));
    });

    test('a production build without a store key is flagged, not failed', () {
      final issues = _config(storeKey: '').validate();
      expect(issues.hasErrors, isFalse);
      expect(issues.warnings.map((i) => i.code), contains('store_key_missing'));
    });

    test('the FCM topic grammar is enforced', () {
      expect(
          _config(pushTopic: 'has space').validate().errors.map((i) => i.code),
          contains('push_topic_invalid'));
    });

    test('describe() never leaks the OAuth client id', () {
      final described = _config().describe();
      expect(described.values.join(' '), isNot(contains('googleusercontent')));
    });
  });
}
