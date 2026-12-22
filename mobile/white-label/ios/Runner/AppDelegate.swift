import UIKit
import Flutter
import Firebase
import GoogleMaps
import flutter_downloader
import FBSDKCoreKit
import FBSDKLoginKit

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    // Facebook: only for a build that carries a Facebook app id. The generator
    // writes FacebookAppID into Info.plist when the merchant has a Facebook
    // app; the template and a Facebook-less merchant have none, and the SDK is
    // left alone.
    if infoPlistString("FacebookAppID") != nil {
      ApplicationDelegate.shared.application(
          application,
          didFinishLaunchingWithOptions: launchOptions
      )
    }
    // Firebase: configured natively only when a GoogleService-Info.plist is in
    // the bundle. The "Copy Merchant Firebase Config" build phase puts the
    // merchant's file there. The template has none, and configure() without
    // one aborts at launch, before Flutter and the Dart-side "Firebase is not
    // configured" state ever run.
    if Bundle.main.path(forResource: "GoogleService-Info", ofType: "plist") != nil {
      FirebaseApp.configure()
    }
    // Google Maps: the key is Info.plist's GMSApiKey (GMS_API_KEY in
    // Merchant.xcconfig), never a literal in Swift.
    GMSServices.provideAPIKey(mapsApiKey())
    FlutterDownloaderPlugin.setPluginRegistrantCallback(registerPlugins)
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
  }
}

private func registerPlugins(registry: FlutterPluginRegistry) {
    if (!registry.hasPlugin("FlutterDownloaderPlugin")) {
       FlutterDownloaderPlugin.register(with: registry.registrar(forPlugin: "FlutterDownloaderPlugin")!)
    }
}

/// The trimmed, non-empty string value of an Info.plist key, or nil. A build
/// setting that is undefined or empty expands to "" inside a plist, so an
/// empty value means "not configured", the same as a missing key.
private func infoPlistString(_ key: String) -> String? {
  guard let raw = Bundle.main.object(forInfoDictionaryKey: key) as? String else {
    return nil
  }
  let value = raw.trimmingCharacters(in: .whitespacesAndNewlines)
  return value.isEmpty ? nil : value
}

/// The Google Maps API key of this build. The Maps SDK aborts the first time a
/// map is created if no key was provided, so a build without one (the
/// template) still hands it a key, and an inert one: the .invalid top-level
/// domain never resolves, so maps show the SDK's unauthorised state instead of
/// the app crashing.
private func mapsApiKey() -> String {
  return infoPlistString("GMSApiKey") ?? "template.invalid"
}
