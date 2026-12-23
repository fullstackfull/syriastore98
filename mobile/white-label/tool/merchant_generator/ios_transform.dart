import 'dart:collection';

import 'package:syriapharmacy/core/config/config_issue.dart';
import 'package:syriapharmacy/core/security/sha256.dart';

import 'generator.dart';
import 'ios_usage_descriptions.dart';

/// The iOS part of a generated source tree (docs/architecture/TEMPLATE-CONTRACT.md,
/// section 5). The template carries only neutral defaults:
///
///  * `ios/Flutter/Template.xcconfig` defines every merchant variable with a
///    neutral value; the generator writes `ios/Flutter/Merchant.xcconfig`
///    whole, after it in the include chain, so it wins;
///  * `Info.plist` and `Runner.entitlements` read those variables; the keys of
///    an optional capability (Google, Facebook, tracking, Sign in with Apple,
///    associated domains) are ADDED here, only when the merchant has it,
///    because an empty `$(VAR)` expands to an empty string and never to
///    "absent";
///  * the merchant's own `GoogleService-Info.plist` is written to
///    `ios/Runner/GoogleService-Info.plist`, where the "Copy Merchant Firebase
///    Config" build phase picks it up.
void applyIos(GenerationContext c) {
  const xcconfigPath = 'ios/Flutter/Merchant.xcconfig';
  const templateXcconfig = 'ios/Flutter/Template.xcconfig';
  const infoPlist = 'ios/Runner/Info.plist';
  const entitlements = 'ios/Runner/Runner.entitlements';
  const firebasePlist = 'ios/Runner/GoogleService-Info.plist';

  final m = c.manifest;
  final iosPublishing = _map(m.publishing['ios']);
  final iosClientId =
      (c.plan.defines['FIREBASE_IOS_CLIENT_ID'] as String?) ?? '';
  final hasGoogleClient = iosClientId.isNotEmpty;
  final hasGoogleServer = m.googleServerClientId.isNotEmpty;
  final facebook = m.facebook;
  final firstHost = m.deepLinkHosts.isEmpty ? '' : m.deepLinkHosts.first;

  final variables = <String, String>{
    'APPLE_TEAM_ID': _string(iosPublishing['team_id']),
    'APP_DISPLAY_NAME':
        m.ios.displayName.isNotEmpty ? m.ios.displayName : m.app.name,
    'APS_ENVIRONMENT': m.ios.pushEnvironment,
    'DEEP_LINK_HOST': firstHost,
    'FACEBOOK_APP_ID': facebook?.appId ?? '',
    'FACEBOOK_CLIENT_TOKEN': facebook?.clientToken ?? '',
    'GMS_API_KEY': m.ios.mapsApiKey,
    'GOOGLE_IOS_CLIENT_ID': iosClientId,
    'GOOGLE_REVERSED_CLIENT_ID': _reversedClientId(iosClientId),
    'GOOGLE_SERVER_CLIENT_ID': m.googleServerClientId,
    'IOS_BUNDLE_ID': m.ios.bundleId,
    'PROVISIONING_PROFILE_NAME':
        _string(iosPublishing['provisioning_profile_name']),
    'URL_SCHEME': m.urlScheme,
  };

  // The generator must cover exactly the variables the template declares: a new
  // template variable nobody sets would silently keep its neutral default in a
  // merchant build.
  final declared = _templateVariables(c.out.text(templateXcconfig));
  if (declared == null) {
    c.fail('template_file_missing', 'the template has no "$templateXcconfig"');
    return;
  }
  for (final name in declared.difference(variables.keys.toSet())) {
    c.fail('template_variable_unhandled',
        '$templateXcconfig declares $name, which the generator does not set',
        field: name);
  }
  for (final name in variables.keys.toSet().difference(declared)) {
    c.fail('generator_variable_unknown_to_template',
        'the generator sets $name, which $templateXcconfig does not declare',
        field: name);
  }
  for (final e in variables.entries) {
    final problem = _xcconfigValueProblem(e.value);
    if (problem != null) {
      c.fail('xcconfig_value_unsafe', '${e.key}: $problem', field: e.key);
    }
  }
  if (c.issues.hasErrors) {
    return;
  }

  final b = StringBuffer()
    ..writeln(
        '// Merchant.xcconfig: generated from merchant.manifest.json by the')
    ..writeln(
        '// merchant source generator. Do not edit by hand: change the merchant')
    ..writeln('// settings and generate a new export. It is included after')
    ..writeln('// Template.xcconfig, so everything here wins.')
    ..writeln();
  for (final name in variables.keys.toList()..sort()) {
    b.writeln(
        variables[name]!.isEmpty ? '$name =' : '$name = ${variables[name]}');
  }
  c.out.writeText(xcconfigPath, b.toString());

  // Info.plist: optional capabilities.
  final keys = StringBuffer();
  final urlSchemes = StringBuffer();
  final querySchemes = StringBuffer();
  if (hasGoogleClient) {
    keys
      ..writeln('\t<key>GIDClientID</key>')
      ..writeln('\t<string>\$(GOOGLE_IOS_CLIENT_ID)</string>');
    urlSchemes
        .writeln('\t\t\t\t<string>\$(GOOGLE_REVERSED_CLIENT_ID)</string>');
  }
  if (hasGoogleServer) {
    keys
      ..writeln('\t<key>GIDServerClientID</key>')
      ..writeln('\t<string>\$(GOOGLE_SERVER_CLIENT_ID)</string>');
  }
  if (facebook != null) {
    keys
      ..writeln('\t<key>FacebookAppID</key>')
      ..writeln('\t<string>\$(FACEBOOK_APP_ID)</string>');
    if (facebook.clientToken.isNotEmpty) {
      keys
        ..writeln('\t<key>FacebookClientToken</key>')
        ..writeln('\t<string>\$(FACEBOOK_CLIENT_TOKEN)</string>');
    }
    keys
      ..writeln('\t<key>FacebookDisplayName</key>')
      ..writeln('\t<string>\$(APP_DISPLAY_NAME)</string>')
      ..writeln('\t<key>FacebookAutoInitEnabled</key>')
      ..writeln(_bool(facebook.autoInit))
      ..writeln('\t<key>FacebookAutoLogAppEventsEnabled</key>')
      ..writeln(_bool(facebook.autoLogAppEvents))
      ..writeln('\t<key>FacebookAdvertiserIDCollectionEnabled</key>')
      ..writeln(_bool(facebook.advertiserIdCollection));
    urlSchemes.writeln('\t\t\t\t<string>fb\$(FACEBOOK_APP_ID)</string>');
    for (final s in const [
      'fbapi',
      'fb-messenger-share-api',
      'fbauth2',
      'fbshareextension'
    ]) {
      querySchemes.writeln('\t\t<string>$s</string>');
    }
  }
  // canLaunchUrl for the vendor app returns false unless its scheme is listed.
  final vendorScheme = m.vendorPortal?.appScheme ?? '';
  if (vendorScheme.isNotEmpty) {
    querySchemes.writeln('\t\t<string>${_xmlEscape(vendorScheme)}</string>');
  }
  if (m.ios.trackingUsageDescription.isNotEmpty) {
    keys
      ..writeln('\t<key>NSUserTrackingUsageDescription</key>')
      ..writeln(
          '\t<string>${_xmlEscape(m.ios.trackingUsageDescription)}</string>');
  }
  if (keys.isNotEmpty) {
    const anchor =
        '\t<key>GMSApiKey</key>\n\t<string>\$(GMS_API_KEY)</string>\n';
    c.replaceOnce(infoPlist, RegExp(RegExp.escape(anchor)), '$anchor$keys',
        what: 'GMSApiKey entry');
  }
  if (urlSchemes.isNotEmpty) {
    const anchor = '\t\t\t<key>CFBundleURLSchemes</key>\n\t\t\t<array>\n'
        '\t\t\t\t<string>\$(URL_SCHEME)</string>\n';
    c.replaceOnce(
        infoPlist, RegExp(RegExp.escape(anchor)), '$anchor$urlSchemes',
        what: 'CFBundleURLSchemes array');
  }
  if (querySchemes.isNotEmpty) {
    const anchor = '\t<key>LSApplicationQueriesSchemes</key>\n\t<array>\n'
        '\t\t<string>\$(URL_SCHEME)</string>\n';
    c.replaceOnce(
        infoPlist, RegExp(RegExp.escape(anchor)), '$anchor$querySchemes',
        what: 'LSApplicationQueriesSchemes array');
  }

  _applyUsageDescriptions(c);

  // Runner.entitlements: Sign in with Apple and associated domains.
  final ent = StringBuffer();
  if (m.appleSignIn) {
    ent
      ..writeln('\t<key>com.apple.developer.applesignin</key>')
      ..writeln('\t<array>')
      ..writeln('\t\t<string>Default</string>')
      ..writeln('\t</array>');
  }
  if (m.deepLinkHosts.isNotEmpty) {
    ent
      ..writeln('\t<key>com.apple.developer.associated-domains</key>')
      ..writeln('\t<array>');
    for (final host in m.deepLinkHosts) {
      ent.writeln('\t\t<string>applinks:${_xmlEscape(host)}</string>');
    }
    ent.writeln('\t</array>');
  }
  if (ent.isNotEmpty) {
    const anchor = '\t<key>aps-environment</key>\n'
        '\t<string>\$(APS_ENVIRONMENT)</string>\n';
    c.replaceOnce(entitlements, RegExp(RegExp.escape(anchor)), '$anchor$ent',
        what: 'aps-environment entry');
  }

  // ExportOptions.plist for `xcodebuild -exportArchive`: the template's three
  // placeholders filled from the merchant's publishing identity (identifiers
  // only; the certificate and profile themselves stay in the merchant's keychain).
  const exportTemplate = 'ios/ExportOptions.plist.template';
  final exportText = c.out.text(exportTemplate);
  if (exportText == null) {
    c.fail('template_file_missing', 'the template has no "$exportTemplate"');
    return;
  }
  final tokens = <String, String>{
    '__APPLE_TEAM_ID__': variables['APPLE_TEAM_ID']!,
    '__IOS_BUNDLE_ID__': variables['IOS_BUNDLE_ID']!,
    '__PROVISIONING_PROFILE_NAME__': variables['PROVISIONING_PROFILE_NAME']!,
  };
  // The template's own comment documents the placeholders and is for people
  // who copy the template by hand. In the generated file it is replaced by a
  // fixed note: substituting values into it would print the merchant's
  // identifiers in a comment and a "--" in one would make the file ill-formed.
  var filled = exportText.replaceFirst(RegExp(r'<!--[\s\S]*?-->'), '''<!--
  Generated from the merchant manifest (publishing identity) for
  `xcodebuild -exportArchive -exportOptionsPlist ios/ExportOptions.plist`.
  It holds identifiers only: the certificate and the provisioning profile live
  in the signing machine's keychain / secret store, never in this repository,
  and no Apple ID password is ever needed. `destination` is `export`: nothing
  is uploaded.
-->''');
  tokens.forEach((token, value) {
    if (value.isEmpty) {
      c.fail('export_options_value_missing',
          'the publishing identity has no value for $token',
          field: 'publishing.ios');
    }
    filled = filled.replaceAll(token, _xmlEscape(value));
  });
  if (RegExp(r'__[A-Z_]+__')
      .hasMatch(filled.replaceAll(RegExp(r'<!--[\s\S]*?-->'), ''))) {
    c.fail('export_options_token_unresolved',
        '$exportTemplate has a placeholder the generator does not know');
  }
  if (c.issues.hasErrors) {
    return;
  }
  c.out.writeText('ios/ExportOptions.plist', filled);

  // The launch screen colour: a storyboard cannot read a build variable, so the
  // colour element is rewritten (it must equal the native Android colour and the
  // Dart `LAUNCH_BACKGROUND` so the hand-over to Flutter shows no seam).
  if (m.launchBackground.isNotEmpty) {
    c.replaceOnce(
        'ios/Runner/Base.lproj/LaunchScreen.storyboard',
        RegExp(r'<color key="backgroundColor" red="[0-9.]+" green="[0-9.]+" '
            r'blue="[0-9.]+" alpha="1" colorSpace="custom" '
            r'customColorSpace="sRGB"/>'),
        _storyboardColor(m.launchBackground),
        what: 'launch screen background colour');
  }

  // The merchant's own Firebase client file, and the template's ignore rule for
  // it removed: in a merchant's repository it is client configuration to keep.
  c.out.writeText(firebasePlist, c.plan.iosClientPlist);
  c.replaceOnce('ios/.gitignore',
      RegExp(r'^Runner/GoogleService-Info\.plist\n', multiLine: true), '',
      what: 'ignore rule for the Firebase client file');
}

