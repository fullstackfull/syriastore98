# Remaining-action register

**Opened 2026-12-13** under the owner's FULL PRODUCT COMPLETION directive §9, which asks for *"a
concise remaining-action register"* and, in the same breath, for **no further assessment exercise**.
So this file records only what is already known from existing evidence. It is a dispatch sheet, not
an audit, and nothing in it was measured for the purpose of writing it.

It supersedes nothing. `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` stays the matrix,
`MASTER-PLAN-GAP-REGISTER.md` stays the gap register, and
`docs/development/PROJECT-STATE.md` stays the handoff.

---

## 1. Held on a human, and on nobody else

| # | Action | Who |
|---|---|---|
| H1 | Work `.github/SECURITY-DIFF-REVIEW.md` against its 18-item pack, then add `SECURITY-DIFF-REVIEW: completed` on its own line to PR #144's body | a person, not an assistant |
| H2 | An **independent** financial review against its 12-item pack | a second person |

**Measured 2026-12-13** on PR #144 at head `16428c50a` (`state=open`, `merged=false`,
`mergeable=true`, `mergeable_state=unstable`): **0 reviews**, **0** standalone unfenced
`SECURITY-DIFF-REVIEW: completed` lines, security pack **18 unticked / 0 ticked**, financial pack
**12 unticked / 0 ticked**. That is an anchored reading, not a standing fact — re-read the PR
rather than quoting this line. No
assistant may tick either, record either, or merge past either. These two gates are the whole of what
holds the `main` merge; the automated checks are a separate question and are measured at the head,
never quoted from a document.

---

## 2. Outside this container, by the owner's own boundaries

Each of these is blocked by something no amount of engineering here reaches. They are **not**
backlog and must not be re-dispatched to a lane.

| id | what it needs |
|---|---|
| `GOV-120` / `P1-SEC-40` / #120 | a deployment. The deny rules are armed **in the repository** and proved on real Apache and nginx; arming is not deploying, and conflating the two is a recorded past error. The exposed database dump must not be accessed or imported. |
| `GAP-030` / `GAP-050` | owner authorisation **and** production access, to rotate `APP_KEY` |
| `P04-FIN-04` / `D-N40` | a restored production copy, which #120 forbids bringing here |
| `P01-G9`, `GAP-232` capture, `P2.5-G-03` capture (if it resolves to one) | human acceptance |
| `GOV-137` | the post-Phase-06 audit, which §1 of the directive stops |
| `P05-03` / `GAP-151` | an owner decision on a CI MySQL service |
| `P05-08` repoint | would change a live saved segment's membership **and** a public API key the shipped Flutter app reads. Resolved **additively** instead — `collected` and `retained` ship beside the order-value figure on five surfaces and the Flutter model parses all eight ledger keys. Do not repoint. |
| `J24` | the `FLOAT_PRECISION` caveat withdrawal. Its stated basis is measured-refuted (`$table->float()` emits a MySQL `double`; `2500000.49` round-trips exactly), and a caveat that overstates is its own trustworthiness defect — but it changes what a financial report claims about itself, so it belongs in the financial review pack (H2), not in a lane commit. |

**Standing, and not negotiable by any lane:** no production deployment, no production migration, no
production credential rotation, no destructive production backfill, no second pricing engine, no
invented historical financial values, no weakening or quarantining of a test or a security control,
no fabricated human acceptance, no force-push, no history rewrite. WorkDo vendor boundaries hold
(`packages/workdo/`, first-party `LynomiaChat` excepted). Main integration is not authorization to
deploy.

---

## 3. Dispatched — eleven implementation lanes

One git worktree each, so no two `php artisan test` processes share a `storage/`. Each lane commits
locally and **does not push**; Lane L merges into `claude/admiring-goldberg-74e7u4`, the only branch
authorized to push.

