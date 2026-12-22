import java.util.Properties
import java.io.FileInputStream

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("dev.flutter.flutter-gradle-plugin")
}

// Firebase is merchant configuration, not part of the template: the
// google-services plugin (declared, `apply false`, in settings.gradle.kts) is
// applied only when the merchant's android/app/google-services.json is present.
// Without the file the app still builds and runs; the Dart layer reports
// Firebase as unconfigured instead of failing (docs/architecture/TEMPLATE-CONTRACT.md,
// section 4). The file is never created or edited here.
if (file("google-services.json").exists()) {
    apply(plugin = "com.google.gms.google-services")
}

// >>> release-signing-guard
// tool/test_release_signing_guard.sh runs exactly this block (between the two
// markers) against a toy Gradle project, so keep it free of AGP/Flutter types.
val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")

if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(FileInputStream(keystorePropertiesFile))
}

// Release signing policy (see docs/architecture/BUILD-AND-RELEASE-STRATEGY.md):
//  - a complete android/key.properties (storeFile that exists, storePassword,
//    keyAlias, keyPassword), or the four android.injected.signing.* properties
//    that Android Studio / CI pass  -> release builds are signed with that key.
//  - neither                        -> release builds that sign or package FAIL
//    with an explanation, unless -PallowDebugSignedRelease=true (or
//    ALLOW_DEBUG_SIGNED_RELEASE=true) is passed for a throw-away local build.
//  Debug/profile builds, lint, unit tests and compilation of the release
//  variant never sign anything and are not affected. Before this policy every
//  release was silently signed with the debug keystore, which no store accepts
//  and which cannot be rotated or shared safely.
val missingKeystoreKeys = listOf("storeFile", "storePassword", "keyAlias", "keyPassword")
    .filter { keystoreProperties.getProperty(it).isNullOrBlank() }
val keystoreFileMissing = missingKeystoreKeys.isEmpty() &&
    !file(keystoreProperties.getProperty("storeFile")).isFile
val hasReleaseKeystore = missingKeystoreKeys.isEmpty() && !keystoreFileMissing
val hasInjectedSigning = listOf("store.file", "store.password", "key.alias", "key.password")
    .all { !(project.findProperty("android.injected.signing.$it") as String?).isNullOrBlank() }
val allowDebugSignedRelease =
    (project.findProperty("allowDebugSignedRelease") as String?)?.toBoolean() == true ||
    System.getenv("ALLOW_DEBUG_SIGNED_RELEASE") == "true"
// Product flavours may contain "_" (Flutter's own docs use "foo_bar"), so allow it.
val releaseSigningTask =
    Regex("^(assemble|bundle|package|sign|validateSigning|install)[A-Za-z0-9_]*Release[A-Za-z0-9_]*$")

gradle.taskGraph.whenReady {
    val buildsRelease = allTasks.any { it.project == project && releaseSigningTask.matches(it.name) }
    val signedWithReleaseKey = hasReleaseKeystore || hasInjectedSigning
    if (buildsRelease && !signedWithReleaseKey && !allowDebugSignedRelease) {
        val why = when {
            !keystorePropertiesFile.exists() -> "android/key.properties is missing"
            missingKeystoreKeys.isNotEmpty() ->
                "android/key.properties is incomplete (missing: ${missingKeystoreKeys.joinToString(", ")})"
            else -> "the storeFile named in android/key.properties does not exist"
        }
        throw GradleException(
            "Release signing is not configured: $why, so this release build " +
            "would be signed with the DEBUG keystore. Provide the release keystore " +
            "(storeFile, storePassword, keyAlias, keyPassword), or pass " +
            "-PallowDebugSignedRelease=true for a local, non-distributable build."
        )
    }
    if (buildsRelease && !signedWithReleaseKey && allowDebugSignedRelease) {
        logger.warn("WARNING: release build signed with the DEBUG keystore (allowDebugSignedRelease). Do not distribute this artifact.")
    }
}
// <<< release-signing-guard

