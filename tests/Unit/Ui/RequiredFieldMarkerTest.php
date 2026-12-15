<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * P2.5-WAVE-18 — every required merchant field carries the design system's required marker.
 * ================================================================================================
 *
 * MEASURED BEFORE THE CHANGE: 14 required fields carried a marker and 149 did not, across 56
 * merchant views. The convention was not missing -- it was already defined, already documented and
 * already shipping:
 *
 *   public/css/store-syria-ds.css   `.ss-label__required { color: var(--ss-danger); ... }`
 *   (cited by its selector, not its line: the rule has since moved to :1002 and the `:907`
 *    that stood here was 95 lines stale, in a docblock whose own subject is a ratchet)
 *                                       with the reason beside it: "Optional-marking is better
 *                                       than required-marking when most fields are required, but
 *                                       the host's forms mark required, so we match the host."
 *   resources/views/components/ss/secret-field.blade.php:41   already emits exactly this shape.
 *
 * So this slice applies an existing decision to the views that never received it. It is not a new
 * design choice and does not need one.
 *
 * THE MARKER SITS AFTER THE LABEL, NOT INSIDE IT. `Form::label()` escapes its text unless a fourth
 * argument disables escaping, and threading `$escape_html = false` through 149 call sites to
 * inject markup is a worse trade than one sibling span. It changes nothing for assistive
 * technology either way: the marker is `aria-hidden`, and what actually announces the constraint
 * is the control's own `required` attribute.
 *
 * THIS TEST IS THE AUTHORITY, not the tool. docs/development/phase-2.5/tools/mark-required-fields.py
 * applies the same rule and is re-runnable, but if the two ever disagree this one fails and the
 * tool is what gets corrected.
 *
 * WHY front_end IS EXCLUDED: the storefront is Phase 03 by the approved six-phase plan. Excluded
 * by directory, and the count below is asserted so the exclusion cannot quietly swallow the
 * merchant tree too.
 */
class RequiredFieldMarkerTest extends TestCase
{
    /**
     * ONE SHAPE, and the loosened version is gone deliberately.
     *
     * The first draft of this test also accepted `<sup class="text-danger">*</sup>`, the shape 14
     * fields already used -- and then MEASURING it showed why that was wrong: `.text-danger` is
     * `rgb(255,58,110)`, IDENTICAL in style.css and style-dark.css, and it fails AA on every
     * ground this application has: 3.45:1 on the white modal, 4.13:1 on the dark card, 4.48:1 on
     * the dark page. Accepting it would have let the ratchet certify an illegible marker.
     *
     * Only TWO merchant views carried that shape (plans/request and payment/authorizenet, five
     * each, one of them with a DUPLICATE class attribute), so converging them cost ten lines and
     * left the merchant tree with a single marker. The other 34 `<sup>` markers are all under
     * front_end/, which is Phase 03 and out of this slice.
     */
    private const MARKER_SHAPES = '/ss-label__required/';

    /** The census must really have walked the merchant tree. */
    private const MINIMUM_VIEWS_PARSED = 350;

    public function test_premise_the_census_walks_the_merchant_views(): void
    {
        [$parsed, , ] = $this->census();

        $this->assertGreaterThan(self::MINIMUM_VIEWS_PARSED, $parsed,
            'Only ' . $parsed . ' merchant views were parsed. The walk is broken and the '
            . 'assertion below proves nothing.');
    }

    /** And it must really find required fields, or "none unmarked" is vacuously true. */
    public function test_premise_the_census_finds_required_fields_at_all(): void
    {
        [, $withMarker, $without] = $this->census();

        $this->assertGreaterThan(100, $withMarker + count($without),
            'The census found ' . ($withMarker + count($without)) . ' required fields in the '
            . 'merchant views. It measured 163 when this slice was written, so a number this low '
            . 'means the detector stopped matching and the result is meaningless.');
    }

