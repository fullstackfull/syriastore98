import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/capability_gates.dart';
import 'package:syriapharmacy/features/auth/screens/otp_login_screen.dart';
import 'package:syriapharmacy/features/splash/domain/models/config_model.dart';

const _gates = CapabilityGates(
  appleSignInEnabled: true,
  googleServerClientId: '123456789-abc.apps.googleusercontent.com',
);

ConfigModel _shop(
        {int social = 1,
        int manual = 0,
        int google = 0,
        int apple = 0,
        int facebook = 0}) =>
    ConfigModel(
      customerLogin: CustomerLogin(
        loginOption: LoginOption(socialMediaLogin: social, manualLogin: manual),
        socialMediaLoginOptions: SocialMediaLoginOptions(
            google: google, apple: apple, facebook: facebook),
      ),
    );

bool _show(ConfigModel shop,
        {CapabilityGates gates = _gates,
        TargetPlatform platform = TargetPlatform.android}) =>
    isShowSocialLoginButton(shop, shop.customerLogin?.socialMediaLoginOptions,
        gates: gates, platform: platform);

/// The "or" separator and the social block appear only when a button would
/// follow. No Facebook button is ever drawn, so the Facebook flag alone must
/// not produce a separator with nothing under it.
void main() {
  test('Google on and offered: shown', () {
    expect(_show(_shop(google: 1)), isTrue);
  });

  test('only the Facebook flag: nothing to show', () {
    expect(_show(_shop(facebook: 1)), isFalse);
    expect(_show(_shop(facebook: 1, google: 1)), isTrue,
        reason: 'Google still follows');
  });

  test('a build without a Google client id has no Google button', () {
    expect(
        _show(_shop(google: 1),
            gates: const CapabilityGates(appleSignInEnabled: true)),
        isFalse);
  });

  test('Apple needs iOS', () {
    expect(_show(_shop(apple: 1)), isFalse);
    expect(_show(_shop(apple: 1), platform: TargetPlatform.iOS), isTrue);
  });

  test('social login switched off, or manual login on: hidden', () {
    expect(_show(_shop(google: 1, social: 0)), isFalse);
    expect(_show(_shop(google: 1, manual: 1)), isFalse);
  });
}
