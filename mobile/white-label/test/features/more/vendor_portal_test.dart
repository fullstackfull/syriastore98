import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/features/more/domain/vendor_portal.dart';

void main() {
  test(
      'nothing configured: the entry is hidden (the feature stays in the code)',
      () {
    const portal = VendorPortal.empty;
    expect(portal.isAvailable(androidStoreLink: null, iosStoreLink: null),
        isFalse);
    expect(portal.isAvailable(androidStoreLink: '', iosStoreLink: ''), isFalse);
  });

  test(
      'a registration page, or a store link from the shop configuration, is enough',
      () {
    const web =
        VendorPortal(registrationUrl: 'https://vendors.acme-store.test/join');
    expect(web.isAvailable(androidStoreLink: null, iosStoreLink: null), isTrue);
    const none = VendorPortal.empty;
    expect(
        none.isAvailable(
            androidStoreLink: 'https://play.example.test/x',
            iosStoreLink: null),
        isTrue);
    expect(
        none.isAvailable(
            androidStoreLink: null,
            iosStoreLink: 'https://apps.example.test/x'),
        isTrue);
  });

  test('a blank link (spaces, tabs, newlines) is no link', () {
    const none = VendorPortal.empty;
    expect(none.isAvailable(androidStoreLink: '   ', iosStoreLink: ' \t\n'),
        isFalse);
    expect(
        const VendorPortal(registrationUrl: '  ')
            .isAvailable(androidStoreLink: ' ', iosStoreLink: ' '),
        isFalse);
    expect(none.isAvailable(androidStoreLink: ' ', iosStoreLink: 'x'), isTrue);
    expect(none.isAvailable(androidStoreLink: 'x', iosStoreLink: ' '), isTrue);
  });

  test('the app scheme is normalised and an empty one stays empty', () {
    expect(const VendorPortal(appScheme: 'acmevendor').launchScheme,
        'acmevendor://');
    expect(const VendorPortal(appScheme: 'acmevendor://').launchScheme,
        'acmevendor://');
    expect(VendorPortal.empty.launchScheme, '');
    expect(const VendorPortal(appScheme: ' ').launchScheme, '');
  });

  test(
      'the build defines are empty by default (no merchant portal compiled in)',
      () {
    expect(
        VendorPortal.fromBuild()
            .isAvailable(androidStoreLink: null, iosStoreLink: null),
        isFalse);
  });
}
