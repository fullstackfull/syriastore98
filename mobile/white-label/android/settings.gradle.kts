pluginManagement {
    val flutterSdkPath = run {
        val properties = java.util.Properties()
        file("local.properties").inputStream().use { properties.load(it) }
        val flutterSdkPath = properties.getProperty("flutter.sdk")
        require(flutterSdkPath != null) { "flutter.sdk not set in local.properties" }
        flutterSdkPath
    }

    includeBuild("$flutterSdkPath/packages/flutter_tools/gradle")

    repositories {
        // The plugin portal first, because this block resolves PLUGIN MARKERS
        // and the portal is their canonical home; google() serves AGP; Maven
        // Central is the fallback. Order matters here in practice as well as in
        // principle: Maven Central answers 429 to this network after a handful
        // of sequential requests, and a marker it refuses makes Gradle report
        // the plugin as "not found in any of the following sources" (OI-061).
        gradlePluginPortal()
        google()
        mavenCentral()
    }
}

// AGP 9.1.0 + KGP 2.4.0 + Gradle 9.3.1 was attempted on 2026-10-28 and
// REVERTED, with one blocker, in a dependency (OI-061 / D-037):
// `flutter_inappwebview_android` 1.1.3 — the current *stable* release, from
// 2024-10-02 — calls `getDefaultProguardFile('proguard-android.txt')` in its
// own `android/build.gradle`, and AGP 9 removed that file ("no longer
// supported since it includes -dontoptimize"). It is 1 of the 53 plugin build
// files in the pub cache that do this, and no plugin reaches into
// `com.android.build.gradle.*` at all, so the rest of the upgrade worked:
// Gradle 9.3.1 verified, every plugin marker resolved, Flutter's own Gradle
// plugin compiled under KGP 2.4.0, and more than forty plugin projects
// configured under AGP 9.1.0 through the public-DSL Java 21 forcing below.
// The fix exists upstream only in `1.2.0-beta.3`; a pre-release of the WebView
// package is not something a commercial app ships. Retry when
// `flutter_inappwebview_android` 1.2.0 is stable (or sooner if Flutter
// promotes its warn floors, which would force it).
plugins {
    id("dev.flutter.flutter-plugin-loader") version "1.0.0"
    id("com.android.application") version "8.11.1" apply false
    id("org.jetbrains.kotlin.android") version "2.2.20" apply false
    id("com.google.gms.google-services") version "4.4.1" apply false
}

include(":app")

// Every Flutter plugin module is an Android library, and most of them still
// declare Java 8 or 11 while this app compiles at 21. Without forcing the
// level, javac rejects the mix ("source option 8 is no longer supported") and
// Kotlin's jvmTarget disagrees with Java's target.
//
// This is done through the PUBLIC DSL interfaces (`com.android.build.api.dsl`),
// not through `com.android.build.gradle.BaseExtension`, which is an AGP
// implementation class: under AGP 9's new DSL the extension object is a
// decorated `ApplicationExtensionImpl`, and casting it to `BaseExtension`
// raises the ClassCastException AGP's release notes describe. The interfaces
// below are implemented by both the old and the new DSL, so this block does
// not stand in the way of the AGP 9 upgrade (OI-061, D-037).
//
// The root build file configures the same thing a second time at TASK level
// (`JavaCompile.sourceCompatibility`, `KotlinJvmCompile.jvmTarget`). Both halves
// are kept: the task level is what finally reaches javac and kotlinc, and the
// extension level is what AGP itself reads when it checks that the Java and
// Kotlin targets agree.
gradle.allprojects {
    afterEvaluate {
        val java21: com.android.build.api.dsl.CompileOptions.() -> Unit = {
            sourceCompatibility = JavaVersion.VERSION_21
            targetCompatibility = JavaVersion.VERSION_21
        }
        if (plugins.hasPlugin("com.android.application")) {
            extensions.configure<com.android.build.api.dsl.ApplicationExtension>("android") {
                compileOptions(java21)
            }
        } else if (plugins.hasPlugin("com.android.library")) {
            extensions.configure<com.android.build.api.dsl.LibraryExtension>("android") {
                compileOptions(java21)
            }
        }
        if (plugins.hasPlugin("org.jetbrains.kotlin.android")) {
            tasks.withType<org.jetbrains.kotlin.gradle.tasks.KotlinCompile>().configureEach {
                compilerOptions {
                    jvmTarget.set(org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_21)
                }
            }
        }
    }
}
