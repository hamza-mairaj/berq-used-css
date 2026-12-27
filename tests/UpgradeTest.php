<?php

use PHPUnit\Framework\TestCase;

/**
 * Sites update from older versions. Their settings must stay, and CSS made by the old engine
 * must be replaced without a page ever losing its styles.
 */
class UpgradeTest extends TestCase
{
    const URL = 'https://site.test/page/';

    protected function setUp(): void
    {
        bqucss_test_reset();
    }

    // Versions before 1.1.0 only stored the CSS, as md5(url).css.gz
    private function store_like_1_0_19(): void
    {
        wp_mkdir_p(BQUCSS_CACHE);
        file_put_contents(BQUCSS_CACHE . md5(self::URL) . '.css.gz', gzencode('.old{color:red}'));
    }

    public function test_css_from_an_older_version_is_deleted()
    {
        $this->store_like_1_0_19();

        bqucss_maybe_upgrade();

        $this->assertFalse((new BQUCSS_Storage())->has(self::URL));
        $this->assertSame(BQUCSS_VERSION, get_option('bqucss_version'));
    }

    public function test_it_only_happens_once()
    {
        bqucss_maybe_upgrade();
        (new BQUCSS_Storage())->store(self::URL, '.new{color:red}');

        bqucss_maybe_upgrade();

        $this->assertTrue((new BQUCSS_Storage())->has(self::URL));
    }

    public function test_settings_are_not_changed()
    {
        update_option('bqucss_stylesheet_mode', 'remove');
        update_option('bqucss_exclude_selectors', ['.keep-out']);

        bqucss_maybe_upgrade();
        bqucss_activate();

        $this->assertSame('remove', get_option('bqucss_stylesheet_mode'));
        $this->assertSame(['.keep-out'], get_option('bqucss_exclude_selectors'));
    }

    // Old CSS says nothing about which stylesheets it covers, so none are taken away
    public function test_a_page_with_old_css_keeps_its_stylesheets()
    {
        $this->store_like_1_0_19();
        update_option('bqucss_stylesheet_mode', 'remove');
        $link = '<link rel="stylesheet" href="https://site.test/a.css">';
        $page = "<html><head><style id='bqucss-used-css-inline-css'>.old{}</style>$link</head><body>" . str_repeat('Hello ', 50) . '</body></html>';

        $this->assertStringContainsString($link, (new BQUCSS_Output())->process_buffer($page));
    }
}
