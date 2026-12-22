# Evidence: Store Syria compatibility discovery

Raw per-domain reports behind `../API-CONTRACT-MATRIX.md` and `../BACKEND-GAP-REGISTER.md`. They were produced by read-only readers over `fullstackfull/syriastore98` at commit `1eebc721463c85aaf527ff7f669371e9fa1d050f` and re-checked by independent skeptic passes (each `matrix_*.md` ends with a "Skeptic review" section; **corrections there win** over the body text).

| File | Content |
|---|---|
| `reader_api_surface_auth.md` | customer API surface, routes, middleware, envelope, tokens, rate limits |
| `reader_tenancy_store_identity.md` | multi-tenancy, store identity (id vs slug vs domain), plans and per-store settings |
| `reader_catalog.md`, `reader_commerce.md` | catalogue, cart, coupons, shipping, orders, payments |
| `reader_customers_auth.md` | customer model, auth flows, OTP, social login, addresses |
| `reader_engagement.md` | notifications, loyalty, wallet, chat, tickets, blog, pages |
| `reader_platform_theme_settings.md` | themes, app settings, languages/currencies, plans, `base_url` bootstrap |
| `reader_existing_docs_digest.md` | what the backend's own audits already decided |
| `matrix_<domain>.md` | one row per Flutter call: endpoint, request, response envelope, auth, pagination, errors, implementation, reusable service, risk, required work |

Labels: CONFIRMED (read in code at the audited commit) / INFERRED (needs the runtime; `vendor/` is not installed) / UNKNOWN. Line numbers refer to the audited Store Syria commit, not to this repository. No secret values appear (scanned with gitleaks; credential names only, values masked).

**Sensitivity.** Weakness detail in these reports is withheld from the public repository (D-023); affected items are referenced by ID, coarse area, severity and status only, and the mapping of an ID to a handler is not published (see GAP-004, GAP-022, GAP-062, GAP-105 ...).
