<?php

/**
 * GAP-392 -- WHICH CHARACTERS REALLY SEPARATE A TAG NAME FROM AN EVENT-HANDLER ATTRIBUTE, MEASURED
 * IN A BROWSER RATHER THAN READ OFF THE SPECIFICATION.
 *
 * `App\Support\Theme\ThemeSettingValidator::REFUSED_IN_FREE_TEXT` refuses an inline event handler in
 * a free-text theme setting, and its separator was PCRE `\s`. The question this answers is not "what
 * does the HTML standard say" but "what does a browser build", because the browser is what the 71
 * raw-print storefront sites hand the value to. Reading the standard is how you choose the
 * candidates; running them is how you learn which ones matter.
 *
 * Precondition (stated, not assumed): `node` on the PATH with the `playwright` package and its
 * Chromium (`require('playwright')` has to resolve; the pre-installed one in the cloud container
 * does). It starts a local headless Chromium, builds every candidate inside `about:blank`, and
 * aborts every network request the page makes inside the browser. It contacts no host and must not
 * be pointed at one. No value here reaches a real page, a real database or a real store.
 *
 *   php tests/Support/Security/bin/verify-attribute-separators-in-chromium.php
 *
 * WHAT IT PRINTS. One row per candidate: whether the BROWSER gave the element a live `onerror`
 * handler, and what the validator's rule -- the live constant, read out of the class, not a copy --
 * says about the same string. The row that matters is `fires=yes rule=admits`: that is a spelling
 * the browser executes and the rule lets through. The run FAILS (exit 1) if any such row exists.
 *
 * WHY THE DETECTOR IS "HAS A HANDLER" AND NOT "RAN SOMETHING". A handler that fires needs the image
 * to fail to load, and this page has no network, so "did it run" would measure the network stub
 * rather than the parse. `el.onerror instanceof Function` asks the DOM the exact question the rule
 * is about: did the tokenizer treat the characters before `on...` as a separator and create the
 * event-handler content attribute. THE DETECTOR CAN FAIL: the controls below include a spelling
 * that must NOT produce a handler (a letter in the separator position, which makes the tag name
 * longer instead), and the run stops if a control reads the wrong way -- a probe whose detector
 * cannot say "no" proves nothing when it says "no".
 */

require __DIR__ . '/../../../../vendor/autoload.php';

use App\Support\Theme\ThemeSettingValidator;

$probe = shell_exec('node -e "require(\'playwright\'); console.log(\'ok\')" 2>&1');

if (trim((string) $probe) !== 'ok') {
    fwrite(STDERR, "REFUSING: `node` with the `playwright` package is not available here:\n{$probe}\n");
    exit(2);
}

/*
 * THE CANDIDATES, AS WHOLE STRINGS RATHER THAN A TEMPLATE AND A CHARACTER.
 *
 * The first version of this file WAS a template plus a separator character, and the browser refuted
 * two of its expectations on the first run -- which is the reason the file exists and the reason the
 * candidates are now spelled out. `<img src=q/onerror=f(1)>` does NOT carry an event handler: the
 * attribute-value-unquoted state ends on whitespace or `>` and NOT on a solidus, so the whole of
 * `q/onerror=f(1)` is the value of `src`. Position matters as much as the character, and a template
 * hid the position.
 *
 * So each row is the markup, and `expected` is what the BROWSER is expected to build. A row whose
 * expectation and measurement disagree stops the run: it means this file's model of the tokenizer is
 * wrong, and a probe with a wrong model cannot be read in either direction.
 *
 * The positions covered: after the tag name, after a QUOTED attribute value, after a valueless
 * attribute, and after an UNQUOTED attribute value (the one that is not a separator). The controls
 * at the end are characters that look like separators and are not.
 */
$rows = [
    ['name' => 'space after a value',      'markup' => '<img src=q onerror=f(1)>',    'expected' => true],
    ['name' => 'tab after a value',        'markup' => "<img src=q\tonerror=f(1)>",   'expected' => true],
    ['name' => 'line feed after a value',  'markup' => "<img src=q\nonerror=f(1)>",   'expected' => true],
    ['name' => 'CR after a value',         'markup' => "<img src=q\ronerror=f(1)>",   'expected' => true],
    ['name' => 'form feed after a value',  'markup' => "<img src=q\fonerror=f(1)>",   'expected' => true],

    ['name' => 'solidus after tag name',   'markup' => '<img/onerror=f(1)>',          'expected' => true],
    ['name' => 'two solidi after tag',     'markup' => '<img//onerror=f(1)>',         'expected' => true],
    ['name' => 'solidus then space',       'markup' => '<img/ onerror=f(1)>',         'expected' => true],
    ['name' => 'space then solidus',       'markup' => '<img /onerror=f(1)>',         'expected' => true],
    ['name' => 'solidus after "value"',    'markup' => '<img src="q"/onerror=f(1)>',  'expected' => true],
    ['name' => "solidus after 'value'",    'markup' => "<img src='q'/onerror=f(1)>",  'expected' => true],
    ['name' => 'solidus after bare attr',  'markup' => '<img hidden/onerror=f(1)>',   'expected' => true],
    ['name' => 'solidus, all capitals',    'markup' => '<IMG/ONERROR=f(1)>',          'expected' => true],
    ['name' => 'solidus, spaced equals',   'markup' => '<img/onerror =f(1)>',          'expected' => true],

    // NOT separators. Each is in the table because it looks like one.
    ['name' => 'solidus after bare value', 'markup' => '<img src=q/onerror=f(1)>',    'expected' => false],
    ['name' => 'vertical tab',             'markup' => "<img src=q\x0Bonerror=f(1)>", 'expected' => false],
    ['name' => 'NUL',                      'markup' => "<img src=q\x00onerror=f(1)>", 'expected' => false],
    ['name' => 'a letter (no separator)',  'markup' => '<imgonerror=f(1)>',           'expected' => false],
    ['name' => 'comma',                    'markup' => '<img src=q,onerror=f(1)>',    'expected' => false],
];