    /**
     * THE COUNT IS RATCHETED, NOT FLOORED, because a floor of 100 lets a 165-field detector decay
     * to 101 in silence and the figure that proves `isRequired()` was NARROWED and not WEAKENED
     * would then live only in a docblock.
     *
     * 165 was measured on this tree: 167 before the translated-copy redaction, 165 after, the two
     * removed being `AppSetting/index.blade.php` (pre-existing, a note rather than a control) and
     * `setting/recaptcha_setting.blade.php` (GAP-060 WS5's instruction). See `isRequired()`.
     *
     * **167 since 2026-11-26**, and the rise is a rise rather than a drift: Phase 06 `CTRL-001`'s
     * feature-control screen added THREE required controls -- a feature key, a pilot group and a
     * store number -- and all three carry the marker. This ratchet is what MADE them carry it: they
     * shipped unmarked, this test failed, and the markers were added in the same change. Which is
     * the ratchet working, and is why the number lives here and not in prose.
     *
     * THREE CONTROLS, +2 ON THIS COUNT, AND THE DISCREPANCY IS THE INSTRUMENT RATHER THAN A MISSING
     * MARKER. Measured, after 168 was tried first and read 167. `blocks()` splits on an opening
     * `<div>` whose class names `form-group` or a `col-*`, and a block is then judged as a WHOLE:
     * `isRequired($block)` is a boolean. The feature key sits in one `col-12` card and the pilot
     * group and the store number sit together in another, so the second pair is one block and is
     * counted once.
     *
     * So this figure is "blocks containing at least one required control", not "required controls"
     * -- which the method's own name slightly misdescribes, and the name is a frozen identity (see
     * the note on this method) rather than something to correct here. Recorded because the next
     * person to add two required fields to one column will see +1 and reasonably wonder which of
     * them the census lost. It lost neither; marking is judged per block too, and both markers are
     * present.
     *
     * IF THIS FAILS LEGITIMATELY — somebody added or removed a required merchant field — the fix
     * is to change the number here in the same commit, so the change is visible in a diff rather
     * than absorbed. A DROP is the one to look at hard: it means either a field lost its
     * `required` attribute or the detector stopped seeing a shape it used to see.
     */
    public function test_the_detected_required_field_count_is_the_measured_one(): void
    {
        [, $withMarker, $without] = $this->census();

        /* 165 -> 171 on 2026-11-27, AND IT IS THREE WORKSTREAMS. The decomposition is written out
           because this block has twice been credited to one of them: the integration merge took
           `ws/p6-ops`'s side and attributed the whole move to OPS-003's "three controls", leaving
           the arithmetic one short, and `ws/p6-ctrl` then arrived from the same base of 165 with
           its own +2. MEASURED per view, not reasoned from the diffs:

             +2  `superadmin/platform_incidents/index.blade.php` [OPS-003] -- `title` and
                 `severity` on the "record an incident" form.
             +1  `superadmin/platform_incidents/show.blade.php` [OPS-003] -- `note` on the
                 add-a-note form.
             +1  `kyc/index.blade.php` [GAP-194 / KYC-002] -- the document upload form.
             +2  `platform/feature_control.blade.php` [CTRL-001] -- a feature key in one card, and
                 a pilot group with a store number in another.

           TWO OF THE THREE MOVED THIS COUNT BY LESS THAN THEIR CONTROL COUNT, which is the
           instrument and not a missing marker -- the same fact found independently by both
           workstreams, which is why their notes agree and both are kept. `blocks()` splits on the
           field WRAPPER and `isRequired($block)` judges a block as a WHOLE, so one `col-12` is one
           row however many required controls sit inside it. KYC's upload form carries FOUR and
           moves this by one; CTRL's screen carries THREE in two cards and moves it by two.
           Measured 2026-11-27: `kyc/index.blade.php` contributes exactly 1 counted block and 0
           unmarked ones. A reader seeing `+4` against three incident controls would conclude three
           of KYC's four were unmarked, and one seeing `+2` against CTRL's three would look for the
           third.

           A RISE, which this docblock names as the benign direction, and every one arrives MARKED
           -- but only because this ratchet said so first. The incident views and the
           feature-control screen BOTH shipped with the `required` attribute and no marker beside
           the label; nothing about the rendered page, and none of either workstream's own tests,
           could see it.

           171 -> 173 on 2026-11-29, `P04-P4-02` / `INV-001`'s merchant warehouse screens. MEASURED
           per view through this class's own `blocks()` and `isRequired()` rather than reasoned from
           the diff, because the paragraph above records two workstreams moving this figure by less
           than their control count:

             +1  `resources/views/warehouses/index.blade.php` -- the warehouse NAME on the
                 "add a warehouse" form (1 counted block, 0 unmarked).
             +1  `resources/views/warehouses/edit.blade.php`  -- the warehouse NAME on the edit
                 form (1 counted block, 0 unmarked).

           Both arrive MARKED, and unlike the three rises above that is not because this ratchet
           said so first: the convention was copied from `customer_segments/index.blade.php` before
           the first run. The rest of both forms -- code, address, order of use, the two checkboxes
           -- is optional on purpose, so there is nothing else here for the census to find.

           173 -> 178 on 2026-12-01, `SUPPORT-004` (b) / `SUPPORT-005`'s OPERATOR support-access
           request and approval queue -- the half both requirement rows name as missing. MEASURED
           the same way, per view, for the reason above:

             +5  `resources/views/superadmin/support_access_queue.blade.php` -- the "ask for access
                 to a store" form: the store number, the kind, the scope, the duration and the
                 reason (5 counted blocks, 0 unmarked).

           All five arrive MARKED, and like the warehouse pair that is because the convention was
           copied -- here from `superadmin/platform_incidents/index.blade.php`, which is itself one
           of the views this ratchet had to correct. Nothing else on that form is optional: a
           support request with no stated reason is one nobody can agree to, which is why the
           writer's own clause refuses it and the column is NOT NULL. */
        /* 178 -> 179 [2026-12-02, OWNER RULING `I10`/`I19`]: ONE new required control, and it is
           the only one the ruling needed. `resources/views/platform/docs/editorial.blade.php`'s
           delegation form takes `deleg-user`, the number of an EXISTING user account the operator
           chose. It is required because a delegation naming nobody grants nothing, and it has no
           default because the ruling says *"The owner will assign actual people later. Do not
           invent named personnel"* -- so there is no placeholder id and no example.

           The form's other two controls are NOT required and that is deliberate rather than an
           omission: the language defaults to both (a `<select>` whose first option is the widest
           grant, which is the operator's commonest case), and the note is the operator's own words
           about why -- a MANDATORY note would invite writing a job title into a field the ruling
           reserves to the owner. */
        /* 179 -> 181 [2026-12-04, `P04-CH-01` / `CHAN-001`..`CHAN-004`]: the merchant's
           sales-channel screen, which is section 04-G's five obligations becoming reachable by the
           merchant they belong to. MEASURED per view through this class's own `blocks()` and
           `isRequired()` rather than reasoned from the diff, for the reason the paragraphs above
           record twice -- two workstreams moved this figure by less than their control count:

             +2  `resources/views/channels/index.blade.php` -- the "add a sales channel" form: the
                 channel CODE and the channel NAME (2 counted blocks, 0 unmarked).

           Both arrive MARKED, and unlike the three rises above that is NOT because this ratchet
           said so first -- it is, which is worth recording honestly: the first form of this view
           shipped the `required` attribute with no marker beside either label, and this ratchet is
           what found it, exactly as it found the incident views and the feature-control screen.

           NOTHING ELSE ON THESE SCREENS IS REQUIRED, and that is deliberate rather than an
           omission. The per-channel rule form's three controls are a `<select>` whose options are
           the closed publication vocabulary, a checkbox, and a price box WHOSE EMPTINESS IS A
           MEANING: `ChannelCatalogue::setRule()`'s contract is that an absent override means "the
           central catalogue's own price", so marking it required would remove the merchant's only
           way of saying that. The channel-state form's name, default publication and authority all
           have current values to fall back on. `resources/views/channels/rules.blade.php` and
           `channels/unavailable.blade.php` therefore contribute 0 counted blocks each. */
        /* 181 -> 183 [2026-12-05, `PRD-003` / `PRD-006`]: product collections and per-product
           customisations. MEASURED per view through this class's own `blocks()` and `isRequired()`,
           for the reason the paragraphs above record three times:

             +1  `resources/views/product_collection/_form.blade.php` -- the collection NAME, the
                 one thing a collection cannot be saved without (1 counted block, 0 unmarked).
             +1  `resources/views/product_customisation/index.blade.php` -- the customisation
                 LABEL, which is what the shopper reads beside the field (1 counted block, 0
                 unmarked).

           The other three views of the slice contribute 0 counted blocks each: the two form
           wrappers (`create`, `edit`) hold no control of their own, and the collection LIST holds
           no form but the delete one.

           BOTH ARRIVED UNMARKED AND THIS RATCHET IS WHAT FOUND THEM, which is the fourth time it
           has done that and is recorded rather than smoothed over: the `required` attribute and
           `'required' => 'required'` were on both controls, with no marker beside either label, so
           the only way a merchant would learn the field was mandatory was to submit and read the
           browser's own untranslated refusal. The markers were added in the same change.

           NOTHING ELSE ON THESE SCREENS IS REQUIRED, deliberately. The collection KIND and the
           product SORT are `<select>`s whose first option is the default the handler applies
           anyway (`CollectionKind::MANUAL`, `CollectionSort::MANUAL`); the DESCRIPTION, the rule
           rows and the product picker are all legitimately empty on a collection being built, and
           a manual collection with no products yet is a real state the list renders. On the
           customisation form the TYPE select defaults the same way, the HINT is optional, and the
           LONGEST ANSWER box's EMPTINESS IS A MEANING -- `ProductCustomisationController::maxLength()`
           reads an absent or non-positive value as "no ceiling", so marking it required would
           remove the merchant's only way of saying that, exactly as the channel price override
           above. The OPTION rows are required for some types and not others
           (`CustomisationFieldType::needsOptions()`), which is a per-type rule the handler enforces
           and a markup attribute cannot express: `required` on them would refuse a text field. */
        /* 183 -> 184 [2026-12-05, `PRD-005`]: the complementary-products screen, where a merchant
           records which of their products go with which. MEASURED per view through this class's
           own `blocks()`, `isRequired()` and `hasLabel()` -- called by reflection on this very
           class so the instrument is the same one, not a re-reading of its rules -- for the reason
           the paragraphs above record four times:

             +1  `resources/views/product_complement/index.blade.php` -- the PRODUCT picker on the
                 "add a complementary product" form (2 blocks, 1 counted, 0 unmarked).

           It arrives MARKED, and this time not because this ratchet said so first: the marker was
           written with the label. A suggestion naming no product is nothing at all, and the
           `<select>` has no default -- its options are this store's own unchosen products, so
           there is no sensible first option to fall back on and the handler refuses an absent or
           unparseable value by reason (`ProductComplements::BAD_REQUEST` -> "Please choose a
           product.").

           NOTHING ELSE ON THIS SCREEN IS REQUIRED, deliberately. The reorder form's POSITION boxes
           are pre-filled with each row's current position and an unchanged form is a valid
           submission that reorders nothing; `ProductComplements::reorder()` ignores a key naming a
           row the product does not have rather than refusing the whole post, so marking them
           required would turn a no-op into an error. The remove forms carry no control at all --
           `@csrf` and `@method('DELETE')` -- which is why they contribute no counted block even
           though they are three forms on one screen.

           THE STOREFRONT HALF CONTRIBUTES NOTHING AND IS NOT COUNTED EITHER WAY:
           `resources/views/front_end/pages/complementary-products.blade.php` is under `front_end/`,
           which this census excludes by directory, and it holds no form. */
        /* 185 -> 190 ON 2026-12-05 [`P04-COD-01`, the cash-collection card]: FIVE, the whole of
           the recording form -- the collector, which collector, the amount, when the cash changed
           hands and the supporting evidence. Every one of the five is genuinely required by
           `CodCollectionService::refusalFor()`, which is the owner's wording of 2026-10-24, so
           none of them is a marker added to satisfy this census: an event missing any of the five
           is refused by name.

           ALL FIVE SHIPPED UNMARKED AND THIS RATCHET IS WHAT CAUGHT THEM, which is the third time
           this file records that happening (see the notes above). They now carry the marker AND
           `aria-required="true"`, because the marker is `aria-hidden` and the constraint has to be
           announced as well as drawn. */
        /* 190 -> 191 [2026-12-06, `INV-002`]: ONE new block, the reserve form on
           `stock_hold/index.blade.php`. It holds FIVE required controls -- the product, the units,
           what they are held for, the reference and the expiry -- and this figure counts BLOCKS,
           so the +1 is right and the five are not five. ALL FIVE SHIPPED WITH THE `required`
           ATTRIBUTE AND NO MARKER, and this ratchet is what caught them rather than a reviewer,
           which is now the fourth time this file records that. They carry the marker AND
           `aria-required="true"`, for the reason the note above gives: the marker is `aria-hidden`,
           so the constraint has to be announced as well as drawn. Every one of the five really is
           required -- a hold with no product, no quantity, no justification, no reference or no
           expiry is refused by `StockHolds::place()` rather than stored, and the expiry in
           particular is what makes a hold collectable on read instead of forever. */
        /* 190 -> 193 [2026-12-06, lane G, `P05-09` + `MKT-007`], AND THE SPLIT IS MEASURED RATHER
           THAN COUNTED FROM THE MARKUP, because the two disagree. The two screens add FIVE required
           controls between them -- the campaign composer's name, subject and message
           (`marketing/campaigns/create.blade.php`) and the recovery automation's minimum interval
           and daily cap (`recovery_queue/index.blade.php`) -- and the detector finds THREE. Taken
           out one at a time it reads 192 without the composer and 191 without the recovery queue,
           so the composer's three controls resolve to ONE detected field and the queue's two to
           two: this census judges per BLOCK, which its own note above records, and a reader
           attributing the rise from the `required` attributes would have written 195 here and been
           wrong by two in the direction that makes the ratchet vacuous.

           BOTH RECOVERY-QUEUE LABELS SHIPPED UNMARKED and this ratchet is what caught them, which
           is the fourth time this file records that happening: they now carry the marker, and the
           `required` attribute on each input is what announces the constraint. */
        /* 191 -> 194 AT LANE G's MERGE [2026-12-06], and the +3 is MEASURED on the merged tree rather
           than summed. Two screens arrive with FIVE required controls between them -- the campaign
           composer's name, subject and message (`marketing/campaigns/create.blade.php`) and the
           recovery automation's minimum interval and daily cap (`recovery_queue/index.blade.php`) --
           and the detector finds THREE, because it judges per BLOCK: the composer's three controls
           resolve to one detected field and the queue's two to two. A reader attributing the rise from
           the `required` attributes would have written 196 here and been wrong by two in the direction
           that makes a ratchet vacuous. The arriving branch declared 190 -> 193 against its own base;
           its +3 and mine agree, which BRACKETS the reading instead of summing. Both recovery-queue
           labels shipped UNMARKED and this ratchet is what caught them -- the fourth time this file
           records that -- and they now carry the marker, with the `required` attribute announcing the
           constraint. */
        /* 190 -> 194 on 2026-12-06 [`P01-LEDGER-SEC-32` (d), lane M]: the FOUR required fields
           on the operator's host-claim release form (`superadmin/host_claims.blade.php`) --
           the host, the kind, the reason and the ownership acknowledgement. The last two are
           required because owner decision `D4` names the reason as one of the five fields the
           audit record must carry and requires the release to follow "verifying ownership".
           AND THE RATCHET EARNED ITS KEEP AGAIN: the acknowledgement checkbox shipped
           `required` with NO marker and this test is what found it, which is the fourth time
           this file records that -- it now carries the asterisk and `aria-required="true"`. */
        /* 194 -> 198 AT LANE M's MERGE [2026-12-06]: the FOUR required fields on the operator's
           host-claim release form (`superadmin/host_claims.blade.php`) -- the host, the kind, the
           reason and the ownership acknowledgement. The last two are required because owner
           decision `D4` names the reason as one of the five fields the audit record must carry and
           requires the release to follow "verifying ownership". The arriving branch declared
           190 -> 194 against its own base; its +4 and the +4 measured here AGREE, which brackets
           the reading. AND THE RATCHET EARNED ITS KEEP AGAIN, which is now the FIFTH time this file
           records it: the acknowledgement checkbox shipped `required` with NO marker and this test
           is what found it -- it now carries the asterisk and `aria-required="true"`. */
        /* 190 -> 193 ON 2026-12-06 [`ANA-003`(b), lane L]: the merchant's custom-report screen,
           `resources/views/analytics/custom-reports.blade.php`. MEASURED per view through this
           class's own `blocks()`, `isRequired()` and `hasLabel()`, for the reason the paragraphs
           above record five times:

             +3  the report NAME and `Each row is` on the "define a report" form, and the schedule
                 NAME on the "e-mail me this report" form (3 counted blocks, 0 unmarked now).

           ALL THREE SHIPPED UNMARKED AND THIS RATCHET IS WHAT CAUGHT THEM -- the sixth time this
           file records that, and it is recorded rather than smoothed over because the slice that
           built the screen had run `tests/Feature/Reports` and `tests/Feature/Analytics` and not
           `tests/Unit/Ui`, which is exactly the gap a per-slice test selection leaves. They now
           carry `ss-label__required` AND `aria-required="true"`, for this file's own stated reason.

           Every one is genuinely refused when absent --
           `MerchantAnalyticsController::storeCustomReport()` rejects a blank name by reason, and
           refuses a dimension that is not a key of `CustomReportDefinition::dimensions()`, and
           `MerchantAnalyticsController::storeSchedule()` rejects a blank schedule name -- so none is a marker added to satisfy
           this census.

           NOTHING ELSE ON THAT SCREEN IS REQUIRED, deliberately. `How often` is a `<select>` whose
           first option is the cadence the handler applies anyway; the period controls belong to the
           shared `x-ss.period-picker` and carry their own defaults; and the delete, pause, resume
           and stop forms carry no control at all -- `@csrf`, `@method` and a hidden name -- which is
           why six forms on one screen contribute three counted blocks. */
        /* 190 -> 196 ON 2026-12-06 [`IAM-001`, the operator staff delegation screen]: SIX, on
           `superadmin/operator_staff.blade.php` -- the five fields of the provisioning form (the
           member's name, their email, the first password twice, and why this person has this
           access) plus the per-member "why this change" note on each edit row. Every one of the
           six is refused by name rather than marked to satisfy this census: `name`, `email` and
           `password|confirmed` by the handler's `validate()`, and both notes by
           `OperatorDelegations::delegate()`, whose "A delegation must state why it was given."
           clause is mutation-tested (roster entry 11 in `mutate-iam001.py`).

           The capability fieldset's legend carries the marker too and is NOT one of the six: the
           detector keys on the `required` attribute, and a group of checkboxes cannot carry one
           without requiring EVERY box. The handler enforces "at least one" instead. */
        /* 198 -> 199 ON 2026-12-06 [`SUPPORT-001`, the support QUEUE screen]: ONE, on
           `support_queue/index.blade.php` -- the "hand these tickets to" colleague picker on the
           hand-over form, which is the one control on the screen that writes anything. It is
           refused by name rather than marked to satisfy this census: `SupportQueueController::reassign()`
           answers *"Choose who the tickets are moving from and to."* for a missing or non-integer
           value and *"That is not a member of this team."* for one outside `assignableUserIds()`,
           both driven. The hidden `from` field carries no marker and is not one of the one: it is
           not a control a merchant fills in, and marking it would draw an asterisk beside nothing. */
        /* 199 -> 201 [2026-12-06, `J31`'s approver limb, lane I]: TWO on the operator's delegation
           form in `kyc/queue.blade.php` -- the reviewer's email address and which kind of
           verification they may review. Both are genuinely required and both are refused by name
           as well as marked: `KycVerificationController::delegateReviewer()` validates the address
           and then answers *"No reviewer was delegated: that address does not belong to a user of
           this platform."* for one with no row, and *"That is not a kind of verification this
           platform issues."* for an authority outside the three-constant allowlist -- so the
           asterisk is a courtesy and the refusal is the control. The optional note carries no
           marker, which is the point of marking at all. */
        /* 190 -> 182 ON 2026-12-06 [`GAP-523`, lane K]: MINUS EIGHT, AND A DROP IS THE DIRECTION
           THE MESSAGE BELOW CALLS VACUITY -- so it is accounted for field by field rather than
           just lowered.

           `resources/views/order/create.blade.php` and `order/edit.blade.php` were DELETED. They
           were stale copies of the coupon form (they posted to `coupon.store` / `coupon.update`)
           rendered by nothing; the decision is recorded in
           `Tests\Unit\Ui\MerchantChoiceInstructionResidualTest::DEAD_VIEWS`, which asserts both
           that nothing renders those view NAMES and that the files stay absent.

           The eight are FOUR PER FILE, the same four in each, and every one of them is a COUPON
           field sitting in the `order/` directory -- `name`, `discount`, `limit` and
           `coupon_expiry_date`, each with `<span class="ss-label__required" aria-hidden="true">*`.
           That is the whole of the drop: 4 + 4 = 8, and no surviving view lost a marker.

           AND THE EIGHT ARE AN ARGUMENT FOR THE DELETION RATHER THAN A COST OF IT. Those markers
           were added by an earlier sweep of this very census -- effort spent making a screen
           announce its constraints correctly on a screen that no route can reach. A census over
           the view tree cannot tell the difference between a surface and a file, which is why
           `MerchantChoiceInstructionResidualTest`'s reachability limb exists; this entry is what
           it looks like from the other end. */
        /* P2.5-F-02's POS till composition slice took this from 182 to 184, and the TWO are the
           most interesting entries in this list because NO FIELD GAINED `required`. The till's
           customer select and its discount input were BOTH already `required` and both had no
           label at all -- the select had none, the discount input was preceded by a bare
           `<span>Discount in our product</span>`. This detector pairs a required control with its
           LABEL, so neither was visible to it: two unmarked required fields sat on a merchant
           screen for the whole life of this ratchet and the census read 182 and clean. Labelling
           them is what made them countable, and the census then correctly reported both unmarked.
           Both now carry `.ss-label__required` inside `.ss-label-line`. A ratchet whose detector
           needs a label to see a field is blind to exactly the worst case -- a required control
           with no name -- which is worth knowing before trusting a zero here. */
        /* [p-k-premium integration 2026-12-06] RE-MEASURED on the merged tree, NOT summed. The
           integration branch's additions (above) and p-k's two movements (GAP-523 deleted two
           unreachable coupon-form copies in order/, minus eight; P2.5-F-02 labelled two already-
           required POS till fields, plus two) are both present here, so the figure is the
           detector's own reading on the merged tree rather than either branch's base. */
        /* 206 -> 208 [2026-12-12, Laravel-12 consolidation, PRICE-002 / GAP-186]: TWO, both on the
           new merchant price-list screen `resources/views/price_lists/index.blade.php` -- the
           PRODUCT select (`pl_product`) and the PRICE input (`pl_price`) on its "New price list"
           form. MEASURED per view through this class's own `blocks()` and `isRequired()`, for the
           reason the paragraphs above record several times: the detector judges per BLOCK, and the
           two sit in separate `col-sm-*` columns, so they count as two. BOTH ARRIVED MARKED -- the
           marker (`.ss-label__required`) was written beside each visible label in the same slice --
           so this ratchet did not have to catch them, and `no_required_merchant_field_is_left_unmarked`
           stays green. Every one is genuinely required: `PriceListController::store()` refuses a
           missing product or a non-positive unit price by name. The screen's third required control,
           the per-row inline-edit `unit_price` on the LIST table, is labelled only by a
           visually-hidden label (its visible name is the "Price" column header), so it is excused a
           marker and counted in the hidden-labelled set below rather than here. */
        /* 208 -> 210 ON 2026-12-15 [`PRICE-002`, the MARKETS axis]: the two controls of the "New
           market" form on `store_markets/index.blade.php` -- `market_name` and `market_code`, the
           region's display name and its per-store handle -- each carrying a visible `*` marker
           beside a visible label. The screen's THIRD required control, the inline rename on the
           list row, is labelled only by a visually-hidden label (its visible name is the "Market"
           column header) and so is counted in the hidden-labelled set below instead, exactly as
           `price_lists/index.blade.php`'s inline `unit_price` is. MEASURED, not summed from the
           two-field intent: the create form's `is_active` checkbox and the per-row active
           checkbox are NOT required and do not appear here, which is the half of the count a
           reader would get wrong by reading the view's `required` greps alone (four hits, two
           countable here). */
        $this->assertSame(210, $withMarker + count($without), sprintf(
            'The detector now finds %d required merchant fields on the merged tree, RE-MEASURED at '
            . 'the Laravel-12 consolidation (2026-12-12) where PRICE-002 added two on '
            . 'price_lists/index.blade.php (the product select and price input of the "New price '
            . 'list" form) and two more on 2026-12-15 on store_markets/index.blade.php (the market '
            . 'name and handle of the "New market" form), on top of '
            . 'the p-k-premium integration (2026-12-06), not summed: the integration branch grew the '
            . 'count through INV-002, lanes G/M/L, ANA-003, IAM-001 and J31, and p-k DELETED two '
            . 'unreachable coupon-form copies in order/ (GAP-523, minus eight) and LABELLED two '
            . 'already-required POS till fields (P2.5-F-02, plus two), on top of '
            . '`SUPPORT-001` added one (the assignee picker on the ticket reply screen, '
            . 'support/edit.blade.php -- the ticket\'s owner, beside its SLA deadline) on top of '
            . '`PRD-005` adding one (the complementary-product picker on '
            . 'product_complement/index.blade.php) on top of '
            . '`PRD-003`/`PRD-006` adding two (the collection name on '
            . 'product_collection/_form.blade.php and the customisation label on '
            . 'product_customisation/index.blade.php) on top of '
            . '`P04-CH-01`\'s merchant sales-channel screen adding two (the channel code and name '
            . 'on channels/index.blade.php) on top of '
            . '`I19`\'s documentation-delegation form adding one (`deleg-user` on '
            . 'platform/docs/editorial.blade.php) on top of '
            . 'SUPPORT-004/SUPPORT-005\'s operator support-access queue landed on top of '
            . 'P04-P4-02\'s two warehouse forms landed on top of the platform incident log, '
            . 'kyc/index.blade.php\'s upload form and CTRL-001\'s feature-control screen '
            . '(165 when the translated-copy redaction was added to '
            . 'isRequired()). A RISE means a required field was added (fine -- update this number, '
            . 'and say which view). A DROP means one lost its attribute, or the detector stopped '
            . 'matching a shape, which is the direction that turns this whole ratchet vacuous.',
            $withMarker + count($without)
        ));
    }

