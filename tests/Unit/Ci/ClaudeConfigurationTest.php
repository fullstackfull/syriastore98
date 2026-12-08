<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The committed Claude Code project configuration under `.claude/`, held to the same standard as
 * anything else here: it is EXECUTED, not merely inspected.
 *
 * WHY THAT MATTERS FOR THIS PARTICULAR ARTEFACT. A PreToolUse hook blocks a tool call only by
 * exiting with code **2**. Every other non-zero exit — including the 255 of a PHP fatal error —
 * lets the call proceed. So a hook with a syntax error, a bad regex, or a renamed field does not
 * announce itself: it silently stops protecting anything and nothing looks different. The tests
 * below pipe real payloads through the real script and assert on the real exit code, because that
 * is the only way this class of failure is visible.
 *
 * These tests are also the thing that keeps the hook's WorkDo allowlist honest against
 * `.github/scripts/guard-no-workdo-changes.sh`. A local guard that is MORE permissive than CI
 * hands back exactly the false confidence it was added to remove.
 */
class ClaudeConfigurationTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function hookPath(): string
    {
        return $this->root() . '/.claude/hooks/guard-protected-paths.php';
    }

    /**
     * Run the hook exactly as Claude Code would: the payload on stdin, nothing else.
     *
     * @return array{exit:int, stdout:string, stderr:string}
     */
    private function runHook(array $payload): array
    {
        $process = proc_open(
            ['php', $this->hookPath()],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root()
        );

        $this->assertIsResource($process, 'Could not execute the hook.');

        fwrite($pipes[0], json_encode($payload));
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function assertBlocked(array $payload, string $because): array
    {
        $result = $this->runHook($payload);

        $this->assertSame(2, $result['exit'],
            $because . ' — the hook exited ' . $result['exit'] . '. ONLY exit code 2 blocks a tool '
            . 'call; every other code lets it proceed, so this is a guard that is not guarding. '
            . 'stderr: ' . trim($result['stderr']));

        $this->assertNotSame('', trim($result['stderr']),
            'A refusal must explain itself on stderr — that is the text the model is shown.');

        $decoded = json_decode(trim($result['stdout']), true);
        $this->assertIsArray($decoded, 'The refusal did not print a JSON decision on stdout.');
        $this->assertSame('deny',
            $decoded['hookSpecificOutput']['permissionDecision'] ?? null,
            'The stdout decision is not the documented `permissionDecision: deny`.');

        return $result;
    }

    private function assertAllowed(array $payload, string $because): void
    {
        $result = $this->runHook($payload);

        $this->assertSame(0, $result['exit'],
            $because . ' — the hook exited ' . $result['exit'] . ' instead of 0. A guard that '
            . 'refuses legitimate work is a guard that gets switched off. stderr: '
            . trim($result['stderr']));
    }

    // ===================================================================================
    // THE CONFIGURATION IS PRESENT AND WELL-FORMED
    // ===================================================================================

    public function test_every_configuration_file_is_committed_and_present(): void
    {
        foreach ([
            '.claude/settings.json',
            '.claude/hooks/guard-protected-paths.php',
            '.claude/agents/tenant-authz-reviewer.md',
            '.claude/commands/tenant-check.md',
            '.claude/skills/store-syria-laravel-tenancy/SKILL.md',
            '.claude/skills/PROVENANCE.md',
            // THE VENDORED SUPERPOWERS SUBSET, three skills and four companion files. Listed
            // individually rather than globbed so that losing ONE of them is a failure: a
            // companion file is referenced from its SKILL.md, and a SKILL.md whose companion has
            // gone reads as complete while pointing at nothing.
            '.claude/skills/test-driven-development/SKILL.md',
            '.claude/skills/test-driven-development/writing-good-tests.md',
            '.claude/skills/systematic-debugging/SKILL.md',
            '.claude/skills/systematic-debugging/root-cause-tracing.md',
            '.claude/skills/systematic-debugging/defense-in-depth.md',
            '.claude/skills/systematic-debugging/condition-based-waiting.md',
            '.claude/skills/verification-before-completion/SKILL.md',
            '.claude/README.md',
            'CLAUDE.md',
            'docs/tooling/SKILLS-MANIFEST.md',
            'docs/tooling/SKILL-USAGE-POLICY.md',
        ] as $relative) {
            $this->assertFileExists($this->root() . '/' . $relative);
        }
    }

    public function test_the_settings_file_wires_the_hook_as_documented(): void
    {
        $settings = json_decode(
            (string) file_get_contents($this->root() . '/.claude/settings.json'),
            true
        );

        $this->assertIsArray($settings, '.claude/settings.json is not valid JSON.');

        $matchers = $settings['hooks']['PreToolUse'] ?? null;
        $this->assertIsArray($matchers, 'No hooks.PreToolUse entry — the hook is not wired at all.');

        $tools = explode('|', $matchers[0]['matcher'] ?? '');

        // The matcher is a pipe-separated list of exact tool names. Every tool that can reach a
        // protected path must be in it, or the hook simply never runs for that tool.
        foreach (['Edit', 'Write', 'NotebookEdit', 'Read', 'Bash'] as $tool) {
            $this->assertContains($tool, $tools,
                "The PreToolUse matcher does not include {$tool}, so the hook never runs for it.");
        }

        $hook = $matchers[0]['hooks'][0] ?? [];
        $this->assertSame('command', $hook['type'] ?? null);
        $this->assertStringContainsString('guard-protected-paths.php',
            $hook['command'] . ' ' . implode(' ', $hook['args'] ?? []),
            'The wired command does not point at the guard script.');
        $this->assertStringContainsString('${CLAUDE_PROJECT_DIR}',
            implode(' ', $hook['args'] ?? []),
            'The script path is not expressed with ${CLAUDE_PROJECT_DIR}, so it breaks when the '
            . 'session is started from a different directory.');
    }

    public function test_the_hook_script_is_executable(): void
    {
        // A non-executable hook fails rather than blocks — and a failing PreToolUse hook does not
        // block the call.
        $this->assertTrue(is_executable($this->hookPath()),
            'The hook script is not executable.');
    }

    public function test_personal_configuration_is_not_committed(): void
    {
        $gitignore = (string) file_get_contents($this->root() . '/.gitignore');

        $this->assertStringContainsString('.claude/settings.local.json', $gitignore,
            'Personal settings are not gitignored, so someone\'s local overrides will be '
            . 'committed over the shared project configuration.');

        $this->assertFileDoesNotExist($this->root() . '/.claude/settings.local.json',
            'A personal settings file is present in the repository.');
    }

    // ===================================================================================
    // RULE 1 — packages/workdo/, WITH the LynomiaChat exception
    // ===================================================================================

    #[DataProvider('vendoredModuleWrites')]
    public function test_a_write_to_a_vendored_module_is_refused(string $tool, array $input): void
    {
        $result = $this->assertBlocked(
            ['hook_event_name' => 'PreToolUse', 'tool_name' => $tool, 'tool_input' => $input],
            "A {$tool} into a vendored WorkDo module was not refused"
        );

        $this->assertStringContainsString('packages/workdo/', $result['stderr']);
        $this->assertStringContainsString('LynomiaChat', $result['stderr'],
            'The refusal does not mention the exemption, so a developer working on the '
            . 'first-party module cannot tell why they were blocked.');
    }

    public static function vendoredModuleWrites(): array
    {
        $root = dirname(__DIR__, 3);

        return [
            'Edit, absolute path' => ['Edit', ['file_path' => $root . '/packages/workdo/LandingPage/src/X.php']],
            'Edit, relative path' => ['Edit', ['file_path' => 'packages/workdo/LandingPage/src/X.php']],
            'Edit, ./ prefixed' => ['Edit', ['file_path' => './packages/workdo/LandingPage/src/X.php']],
            'Write' => ['Write', ['file_path' => 'packages/workdo/Blog/src/New.php', 'content' => 'x']],
            'NotebookEdit' => ['NotebookEdit', ['notebook_path' => 'packages/workdo/Blog/a.ipynb']],
            'MultiEdit, nested path' => ['MultiEdit', ['edits' => [['file_path' => 'packages/workdo/Blog/src/A.php']]]],
            'a different vendored module' => ['Edit', ['file_path' => 'packages/workdo/ProductAffiliate/src/Y.php']],
        ];
    }

    #[DataProvider('firstPartyModuleWrites')]
    public function test_a_write_to_the_first_party_module_is_allowed(string $path): void
    {
        $this->assertAllowed(
            ['tool_name' => 'Edit', 'tool_input' => ['file_path' => $path]],
            'LynomiaChat is first-party and must stay editable'
        );
    }

    public static function firstPartyModuleWrites(): array
    {
        return [
            'relative' => ['packages/workdo/LynomiaChat/src/Providers/X.php'],
            'absolute' => [dirname(__DIR__, 3) . '/packages/workdo/LynomiaChat/src/X.php'],
            'nested deeply' => ['packages/workdo/LynomiaChat/src/a/b/c/D.php'],
        ];
    }

    public function test_the_exemption_is_an_exact_name_and_not_a_prefix(): void
    {
        // A vendored module whose name merely STARTS with the exempt one must still be refused,
        // or a future `LynomiaChatPro` from upstream would be editable by accident.
        $this->assertBlocked(
            ['tool_name' => 'Edit', 'tool_input' => ['file_path' => 'packages/workdo/LynomiaChatPro/src/X.php']],
            'The allowlist matched a prefix rather than an exact directory name'
        );
    }

    public function test_the_hook_allowlist_agrees_with_the_ci_guard(): void
    {
        // CI is the authority. A local guard that is MORE permissive than CI gives back exactly
        // the false confidence it exists to remove.
        $hook = (string) file_get_contents($this->hookPath());
        $ci = (string) file_get_contents($this->root() . '/.github/scripts/guard-no-workdo-changes.sh');

        preg_match('/const FIRST_PARTY_MODULES = \[(.*?)\];/s', $hook, $hookMatch);
        preg_match('/FIRST_PARTY_MODULES=\((.*?)\)/s', $ci, $ciMatch);

        $this->assertNotEmpty($hookMatch, 'Could not find the hook allowlist.');
        $this->assertNotEmpty($ciMatch, 'Could not find the CI allowlist.');

        preg_match_all("/'([A-Za-z0-9_]+)'/", $hookMatch[1], $hookNames);
        preg_match_all('/([A-Za-z0-9_]+)/', trim($ciMatch[1]), $ciNames);

        $fromHook = $hookNames[1];
        $fromCi = $ciNames[1];
        sort($fromHook);
        sort($fromCi);

        $this->assertSame($fromCi, $fromHook,
            'The hook and the CI guard disagree about which WorkDo modules are first-party. '
            . 'CI: [' . implode(', ', $fromCi) . '] hook: [' . implode(', ', $fromHook) . ']');
    }

    public function test_reading_a_vendored_module_is_still_allowed(): void
    {
        // Understanding the modules is most of the work on this platform. Only WRITES are refused.
        $this->assertAllowed(
            ['tool_name' => 'Read', 'tool_input' => ['file_path' => 'packages/workdo/LandingPage/src/X.php']],
            'Reading a vendored module must stay possible'
        );
    }

    // ===================================================================================
    // RULE 2 — secret-bearing files, for every tool including subagents
    // ===================================================================================

    #[DataProvider('secretPaths')]
    public function test_a_secret_file_is_refused_for_reads_and_writes(string $path): void
    {
        foreach (['Read', 'Edit', 'Write'] as $tool) {
            $this->assertBlocked(
                ['tool_name' => $tool, 'tool_input' => ['file_path' => $path]],
                "{$tool} of {$path} was not refused"
            );
        }
    }

    public static function secretPaths(): array
    {
        return [
            '.env' => ['.env'],
            '.env.testing' => ['.env.testing'],
            '.env.production' => ['.env.production'],
            'the api log' => ['storage/logs/api-2026-10-18.log'],
            'a private key' => ['storage/app/private.pem'],
            'composer credentials' => ['auth.json'],
            'an ssh key' => ['.ssh/id_rsa'],
        ];
    }

    #[DataProvider('safeConfigPaths')]
    public function test_the_documented_safe_files_stay_readable(string $path): void
    {
        // CLAUDE.md tells people to read .env.example for key NAMES. A guard that contradicted the
        // project's own instructions would be the wrong guard.
        $this->assertAllowed(
            ['tool_name' => 'Read', 'tool_input' => ['file_path' => $path]],
            $path . ' must stay readable'
        );
    }

    public static function safeConfigPaths(): array
    {
        return [
            '.env.example' => ['.env.example'],
            'config/auth.php' => ['config/auth.php'],
            'the laravel log' => ['storage/logs/laravel.log'],
            'an ordinary source file' => ['app/Models/Customer.php'],
        ];
    }

    // ===================================================================================
    // Bash — the half permission rules cannot see
    // ===================================================================================

    #[DataProvider('refusedCommands')]
    public function test_a_shell_command_reaching_a_protected_path_is_refused(string $command): void
    {
        $this->assertBlocked(
            ['tool_name' => 'Bash', 'tool_input' => ['command' => $command]],
            "The shell command was not refused: {$command}"
        );
    }

    public static function refusedCommands(): array
    {
        return [
            'cat the env file' => ['cat .env'],
            'grep the env file' => ['grep APP_KEY .env'],
            'read the api log' => ['tail -100 storage/logs/api-2026-10-18.log'],
            'sed into a vendored module' => ["sed -i 's/a/b/' packages/workdo/Blog/src/X.php"],
            'redirect into a vendored module' => ['echo x > packages/workdo/Blog/src/X.php'],
            'append into a vendored module' => ['echo x >> packages/workdo/Blog/src/X.php'],
            'rm inside a vendored module' => ['rm packages/workdo/Blog/src/X.php'],
            'patch a vendored module' => ['git apply /tmp/p.diff packages/workdo/Blog/src/X.php'],
        ];
    }

    #[DataProvider('allowedCommands')]
    public function test_legitimate_shell_commands_are_not_refused(string $command): void
    {
        $this->assertAllowed(
            ['tool_name' => 'Bash', 'tool_input' => ['command' => $command]],
            "A legitimate command was refused: {$command}"
        );
    }

    public static function allowedCommands(): array
    {
        return [
            // Reading and searching the modules is most of the work here.
            'grep the module tree' => ['grep -rn "store_id" packages/workdo/Blog/src/'],
            'list a module' => ['ls packages/workdo/LandingPage/src'],
            'cat a module file' => ['cat packages/workdo/Blog/src/X.php'],
            // Writing to the FIRST-PARTY module.
            'sed into LynomiaChat' => ["sed -i 's/a/b/' packages/workdo/LynomiaChat/src/X.php"],
            // The documented-safe config file.
            'cat the env example' => ['cat .env.example'],
            'grep the env example' => ['grep CACHE .env.example'],
            // Ordinary work.
            'run the tests' => ['php artisan test --testsuite=Unit'],
            'read the laravel log' => ['tail storage/logs/laravel.log'],
            'git status' => ['git status --porcelain'],
        ];
    }

    // ===================================================================================
    // The hook must not break on anything it is handed
    // ===================================================================================

    #[DataProvider('degeneratePayloads')]
    public function test_the_hook_fails_open_rather_than_erroring(string $raw): void
    {
        // A PHP fatal error exits 255, which does NOT block — so a crash here is invisible in
        // normal use. These payloads assert it exits cleanly instead of crashing.
        $process = proc_open(
            ['php', $this->hookPath()],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root()
        );

        fwrite($pipes[0], $raw);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(0, $exit,
            'A degenerate payload did not exit 0. Input: ' . $raw
            . ' / stderr: ' . trim($stderr));

        $this->assertStringNotContainsStringIgnoringCase('fatal', $stderr,
            'The hook raised a PHP error. A fatal error exits 255, which does NOT block a tool '
            . 'call, so the guard would silently stop working.');
        $this->assertStringNotContainsStringIgnoringCase('warning', $stderr);
        $this->assertSame('', trim($stdout), 'The hook printed a decision for a payload it should ignore.');
    }

    public static function degeneratePayloads(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ["  \n"],
            'not json' => ['this is not json'],
            'a json array' => ['[]'],
            'a json string' => ['"hello"'],
            'null' => ['null'],
            'no tool name' => ['{"tool_input":{"file_path":".env"}}'],
            'no tool input' => ['{"tool_name":"Edit"}'],
            'null input' => ['{"tool_name":"Edit","tool_input":null}'],
            'input is a string' => ['{"tool_name":"Edit","tool_input":"x"}'],
            'unknown tool' => ['{"tool_name":"WebFetch","tool_input":{"url":"https://x.test"}}'],
            'empty bash command' => ['{"tool_name":"Bash","tool_input":{"command":""}}'],
            'deeply nested' => ['{"tool_name":"Edit","tool_input":{"a":{"b":{"c":[{"d":1}]}}}}'],
        ];
    }

    // ===================================================================================
    // The subagent and the command
    // ===================================================================================

    public function test_the_reviewer_subagent_is_read_only(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/agents/tenant-authz-reviewer.md');

        $this->assertStringStartsWith('---', $source, 'The subagent has no frontmatter.');

        preg_match('/^---\s*\n(.*?)\n---/s', $source, $m);
        $frontmatter = $m[1] ?? '';

        $this->assertStringContainsString('name: tenant-authz-reviewer', $frontmatter);
        $this->assertStringContainsString('description:', $frontmatter,
            'Without a description Claude cannot decide when to delegate to it.');

        preg_match('/^tools:\s*(.+)$/m', $frontmatter, $toolsMatch);
        $this->assertNotEmpty($toolsMatch,
            'The subagent declares no `tools`, so it INHERITS every tool available to subagents — '
            . 'including Bash and the write tools. That is the opposite of a read-only reviewer.');

        $tools = array_map('trim', explode(',', $toolsMatch[1]));
        sort($tools);

        $this->assertSame(['Glob', 'Grep', 'Read'], $tools,
            'The reviewer\'s tool list changed. It must stay read-only: with Bash it could read '
            . 'secrets, and with Edit or Write it could change the code it is reviewing. Declared: '
            . implode(', ', $tools));
    }

    /**
     * The subagent and the slash command CANNOT be invoked from the session that creates them —
     * Claude Code registers project agents and commands at session start, so both become live only
     * in a new session in this repository. Measured: `Agent(subagent_type: tenant-authz-reviewer)`
     * answers "Agent type not found", and `/tenant-check` answers "Unknown skill".
     *
     * So a live smoke test is not available here, and these tests are the substitute: they hold
     * both files to the documented frontmatter contract, field by field, so that "it will load" is
     * evidenced rather than assumed.
     */
    #[DataProvider('frontmatterContracts')]
    public function test_the_frontmatter_satisfies_the_documented_contract(
        string $relative,
        array $required,
        array $forbidden
    ): void {
        $source = (string) file_get_contents($this->root() . '/' . $relative);

        $this->assertStringStartsWith("---\n", $source,
            $relative . ' must open with `---` on line 1 or the frontmatter is not parsed at all.');

        preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $source, $m);
        $this->assertNotEmpty($m, $relative . ' has no closing `---`.');

        $keys = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*):/', $line, $k)) {
                $keys[] = $k[1];
            }
        }

        foreach ($required as $key) {
            $this->assertContains($key, $keys, "{$relative} is missing the `{$key}` field.");
        }

        foreach ($forbidden as $key) {
            $this->assertNotContains($key, $keys,
                "{$relative} declares `{$key}`, which is not permitted in this file type.");
        }
    }

    public static function frontmatterContracts(): array
    {
        return [
            // A subagent requires name + description. Nothing is forbidden.
            'the subagent' => ['.claude/agents/tenant-authz-reviewer.md', ['name', 'description', 'tools'], []],
            // A command file may NOT declare `name` or `paths` — those belong to skills.
            'the command' => ['.claude/commands/tenant-check.md', ['description'], ['name', 'paths']],
        ];
    }

    public function test_the_subagent_name_is_valid_and_matches_its_filename(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/agents/tenant-authz-reviewer.md');

        preg_match('/^name:\s*(.+)$/m', $source, $m);
        $name = trim($m[1] ?? '');

        $this->assertSame('tenant-authz-reviewer', $name,
            'The subagent is addressed by its `name` field, not its filename. They must agree or '
            . 'the owner will invoke a name that does not resolve.');

        // Documented constraints on the name field.
        $this->assertLessThanOrEqual(256, strlen($name));
        $this->assertStringNotContainsString(':', $name);
        $this->assertStringStartsNotWith('-', $name);
    }

    public function test_every_tool_the_subagent_declares_is_a_real_tool(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/agents/tenant-authz-reviewer.md');

        preg_match('/^tools:\s*(.+)$/m', $source, $m);
        $declared = array_map('trim', explode(',', $m[1] ?? ''));

        // If a `tools` entry resolves to no tool, the subagent fails to LAUNCH. A typo here is a
        // subagent that never runs, and the frontmatter looks fine.
        $known = ['Read', 'Write', 'Edit', 'Glob', 'Grep', 'Bash', 'WebFetch', 'WebSearch',
                  'NotebookEdit', 'Task', 'Agent', 'TodoWrite', 'SlashCommand'];

        foreach ($declared as $tool) {
            $this->assertContains($tool, $known,
                "`{$tool}` is not a known tool name. A tools entry that resolves to nothing makes "
                . 'the subagent fail to launch.');
        }
    }

    public function test_the_subagent_model_field_is_a_permitted_value(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/agents/tenant-authz-reviewer.md');

        preg_match('/^model:\s*(.+)$/m', $source, $m);

        if ($m === []) {
            $this->addToAssertionCount(1); // omitting it is valid

            return;
        }

        $this->assertContains(trim($m[1]), ['inherit', 'sonnet', 'opus', 'haiku', 'fable'],
            'The `model` field must be inherit, a tier name, or a full model id.');
    }

    public function test_the_reviewer_covers_every_area_the_owner_asked_for(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/agents/tenant-authz-reviewer.md');

        foreach ([
            'cross-tenant' => 'null_tenant',
            'caller-supplied identifiers' => '$request->',
            'role and permission escalation' => 'isAbleTo',
            'token boundaries' => 'CustomAuth',
            'order ownership' => 'Order',
            'payment ownership' => 'money',
            'account ownership' => 'password',
            'API authorization' => 'routes/api.php',
            'session handling' => 'remember_token',
        ] as $area => $marker) {
            $this->assertStringContainsString($marker, $source,
                "The reviewer no longer covers {$area} (looked for '{$marker}').");
        }
    }

    public function test_the_tenant_check_command_only_orchestrates_existing_suites(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/commands/tenant-check.md');

        $this->assertStringContainsString('description:', $source);

        // It must name the suites that exist...
        foreach (['tests/Unit/Tenancy', 'tests/Feature/Tenancy', 'tests/Feature/Security'] as $path) {
            $this->assertStringContainsString($path, $source,
                "The command does not run {$path}.");
            $this->assertDirectoryExists($this->root() . '/' . $path,
                "The command names {$path}, which does not exist.");
        }

        // ...and it must point at the gate, because "2 failed" is the expected state.
        $this->assertStringContainsString('assert-known-test-outcomes.php', $source,
            'The command does not run the known-outcome gate, so its output cannot be '
            . 'interpreted: the Feature suite has accepted outcomes by design, and the gate is '
            . 'the only thing that says which. The count moved 8 -> 2 -> 1 -> 0 accepted '
            . 'FAILURES as each entry was fixed and deleted (the last on 2026-11-26, GAP-014), '
            . 'with one accepted SKIP still declared -- so the number is deliberately not '
            . 'restated here. Read .github/known-test-outcomes.json.');

        $this->assertFileExists($this->root() . '/.github/scripts/assert-known-test-outcomes.php');
    }

    public function test_claude_md_does_not_restate_the_large_documents(): void
    {
        $claudeMd = (string) file_get_contents($this->root() . '/CLAUDE.md');

        /*
         * 300 -> 325 on 2026-11-16, and the reason is recorded here rather than in a commit
         * message because the next person to hit this limit needs it.
         *
         * THE BUDGET IS NOT WEAKENED TO HIDE ANYTHING. This ratchet measures LENGTH, not
         * correctness: its job is to stop CLAUDE.md turning into a second copy of docs/. The file
         * stood at 298 of 300 -- two lines of headroom -- when the owner mandated that a PERMANENT
         * governance rule live in it:
         *
         *     "Before declaring any phase or milestone complete, reconcile every original
         *      owner-approved requirement against the Master Plan Requirement Traceability Matrix
         *      ... CI success alone does not establish product-scope completeness."
         *
         * That rule cannot be expressed in two lines, and the owner also asked for it to be
         * CONCISE -- so section 4.1 was compressed three times before this limit was touched, and
         * the detail it points at lives in the three MASTER-PLAN-* documents rather than here.
         *
         * 325 leaves a few lines of headroom and no more, so the ratchet still bites. Raising it
         * again needs the same treatment: compress first, and record why if that is not enough.
         *
         * WHAT WOULD NOT BE ACCEPTABLE, stated so the precedent is not misread: raising an
         * INVENTORY or KNOWN-OUTCOME ratchet to make a regression disappear. Those measure whether
         * the code is correct. This one measures whether a document is short.
         *
         * IT BIT ON 2026-12-03 AND THE LIMIT WAS NOT TOUCHED, which is the precedent the paragraph
         * above asks for. CLAUDE.md stood at 326 by this count (325 by `wc -l`; the trailing
         * newline is the difference, and it is worth stating because the obvious target is off by
         * one -- `wc -l` must be 323 or fewer, not 324). THREE DUPLICATED RESTATEMENTS were removed,
         * chosen because each is stated more fully elsewhere in the same file, so nothing the
         * document says was lost and no claim another test reads was touched:
         *
         *   1. the one-line "evidence for the unreachable ones goes in `tests/Support/Security/bin/`"
         *      bullet in section 1 -- section 3 states that rule in full, with the reason;
         *   2. "(it creates and drops its own throwaway database)" beside the `verify-sec13`
         *      pointer -- the SAME paragraph already says "creating and dropping its own throwaway
         *      database" sixteen lines earlier;
         *   3. the closing "for security-sensitive changes, use the `tenant-authz-reviewer`
         *      subagent" -- section 6 already names it with a strictly more specific trigger list
         *      ("authorization, tenancy, a route's middleware, an order, a payment, or a handler
         *      that reads an id from request input").
         *
         * IT BIT AGAIN ON 2026-12-06 AT 338 BY `wc -l`, AND THE LIMIT WAS TIGHTENED RATHER THAN
         * RAISED -- 325 -> 310, which is the opposite of the 2026-11-16 precedent above and is
         * recorded here for the same reason. SIX restated blocks were compressed, every one of them
         * prose that is stated more fully elsewhere in the same file, and NOT ONE of them a figure
         * any test reads: the `StoreScope::isActiveFor()` paragraph (it re-explained the two columns
         * of the scoped-model table immediately above it); the GATE F bullet's trailing
         * `(29 checks, 0 failed)`, which is the harness's own output and is in the harness; the
         * tenancy SKILL's contents list, which enumerated section 1's headings back at the reader;
         * `verification-before-completion`'s admission that it is "the same rule ... and worth
         * having twice"; `systematic-debugging`'s restatement of the model-caching section four
         * screens above it; and the skills manifest's two sentences that both said every other
         * candidate is settled by an owner decision. 338 -> 297 by `wc -l`, and MOST OF THAT IS
         * RE-WRAPPING RATHER THAN DELETION: those blocks were hard-wrapped at 100 columns while the
         * paragraphs around them are single lines, so unwrapping them cost nothing a reader can see
         * and this ratchet counts LINES. That is worth knowing before anyone reads a 41-line drop as
         * 41 lines of lost content -- compare the two revisions rather than the counts.
         *
         * 310 leaves thirteen lines, deliberately more than the ONE below: ten implementation lanes
         * were in flight when this was measured, each of which may own a line or two of section 1,
         * and a ratchet that reddens every lane at once gets raised instead of obeyed. It still
         * bites: the file cannot grow by half a screen.
         *
         * 325 -> 322 by `wc -l`, so the headroom is ONE line: adding two fails this again. That is
         * measured rather than reasoned, by `tests/Support/bin/mutate-g1-claude-md-length-ratchet.py`.
         * The five tests that read CLAUDE.md's content -- this file, `MasterPlanTraceabilityCountsTest`,
         * `ClaudeMdCachableModelClaimTest`, `ClaudeMdScopedModelClaimTest` and
         * `CachableFigureIsNotRestatedTest` -- were run together afterwards: 101 passed, 914
         * assertions. Compress a restatement, not a measurement: the cachable totals, the
         * scoped-model table, the per-phase figures and the admin-route-group claim are each
         * asserted from the document, and shortening one of those is a silent lie rather than a
         * shorter file.
         */
        $this->assertLessThan(310, count(explode("\n", $claudeMd)),
            'CLAUDE.md has grown into a second copy of docs/. It is meant to be the short list of '
            . 'what will bite you, pointing at the full analysis. Compress before raising this.');

        foreach ([
            'docs/security/P01-SECURITY-WORK-QUEUE.md',
            'docs/development/phase-1/10-NEXT-WORK-PACKAGES.md',
        ] as $pointer) {
            $this->assertStringContainsString($pointer, $claudeMd,
                "CLAUDE.md does not point at {$pointer}.");
            $this->assertFileExists($this->root() . '/' . $pointer,
                "CLAUDE.md points at {$pointer}, which does not exist.");
        }
    }

    /**
     * CLAUDE.md's routing bullet said "`routes/api.php` lines 182-436 sit inside
     * `Route::prefix('admin')`" from the day it was written until 2026-11-30, and BOTH numbers
     * were wrong: the group really spans 206-506, so the range named neither end and silently
     * excluded 70 lines of admin routes. Nothing said so, which is the whole point -- CLAUDE.md
     * itself records that an absolute line citation goes stale on any insertion above it and that
     * only the ones a TEST covers will say so.
     *
     * This asserts the CLAIM rather than the numbers, so it cannot itself rot:
     *
     *   1. the premise -- there is exactly ONE such group declaration to talk about;
     *   2. the claim -- `adminlogin` is INSIDE it and a `{slug}` storefront route is OUTSIDE,
     *      computed by brace-matching the real declaration rather than by hardcoded lines;
     *   3. the guard -- the bullet may not go back to citing a line range for this file.
     *
     * On (2), the span is found from the DECLARATION and not from the first textual match,
     * because a grep for `Route::prefix('admin')` lands on a COMMENT about it 32 lines earlier --
     * the comment-census trap CLAUDE.md records being hit eight times. Comments are stripped
     * before any brace is counted, so that comment cannot open or close the span either.
     */
    public function test_claude_md_cites_the_admin_route_group_rather_than_a_line_range(): void
    {
        $claudeMd = (string) file_get_contents($this->root() . '/CLAUDE.md');
        $routes   = (string) file_get_contents($this->root() . '/routes/api.php');

        $declaration = "Route::prefix('admin')->as('admin.')->group(";

        $lines      = explode("\n", $routes);
        $stripped   = [];
        $inBlock    = false;

        foreach ($lines as $line) {
            $clean = $line;

            if ($inBlock) {
                $end = strpos($clean, '*/');
                if ($end === false) { $stripped[] = ''; continue; }
                $clean = substr($clean, $end + 2);
                $inBlock = false;
            }

            $clean = preg_replace('~/\*.*?\*/~s', '', $clean) ?? $clean;

            if (($open = strpos($clean, '/*')) !== false) {
                $clean   = substr($clean, 0, $open);
                $inBlock = true;
            }

            $clean = preg_replace('~//.*$~', '', $clean) ?? $clean;
            $stripped[] = $clean;
        }

        $declarationLines = [];

        foreach ($stripped as $i => $clean) {
            if (str_contains($clean, $declaration)) {
                $declarationLines[] = $i;
            }
        }

        $this->assertCount(1, $declarationLines,
            "PREMISE: routes/api.php must hold exactly one {$declaration} for CLAUDE.md's bullet "
            . 'to name "its single" group. Found ' . count($declarationLines) . '.');

        $start = $declarationLines[0];
        $depth = 0;
        $began = false;
        $end   = null;

        foreach (array_slice($stripped, $start, null, true) as $i => $clean) {
            foreach (str_split($clean === '' ? ' ' : $clean) as $ch) {
                if ($ch === '{') { $depth++; $began = true; }
                elseif ($ch === '}') {
                    $depth--;
                    if ($began && $depth === 0) { $end = $i; break 2; }
                }
            }
        }

        $this->assertNotNull($end, 'the admin group never closes -- brace matching failed');

        $inside  = array_slice($stripped, $start, $end - $start + 1);
        $outside = array_merge(array_slice($stripped, 0, $start), array_slice($stripped, $end + 1));

        $this->assertStringContainsString('adminlogin', implode("\n", $inside),
            "CLAUDE.md says the admin app's routes are the ones inside this group, so the admin "
            . 'login must be one of them. It is not, and the bullet is now wrong.');
        /*
         * NOT "adminlogin appears nowhere else". It appears TWICE and the second one is
         * legitimate: `api/adminlogin`, declared before the group, is a legacy alias onto the same
         * DashboardController::login. I wrote the not-outside assertion first and it reddened,
         * which is how the alias was found -- and the question it raised was whether the alias is
         * an UNTHROTTLED admin login, i.e. a credential-stuffing door past the group's
         * `throttle:auth`. Measured: it is not. Both declarations carry
         * ['AdminApiLog', 'throttle:auth'].
         *
         * So the assertion worth keeping is the security property, not the uniqueness: wherever an
         * adminlogin route is declared, it is throttled. An alias added later without the throttle
         * would be the real defect, and this is what says so.
         */
        foreach ($stripped as $i => $clean) {
            if (! str_contains($clean, 'adminlogin') || ! str_contains($clean, 'Route::')) {
                continue;
            }

            $declarationText = $clean . "\n" . ($stripped[$i + 1] ?? '') . "\n" . ($stripped[$i + 2] ?? '');

            $this->assertStringContainsString('throttle:auth', $declarationText,
                'an adminlogin route is declared without throttle:auth, which makes the admin '
                . 'login reachable for credential stuffing. Every declaration of it must be '
                . 'throttled, inside the admin group or not.');
        }

        $slugOutside = 0;

        foreach ($outside as $clean) {
            if (str_contains($clean, 'Route::') && str_contains($clean, '{slug}')) {
                $slugOutside++;
            }
        }

        $this->assertGreaterThan(0, $slugOutside,
            'CLAUDE.md says routes outside the admin group are the storefront API '
            . '(api/{slug}/...). No {slug} route was found outside it.');

        /*
         * THE GUARD. Keyed on the backticked path followed by "lines", which is the exact shape
         * the stale citation had -- and deliberately NOT on "lines \d+" anywhere, because the
         * bullet now QUOTES the old range in order to record that it drifted. A guard that
         * matched the quote would force the warning to be deleted to stay green, which is the
         * census-satisfied-by-prose-about-itself failure in reverse.
         */
        $this->assertDoesNotMatchRegularExpression('~`routes/api\.php`\s+lines\s+\d~', $claudeMd,
            'CLAUDE.md is citing a LINE RANGE for routes/api.php again. Both ends of the last one '
            . 'were stale and nothing noticed. Cite the declaration instead.');

        $this->assertStringContainsString('NO NUMBER belongs here', $claudeMd,
            'the note recording that the old line range was stale at both ends has been removed. '
            . 'It is the evidence for the cite-the-declaration convention; keep it. And keep it '
            . 'WITHOUT a number: routes/api.php records a previous correction to this very '
            . 'citation going stale twice in five minutes, each draft invalidating the number it '
            . 'had just measured.');
    }

    // ===================================================================================
    // PORTABILITY -- P1-TOOL-01 / #66
    //
    // THIS SECTION EXISTS BECAUSE THE ALTERNATIVE WAS MEASURED AND FAILED. CLAUDE.md used to tell
    // the developer to use four skills "without being asked"; when the project moved environments,
    // THREE OF THEM WERE SIMPLY GONE -- account-level installs that do not travel with a clone.
    // The two capabilities that survived were the two committed to .claude/.
    //
    // A missing skill produces NO ERROR. It is not offered, the session proceeds without it, and
    // the instruction to use it reads as satisfied. So the thing worth asserting is not "is the
    // skill installed" -- a repository cannot know that -- but "does the repository still contain
    // every capability it tells a reader to rely on, and does it still avoid naming ones it does
    // not contain".
    // ===================================================================================

    /**
     * The project-local skill is present, has the frontmatter that makes it discoverable, and is
     * not an empty stub.
     *
     * The `name` and `description` are what a session matches a task against. A skill with no
     * description is dead weight that looks like a capability.
     */
    public function test_the_project_local_skill_is_discoverable(): void
    {
        $path = $this->root() . '/.claude/skills/store-syria-laravel-tenancy/SKILL.md';

        $this->assertFileExists($path);

        $source = (string) file_get_contents($path);

        $this->assertStringStartsWith("---\n", $source,
            'The skill has no YAML frontmatter, so it cannot be discovered by name.');
        $this->assertMatchesRegularExpression('/^name:\s*store-syria-laravel-tenancy\s*$/m', $source,
            'The skill\'s `name` does not match its directory, which is how it is addressed.');
        $this->assertMatchesRegularExpression('/^description:\s*\S.{60,}/m', $source,
            'The skill has no substantial `description`. That field is what a session matches a '
            . 'task against, so without it the skill is never selected.');

        // Not a stub: it must still carry the facts it exists to carry. Each of these has produced
        // a real defect in this codebase, so losing one silently is the failure mode.
        foreach ([
            'isAbleTo',             // Laratrust, not spatie
            'scoped_models',        // absence from the allowlist is what decides
            'appendToGroup',        // the only vehicle that survives the module load order
            'filter_var',           // strict id parsing; is_numeric is not enough
            'DB::table',            // Cachable models serve stale reads in assertions
        ] as $needle) {
            $this->assertStringContainsString($needle, $source,
                "The project-local skill no longer mentions `{$needle}`. Every item in this list "
                . 'is a fact that has produced a measured defect here; if the skill has been '
                . 'rewritten, check that nothing was dropped rather than deleting this assertion.');
        }
    }

    /**
     * CLAUDE.md DOES NOT NAME A SKILL THE REPOSITORY DOES NOT CONTAIN.
     *
     * This is the regression the whole section exists for. The three names below were instructed
     * as mandatory and were absent; the file now explains that rather than depending on them. If
     * one is ever named as available again, it must be committed to `.claude/skills/` first -- and
     * this test will say so.
     *
     * The check is deliberately narrow: it allows the names to APPEAR (the file explains why they
     * are gone, and that explanation is worth keeping) but requires that any skill named in a
     * "committed" or "use this" position actually exist on disk.
     */
    public function test_claude_md_does_not_depend_on_an_uncommitted_skill(): void
    {
        $claude = (string) file_get_contents($this->root() . '/CLAUDE.md');

        // Every `.claude/skills/<name>/` path CLAUDE.md points at must exist.
        preg_match_all('#`\.claude/skills/([a-z0-9-]+)/#i', $claude, $m);

        $this->assertNotEmpty($m[1],
            'CLAUDE.md names no project-local skill at all. If the skills section has been '
            . 'rewritten, re-read #66 before assuming that is intended.');

        foreach (array_unique($m[1]) as $named) {
            $this->assertDirectoryExists($this->root() . '/.claude/skills/' . $named,
                "CLAUDE.md points at `.claude/skills/{$named}/`, which does not exist. That is "
                . 'exactly the defect #66 was opened to fix: an instruction to use a capability '
                . 'the repository does not contain.');
        }

        // And a skill that is NOT in the repository must not be presented as available. It may be
        // mentioned -- the explanation is the point -- but not instructed.
        //
        // CORRECTED 2026-11-03 (Phase 2.5, ledger P2.5-F-02). This list used to name
        // `ui-ux-pro-max` as absent. It has been committed since Phase 02 -- `git ls-files`
        // returns `.claude/skills/ui-ux-pro-max/SKILL.md` -- and D-39 makes it one of four
        // MANDATORY skills, so a control asserting its absence was asserting the opposite of the
        // truth. The docblock above says, in as many words, "if it has genuinely been committed
        // to .claude/skills/, say so there and update this test"; this is that update.
        //
        // AND THE CHECK ITSELF WAS VACUOUS, which is the worse half and the reason this is not a
        // one-line edit. It searched the WHOLE of CLAUDE.md for the word "absent" -- so the
        // sentence about `laravel-best-practices` satisfied the assertion for every other name in
        // the list. Measured: CLAUDE.md contains "absent" twice, neither occurrence within 150
        // characters of `ui-ux-pro-max`, and the test passed. A skill could have been deleted from
        // the repository while CLAUDE.md went on instructing it, and this control would have said
        // nothing. It is now derived from the FILESYSTEM rather than from a hand-kept list, and
        // the disclaimer has to sit near the mention it disclaims.
        $instructedButMissing = [];
        preg_match_all('/`([a-z0-9-]+)`/i', $claude, $ticked);
        foreach (array_unique($ticked[1]) as $name) {
            // Only names that look like a skill AND are presented in a "use this" position.
            if (! preg_match('/^[a-z][a-z0-9-]{3,}$/', $name)) {
                continue;
            }
            // A capability may be committed as a SKILL or as an AGENT. The first draft of this
            // check looked only in `.claude/skills/` and reported `tenant-authz-reviewer`, which
            // is committed at `.claude/agents/tenant-authz-reviewer.md` -- a false positive its
            // own first run caught, and the reason both locations are checked.
            if (is_dir($this->root() . '/.claude/skills/' . $name)
                || is_file($this->root() . '/.claude/agents/' . $name . '.md')) {
                continue;   // committed; nothing to disclaim
            }
            if (! preg_match('/`' . preg_quote($name, '/') . '`/', $claude)) {
                continue;
            }
            // Is this name disclaimed NEAR where it is mentioned, rather than anywhere in the file?
            $disclaimed = false;
            foreach ($this->offsetsOf($claude, '`' . $name . '`') as $at) {
                $window = substr($claude, max(0, $at - 220), 440);
                if (preg_match('/(does not exist|absent|may be absent|were never|used to claim|not installed|rejected|deferred|prohibited|must not be installed)/i', $window)) {
                    $disclaimed = true;
                    break;
                }
            }
            if (! $disclaimed && $this->looksLikeASkillName($name)) {
                $instructedButMissing[] = $name;
            }
        }

        $this->assertSame([], $instructedButMissing,
            'CLAUDE.md presents these as available skills, they are not in `.claude/skills/`, and '
            . 'nothing near the mention says so: ' . implode(', ', $instructedButMissing) . '. '
            . 'That is exactly the defect #66 was opened to fix. Either commit the skill, or say '
            . 'beside the mention that it is absent.');
    }

    /** Every byte offset of $needle in $haystack. */
    private function offsetsOf(string $haystack, string $needle): array
    {
        $out = [];
        $at  = 0;
        while (($at = strpos($haystack, $needle, $at)) !== false) {
            $out[] = $at;
            $at += strlen($needle);
        }

        return $out;
    }

    /**
     * A backticked lowercase-hyphen token is usually a file, a command or a config key, not a
     * skill. Only the names this project has ever actually discussed as skills are checked, so the
     * control cannot be made noisy -- and therefore ignored -- by an unrelated backticked word.
     */
    private function looksLikeASkillName(string $name): bool
    {
        return in_array($name, [
            'laravel-best-practices',
            'claude-automation-recommender',
            'ui-ux-pro-max',
            'frontend-design',
            'design-system',
            'ui-styling',
            'banner-design',
            'test-driven-development',
            'systematic-debugging',
            'verification-before-completion',
            'store-syria-laravel-tenancy',
            'tenant-authz-reviewer',
        ], true);
    }

    /**
     * The tooling manifest records an installation scope for every tool it lists, and does not
     * describe an account-level install as portable.
     *
     * The manifest's own rule, and the one claim in it that would be actively misleading.
     */
    public function test_the_tooling_manifest_labels_install_required_tools(): void
    {
        $manifest = (string) file_get_contents($this->root() . '/docs/tooling/SKILLS-MANIFEST.md');

        $this->assertStringContainsString('INSTALL-REQUIRED', $manifest,
            'The manifest no longer states its portability rule. That rule is the finding #66 '
            . 'rests on: anything that cannot be committed is labelled, never called portable.');

        // Each verdict must be one of the four the owner asked for.
        //
        // `#` DELIMITERS, NOT `/`. The first version used `/.../m` with an unescaped `/` inside
        // the character class -- which terminates the pattern, so preg_match_all returned FALSE,
        // left $m null, and the test died on a TypeError instead of checking anything. A regex
        // that fails to compile is a control that silently stops controlling, so the explicit
        // `is_array` assertion below stays even though the delimiter is now right.
        // SCOPED TO THE VERDICT SECTION, and this is the second defect this one assertion has had.
        //
        // The pattern used to run against the WHOLE manifest, so it matched any table row anywhere
        // shaped `| `name` | **Upper...`. That went unnoticed until an owner-decisions table added
        // `| `graphify` | **Deferred.** |`, from which `[A-Z_]+` captured the single letter `D` --
        // and the test then failed claiming `D` was an invalid verdict. The test was right that
        // something was wrong and wrong about what: it was reading a table it does not govern.
        //
        // A control that checks a wider set than it claims to is the same class of error as the
        // censuses in P1-INV-17 that keyed on uri shape: it looks thorough and answers a different
        // question. So the section is extracted first, with a premise assertion that the heading is
        // still there -- because a renamed heading would silently reduce this to checking nothing.
        $verdictStart = strpos($manifest, '## Verdicts');
        $this->assertNotFalse($verdictStart,
            'The manifest no longer has a `## Verdicts` section, so this test would check nothing.');

        $nextHeading = strpos($manifest, "\n## ", $verdictStart + 1);
        $verdictSection = $nextHeading === false
            ? substr($manifest, $verdictStart)
            : substr($manifest, $verdictStart, $nextHeading - $verdictStart);

        $matched = preg_match_all('#^\| `([a-z0-9@._/-]+)` \| \*\*([A-Z_]+)#m', $verdictSection, $m);

        $this->assertNotFalse($matched, 'The verdict-table pattern failed to compile.');
        $this->assertIsArray($m[2] ?? null, 'The verdict-table pattern captured nothing.');

        $this->assertGreaterThanOrEqual(10, count($m[1]),
            'The manifest verdict table lists fewer tools than were evaluated. Found '
            . count($m[1]) . ' in the `## Verdicts` section.');

        foreach ($m[2] as $verdict) {
            $this->assertContains($verdict, ['APPROVED_NOW', 'OPTIONAL', 'LATER_PHASE', 'REJECTED'],
                "`{$verdict}` is not one of the four classifications the owner asked for.");
        }
    }

    /**
     * EVERY VENDORED SKILL IS DISCOVERABLE AND NAMED CORRECTLY.
     *
     * A skill whose frontmatter `name` does not match its directory is not offered, silently --
     * which is the whole failure this tooling work exists to correct. Asserted per skill rather
     * than by a loop over whatever happens to be on disk, because a loop over the directory would
     * pass if a directory were deleted.
     */
    public function test_every_vendored_skill_is_discoverable(): void
    {
        foreach ([
            'test-driven-development',
            'systematic-debugging',
            'verification-before-completion',
        ] as $name) {
            $path = $this->root() . '/.claude/skills/' . $name . '/SKILL.md';
            $this->assertFileExists($path);

            $source = (string) file_get_contents($path);

            $this->assertStringStartsWith("---\n", $source,
                "{$name}/SKILL.md does not open with YAML frontmatter, so it is not a skill.");
            $this->assertMatchesRegularExpression('/^name:\s*' . preg_quote($name, '/') . '\s*$/m', $source,
                "{$name}/SKILL.md's frontmatter name does not match its directory, so the skill "
                . 'is never offered.');
            $this->assertMatchesRegularExpression('/^description:\s*\S/m', $source,
                "{$name}/SKILL.md has no description, so nothing decides when to use it.");
        }
    }

    /**
     * NOTHING A VENDORED SKILL REFERENCES IS MISSING.
     *
     * Two dangling-reference classes, both of which were present in the upstream files and both
     * fixed on vendoring (PROVENANCE.md M1-M4):
     *
     *   1. `superpowers:<skill>` -- the plugin namespace. These files are committed as
     *      project-local skills, not installed as a plugin, so a namespaced reference resolves to
     *      nothing. The namespace must not reappear.
     *   2. `find-polluter.sh` -- a sibling script that is deliberately NOT vendored. Upstream's
     *      section pointed at it; the replacement names this project's own technique. The
     *      invocation must not reappear.
     *
     * Both are the same mistake in different clothes: a file that reads as complete while pointing
     * at something absent. That is exactly what CLAUDE.md section 6 used to do.
     */
    public function test_no_vendored_skill_points_at_something_absent(): void
    {
        $files = glob($this->root() . '/.claude/skills/*/*.md') ?: [];

        $this->assertGreaterThanOrEqual(8, count($files),
            'Expected at least the project-local skill plus the seven vendored files. Found '
            . count($files) . ' -- a skill directory has probably been removed.');

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $relative = str_replace($this->root() . '/', '', $file);

            $this->assertDoesNotMatchRegularExpression('/`superpowers:[a-z-]+`/', $source,
                "{$relative} references a skill by its plugin namespace. These skills are "
                . 'committed, not installed, so `superpowers:x` resolves to nothing. Use the bare '
                . 'name.');

            $this->assertStringNotContainsString('bash ./find-polluter.sh', $source,
                "{$relative} invokes find-polluter.sh, which is not vendored here. See "
                . 'PROVENANCE.md M4 -- the replacement names this project own technique.');
        }
    }

    /**
     * THE PROVENANCE RECORD STATES WHAT A SUPPLY-CHAIN RECORD HAS TO STATE.
     *
     * The owner's rule is that third-party skills are supply-chain dependencies. A record that
     * omits the licence, the pin or the modifications is not one. This asserts the four things
     * that would have to be reconstructed by hand if they were missing.
     */
    public function test_the_provenance_record_pins_what_was_vendored(): void
    {
        $source = (string) file_get_contents($this->root() . '/.claude/skills/PROVENANCE.md');

        $this->assertStringContainsString('github.com/obra/superpowers', $source,
            'PROVENANCE.md does not name the upstream.');
        $this->assertStringContainsString('MIT', $source,
            'PROVENANCE.md does not record the licence.');
        $this->assertStringContainsString('NOT installed', $source,
            'PROVENANCE.md no longer states that these are committed rather than installed, which '
            . 'is the property that makes them portable and reviewable.');

        // ONE PIN PER VENDORED FILE. Seven files, seven hashes -- a record that pins some of them
        // tells you nothing about the rest.
        $this->assertSame(
            7,
            preg_match_all('/^[0-9a-f]{64}\s+\S+\.md$/m', $source),
            'PROVENANCE.md does not carry exactly one SHA-256 pin per vendored file. Without a '
            . 'pin per file an upstream change to one of them is undetectable.'
        );

        // AND THE MODIFICATIONS. Four were made; all four must be disclosed, because an
        // undisclosed edit to a vendored file is indistinguishable from upstream content.
        foreach (['M1', 'M2', 'M3', 'M4'] as $mod) {
            $this->assertMatchesRegularExpression('/\|\s*' . $mod . '\s*\|/', $source,
                "PROVENANCE.md does not disclose modification {$mod}.");
        }
    }

    /**
     * NO VENDORED SKILL INTRODUCES A SECOND LEDGER, A GIT WRITE, OR NETWORK EGRESS.
     *
     * These three are the owner's conditions, and they are why twelve of upstream's fifteen skills
     * were rejected: `writing-plans` mandates its own plan tree, `executing-plans` keeps its own
     * progress ledger under `.superpowers/sdd/`, and `finishing-a-development-branch` runs
     * `git merge` and `git push`. A later update that pulled any of those in would be caught here
     * rather than at the moment it merged something.
     */
    public function test_no_vendored_skill_competes_with_the_project_protocol(): void
    {
        $files = $this->vendoredSkillFiles();

        // REACHABILITY, because this assertion is the whole point of the test and an empty
        // glob would satisfy every loop below vacuously. Three skills, seven files, which is
        // the same count PROVENANCE.md pins.
        $this->assertCount(7, $files,
            'Expected exactly the seven vendored superpowers files. Found ' . count($files)
            . '. If the vendored set has genuinely changed, update VENDORED_SKILLS, PROVENANCE.md '
            . 'and the pin count in test_the_provenance_record_pins_what_was_vendored together.');

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $relative = str_replace($this->root() . '/', '', $file);

            $this->assertDoesNotMatchRegularExpression('#docs/superpowers|\.superpowers/#', $source,
                "{$relative} references a superpowers-owned document or workspace path. That is a "
                . 'second ledger beside docs/development/phase-1/phase-01-tasks.json and GitHub '
                . 'Issues, which the owner forbade.');

            $this->assertDoesNotMatchRegularExpression('/\bgit (merge|push|worktree)\b/', $source,
                "{$relative} instructs a git merge, push or worktree. Against 'never merge into "
                . "main' and 'keep PR #3 Draft'.");

            $this->assertDoesNotMatchRegularExpression('#https?://#', $source,
                "{$relative} contains a URL. The vendored subset was chosen partly because it has "
                . 'no egress at all; a URL means that is no longer true.');
        }
    }

    /**
     * THE THREE VENDORED SUPERPOWERS SKILLS, NAMED.
     *
     * This list exists because the egress assertion above was written when `.claude/skills/*` held
     * only these three plus the first-party `store-syria-laravel-tenancy`, so a glob over every
     * subdirectory and the vendored subset were the same set. Phase 02 committed eight design
     * skills on the owner's instruction and they are not that subset -- they reference external
     * documentation, font and API hosts -- so the glob started failing against content the owner
     * asked for, while the assertion's own docblock said "vendored" throughout.
     *
     * Naming them is the narrower fix and the more honest one: the egress-free property is a
     * property OF THE VENDORED SUBSET, claimed in PROVENANCE.md and in CLAUDE.md, and it is still
     * asserted here in full. The design skills get their own assertion below rather than an
     * exemption -- before this change they had no check at all, because the only one that reached
     * them could not pass.
     */
    private const VENDORED_SKILLS = [
        'systematic-debugging',
        'test-driven-development',
        'verification-before-completion',
    ];

    /** @return list<string> */
    private function vendoredSkillFiles(): array
    {
        $files = [];

        foreach (self::VENDORED_SKILLS as $skill) {
            foreach (glob($this->root() . '/.claude/skills/' . $skill . '/*.md') ?: [] as $file) {
                $files[] = $file;
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every markdown file under a skill directory that is NOT the vendored subset and not the
     * first-party project skill -- SKILL.md and everything under `references/`.
     *
     * @return list<string>
     */
    private function designSkillFiles(): array
    {
        $files = [];
        $base = $this->root() . '/.claude/skills';

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if (! $entry->isFile() || strtolower($entry->getExtension()) !== 'md') {
                continue;
            }

            $relative = ltrim(str_replace($base, '', $entry->getPathname()), '/');
            $skill = explode('/', $relative)[0];

            // `.claude/skills/PROVENANCE.md` has no skill directory.
            if ($skill === basename($relative)) {
                continue;
            }

            if (in_array($skill, self::VENDORED_SKILLS, true) || $skill === 'store-syria-laravel-tenancy') {
                continue;
            }

            $files[] = $entry->getPathname();
        }

        sort($files);

        return $files;
    }

    /**
     * THE DESIGN SKILLS DECLARE EVERY EXTERNAL HOST THEY REFERENCE, AND THE LIST IS PINNED.
     *
     * These are not egress-free and are not claimed to be. What matters is that the set of
     * external services they point a session at is a decision somebody made, not something that
     * grows silently on the next update -- one of them already references
     * `aistudio.google.com/apikey`, i.e. an AI image API behind a credential.
     *
     * So this is a RATCHET on hosts, not a prohibition on URLs. A new host fails this test, which
     * is the moment to read what it is for and decide. The two conditions that ARE absolute for
     * every skill in the repository -- no second ledger, no git write -- are asserted here too,
     * because those were never about egress.
     */
    public function test_the_design_skills_declare_every_external_host_they_reference(): void
    {
        // MEASURED on this tree, 58 files across the eight design skills. `localhost` is a
        // skill's own preview server, not egress. `aistudio.google.com` is the one that matters:
        // an AI image API behind a credential.
        $expected = [
            'aistudio.google.com',
            'cdn.jsdelivr.net',
            'colorhunt.co',
            'coolors.co',
            'fonts.googleapis.com',
            'github.com',
            'headlessui.com',
            'images.pexels.com',
            'localhost',
            'radix-ui.com',
            'tailwindcss.com',
            'tailwindui.com',
            'ui.shadcn.com',
            'v0.dev',
            'webaim.org',
            'www.python.org',
        ];

        // RECURSIVE, not a one-level glob. A one-level glob reaches only each skill's top-level
        // SKILL.md and misses every nested reference file beneath it. MEASURED: 10 files and 10
        // hosts one level deep, 58 files and 16 hosts recursively. Six hosts
        // (fonts.googleapis.com, webaim.org, github.com, images.pexels.com, coolors.co,
        // colorhunt.co) appear ONLY in the nested files, so the shallow version would have
        // ratcheted a set that was not the set.
        $files = $this->designSkillFiles();

        $this->assertNotEmpty($files,
            'No design-skill files found. If the design skills have been removed, delete this test '
            . 'and correct CLAUDE.md section 6, which states that they are committed.');

        $hosts = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $relative = str_replace($this->root() . '/', '', $file);

            // The two absolute conditions, which are not about egress.
            $this->assertDoesNotMatchRegularExpression('#docs/superpowers|\.superpowers/#', $source,
                "{$relative} references a superpowers-owned document or workspace path.");

            $this->assertDoesNotMatchRegularExpression('/\bgit (merge|push|worktree)\b/', $source,
                "{$relative} instructs a git merge, push or worktree.");

            if (preg_match_all('#https?://([a-z0-9.-]+)#i', $source, $m)) {
                foreach ($m[1] as $host) {
                    $hosts[strtolower($host)] = true;
                }
            }
        }

        $found = array_keys($hosts);
        sort($found);

        $this->assertSame($expected, $found,
            'The design skills reference a different set of external hosts than this test pins. '
            . 'New hosts: ' . implode(', ', array_diff($found, $expected)) . '. Gone: '
            . implode(', ', array_diff($expected, $found)) . '. Read what the new host is for, '
            . 'decide whether the owner wants a session pointed at it, then update this list and '
            . 'CLAUDE.md section 6.');
    }

    /**
     * NO CREDENTIAL, TOKEN OR PERSONAL CONFIGURATION IS COMMITTED UNDER .claude/ OR docs/tooling/.
     *
     * The manifest records THAT a tool needs a key; it must never record the key. This is a cheap
     * standing check on exactly the two directories this package added to.
     */
    public function test_no_credential_is_committed_in_the_tooling_configuration(): void
    {
        $files = array_merge(
            glob($this->root() . '/.claude/**/*.md') ?: [],
            glob($this->root() . '/.claude/*.md') ?: [],
            glob($this->root() . '/.claude/*.json') ?: [],
            glob($this->root() . '/docs/tooling/*.md') ?: []
        );

        $this->assertNotEmpty($files);

        // Shapes, not names: a real key, not the word "key". Each pattern is a provider's own
        // documented prefix, so a match is a literal credential rather than prose about one.
        $shapes = [
            '/sk-ant-[A-Za-z0-9_-]{20,}/' => 'an Anthropic API key',
            '/ctx7sk-[A-Za-z0-9_-]{16,}/' => 'a Context7 API key',
            '/gh[pousr]_[A-Za-z0-9]{30,}/' => 'a GitHub token',
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----/' => 'a private key',
        ];

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $relative = str_replace($this->root() . '/', '', $file);

            foreach ($shapes as $pattern => $what) {
                $this->assertSame(0, preg_match($pattern, $source),
                    "{$relative} contains what looks like {$what}. The manifest records THAT a "
                    . 'tool needs a credential; it must never contain one.');
            }
        }
    }

    /**
     * `/tenant-check` MUST NOT RESTATE THE SIZE OF THE KNOWN-OUTCOME SETS.
     *
     * It did, and it was wrong: "2 accepted failures and 17 accepted skips" against a manifest that
     * declared **0 and 1** by 2026-12-03. Nothing asserted it, which is the whole hazard -- the same
     * shape as the eleven docblocks that carried a stale model-caching figure and the per-phase
     * requirement totals that were wrong by 22 requirements. A duplicated figure is only safe if
     * something checks it, and the cheaper fix for a figure that has no reason to be duplicated is
     * to delete the copy and assert that it stays deleted.
     *
     * TWO HALVES, because either alone can pass for the wrong reason. The command must still POINT
     * at the manifest (otherwise "no figure" is satisfied by a file that says nothing at all), and
     * it must state no count of accepted failures or skips -- in digits or spelled out, since a
     * dangerous-spellings list is always short by the one nobody thought of and "two" evades
     * `\d+`.
     */
    public function test_the_tenant_check_command_reads_the_outcome_counts_rather_than_restating_them(): void
    {
        $relative = '.claude/commands/tenant-check.md';
        $source = (string) file_get_contents($this->root() . '/' . $relative);

        $this->assertNotSame('', $source, $relative . ' is empty.');

        // PREMISE: it still sends the reader to the manifest. Without this the assertion below is
        // satisfied by a command file that simply stopped mentioning the gate.
        $this->assertStringContainsString('.github/known-test-outcomes.json', $source,
            $relative . ' no longer names the manifest, so a reader has nowhere to read the '
            . 'accepted-outcome sets from. Point at the file instead of quoting its contents.');

        $numeral = '\d+|zero|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|'
            . 'thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty';

        /* `\b` IN FRONT OF THE ALTERNATION, because without it `none` matches `one` one character
           in and the whole pattern turns on text that is not a numeral at all. Found by this
           assertion firing on the very sentence that records why the figure was deleted -- the
           census-reads-its-own-prose trap arriving inside the fix for it. */
        $pattern = '/\b(?:' . $numeral . ')\s+(?:accepted|declared|expected|known)\s+'
            . '(?:test\s+)?(?:failure|skip)/i';

        $this->assertSame(0, preg_match($pattern, $source, $m),
            $relative . ' states a count of accepted failures or skips (' . ($m[0] ?? '') . '). '
            . 'That figure lives in .github/known-test-outcomes.json and drifts the moment a '
            . 'declared outcome is resolved; the command already carries a one-line `php -r` that '
            . 'reads it. Delete the copy -- do not update it.');

        // And the manifest's CURRENT figures must not appear as that prose either, which catches a
        // writer who "corrects" the copy instead of removing it.
        $manifest = json_decode(
            (string) file_get_contents($this->root() . '/.github/known-test-outcomes.json'),
            true
        );

        $this->assertIsArray($manifest['expected_failures'] ?? null,
            'The manifest no longer carries an `expected_failures` list, so this ratchet is '
            . 'measuring nothing. Re-point it at whatever replaced the key.');
        $this->assertIsArray($manifest['expected_skips'] ?? null,
            'The manifest no longer carries an `expected_skips` list.');
    }
}