| lane | worktree | assignment |
|---|---|---|
| A Foundation / security | `wt/a-foundation` | `P01-SEC-13` (prepared-not-applied migration; SQLite's type affinity is what hid it, so verify on a real MariaDB), Sanctum token lifetime without a new 401 on a client path, the work queue's engineering-ready hardening |
| B Merchant experience | `wt/b-merchant` | Phase 02 partials |
| C Premium merchant + Flutter | `wt/c-premium-flutter`, `wt-flutter/c-premium` | Phase 2.5 partials (33 of 52 verified), `P2.5-G-03` |
| D Storefront / themes / website / docs | `wt/d-storefront` | **`PRICE-006`** shopper price explanation across storefront, cart and checkout; `GAP-190`/`CUST-003` dynamic filters |
| E Catalogue / pricing / inventory / orders | `wt/e-catalogue` | **`PRICE-007`** remainder (`coupon_final_amount`, `user_coupons.amount`), `GAP-186` `PRICE-002` tier and price lists, `GAP-183`, `GAP-185`, `GAP-182` default clause |
| F Payments / refunds / integrations | `wt/f-payments` | Phase 04 payment, refund, COD and returns partials |
| G Marketing / loyalty / segments | `wt/g-marketing` | Phase 05 partials, `GAP-191` `MKT-005` VIP and referral tiers |
| H Analytics / reports / dashboards | `wt/h-analytics` | `P05-03`…`P05-06`, `P05-23`, `D-N35` (five defined metrics that reach no surface), `GAP-192` |
| I SaaS / Super Admin / platform ops | `wt/i-saas` | **`ADM-001`** command dashboard and decision queue, `GAP-232`, `GAP-195`, `GAP-198`, `GAP-199` |
| J Support / marketplace / IAM / compliance | `wt/j-support` | `P06-03` against `SUPPORT-001`…`005`, `GAP-197` fourth clause, `GAP-196` `MARKET-003` submission portal, `GAP-194` |
| K Laravel–Flutter parity | `wt/k-parity`, `StoreSyria_app98` | admin API parity, additively only; the Contract suite is blocking |

### 3.1 The twenty recovered requirements

`GAP-182`…`GAP-199`, `GAP-231`, `GAP-232` were recovered on 2026-11-16 and tracked in the gap
register but **never in the matrix**, so no lane reading the matrix finds them. All twenty are
dispatched above. They were assessed from existing evidence on 2026-12-08
(`MASTER-PLAN-DISPOSITION-2026-12-08.md` §E) and that assessment is **not** repeated here — but its
evidence standard was *"the class exists"*, which is below the owner's completion standard, and
`GAP-188`/`PRICE-006` proves the gap: the register calls it built because `PriceExplanation` exists,
while the owner has since ruled the shopper-facing explanation must be built. So each lane re-reads
its own items against the completion standard rather than inheriting a verdict.

Promoting any of the twenty into the asserted matrix moves `MasterPlanTraceabilityCountsTest` with
it. That edit is Lane L's, once lane evidence lands, and it is deliberately not bundled into the
frozen #144 candidate.

---

## 4. Rules that cost a lane real time when forgotten

Not advice — each is a measured defect, and the long form is in `CLAUDE.md` §1 and §3.

- A requirement with a model, a migration, a service class, an endpoint, a test, a doc entry or a
  hidden screen is **not complete**. The journey is.
- `isAbleTo()` alone **refuses the platform operator**; `@can()` is always false.
- A handler-level check behind an `abort()`ing middleware is invisible to an HTTP test. Call the
  handler, and key refusals on the **reason** — two 302s can be opposite facts.
- `Product` and `Category` add **no** tenant predicate for any principal; `Coupon` is not scoped at
  all. Eleven models *do* filter, which makes an "it is gone" assertion pass either way — assert
  through `withoutGlobalScopes()`.
- One `php artisan test` process per worktree, and **no `git merge` into a worktree while a suite
  runs there** — PHPUnit reads source lazily and will measure a mixture of trees.
- Redirect a long run to a file; piping through `tail` buffers the whole run and the wait goes blind.
- The scratchpad is **shared** between lanes. Commit messages go on stdin (`git commit -F -`).
- A census that reads comments can be satisfied, or broken, by prose about the thing it measures.
  Cite the **method**, never the line.
- This container **has** outbound egress. A fabricated bearer token has really reached a live payment
  provider from here.