$payload = json_encode(array_map(static fn (array $r) => $r['markup'], $rows), JSON_UNESCAPED_SLASHES);

$script = <<<'JS'
const { chromium } = require('playwright');

(async () => {
    const markup = JSON.parse(process.argv[2]);
    const browser = await chromium.launch({ args: ['--disable-gpu'] });
    const page = await browser.newPage();

    // No value here may reach a network: every request the page makes is aborted inside the browser.
    await page.route('**/*', route => route.abort());
    await page.goto('about:blank');

    const out = [];

    for (const html of markup) {
        const result = await page.evaluate((h) => {
            const host = document.createElement('div');
            host.innerHTML = h;
            const el = host.querySelector('*');
            return {
                tag: el ? el.tagName.toLowerCase() : null,
                attributes: el ? Array.from(el.attributes).map(a => a.name) : [],
                handler: !!(el && typeof el.onerror === 'function'),
            };
        }, html);

        out.push(result);
    }

    await browser.close();
    process.stdout.write(JSON.stringify(out));
})().catch((e) => { process.stderr.write(String(e)); process.exit(3); });
JS;

$tmp = tempnam(sys_get_temp_dir(), 'sep') . '.cjs';
file_put_contents($tmp, $script);

$command = escapeshellarg('node') . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($payload) . ' 2>&1';
$raw = shell_exec($command);
@unlink($tmp);

$measured = json_decode((string) $raw, true);

if (! is_array($measured) || count($measured) !== count($rows)) {
    fwrite(STDERR, "The browser probe did not return one result per candidate:\n" . substr((string) $raw, 0, 800) . "\n");
    exit(3);
}

/*
 * THE RULE, READ OUT OF THE CLASS. The pattern is taken from the live constant rather than copied
 * here, for the reason `App\Http\Middleware\XSS::STRIPPED_SUBSTRINGS` exists as a constant: a copy
 * would keep reading "refused" after the rule changed.
 */
$reflection = new ReflectionClass(ThemeSettingValidator::class);
$table = $reflection->getConstant('REFUSED_IN_FREE_TEXT');
$handlerRule = null;

foreach ($table as $pattern => $why) {
    if (str_contains($why, 'inline event handler')) {
        $handlerRule = $pattern;
    }
}

if ($handlerRule === null) {
    fwrite(STDERR, "The event-handler rule is no longer in REFUSED_IN_FREE_TEXT; this script measures nothing.\n");
    exit(2);
}

printf("rule under test: %s\n\n", $handlerRule);
printf("%-24s  %-18s  %-10s  %-10s  %s\n", 'CANDIDATE', 'BROWSER TAG', 'FIRES', 'RULE', 'ATTRIBUTES');

$controlFailures = [];
$admittedAndLive = [];

foreach ($rows as $i => $row) {
    $browser = $measured[$i];
    $fires = (bool) $browser['handler'];
    $refused = preg_match($handlerRule, $row['markup']) === 1;

    printf("%-24s  %-18s  %-10s  %-10s  %s\n",
        $row['name'],
        (string) ($browser['tag'] ?? '(none)'),
        $fires ? 'yes' : 'no',
        $refused ? 'REFUSES' : 'admits',
        implode(',', $browser['attributes']));

    if ($fires !== $row['expected']) {
        $controlFailures[] = $row['name'] . ': expected handler=' . var_export($row['expected'], true)
            . ', browser said ' . var_export($fires, true);
    }

    if ($fires && ! $refused) {
        $admittedAndLive[] = $row['name'];
    }
}

echo "\n";

if ($controlFailures !== []) {
    fwrite(STDERR, "THE PROBE DISAGREES WITH ITS OWN EXPECTATIONS, so neither its yes nor its no can be trusted:\n  "
        . implode("\n  ", $controlFailures) . "\n");
    exit(4);
}

if ($admittedAndLive !== []) {
    fwrite(STDERR, 'SEPARATOR SPELLINGS THE BROWSER EXECUTES AND THE RULE ADMITS: '
        . implode(', ', $admittedAndLive) . "\n");
    exit(1);
}

echo "Every separator spelling this browser treats as one is refused by the rule, and every "
    . "spelling it does not is left alone.\n";
exit(0);
