<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * R06 -- two things `public/js/custom.js` does on every panel page.
 *
 * Both table libraries were started on the lists that the server fills, so orders, coupons, customers and roles had two
 * search boxes, two page-size menus and two rows of sort arrows. And a control with only an icon in it had no name.
 */
class TablesAndIconButtonsInTheSharedScriptTest extends TestCase
{
    private function script(): string
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/custom.js');

        return (string) preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $source);
    }

    public function test_a_table_that_already_has_its_controls_is_left_alone(): void
    {
        $script = $this->script();

        $this->assertSame(1, preg_match_all('~\$\(["\']\.dataTable["\']\)~', $script), 'The one place that looks for the static tables.');
        $this->assertMatchesRegularExpression('~\$\("\.dataTable"\)\.filter\(function \(\) \{\s*return !\(\$\.fn\.dataTable && \$\.fn\.dataTable\.isDataTable\(this\)\);~', $script);
    }

    public function test_icon_controls_and_search_boxes_get_a_name_now_and_whenever_the_page_changes(): void
    {
        $script = $this->script();

        $this->assertStringContainsString("'.dataTable-input, .dataTables_filter input'", $script);
        $this->assertStringContainsString("attr('data-bs-original-title')", $script);
        $this->assertStringContainsString("on('init.dt draw.dt shown.bs.modal ajaxComplete'", $script);
        $this->assertGreaterThanOrEqual(3, substr_count($script, 'ssNameControls'));
    }
}
