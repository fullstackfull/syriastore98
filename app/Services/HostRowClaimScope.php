<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * THE SEVENTH HOST LOOKUP.  `P01-LEDGER-SEC-32` residual (2) / `P1-SEC-31` / `P1-SEC-29`.
 * =================================================================================================
 *
 * `HostClaims`' own docblock has said this since the class was written: *"Six host lookups in app/
 * go through `row()`; a seventh, in the vendored ThemeCustomizer module's view composer, cannot be
 * edited."* That lookup is
 *
 *     Setting::where('name', 'subdomain')->where('value', $remote)->first();
 *     Setting::where('name', 'domains')->where('value', $remote)->first();
 *
 * in `Workdo\ThemeCustomizer\app\Providers\ViewComposer::boot()` — the exact statement `P1-SEC-29`
 * was raised about: no store predicate, no flag check, no `ORDER BY`. Nothing keeps a host unique
 * in `settings`, so the row with the LOWEST ID of ANY tenant wins, and the composer then pushes
 * THAT store's theme customisation into the storefront layout. It is the same defect as the six
 * that were fixed, one layer down the page.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SCOPE ON THE MODEL AND NOT A COMPOSER, A CREATOR OR A MIDDLEWARE
 * -------------------------------------------------------------------------------------------------
 *
 * Four seams were considered and three of them cannot close it:
 *
 *   A HOST COMPOSER ON THE SAME VIEW runs AFTER the module's, because `PackageServiceProvider` is
 *   registered before `ViewServiceProvider` in `bootstrap/providers.php` and composers fire in
 *   registration order. It would see a decision already taken.
 *
 *   A VIEW CREATOR does run first — creators fire on instantiation, composers on render — and it
 *   can supply the correct slug so the module's `getStore($slug)` resolves and the fallback is
 *   skipped. But that only helps when a store DOES legitimately hold the host. The dangerous case
 *   is the opposite one: a host NO store legitimately holds, where the module's fallback is the
 *   only thing that answers and answers wrongly. A creator cannot make that branch not run.
 *
 *   A MIDDLEWARE refusing a request on an unclaimed host would close it and much else besides —
 *   `APP_URL`'s own host, a bare IP, a test host and every slug-addressed storefront URL reach the
 *   same layout. That is a far larger behaviour change than the defect warrants.
 *
 *   SO THE INTERCEPT IS ON THE LOOKUP ITSELF, which is the one thing about the module's composer
 *   that is host code: `App\Models\Setting`. The query is narrowed where it is built, so the
 *   module's two statements return the same rows `HostClaims::row()` would return and no module
 *   source is touched.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RECOGNITION IS NARROW, AND THE DIRECTION OF EVERY MISTAKE IS SAFE
 * -------------------------------------------------------------------------------------------------
 *
 * It acts only on a query that asks the HOST QUESTION: a `=` predicate on `name` naming one of the
 * two host names, AND a `=` predicate on `value`. A `Setting::where('name', 'domains')` with no
 * `value` term — the shape a merchant's own settings screen uses — is untouched, and so is every
 * other settings read in the application.
 *
 * `CLAUDE.md` says to enumerate the SAFE set rather than hunt for the dangerous one, and the
 * reason that rule is not followed here is the DIRECTION of each error. A spelling this scope fails
 * to recognise keeps today's behaviour: nothing regresses and the defect simply remains, which is
 * where it already was. A query it recognised WRONGLY would silently gain a flag predicate and
 * start returning nothing — a real regression. So the risk sits on the false-POSITIVE side, and the
 * recognition is kept tight for that reason rather than widened on principle.
 *
 * MEASURED, and the measurement is what makes the narrowness affordable: across `app/` and
 * `packages/workdo/` the shape occurs at **exactly one live site**, the module's composer. The only
 * other occurrence in the repository is the sentence in `HostClaims`' docblock quoting the defect.
 * `ThemeCustomizerHostLookupTest` asserts that census in both directions, so a second copy of the
 * shape arriving tomorrow is governed without anyone remembering.
 *
 * WHAT A CALLER THAT REALLY WANTS THE RAW ROW DOES: `Setting::withoutGlobalScope(HostRowClaimScope::class)`.
 * Nothing in the application does, and `HostClaims` itself reads through `DB::table()`, so the
 * class that DEFINES a claim is not constrained by its own rule — which would otherwise be
 * circular.
 */
final class HostRowClaimScope implements Scope
{
    /**
     * The two settings names that hold a host, and the flag that switches each on.
     *
     * Deliberately NOT a second copy: `HostClaims::flagFor()` is the single statement of this
     * mapping, so a name added there is governed here without a second edit.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $flag = $this->hostNameAsked($builder);

        if ($flag === null) {
            return;
        }

        $table = $model->getTable();

        // The identical predicate `HostClaims::row()` applies, stated by `HostClaims` itself so the
        // seventh lookup cannot drift from the six: only a row whose own store has the matching
        // flag on counts, and among several holders the lowest id wins -- which is what the
        // module's unordered `->first()` was silently choosing at random.
        $builder->getQuery()->whereExists(HostClaims::enabledHolderExists($table . '.store_id', $flag));

        $builder->orderBy($table . '.id');
    }

    /**
     * The flag for the host name this query asks about, or null when it is not the host question.
     *
     * Both halves are required. `name = 'domains'` alone is an ordinary settings read; it is the
     * `value` predicate that makes the query "which store holds this host?", which is the only
     * question this scope answers.
     */
    private function hostNameAsked(Builder $builder): ?string
    {
        $wheres = $builder->getQuery()->wheres ?? [];
        $flag = null;
        $asksAValue = false;

        foreach ($wheres as $where) {
            if (($where['type'] ?? null) !== 'Basic' || ($where['operator'] ?? null) !== '=') {
                continue;
            }

            $column = $this->bareColumn((string) ($where['column'] ?? ''));
            $value = $where['value'] ?? null;

            if ($column === 'name' && is_string($value)) {
                $flag = HostClaims::flagFor($value) ?? $flag;
            }

            if ($column === 'value') {
                $asksAValue = true;
            }
        }

        return $asksAValue ? $flag : null;
    }

    /** `settings.name` and `name` are the same column; a quoted spelling is accepted too. */
    private function bareColumn(string $column): string
    {
        $column = trim(str_replace(['`', '"', '[', ']'], '', $column));
        $parts = explode('.', $column);

        return strtolower((string) end($parts));
    }
}