// ---------------------------------------------------------------------------
// Permission purpose strings (ios.usage_descriptions)
// ---------------------------------------------------------------------------

/// The permission purpose strings of the merchant (`ios.usage_descriptions`;
/// `docs/architecture/TEMPLATE-CONTRACT.md`, section 5).
///
///  * `Info.plist` carries exactly one sentence per key — the slot's plain
///    sentence, or the one of its base locale ([ManifestUsageDescription
///    .baseLocale]: the merchant's `runtime.locales.default` when the slot has
///    a sentence for it, else the alphabetically first locale). A key the
///    template already has is rewritten in place; a key it does not have is
///    added at the `GMSApiKey` anchor.
///  * A slot the merchant gave as a locale map is also written to
///    `ios/Runner/<locale>.lproj/InfoPlist.strings` for every one of its
///    locales (Apple's own mechanism: iOS reads the localized value and falls
///    back to `Info.plist`), the locales are listed in `CFBundleLocalizations`,
///    and the files are registered in the Xcode project so a real build copies
///    them into the bundle.
///  * A slot the merchant did not configure is not touched: an export of a
///    merchant without the block is byte for byte what it was before.
void _applyUsageDescriptions(GenerationContext c) {
  const infoPlist = 'ios/Runner/Info.plist';
  final configured = c.manifest.ios.usageDescriptions;
  if (configured.isEmpty) {
    return;
  }
  final defaultLocale = c.manifest.defaultLocale;

  // Sorted, so the same manifest always writes the same bytes.
  final base = SplayTreeMap<String, String>();
  final localized = SplayTreeMap<String, SplayTreeMap<String, String>>();
  for (final slot in configured.keys.toList()..sort()) {
    final value = configured[slot]!;
    final text = value.baseText(defaultLocale);
    for (final plistKey in iosUsageDescriptionSlots[slot]!) {
      base[plistKey] = text;
      value.byLocale.forEach((locale, localeText) {
        (localized[locale] ??= SplayTreeMap<String, String>())[plistKey] =
            localeText;
      });
    }
  }

  final template = c.out.text(infoPlist);
  if (template == null) {
    c.fail('template_file_missing', 'the template has no "$infoPlist"');
    return;
  }
  final added = StringBuffer();
  for (final e in base.entries) {
    final pair = '\t<key>${e.key}</key>\n'
        '\t<string>${_xmlEscape(e.value)}</string>';
    if (!template.contains('\t<key>${e.key}</key>\n')) {
      added.writeln(pair);
      continue;
    }
    // The escaped text holds no "<", so the string element ends at the first
    // one; replaceOnce reports a template that has the key twice.
    final entry = RegExp('\t<key>${RegExp.escape(e.key)}</key>\n'
        r'\t<string>[^<]*</string>');
    if (!c.replaceOnce(infoPlist, entry, pair, what: '${e.key} entry')) {
      return;
    }
  }
  if (localized.isNotEmpty) {
    added
      ..writeln('\t<key>CFBundleLocalizations</key>')
      ..writeln('\t<array>');
    for (final locale in localized.keys) {
      added.writeln('\t\t<string>${_xmlEscape(locale)}</string>');
    }
    added.writeln('\t</array>');
  }
  if (added.isNotEmpty) {
    const anchor =
        '\t<key>GMSApiKey</key>\n\t<string>\$(GMS_API_KEY)</string>\n';
    if (!c.replaceOnce(
        infoPlist, RegExp(RegExp.escape(anchor)), '$anchor$added',
        what: 'GMSApiKey entry')) {
      return;
    }
  }
  if (localized.isEmpty) {
    return;
  }
  for (final e in localized.entries) {
    c.write('ios/Runner/${e.key}.lproj/InfoPlist.strings',
        _infoPlistStrings(e.key, e.value));
  }
  _registerLocalizations(c, localized.keys.toList());
}

