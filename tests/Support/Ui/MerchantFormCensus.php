<?php

namespace Tests\Support\Ui;

use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * THE MERCHANT PANEL'S FORMS, ENUMERATED FROM THE BOOTED ROUTE TABLE.
 * =================================================================================================
 *
 * `P02-D9`, `P02-I2`, `P02-I4` and `P02-I5` all end in the same sentence: *extend contextual help
 * and task-oriented guidance to **the remaining merchant forms***. "The remaining" cannot be
 * answered from a hand-written list — a list of what is missing is always short by the one nobody
 * thought of, which is CLAUDE.md §3's rule and the reason a concatenation census reported ONE
 * dynamic raw-SQL site where there were fifteen. So the set is COMPUTED, and the ratchet that
 * consumes it enumerates the forms that HAVE guidance and fails on anything outside that set.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE ROUTE TABLE AND NOT `resources/views`
 * -------------------------------------------------------------------------------------------------
 *
 * A walk over `resources/views` finds **229** Blade files holding an editable control, and most are
 * not merchant forms: the storefront's own 33 under `front_end/`, the operator's platform screens,
 * the shared `components/`, `auth/`, and partials that are `@include`d by something else. A form a
 * merchant never reaches is not in this requirement's scope, and padding the denominator with it
 * would make the coverage figure flattering and wrong in the same move.
 *
 * `RouteFacade::getRoutes()` is also the only honest source: CLAUDE.md records that a later
 * declaration **replaces** an earlier one for the same method+uri, silently dropping the earlier
 * middleware, so `routes/web.php` and the dispatcher's table disagree. This reads the table the
 * dispatcher uses, the same choice `DeliveredScreenReachabilityTest` makes and for the same reason.
 *
 * -------------------------------------------------------------------------------------------------
 *  A ROUTE IS A MERCHANT FORM SCREEN WHEN ALL OF THESE HOLD
 * -------------------------------------------------------------------------------------------------
 *
 *   1. it answers `GET` — the screen is what a merchant opens; its writer is a different route;
 *   2. it has a NAME — an unnamed route cannot be `route()`d, and every unnamed host web route
 *      here is a third-party callback;
 *   3. its action is in `App\Http\Controllers\` and not `...\Api\` — the api controllers' client
 *      is the Flutter app in another repository;
 *   4. its middleware includes BOTH `web` and `auth` — `auth` is what makes it the panel rather
 *      than the storefront, and it is read from `gatherMiddleware()` so a group's contents count;
 *   5. it is not OPERATOR-ONLY — a `PlatformOperatorOnly`/`XSS`-gated platform screen belongs to
 *      Phase 06's Super Admin scope, not to Merchant Experience. Measured by middleware and by the
 *      `super-admin`/`platform` uri prefixes, and the excluded set is returned rather than
 *      discarded so a reader can see what was taken out;
 *   6. **its action METHOD'S OWN SOURCE names a view**, read through `ReflectionMethod` and sliced
 *      to the method's line range. Reading the whole controller file would turn every json
 *      endpoint in a controller that also serves screens into a screen;
 *   7. that view, OR A VIEW IT `@include`s, holds at least one EDITABLE CONTROL.
 *
 * -------------------------------------------------------------------------------------------------
 *  "EDITABLE CONTROL" ENUMERATES THE SAFE SET, IN BOTH SPELLINGS THIS CODEBASE USES
 * -------------------------------------------------------------------------------------------------
 *
 * The admin is Blade + the vendored WorkDo Bootstrap theme, and it writes controls two ways: raw
 * HTML (`<input>`, `<select>`, `<textarea>`) and `LaravelCollective`-style `Form::` calls. Both are
 * matched. A hidden, submit, button, reset or image input is NOT a control a merchant fills in, so
 * it is excluded by type — and the exclusion is on the OPENING TAG, so a `type` written after other
 * attributes still excludes.
 *
 * The source is read with its comments removed (`{{-- --}}` first, then PHP and JS line comments)
 * through the shared `StripsSourceComments` rule, because CLAUDE.md records eight occasions on
 * which a census in this repository was satisfied — or broken — by prose ABOUT the thing it
 * measures, in three syntaxes.
 */
final class MerchantFormCensus
{
    /** Uri prefixes whose screens belong to the platform operator, not to a merchant. */
    private const OPERATOR_URI_PREFIXES = ['super-admin', 'platform', 'superadmin'];

    /** Middleware that makes a route operator-only. */
    private const OPERATOR_MIDDLEWARE = ['PlatformOperatorOnly', 'SuperAdminOnly'];

    /**
     * An editable control, in either spelling.
     *
     * The raw-HTML `<input>` arm uses a negative lookahead over the rest of the opening tag, so
     * `<input class="x" type="hidden">` is excluded as surely as `<input type="hidden" class="x">`.
     */
    public const CONTROL_PATTERNS = [
        'input' => '/<input\b(?:(?!>)(?!\stype\s*=\s*["\'](?:hidden|submit|button|reset|image)["\'])[\s\S])*>/i',
        'select' => '/<select\b/i',
        'textarea' => '/<textarea\b/i',
        'collective' => '/Form::(?:text|email|password|number|textarea|select|selectRange|selectMonth|date|time|datetime|datetimeLocal|file|color|url|tel|checkbox|radio|month|week|range|search)\s*\(/',
    ];

    /** @var callable(string):string a comment stripper, injected so the shared trait stays the rule */
    private $stripper;

    private string $root;

    /** @param callable(string):string $stripper takes a path relative to the repository root */
    public function __construct(string $root, callable $stripper)
    {
        $this->root = rtrim($root, '/');
        $this->stripper = $stripper;
    }

    /**
     * Every merchant form screen: route name => ['uri', 'action', 'views'].
     *
     * `views` is the view and its `@include`d children, relative to the repository root, and holds
     * only those that exist on disk.
     *
     * @return array<string, array{uri: string, action: string, views: list<string>}>
     */
    public function forms(): array
    {
        $forms = [];

        foreach ($this->panelScreens() as $name => $screen) {
            $views = $this->viewsOf($screen['action']);

            $withControls = [];

            foreach ($views as $view) {
                if ($this->controlsIn($view) > 0) {
                    $withControls[] = $view;
                }
            }

            if ($withControls === []) {
                continue;
            }

            $forms[$name] = $screen + ['views' => $withControls];
        }

        ksort($forms);

        return $forms;
    }

    /**
     * THE SUBJECT SET, AND ITS UNIT IS THE VIEW RATHER THAN THE ROUTE.
     *
     * Every first-party Blade view that holds at least one editable control and is reachable from
     * a panel route, mapped to the route names that reach it.
     *
     * WHY NOT THE ROUTE. `setting.form` reaches TWENTY-EIGHT settings forms, so "that screen has
     * guidance" would be satisfied by one tab out of twenty-eight. The requirement is per form,
     * so the coverage question has to be asked per form, and a view is what a form is.
     *
     * @return array<string, list<string>> view path => route names that reach it, both sorted
     */
    public function formViews(): array
    {
        $views = [];

        foreach ($this->panelScreens() as $name => $screen) {
            foreach ($this->viewsOf($screen['action']) as $view) {
                if ($this->controlsIn($view) > 0) {
                    $views[$view][] = $name;
                }
            }
        }

        foreach ($views as $view => $names) {
            $unique = array_values(array_unique($names));
            sort($unique);
            $views[$view] = $unique;
        }

        ksort($views);

        return $views;
    }

    /**
     * The panel's screens, before the control test.
     *
     * @return array<string, array{uri: string, action: string}>
     */
    public function panelScreens(): array
    {
        $screens = [];

        foreach (RouteFacade::getRoutes() as $route) {
            /*
             * GET **OR POST**, and the POST arm is not a loosening -- it is a correction that
             * found 28 forms. `setting.form` is `Route::post('/setting-form', ...)`: the Settings
             * screen is a tab shell that fetches each tab's form over ajax, and
             * `SettingController::settingForm()` maps the tab name to one of TWENTY-EIGHT views in
             * an array inside its own body. A GET-only census reports `setting.index` as one
             * screen with no form on it, which is true of that file and false of the product. A
             * route's VERB says how the markup is fetched; what makes it a form is that the
             * method names a view and the view holds controls.
             */
            if (! in_array('GET', $route->methods(), true) && ! in_array('POST', $route->methods(), true)) {
                continue;
            }

            $name = (string) $route->getName();
            $action = (string) $route->getActionName();

            if ($name === '' || ! str_contains($action, '@')) {
                continue;
            }

            if (! str_starts_with($action, 'App\\Http\\Controllers\\')
                || str_starts_with($action, 'App\\Http\\Controllers\\Api\\')) {
                continue;
            }

            $middleware = array_filter($route->gatherMiddleware(), 'is_string');

            if (! in_array('web', $middleware, true) || ! $this->requiresAuth($middleware)) {
                continue;
            }

            if ($this->isOperatorOnly($route->uri(), $middleware)) {
                continue;
            }

            $screens[$name] = ['uri' => $route->uri(), 'action' => $action];
        }

        ksort($screens);

        return $screens;
    }

    /** The operator screens this census deliberately leaves to Phase 06. */
    public function operatorScreens(): array
    {
        $excluded = [];

        foreach (RouteFacade::getRoutes() as $route) {
            $name = (string) $route->getName();

            if ($name === '' || ! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $middleware = array_filter($route->gatherMiddleware(), 'is_string');

            if ($this->isOperatorOnly($route->uri(), $middleware)) {
                $excluded[$name] = $route->uri();
            }
        }

        ksort($excluded);

        return $excluded;
    }

    /** How many editable controls a view holds, with its comments removed. */
    public function controlsIn(string $relativeView): int
    {
        $source = ($this->stripper)($relativeView);

        $found = 0;

        foreach (self::CONTROL_PATTERNS as $pattern) {
            $found += preg_match_all($pattern, $source);
        }

        return $found;
    }

    /**
     * The views an action names, plus the views those `@include`.
     *
     * ONE LEVEL OF `@include` IS NOT ENOUGH AND THE DEPTH IS THEREFORE FOLLOWED TO EXHAUSTION:
     * `order/view.blade.php` includes `order/partials/fulfilment-stage.blade.php`, and a partial
     * that includes a partial is ordinary in this theme. The walk is breadth-first with a seen-set,
     * so a cycle terminates.
     *
     * @return list<string>
     */
    public function viewsOf(string $action): array
    {
        $names = $this->viewNamesIn($this->methodSource($action), false);

        $seen = [];
        $queue = $names;

        while ($queue !== []) {
            $name = array_shift($queue);

            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;

            $file = $this->viewFile($name);

            if ($file === null) {
                continue;
            }

            foreach ($this->viewNamesIn(($this->stripper)($file), true) as $child) {
                if (! isset($seen[$child])) {
                    $queue[] = $child;
                }
            }
        }

        $files = [];

        foreach (array_keys($seen) as $name) {
            $file = $this->viewFile($name);

            if ($file !== null) {
                $files[] = $file;
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /** The method's own source, sliced to its line range. */
    public function methodSource(string $action): string
    {
        [$class, $method] = explode('@', $action, 2);

        if (! class_exists($class)) {
            return '';
        }

        try {
            $reflection = new \ReflectionMethod($class, $method);
        } catch (\Throwable) {
            return '';
        }

        $file = $reflection->getFileName();

        if ($file === false) {
            return '';
        }

        $lines = file($file);

        return implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));
    }

    /**
     * Dotted view names in a source.
     *
     * In a CONTROLLER: `view('x.y')` and `->render('x.y')` — the second is the yajra DataTable
     * spelling every WorkDo list screen uses, and leaving it out cost `DeliveredScreenReachability`
     * the order list and the product list.
     *
     * In a BLADE: `@include`, `@includeIf`, `@includeWhen`, `@includeFirst` and `@each`. A
     * `@extends` is NOT followed: the layout is chrome, and following it would hand every screen
     * the layout's own controls (the header's search box) and make the census answer "yes" for all
     * of them.
     *
     * @return list<string>
     */
    public function viewNamesIn(string $source, bool $isBlade): array
    {
        if ($isBlade) {
            $patterns = [
                '/@include(?:If|When|Unless|First)?\s*\(\s*\[?\s*[\'"]([a-z0-9_\-]+(?:\.[a-z0-9_\-]+)+)[\'"]/i',
                '/@each\s*\(\s*[\'"]([a-z0-9_\-]+(?:\.[a-z0-9_\-]+)+)[\'"]/i',
            ];

            $names = [];

            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $source, $matches) > 0) {
                    foreach ($matches[1] as $name) {
                        $names[] = $name;
                    }
                }
            }

            return array_values(array_unique($names));
        }

        /*
         * A CONTROLLER METHOD: EVERY QUOTED DOTTED LITERAL THAT RESOLVES TO A REAL FIRST-PARTY
         * VIEW FILE, and the inversion is what found twenty-eight forms a call-shape census had
         * missed.
         *
         * `SettingController::settingForm()` holds
         *
         *     $views = ['email_setting' => 'setting.email_setting', ... 28 entries ...];
         *     return view($views[$tabType], ...);
         *
         * so the view names are ARRAY VALUES and the thing passed to `view()` is a subscript. A
         * census keyed on `view('x.y')` and `->render('x.y')` reads that method as rendering
         * nothing, and the Settings screen -- seven of whose tabs already carry field help --
         * falls out of the subject set entirely. That is CLAUDE.md §3's rule arriving exactly as
         * described: a list of dangerous (here, interesting) SPELLINGS is always short by the one
         * nobody thought of, so the safe set is enumerated instead. "Resolves to a Blade file
         * under `resources/views/`" is a property of the STRING, not of the call around it, so a
         * twenty-ninth dispatch spelling needs no change here.
         *
         * GATED ON THE METHOD RENDERING A VIEW AT ALL, which is what keeps route names out: a
         * method that only redirects holds `route('product.index')`, and `product.index` resolves
         * to a real file. A method that never calls `view(`/`->render(` therefore contributes
         * nothing. Measured both ways by `test_premise_the_census_finds_the_settings_tabs` and
         * `test_premise_a_redirect_only_method_names_no_view`.
         */
        if (preg_match('/\bview\s*\(|->render\s*\(/', $source) !== 1) {
            return [];
        }

        $names = [];

        if (preg_match_all('/[\'"]([a-z0-9_\-]+(?:\.[a-z0-9_\-]+)+)[\'"]/i', $source, $matches) > 0) {
            foreach ($matches[1] as $name) {
                if ($this->viewFile($name) !== null) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** A dotted view name as a path relative to the repository root, or null when it is not ours. */
    public function viewFile(string $name): ?string
    {
        $relative = 'resources/views/' . str_replace('.', '/', $name) . '.blade.php';

        return is_file($this->root . '/' . $relative) ? $relative : null;
    }

    private function requiresAuth(array $middleware): bool
    {
        foreach ($middleware as $one) {
            if ($one === 'auth' || str_starts_with($one, 'auth:')
                || str_contains($one, 'Middleware\\Authenticate')) {
                return true;
            }
        }

        return false;
    }

    private function isOperatorOnly(string $uri, array $middleware): bool
    {
        foreach (self::OPERATOR_URI_PREFIXES as $prefix) {
            if ($uri === $prefix || str_starts_with($uri, $prefix . '/')) {
                return true;
            }
        }

        foreach ($middleware as $one) {
            foreach (self::OPERATOR_MIDDLEWARE as $gate) {
                if (str_contains($one, $gate)) {
                    return true;
                }
            }
        }

        return false;
    }
}
