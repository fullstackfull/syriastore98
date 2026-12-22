import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';
import 'package:syriapharmacy/features/splash/widgets/launch_transition_widget.dart';

void main() {
  test('an explicit wordmark wins, then LAUNCH_WORDMARK, then the app name',
      () {
    expect(
        resolveLaunchWordmark(
            explicit: 'Acme', define: 'Define', appName: 'App Name'),
        'Acme');
    expect(
        resolveLaunchWordmark(
            explicit: null, define: 'Define', appName: 'App Name'),
        'Define');
    expect(
        resolveLaunchWordmark(explicit: '', define: '  ', appName: 'App Name'),
        'App Name');
  });

  test('the template wordmark is the template name, never a merchant\'s', () {
    expect(resolveLaunchWordmark(), TemplateIdentity.appName);
  });
}
