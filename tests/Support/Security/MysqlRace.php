<?php

namespace Tests\Support\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Throwable;

/**
 * Several booted processes that go off at the same instant, on a throwaway database of a real MySQL or
 * MariaDB server. For the scripts in `bin/` that show what a row lock or a deadlock does.
 *
 * A script makes one of these before it boots the application, because the application takes its
 * database from the environment while it boots. The script itself is what runs in each of the other
 * processes, the "seats": `$isSeat` says which of the two parts it has to play.
 *
 * The server is {PREFIX}_MYSQL_SOCKET, or _HOST and _PORT, with _USERNAME and _PASSWORD, and otherwise
 * the SEC13_MYSQL_* of the other scripts. The database is created here and dropped at the end, and a
 * name ({PREFIX}_MYSQL_DATABASE) without `verify` in it is refused.
 */
final class MysqlRace
{
    public readonly bool $isSeat;

    /** @var array<string, string> what the application, here and in every seat, is started with */
    private array $environment = [];

    /** @var array<int, array{process: resource, in: resource, out: resource}> */
    private array $seats = [];

    private int $checks = 0;

    private int $failed = 0;

    public function __construct(private readonly string $prefix)
    {
        $this->isSeat = getenv('MYSQL_RACE_SEAT') !== false;

        if (! $this->isSeat) {
            $this->createDatabase();
        }
    }

    private function setting(string $name, string $default = ''): string
    {
        foreach (["{$this->prefix}_MYSQL_{$name}", "SEC13_MYSQL_{$name}"] as $variable) {
            if ((string) getenv($variable) !== '') {
                return (string) getenv($variable);
            }
        }

        return $default;
    }

