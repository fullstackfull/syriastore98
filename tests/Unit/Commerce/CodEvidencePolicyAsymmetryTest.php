<?php

namespace Tests\Unit\Commerce;

use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J410` LIMB 2 — A PER-COLLECTOR EVIDENCE POLICY IS ONLY AS STRONG AS ITS WEAKEST SELECTABLE CELL
 * =================================================================================================
 *
 * OWNER RULING `J410` / `J270` (2026-12-03): *"Never trust a caller-selected collector type as
 * authority ... Prevent replay, duplicate collection, cross-tenant attribution and
 * **collector-type substitution**."*
 *
 * WHAT THIS FILE IS FOR. The AUTHORITY half of that sentence is closed by option D and asserted by
 * {@see CodCollectorAuthorityTest}: naming a type cannot grant that type's authority. The other
 * half is that the type also SELECTS WHICH EVIDENCE RULE APPLIES, and at the merchant door the type
 * is request input — so raising `cod.evidence_reference_digits.courier` to six while `merchant`
 * stays at one requires six digits of nobody, because the same collection can be recorded as
 * `merchant`. An independent review named this on 2026-12-03 (F4) and it was documented as open;
 * this is the enforcement.
 *
 * WHY A TEST AND NOT A REFUSAL. `config/cod.php` is a committed file, so the owner's edit arrives
 * through git and CI. Refusing a collection at runtime because a cell is lopsided would invent a
 * restriction on a money path to punish a configuration problem — and the collection it refused
 * would be a legitimate one. Failing the build names the pair and the remedy before the lopsided
 * policy is ever believed.
 *
 * THE SHIPPED CONFIGURATION IS MONOTONIC (all three floors at 1, all three kind lists empty), so
 * the positive case here would pass against a method that always returned null. **Both directions
 * are therefore asserted**, with the detector driven on a configuration the owner is explicitly
 * invited to create — `config/cod.php`'s own header suggests *"six-digit waybills for a courier,
 * say"* — which is the instruction that would have introduced the weakness.
 *
 * @see \App\Services\CodSettlementRule::evidencePolicyAsymmetry()
 * @see \App\Services\CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES
 */
final class CodEvidencePolicyAsymmetryTest extends TestCase
{
    /**
     * PREMISE: the self-selectable set really is more than one type, or this whole file is vacuous.
     *
     * If a future change narrowed the merchant door to one type, `evidencePolicyAsymmetry()` would
     * correctly return null for every configuration and every case below would pass for the wrong
     * reason. This asserts the premise instead of inheriting it.
     */
    #[Test]
    public function test_premise_a_caller_can_really_select_between_collector_types(): void
    {
        $this->assertGreaterThan(1, count(CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES),
            'the self-selectable collector set has fallen to one type or none. That would be a '
            . 'STRONGER position than this file defends — a caller who cannot choose a type cannot '
            . 'substitute one — but it makes every case here vacuous, so delete them with the '
            . 'narrowing rather than leaving them green and asleep.');

        $this->assertSame(CodCollectionService::COLLECTOR_TYPES,
            CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES,
            'the self-selectable set no longer matches the whole vocabulary. If a door was narrowed '
            . 'that is good news and this assertion should be re-pointed at the narrower set — but '
            . 'it must be MEASURED against what the doors really accept, because the constant is a '
            . 'claim about `CodCollectionController::store()` and nothing else checks it.');
    }

    /**
     * THE SHIPPED POLICY IS MONOTONIC. This is the case a reviewer reads first, and on its own it
     * proves nothing — see the class docblock and the two detector cases below.
     */
    #[Test]
    public function test_the_shipped_evidence_policy_has_no_selectable_weakness(): void
    {
        $this->assertNull(CodSettlementRule::evidencePolicyAsymmetry(),
            'the shipped cash-collection evidence policy can be escaped by relabelling a collection '
            . "at the merchant door, which is `J410` limb 2:\n  "
            . (string) CodSettlementRule::evidencePolicyAsymmetry()
            . "\n\nRAISE THE WEAKER CELL rather than deleting this assertion. A per-collector floor "
            . 'that one collector can opt out of by typing a different word is a policy a reader '
            . 'will believe and an attacker will not meet.');
    }

    /**
     * AND THE DETECTOR REALLY FIRES — on exactly the configuration `config/cod.php`'s header invites.
     */
    #[Test]
    public function test_a_raised_courier_floor_beside_a_low_merchant_floor_is_reported(): void
    {
        config(['cod.evidence_reference_digits.courier' => 6]);

        $finding = CodSettlementRule::evidencePolicyAsymmetry();

        $this->assertNotNull($finding, 'a courier floor of 6 beside a merchant floor of 1 was not '
            . 'reported. That is the exact configuration `config/cod.php` suggests, and it requires '
            . 'six digits of nobody: the same collection can be recorded as `merchant`.');

        $this->assertStringContainsString('evidence_reference_digits.merchant is 1', $finding,
            'the finding does not name the weak cell, so an owner cannot act on it. Measured: ' . $finding);

        $this->assertStringContainsString('.courier is 6', $finding,
            'the finding does not name the cell that was raised, so the pair is not legible. '
            . 'Measured: ' . $finding);
    }

    /**
     * AND RAISING BOTH CLEARS IT, which is what makes this a guard rather than a prohibition: the
     * owner may have any floor they like, as long as a caller cannot step around it.
     */
    #[Test]
    public function test_raising_both_cells_together_is_accepted(): void
    {
        config([
            'cod.evidence_reference_digits.merchant' => 6,
            'cod.evidence_reference_digits.courier' => 6,
            'cod.evidence_reference_digits.delivery_company' => 6,
        ]);

        $this->assertNull(CodSettlementRule::evidencePolicyAsymmetry(),
            'a uniform floor of 6 was reported as an asymmetry. The guard must permit any policy a '
            . 'caller cannot escape, or it becomes a reason not to tighten the floor at all.');
    }

    /**
     * THE KINDS HALF IS THE SAME WEAKNESS IN A DIFFERENT SHAPE. An EMPTY cell means no kind is
     * required, so a filled `courier` vocabulary beside an empty `merchant` one is escapable.
     */
    #[Test]
    public function test_a_filled_kinds_list_beside_an_empty_one_is_reported(): void
    {
        config(['cod.authoritative_evidence.courier' => ['signed delivery note']]);

        $finding = CodSettlementRule::evidencePolicyAsymmetry();

        $this->assertNotNull($finding, 'a filled courier vocabulary beside an empty merchant cell '
            . 'was not reported. An empty cell requires no kind at all, so the vocabulary is '
            . 'escapable by typing `merchant`.');

        $this->assertStringContainsString('authoritative_evidence.courier is filled', $finding,
            'the finding does not name the filled cell. Measured: ' . $finding);
    }

    /**
     * AND TWO NON-EMPTY VOCABULARIES ARE NOT COMPARED, which is deliberate: their contents are the
     * owner's words for two different collectors, and neither is "weaker" in any sense this code
     * could judge. A guard that complained here would be noise, and noise is how a real finding
     * gets switched off.
     */
    #[Test]
    public function test_two_different_non_empty_vocabularies_are_not_an_asymmetry(): void
    {
        config([
            'cod.authoritative_evidence.merchant' => ['cash receipt'],
            'cod.authoritative_evidence.courier' => ['signed delivery note', 'waybill'],
            'cod.authoritative_evidence.delivery_company' => ['settlement statement'],
        ]);

        $this->assertNull(CodSettlementRule::evidencePolicyAsymmetry(),
            'three filled vocabularies of different lengths were reported as an asymmetry. Every '
            . 'collector requiring SOME named kind is exactly what the owner\'s instrument is for; '
            . 'comparing their contents would be this code inventing a policy.');
    }

    /**
     * A ZERO FLOOR IS THE OWNER EXEMPTING A COLLECTOR, AND IT IS STILL AN ASYMMETRY IF OTHERS ARE
     * ABOVE IT — which is the direction a reader is most likely to get wrong, because `0` reads as
     * "off" rather than as "the weakest possible cell".
     */
    #[Test]
    public function test_a_zero_floor_beside_a_positive_one_is_reported(): void
    {
        config([
            'cod.evidence_reference_digits.merchant' => 0,
            'cod.evidence_reference_digits.courier' => 3,
        ]);

        $finding = CodSettlementRule::evidencePolicyAsymmetry();

        $this->assertNotNull($finding, 'a merchant floor of 0 beside a courier floor of 3 was not '
            . 'reported. `0` disables the floor for that collector, and a caller may select it, so '
            . 'the courier floor is decorative.');
    }

    /**
     * AND THE GUARD IS KEYED ON THE SELF-SELECTABLE SET, NOT ON "all three" — so the day a door
     * stops taking the type from its caller, the guard relaxes for the right reason rather than
     * having to be edited.
     */
    #[Test]
    public function test_the_guard_reads_the_self_selectable_set_rather_than_the_whole_vocabulary(): void
    {
        $source = file_get_contents(base_path('app/Services/CodSettlementRule.php'));

        $this->assertStringContainsString('SELF_SELECTABLE_COLLECTOR_TYPES', (string) $source,
            'the asymmetry guard no longer reads the self-selectable set. Keyed on '
            . 'COLLECTOR_TYPES instead, it would go on demanding monotonicity after a door was '
            . 'narrowed — which is a guard outliving its reason, and the pressure that gets guards '
            . 'deleted rather than re-pointed.');
    }
}
