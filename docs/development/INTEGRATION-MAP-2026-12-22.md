# Integration map (R11), 2026-12-22

Read with GitHub's own comparison against `main`, because the local copies are shallow.

## In `main` since before this review

| Pull request | Merged | Content |
|---|---|---|
| `fullstackfull/syriastore98#144`, `#153` | 2026-12-15 | Laravel 12 and Phases 01 to 06 up to then |
| `fullstackfull/syriastore98#154` | 2026-12-20 | The Master Plan completion lanes |
| `fullstackfull/StoreSyria_app98#13` | 2026-12-20 | The merchant app that belongs to them |

## Waiting

| Pull request | Branch | Depends on | Blocked by |
|---|---|---|---|
| `fullstackfull/syriastore98#155` | `claude/focused-shannon-23zfkl` | nothing | **The security review (H1) and the financial review (H2), by people.** The check "Security-sensitive diff: human checklist" stays red until somebody has done the first. No assistant may tick it |
| `fullstackfull/StoreSyria_app98#14` | `claude/focused-shannon-23zfkl` | `#155` on the server | Its App Builder screens call doors that only `#155` brings |

Neither `main` has branch protection on GitHub. Nothing there would stop a merge without the reviews.

## Branches whose work is in `#155`

`claude/phase07-app-builder` (0f6e23f9b, 49 commits), `phase07-c-workspace` (b7cc61764, 40) and `phase07-d-superadmin`
(5dcf51b4a, 40) are contained as commits. `wk/msites` was brought over with 918131533.

## The other branches of `syriastore98`

Of 233 branches, 19 hold commits that `main` does not. Besides those above:

| Branch | Head | Commits | What is in it | Decision |
|---|---|---|---|---|
| `store-syria-p01b-design-foundation` | 4c05209f4 | 6 | Design foundation | Its content is in `main` under other commits |
| `beautiful-planck-w6wu9x`, `gallant-rubin-gnrmhy` | 37d6983d8, 000a5dd0c | 1 each | Small fixes | The same |
| `planning/phase-03-storefront-docs-2026-11-11` | a6c592e6c | 2 | Phase 03 planning, `#135` | The same |
| `wip-fixture`, `ws/pa-fixture`, `wip-j21`, `wip-door4`, `w11-k-egress`, `w13-p-mkt2`, `archive/int-dryrun` | | 1 to 2 each | Drafts of lanes that were finished elsewhere | The same |
| `ci-advisory-gate-split` | 7546e3c0e | 3 | CI | In `main`, except one helper that runs CI's own guards by hand |
| `awesome-meitner-bop1lb` | 554d58b8d | 2 | Text about Lynomia phase 7 | Text only, left |
| `ci-regression-gate-cross-device` | 9d5aca19f | 1 | `#131`: the comparison job when `/tmp` is another disk | Only needed if that job fails for this reason |

`#143`, `#141`, `#140`, `#139`, `#135`, `#132` and `#131` are older pull requests of these lines. None was closed or deleted; that is the owner's.

`StoreSyria_app98`: 41 branches. Besides `#14`, only `archive/intf-dryrun` and `claude/t02a-flutter-deprecations` hold commits
that `main` does not, and their content is in `#14`.

`app-unlock` is the backup and history of the customer app. Its content was imported, byte for byte, into `mobile/white-label`.

## Order

1. H1 and H2 on `#155`; answers to the owner's questions in `R-FINAL-REVIEW-2026-12-22.md`.
2. Merge `#155` as a merge commit, then `#14`.
3. Update the server with `deployment/deploy.sh`, and only then release the merchant app.
