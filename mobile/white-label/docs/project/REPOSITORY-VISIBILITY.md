# Repository visibility — owner decision and what it means for this tree

Status: **DECIDED by the owner (D-023, 2026-10-21): both repositories stay public.** OI-033 and D-017 were written before that decision; their recommendation to make the repository private is **superseded**. This page is itself public, so it names document paths and classes of content, never weaknesses.

## What the API reports now (2026-10-27) — a contradiction for the owner to resolve
`fullstackfull/app-unlock` reports `visibility: private`; `fullstackfull/syriastore98` is still public. The change was made outside this project between 2026-10-22 and 2026-10-24 (the repository's `updated_at`), and **nothing in this project changed it or will change it** (D-023 forbids touching visibility either way). Recorded as **OI-060**.

What it does not change: the reduction of weakness mechanics (P2-9), the id-only convention in this tree, PR descriptions, commit messages and CI output, and the handover of detail out of band. All of it stays correct whether the repository is public or private, and none of it is undone by the change.

What it does change: GitHub Actions minutes are billed for a private repository, and the repository's gate has not run since the change (see OI-060). Free macOS runner minutes apply to public repositories only, so an iOS build job would be billed today.

## What was verified (GitHub API, 2026-10-21)
| Repository | Visibility | Notes |
|---|---|---|
| `fullstackfull/app-unlock` | **public** | Branch `claude/nice-babbage-5zey5s` and draft PR #1 are readable by anyone. `main` contains none of the project documentation. |
| `fullstackfull/syriastore98` | **public** | Read-only for this project; nothing was changed there. |

## Rules that follow from the decision
- Visibility, branch protection and access are never changed without the owner's explicit authorisation; **git history is never rewritten** without it either.
- Never publish secrets, signing credentials, private merchant data or **detailed unresolved security evidence** in source files, documents, PR descriptions or comments, commit messages or CI output. Findings are referenced by id (`OI-nnn`, `SA-nnn`, `GAP-nnn`), coarse area, severity and status. Detail goes to the owner out of band.
- Both repositories being public is a fact about publication, not about secrecy: a secret-free tree does not make weakness descriptions safe to publish.

## What was done under the decision (P2-9, D-027)
- The discovery, integration and architecture documents, the evidence dossiers and the open-issue list were reduced to ids, coarse areas, severity, status and the control that is now enforced, in independent review rounds (see `CHANGELOG.md`). Product, architecture, contract and requirement text was kept.
- The unreduced originals were handed to the owner as a private archive (not stored in this repository).
- A hashed legacy-identity denylist and scan (D-024) keep the former merchant's identifiers out of the tree and out of every generated export; a gitleaks baseline records the findings that already sit in the public history (`.gitleaks-baseline.json`).

## What cannot be undone from here
- **Git history still holds the earlier text:** the former project's client-side identifiers (never server secrets) and the unreduced versions of the reduced documents. History is not rewritten (OI-051). **Owner action recommended:** restrict or rotate the former project's client keys in its console; if the owner ever authorises a history rewrite, regenerate the secret-scan baseline afterwards (procedure in `tool/scan_secrets.sh`).
- Forks or caches made while the earlier text was current are outside this project's reach.

## Other channels that are public
The PR description and its edit history, commit messages, CI logs and the branch history. Keep them to ids and coarse classes (`.claude/rules/security.md`).

## What does not change
`.claude/rules/backend-integration.md` still holds: Store Syria is read-only for this project; needed backend work is recorded in `docs/integration/BACKEND-GAP-REGISTER.md` by id, area, size and status, with the detail kept private.
