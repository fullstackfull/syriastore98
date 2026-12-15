<?php

namespace Tests\Unit\Marketing;

use App\Models\Permission;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P05-09` — THE SEEDING PATH THE CAMPAIGN COMPOSER'S PERMISSION TRAVELS, AND THE DEFECT IT HIT.
 * =================================================================================================
 *
 * `Manage Campaigns` is the first name ever added to `Utility::addNewData()`'s
 * `$companyNewPermission` list that is also in `$arrPermissions` by deliberate choice rather than
 * by accident — and finding out which of those two lists a name has to be in was not a matter of
 * reading the code, because the branch that handles "granted here, not listed above" had never
 * executed in the life of the application.
 *
 * WHAT HAPPENED, MEASURED: adding the name to `$companyNewPermission` alone turned two passing
 * tests into `BadMethodCallException: Call to undefined method App\Models\Permission::findByName()`,
 * raised from `addNewData()` — which runs from `AuthenticatedSessionController::store()` and from
 * registration. `findByName($name, $guard)` is spatie's API. CLAUDE.md's very first architectural
 * fact is that this project is **Laratrust**, and the working spelling was already 220 lines above
 * in the same method. The guard `if (! in_array($op, $arrPermissions))` is why nobody ever saw it:
 * every name in both grant lists was also in the row-creating list, so the call was unreachable.
 *
 * THIS FILE PINS BOTH HALVES, because either alone passes for the wrong reason:
 *
 *   - that `Permission` really has no `findByName()` — otherwise the repair below is cargo cult and
 *     a reader would reasonably revert it;
 *   - that no call to it survives anywhere in `app/`, which is the assertion that fails if somebody
 *     reintroduces the spelling from a spatie example or a merge.
 *
 * AND THAT THE NAME IS IN THE LIST THAT GRANTS IT. A row nothing grants is indistinguishable on
 * screen from a name that does not exist — the lockout `GatedPermissionNamesAreSeededTest` guards
 * against platform-wide, asked here for this one name against the specific list whose loop calls
 * `givePermission()`.
 */
class CampaignPermissionSeedingTest extends TestCase
{
    use StripsSourceComments;

    private const PERMISSION = 'Manage Campaigns';

    /**
     * THE REPOSITORY ROOT WITHOUT BOOTING THE FRAMEWORK. This extends PHPUnit's own `TestCase`, as
     * `GatedPermissionNamesAreSeededTest` does and for the same reason -- a source census needs no
     * container -- and `base_path()` therefore raises
     * *"Call to undefined method Illuminate\Container\Container::basePath()"*, which is how the
     * first draft of this file failed.
     */
    private function root(string $path): string
    {
        return dirname(__DIR__, 3) . '/' . $path;
    }

    private function utilitySource(): string
    {
        return $this->sourceWithoutComments($this->root('app/Models/Utility.php'));
    }

    /**
     * THE LIST WHOSE LOOP CALLS `givePermission()` ON THE MERCHANT `admin` ROLE.
     *
     * Sliced out of the source rather than asserted against the whole file: `addNewData()` holds
     * three permission lists and only this one grants to that role, so a whole-file `contains`
     * would pass on a name that creates a row nobody holds.
     */
    private function companyGrantList(): string
    {
        $after = strstr($this->utilitySource(), '$companyNewPermission = [');

        $this->assertIsString($after, 'the merchant admin grant list could not be located in Utility.php');

        $list = strstr((string) $after, '];', true);

        $this->assertIsString($list, 'the merchant admin grant list is not terminated, so this premise is unmeasured');

        return (string) $list;
    }

    public function test_the_campaign_permission_is_granted_to_the_merchant_admin_role(): void
    {
        $this->assertStringContainsString(
            '"' . self::PERMISSION . '"',
            $this->companyGrantList(),
            self::PERMISSION . ' is not in the list granted to the merchant admin role, so no existing merchant can reach the campaign screens'
        );
    }

    public function test_the_campaign_permission_also_has_a_row_created_for_it(): void
    {
        $source = $this->utilitySource();
        $rowList = strstr($source, '$arrPermissions = [');

        $this->assertIsString($rowList);

        $rowList = strstr((string) $rowList, '];', true);

        $this->assertIsString($rowList);
        $this->assertStringContainsString(
            '"' . self::PERMISSION . '"',
            (string) $rowList,
            self::PERMISSION . ' has no Permission row created for it, so the grant loop would have to create one'
        );
    }

    /**
     * THE PREMISE OF THE REPAIR. If this ever starts failing, the repair is the thing to revisit.
     */
    public function test_premise_the_permission_model_has_no_find_by_name_method(): void
    {
        $this->assertFalse(
            method_exists(Permission::class, 'findByName'),
            'Permission::findByName() now exists, so the reason the repaired branch could not run has changed'
        );
    }

    public function test_no_call_to_the_spatie_spelling_survives_in_the_application(): void
    {
        $offenders = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            /*
             * COMMENTS ARE STRIPPED FIRST, and this file is itself the reason: the prose above
             * names `findByName` five times while explaining that no call to it may exist, which is
             * CLAUDE.md's census-reads-comments hazard arriving in the census that documents it.
             * The repaired branch's own comment in `Utility.php` names it too.
             */
            if (str_contains($this->sourceWithoutComments($file->getPathname()), 'findByName(')) {
                $offenders[] = str_replace($this->root(''), '', $file->getPathname());
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders,
            "findByName() is spatie's API and raises BadMethodCallException on this project's Laratrust Permission model; use where('name', 'LIKE', \$name)->first()");
    }
}