    /**
     * THE DETECTOR MUST READ MARKUP AND NOT THE PRODUCT'S OWN COPY — both directions, so the
     * redaction cannot be loosened into "nothing is ever required" and cannot drift back either.
     *
     * Added when a merchant-facing instruction containing the word "required" broke the ratchet;
     * `isRequired()`'s docblock has the measurement and names the pre-existing false positive the
     * same change removed.
     */
    public function test_the_detector_reads_attributes_and_not_translated_prose(): void
    {
        /* NEGATIVE: the word in copy the screen prints is not a required field. */
        $this->assertFalse($this->isRequired(
            '<label for="x">{{ __(\'X\') }}</label>'
            . '<select id="x" name="x"></select>'
            . '<p>{{ __(\'v2 makes the challenge box a required field; v3 does not.\') }}</p>'
        ), 'a sentence containing the word "required" is being read as a required control');

        $this->assertFalse($this->isRequired(
            '<p>{{ __("Use the Is Checkout Required feature to prevent guest checkout.") }}</p>'
        ), 'the same, in double quotes');

        /* POSITIVE CONTROLS: every shape that really is a required control still matches, including
           one whose sibling label is a translated string — otherwise this redaction would be a way
           of switching the ratchet off. */
        $this->assertTrue($this->isRequired('<input type="text" name="x" required>'),
            'a bare required attribute is no longer detected, so the ratchet is switched off');
        $this->assertTrue($this->isRequired('<input type="text" name="x" required/>'));
        $this->assertTrue($this->isRequired('<input type="text" name="x" required="required">'));
        $this->assertTrue($this->isRequired("Form::text('x', null, ['required' => 'required'])"));
        $this->assertTrue($this->isRequired(
            '<label for="x">{{ __(\'Name\') }}</label><input id="x" name="x" required>'
        ), 'a required control beside a translated label is no longer detected');
        $this->assertTrue($this->isRequired(
            "{{ Form::text('x', null, ['required' => 'required', 'placeholder' => __('Enter a name')]) }}"
        ), 'a required attribute in the same array as a translated placeholder is no longer detected');
    }

