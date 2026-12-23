<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\User;
use App\Models\PlanOrder;
use App\Models\PlanRequest;
use App\Support\Database\RetriedTransaction;
use Illuminate\Support\Facades\DB;
use App\DataTables\PlanRequestDataTable;

class PlanRequestController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(PlanRequestDataTable $dataTable)
    {
        if (auth()->user() && auth()->user()->isAbleTo('Manage Plan Request')) {
            return  $dataTable->render('plan_request.index');
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * `SAAS-001` / DECISION `H1` — THE SECOND TABLE THAT CARRIES A BILLING PERIOD.
     *
     * `H1` (owner, 2026-11-25) made `Unlimited`, `Month` and `Year` the contract on
     * `plans.duration`, enforced on all three request-side writers in `PlanController`. Its own
     * entry in `OWNER-DECISION-PACKAGE.md` records what it left open: *"`plan_requests.duration`
     * is a different table with no validation anywhere, `PlanRequestController` copies a plan's
     * duration into it and then builds a dynamic property name from it."* This method is that copy.
     *
     * `H1` deliberately preserves historical rows, so a plan stored before the rule may still hold
     * an unapproved word — and this method wrote it straight through. Measured consequences, each
     * read off the code rather than assumed: `PlanRequestDataTable` falls through its `Month` and
     * `Year` arms and prints the raw stored word in the operator's queue; `acceptRequest()` builds
     * `$plan->{$duration . '_price'}` from it, which is not an attribute and answers null; and
     * `SaasRevenueFigures` can read no MRR for such a period at all, sending it to the named
     * `Duration not recognised` bucket. So the platform cannot bill the period the row records.
     *
     * THE RULE READS THE STORED COLUMN, NEVER THE REQUEST — the same shape `H1` chose, so no
     * request can introduce a billing period. And the refusal is the conservative direction: it
     * stops a subscription request the platform cannot price, rather than recording one and
     * discovering it at the operator's queue. **The trade-off, stated rather than hidden:** a
     * merchant cannot request a plan whose period predates the vocabulary, and the operator's
     * remedy is to give that plan one of the three words — which `H1`'s own edit form offers and
     * its update rule accepts. If the owner wants such a request recorded instead, the branch
     * below is the one line to change, and `PlanRequestDurationRuleTest` says so by name.
     *
     * AND `GAP-354`'s THIRD SITE. That finding closed two doors that dereferenced a plan which may
     * not exist — `StoreController::store()` answered HTTP 500 and `ProductController::store()`
     * showed the merchant a database column name. This one tested `!empty($planID)`, the decrypted
     * **id**, and then read `$plan->duration` off a `Plan::find()` that may have returned null:
     * HTTP 500, driven. `APP_KEY` is in git history and unrotated (CLAUDE.md §1), so an encrypted
     * id in a URL is forgeable and need not have come from a link.
     *
     * NEITHER REFUSAL STAMPS `users.requested_plan`. The method refuses a second request while
     * that column is non-zero, so a failed attempt that stamped it would lock the merchant out of
     * requesting any plan at all.
     */
    public function userRequest($plan_id)
    {
        $objUser = auth()->user();
        if ($objUser->requested_plan == 0) {
            /*
             * `GAP-354`'s SHAPE ONE STEP EARLIER THAN THE MISSING ROW BELOW. `$plan_id` is a PATH
             * SEGMENT, and `Crypt::decrypt()` throws `DecryptException` on anything that is not a
             * valid payload — a truncated, pasted or half-copied link, or a typed one. Uncaught,
             * that answered HTTP 500 before the plan was looked up and before the duration rule
             * could refuse anything; measured, with three inputs, in
             * `PlanRequestDurationRuleTest::test_a_plan_id_that_does_not_decrypt_is_refused_rather_than_crashing`.
             *
             * CLAUDE.md records why this is not merely untidy: `APP_KEY` is in git history and
             * unrotated, so the ciphertext in this url is an ENCODING rather than a control and
             * need not have come from a link at all. What keeps a tampered payload a refusal
             * rather than a deserialization door is the container's `ObjectFreeEncrypter`, so the
             * exposure here was the 500 and the trace behind it.
             *
             * THE SAME REFUSAL AS A MISSING ROW, DELIBERATELY. A distinct message for "that is not
             * a real id" would tell a prober which of their guesses decoded — a distinction the
             * merchant has no use for. And NOTHING is written: `users.requested_plan` is left at
             * zero, because a failed attempt that stamped it would lock the merchant out of
             * requesting any plan at all.
             */
            try {
                $planID = \Illuminate\Support\Facades\Crypt::decrypt($plan_id);
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                return redirect()->back()->with('error', __('That plan is no longer available.'));
            }

            $plan = Plan::find($planID);

            if (!empty($planID) && $plan !== null && $this->periodIsBillable($plan)) {
                // One request at a time, asked again on the locked row: a double click left two of them waiting, and
                // each could be accepted.
                $sent = RetriedTransaction::run(function () use ($objUser, $planID, $plan): bool {
                    $locked = User::disableCache()->whereKey($objUser->id)->lockForUpdate()->first();

                    if (! $locked || $locked->requested_plan != 0) {
                        return false;
                    }

                    PlanRequest::create([
                        'user_id' => $locked->id,
                        'plan_id' => $planID,
                        'duration' => $plan->duration,
                    ]);

                    $locked->requested_plan = $planID;

                    return $locked->save();
                });

                if (! $sent) {
                    return redirect()->back()->with('error', __('You already send request to another plan.'));
                }

                return redirect()->back()->with('success', __('Request Send Successfully.'));
            }

            /*
             * EACH REFUSAL CARRIES ITS OWN REASON. CLAUDE.md records that a refusal asserted
             * without its reason is also what a crash, an earlier rule or a null dereference
             * produces, so "Something went wrong." for both of these would make the two
             * indistinguishable to a merchant AND to a test. Neither message names a database
             * column — that is the half of `GAP-354` that reached a user.
             */
            if ($plan === null) {
                return redirect()->back()->with('error', __('That plan is no longer available.'));
            }

            return redirect()->back()->with(
                'error',
                __('This plan cannot be requested at the moment. Please contact support.')
            );
        } else {
            return redirect()->back()->with('error', __('You already send request to another plan.'));
        }
    }

    /**
     * Can the platform bill the period this plan records?
     *
     * THE VOCABULARY HAS ONE DEFINITION AND THIS IS NOT A SECOND COPY OF IT: the approved set is
     * `Plan::$arrDuration`'s own keys, which is what `PlanController`'s `H1` rules use. Spelling
     * the three words here would let this check and that rule drift apart silently.
     *
     * COMPARED EXACTLY AS THE FIGURE COMPARES IT — case-sensitively, and with no trim. That is a
     * deliberate choice between three readings that disagree, and the disagreement is measurable:
     *
     *   - the ENGINE's. `plans.duration` is a `string` column under `utf8mb4_unicode_ci`, which is
     *     case-insensitive and PAD SPACE, so a `WHERE duration = 'Month'` matches a stored
     *     `'month'` and `'Month '`.
     *   - `App\Services\SaasRevenueFigures`'s. It asks `$duration === 'Unlimited'`,
     *     `=== 'Month'`, `=== 'Year'` in PHP — read in this pass — so `'month'` and `'Month '` are
     *     both `duration_unreadable` and the subscriber is reported in that bucket rather than
     *     counted in MRR.
     *   - `PlanController`'s `H1` rule, which is `Rule::in(array_keys(Plan::$arrDuration))` and
     *     therefore also strict.
     *
     * "Billable" is exactly "the MRR producer can read it", so this agrees with the second. A trim
     * here would admit `'Month '` as billable while the platform's own revenue figure files that
     * subscriber under *Duration not recognised* — a period the product says it can bill and
     * cannot count. The mutation list applies the engine's reading as a mutant, and
     * `PlanRequestDurationRuleTest` separates the three with inputs on which they disagree.
     */
    private function periodIsBillable(Plan $plan): bool
    {
        $stored = is_string($plan->duration) ? $plan->duration : '';

        return in_array($stored, array_keys(Plan::$arrDuration), true);
    }
    public function cancelRequest($id)
    {
        /*
         * OWNERSHIP, 2026-12-07 (tenant-authz review Finding 2 — a PRE-EXISTING IDOR closed here
         * because this surface was under review): `$id` is a route parameter, so without this a
         * merchant could cancel ANY account's pending plan request and null its `requested_plan`
         * flag by posting another user's id. The target is derived from the authenticated
         * principal, never from the URL: a merchant may cancel only their OWN request; the platform
         * operator may cancel any (there is no super-admin bypass, so the operator is tested first).
         */
        $actor = auth()->user();
        $isOperator = $actor instanceof User && \App\Policies\UserPolicy::isOperator($actor);

        if (! $actor instanceof User || (! $isOperator && (int) $actor->getKey() !== (int) $id)) {
            abort(403);
        }

        $user = User::find($id);

        if (! $user instanceof User) {
            abort(404);
        }

        $user['requested_plan'] = '0';
        $user->update();
        PlanRequest::where('user_id', $id)->delete();

        return redirect()->back()->with('success', __('Request Canceled Successfully.'));
    }

    public function acceptRequest($id, $response)
    {
        if (! auth()->user() || auth()->user()->type != 'super admin') {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }

        // A request is decided once. Two answers at once, a double click for instance, both found it still open: the
        // plan was given twice and two paid orders were recorded. The second now waits here, and finds it gone.
        return RetriedTransaction::run(function () use ($id, $response) {
            $plan_request = PlanRequest::disableCache()->whereKey($id)->lockForUpdate()->first();
            $setting = getSuperAdminAllSetting();
            if (!empty($plan_request)) {
                $user = User::disableCache()->whereKey($plan_request->user_id)->lockForUpdate()->first();

                if ($response == 1) {
                    $plan = Plan::find($plan_request->plan_id);

                    if (! $user || ! $plan) {
                        return redirect()->back()->with('error', __('Plan fail to upgrade.'));
                    }

                    /*
                     * `$user->plan_id = $plan_request->plan_id;` USED TO SIT HERE AND IS GONE —
                     * owner ruling `J28`, 2026-12-02.
                     *
                     * It was redundant: `User::assignPlan()` three lines below sets `plan_id` from
                     * the plan it resolves and saves the row itself, and
                     * `$plan_request->plan_id === $plan->id` by construction, so the only case it
                     * changed was a request naming a plan that no longer exists — where it left a
                     * DANGLING `plan_id` that `assignPlan()` then declined to touch. Removing it is
                     * strictly safer there.
                     *
                     * AND IT BROKE `J28`. `RenewalAnchor` preserves unused paid time only for a
                     * SAME-PLAN renewal, which it decides from the subject's `plan_id` as it stands
                     * when `assignPlan()` is entered. Writing the target id here made that test
                     * TRUE for every accepted plan request, including a genuine CHANGE of plan — so
                     * an operator accepting a merchant's move from plan A to plan B would have
                     * handed them A's unused remainder on top of B's period, which is entitlement
                     * nobody bought and a question CLAUDE.md §2 reserves to the owner.
                     *
                     * MEASURED: of 99 `->assignPlan(` invocations with a variable receiver across
                     * `app/` and `packages/`, this was the ONLY one that wrote the receiver's own
                     * `plan_id` beforehand. `RenewalAnchorPremiseTest::test_no_caller_writes_the_subjects_plan_id_before_assigning`
                     * is the census that keeps it the only one.
                     */
                    $user->requested_plan = $plan_request->plan_id;
                    $user->	requested_plan = '0';
                    $user->save();

                    $assignPlan = $user->assignPlan($plan_request->plan_id, $plan_request->duration);

                    if ($assignPlan['is_success'] == true && !empty($plan)) {

                        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
                        PlanOrder::create(
                            [
                                'order_id' => $orderID,
                                'name' => null,
                                'email' => null,
                                'card_number' => null,
                                'card_exp_month' => null,
                                'card_exp_year' => null,
                                'plan_name' => $plan->name,
                                'plan_id' => $plan->id,
                                'price' => $plan->price,
                                'coupon' => null,
                                'coupon_json' => null,
                                'discount_price' => null,
                                'store_id' => null,
                                'price_currency' => !empty($setting['CURRENCY_NAME']) ? $setting['CURRENCY_NAME'] : 'usd',
                                'txn_id' => '',
                                'payment_type' => 'Manually',
                                'payment_status' => 'succeeded',
                                'receipt' => null,
                                'user_id' => $user->id,
                                // 'store_id' => $user->current_store,
                                'store_id' =>1,

                            ]
                        );

                        /*
                         * `J35` — THE OPERATOR'S DECISION IS RECORDED, ON A PATH WHERE IT WAS NOT.
                         *
                         * THE PLACEMENT BEFORE `delete()` IS DEFENSIVE AND IS **NOT** LOAD-BEARING,
                         * measured rather than assumed: moving this call after the delete writes
                         * the SAME row, because the model instance keeps its attributes in memory
                         * and `record()` reads the key and class from the instance, not from the
                         * table. That mutation was applied and the suite stayed green, so the test
                         * does not claim an ordering it cannot see — the comment that did claim it
                         * was removed rather than left to mislead the next reader.
                         *
                         * MEASURED 2026-12-06 while building the operator decision queue: of the
                         * six populations that queue lists, five already record who decided, when
                         * and why — `operator_action_approvals` (`approved_by`, `decided_at`,
                         * `refusal_reason`), `support_access_approvals` (`approver_id`, `reason`,
                         * a declined row kept rather than deleted), `kyc_verifications` and
                         * `kyc_documents` (`reviewed_by`, `reviewed_at`, `review_note`) and
                         * `module_review_records` (the same three). **`plan_requests` recorded
                         * NOTHING**: its table is `user_id`, `plan_id`, `duration` and timestamps,
                         * and both arms of this handler `delete()` the row — so an ACCEPTED request
                         * left a `plan_orders` row that does not say who approved it, and a
                         * REJECTED one left no trace at all. That is the one operator decision in
                         * this product that was unattributable, on a path that assigns a paid plan.
                         *
                         * `AuditLog::record()` is the central trail (`IAM-004`) and is NOT
                         * `Cachable`, so nothing here serves a stale read; it resolves the actor
                         * from the `web` guard explicitly and carries the impersonation marker, so
                         * an operator approving a plan while impersonating is attributable rather
                         * than filed under the merchant. No migration, no new table and no new
                         * model: the trail this needed already existed and was not called.
                         *
                         * WHAT THIS DOES NOT DO, said plainly rather than implied: there is no
                         * reason FIELD on either arm — the screen offers none — so the row records
                         * the outcome, the actor, the moment and what was asked, and the words of a
                         * refusal are still nowhere. Adding them is a form and a merchant-facing
                         * notification, recorded as the residual on `SAAS-003` rather than invented
                         * here.
                         */
                        AuditLog::record('plan_request.accepted', $plan_request, [], [
                            'plan_id' => $plan->id,
                            'plan_name' => $plan->name,
                            'duration' => $plan_request->duration,
                            'merchant_id' => $user->id,
                            'order_id' => $orderID,
                        ]);

                        $plan_request->delete();

                        return redirect()->back()->with('success', __('Plan successfully upgraded.'));
                    } else {
                        return redirect()->back()->with('error', __('Plan fail to upgrade.'));
                    }
                } else {
                    /*
                     * `SAAS-002`'s RESIDUAL, CLOSED 2026-12-06: A REFUSAL NOW SAYS WHY, AND THE
                     * MERCHANT IS TOLD.
                     * -------------------------------------------------------------------------
                     *
                     * This arm deletes the request and writes no order, so before 2026-12-06 an
                     * operator could decline a merchant's plan request and NOTHING anywhere said
                     * it had happened -- not to the platform and not to the merchant, whose
                     * request simply vanished from their account. The audit record closed the
                     * platform's half. This closes the other two: the operator's own words, and a
                     * notice the merchant can actually read.
                     *
                     * THE REASON IS REQUIRED, AND THAT IS A PRODUCT DECISION RATHER THAN
                     * VALIDATION FOR ITS OWN SAKE. The merchant is SHOWN this text. An optional
                     * field would be left empty on the busiest day and the notice would then read
                     * "your request was declined" with a blank where the reason belongs -- worse
                     * than no notice, because the merchant now knows a reason exists and cannot
                     * read it. So a blank refusal REFUSES: the request stays pending, nothing is
                     * recorded, nothing is sent, and the operator is told what to do. The accept
                     * arm is deliberately asymmetrical: an approval needs no justification,
                     * because the merchant gets the plan.
                     *
                     * CAPPED AT 500 CHARACTERS and stored verbatim. `audit_logs` and the
                     * merchant's notice hold the SAME string, so a dispute is answered with the
                     * sentence the merchant actually read rather than a paraphrase. It is escaped
                     * where it is rendered -- Blade's `{{ }}` on the web, JSON for the app -- and
                     * `XSS` middleware is not relied on for it.
                     */
                    $reason = mb_substr(trim((string) request('reason')), 0, 500);

                    if ($reason === '') {
                        return redirect()->back()->with('error', __('Say why you are declining this request. The merchant is shown the reason, so a refusal with nothing in it tells them only that they were refused.'));
                    }

                    $user['requested_plan'] = '0';
                    $user->update();

                    /* The requested plan is named from the request rather than from a `Plan`
                       lookup, which may be gone; see the accepted arm for the full measurement,
                       including why this call's position relative to the delete does not matter. */
                    AuditLog::record('plan_request.rejected', $plan_request, [], [
                        'plan_id' => $plan_request->plan_id,
                        'duration' => $plan_request->duration,
                        'merchant_id' => $user->id,
                        'reason' => $reason,
                    ]);

                    /* THE MERCHANT'S HALF, THROUGH THE MECHANISM THAT ALREADY EXISTS rather than a
                       second one beside it: `StoreNotificationService` is what every other
                       merchant-facing notice goes through, it writes the row the bell and the app
                       both read, and its new method writes in the MERCHANT'S language rather than
                       the operator's. A null plan row is fine -- the notice then names no plan
                       rather than inventing one. */
                    // After the commit: it also calls the push service, and a request that was not declined tells nobody.
                    DB::afterCommit(fn () =>
                    app(\App\Services\StoreNotificationService::class)->planRequestDeclined(
                        $user,
                        $plan_request->plan_id === null ? null : (int) $plan_request->plan_id,
                        Plan::find($plan_request->plan_id)?->name,
                        $reason
                    ));

                    $plan_request->delete();

                    return redirect()->back()->with('success', __('Request Rejected Successfully. The merchant has been told, with your reason.'));
                }
            } else {
                return redirect()->back()->with('error', __('Something went wrong.'));
            }
        });

    }

}
