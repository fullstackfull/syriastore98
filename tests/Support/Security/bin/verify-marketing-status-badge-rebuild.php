#!/usr/bin/env php
<?php

/**
 * P1-SEC-98 -- THE TWO MARKETING `status` BADGES, DRIVEN WITHOUT A COMPOSER `vendor/`.
 * =================================================================================================
 *
 * PRECONDITIONS: php 8.1+ with `dom` and `libxml`. **No `vendor/`, no database, no application
 * boot.** Run from anywhere: `php tests/Support/Security/bin/verify-marketing-status-badge-rebuild.php`
 * Exit 0 on success; non-zero prints every disagreement.
 *
 * WHY THIS EXISTS, AND WHAT IT IS NOT
 * -------------------------------------------------------------------------------------------------
 * `tests/Feature/Security/MarketingListStatusCellEscapingTest` is the evidence for this finding: it
 * drives the real routes, with the module loaded by the production loader, and reads the cells the
 * merchant's browser is actually handed. THIS SCRIPT PROVES LESS AND IS NOT A SUBSTITUTE. It does
 * not boot Laravel, so it says nothing about the container binding, the route middleware, the plan
 * check, or what Yajra really escapes.
 *
 * What it does say, and why that is worth a script: it executes the **real closure bytes** of all
 * four classes -- the two vendored `dataTable()` methods and the two host subclasses that rebuild
 * them -- and compares them against each other. So it answers the one question a rebuild creates,
 * "has the host's copy of the module's badge drifted from the module's own?", in under a second and
 * in a container where `composer install` cannot complete. (Measured 2026-12-03: that container is
 * real -- `--prefer-dist` cannot authenticate here at all, and a `--prefer-source` install of this
 * tree takes the better part of an hour.)
 *
 * THE STUB'S FIDELITY IS DELIBERATELY IRRELEVANT TO THE ANSWER, which is the only way a harness
 * like this is honest. Yajra is replaced by a recorder that just keeps each closure and each
 * declared raw set. Every assertion below is **host versus vendored through the same recorder**, so
 * if the recorder is wrong about Yajra it is wrong about both sides identically and the comparison
 * still holds. Nothing here is compared against a hard-coded expectation of what Yajra does.
 */

namespace Illuminate\Database\Eloquent { class Builder {} }

namespace Yajra\DataTables {
    /** The recorder. It keeps what each `dataTable()` declares; it interprets nothing. */
    class EloquentDataTable
    {
        /** @var array<string, callable> */
        public array $columns = [];

        /** @var list<string> */
        public array $raw = [];

        public function __construct($query = null) {}

        public function addIndexColumn(): static { return $this; }

        public function editColumn(string $name, $closure): static { $this->columns[$name] = $closure; return $this; }

        public function addColumn(string $name, $closure): static { $this->columns[$name] = $closure; return $this; }

        public function rawColumns(array $columns): static { $this->raw = $columns; return $this; }
    }
}

namespace Yajra\DataTables\Html { class Builder {} class Column {} }

namespace Yajra\DataTables\Services {
    abstract class DataTable
    {
        public function html() {}

        public function getColumns(): array { return []; }

        protected function filename(): string { return ''; }
    }
}

namespace Illuminate\Http { class Request {} }

namespace Workdo\Marketing\app\Models {
    class AppointmentDeatail
    {
        public $id = 1;
        public $name = 'Ordinary Booker';
        public $status;

        public function __construct($status = null) { $this->status = $status; }
    }

    class MarketingContact
    {
        public $id = 1;
        public $name = 'Ordinary Caller';
        public $status;

        public function __construct($status = null) { $this->status = $status; }
    }
}

namespace {

/** Laravel's own escaper and view helper, which the closures call. */
function e($value, $doubleEncode = true)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', $doubleEncode);
}

function view($name, $data = [], $mergeData = []) { return '[view:' . $name . ']'; }

function buildDataTable(...$arguments) {}

function buildDataTableColumn(...$arguments) {}

$root = dirname(__DIR__, 4);

foreach ([
    '/packages/workdo/Marketing/src/DataTables/AppointmentDataTable.php',
    '/packages/workdo/Marketing/src/DataTables/MarketingContactDataTable.php',
    '/app/DataTables/SafeMarketingAppointmentData.php',
    '/app/DataTables/SafeMarketingContactData.php',
] as $file) {
    if (! is_file($root . $file)) {
        fwrite(STDERR, "PRECONDITION: {$file} is missing, so this script would measure nothing.\n");
        exit(2);
    }

    require $root . $file;
}

