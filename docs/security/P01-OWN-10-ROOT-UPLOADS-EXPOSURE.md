# Root-level `uploads/` is served directly by the webserver

**P1-OWN-10 (#103) · owner decision 11 · escalated 2026-10-23**

Found while verifying the historical-sensitive-data group against the owner's standing instruction
to *"close remaining active code-level disclosure paths"* and to *"escalate any confirmed ongoing
exposure immediately rather than silently ignoring it."* It is **outside P1-OWN-10's own acceptance
criteria**, which is why acting on that row alone would have missed it.

> **RESOLVED 2026-12-08 (D11, owner-authorized).** The 36 non-merchant test artefacts this document
> analyses (one 695-byte generated fixture image committed 36 times, 18 under a doubled
> `uploads/uploads/2/` path) were removed via the prepared, precondition-checked resolver
> `tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply`. The blobs stay reachable
> in the four commits that added them (recoverable; not a history rewrite). The **407 historical
> merchant uploads are untouched and frozen in both directions** by
> `tests/Unit/Security/RootUploadsSetIsFrozenTest`, and `guard-no-new-root-uploads.sh` is green
> against `main` because the diff is empty — nothing was exempted. The measurement-drift discussion
> below ("it is 443 now") is kept as written; the current tracked count is **407** again.

---

## 1. What is exposed

**407 user-uploaded files are tracked in the repository at `uploads/`**, at the repository root
rather than under `public/`.

```
uploads/2/         188 files        uploads/16/     15 files
uploads/uploads/   105 files        uploads/19/     13 files
uploads/15/         45 files        uploads/3/       8 files
uploads/11/         25 files        uploads/18/      3 files
uploads/stylique/    1 file         uploads/receipt/ 1 file
```

The numbered directories are store ids. `uploads/receipt/` holds a payment receipt, which is the
shape of file a customer uploads to prove a bank transfer.

## 2. Why they are reachable, read from the tracked `.htaccess`

Two rules decide it, and both turn on the same condition:

```apache
# .htaccess:23-26  -- the front controller
RewriteCond %{REQUEST_URI} !(\.css|\.js|\.png|\.jpg|\.jpeg|\.gif|robots\.txt|\.ico|...)$ [NC]
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [L]

# .htaccess:33-36  -- the public/ redirector
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_URI} !^/public/
RewriteRule ^(css|assets|...|uploads|storage|installer|js|vendor)/(.*)$ public/$1/$2 [L,NC]
```

For `GET /uploads/2/<file>.jpg`:

1. the front-controller rule is skipped twice over, by the image-extension condition at `:23` and
   again by `!-f`;
2. the `public/` redirector is skipped by `!-f`, because the file **does** exist at the root;
3. so Apache serves `uploads/2/<file>.jpg` from the repository root — **no application, no route,
   no authorisation, no tenant check**.

`.gitignore:` excludes `/public/uploads/`. It does **not** exclude `/uploads/`. That asymmetry is
how the set came to be tracked at all.

## 3. The one condition this rests on, stated rather than assumed

**The webserver's `DocumentRoot` must be the repository root** rather than `public/`. This document
does not have access to the production webserver configuration and does not claim to have verified
it.

The evidence that it *is* the repository root is the `.htaccess` itself: rules `:33-36` exist
precisely to rewrite `/uploads/...`, `/css/...`, `/js/...` and `/vendor/...` into `public/`, which
is only necessary when requests arrive at the root. A deployment whose `DocumentRoot` already
pointed at `public/` would have no use for them.

**The check that settles it, read-only, from anywhere:**

```
curl -sI https://storesyria.com/uploads/receipt/icon.png_1783941141
```

A `200` confirms the exposure is live. A `404` means `DocumentRoot` is already `public/` and this is
latent rather than active. Either way the containment below is correct; only its urgency changes.

## 4. What has been done here, and what has not

| | |
|---|---|
| **Done** | `.github/scripts/guard-no-new-root-uploads.sh` refuses any **newly added** path under `uploads/`, wired into CI next to the `packages/workdo/` guard. Verified to bite: a probe commit adding `uploads/zz/probe.jpg` exits 1 and names the file. |
| **Not done** | The `.htaccess` change that would make the existing 407 unreachable. See below. |
| **Not done, by owner decision** | Deleting the files or rewriting git history. D11: *"Do not delete or rewrite historical user uploads in Git."* |

### Why the `.htaccess` change is prepared but not applied

The containment is one line — drop the `!-f` condition so `/uploads/...` **always** rewrites into
`public/uploads/...`:

```apache
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_URI} !^/public/
RewriteRule ^(css|assets|market_assets|images|landing|storage|installer|js|vendor)/(.*)$ public/$1/$2 [L,NC]
RewriteRule ^uploads/(.*)$ public/uploads/$1 [L,NC]
```

**It is not applied because it can 404 live product images, and this is a running shop.** If any
merchant's current media resolves from the root copy rather than from `public/uploads/`, that
media disappears the moment this ships. Which of the two holds is a fact about the production
filesystem, and this container cannot see it.

**The one check that decides it,** read-only, on the server:

```
ls public/uploads/ | head
comm -13 <(find public/uploads -type f -printf '%P\n' | sort) <(find uploads -type f -printf '%P\n' | sort) | head
```

An empty second result means every root file also exists under `public/`, and the change is free.

## 5. Accepted risk versus remediated exposure

The owner's instruction is to *"clearly distinguish accepted risk from remediated exposure."*

| | status |
|---|---|
| The 407 files remaining in the working tree and in git history | **ACCEPTED RISK** — D11, explicit |
| The set growing with new uploads | **REMEDIATED** — CI guard, verified to bite |
| The files being served unauthenticated over HTTP | **OPEN, ACTIVE pending the §3 check** — containment prepared, held on the §4 check |
| Secret rotation for anything the files may expose | **ACCEPTED RISK** — D7, no rotation now |

## 6. The durable fix, which is neither of the above

Pointing `DocumentRoot` at `public/` removes this entire class — the root-level `uploads/`, the
tracked `.env` deny rule, `vendor/`, `storage/`, the `.git` directory and every other root path —
in one operator action, and it is already on the operator list. The `.htaccess` change above is a
mitigation for as long as that has not happened.

---

## 7. D11's last criterion — "identify files needing separate legal/security handling"

D11's full text is *"leave them in the tree **and in history**; no deletion, no history rewrite,
no force-push; prevent **new** user uploads being committed; document residual exposure; identify
files needing separate legal/security handling; **do not claim preservation removes
confidentiality risk**"*. Six obligations. Five are discharged in §1–§6 above. This section is the
sixth.

**The method, and its limit, stated first.** This is a **structural** classification — paths,
filenames, extensions and counts, produced with `git ls-files uploads`. The files' **contents were
not inspected**, and not for lack of effort: deciding what is in a merchant's screenshot is a human
judgement about a real person's data, and making it from a session that may not even have the right
to look at them would be the wrong way round. So what follows identifies **which files need a human
to look**, which is what D11 asks for, and nothing more.

### The inventory, by what the name says

| | count | what it is | handling |
|---|---:|---|---|
| `Screenshot_<arabic date>.jpg` | **146** | **Device screenshots**, named by the uploader's own OS in Arabic locale | **LOOK FIRST.** See below |
| other `.jpg` / `.png` under a numeric directory | 240 | product and store imagery, by the filename pattern `<id>_<unixtime>_<originalname>` | ordinary residual (§5) |
| `.svg` | 17 | icons and theme assets | ordinary residual |
| `uploads/receipt/icon.png_1783941141` | 1 | the directory name says *receipt*; the file is an **icon** with a mangled extension, not a receipt | ordinary residual — the directory name is the misleading part |
| `uploads/profile/avatar.png` | 1 | the shipped default avatar | not user data |
| `uploads/stylique/…` | 1 | theme asset | not user data |
| `uploads/68_1789477737_1000219049.jpg` | 1 | a stray at the `uploads/` root rather than under a tenant directory | ordinary residual |

**Total 407**, which agrees with `git ls-files uploads | wc -l` and with the count in §1.

### Why the 146 screenshots are the set that needs a human

A product photograph discloses a product. **A screenshot discloses whatever was on the uploader's
screen** — and the uploader was a merchant using their own phone or desktop. The plausible contents
are an open chat, a banking or payment-provider page, another customer's order, a notification
preview, or an email client. None of that is inferable from the filename, and all of it is a
different question from "a shop's photographs are public anyway".

Three facts make them identifiable to a person, which is what turns this from a security question
into a legal one as well:

1. **They are attributable to a tenant.** The directory is a numeric id (`uploads/2`, `uploads/15`,
   `uploads/11`, `uploads/16`, `uploads/19`, `uploads/3`, `uploads/18`) and the filename begins
   `<id>_<unixtime>_`, so each file names who uploaded it and when.
2. **The capture time is in the filename**, in Arabic-Indic digits, to the minute.
3. **They are in git history**, so every clone anyone has ever taken holds them, and D11 forbids
   the only operation that would remove them.

### What is being handed over, not decided

Per D11 this section **identifies**; it does not purge, rewrite or triage. What a human needs to
decide, with the files in front of them:

- Do any of the 146 contain a third party's personal data, payment-provider screens, or
  credentials? That decides whether this is a documentation item or a disclosure obligation.
- If any do, D11's "no deletion, no history rewrite" and that obligation are in direct tension, and
  **the tension is the owner's to resolve** — it is a decision about a legal duty, not about a
  repository.
- Whether the merchants who uploaded them should be told that files they uploaded are in a
  developer-readable repository.

### The sentence D11 explicitly asks for

**Preserving these files does not remove their confidentiality risk.** They remain readable by
everyone with repository access and, until the §3 containment or the §6 `DocumentRoot` change
lands, by anyone who can reach the server over HTTP. The CI guard stops the set growing; it does
nothing about the ones already there, and nothing in this document should be read as saying
otherwise.

**AMENDED 2026-12-01 — THE GUARD IS SOUND AND NEVER RAN, AND THE SET GREW WHILE IT SAT THERE.**
`ci.yml` triggers on `pull_request` and on `push` restricted to `[main, master]`; every lane in this
project pushes to a `claude/...` branch and the integration branch is one too, so no push in this
workstream fires that workflow at all. Seeding the dev fixture wrote product images under the root
`uploads/` and they were committed with the evidence. Run by hand against a base predating them, the
guard exits **1** and names them — so **a correct check wired to an event that does not occur is
indistinguishable from no check**, which is `GAP-307` reached from the CI side rather than the
middleware side.

**RE-MEASURED 2026-12-04, AND THE 2026-12-01 WORDING WAS WRONG IN BOTH HALVES.** It said the set
grew by *"thirty"* and that *"the thirty arrived in `c265b1b3b`"*. Measured against the integration
pull request's real base `38450f6d3` (and identically against `main`): **36** paths under `uploads/`
exist in the candidate that did not exist at the base, introduced by **four** commits —
`c265b1b3b` (12), `4f0dd95b5` (12), `5081061d5` (6) and `10049dd2d` (6). So `c265b1b3b` carried
**12 of the 36, not 30 of 30**: the count was low and the attribution named one commit for four.

**AND THE NET HIDES THE CHURN, WHICH IS THE PART A SINGLE FIGURE CANNOT CARRY.** Across the same
range **108 distinct paths were added and 72 were deleted again**. A reader who checks only the net
sees 36 arrivals; what actually happened is three times that many, with most withdrawn. Either
figure alone is a true sentence about a different question, which is why both are written here.

**The lesson this paragraph now carries is about itself.** It closes, four sentences below, by
saying *"no count is restated in this paragraph or in the guard any more"* — while restating one
three times. An amendment is not a measurement, and a paragraph that announces a discipline is the
last place a reader checks for a breach of it.

The frozen set is therefore now asserted in the **blocking Unit suite**, which does run on every
push: `tests/Unit/Security/RootUploadsSetIsFrozenTest`, against the enumerated manifest at
`tests/Support/Security/root-uploads-manifest.txt`, **in both directions** — an addition fails as a
new unauthenticated disclosure path, and a deletion fails because the owner instruction is *"do not
delete or rewrite historical user uploads in Git"*. Those two rules pull opposite ways and a frozen
set is the only thing that holds both.

**No count is restated in this paragraph or in the guard any more.** The figure in the guard's
comment read 407 from the day it was written, when the real number was already 413; it is 443 now.
A duplicated figure is only safe if something checks it, so the number lives in the manifest.


## Addendum, 2026-12-01 — the tracked set has THREE path shapes, not one, and two of them defeat the policy's premise

Measured while freezing the set, not looked for. `StoredPathPolicy` (P1-SEC-28) refuses any path whose
first segment under `uploads/` is not the owning store's folder — and the dev fixture's first attempt at
`uploads/p2dev/` was refused by it, the control working exactly as designed. But the **tracked** files do not
all have that shape:

| shape | tracked files | store ids present |
|---|---|---|
| `uploads/<storeId>/...` | 321 | 2, 3, 11, 15, 16, 18, 19 |
| `uploads/uploads/<storeId>/...` | 123 | 2, 3, 11, 15, 16, 19 |
| `uploads/<file>` and `uploads/{profile,receipt,stylique}/...` | the remainder | **no store segment at all** |

**The second row is a doubled prefix carrying the SAME store ids as the first**, so one store's media has
landed at two different depths — something prepended `uploads/` to a path that already began with it. These
are tracked, i.e. they came from real use and not from a fixture, so whatever produces the doubling runs in
production.

**The third row is the one that matters for the policy.** A file directly under `uploads/` with no store
segment cannot satisfy "the first segment is the owning store's folder". Those files either predate
`StoredPathPolicy` or reach the disk by a path that does not consult it. Either way the policy's guarantee
describes the paths it validates, not the paths that exist.

**Nothing is changed here, deliberately.** The standing instruction is *do not change production upload
behaviour*, and the owner's decision 11 keeps the historical files exactly where they are. The relevance to
this document is narrower and worth stating: §3's containment and §6's `DocumentRoot` change are reasoned
about a single `uploads/<storeId>/` shape, and **a containment rule written against that shape would miss the
other two** — including the no-store-segment files, which are the ones an authorisation check keyed on store
ownership can say least about.

**Not raised as a decision**, because no engineering action is proposed and the exposure itself is already
owner-accepted under D11. It is recorded so that whoever implements §3 or §6 measures the real path set first
rather than the documented one.
