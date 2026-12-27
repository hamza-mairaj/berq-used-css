<?php

use PHPUnit\Framework\TestCase;

/**
 * What happens to the page's stylesheets once its used CSS is ready. Each test gives the plugin
 * a finished page and checks the page visitors get.
 */
class DeliveryTest extends TestCase
{
    const URL      = 'https://site.test/page/';
    const USED_CSS = "<style id='bqucss-used-css-inline-css'>.box{color:red}</style>";
    const LINK     = "<link rel='stylesheet' href='https://site.test/a.css?ver=1' media='all' />";

    protected function setUp(): void
    {
        bqucss_test_reset();

        // The used CSS was made from a.css
        (new BQUCSS_Storage())->store(self::URL, '.box{color:red}', ['https://site.test/a.css']);
    }

    private function deliver(string $mode, string $head, string $body = ''): string
    {
        update_option('bqucss_stylesheet_mode', $mode);

        // Pages under 255 characters are never touched, so the page gets some text
        $page = "<html><head>$head</head><body>$body<p>" . str_repeat('Hello ', 50) . '</p></body></html>';

        return (new BQUCSS_Output())->process_buffer($page);
    }

    // ---- Load immediately ----

    public function test_immediate_keeps_the_stylesheets()
    {
        $page = $this->deliver('immediate', self::USED_CSS . self::LINK);

        $this->assertStringContainsString(self::USED_CSS . self::LINK, $page);
    }

    // After the theme's stylesheet, the used CSS would win over the style of an opened menu
    public function test_the_used_css_goes_before_the_first_stylesheet()
    {
        $page = $this->deliver('immediate', '<title>Hi</title>' . self::LINK . self::USED_CSS);

        $this->assertStringContainsString('<title>Hi</title>' . self::USED_CSS . self::LINK, $page);
    }

    // Inside a comment the used CSS would do nothing
    public function test_the_used_css_is_never_moved_into_a_comment()
    {
        $comment = '<!--[if lt IE 9]>' . self::LINK . '<![endif]-->';

        $page = $this->deliver('immediate', $comment . self::LINK . self::USED_CSS);

        $this->assertStringContainsString($comment . self::USED_CSS . self::LINK, $page);
    }

    // ---- Load after interaction ----

    public function test_defer_holds_a_stylesheet_back()
    {
        $page = $this->deliver('defer', self::USED_CSS . self::LINK);

        $this->assertStringContainsString('data-bqucss-href="https://site.test/a.css?ver=1"', $page);
        $this->assertStringNotContainsString(" href='https://site.test/a.css", $page);
    }

    public function test_defer_holds_inline_styles_back_where_they_are()
    {
        $page = $this->deliver('defer', self::USED_CSS . "<style id='x'>.b{}</style>");

        $this->assertStringContainsString("<style type=\"text/bqucss-style\" id='x'>.b{}</style>", $page);
    }

    public function test_defer_keeps_the_used_css_active()
    {
        $page = $this->deliver('defer', self::USED_CSS . self::LINK);

        $this->assertStringContainsString(self::USED_CSS, $page);
    }

    // media="print" with an onload is a trick to load CSS without blocking, it ends up as "all"
    public function test_defer_resolves_the_async_trick()
    {
        $page = $this->deliver('defer', self::USED_CSS . '<link rel="stylesheet" href="/a.css" media="print" onload="this.media=\'all\'">');

        $this->assertStringContainsString('<link rel="stylesheet" media="all" data-bqucss-href="/a.css"', $page);
        $this->assertStringNotContainsString('onload', $page);
    }

    public function test_the_loader_goes_before_the_last_closing_body_tag()
    {
        $script = '<script>var html = "</body>";</script>';

        $page = $this->deliver('defer', self::USED_CSS . self::LINK, $script);

        $this->assertStringContainsString($script, $page);
        $this->assertStringEndsWith('})();</script></body></html>', $page);
    }

    // ---- Remove completely ----

    public function test_remove_takes_stylesheets_and_inline_styles_out()
    {
        $page = $this->deliver('remove', self::USED_CSS . self::LINK . '<style>.b{}</style>');

        $this->assertStringContainsString('<head>' . self::USED_CSS . '</head>', $page);
    }

    // ---- What is never held back, in both modes ----

    /**
     * @dataProvider untouchedTags
     */
    public function test_a_tag_is_left_alone(string $tag)
    {
        $this->assertStringContainsString($tag, $this->deliver('defer', self::USED_CSS . $tag));
        $this->assertStringContainsString($tag, $this->deliver('remove', self::USED_CSS . $tag));
    }

    public function untouchedTags(): array
    {
        return [
            // The used CSS has nothing from it, without it the page would miss styles
            'a stylesheet that could not be read' => ['<link rel="stylesheet" href="https://site.test/unread.css">'],
            'a print stylesheet'                  => ['<link rel="stylesheet" href="https://site.test/a.css" media="print">'],
            'an icon'                             => ['<link rel="icon" href="https://site.test/a.css">'],
            'CSS for visitors without JavaScript' => ['<noscript>' . self::LINK . '<style>.b{}</style></noscript>'],
            'a style written inside a script'     => ['<script>var css = "<style>.b{}</style>";</script>'],
            'a commented out stylesheet'          => ['<!-- ' . self::LINK . ' -->'],
        ];
    }

    // Ivory Search shows its form with its own stylesheet, BerqWP never holds it back either
    public function test_a_stylesheet_that_must_load_normally_is_left_alone()
    {
        $href = 'https://site.test/wp-content/plugins/add-search-to-menu/public/css/ivory-search.min.css';
        (new BQUCSS_Storage())->store(self::URL, '.box{color:red}', [$href]);

        $page = $this->deliver('remove', self::USED_CSS . '<link rel="stylesheet" href="' . $href . '">');

        $this->assertStringContainsString($href, $page);
    }

    // Another visit can finish the used CSS after this page was printed without it. Removing the
    // stylesheets then would show a page with no styles at all.
    public function test_a_page_printed_without_its_used_css_is_untouched()
    {
        $page = $this->deliver('remove', self::LINK);

        $this->assertStringContainsString('<head>' . self::LINK . '</head>', $page);
    }

    // ---- Printing the used CSS ----

    // Removing every "<" used to cut the CSS off at "width<600px"
    public function test_css_with_a_less_than_sign_is_printed_whole()
    {
        $css = '@media (width<600px){.box{color:red}}.b{color:blue}';
        (new BQUCSS_Storage())->store(self::URL, $css);

        (new BQUCSS_Output())->maybe_enqueue_used_css();

        $this->assertSame($css, $GLOBALS['bqucss_test_inline_css']);
    }

    public function test_css_cannot_close_the_style_tag()
    {
        (new BQUCSS_Storage())->store(self::URL, '.a{content:"</style><script>"}');

        (new BQUCSS_Output())->maybe_enqueue_used_css();

        $this->assertStringNotContainsString('</style', $GLOBALS['bqucss_test_inline_css']);
    }
}
