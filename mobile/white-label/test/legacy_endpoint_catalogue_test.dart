import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:syriapharmacy/core/network/legacy_endpoints.dart';
import 'package:syriapharmacy/utill/app_constants.dart';

/// Pins the legacy backend endpoint catalogue (API-1).
///
/// The catalogue lives in `lib/core/network/legacy_endpoints.dart`;
/// `AppConstants.*` forwards to it under the same names. Two goldens pin it:
///
/// * `test/goldens/legacy_endpoints.txt` - the set of paths;
/// * `test/goldens/legacy_endpoint_names.txt` - `name path` per constant,
///   captured from `AppConstants` BEFORE the move, so the move provably kept
///   every name pointing at its original path.
///
/// A deliberate change (new endpoint, new path) updates the goldens in the same
/// commit and is visible in review.
const _catalogue = 'lib/core/network/legacy_endpoints.dart';
const _constants = 'lib/utill/app_constants.dart';

final _literalConst = RegExp(r"static const String (\w+) =\s*'(/api/[^']*)';");
final _forwarder =
    RegExp(r'static const String (\w+) =\s*LegacyEndpoints\.(\w+);');

Map<String, String> _namesGolden() => {
      for (final line in File('test/goldens/legacy_endpoint_names.txt')
          .readAsLinesSync()
          .where((l) => l.trim().isNotEmpty))
        line.split(' ').first: line.substring(line.indexOf(' ') + 1),
    };

void main() {
  final catalogue = File(_catalogue).readAsStringSync();
  final constants = File(_constants).readAsStringSync();

  test('the path set of the catalogue matches the committed golden', () {
    final found = RegExp(r"'(/api/[^']*)'")
        .allMatches(catalogue)
        .map((m) => m.group(1)!)
        .toSet()
        .toList()
      ..sort();
    final golden = File('test/goldens/legacy_endpoints.txt')
        .readAsLinesSync()
        .where((line) => line.trim().isNotEmpty)
        .toList()
      ..sort();

    expect(found, golden,
        reason: 'Endpoint paths changed. If intended, regenerate '
            'test/goldens/legacy_endpoints.txt in the same commit.');
  });

  test('every name still points at its original path', () {
    final found = {
      for (final m in _literalConst.allMatches(catalogue))
        m.group(1)!: m.group(2)!,
    };
    expect(found, _namesGolden(),
        reason: 'a name now points at another path, or a name was added or '
            'dropped (update test/goldens/legacy_endpoint_names.txt on purpose)');
  });

  test('AppConstants holds no path of its own, only forwarders', () {
    expect(RegExp(r"'/api/").hasMatch(constants), isFalse,
        reason: 'a path literal came back into AppConstants; add it to '
            'LegacyEndpoints and forward to it');
    final forwarders = _forwarder.allMatches(constants).toList();
    for (final m in forwarders) {
      expect(m.group(2), m.group(1),
          reason: '${m.group(1)} must forward to the catalogue entry of the '
              'same name');
    }
    expect(
        forwarders.map((m) => m.group(1)).toSet(), _namesGolden().keys.toSet(),
        reason: 'every catalogued endpoint keeps its AppConstants alias');
  });

  group('the typed registry', () {
    final golden = _namesGolden();

    test('lists every constant exactly once, with its path', () {
      final byName = {for (final e in LegacyEndpoints.all) e.name: e.path};
      expect(LegacyEndpoints.all.length, golden.length,
          reason: 'one entry per catalogue constant, no duplicates');
      expect(byName, golden);
    });

    test('every entry has a group and a relative /api/v1 path', () {
      for (final e in LegacyEndpoints.all) {
        expect(e.path, startsWith('/api/v1/'), reason: e.name);
        expect(EndpointGroup.values, contains(e.group), reason: e.name);
      }
    });

    test('a path that needs a suffix says so', () {
      bool needs(String name) =>
          LegacyEndpoints.all.firstWhere((e) => e.name == name).takesSuffix;
      expect(needs('productDetailsUri'), isTrue); // .../details/<slug>
      expect(needs('orderUri'), isTrue); // ...&offset=<n>
      expect(needs('loginUri'), isFalse);
      expect(needs('configUri'), isFalse);
    });

    test('every group is used', () {
      final used = LegacyEndpoints.all.map((e) => e.group).toSet();
      expect(used, EndpointGroup.values.toSet());
    });
  });

  test('the legacy aliases still resolve to the original values at run time',
      () {
    expect(AppConstants.loginUri, '/api/v1/auth/login');
    expect(AppConstants.configUri, '/api/v1/config');
    expect(AppConstants.themeHomeUri, '/api/v1/theme/home');
    expect(
        AppConstants.orderUri, '/api/v1/customer/order/list?limit=10&offset=');
    // Several names deliberately share one path (different call-site meaning).
    expect(AppConstants.sellerProductUri, '/api/v1/seller/');
    expect(AppConstants.sellerWiseBestSellingProduct, '/api/v1/seller/');
    expect(AppConstants.clearanceShopProductUri, '/api/v1/seller/');
    expect(AppConstants.distanceMatrixUri, AppConstants.chatWithDeliveryMan);
    // The values are the catalogue's.
    expect(AppConstants.loginUri, LegacyEndpoints.loginUri);
    expect(AppConstants.logOut, LegacyEndpoints.logOut);
  });

  test('the catalogue is non-trivial and purely relative', () {
    final goldenPaths =
        File('test/goldens/legacy_endpoints.txt').readAsLinesSync();
    expect(goldenPaths.length, greaterThan(100));
    expect(goldenPaths.every((p) => p.startsWith('/api/v1/')), isTrue,
        reason: 'every endpoint is relative to API_BASE_URL');
  });
}