    /**
     * Bite-tested: deleting the marker from resources/views/tag/create.blade.php fails this with
     * that file and the label named.
     */
    /**
     * THE VISUALLY-HIDDEN-LABEL EXCLUSION, ASSERTED BY NAME AND NOT BY COUNT.
     *
     * TWO sites, both the same shape: a required control inside a data-table edit row whose visible
     * name is the table's OWN COLUMN HEADING, with a `<label class="...visually-hidden" for=...>`
     * so the control still has an accessible name and the `required` attribute conveys the
     * constraint. A marker on either would be an `aria-hidden` asterisk inside a hidden label --
     * drawn for nobody, announced to nobody, and worse than nothing because it reads as compliance.
     *
     *   - `channels/imports.blade.php` (measured 2026-12-06): the per-row product picker, where a
     *     merchant says which of their products an unmatched channel line is.
     *   - `price_lists/index.blade.php` (added 2026-12-12 with PRICE-002 / GAP-186): the per-row
     *     inline-edit `unit_price` input on the price-list table, whose visible name is the "Price"
     *     column header (`<th scope="col">`). This is the same editable-data-grid pattern as the
     *     channel picker above, and a per-row visible label would be redundant with the column
     *     header and would break the compact inline-edit cell -- so the hidden label is correct
     *     here rather than a label that ought to be visible. The SAME screen's "New price list"
     *     FORM gives its product and price controls ordinary visible labels with markers; those are
     *     counted above. Only the table's inline editor is excused.
     *
     * BY NAME, because a count is what let the exclusion's own first draft misfire: see the
     * reordering note in `census()`. A named set says WHICH field stopped being asked for a
     * marker, which is the only question worth asking of an exclusion.
     */
    public function test_the_visually_hidden_labelled_required_fields_are_exactly_these(): void
    {
        [, , , $hiddenLabelled] = $this->census();

        /* `store_markets/index.blade.php` JOINED ON 2026-12-15 [`PRICE-002`, markets] and it is the
           SAME shape as the `price_lists` entry above it rather than a new kind of excuse: the
           inline rename input on each list row is required, and its only label is
           `ss-visually-hidden` because the control sits under a visible "Market" column header that
           already names it. READ before accepting, which is what this message asks for: the field
           is `name` on `store-markets.update`, the row's own market is its visible context, and a
           second visible "Market *" beside every row would be noise rather than information. */
        $this->assertSame([
            'channels/imports.blade.php',
            'price_lists/index.blade.php',
            'store_markets/index.blade.php',
        ], $hiddenLabelled,
            'The set of required fields excused a visible marker by a visually-hidden label has '
            . 'changed. A NEW entry means somebody hid a label that used to be visible, or added a '
            . 'control whose only label is hidden -- read the field before accepting it. An entry '
            . 'that LEFT means a marker is now owed there: ' . implode(', ', $hiddenLabelled));
    }