    private function createDatabase(): void
    {
        $database = getenv("{$this->prefix}_MYSQL_DATABASE") ?: strtolower($this->prefix) . '_verify_' . bin2hex(random_bytes(4));

        if (! str_contains($database, 'verify')) {
            fwrite(STDERR, "  [FAIL] refusing the database name '{$database}': it must contain 'verify', because this script drops it.\n");
            exit(2);
        }

        $this->environment = [
            'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DATABASE_URL' => '',
            'DB_HOST' => $this->setting('HOST', '127.0.0.1'), 'DB_PORT' => $this->setting('PORT', '3306'),
            'DB_SOCKET' => $this->setting('SOCKET'), 'DB_DATABASE' => $database,
            'DB_USERNAME' => $this->setting('USERNAME', 'root'), 'DB_PASSWORD' => $this->setting('PASSWORD'),
            'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'LOG_CHANNEL' => 'null',
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
            'APP_DEBUG' => 'true', // so that a request that breaks down says why
        ];

        try {
            $address = $this->environment['DB_SOCKET'] !== ''
                ? 'unix_socket=' . $this->environment['DB_SOCKET']
                : "host={$this->environment['DB_HOST']};port={$this->environment['DB_PORT']}";
            $server = new PDO("mysql:{$address}", $this->environment['DB_USERNAME'], $this->environment['DB_PASSWORD'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            $this->check('a MySQL server is reachable, and a throwaway database can be created on it', false, $e->getMessage()
                . " -- MariaDB's root signs in over the unix socket only: pass {$this->prefix}_MYSQL_SOCKET.");
            $this->finish(3);
        }

        register_shutdown_function(function () use ($server, $database) {
            foreach ($this->seats as $seat) {
                fclose($seat['in']); // a seat leaves when there is nothing more to read
                fclose($seat['out']);
                proc_close($seat['process']);
            }

            $server->exec("DROP DATABASE IF EXISTS `{$database}`");
        });

        foreach ($this->environment as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    public function boot(): Application
    {
        $app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        if (! str_contains((string) DB::connection()->getDatabaseName(), 'verify')) {
            fwrite(STDERR, "  [FAIL] the application did not take the throwaway database (is its configuration cached?). Nothing was done.\n");
            exit(2);
        }

        if (! $this->isSeat) {
            /* A throw is a failure and a non-zero exit. The framework's own handler would print it and exit 0. */
            set_exception_handler(static function (Throwable $e) {
                printf("  [FAIL] the script stopped before it finished: %s\n         %s:%d\n", $e->getMessage(), $e->getFile(), $e->getLine());
                exit(4);
            });

            echo 'server    : ' . DB::selectOne('SELECT VERSION() AS v')->v . "\n";
            echo 'isolation : ' . DB::selectOne("SHOW VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")->Value . "\n";
            echo 'database  : ' . DB::connection()->getDatabaseName() . " (created here, dropped at the end)\n\n";
        }

        return $app;
    }

    /** Starts the other processes. */
    public function seat(int $count, array $environment = []): void
    {
        for ($i = 0; $i < $count; $i++) {
            // Its error output is inherited: STDERR as a third entry would rewind a log file that holds both outputs.
            $process = proc_open([PHP_BINARY, realpath($_SERVER['SCRIPT_FILENAME'])], [['pipe', 'r'], ['pipe', 'w']], $pipes, null, $environment + $this->environment + [
                'MYSQL_RACE_SEAT' => (string) $i,
                'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
                'HOME' => getenv('HOME') ?: '/tmp',
            ]);
            $this->seats[$i] = ['process' => $process, 'in' => $pipes[0], 'out' => $pipes[1]];
        }

        $ready = array_map(fn (array $seat): string => trim((string) fgets($seat['out'])), $this->seats);
        $this->check("{$count} processes are up, each with its own connection", $ready === array_fill(0, $count, 'ready'), json_encode($ready));
    }

    /**
     * In a seat: does what it is told, at the instant it is told, until the parent leaves. For a job with `locks` =>
     * false the words `for update` are taken out of every statement, and everybody who asks for a `Cache::lock()` gets it.
     *
     * After a read under a lock a seat goes on at once or waits 20 ms, by chance, with the locks and without them. A race
     * goes wrong when one request reads, another one finishes, and the first one then writes. On a machine that runs the
     * seats one after the other, the request with the least to do always finished first, and 120 rounds without the
     * locks came out right.
     */
    public function serve(callable $do): never
    {
        $job = [];
        $hasRead = false;
        DB::connection()->beforeExecuting(function (&$sql) use (&$job, &$hasRead): void {
            $hasRead && random_int(0, 1) && usleep(20000);
            $hasRead = stripos($sql, ' for update') !== false;
            $sql = ($job['locks'] ?? true) ? $sql : str_ireplace([' for update', 'insert into `cache_locks`'], ['', 'replace into `cache_locks`'], $sql);
        });
        DB::connection()->getPdo();
        fwrite(STDOUT, "ready\n");

        while (($line = fgets(STDIN)) !== false) {
            $job = json_decode($line, true);

            while (($left = $job['at'] - microtime(true)) > 0) {
                usleep($left > 0.02 ? 10000 : 0); // no real sleep at the end: it would send the seats off one after the other
            }

            ob_start();

            try {
                $answer = $do($job);
            } catch (Throwable $e) {
                $answer = '500 ' . get_class($e) . ': ' . $e->getMessage();
            }

            ob_end_clean();
            fwrite(STDOUT, json_encode(mb_substr((string) $answer, 0, 400)) . "\n");
        }

        exit(0);
    }

    /**
     * In a seat: a JSON request through the whole application. It is made from a Symfony request, as Laravel makes it
     * from the web server's: only then `$request->request` and `$request->json()` are the same input.
     *
     * @return string  the status, and what was answered
     */
    public static function post(string $uri, array $body, array $headers): string
    {
        Auth::forgetGuards();
        $response = app(HttpKernel::class)->handle(Request::createFromBase(SymfonyRequest::create($uri, 'POST', [], [], [], $headers + [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], json_encode($body))));

        return $response->getStatusCode() . ' ' . $response->getContent();
    }

    /**
     * In a seat: a form of the panel or of a shop, sent by somebody who is signed in, through the whole application but
     * the check of the form's own token, which says nothing about two requests at once.
     *
     * @return string  the status, and the sentence the page was given
     */
    public static function form(string $guard, Authenticatable $who, string $uri, array $fields, string $method = 'POST'): string
    {
        app()->bind(ValidateCsrfToken::class, fn () => new class
        {
            public function handle($request, $next)
            {
                return $next($request);
            }
        });
        app()->forgetScopedInstances(); // what is kept for one request
        Auth::forgetGuards();
        Auth::shouldUse('web');
        Auth::guard($guard)->setUser($who);

        $request = Request::create($uri, $method, $fields);
        $response = app(HttpKernel::class)->handle($request);
        $said = $request->hasSession() ? $request->session()->get('success') ?? $request->session()->get('error') : null;
        $request->hasSession() && $request->session()->flush();

        return $response->getStatusCode() . ' ' . (is_string($said) ? $said : trim(strip_tags((string) $response->getContent())));
    }

    /**
     * Sends the seats off together, up to 8 ms apart so that the order of arrival varies, or exactly
     * `after` seconds later where a job says so.
     *
     * @param  array<int, array<string, mixed>>  $jobs  one per seat that takes part
     * @return array<int, string>  what each of them answered
     */
    public function play(array $jobs): array
    {
        $at = microtime(true) + 0.02;

        foreach ($jobs as $i => $job) {
            fwrite($this->seats[$i]['in'], json_encode(['at' => $at + ($job['after'] ?? random_int(0, 8000) / 1000000)] + $job) . "\n");
        }

        foreach ($jobs as $i => $job) {
            $jobs[$i] = (string) json_decode((string) fgets($this->seats[$i]['out']));
        }

        return $jobs;
    }

    /**
     * Plays one race $rounds times. The tables have to be right after every round, and no answer may be a breakdown.
     *
     * Before that it is played with `locks` => false until a round goes wrong. If none does, the processes do not meet
     * each other, and the rounds with the locks prove nothing either.
     *
     * @param  callable(): array<int, array<string, mixed>>  $prepare  sets up a round: what each seat does, its name as `door`
     * @param  callable(array): string  $wrong  what is wrong in the tables after these jobs, '' for nothing
     */
    public function prove(string $claim, int $rounds, callable $prepare, callable $wrong, bool $control = true): void
    {
        for ($failure = '', $round = 0; $control && $failure === '' && $round < 10 * $rounds; $round++) {
            [$failure] = $this->round($prepare(), $wrong, false);
        }

        if ($control) {
            $this->check("CONTROL, without the safeguard: round {$round} goes wrong", $failure !== '',
                "{$round} rounds were right, so the processes did not meet. This run cannot show that {$claim}");
        }

        $failures = $broken = [];

        for ($round = 0; $round < $rounds; $round++) {
            [$failure, $down] = $this->round($prepare(), $wrong, true);
            $failures = array_merge($failures, $failure === '' ? [] : [$failure]);
            $broken = array_merge($broken, $down);
        }

        $this->check("{$claim} ({$rounds} rounds)", $failures === [], count($failures) . ' rounds went wrong, the first: ' . ($failures[0] ?? ''));
        $this->check('    and nothing broke down on the way', $broken === [], count($broken) . ' answers, the first: ' . ($broken[0] ?? ''));
    }

    /** @return array{0: string, 1: list<string>}  what is wrong in the tables after this round, and what broke down in it */
    private function round(array $jobs, callable $wrong, bool $locks): array
    {
        $said = [];

        foreach ($this->play(array_map(fn (array $job): array => ['locks' => $locks] + $job, $jobs)) as $i => $answer) {
            $said[$i] = $jobs[$i]['door'] . ' -> ' . preg_replace('/\s+/', ' ', $answer);
        }

        $broken = array_values(array_filter($said, fn (string $line): bool => self::brokeDown(explode(' -> ', $line, 2)[1])));
        $failure = $wrong($jobs);

        return [$failure === '' ? '' : "{$failure} after " . json_encode(array_map(fn (string $line): string => mb_substr($line, 0, 130), $said)), $broken];
    }

    /** An answer begins with its status. Did the request break down? */
    public static function brokeDown(string $answer): bool
    {
        return (int) $answer >= 500 || (int) $answer === 0;
    }

    public function check(string $what, bool $ok, string $detail = ''): void
    {
        $this->checks++;
        $this->failed += $ok ? 0 : 1;
        printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $what, $ok || $detail === '' ? '' : "\n         {$detail}");
    }

    public function finish(?int $exit = null): never
    {
        echo "\n{$this->checks} checks, {$this->failed} failed\n";

        exit($exit ?? ($this->failed === 0 ? 0 : 1));
    }
}
