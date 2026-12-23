# Device smoke test (Android and iOS)

**Why this document exists.** Everything in this repository has been verified by reading files, by Dart tests and — since 2026-10-28 — by real Gradle builds. None of it has ever started on a phone. Four recorded decisions and several open issues are explicitly waiting on that one run, and no amount of further static work will close them:

| Waiting on a device | What it blocks |
|---|---|
| **D-021** PDF preview parity | flipping `PDF_PREVIEW_ENGINE` to `native` and removing the nine Syncfusion packages (LIC-3 / LIC-7, OI-038) |
| **D-036** release shrinking | turning R8 and resource shrinking on by default (OI-029); the keep rules are evidence-based but unexercised |
| **D-035** adaptive launcher icons | the mask behaviour of the generated foreground/background pair on API 26+ |
| **OI-004** transport policy | that cleartext is refused in a release build and the legacy TLS bypass is off (D-018) |
| OI-041 notification sound, OI-047 PDF native libraries | a licence question for the sound; the PDF stack's runtime behaviour under R8 |

Status of this document: **PROPOSED procedure, never executed**. Re-checked on 2026-10-28 (Session 8): `adb` is not installed in this container, there is no `/dev/bus/usb` and no device is attached; `/dev/kvm` does not exist and **no** CPU flag `vmx`/`svm` is present, so no emulator can start either; and the host is Linux with no `xcodebuild`, so the iOS half cannot be attempted at all (no device, no emulator: the container has no `/dev/kvm` and the CPU exposes no `vmx`/`svm`, so not even a software-rendered emulator can be started — see `docs/project/PROJECT-STATE.md`).

## What you need

