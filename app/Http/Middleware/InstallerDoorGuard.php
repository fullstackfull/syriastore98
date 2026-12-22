<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * P1-SEC-103. The doors of `rachidlaasri/laravel-installer`, which have no lock of their own.
 *
 * `/update/database` runs every pending migration and then the seeder, by GET, for anybody. The package closes it
 * once "the number of migration files equals the number of migrations that ran", but it counts only the files in
 * `database/migrations` while the table also lists those of the modules. The two are never equal here, so it was open
 * on every up-to-date installation. Measured on a real server, without signing in: it migrated, seeded, emptied the
 * cache and, where there was no operator, made one whose password is `1234`.
 *
 * `/install` rewrites `.env`. The package closes it when `storage/installed` exists. Git does not carry that file, so
 * a server that was moved or restored without it offered the installer to its visitors.
 *
 * Now the updater answers the signed-in operator only, whom {@see XSS} sends there, and starts from the button on its
 * own page and not from a link elsewhere. The installer answers only while there is no account from before the last
 * hour: its own steps go on after the first account is made.
 *
 * In the `web` group and not on the routes, because the routes are the package's.
 */
class InstallerDoorGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('LaravelUpdater::*')) {
            $user = $request->user('web');
            abort_unless($user instanceof User && strtolower(trim((string) $user->type)) === 'super admin', 404);

            if ($request->routeIs('LaravelUpdater::database')) {
                abort_unless(hash_equals($request->session()->token(), (string) $request->query('_token')), 419);
            }
        }

        if ($request->routeIs('LaravelInstaller::*')) {
            abort_if($this->holdsAccounts(), 404);
        }

        return $next($request);
    }

    private function holdsAccounts(): bool
    {
        try {
            return Schema::hasTable('users')
                && DB::table('users')->where(fn ($users) => $users->whereNull('created_at')->orWhere('created_at', '<', now()->subHour()))->exists();
        } catch (Throwable) {
            // No database to ask. Before the installation that is how it starts; in production it is a broken server.
            return app()->isProduction();
        }
    }
}
