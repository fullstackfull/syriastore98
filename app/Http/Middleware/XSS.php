<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use App\Models\User;
use App\Facades\ModuleFacade as Module;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;

class XSS
{
    use \RachidLaasri\LaravelInstaller\Helpers\MigrationsHelper;

    /**
     * Request keys this middleware must pass through untouched.
     *
     * Pinned rather than pattern-matched on `*password*`, so adding one is a deliberate act and
     * so a field merely NAMED like a password cannot opt itself out of sanitising.
     * Guarded by tests/Feature/Security/CredentialSanitisationTest.
     */
    /**
     * The substrings the sweep strips from every value it is allowed to touch.
     *
     * A CONSTANT RATHER THAN AN INLINE LITERAL, because the test that proves the exemption works
     * has to measure THIS list and not a copy of it. `CredentialSanitisationTest`'s premise --
     * "the chosen password really would have been mangled" -- re-declared these four strings, so
     * if the sweep ever changed, the premise would stay green while the cases it guards silently
     * started passing because there was nothing left to mangle. Found by independent review.
     */
    public const STRIPPED_SUBSTRINGS = ['&lt;', '&gt;', 'javascript', 'alert'];

    /**
     * KEYS WHOSE VALUE MUST REACH THE HANDLER BYTE-FOR-BYTE, AND WHICH ARE NOT CREDENTIALS.
     *
     * `J270` / `J440`, owner rulings 2026-12-03. A field belongs here only when BOTH halves hold:
     * the stored value is load-bearing, so silently deleting four substrings from it corrupts a
     * record; and nothing renders it unescaped, so exempting it removes no protection. The second
     * half has to be ASSERTED rather than believed, and each entry names the test that asserts it.
     *
     *   evidence  the cash-collection evidence reference. Settlement is decided on it
     *             ({@see \App\Services\CodSettlementRule::evidenceCarriesATraceableReference()}),
     *             and it is rendered by no view --
     *             `Tests\Unit\Security\CodEvidenceIsNeverRenderedRawTest`.
     *
     * DO NOT ADD A KEY HERE TO FIX A DISPLAY BUG. The sweep is destructive for every field, and the
     * staged retirement `J440` authorises is a field-at-a-time one with its render path proved; a
     * key added without that proof is the global removal the same ruling forbids.
     */
    public const PRESERVED_KEYS = ['evidence'];

    public const CREDENTIAL_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'new_password_confirmation',
        'old_password',
        'token',
        '_token',
    ];
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        if (Auth::check() && Auth::user() && Auth::user()->type == 'super admin') {
            $ranMigrations = DB::table('migrations')->pluck('migration');
            $modules = Module::allModules();
        
            $migrationFiles = collect(File::glob(database_path('migrations/*.php')))->map(fn ($path) => File::name($path));
        
            foreach ($modules as $module) {
                $packageMigration = ["packages/workdo/{$module->name}/src/Database/Migrations", "packages/workdo/{$module->name}/src/database/migrations"];
                foreach ($packageMigration as $dir) {
                    if (File::exists($dir)) {
                        $files = collect(File::glob("{$dir}/*.php"))->map(fn ($path) => File::name($path));
                        $migrationFiles = $migrationFiles->merge($files);
                    }
                }
            }

           
            $pendingMigrations = $migrationFiles->diff($ranMigrations);
        
            if (count($pendingMigrations) > 0) {
                return redirect()->route('LaravelUpdater::welcome');
            }
        }

        // `input()`, never `all()`: `all()` also holds the uploaded files, and merging those back below leaves each file
        // among the text fields as well. Laravel refuses such a request ("failed to upload") since 12.7x.
        $input = $request->input();

        /*
         * P0-PROFILE. A CREDENTIAL IS NEVER REWRITTEN.
         *
         * The sweep below deletes the substrings `javascript` and `alert` from EVERY string in
         * EVERY request, and `password` was not exempt. MEASURED: `my alert pass` reaches the
         * handler as `my  pass`. Two consequences, and the second is the worse one:
         *
         *   VERIFYING  `current_password` on DELETE /profile compares the MANGLED string against
         *              the stored hash, so a merchant whose password contains `alert` could not
         *              confirm it -- and two different passwords can mangle to the same value.
         *   SETTING    a registration or reset stores the mangled value, so the account's real
         *              password silently differs from what was typed. A credential the user has
         *              never seen.
         *
         * The sanitiser's purpose is to stop markup reaching a view. A password is never
         * rendered, so exempting it removes no protection -- it removes a corruption.
         *
         * `_token` is here as belt and braces rather than as a live control, and the stated
         * reason used to be wrong: CSRF is NOT verified after this runs. `VerifyCsrfToken` is in
         * the `web` group and `xss` is route middleware on the group at routes/web.php:411, so
         * the token has already been compared by the time `$request->merge($input)` happens
         * below. Exempting it is harmless and keeps the list "every credential-shaped key",
         * which is the rule a reader can apply; it is not what protects the CSRF check.
         */
        /*
         * `J270`, OWNER RULING 2026-12-03 -- *"Resolve destructive evidence-text processing through
         * the approved security architecture without weakening XSS protection."*
         * =========================================================================================
         *
         * THE DESTRUCTION, MEASURED AND ALREADY ON THE RECORD. The sweep below deletes `&lt;`,
         * `&gt;`, `javascript` and `alert` from every non-credential string in every request.
         * `docs/development/phase-4/PHASE-04-J410-COD-COLLECTOR-SUBJECT.md` records the consequence
         * for the collection door: a configured evidence kind containing one of those four
         * substrings could never be matched by any real event, and an evidence reference that
         * happens to contain one is stored with it removed -- i.e. the field this platform settles
         * money on is stored as something other than what the collector wrote. That document's own
         * conclusion was that the right fix if it ever bites is an exemption in this middleware
         * rather than a vocabulary chosen around it, and the ruling has now authorised exactly that.
         *
         * WHY THIS REMOVES NO PROTECTION, which is the half the ruling makes conditional. Substring
         * DELETION is not what stops markup reaching a view -- Blade's `{{ }}` escaping is, and that
         * is unaffected by this list. The sweep's only real customer is a value that reaches a
         * `{!! !!}` or an unescaped attribute, and `evidence` reaches neither: it is stored in a
         * table that exists in no environment yet and is rendered by no view, which
         * `Tests\Unit\Security\CodEvidenceIsNeverRenderedRawTest` asserts in both directions so
         * this premise cannot decay silently.
         *
         * SEPARATE FROM `CREDENTIAL_KEYS` ON PURPOSE. That list's rule is "every credential-shaped
         * key", which a reader can apply; `evidence` is not a credential, and adding it there would
         * break the rule that makes the list reviewable. Two lists, two reasons.
         *
         * AND THIS IS THE STAGED RETIREMENT `J440` AUTHORISES, NOT A GLOBAL REMOVAL. *"Do not
         * remove it globally in one unverified change."* One field, with its render path asserted.
         */
        $neverRewrite = array_merge(self::CREDENTIAL_KEYS, self::PRESERVED_KEYS);

        array_walk_recursive($input, function (&$value, $key) use ($neverRewrite) {
            if (in_array($key, $neverRewrite, true)) {
                return;
            }

            if (is_string($value)) {
                $value = htmlspecialchars_decode($value);
                //$value = preg_replace('/<\s*script\b[^>]*>(.*?)<\s*\/\s*script\s*>/is', '', $value);
                $value = str_replace(self::STRIPPED_SUBSTRINGS, '', $value);
            }
        });
        $request->merge($input);
        return $next($request);
    }
}
