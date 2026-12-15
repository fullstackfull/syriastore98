# `P2.5-H-04` — a pixel before/after for the premium surfaces that have one (2026-12-01)

The row: *"13 of the 24 are recorded as CHANGED and still have no pixel before/after; only the 14
touched in the correction round do."* Next action: *"Either reconstruct before/after for the 13
CHANGED surfaces, or record the owner's decision that the measurements suffice."*

**Four of the thirteen are reconstructed here, as pixels AND as measurements. The other nine cannot
be page-captured, and the reason is different for each group — that is the part the owner needs
before choosing, and it is measured rather than estimated.**

| | |
|---|---|
| before | `/home/user/wt/prem-before`, `20c3ad1fc` (2026-11-02), served on its own port |
| after | this branch |
| both driven by | `measure-merchant-admin-sweep.cjs` with `--repo` pointing at this tree, so one state tool and one fixture database drive both sides |
| captures | **8** — 4 surfaces × before/after, each with its `P2.5-B-02` sidecar |
| gate | `verify-capture-assertions.php` over both directories: 8 captures, 8 sidecars, 8 judged, **0 findings, PASS** |
| docroots verified distinct | `/css/store-syria-ds.css` parses to **817** rules on the after server and **541** on the before one |

## ONE COMBINATION, NOT FOUR, AND THAT IS A FACT ABOUT THE BEFORE TREE

`light-en` only. The 2026-11-02 merchant admin **had no server-side dark theme** — every dark cell
fails its premise with `data-ss-theme=null`, a light `bodyBg` and `mainStyle=…/style.css` — and
**did not derive the text direction from the user's language**, so every Arabic cell fails with
`dir=ltr`. A four-combination pixel before/after of that tree is not something anyone can produce;
the harness refuses to mislabel a cell rather than photographing a light page as "dark".

## The four, with what the pixels are showing

| surface | route | before | after |
|---|---|---|---|
| Brand list | `/product-brand` | `product_brand__light-en.png` | same name under `after/` |
| Product label list | `/product-label` | `product_label__light-en.png` | " |
| Own profile (WorkDo) | `/profile` | `profile__light-en.png` | " |
| Notifications | `/merchant-notifications` | `merchant_notifications__light-en.png` | " |

**And the measurements beside them, same instrument, same four surfaces:**

| | before | after |
|---|---:|---:|
| contrast findings | **20** in 7 colour-pair groups | **0** |
| nameless-control findings | **16** | **0** |
| small-target findings (44px floor) | 61 | 57 |

The before side's seven groups, so the pixels can be read rather than just looked at:

    TEXT  2.59:1  rgb(255,255,255) on rgb(16,183,127)   pagination, the active nav item, "Choose File Here"
    TEXT  2.59:1  rgb(16,183,127)  on rgb(255,255,255)   a.dash-link — the breadcrumb
    TEXT  4.49:1  rgb(108,117,125) on rgb(249,250,251)   span.text-muted — the footer, on all four
    ICON  2.22:1  rgb(16,183,127)  on rgb(219,243,231)   "Choose columns", "Row density"
    ICON  2.66:1  rgb(255,58,110)  on rgb(255,216,226)   bulk delete (unnamed)
    ICON  1.73:1  rgb(62,201,214)  on rgb(216,244,247)   reset (unnamed)
    ICON  1.74:1  rgb(255,162,29)  on rgb(255,236,210)   reload (unnamed)

**This is the answer to the package's own caveat.** `PHASE-2.5-VISUAL-ACCEPTANCE-PACKAGE.md §4`
argues that "much of what changed is invisible in pixels (an added aria-label photographs
identically)". True — and the 16 nameless controls going to 0 is exactly that half, which no
screenshot can show. The pixels and the two numbers together are what a reader needs; either alone
understates the change.

## The other nine, and why each cannot be page-captured

| surface | why not |
|---|---|
| **Product list (grid view)** | the before tree answers **HTTP 500** on `/product-list`. There is nothing to photograph; the screen did not render at that commit |
| **FAQ list**, **Tag list**, **Flash sale list**, **Testimonial list** | all four exist as routes and all four REDIRECT for the dev fixture merchant: these are WorkDo module surfaces and the fixture holds no activation for them. **Their redirect targets look like a routing bug and are not one** — measured `/tag → /support_ticket`, `/flash-sale → /finance/withdrawals`, `/testimonial → /taxes/create`, `/faq → /dashboard`, because `redirect()->back()` returns whatever page the harness visited immediately before, and the harness drives routes alphabetically. CLAUDE.md records this gate shape: an unactivated module answers a redirect at HTTP 200, which a status-code assertion photographs as the screen |
| **Brand create (modal)**, **Category create (modal)** | modals, not pages. `shoot-modals.cjs` is the harness for these; a page sweep cannot open them |
| **Footer + script bundle**, **x-ss.attention** | components, not surfaces. They appear inside other screens — the footer's `span.text-muted` at 4.49:1 is in fact visible in all four before-captures above, which is the closest a page capture can come |

**Four of the nine are a FIXTURE fact, not a product fact.** Activating FlashSale, Testimonial, Tag
and FAQ for the dev merchant would make those four capturable the same way, and that is a
one-command fixture change rather than engineering — but it changes what every other harness run
measures, so it is not taken unilaterally here.

## Reproducing

```bash
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh      # the after tree
cd /home/user/wt/prem-before && DB_CONNECTION=sqlite \
  DB_DATABASE=/home/user/wt/prem/database/p2dev.sqlite CACHE_STORE=file SESSION_DRIVER=file \
  APP_DEBUG=false APP_ENV=local APP_KEY=<from .env.testing> \
  php artisan serve --host=127.0.0.1 --port=8932

echo '{"surfaces":["/product-brand","/product-label","/profile","/merchant-notifications"]}' > s.json
node docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs \
  --base http://127.0.0.1:8932 --repo /home/user/wt/prem --surfaces-file s.json \
  --combos light-en --out before --label before
node docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs \
  --base http://127.0.0.1:8931 --surfaces-file s.json --combos light-en --out after --label after
php docs/development/phase-2.5/tools/verify-capture-assertions.php before after
```

The before run exits 1 — 20 contrast findings — and that is the point of it.
