### `D-32` — the Flutter payment-gateway credential editor is NOT revived here, and the server leak is the real finding (2026-12-06, integrator)

**The question.** Lane P built the screen a merchant needs to turn Cash on Delivery on, publish a
bank account, or enter Stripe keys from the phone — a capability this app has never had, against
six admin-API endpoints that have been live all along and that nothing in the app called. Owner
decision `J50`/`I11` answered the same question **no**, on the ground that this client's Sanctum
tokens never expire and there is no refresh path, and
`test/security/flutter_gateway_credential_surface_test.dart` carries that answer as four assertions.

**Decision.** The slice is reverted on the integration branch and preserved in history
(`claude/p-p-appparity`, and `592c95b` under the revert `867a09f`): re-landing it is a revert of the
revert rather than a rebuild. The safeguard is untouched — editing it to admit the files it exists
to refuse would be falsifying it, which the directive forbids in terms. The screen's own merits are
not the reason; the reason is that this is a recorded owner answer rather than an open question, and
the directive's authority to stop waiting on "owner decision required" is not authority to reverse a
decision already given on payment credentials.

**What is handed to the mandatory independent financial and security review, measured not argued.**
`Api\DashboardController::GetStripePayment()` returns `stripe_secret` in plaintext in its JSON
response. The handler is correctly guarded for tenancy (`resolveOwnedStore($request->store_id)`
then `refuseUnlessMayAdministerStoreSettings()`), so this is not a cross-tenant defect — but it
means a live Stripe secret key is already retrievable with one GET by any holder of a merchant's
non-expiring token, with or without a screen. **`J50`/`I11`'s premise therefore protects the device
and not the key.** The engineering answer is on the server and does not touch the web panel's
behaviour as a merchant experiences it: stop returning `stripe_secret`, return whether one is set,
and have `StripePayment()` keep the stored value when the field arrives empty rather than blanking
it. Those two halves must change together — masking the read while the writer still blanks on empty
would destroy a stored key the first time the web form saves.

**One defect in the slice, to be fixed before any re-landing:**
`payment_gateway_config_controller.dart:154` discarded the failure, so a 403 from the store-ownership
check would have reached the merchant as an empty success.

**Kept from the slice because it is right and should not be rediscovered:** `CURRENCY` and
`CURRENCY_NAME` are round-tripped and never retyped on the phone, with a pointer to Store language
and currencies. `PaymentService::processStripe` reads `CURRENCY_NAME` to decide zero-decimal
handling, so a wrong value there multiplies or divides a charge by 100.