/// An Apple `.strings` file: `"<key>" = "<sentence>";` per line, sorted by key,
/// UTF-8 (Xcode has read UTF-8 `.strings` files for years; the file reference
/// says `fileEncoding = 4`). A purpose string holds no control character (the
/// manifest refuses one), so `"` and `\` are the only characters to escape.
String _infoPlistStrings(String locale, Map<String, String> texts) {
  final b = StringBuffer()
    ..writeln('/* InfoPlist.strings ($locale): generated from')
    ..writeln(' * merchant.manifest.json by the merchant source generator.')
    ..writeln(' * Do not edit by hand: change the merchant settings and')
    ..writeln(' * generate a new export. */');
  for (final e in texts.entries) {
    b.writeln('"${_stringsEscape(e.key)}" = "${_stringsEscape(e.value)}";');
  }
  return b.toString();
}

String _stringsEscape(String s) =>
    s.replaceAll(r'\', r'\\').replaceAll('"', r'\"');

/// Registers `<locale>.lproj/InfoPlist.strings` in `project.pbxproj`: one
/// `PBXFileReference` per locale, one `PBXVariantGroup` named
/// `InfoPlist.strings` holding them, that group in the Runner group and in the
/// target's Resources build phase, and the locales in `knownRegions`. It is
/// exactly the shape Xcode already uses for the two storyboards.
///
/// UNVERIFIED by a build: no Xcode runs here. What is verified is that the file
/// stays well formed (`test/native/helpers/ios_pbxproj.dart`: ids unique,
/// every reference resolved and of the right kind, no orphan, sections sorted)
/// and that every object the registration needs is there.
void _registerLocalizations(GenerationContext c, List<String> locales) {
  const path = 'ios/Runner.xcodeproj/project.pbxproj';
  var text = c.out.text(path);
  if (text == null) {
    c.fail('template_file_missing', 'the template has no "$path"');
    return;
  }

  // Every id the file already uses, so a derived id can never shadow one.
  final taken = RegExp(r'\b[0-9A-F]{24}\b')
      .allMatches(text)
      .map((m) => m.group(0)!)
      .toSet();
  final groupId = _pbxObjectId(c, 'ios/Runner/InfoPlist.strings', taken);
  final buildFileId =
      _pbxObjectId(c, 'ios/Runner/InfoPlist.strings in Resources', taken);
  final fileIds = <String, String>{};
  for (final locale in locales) {
    final id =
        _pbxObjectId(c, 'ios/Runner/$locale.lproj/InfoPlist.strings', taken);
    if (id == null) return;
    fileIds[locale] = id;
  }
  if (groupId == null || buildFileId == null) {
    return;
  }

  final fileRefs = <String>[
    for (final locale in locales)
      '\t\t${fileIds[locale]} /* $locale */ = {isa = PBXFileReference; '
          'fileEncoding = 4; lastKnownFileType = text.plist.strings; '
          'name = ${_pbxToken(locale)}; '
          'path = ${_pbxToken('$locale.lproj/InfoPlist.strings')}; '
          'sourceTree = "<group>"; };\n',
  ];
  final variantGroup = StringBuffer()
    ..writeln('\t\t$groupId /* InfoPlist.strings */ = {')
    ..writeln('\t\t\tisa = PBXVariantGroup;')
    ..writeln('\t\t\tchildren = (');
  for (final locale in locales) {
    variantGroup.writeln('\t\t\t\t${fileIds[locale]} /* $locale */,');
  }
  variantGroup
    ..writeln('\t\t\t);')
    ..writeln('\t\t\tname = InfoPlist.strings;')
    ..writeln('\t\t\tsourceTree = "<group>";')
    ..writeln('\t\t};');
  final buildFile = '\t\t$buildFileId /* InfoPlist.strings in Resources */ = '
      '{isa = PBXBuildFile; fileRef = $groupId /* InfoPlist.strings */; };\n';

  final sections = <String, List<String>>{
    'PBXBuildFile': <String>[buildFile],
    'PBXFileReference': fileRefs,
    'PBXVariantGroup': <String>[variantGroup.toString()],
  };
  for (final e in sections.entries) {
    final next = _insertIntoSection(text!, e.key, e.value);
    if (next == null) {
      c.fail('template_anchor_missing',
          '"$path" must contain exactly one sorted ${e.key} section');
      return;
    }
    text = next;
  }

  // The group the file shows up in, the phase that copies it, and the regions
  // Xcode offers. The lists are not id-sorted in the file, so each entry is
  // appended at the end of its list.
  text = _replaceOne(
      c,
      path,
      text!,
      _runnerGroupChildren,
      (m) => '${m.group(1)}'
          '\t\t\t\t$groupId /* InfoPlist.strings */,\n'
          '${m.group(2)}',
      'Runner group children list');
  if (text == null) return;
  text = _replaceOne(
      c,
      path,
      text,
      _resourcesPhaseFiles,
      (m) => '${m.group(1)}'
          '\t\t\t\t$buildFileId /* InfoPlist.strings in Resources */,\n'
          '${m.group(2)}',
      'Resources build phase file list');
  if (text == null) return;
  text = _replaceOne(c, path, text, _knownRegions, (m) {
    final present = <String>{
      for (final line in m.group(2)!.split('\n'))
        if (line.trim().isNotEmpty)
          line.trim().replaceAll(RegExp(r'^"|",$|,$'), ''),
    };
    final extra = locales.where((l) => !present.contains(l)).toList()..sort();
    return '${m.group(1)}${m.group(2)}'
        '${extra.map((l) => '\t\t\t\t${_pbxToken(l)},\n').join()}'
        '${m.group(3)}';
  }, 'knownRegions list');
  if (text == null) return;

  c.out.writeText(path, text, executable: c.out.file(path)!.executable);
}

final RegExp _runnerGroupChildren = RegExp(r'(\t\t[0-9A-F]{24} /\* Runner \*/'
    r' = \{\n\t\t\tisa = PBXGroup;\n\t\t\tchildren = \(\n'
    r'(?:\t\t\t\t[^\n]*\n)*)(\t\t\t\);\n)');

final RegExp _resourcesPhaseFiles =
    RegExp(r'(isa = PBXResourcesBuildPhase;\n(?:\t\t\t[A-Za-z]+ = [^\n]*\n)*'
        r'\t\t\tfiles = \(\n(?:\t\t\t\t[^\n]*\n)*)(\t\t\t\);\n)');

final RegExp _knownRegions =
    RegExp(r'(\t\t\tknownRegions = \(\n)((?:\t\t\t\t[^\n]*\n)*)(\t\t\t\);\n)');

/// [anchor] must match [text] exactly once; [build] turns that match into its
/// replacement. A missing or ambiguous anchor is a template defect, reported
/// like [GenerationContext.replaceOnce] does.
String? _replaceOne(GenerationContext c, String path, String text,
    RegExp anchor, String Function(RegExpMatch m) build, String what) {
  final matches = anchor.allMatches(text).toList();
  if (matches.length != 1) {
    c.fail(
        matches.isEmpty
            ? 'template_anchor_missing'
            : 'template_anchor_ambiguous',
        '"$path" must contain exactly one $what, found ${matches.length}');
    return null;
  }
  final m = matches.single;
  return text.replaceRange(m.start, m.end, build(m));
}

/// A deterministic 24-hex object id for [key]: the first 24 hex digits of its
/// SHA-256, upper case, re-hashed with a counter while the id is in [taken]
/// (every id the file already uses, plus every id handed out before). The ids
/// therefore depend on nothing but the project file and the paths, so two runs
/// of the generator write the same project.
String? _pbxObjectId(GenerationContext c, String key, Set<String> taken) {
  for (var round = 0; round < 64; round++) {
    final id = sha256OfString(round == 0 ? key : '$key#$round')
        .substring(0, 24)
        .toUpperCase();
    if (taken.add(id)) {
      return id;
    }
  }
  c.fail('pbxproj_object_id_exhausted',
      'no free Xcode object id could be derived for "$key"');
  return null;
}

final RegExp _pbxEntryStart = RegExp(r'^\t\t[0-9A-F]{24} ', multiLine: true);
final RegExp _pbxPlainToken = RegExp(r'^[A-Za-z0-9_./]+$');

/// A pbxproj value: bare when it holds only what Xcode leaves unquoted, else
/// quoted (a locale such as `pt-BR` carries a hyphen).
String _pbxToken(String value) =>
    _pbxPlainToken.hasMatch(value) ? value : '"$value"';

/// Inserts [entries] into the `/* Begin <section> section */` block of [text],
/// keeping it sorted by object id the way Xcode writes it. Null when the
/// section is missing, ambiguous or not shaped as expected.
String? _insertIntoSection(String text, String section, List<String> entries) {
  final begin = '/* Begin $section section */\n';
  final end = '/* End $section section */\n';
  final from = text.indexOf(begin);
  if (from < 0 || text.indexOf(begin, from + 1) >= 0) {
    return null;
  }
  final bodyStart = from + begin.length;
  final bodyEnd = text.indexOf(end, bodyStart);
  if (bodyEnd < 0) {
    return null;
  }
  final body = text.substring(bodyStart, bodyEnd);
  final starts = _pbxEntryStart.allMatches(body).map((m) => m.start).toList();
  if (starts.isEmpty || starts.first != 0) {
    return null;
  }
  final all = <String>[
    for (var i = 0; i < starts.length; i++)
      body.substring(
          starts[i], i + 1 < starts.length ? starts[i + 1] : body.length),
    ...entries,
  ]..sort((a, b) => a.substring(2, 26).compareTo(b.substring(2, 26)));
  return text.replaceRange(bodyStart, bodyEnd, all.join());
}

/// The Interface Builder colour element for `#RRGGBB` (components in 0..1).
String _storyboardColor(String hex) {
  double part(int from) =>
      int.parse(hex.substring(from, from + 2), radix: 16) / 255;
  return '<color key="backgroundColor" red="${part(1)}" green="${part(3)}" '
      'blue="${part(5)}" alpha="1" colorSpace="custom" '
      'customColorSpace="sRGB"/>';
}

String _bool(bool v) => v ? '\t<true/>' : '\t<false/>';

Map<String, Object?> _map(Object? v) =>
    v is Map ? v.cast<String, Object?>() : const <String, Object?>{};

String _string(Object? v) => v is String ? v : '';

String _xmlEscape(String s) => s
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');

/// `123-abc.apps.googleusercontent.com` -> `com.googleusercontent.apps.123-abc`.
String _reversedClientId(String clientId) {
  const suffix = '.apps.googleusercontent.com';
  if (!clientId.endsWith(suffix)) {
    return '';
  }
  return 'com.googleusercontent.apps.${clientId.substring(0, clientId.length - suffix.length)}';
}

final RegExp _declaration =
    RegExp(r'^([A-Z][A-Z0-9_]*)[ \t]*=', multiLine: true);

/// The unconditional merchant variables Template.xcconfig declares (signing
/// settings are template constants, not merchant variables).
Set<String>? _templateVariables(String? xcconfig) {
  if (xcconfig == null) {
    return null;
  }
  return {
    for (final m in _declaration.allMatches(xcconfig))
      if (!m.group(1)!.startsWith('CODE_SIGN_')) m.group(1)!,
  };
}

/// An xcconfig value is the rest of the line: it cannot hold a line break or
/// `//` (a comment), and a `$(` would be expanded by Xcode.
String? _xcconfigValueProblem(String value) {
  if (value.contains('\n') || value.contains('\r')) {
    return 'a value cannot hold a line break';
  }
  if (value.contains('//')) {
    return 'a value cannot hold "//" (it starts an xcconfig comment)';
  }
  if (value.contains(r'$(') || value.contains(r'${')) {
    return 'a value cannot hold a build-setting reference';
  }
  if (value != value.trim()) {
    return 'a value cannot start or end with whitespace';
  }
  return null;
}