    public function test_no_required_merchant_field_is_left_unmarked(): void
    {
        [, , $without] = $this->census();

        $this->assertSame([], $without,
            "These required fields carry no required marker, although the design system defines "
            . "one as `.ss-label__required` in store-syria-ds.css:\n  " . implode("\n  ", $without));
    }

    // =============================================================================================
    //  THE MARKER'S COLOUR — found by MEASURING, not by reading the file
    // =============================================================================================

    /**
     * `.ss-label__required` is painted `var(--ss-danger)`, a SEMANTIC token: #b3261e in a light
     * scope and #f3a9a4 in a dark one. The modal is a LIGHT surface inside a DARK scope -- the
     * exact collision P2.5-WAVE-17a repaired for the Cancel button, one element over.
     *
     * MEASURED on the running page the moment the 149 markers landed, before any of this was
     * suspected: 24 markers across four combinations, and all twelve DARK ones read 1.91:1 --
     * rgb(243,169,164) on the white modal. Shipping the markers without this rule would have put
     * an illegible asterisk on every required field in every dark modal, which is worse than the
     * unmarked state it replaced. The static ratchet above would have passed throughout.
     */
    public function test_the_semantic_danger_token_fails_on_the_white_modal_in_dark(): void
    {
        $this->assertSame(1.91, round($this->ratio(self::DANGER_DARK, self::MODAL_BG), 2));
        $this->assertLessThan(4.5, $this->ratio(self::DANGER_DARK, self::MODAL_BG));
    }

