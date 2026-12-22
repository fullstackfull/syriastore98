# mobile/

`white-label/` is the one white-label customer app: the Flutter template every merchant app is
generated from, and the generator that does it (`tool/generate_merchant_source.dart`). App Builder in
this repository runs it. The merchant (admin) app is a different product in its own repository.

## Where it came from

| | |
|---|---|
| Source | `fullstackfull/app-unlock`, branch `claude/phase07-customer-commerce` |
| Commit | `9df6334502c2bc6034b64b0acec8be4fdd804bbf` |
| Imported | 2026-12-22, 1,496 files, byte- and mode-identical (commit `R07: import …`) |
| Template | `store-syria-customer-app` 0.1.0, generator 1.0.0 |

It is a snapshot, not a subtree merge: the source repository's history contains superseded client keys
and must not be imported here. `app-unlock` stays as the backup and as the history.

Left behind on purpose: `.claude/`, `CLAUDE.md`, `AGENTS.md`, `.mcp.json`, `skills-lock.json` (agent
configuration that would contradict this repository's), `docs/discovery/` (legacy audit and security
evidence) and `.gitleaks-baseline.json`. Some documents inside the template still refer to them.

From now on the template is changed **here**.

## Rules

- **Never served.** The production document root is the repository root, so `/mobile/` is refused in
  `.htaccess` and in both files under `docs/security/p1-sec-40-*-deny.conf`.
- **Never redistributed.** Internal download of a generated source archive is off by default
  (`app_studio.internal_download_enabled`); commercial redistribution is an owner decision.
- **No secret.** Key-shaped values in its tests are synthetic and listed one by one in
  `.github/scripts/scan-secrets.sh`.
- **A change to the template is a new version.** Its tree hash is recorded in every export, and a
  published version's hash is frozen: raise `template_version` in
  `white-label/tool/merchant_generator/template.json`, then run `php artisan app-studio:register-template`.
  After every change, write the new hash from a clean copy of the commit and commit the result:

  ```bash
  git archive HEAD mobile/white-label | tar x -C <empty folder>
  cd mobile/white-label && dart run tool/template_identity.dart --root <empty folder>/mobile/white-label --write
  ```
- `white-label/.github/workflows/` is inert here (GitHub reads only the root); its tests read the files.
  The workflow that runs is `.github/workflows/white-label.yml`.
