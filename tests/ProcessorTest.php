<?php

use PHPUnit\Framework\TestCase;

/**
 * Makes a page's used CSS from start to finish with the settings applied, and stores it.
 */
class ProcessorTest extends TestCase
{
    const URL = 'https://site.test/page/';

    protected function setUp(): void
    {
        bqucss_test_reset();
    }

    private function process(string $css): string
    {
        $GLOBALS['bqucss_test_remote_files'][self::URL] =
            '<html><head><style>' . $css . '</style></head><body><a class="a b">hi</a></body></html>';

        (new BQUCSS_Processor())->process(self::URL);

        return (new BQUCSS_Storage())->get(self::URL);
    }

    public function test_the_used_css_is_stored()
    {
        $this->assertStringContainsString('.a{color:red}', $this->process('.a{color:red}'));
    }

    public function test_hover_is_kept_only_when_the_stylesheets_are_removed()
    {
        update_option('bqucss_stylesheet_mode', 'defer');
        $this->assertStringNotContainsString(':hover', $this->process('.a{color:red}.a:hover{color:blue}'));

        update_option('bqucss_stylesheet_mode', 'remove');
        $this->assertStringContainsString('.a:hover{color:blue}', $this->process('.a{color:red}.a:hover{color:blue}'));
    }

    public function test_excluded_selectors_are_left_out()
    {
        update_option('bqucss_exclude_selectors', ['.b']);

        $this->assertStringNotContainsString('.b', $this->process('.a{color:red}.b{color:blue}'));
    }

    // Selector lists used to be stored as ".a, .b", patterns written for that still work
    public function test_an_excluded_list_with_a_space_still_matches()
    {
        update_option('bqucss_exclude_selectors', ['.a, .b']);

        $this->assertStringNotContainsString('color:blue', $this->process('a{color:red}.a,.b{color:blue}'));
    }

    public function test_fonts_can_be_removed()
    {
        update_option('bqucss_remove_font_faces', 1);

        $css = $this->process('@font-face{font-family:X;src:url(/x.woff2)}.a{font-family:X}');

        $this->assertStringNotContainsString('@font-face', $css);
    }

    public function test_a_page_that_cannot_be_fetched_stores_nothing()
    {
        $this->assertFalse((new BQUCSS_Processor())->process(self::URL));
        $this->assertFalse((new BQUCSS_Storage())->has(self::URL));
    }

    public function test_clearing_leaves_no_files_behind()
    {
        $this->process('.a{color:red}');

        (new BQUCSS_Storage())->flush_all();

        $this->assertSame([], array_filter(glob(BQUCSS_CACHE . '*'), 'is_file'));
    }
}