    /** 6.54:1 — the light-scope primitive, which is what the rule pins. */
    public function test_the_primitive_clears_aa_on_the_white_modal(): void
    {
        $this->assertSame(6.54, round($this->ratio(self::RED_700, self::MODAL_BG), 2));
        $this->assertGreaterThanOrEqual(4.5, $this->ratio(self::RED_700, self::MODAL_BG));
    }

    /**
     * AND WHY IT MUST BE CONFINED TO THE MODAL. On the two dark grounds the semantic token is
     * RIGHT (7.48:1 and 8.12:1) and the primitive would be unreadable. An unconfined rule trades
     * one failure for two.
     */
    public function test_an_unconfined_repair_would_destroy_the_dark_grounds(): void
    {
        foreach ([[self::CARD_BG, 7.48, 2.18], [self::PAGE_BG, 8.12, 2.37]] as [$ground, $semantic, $primitive]) {
            $this->assertSame($semantic, round($this->ratio(self::DANGER_DARK, $ground), 2));
            $this->assertGreaterThanOrEqual(4.5, $this->ratio(self::DANGER_DARK, $ground));

            $this->assertSame($primitive, round($this->ratio(self::RED_700, $ground), 2));
            $this->assertLessThan(4.5, $this->ratio(self::RED_700, $ground));
        }
    }

