<?php

namespace Tests\Unit\ApiContract;

use Illuminate\Support\Facades\Route;
use Tests\Support\ApiContract\RouteFileParser;
use Tests\TestCase;

/**
 * `RouteFileParser` reads `routes/api.php` as text, because the static CI job has no `vendor/`. Two
 * gates rest on it: "the shipped Flutter app is not broken" and "no admin route is without a login".
 * Both are only as good as the list it returns.
 *
 * On 2026-12-22 that list was wrong. Braces inside comments were counted, one sentence closed the
 * admin group early, and every admin route below it was read as a storefront route. The first gate
 * reported 31 living routes as gone; the second said nothing at all, which is the dangerous half: an
 * admin route without a login below that sentence would have passed. So the text reading is compared
 * here with the routes Laravel really registers.
 */
class RouteFileParserTest extends TestCase
{
    public function test_the_text_reading_equals_the_routes_laravel_registers(): void
    {
        $parsed = [];
        $file = RouteFileParser::parse((string) file_get_contents(base_path('routes/api.php')));

        $this->assertSame([], $file['unsupported'], 'the parser met a route form it cannot read');

        foreach ($file['routes'] as $route) {
            foreach ($route['methods'] as $method) {
                $parsed[$method.' '.trim($route['uri'], '/')] = true;
            }
        }

        $admin = array_filter(array_keys($parsed), fn (string $r) => str_contains($r, ' api/admin/'));
        $this->assertGreaterThan(150, count($admin), 'control: the admin group was read');

        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $uri = trim($route->uri(), '/');

            if (! str_starts_with($uri, 'api/admin/') && ! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                if (! isset($parsed[$method.' '.$uri])) {
                    $missing[] = $method.' '.$uri;
                }
            }
        }

        $registered = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $registered[$method.' '.trim($route->uri(), '/')] = true;
            }
        }

        $this->assertSame([], $missing, 'registered by Laravel, not seen by the parser');
        $this->assertSame(
            [],
            array_values(array_diff($admin, array_keys($registered))),
            'the parser reports an admin route Laravel does not register'
        );
    }

    /** @return array<string, array{string}> */
    public static function commentsWithBraces(): array
    {
        return [
            'line comment, closing' => ["    // the old closure ended with }\n"],
            'line comment, opening' => ["    // ->group(function () {\n"],
            'docblock' => ["    /**\n     * quotes `});` and it's half of a group\n     */\n"],
            'block without stars' => ["    /*\n    }\n    Route::get('ghost', fn () => 1);\n    */\n"],
            'end of a code line' => ["    Route::get('a', 'A'); // }\n"],
            'hash comment' => ["    # }\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('commentsWithBraces')]
    public function test_a_brace_in_a_comment_does_not_move_the_group(string $comment): void
    {
        $routes = RouteFileParser::parse(
            "<?php\nRoute::prefix('admin')->as('admin.')->group(function () {\n".$comment
            ."    Route::get('after', 'X');\n});\nRoute::get('outside', 'Y');\n"
        )['routes'];

        $uris = array_column($routes, 'uri');

        $this->assertContains('/api/admin/after', $uris);
        $this->assertContains('/api/outside', $uris);
        $this->assertNotContains('/api/admin/ghost', $uris);
        $this->assertNotContains('/api/ghost', $uris);

        // Line numbers are printed to a reader, so blanking a comment must not move them.
        $after = array_values(array_filter($routes, fn (array $r) => $r['uri'] === '/api/admin/after'))[0];
        $this->assertSame(3 + substr_count($comment, "\n"), $after['line']);
    }
}