// >>> merchant-config
// Merchant build inputs (docs/architecture/TEMPLATE-CONTRACT.md, section 4):
// android/merchant.properties is a plain key=value file (UTF-8) that the merchant
// generator overwrites; it holds no secret and no signing material. A missing
// file, or a missing/blank key, means the template value below, so the template
// itself builds. The application id is validated here, before any Android type is
// touched, and a bad one fails the build with a message naming the file.
// tool/test_merchant_properties_block.sh runs exactly this block against a toy
// Gradle project, so keep it free of AGP/Flutter types and free of any other
// file's marker text.
val merchantTemplateDefaults = mapOf(
    "applicationId" to "com.example.whitelabel",
    "fcmChannelId" to "default_channel",
    "mapsApiKey" to "",
    "metaAdvertiserId" to "false",
    "metaAutoInit" to "false",
    "metaAutoLogEvents" to "false",
)
val merchantProperties = Properties()
val merchantPropertiesFile = rootProject.file("merchant.properties")
if (merchantPropertiesFile.exists()) {
    merchantPropertiesFile.reader(Charsets.UTF_8).use { merchantProperties.load(it) }
}
merchantProperties.stringPropertyNames()
    .filter { it !in merchantTemplateDefaults }
    .sorted()
    .forEach { logger.warn("android/merchant.properties: unknown key \"$it\" is ignored") }

fun merchantValue(key: String): String =
    merchantProperties.getProperty(key)?.trim()?.takeIf { it.isNotEmpty() }
        ?: merchantTemplateDefaults.getValue(key)

val merchantApplicationId = merchantValue("applicationId")
if (!Regex("""^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$""").matches(merchantApplicationId)) {
    throw GradleException(
        "android/merchant.properties: applicationId \"$merchantApplicationId\" is not a valid " +
        "Android application id (lower-case, dot-separated segments that start with a " +
        "letter, for example com.example.myshop)."
    )
}
listOf("metaAdvertiserId", "metaAutoInit", "metaAutoLogEvents").forEach { key ->
    if (merchantValue(key) != "true" && merchantValue(key) != "false") {
        throw GradleException(
            "android/merchant.properties: $key must be \"true\" or \"false\" (got \"${merchantValue(key)}\")."
        )
    }
}
// Fed to manifestPlaceholders: ${mapsApiKey}, ${fcmChannelId}, ${metaAutoInit}, ...
val merchantManifestPlaceholders: Map<String, String> = mapOf(
    "fcmChannelId" to merchantValue("fcmChannelId"),
    "mapsApiKey" to merchantValue("mapsApiKey"),
    "metaAdvertiserId" to merchantValue("metaAdvertiserId"),
    "metaAutoInit" to merchantValue("metaAutoInit"),
    "metaAutoLogEvents" to merchantValue("metaAutoLogEvents"),
)
// <<< merchant-config

android {
    namespace = "app.whitelabel.core"
    compileSdk = 36
    ndkVersion = "28.2.13676358"

    compileOptions {
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_21
        targetCompatibility = JavaVersion.VERSION_21
    }

    defaultConfig {
        multiDexEnabled = true
        applicationId = merchantApplicationId
        manifestPlaceholders.putAll(merchantManifestPlaceholders)
        minSdk = flutter.minSdkVersion
        targetSdk = 36
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        create("release") {
            keyAlias = keystoreProperties["keyAlias"] as String?
            keyPassword = keystoreProperties["keyPassword"] as String?
            storeFile = keystoreProperties["storeFile"]?.let { file(it as String) }
            storePassword = keystoreProperties["storePassword"] as String?
        }
    }

    buildTypes {
        getByName("release") {
            // Release shrinking, OI-029. OFF by default and ON with
            // -PenableShrinking=true or ENABLE_SHRINKING=true.
            //
            // Why not on by default: R8 renames and removes code, and the
            // failures that follow are runtime failures in a release binary —
            // a plugin whose Java is reached from C++ by name, a model class
            // a library deserialises reflectively. This project has never run
            // on a device or an emulator, so turning it on by default would
            // ship every merchant a binary whose behaviour nobody has
            // observed. The switch exists so the shrunk build can be measured
            // and then smoke-tested on a device; flip the default in the same
            // change that records that device run.
            val enableShrinking =
                (project.findProperty("enableShrinking") as String?)
                        ?.toBoolean() == true ||
                    System.getenv("ENABLE_SHRINKING") == "true"
            isMinifyEnabled = enableShrinking
            isShrinkResources = enableShrinking
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro",
            )
            // The debug fallback is only reachable with allowDebugSignedRelease;
            // otherwise the taskGraph check above fails the build first.
            signingConfig = if (hasReleaseKeystore) {
                signingConfigs.getByName("release")
            } else {
                signingConfigs.getByName("debug")
            }
        }
    }
}

kotlin {
    jvmToolchain(21)
}

flutter {
    source = "../.."
}

dependencies {
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.5")
    implementation("com.google.firebase:firebase-messaging:23.4.1")
}