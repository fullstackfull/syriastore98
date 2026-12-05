# OPS-001 — the three new integration-failure rows, measured in a browser

**What this is.** `/platform/operations` read with the compositing text-node walk in all four
combinations, after the mail, SMS and payment-verification rails gained their own rows. Produced by
`tests/Support/bin/measure-superadmin-premium-live.cjs`, whose own header states its preconditions.

**Result.** 4 of 4 cells measured · **0 contrast findings** · 0 premise failures · 0 unreachable ·
four distinct capture hashes. `run.log` is the verbatim output.

| cell | theme | body background | dir | text / control / icon findings |
|---|---|---|---|---|
| light-en | light | `rgb(249, 250, 251)` | ltr | 0 / 0 / 0 |
| dark-en | dark | `rgb(34, 36, 44)` | ltr | 0 / 0 / 0 |
| light-ar | light | `rgb(249, 250, 251)` | rtl | 0 / 0 / 0 |
| dark-ar | dark | `rgb(34, 36, 44)` | rtl | 0 / 0 / 0 |

**`APP_DEBUG` WAS OFF, AND IT IS MEASURED TWICE RATHER THAN SET ONCE.** The server banner printed
`APP_DEBUG=false`, and the served page and the live DOM both carry **zero** `phpdebugbar` nodes.
`CLAUDE.md` records that with the bar on, a harness reads `span.phpdebugbar-badge` at 3.89:1 and
reports however many badges the bar happens to show — the control is the setting, never a number.

**THE RUN PROVES ITSELF, BECAUSE "0 FINDINGS" AND "THE ARM IS INERT" PRINT IDENTICALLY.** The
operations view was NOT changed by this slice — the new rows render through the same generic row
loop and the same `ss-stat__hint` cells as the rows already there — so a reader could reasonably
ask whether the walk read the new rows at all. Measured, in two independent ways:

1. **A known-bad control, injected and caught.** `#9a9a9a` on `#b4b4b4` (≈1.4:1) was put on the
   `<th scope="row">` of exactly three new rows (`mail_failures`, `sms_failures`,
   `verification_failures_by_reason`) and the harness re-run: **`text-fail=3` in every one of the
   four cells, 12 findings in 2 groups, exit 1**. Reverted, views cleared, re-run clean. So the
   zero above is attributable to the page and not to an instrument that read nothing.
   (`php artisan view:clear` between the two runs is not optional — `CLAUDE.md` records that Blade
   recompiles only on a NEWER mtime, so a reverted mutation can otherwise stay live.)
2. **The rows carry real figures.** The fixture holds 9 `platform_integration_failures` rows across
   all four kinds, and the served page prints `twilio (1)`, `otp_provider (2)`, `tap (1)`,
   `stripe (1)`, `the provider said it was not paid (1)` and
   `it could not be established whether it was paid (1)`, with `the last 24 hours` nine times. A
   run against an empty table would have measured the withheld-figure sentence instead and said
   nothing about the figures.

**THE THREE OFF-ORIGIN ABORTS ARE DISPOSITIONED BY MEASUREMENT.** Two are JavaScript
(`cdnjs.cloudflare.com/.../pickadate.js` ×2) and the one stylesheet is
`unpkg.com/leaflet/dist/leaflet.css`. On the live DOM, `[class*="leaflet"]` is **0** and
`[class*="picker"]` is **0**, so no rule in the aborted sheet can match anything the walk read.

**WHAT THIS IS NOT.** It is not human acceptance, and it is not "the RTL rendering, looked at" —
`P06-08` keeps both owed for every Phase 06 surface. A contrast reading is a measurement, and no
measurement is an acceptance. The Arabic sentences themselves have had no human linguistic review.

**How to reproduce.** This worktree had no `database/p2dev.sqlite` (nine of the lane worktrees do
not). It was built from scratch: `php artisan migrate` with `DB_DATABASE`/`CACHE_STORE=file`/
`SESSION_DRIVER=file` **prefixed, never exported** (exporting them points the whole suite at the
fixture and empties it — `serve-dev.sh`'s header records that happening twice), then
`database/seed-p2dev.php` through a bootstrap wrapper (it calls `app()`, so it needs the framework
loaded), then `tests/Support/bin/grant-dev-operator-role.php`, then the nine failure rows, then
`PORT=8947 docs/development/phase-2.5/tools/serve-dev.sh`. The port was checked against
`ss -ltnp` and the serving process's `/proc/<pid>/cwd` was verified to be this worktree before any
figure was read — `CLAUDE.md` records a run that measured another lane's code by taking the
default port.