/**
 * A cell as a BROWSER reads it. A substring oracle cannot answer this cell: the badge the fix keeps
 * carries a raw `<`, a raw `>` and two raw `"` of its own, so "no raw tag delimiter" is false
 * against the correct answer. What tells "the data is escaped" from "the data is markup" is whether
 * the cell builds ONE element or two.
 *
 * @return array{0: list<string>, 1: string}
 */
function readCell(string $cell): array
{
    $document = new DOMDocument();

    $previous = libxml_use_internal_errors(true);
    $document->loadHTML(
        '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div>' . $cell . '</div></body></html>',
        LIBXML_NONET
    );
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $container = $document->getElementsByTagName('div')->item(0);
    $elements = [];

    foreach (iterator_to_array($container->getElementsByTagName('*')) as $element) {
        $elements[] = strtolower($element->nodeName);
    }

    return [$elements, $container->textContent];
}

$checks = 0;
$failures = [];

function check(string $what, bool $ok): void
{
    global $checks, $failures;

    $checks++;

    if (! $ok) {
        $failures[] = $what;
    }

    printf("  [%s] %s\n", $ok ? ' ok ' : 'FAIL', $what);
}

/*
 * The payloads. Both are chosen against `XSS::STRIPPED_SUBSTRINGS` (`&lt;`, `&gt;`, `javascript`,
 * `alert`), which `XSS::handle()` deletes with the CASE-SENSITIVE `str_replace()` after a
 * `htmlspecialchars_decode()`: the first spells none of the four in any case, the second spells
 * `ALERT`, which survives only because of the case-sensitivity recorded as `GAP-370`/`J43`.
 */
$payloads = [
    'a payload that spells none of the stripped needles' => '<img src=x onerror="prompt(1)">Contacted',
    'a payload that spells a stripped needle in another case' => '<svg onload="ALERT(1)">Contacted',
];

$lists = [
    'the appointment list' => [
        new \Workdo\Marketing\DataTables\AppointmentDataTable(),
        new \App\DataTables\SafeMarketingAppointmentData(),
        fn ($status) => new \Workdo\Marketing\app\Models\AppointmentDeatail($status),
    ],
    'the marketing contact list' => [
        new \Workdo\Marketing\DataTables\MarketingContactDataTable(),
        new \App\DataTables\SafeMarketingContactData(),
        fn ($status) => new \Workdo\Marketing\app\Models\MarketingContact($status),
    ],
];

$builder = new \Illuminate\Database\Eloquent\Builder();

foreach ($lists as $name => [$vendored, $host, $row]) {
    echo "\n", $name, "\n";

    $v = $vendored->dataTable($builder);
    $h = $host->dataTable($builder);

    /* THE REBUILD MUST NOT CHANGE WHAT YAJRA ESCAPES, nor which cells exist. Host against vendored. */
    check('the host declares the vendored raw-column set exactly: ' . json_encode($v->raw),
        $h->raw === $v->raw);
    check('the host declares the vendored column set exactly: ' . json_encode(array_keys($v->columns)),
        array_keys($h->columns) === array_keys($v->columns));

    /* THE MODULE'S OWN MARKUP, BYTE FOR BYTE, for an ordinary status -- both branches. */
    foreach (['pending', 'completed'] as $ordinary) {
        $before = ($v->columns['status'])($row($ordinary));
        $after = ($h->columns['status'])($row($ordinary));

        check("the `{$ordinary}` badge is byte-identical to the module's own", $before === $after);
    }

    /* THE FINDING AND THE FIX, through the same closures. */
    foreach ($payloads as $label => $payload) {
        [$beforeElements] = readCell(($v->columns['status'])($row($payload)));
        [$afterElements, $afterText] = readCell(($h->columns['status'])($row($payload)));

        check("the VENDORED cell builds the payload as an element, so there is something to fix ({$label}): "
            . json_encode($beforeElements), count($beforeElements) > 1);
        check("the HOST cell builds the module's one span and nothing else ({$label}): "
            . json_encode($afterElements), $afterElements === ['span']);
        check("the HOST cell still carries the status as TEXT, so the merchant can read it ({$label})",
            str_contains($afterText, ucfirst($payload)));
    }
}

printf("\n%d checks, %d failed\n", $checks, count($failures));

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAILED: {$failure}\n");
    }

    exit(1);
}

exit(0);

}
