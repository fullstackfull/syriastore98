# Keep rules for the release variant (OI-029).
#
# The rule for being in this file: a library gets an app-level rule ONLY when it
# ships no consumer rules of its own. That was checked against the resolved
# release classpath (./gradlew :app:dependencies --configuration
# releaseRuntimeClasspath), not assumed:
#
#   gson 2.13.2             ships META-INF/proguard/gson.pro   -> no rule here
#   Firebase AARs           ship proguard.txt                  -> no rule here
#   Facebook SDK AARs       ship proguard.txt                  -> no rule here
#   PdfiumAndroid 1.9.8     ships NOTHING                      -> rule below
#
# Anything added here later should carry the same kind of evidence, so the next
# person can delete it when the dependency starts shipping its own rules.

# PDFium's Java surface is driven from C++ across JNI, by name. PdfiumCore
# declares 26 native methods, and the native side constructs PdfDocument, its
# Bookmark/Link/Meta inner classes and util.Size/SizeF and throws
# PdfPasswordException. R8 would rename all of it and PDF preview would fail at
# runtime with no compile-time warning, because the AAR carries no consumer
# rules (VERIFIED: PdfiumAndroid-1.9.8.aar has no META-INF/proguard entry).
-keep class com.shockwave.pdfium.** { *; }

# Every plugin with native code resolves its Java callbacks by name. Keeping the
# names of classes that declare native methods is the minimal, general form of
# that: it keeps the names R8 must not change and still lets R8 shrink and
# rename everything else in those classes' packages.
-keepclasseswithmembernames class * {
    native <methods>;
}
