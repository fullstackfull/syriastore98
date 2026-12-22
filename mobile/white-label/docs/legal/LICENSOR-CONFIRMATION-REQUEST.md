# Confirmation request to the licensor — ready to send

**What this is.** A short, factual message the owner can send to the party they bought the application source from (the marketplace author, or the vendor directly), to confirm in writing how the purchased licence applies to one specific delivery model. It asks a question; it admits nothing and assumes nothing. The measurement it refers to is `SOURCE-PROVENANCE-MATRIX.md`.

**Before sending,** fill the four bracketed fields in the header from the purchase record. Nothing else needs editing. If the owner has counsel, this is also the message to hand them: it states the facts in the order a lawyer would ask for them.

---

## Draft

> **Subject:** Licence scope confirmation — per-merchant builds of a purchased application template
>
> Hello,
>
> We purchased [ITEM NAME] ([MARKETPLACE OR VENDOR]) on [PURCHASE DATE] under licence [LICENCE TIER / PURCHASE CODE OR INVOICE NUMBER]. We have since developed the application substantially for our own product and would like to confirm, in writing, how our licence applies to the way we intend to deliver it.
>
> **What we built.** We operate a platform for independent retail merchants. From one master code base we generate, per merchant, a customised build of the application: the merchant's own name, branding, colours, assets, application identifiers, push configuration and Firebase project. Each merchant receives their own build, signs it with their own keys, and publishes it under their own developer accounts. We do not publish merchant applications ourselves, and we do not resell or redistribute the template as a template, as source files, or as stock.
>
> **How much of the purchased material is involved.** We measured this rather than estimating it. Of the files in one merchant's generated package: about 79% are unchanged files from the purchased source, about 13% are files from the purchased source that we modified, and about 7% are code we wrote ourselves, plus the merchant's own assets and generated configuration. In the application's Dart source specifically, about 75% of the lines are unchanged purchased code, 19% are purchased code we edited, and 6% are ours. In other words the delivered application is still substantially your work, which is why we would rather ask than assume.
>
> **Our questions.**
>
> 1. Does our licence permit us to produce a customised build of the application per merchant and to deliver that build (and, where the merchant requires it for self-publication, its source) to that merchant?
> 2. If it does not, what licence does each merchant need — one licence per merchant, a multi-client or developer licence, or another arrangement you offer? If it is one per merchant, can we purchase them per merchant as we onboard them, and what is the process?
> 3. Do any components inside the item carry licences separate from the item's own (for example fonts, icon sets, illustrations, animations or translations)? If so, could you point us to the list you maintain for them?
> 4. Is there anything in your terms we should be aware of regarding the merchant's own use of the delivered application — for example whether the licence transfers to them, and what they may do with it?
>
> We are happy to provide anything that helps you answer — the list of what the generated package contains, or a sample package.
>
> Thank you,
> [NAME], [COMPANY]

---

## Notes for the sender

* **Keep the measurement in.** The paragraph with the percentages is the reason this message gets a useful answer instead of a boilerplate one: it shows the question is about real remaining material, not a formality.
* **Do not ask for permission to do something you have not described.** The model is described exactly as the generator implements it (`docs/architecture/SOURCE-GENERATION-AND-EXPORT.md`), including that each merchant signs and publishes their own app (D-020). If that changes, the answer may not hold.
* **Record the reply.** Whatever comes back — a yes, a no, a price per merchant — becomes the authorization record the export machinery names: `dart run tool/generate_merchant_source.dart … --delivery commercial --authorization <that file>`. The generator records its name, size and SHA-256 in `merchant-export.json` and states in `BUILD-INSTRUCTIONS.md` that it does not verify it.
* **This is not legal advice**, and nothing in this repository is. It is a factual question, drafted so that the person who can answer it has what they need.