    public function test_the_design_system_sheet_carries_the_confined_marker_override(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/css/store-syria-ds.css');

        $this->assertMatchesRegularExpression(
            '/\[data-ss-theme="dark"\]\s+\.modal-content\s+\.ss-label__required[^{]*\{'
            . '[^}]*color:\s*var\(--ss-red-700\)/i',
            $css,
            'The modal-scoped required-marker override is missing, so every required asterisk in '
            . 'every dark modal reads at 1.91:1.');

        $this->assertStringNotContainsString('[data-ss-theme="dark"] .ss-label__required {', $css,
            'An UNCONFINED dark rule for the marker would break the two dark grounds -- see the '
            . 'test above for the arithmetic.');
    }

    // =============================================================================================

    private const MODAL_BG    = [255, 255, 255]; // --bs-modal-bg, style-dark.css:6238
    private const CARD_BG     = [41, 42, 51];
    private const PAGE_BG     = [34, 36, 44];
    private const RED_700     = [179, 38, 30];   // --ss-red-700 #b3261e, a LAYER-1 primitive
    private const DANGER_DARK = [243, 169, 164]; // what --ss-danger resolves to in a dark scope

    private function luminance(array $rgb): float
    {
        $c = array_map(static function ($v) {
            $s = $v / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    private function ratio(array $a, array $b): float
    {
        $l1 = $this->luminance($a);
        $l2 = $this->luminance($b);

        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }

    /**
     * @return array{0:int, 1:int, 2:list<string>} views parsed, marked count, unmarked descriptions
     */
    private function census(): array
    {
        $root = dirname(__DIR__, 3) . '/resources/views';
        $parsed = 0;
        $marked = 0;
        $hiddenLabelled = [];
        $without = [];

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $relative = str_replace($root . '/', '', $file->getPathname());

            if (str_starts_with($relative, 'front_end/')) {
                continue;   // Phase 03
            }

            /*
             * THE `J196` HOST OVERRIDES ARE EXCLUDED, AND NOT BECAUSE THEY ARE PAYMENT PAGES.
             *
             * `resources/views/vendor/<namespace>/payment/` holds eight VERBATIM forks of vendored
             * module documents, created to change one viewport attribute each. An override in this
             * repository is a verbatim copy whose equality with its module view is ASSERTED
             * (`PaymentDocumentModeTest::test_each_vendored_payment_override_is_its_module_view_
             * with_only_the_viewport_changed`), so that an upstream module update reddens the build
             * instead of silently serving the old markup. Adding a required marker inside one would
             * break that equality and turn a one-attribute fork into a divergent copy.
             *
             * They are also not merchant forms: each is a gateway hand-off a SHOPPER fills in, and
             * the equivalent first-party documents (`payment/`, `plans/`, `DPO/`) were converged by
             * this ratchet as first-party views. The markup here belongs to `packages/workdo/`,
             * which `CLAUDE.md` §2 forbids editing, so there is no version of this that reaches the
             * module's own fields.
             *
             * EXCLUDED BY DIRECTORY, LIKE `front_end/`, AND THE COUNT BELOW IS WHAT STOPS THE
             * EXCLUSION SWALLOWING ANYTHING ELSE: it is unchanged at 178, which is the measurement
             * that says these eight files were the whole of the difference.
             */
            if (str_starts_with($relative, 'vendor/')
                && str_contains($relative, '/payment/')) {
                continue;
            }

            $parsed++;
            $source = (string) file_get_contents($file->getPathname());

            // Comments go first so the detector cannot match its own prose.
            $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source);
            $source = preg_replace('/<!--.*?-->/s', '', $source);


            foreach ($this->blocks($source) as $block) {
                if (! $this->isRequired($block) || ! $this->hasLabel($block)) {
                    continue;
                }

                if (preg_match(self::MARKER_SHAPES, $block)) {
                    $marked++;
                    continue;
                }

                /*
                 * A VISUALLY-HIDDEN LABEL NEEDS NO VISIBLE MARKER, and this limb exists because
                 * demanding one would have put an `aria-hidden` asterisk inside a `.visually-hidden`
                 * label -- drawn for nobody and announced to nobody, which is worse than nothing
                 * because it reads as compliance. Measured on the case that produced it: the
                 * per-row product picker on `channels/imports.blade.php`, whose visible name is the
                 * table's own column heading and whose `<label class="visually-hidden" for=...>`
                 * exists so the control still HAS an accessible name. The constraint is conveyed by
                 * the `required` attribute that `isRequired()` has already found on the control, so
                 * nothing about the field goes unannounced.
                 *
                 * THE SITES ARE COLLECTED RATHER THAN SKIPPED, and asserted by name below, for the
                 * reason this file's history gives twice over: an exclusion with no count is an
                 * exclusion that grows. A block qualifies only if EVERY `<label` in it is
                 * visually-hidden -- one visible label beside a hidden one puts the block back in
                 * the ordinary population, where a marker is owed.
                 *
                 * AND IT RUNS AFTER THE MARKER CHECK, WHICH IS NOT COSMETIC. The first draft put it
                 * BEFORE, and the named set immediately reported `superadmin/platform_incidents/
                 * show.blade.php` -- a field whose label IS visually-hidden and whose marker sits
                 * OUTSIDE the label, visible, exactly as it should be. Placed first, the exclusion
                 * had silently taken a correctly-marked field out of `$marked`, which is the
                 * "exclusion that grows" failure in its own paragraph, one draft later. It was
                 * caught only because the set is asserted by NAME rather than by count: a count
                 * would have been re-pointed and the reclassification never seen.
                 */
                if ($this->everyLabelIsVisuallyHidden($block)) {
                    $hiddenLabelled[] = $relative;
                    continue;
                }

                $label = preg_match("/__\(\s*'([^']{1,60})'/", $block, $m) ? $m[1] : '(unnamed)';
                $without[] = $relative . ' -- ' . $label;
            }
        }

        sort($without);
        sort($hiddenLabelled);

        return [$parsed, $marked, $without, $hiddenLabelled];
    }

    /** @return list<string> the body of each form-group / column wrapper */
    private function blocks(string $source): array
    {
        $parts = preg_split(
            '/(<div[^>]*class="[^"]*(?:form-group|col-md-|col-lg-|col-sm-|col-xl-|col-12)[^"]*"[^>]*>)/',
            $source, -1, PREG_SPLIT_DELIM_CAPTURE);

        $out = [];
        for ($i = 2; $i < count($parts); $i += 2) {
            $out[] = $parts[$i];
        }

        return $out;
    }

    /**
     * TRANSLATED TEXT IS NOT MARKUP, and this detector could not tell the difference.
     *
     * The second limb matches a bare `required` followed by whitespace or `>`, which is how it
     * finds `<input required>`. It matched the WORD "required" in a sentence the SCREEN PRINTS just
     * as happily — so a merchant-facing instruction containing it turned its column into a
     * "required field with no marker" and failed this test. CLAUDE.md §3 records this family eight
     * times for COMMENTS, in three syntaxes; this is the same fault in a fourth, and the one a
     * comment-stripping census does not cover, because the string is not a comment — it is the
     * product's own copy.
     *
     * ONE OF THE TWO BLOCKS THIS STOPS MATCHING IS NOT NEW, which is what settles that this is a
     * detector fix rather than an accommodation for the sentence that exposed it.
     * `AppSetting/index.blade.php:732` prints
     * `__('Use the Is Checkout Required feature to prevent guest checkout, …')` — a NOTE, not a
     * control — and this detector has been counting it as a required field all along. It passed
     * only because that block carries a marker for a different reason, so the ratchet was green
     * for the wrong reason on that row and would have stayed that way. The other is
     * `setting/recaptcha_setting.blade.php`, whose GAP-060 WS5 instruction says "v2 makes the
     * challenge box a required field".
     *
     * MEASURED IN BOTH DIRECTIONS: 167 blocks detected before, 165 after, and the two that change
     * are exactly those two files. Nothing real is lost — a genuine `'required' => 'required'` or a
     * bare `required` attribute is never inside a `__()` call — and the premise above still holds
     * 165 against its floor of 100.
     *
     * The REDACTION IS LOCAL TO THIS PREDICATE, not applied to the census's source, so the marker
     * match and the `__('…')` label-name extraction in the failure message still see the real text.
     *
     * A REMAINING GAP, STATED RATHER THAN IMPLIED: this redacts `__()` only. Copy printed through
     * `@lang()` or `trans()`, or raw English text with no translation call at all, would still read
     * as markup to the second limb. Nothing in the merchant tree currently trips that — the count
     * ratchet below is 165 either way — but it is a narrower fix than "the detector no longer reads
     * prose", and the next person to hit it should widen this rather than reword their copy.
     */
    private function isRequired(string $block): bool
    {
        $withoutCopy = preg_replace(
            ['/__\(\s*\'(?:[^\'\\\\]|\\\\.)*\'/s', '/__\(\s*"(?:[^"\\\\]|\\\\.)*"/s'],
            ["__('…'", '__("…"'],
            $block
        );

        return (bool) preg_match(
            '/[\'"]required[\'"]\s*=>\s*[\'"]required[\'"]'
            . '|(?<![\w-])required(?:\s*=\s*["\']required["\'])?\s*(?=[\/>\s])/i',
            (string) $withoutCopy);
    }

    private function hasLabel(string $block): bool
    {
        return (bool) preg_match('/\{\{\s*Form::label|\{!!\s*Form::label|<label\b/', $block);
    }

    /**
     * Every `<label` in the block carries `visually-hidden`, so there is no visible label text for
     * a marker to sit beside. `Form::label` is deliberately NOT accepted here: it renders a visible
     * label unless a class is passed, and this limb must not be satisfied by a helper whose output
     * the block does not show.
     */
    private function everyLabelIsVisuallyHidden(string $block): bool
    {
        if (preg_match('/\{\{\s*Form::label|\{!!\s*Form::label/', $block)) {
            return false;
        }

        if (! preg_match_all('/<label\b[^>]*>/', $block, $tags)) {
            return false;
        }

        foreach ($tags[0] as $tag) {
            if (! str_contains($tag, 'visually-hidden')) {
                return false;
            }
        }

        return true;
    }
}
