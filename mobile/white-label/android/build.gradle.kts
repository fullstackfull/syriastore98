// This app's bundle carries file names that are not ASCII: the pharmacy health
// categories are Arabic. Gradle reads file names through the JVM's
// `sun.jnu.encoding`, which follows the operating system's locale and is
// IGNORED when passed as `-Dsun.jnu.encoding` (verified on JDK 21). On a
// machine with no locale — a plain container image, several CI images — those
// assets cannot be read at all, and the build dies much later inside
// `:app:compileFlutterBuildDebug` with `Could not stat file <name>`, which
// names neither the cause nor the cure.
//
// This asks the only question that matters — can this machine read the files
// the app ships? — instead of judging the locale's name, so a machine that
// spells its locale differently but reads the bundle is never refused.
run {
    val assets = rootProject.file("../assets")
    // Deliberately NOT filtered by `isFile`: a name the machine cannot decode
    // fails every stat, so `isFile` is false for exactly the entries worth
    // catching and a filter on it would hide them (verified on JDK 21:
    // such an entry reports exists=false, isFile=false, canRead=false).
    val unreadable = assets.walkTopDown().firstOrNull { !it.exists() }
    if (unreadable != null) {
        throw GradleException(
            "This build cannot read its own assets: " +
                "${unreadable.path} is listed but unreadable. The usual cause " +
                "is a machine with no locale: the JVM is decoding file names " +
                "with sun.jnu.encoding=" +
                "${System.getProperty("sun.jnu.encoding")}, and this app " +
                "ships assets whose names are not ASCII (the Arabic health " +
                "categories). Set LANG (for example LANG=C.UTF-8) in the " +
                "environment that starts Gradle and build again — passing " +
                "-Dsun.jnu.encoding has no effect on a running JVM. If a " +
                "Gradle daemon is already running with the old locale, stop " +
                "it first: ./gradlew --stop",
        )
    }
}

allprojects {
    repositories {
        google()
        mavenCentral()
    }
}

// OI-064: `facebook_app_events` declares the Facebook Android SDK as the open
// range `[18.0,19.0)` (its own android/build.gradle). An open range means two
// merchants building the same generated source on different days can ship
// different native code, and nothing in the tree records which version was
// shipped — the one thing a white-label pipeline cannot afford, because every
// merchant publishes their own binary under their own account.
//
// This pins the module to the version this project has actually built and
// verified against (it is inside the plugin's own range, so nothing is
// upgraded or downgraded here). It is written once, in source control, for
// every subproject including the plugin module; the evidence for the version
// is `docs/legal/native-dependencies.json`, and a test keeps the two equal.
//
// Raising it is a deliberate act: change the constant, regenerate the
// evidence, and build an APK before trusting it.
val pinnedFacebookAndroidSdk = "18.3.0"

subprojects {
    configurations.configureEach {
        resolutionStrategy.eachDependency {
            if (requested.group == "com.facebook.android" &&
                requested.name == "facebook-android-sdk"
            ) {
                useVersion(pinnedFacebookAndroidSdk)
                because(
                    "an open version range would let two merchants ship " +
                        "different native code from the same source (OI-064)",
                )
            }
        }
    }
}

val newBuildDir: Directory = rootProject.layout.buildDirectory.dir("../../build").get()
rootProject.layout.buildDirectory.value(newBuildDir)

subprojects {
    val newSubprojectBuildDir: Directory = newBuildDir.dir(project.name)
    project.layout.buildDirectory.value(newSubprojectBuildDir)
    project.evaluationDependsOn(":app")
}

// ============================================
// الحل النهائي: لا afterEvaluate على الإطلاق
// ============================================
subprojects {
    // إجبار Java compile tasks على 21
    tasks.withType<JavaCompile>().configureEach {
        sourceCompatibility = "21"
        targetCompatibility = "21"
    }

    // إجبار Kotlin compile tasks على 21
    tasks.withType<org.jetbrains.kotlin.gradle.tasks.KotlinCompile>().configureEach {
        compilerOptions {
            jvmTarget.set(org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_21)
        }
    }
}

tasks.register<Delete>("clean") {
    delete(rootProject.layout.buildDirectory)
}