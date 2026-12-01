<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use App\Models\OrderNote;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Policies\OrderNotePolicy;
use App\Policies\RolePolicy;
use App\Policies\StorePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;

/**
 * GAP-460 — FOUR OPERATOR BYPASSES THAT CAN NEVER FIRE.
 * =================================================================================================
 *
 * WHERE THIS CAME FROM, AND WHAT WAS REFUTED ON THE WAY. The finding under investigation was that
 * `StorePolicy::administerIdentity()` asks `isAbleTo('Edit User')` BEFORE it asks about operator
 * status, which is CLAUDE.md's most emphatic authorization rule turned inside out: `isAbleTo()`
 * alone REFUSES the platform operator, because `permissions_as_gates => false` and operator status
 * is a string comparison on `users.type`. The reported consequence was that the seeded platform
 * operator cannot administer a store.
 *
 * **THAT CONSEQUENCE IS REFUTED, BY EXECUTION.** `database/seeders/PermissionTableSeeder.php` calls
 * `Utility::addNewData()`, which grants the role named `super admin` the 29 names in its own
 * `$superadminNewPermission` array — `Edit User` among them — and the same call runs from
 * `AuthenticatedSessionController::store()` on every successful login. On a throwaway MariaDB
 * 10.11, `migrate` plus the real seeder chain, that operator answers `isAbleTo('Edit User')` TRUE
 * and `administerIdentity()` TRUE. The red test that started this was measuring
 * `SecurityTestCase::makePlatformAdmin()` — a `users` row with no role at all, a state a seeded
 * database never produces. `tests/Support/Security/bin/verify-operator-edit-user-grant-on-mysql.php`
 * is that run; it is a script and not a test because the suite runs under `RefreshDatabase` with
 * the seeders OFF, so "what does a seeded database answer" is not a question any test here can put.
 *
 * **WHAT THE BREADTH SEARCH THEN FOUND IS REAL, AND IT IS FOUR DOORS AWAY.** The shape is only
 * harmless where the permission happens to be granted. `tests/Support/Security/bin/census-operator
 * -permission-lockouts.php` enumerated the SAFE set over the whole operator surface — 70 handlers,
 * 0 suspect — and then over `app/Policies`, where limb ORDER actually lives. Four abilities ask for
 * a permission the operator is NEVER granted, with the operator limb BELOW it:
 *
 *     OrderNotePolicy::create   needs `Create Order Note`   isPlatformAdmin() below  -> DEAD
 *     OrderNotePolicy::delete   needs `Delete Order Note`   isPlatformAdmin() below  -> DEAD
 *     RolePolicy::update        needs `Edit Role`           isPlatformAdmin() below  -> DEAD
 *     RolePolicy::delete        needs `Delete Role`         isPlatformAdmin() below  -> DEAD
 *
 * Each of those `if ($this->isPlatformAdmin($actor)) { return true; }` statements is UNREACHABLE for
 * the principal it was written for. The author's intent is not in doubt — it is written in the code —
 * and `RolePolicy::create()`, **in the same file**, puts the two limbs the other way round and
 * admits the operator without the permission. That is drift inside one class, not a policy.
 *
 * **IT IS NOT FIXED HERE, AND THAT IS A DECISION AND NOT AN OMISSION.** Making those four limbs fire
 * requires either reordering them — which the owner's least-privilege decision of 2026-11-10 forbids
 * in terms: *"Do not reorder the policy merely to bypass a permission denial"* — or granting four
 * more names to the `super admin` role, which is a broadening, and the owner instruction of
 * 2026-11-11 is *"Do not broaden operator permissions."* Both roads are the owner's. The question is
 * put to them as `### J121` in `docs/development/OWNER-DECISION-PACKAGE.md`, and this file is what
 * makes that question falsifiable: it pins the four as DEAD and the two controls as LIVE, in both
 * directions, so whichever way the owner rules, the ruling lands as a red test rather than as prose.
 *
 * SO EVERY CASE BELOW ASSERTS THE PRESENT BEHAVIOUR. None of them is aspirational. If one goes red,
 * somebody has changed who the platform operator is, and that is exactly when a person should look.
 */
class OperatorPermissionLimbOrderTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * THE FOUR, DECLARED. `ability => the permission whose absence makes its operator limb dead`.
     *
     * Declared rather than computed, because the census below asserts set EQUALITY against a
     * recomputation from source — so a new one fails, and one that has been fixed fails too. A
     * classification about a door that has moved reads as cover, which is worse than none.
     */
    private const DEAD_OPERATOR_LIMBS = [
        'App\Policies\OrderNotePolicy::create' => 'Create Order Note',
        'App\Policies\OrderNotePolicy::delete' => 'Delete Order Note',
        'App\Policies\RolePolicy::update' => 'Edit Role',
        'App\Policies\RolePolicy::delete' => 'Delete Role',
    ];

    /**
     * The names `Utility::addNewData()` grants the role named `super admin`, parsed from its own
     * array.
     *
     * READ FROM SOURCE, NEVER RESTATED. CLAUDE.md records eleven docblocks carrying a duplicated
     * model-caching figure, every one stale and none asserted: a duplicated figure is only safe if
     * something checks it. So this reads the array the application actually loops over.
     *
     * @return list<string>
     */
    private function namesGrantedToTheOperatorRole(): array
    {
        $utility = $this->sourceWithoutComments('app/Models/Utility.php');

        $start = strpos($utility, '$superadminNewPermission = [');
        $this->assertNotFalse(
            $start,
            'PREMISE: `$superadminNewPermission` is no longer in Utility.php under that name. Every '
            . 'classification in this file is relative to what that array grants, so find where the '
            . 'operator grant moved to before touching anything below.'
        );

        $end = strpos($utility, '];', $start);
        $this->assertNotFalse($end, 'the $superadminNewPermission array literal does not terminate');

        preg_match_all('/[\'"]([^\'"]+)[\'"]/', substr($utility, $start, $end - $start), $m);

        $names = array_values(array_unique($m[1]));

        $this->assertGreaterThan(
            10,
            count($names),
            'PREMISE: parsing the operator grant found almost nothing, so every "not granted" '
            . 'reading below would be vacuously true. That is the shape CLAUDE.md records as a '
            . 'census passing because it measured an empty set.'
        );

        return $names;
    }

    /** A merchant store, an order and a tenant-scoped role, so no refusal below is "no subject". */
    private function subjects(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $orderId = \Illuminate\Support\Facades\DB::table('orders')->insertGetId([
            'product_order_id' => 'GAP409-' . uniqid(),
            'customer_id' => 0,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // withoutGlobalScopes: `Order` is not in config/tenancy.php's `scoped_models`, but reading
        // it through the raw table id and then the model keeps this independent of that.
        $order = Order::withoutGlobalScopes()->find($orderId);

        $role = Role::forceCreate([
            'name' => 'gap409-subject',
            'display_name' => 'gap409-subject',
            'guard_name' => 'web',
            'created_by' => $merchant->id,
            'store_id' => $store->id,
        ]);

        $this->assertNotNull($order, 'premise: the order subject exists');
        $this->assertNotNull($role, 'premise: the role subject exists');

        return [$merchant, $store, $order, $role];
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────
    //  THE BEHAVIOUR
    // ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The four operator limbs are dead for an operator holding exactly what production grants.
     */
    #[Test]
    public function test_four_operator_limbs_cannot_fire_for_a_production_grant_operator(): void
    {
        [, $store, $order, $role] = $this->subjects();
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());

        $this->assertTrue(
            $operator->isAbleTo('Edit User'),
            'PREMISE: this fixture represents a SEEDED operator. If `Edit User` is absent, the '
            . 'fixture is the roleless one and every refusal below is the wrong refusal.'
        );

        $granted = $this->namesGrantedToTheOperatorRole();

        $orderNotes = new OrderNotePolicy();
        $roles = new RolePolicy();

        $answers = [
            'App\Policies\OrderNotePolicy::create' => $orderNotes->create($operator, $order),
            'App\Policies\OrderNotePolicy::delete' => $orderNotes->delete(
                $operator,
                // forceFill, not the fillable constructor: a subject carrying a null store_id
                // could be refused by the policy's OWN `empty($note->store_id)` arm instead of by
                // the limb under test, which is CLAUDE.md's "asserted without its reason".
                (new OrderNote)->forceFill([
                    'order_id' => $order->id,
                    'store_id' => $store->id,
                    'note' => 'GAP-460 subject',
                ])
            ),
            'App\Policies\RolePolicy::update' => $roles->update($operator, $role),
            'App\Policies\RolePolicy::delete' => $roles->delete($operator, $role),
        ];

        foreach (self::DEAD_OPERATOR_LIMBS as $ability => $permission) {
            $this->assertNotContains(
                $permission,
                $granted,
                "{$ability} requires `{$permission}`, and this asserts the operator is NOT granted "
                . 'it. If that has changed, the limb is no longer dead and J121 has been answered — '
                . 'move this ability out of DEAD_OPERATOR_LIMBS and say so in the register row.'
            );

            $this->assertFalse(
                $operator->isAbleTo($permission),
                "the operator answers isAbleTo('{$permission}') true although the grant array does "
                . 'not carry it, so something else is granting it and this classification is stale'
            );

            $this->assertFalse(
                $answers[$ability],
                "{$ability} ADMITTED the platform operator. Its `isPlatformAdmin()` limb was dead "
                . 'code when GAP-460 measured it, so either the limbs have been reordered or the '
                . 'permission is now granted. Both are owner decisions (J121): the first is '
                . 'refused by the decision of 2026-11-10, the second broadens operator '
                . 'permissions against the instruction of 2026-11-11. Do not make this green by '
                . 'deleting the assertion.'
            );
        }
    }

    /**
     * THE CONTROLS, which are what make the four refusals above mean anything.
     *
     * Without them "the operator is refused" could be a property of the fixture, the subject rows,
     * `getCurrentStore()` answering null, or the policies being unreachable — four readings the four
     * assertions above cannot separate. These two use the SAME operator, the SAME role row and the
     * SAME `isPlatformAdmin()` helper, and answer the opposite way, so the only thing left is limb
     * order.
     */
    #[Test]
    public function test_the_same_shape_admits_the_operator_where_the_limb_is_first_or_the_name_is_granted(): void
    {
        [, , , $role] = $this->subjects();
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());

        $granted = $this->namesGrantedToTheOperatorRole();

        /* CONTROL 1 — the OTHER limb order, in the same class as two of the four. */
        $this->assertNotContains(
            'Create Role',
            $granted,
            'premise: the operator is not granted `Create Role` either, so control 1 separates limb '
            . 'ORDER and not the grant set'
        );
        $this->assertFalse($operator->isAbleTo('Create Role'));

        $this->assertTrue(
            (new RolePolicy)->create($operator),
            'CONTROL: `RolePolicy::create()` puts `isPlatformAdmin()` FIRST and must admit the '
            . 'operator without the permission. If this is false the operator is being refused for '
            . 'some other reason and the four readings in the sibling case prove less than they say.'
        );

        /* CONTROL 2 — the same order as the four, but on a name the operator IS granted. This is
           `StorePolicy::administerIdentity()`, the ability the whole investigation started from. */
        $this->assertContains(
            'Edit User',
            $granted,
            'premise: `Edit User` IS in the operator grant array — this is the measurement that '
            . 'refuted the original finding, and it is asserted here rather than recounted'
        );

        $this->assertTrue(
            (new StorePolicy)->administerIdentity($operator, null),
            'CONTROL: `StorePolicy::administerIdentity()` asks the permission FIRST, exactly like '
            . 'the four, and still admits the operator — because the name it asks for is granted. '
            . 'That is why its limb order is not a production lockout and the four are.'
        );

        /* And the roleless fixture, which is the state the red test was really measuring. */
        $roleless = $this->makePlatformAdmin(['email' => 'roleless-operator@example.test']);

        $this->assertFalse(
            (new StorePolicy)->administerIdentity($roleless, null),
            'CONTROL: the same ability refuses an operator with NO role. This is the fixture the '
            . 'original red test used, and keeping it asserted is what stops the refutation above '
            . 'from being read as "the shape is harmless".'
        );

        /*
         * `$role->exists` IS A PREMISE, NOT PART OF THE ASSERTION. The first form of this read
         * `assertFalse($role->exists && (new RolePolicy)->update(...))`, which passes VACUOUSLY if
         * the subject row does not exist -- the conjunction is false either way, and the policy's
         * answer stops mattering. That is the shape this whole file is about, in my own assertion.
         */
        $this->assertTrue($role->exists, 'PREMISE: the role subject exists, so the refusal is the gate');

        $this->assertFalse(
            (new RolePolicy)->update($roleless, $role),
            'a roleless operator is refused the permission-first abilities too'
        );
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────
    //  THE CENSUS, SO A FIFTH ONE CANNOT LAND SILENTLY
    // ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * EVERY permission-first operator limb in `app/Policies` whose permission is ungranted is
     * declared above — asserted in BOTH directions.
     *
     * WHAT IT READS, AND WHAT IT DOES NOT. It reads each method's OWN body, comment-stripped with
     * the tokenizer, and asks three questions: does it call `isAbleTo` with a name this census can
     * resolve; is that name absent from the operator grant array; and does the operator question
     * appear LATER in the same body. All four known sites have both limbs in one body, so that is
     * enough for them.
     *
     * IT WOULD NOT SEE a fifth site that asked the operator question through a helper of a helper,
     * or whose permission name arrived in a variable. That is stated rather than implied, and it is
     * why the behavioural cases above exist as well: `tests/Support/Security/bin/census-operator
     * -permission-lockouts.php` walks the deciding path transitively and prints the wider picture,
     * including the `@dynamic` sites this cannot resolve. A census and a drive, not one of them.
     */
    #[Test]
    public function test_no_undeclared_permission_first_operator_limb_exists_in_the_policies(): void
    {
        $granted = $this->namesGrantedToTheOperatorRole();

        $found = [];
        $policyFiles = glob(base_path('app/Policies/*.php'));

        $this->assertGreaterThan(
            5,
            count($policyFiles),
            'PREMISE: almost no policy files were found, so this census would pass vacuously'
        );

        foreach ($policyFiles as $path) {
            $class = 'App\\Policies\\' . basename($path, '.php');
            $source = $this->sourceWithoutComments('app/Policies/' . basename($path));

            preg_match_all('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $fm);

            foreach (array_unique($fm[1]) as $method) {
                $body = $this->methodBody($source, $method);

                if ($body === null) {
                    continue;
                }

                $permissionAt = null;
                $permission = null;

                if (preg_match('/isAbleTo\(\s*([^,)]*)/', $body, $pm, PREG_OFFSET_CAPTURE)) {
                    $permissionAt = $pm[0][1];
                    $permission = $this->resolvePermissionArgument(trim($pm[1][0]), $class);
                }

                if ($permission === null) {
                    continue;
                }

                $operatorAt = null;
                foreach (['isPlatformAdmin(', 'isOperator(', "'super admin'"] as $needle) {
                    $at = strpos($body, $needle);
                    if ($at !== false && ($operatorAt === null || $at < $operatorAt)) {
                        $operatorAt = $at;
                    }
                }

                if ($operatorAt === null || $operatorAt < $permissionAt) {
                    continue;   // no operator limb, or the limb is FIRST — which is the safe order
                }

                if (in_array($permission, $granted, true)) {
                    continue;   // permission-first, but the operator holds it: not a lockout
                }

                $found[$class . '::' . $method] = $permission;
            }
        }

        ksort($found);
        $declared = self::DEAD_OPERATOR_LIMBS;
        ksort($declared);

        $this->assertSame(
            $declared,
            $found,
            "The set of permission-first operator limbs whose permission is NEVER granted has "
            . "changed.\n\nDeclared:\n  " . implode("\n  ", array_keys($declared))
            . "\n\nMeasured:\n  " . implode("\n  ", array_keys($found))
            . "\n\nA NEW one is a fifth unreachable operator bypass — classify it in "
            . 'GAP-460 and in J121. One that has DISAPPEARED means the limbs were reordered or the '
            . 'permission was granted, which are the two options J121 puts to the owner: record '
            . 'which was chosen, then remove the entry. Do not edit this list to make the suite '
            . 'green without doing one of those.'
        );
    }

    /** Brace-matched method body, over comment-stripped source. */
    private function methodBody(string $source, string $method): ?string
    {
        if (! preg_match('/function\s+' . preg_quote($method, '/') . '\s*\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $open = strpos($source, '{', $m[0][1]);

        if ($open === false) {
            return null;
        }

        $depth = 0;

        for ($k = $open, $n = strlen($source); $k < $n; $k++) {
            if ($source[$k] === '{') {
                $depth++;
            } elseif ($source[$k] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $m[0][1], $k - $m[0][1] + 1);
                }
            }
        }

        return null;
    }

    /**
     * A literal or a class constant; null for anything this cannot resolve.
     *
     * THE CONSTANT ARM IS NOT OPTIONAL. The first form of the census script behind this test
     * matched only a quoted literal, and `StorePolicy::administerIdentity()` passes
     * `self::PERMISSION` — so the one ability the whole investigation is about produced an EMPTY
     * permission set and was reported as having no gate at all. The instrument was blind to its own
     * subject.
     */
    private function resolvePermissionArgument(string $argument, string $context): ?string
    {
        if (preg_match('/^[\'"]([^\'"]+)[\'"]$/', $argument, $m)) {
            return $m[1];
        }

        if (preg_match('/^(self|static)::([A-Z_][A-Z0-9_]*)$/', $argument, $m)) {
            $reflected = new \ReflectionClass($context);

            if ($reflected->hasConstant($m[2]) && is_string($reflected->getConstant($m[2]))) {
                return (string) $reflected->getConstant($m[2]);
            }
        }

        return null;
    }
}
