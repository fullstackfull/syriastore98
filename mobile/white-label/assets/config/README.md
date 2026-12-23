# assets/config/

This directory is bundled into the app. It holds one file that exists **only in a
merchant build**:

- `merchant.json`: the runtime document (identity, branding tokens, feature
  flags, languages, content settings) that the merchant generator writes from the
  merchant manifest. It is generated, never edited by hand, and it contains no
  secret: signing material, backend secrets and server credentials are not part of
  it.

The master template ships **no** `merchant.json`. Without it the app runs on its
build defines alone (`white_label/*.json`, `lib/core/config/`), which for the
template are the neutral placeholder identity that every release gate refuses.

This `README.md` is the only file the template keeps here. The contract for the
generated files is `docs/architecture/TEMPLATE-CONTRACT.md` (section 7).
