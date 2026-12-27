<?php

use PHPUnit\Framework\TestCase;

/**
 * Remove Unused CSS reads the page's stylesheets to find the CSS it uses.
 * Stylesheets that never apply on screen must be left out, or their rules
 * end up inlined and can change how the page looks.
 */
class StylesheetsTest extends TestCase
{
    // ------------------------------------------------------------------
    // Which <link> tags are stylesheets
    // ------------------------------------------------------------------

    /**
     * @dataProvider links
     */
    public function test_which_links_are_stylesheets($rel, $onload, $is_stylesheet)
    {
        $this->assertSame($is_stylesheet, (bool) BQUCSS_Extractor::is_stylesheet_link($rel, $onload));
    }

    public function links()
    {
        return [
            'stylesheet'                          => ['stylesheet', '', true],
            'preload stylesheet'                  => ['preload stylesheet', '', true],
            // A theme's alternate style, the visitor has to pick it
            'alternate stylesheet'                => ['alternate stylesheet', '', false],
            // Only a download hint, it never applies by itself
            'plain preload'                       => ['preload', '', false],
            // The async trick: it becomes a stylesheet once loaded
            'preload switched by onload'          => ['preload', "this.onload=null;this.rel='stylesheet'", true],
            'preload switched, encoded quotes'    => ['preload', 'this.rel=&quot;stylesheet&quot;', true],
            'icon'                                => ['icon', '', false],
        ];
    }

    // ------------------------------------------------------------------
    // The media a stylesheet ends up with
    // ------------------------------------------------------------------

    /**
     * @dataProvider medias
     */
    public function test_effective_media($media, $onload, $expected)
    {
        $this->assertSame($expected, BQUCSS_Extractor::effective_media($media, $onload));
    }

    public function medias()
    {
        return [
            'no media means all'           => ['', '', 'all'],
            'media is kept'                => ['screen', '', 'screen'],
            // The async trick: media="print" switched to all on load
            'print switched to all'        => ['print', "this.media='all'", 'all'],
            'switched, onload=null first'  => ['print', "this.onload=null;this.media='all'", 'all'],
            'switched, encoded quotes'     => ['print', 'this.media=&#039;all&#039;;this.onload=null;', 'all'],
            'switched to a query'          => ['print', "this.media='(min-width: 768px)'", '(min-width: 768px)'],
        ];
    }

    /**
     * @dataProvider mediaQueries
     */
    public function test_which_media_applies_to_a_screen($media, $applies)
    {
        $this->assertSame($applies, BQUCSS_Extractor::applies_to_screen($media));
    }

    public function mediaQueries()
    {
        return [
            'all'                          => ['all', true],
            'screen'                       => ['screen', true],
            'only screen with a query'     => ['only screen and (max-width: 767px)', true],
            'just a query'                 => ['(min-width: 768px)', true],
            'print'                        => ['print', false],
            'print or speech'              => ['print, speech', false],
            'print or screen'              => ['print, screen', true],
            // "not print" means every other medium, screens included
            'not print'                    => ['not print', true],
            // Excludes narrow screens only, wide ones still match
            'not screen with a query'      => ['not screen and (max-width: 600px)', true],
            'not screen'                   => ['not screen', false],
        ];
    }

    // ------------------------------------------------------------------
    // The whole page
    // ------------------------------------------------------------------

    public function test_only_css_that_applies_on_screen_is_used()
    {
        // Arrange: the same element styled by every kind of tag, each with its own color
        bqucss_test_reset();
        $GLOBALS['bqucss_test_remote_files'] = [
            'https://cdn.test/main.css'      => '.box{color:green}',
            'https://cdn.test/preload.css'   => '.box{border-color:red}',
            'https://cdn.test/print.css'     => '.box{background:red}',
            'https://cdn.test/alternate.css' => '.box{outline-color:red}',
        ];
        $html = '<html><head>'
            . '<link rel="stylesheet" href="https://cdn.test/main.css">'
            . '<link rel="preload" as="style" href="https://cdn.test/preload.css">'
            . '<link rel="stylesheet" media="print" href="https://cdn.test/print.css">'
            . '<link rel="alternate stylesheet" href="https://cdn.test/alternate.css">'
            . '<noscript><style>.box{text-decoration:underline}</style></noscript>'
            . '</head><body><div class="box">hi</div></body></html>';

        // Act
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert
        $this->assertStringContainsString('color:green', $css);
        $this->assertStringNotContainsString('red', $css);
        $this->assertStringNotContainsString('underline', $css);
    }
}
