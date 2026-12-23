import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/config/template_identity.dart';

import 'generator.dart';
import 'manifest.dart';

const String _stringsPath = 'android/app/src/main/res/values/strings.xml';

/// The adaptive launcher icon's XML, removed from an export whose merchant
/// supplied no adaptive foreground (P3-6).
const List<String> adaptiveIconFiles = [
  'android/app/src/main/res/mipmap-anydpi-v26/ic_launcher.xml',
  'android/app/src/main/res/mipmap-anydpi-v26/ic_launcher_round.xml',
];

/// The densities the adaptive foreground is drawn at.
const List<String> adaptiveForegroundBuckets = [
  'mdpi',
  'hdpi',
  'xhdpi',
  'xxhdpi',
  'xxxhdpi',
];

const String _colorsPath = 'android/app/src/main/res/values/colors.xml';

/// Permissions of each capability group of the manifest block
/// (`android.permission_groups`). Without a list the template's full default
/// set stays (notifications, location and storage).
///
/// `exact_alarms` is gone since D-044 retired the medication reminders: no
/// code schedules a local notification, and Play restricts USE_EXACT_ALARM to
/// alarm- and calendar-class apps. A manifest that still asks for the group is
/// accepted and reports `permission_group_retired` (`manifest.dart`), so an
/// older document stays valid without the permission coming back.
const Map<String, List<String>> androidPermissionGroups = {
  'storage': [
    'android.permission.READ_EXTERNAL_STORAGE',
    'android.permission.WRITE_EXTERNAL_STORAGE',
  ],
  'location': [
    'android.permission.ACCESS_COARSE_LOCATION',
    'android.permission.ACCESS_FINE_LOCATION',
  ],
  'notifications': [
    'android.permission.POST_NOTIFICATIONS',
    'android.permission.VIBRATE',
  ],
  'media_audio': ['android.permission.READ_MEDIA_AUDIO'],
  'bluetooth': [
    'android.permission.BLUETOOTH',
    'android.permission.BLUETOOTH_ADMIN',
  ],
};

/// Groups whose permissions the template ships by default, in block order.
const List<String> androidDefaultPermissionGroups = [
  'storage',
  'location',
  'notifications',
];

