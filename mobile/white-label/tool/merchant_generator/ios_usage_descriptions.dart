/// The iOS permission purpose strings a merchant can set
/// (`ios.usage_descriptions`; `docs/architecture/MERCHANT-MANIFEST.md`).
///
/// A purpose string is the sentence iOS shows the shopper in the system
/// permission dialog. It is merchant-visible text in the merchant's own
/// language, so it may not be hard-coded in the reusable template (D-023,
/// D-026): the template keeps one neutral English sentence per key it already
/// carries, a merchant that configures a slot replaces it, and a merchant that
/// does not keeps the template's text exactly as it is.
///
/// One slot is one permission, not one Info.plist key: `location_always` writes
/// both the modern key and the legacy one that iOS 10 and earlier read (the
/// template carries both today), and they always say the same sentence.
library;

/// Slot -> the `Info.plist` keys it writes, in the order they are written.
const Map<String, List<String>> iosUsageDescriptionSlots =
    <String, List<String>>{
  'bluetooth': <String>['NSBluetoothAlwaysUsageDescription'],
  'calendars': <String>['NSCalendarsUsageDescription'],
  'camera': <String>['NSCameraUsageDescription'],
  'contacts': <String>['NSContactsUsageDescription'],
  'face_id': <String>['NSFaceIDUsageDescription'],
  'location_always': <String>[
    'NSLocationAlwaysAndWhenInUseUsageDescription',
    'NSLocationAlwaysUsageDescription',
  ],
  'location_when_in_use': <String>['NSLocationWhenInUseUsageDescription'],
  'microphone': <String>['NSMicrophoneUsageDescription'],
  'photo_library': <String>['NSPhotoLibraryUsageDescription'],
  'photo_library_add': <String>['NSPhotoLibraryAddUsageDescription'],
};

/// A purpose string is one sentence: App Store review rejects an empty one and
/// the dialog truncates a long one.
const int iosUsageDescriptionMaxLength = 200;

/// Enough for an app that ships in many languages, few enough that a producer
/// cannot blow up the export with thousands of `.lproj` directories.
const int iosUsageDescriptionMaxLocales = 12;

/// A language code, optionally with a region: `ar`, `en`, `pt-BR`. It is also
/// the name of the `<locale>.lproj` directory the generator writes, so it can
/// hold nothing a path must not.
final RegExp iosUsageDescriptionLocalePattern =
    RegExp(r'^[a-z]{2}(-[A-Z]{2})?$');