- Android: one phone on **API 26–30** and one on **API 33+** (the adaptive-icon and notification-channel behaviour differ), USB debugging on, `adb` on PATH.
- iOS: a Mac with Xcode, one device **and** one simulator (the simulator cannot verify push delivery or Apple sign-in; the device can).
- The two builds this repository can already produce, from `docs/architecture/BUILD-AND-RELEASE-STRATEGY.md`:
  - template, debug: `LANG=C.UTF-8 flutter build apk --debug --dart-define-from-file=white_label/dev.json`
  - a merchant export, release, signed with **disposable** credentials (never a merchant's real keystore; `tool/` and the strategy document describe the throwaway key).
- For the shrinking pass, the same release build with `-PenableShrinking=true` (D-036).
- The **PDF corpus** in `test/fixtures/pdf/` (eight generated documents, 312 KB in all: standard, multipage, Arabic/RTL, scanned, long, mixed page sizes, truncated and password-protected). Nothing has to be sourced or licensed for check 11.

## The ordered checklist

Each line is one observation with a yes/no answer. Record the answer, the device, the OS version and the build; a screenshot where the check is visual. "Pass" means what is written, not "the app did not crash".

### A. Start-up and configuration
1. Template build, Firebase **unconfigured**: the app starts, reaches the first screen, and shows no crash and no Firebase error dialog. (The template has no `google-services.json` on purpose, D-023.)
2. Merchant build with the merchant's own Firebase file: the app starts and the FCM token is obtained (log line only — do not print the token).
3. The merchant's name, logo and palette are the merchant's, and nothing of another merchant appears anywhere (P3-1, P3-2).
4. `APP_ENV=production` release build: the configuration validator passes at start-up and the app does not fall back to any development default (BLD-2 / OI-030).

### B. Identity and art
5. Launcher icon on API 26+: round mask, square mask and the system's "squircle" all show the generated mark without clipping; no white box, no double background (**D-035**).
6. Splash/launch screen shows the merchant mark and hands over to the first screen without a flash of the wrong colour.
7. Notification icon is the monochrome mark (not the full-colour logo) and the channel sound plays once (OI-041: the inherited sound's provenance is unproven — if the owner replaces it, re-check here).

### C. Language, layout and assets
8. Arabic (RTL) start-up: the whole interface mirrors, the two bundled fonts render Arabic correctly, and no string shows as boxes.
9. Switch to English and back: layout direction follows, no restart needed, no leaked RTL paddings.
10. *(Removed by D-044 — it checked the health module's Arabic-named illustrations. The template has no non-ASCII asset name left, so the runtime side of that case cannot be exercised here any more; the Gradle locale guard stays for merchant bundles, which can still carry such names.)*

### D. The two engine-level decisions (both still undecided)
11. **PDF preview (D-021), now three engines.** On a digital product with a preview file, open the preview with each of `--dart-define=PDF_PREVIEW_ENGINE=syncfusion`, `=native` and `=platform` — the last being `pdfx` on the operating system's own renderer, the candidate that would end the prebuilt-PDFium notice chain (OI-047, D-039). **The documents are in this repository**, generated and provenance-free (`test/fixtures/pdf/`, `python3 tool/generate_pdf_fixtures.py` re-checks them; `index.json` says what each one is for and what each engine is expected to do). Push them with `adb push test/fixtures/pdf /sdcard/Download/` (iOS: AirDrop or the Files app) and open, in this order:
    - `standard-1page.pdf` — it opens at all, and the loading state ends;
    - `multipage-12.pdf` — page count, jump to the last page and back, and the `page / total` indicator follows the scroll;
    - `arabic-rtl.pdf` — Arabic letters **joined** and lines right-aligned, page 1 before page 2 (the pages are images, so selection and search must find nothing);
    - `scanned-3page.pdf` — an image-only document renders and stays legible at pinch zoom;
    - `large-80page.pdf` — page quickly to the end and back ten times, watching memory; close and reopen ten times;
    - `mixed-pages-6.pdf` — six pages of six different sizes: every page framed to its own edge from the first draw. The platform engine is expected to lay pages out at page 1's size and correct them as they scroll into view, visible as a **reflow**; note whether it is tolerable;
    - `corrupt-truncated.pdf` — the shell's **error state with a retry button**, never a crash and never a blank page;
    - `password-user.pdf` — the fixture password is in `index.json` and protects nothing. **Expected, from the code:** Syncfusion prompts and opens it; the `platform` engine fails on **both** Android and iOS, because pdfx forwards the password in Dart and both native sides drop it.
    Two cases the corpus deliberately does not cover: a document **fetched over the network through the app's own downloader** (use any https URL the device can reach — the app must download it, show progress, open it from the temporary file and delete that file on close), and a **very large scan** (20 MB or more) if the owner has one; the corpus stays small so it can live in a public repository. Also compare rendering fidelity and rotation. Neither candidate offers text selection. What only the device can say is whether the platform renderer's output is good enough to ship.
11a. **The failure behaviour, which Session 11 changed in all three engines.** Same digital product, same three defines, and a URL the device can reach.
    - **A document that cannot be loaded** (point the preview at a 404, or at an HTML sign-in page, or serve `corrupt-truncated.pdf`): **all three** engines must now show a message and a **retry** button. The default (`syncfusion`) engine showed a blank white panel with no reason and no way out until this session; if you see that panel, the build predates the fix. Press retry and watch it fetch again rather than stay on its error.
    - **A page that cannot be rasterised, in the `native` engine** (Android only; `onPageError` is what AndroidPdfViewer raises after the document is already open). Hard to force with the corpus; what to check instead is the shape of the failure if it happens: the document **stays open** on the page you were on, a small warning mark appears next to the `page / total` indicator, and the whole preview is **not** replaced by the error state. Before this session a single bad page threw the whole document away.
    - **Two previews, one after the other, without leaving the screen** (`native` or `platform`): open a preview, close it, open a second, then go back to the first product and open it again. Both must render. The temp-file sweep used to delete a file another preview was still using, so the symptom to watch for is the **second** preview reporting a network failure on a document that downloaded fine, or a blank page where the renderer lost its file.
    - **A host that accepts the connection and then stalls** (`syncfusion`): OI-066, **known and not fixed**. The progress bar will run indefinitely and closing the sheet does not stop the transfer, because the package fetches with `http.readBytes` — no timeout, no size cap, no cancellation. The `native` and `platform` engines bound this (30 s connect, 60 s receive, 50 MiB cap, a working cancel) and must fail cleanly. Record what each one does; this observation is the evidence the owner needs for OI-066.

11b. **The bounded fetch for the default engine (OI-066), new and opt-in.** Everything above runs the Syncfusion engine as it has always been: the package fetches the document itself with `http.readBytes` — no timeout, no size cap, no cancellation. Add `--dart-define=PDF_PREVIEW_BOUNDED=true` and run the same previews again. What must be true:
    - **The stalled host now fails cleanly.** The case recorded as "known and not fixed" in 11a: a host that accepts the connection and then sends nothing must now give up (60 s receive) and show the error with a retry, instead of turning for as long as the socket stays open.
    - **Closing the sheet stops the transfer.** Start a preview of a large document on a slow connection and close the sheet; the transfer must stop. On the unbounded default it keeps running.
    - **A document over 50 MiB is refused**, with the "too large" message rather than an out-of-memory kill.
    - **An HTML page served at a `.pdf` URL is refused.** The package's own path only rejects status ≥ 400, so a 200 sign-in page reached its parser.
    - **Nothing is lost.** This is the part only a device can say, and it is the reason the default has not moved: confirm **text selection and copy**, the **password dialog** (`password-user.pdf` from the corpus), **hyperlinks**, **page navigation**, **zoom** (double-tap and pinch), and **Arabic right-to-left** behave exactly as they do without the define. From the package source they must: both constructors build the same widget with the same options and go through one byte-loading path (`syncfusion_flutter_pdfviewer-32.2.9`, `common/pdf_source.dart`, `pdfviewer.dart:2285`). That is an argument from code, not an observation — make the observation.
    - **The page you were on survives a rebuild.** Scroll to page 5, rotate the device, come back: the document must not reload to page 1. (The package compares a rebuilt memory source by identity and then by bytes; the app holds one byte list for the life of the preview to keep that cheap and stable.)
    - **Progress is shown.** The bounded path reports real progress when the host sends a length; the package's own path cannot.
    If all of this holds, the owner can decide whether `PDF_PREVIEW_BOUNDED=true` becomes the default for the Syncfusion engine. **Until then the default is unchanged**, and OI-066 stays open.

12. **Release shrinking (D-036).** Install the shrunk release build and exercise, in this order: PDF preview (PDFium JNI through `proguard-rules.pro`), Firebase messaging, Facebook login, every screen that parses JSON with gson on the native side, the WebView screens, and `awesome_notifications`. R8 failures are silent and late: a screen that works unshrunk and crashes here is the finding.

### E. Sessions, notifications and the flows that only exist on a device
13. **Social login and session cleanup.** Sign in with each provider the merchant enabled (Google, Facebook, Apple on iOS), then sign out: the next start-up must be a clean session, and a second provider must not inherit the first one's state (SEC-6, SEC-8). A provider the merchant did **not** configure must be absent, not broken.
14. **Cold-start notification navigation (NTF-1).** Kill the app, send a notification whose payload targets a screen, tap it: the app must start and land on that screen, not on the home page. Repeat with the app in the background.
15. **Medication reminders (HLT-1).** Schedule a reminder a few minutes out, lock the device, and confirm it fires with the right channel and copy; then confirm it survives a reboot (`RECEIVE_BOOT_COMPLETED`).
15a. *(Removed by D-044 — health data isolation. The module, its stores and its alarms are gone; what remains of the subject is the policy for data already on a device, in `docs/architecture/HEALTH-DATA-OWNERSHIP.md` §8, which needs no device check because no such device exists.)*

16. **A blocked account, in a release build (SEC-9).** With a release binary, have the backend mark the account blocked (staging only, never a real shopper): the session must end, the app must not keep serving cached authenticated screens, and a `block` push must do the same while the app is in the foreground.
17. **Downloads and navigation (digital products).** Download a digital product's file, confirm the progress state, the saved file and that opening it uses the platform viewer; then walk the main navigation stack back and forth and confirm no screen loses its state or leaks a route.
18. **The signed release installs and runs.** Install the APK signed with the merchant's own upload key (not a debug build) and confirm the device accepts the signature and the app starts. This is the one signing fact a build machine cannot establish.

### F. Security and transport
19. **Cleartext (OI-004).** With a release build, point one image or WebView host at `http://` (a local test host, never production): it must fail to load. If it loads, the network security config or App Transport Security is not doing its job — report it, do **not** re-open cleartext.
20. The legacy TLS bypass is off: a host with an invalid certificate must fail in the release build (D-018).
21. Log out: no token, no cached user, no previous merchant's data remains, and the next start-up is a clean session (SEC-6).
22. `adb logcat` during a full pass contains no token, OTP, phone number, e-mail or raw request body (`.claude/rules/security.md`).

### G. Per-merchant inputs that are inert until configured
23. Maps: with no Maps key, the map screen degrades without crashing; with a key, it renders (OI-005).
24. Deep links / universal links: only if the merchant configured hosts; otherwise confirm they are inert.
25. iOS permission dialogs show the merchant's purpose strings in the device language (P3-3), and the tracking prompt appears only in a build that opted in (D-029).

## Collecting the evidence

`tool/device_smoke_test.sh` does the mechanical part for Android: it records the devices, installs an APK you point it at, captures a filtered logcat and takes screenshots into one directory, then writes a report skeleton with the checklist above so answers are filled in next to their evidence. It asserts nothing — a human answers the questions. iOS has no equivalent here: `xcrun simctl` and Xcode's own tooling are the Mac-side path, and nothing in this container can drive them.

```bash
tool/device_smoke_test.sh --apk build/app/outputs/flutter-apk/app-debug.apk --out /tmp/smoke-A
```

## When the pass is done

Put the filled checklist and the screenshots in the pull request (or the owner's private record where a screenshot would show merchant data), then update, in the same change: `docs/project/DECISIONS.md` for whichever of D-021, D-035, D-036 the run settles, `docs/project/OPEN-ISSUES.md` for OI-004 and OI-029, and `docs/project/PROJECT-STATE.md`. Until then, nothing in this repository may be described as device-verified.