/// The Android part of a generated source tree (docs/architecture/
/// TEMPLATE-CONTRACT.md, section 4): `android/merchant.properties` (read by the
/// `merchant-config` Gradle block), the generator-owned string and colour
/// resources, the three manifest marker pairs, and the merchant's own
/// `google-services.json`.
void applyAndroid(GenerationContext c) {
  final m = c.manifest;
  if (!androidApplicationIdPattern.hasMatch(m.android.applicationId)) {
    c.fail('android_application_id_unsupported',
        'the application id must be lower-case, dot-separated segments that start with a letter',
        field: 'android.application_id');
    return;
  }

  // --- android/merchant.properties -----------------------------------------
  final facebook = m.facebook;
  final properties = <String, String>{
    'applicationId': m.android.applicationId,
    'fcmChannelId': m.channelId.isNotEmpty
        ? m.channelId
        : TemplateIdentity.notificationChannelId,
    'mapsApiKey': m.android.mapsApiKey,
    'metaAdvertiserId': '${facebook?.advertiserIdCollection ?? false}',
    'metaAutoInit': '${facebook?.autoInit ?? false}',
    'metaAutoLogEvents': '${facebook?.autoLogAppEvents ?? false}',
  };
  for (final e in properties.entries) {
    if (RegExp(r'[\x00-\x1f\x7f\\]').hasMatch(e.value)) {
      c.fail('properties_value_unsafe',
          '${e.key} holds a control character or backslash',
          field: e.key);
    }
  }
  if (c.issues.hasErrors) {
    return;
  }
  final b = StringBuffer()
    ..writeln(
        '# Generated from merchant.manifest.json by the merchant source generator.')
    ..writeln(
        '# Do not edit by hand: change the merchant settings and generate a new export.')
    ..writeln(
        '# Nothing here is a secret; mapsApiKey is a client key restricted by package and')
    ..writeln('# signing certificate in the Google Cloud console.');
  for (final k in properties.keys.toList()..sort()) {
    b.writeln('$k=${properties[k]}');
  }
  c.out.writeText('android/merchant.properties', b.toString());

  // --- resources ------------------------------------------------------------
  final fbId = facebook?.appId ?? '0';
  final fbToken =
      (facebook?.clientToken.isNotEmpty ?? false) ? facebook!.clientToken : '0';
  c.replaceOnce(_stringsPath, RegExp(r'<string name="app_name">[^<]*</string>'),
      '<string name="app_name">${androidString(m.app.name)}</string>',
      what: 'app_name string');
  c.replaceOnce(
      _stringsPath,
      RegExp(r'<string name="facebook_app_id">[^<]*</string>'),
      '<string name="facebook_app_id">${androidString(fbId)}</string>',
      what: 'facebook_app_id string');
  c.replaceOnce(
      _stringsPath,
      RegExp(r'<string name="facebook_client_token">[^<]*</string>'),
      '<string name="facebook_client_token">${androidString(fbToken)}</string>',
      what: 'facebook_client_token string');
  c.replaceOnce(
      _stringsPath,
      RegExp(r'<string name="fb_login_protocol_scheme">[^<]*</string>'),
      '<string name="fb_login_protocol_scheme">fb${androidString(fbId)}</string>',
      what: 'fb_login_protocol_scheme string');
  if (m.launchBackground.isNotEmpty) {
    c.replaceOnce(
        _colorsPath,
        RegExp(r'<color name="launch_background">[^<]*</color>'),
        '<color name="launch_background">${_argb(m.launchBackground)}</color>',
        what: 'launch_background colour');
  }
  // The adaptive launcher icon (P3-6). A merchant that supplied its own
  // transparent foreground gets its background colour written; one that did not
  // has the adaptive icon removed entirely, because the files that stay would
  // draw the TEMPLATE's neutral mark on every launcher since Android 8. Android
  // then falls back to this merchant's own legacy bitmaps, which the
  // launcher_icon_android slot always provides.
  //
  // The decision is the ARTWORK, not the colour. Keying it on the colour let
  // the two disagree: a manifest with `adaptive_icon_background` and no slot
  // kept the template's own foregrounds (the colour cannot be the deciding
  // half — it is one line of a merchant form, and the files it keeps are not
  // theirs), and a filled slot with no colour anywhere deleted the XMLs that
  // the later asset transform's five foregrounds then had nothing to resolve
  // through. Both combinations are now reported in manifest validation; this
  // branch only has to follow the artwork.
  if (m.assets.containsKey('adaptive_icon_android')) {
    c.replaceOnce(
        _colorsPath,
        RegExp(r'<color name="ic_launcher_background">[^<]*</color>'),
        '<color name="ic_launcher_background">'
        '${_argb(m.adaptiveIconBackground)}</color>',
        what: 'ic_launcher_background colour');
  } else {
    for (final path in adaptiveIconFiles) {
      c.out.delete(path);
    }
    for (final bucket in adaptiveForegroundBuckets) {
      c.out.delete(
          'android/app/src/main/res/mipmap-$bucket/ic_launcher_foreground.png');
    }
    // And the manifest must stop pointing at the round icon, because
    // `ic_launcher_round` existed ONLY as the adaptive XML just deleted: there
    // is no round legacy bitmap at any density. Leaving the attribute makes
    // aapt2 refuse the merchant's whole build with "resource
    // mipmap/ic_launcher_round not found" (found by building merchant B).
    // Dropping it is also the behaviour this branch wants: Android then uses
    // `android:icon`, which is this merchant's own legacy bitmap set.
    c.replaceOnce('android/app/src/main/AndroidManifest.xml',
        RegExp(r'\n\s*android:roundIcon="@mipmap/ic_launcher_round"'), '',
        what: 'android:roundIcon (this export has no adaptive icon)');
  }
  if (m.accentColor.isNotEmpty) {
    c.replaceOnce(
        _colorsPath,
        RegExp(r'<color name="notification_color">[^<]*</color>'),
        '<color name="notification_color">${_argb(m.accentColor)}</color>',
        what: 'notification_color colour');
  }

  // --- manifest marker pairs --------------------------------------------------
  final groups = m.android.permissionGroups ?? androidDefaultPermissionGroups;
  final perms = StringBuffer();
  for (final g in androidPermissionGroups.keys) {
    if (!groups.contains(g)) {
      continue;
    }
    perms.writeln('<!-- $g -->');
    for (final p in androidPermissionGroups[g]!) {
      // Legacy Bluetooth permissions only apply up to Android 11.
      final legacy = g == 'bluetooth' ? ' android:maxSdkVersion="30"' : '';
      perms.writeln('<uses-permission android:name="$p"$legacy/>');
    }
  }
  c.fillMarker('permissions', perms.toString());

  final links = StringBuffer();
  for (final host in m.deepLinkHosts) {
    links
      ..writeln('<intent-filter android:autoVerify="true">')
      ..writeln('    <action android:name="android.intent.action.VIEW"/>')
      ..writeln(
          '    <category android:name="android.intent.category.DEFAULT"/>')
      ..writeln(
          '    <category android:name="android.intent.category.BROWSABLE"/>')
      ..writeln(
          '    <data android:scheme="https" android:host="${_attr(host)}"/>');
    for (final prefix in m.deepLinkPathPrefixes) {
      links.writeln('    <data android:pathPrefix="${_attr(prefix)}"/>');
    }
    links.writeln('</intent-filter>');
  }
  c.fillMarker('deeplinks', links.toString());

  // Android 11+ package visibility: canLaunchUrl for the vendor app finds
  // nothing unless the package and the scheme are declared here.
  final queries = StringBuffer();
  final vendor = m.vendorPortal;
  if (vendor != null && vendor.androidPackage.isNotEmpty) {
    queries
        .writeln('<package android:name="${_attr(vendor.androidPackage)}"/>');
  }
  if (vendor != null && vendor.appScheme.isNotEmpty) {
    queries
      ..writeln('<intent>')
      ..writeln('    <action android:name="android.intent.action.VIEW"/>')
      ..writeln('    <data android:scheme="${_attr(vendor.appScheme)}"/>')
      ..writeln('</intent>');
  }
  c.fillMarker('queries', queries.toString());

  c.fillMarker(
      'url-scheme',
      '<intent-filter>\n'
          '    <action android:name="android.intent.action.VIEW"/>\n'
          '    <category android:name="android.intent.category.DEFAULT"/>\n'
          '    <category android:name="android.intent.category.BROWSABLE"/>\n'
          '    <data android:scheme="${_attr(m.urlScheme)}"/>\n'
          '</intent-filter>\n');

  // --- the merchant's own Firebase client file ------------------------------------
  c.out.writeText('android/app/google-services.json', c.plan.androidClientJson);
  // ... and the template's ignore rule for it removed: in a merchant's own
  // repository it is client configuration to keep.
  c.replaceOnce('android/.gitignore',
      RegExp(r'^app/google-services\.json\n', multiLine: true), '',
      what: 'ignore rule for the Firebase client file');
}

/// A value for an `aapt2` string resource: XML-escaped, with the characters
/// Android resource syntax treats specially backslash-escaped.
String androidString(String s) {
  var t = s
      .replaceAll(r'\', r'\\')
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', r'\"')
      .replaceAll("'", r"\'")
      .replaceAll('\n', r'\n');
  if (t.startsWith('@') || t.startsWith('?')) {
    t = '\\$t';
  }
  return t;
}

String _attr(String s) => s
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('"', '&quot;');

/// `#RRGGBB` -> `#FFRRGGBB` (opaque).
String _argb(String hex) => '#FF${hex.substring(1).toUpperCase()}';
