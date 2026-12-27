<?php

use PHPUnit\Framework\TestCase;

/**
 * How the plugin reads the page's stylesheets, and which ones it notes as covered. Only a
 * covered stylesheet is held back later, so one that couldn't be read keeps working.
 */
class ReadingCssTest extends TestCase
{
    protected function setUp(): void
    {
        bqucss_test_reset();
    }

    private function extractor_for(string $link, string $body = '<div class="box"></div>'): array
    {
        $extractor = new BQUCSS_Extractor('https://site.test');
        $css       = $extractor->process_css("<html><head>$link</head><body>$body</body></html>");

        return [$extractor, $css];
    }

    public function test_the_sites_own_stylesheet_is_read_from_disk()
    {
        file_put_contents(WP_CONTENT_DIR . '/style.css', '.box{color:red}');

        [$extractor, $css] = $this->extractor_for('<link rel="stylesheet" href="https://site.test/wp-content/style.css?ver=1.2">');

        $this->assertStringContainsString('.box{color:red}', $css);
        $this->assertSame(['https://site.test/wp-content/style.css'], $extractor->covered);
    }

    // A stylesheet link to /wp-config.php used to put the database password in the page
    public function test_a_php_file_is_never_read()
    {
        file_put_contents(WP_CONTENT_DIR . '/config.php', '.box{color:secret}');

        [$extractor, $css] = $this->extractor_for('<link rel="stylesheet" href="https://site.test/wp-content/config.php?file=a.css">');

        $this->assertStringNotContainsString('secret', $css);
        $this->assertSame([], $extractor->covered);
    }

    public function test_a_failed_download_is_not_covered()
    {
        [$extractor] = $this->extractor_for('<link rel="stylesheet" href="https://cdn.test/missing.css">');

        $this->assertSame([], $extractor->covered);
    }

    // WordPress writes & as &#038; in stylesheet links
    public function test_an_encoded_address_is_downloaded()
    {
        $GLOBALS['bqucss_test_remote_files']['https://fonts.test/css?family=A&display=swap'] = '.box{color:red}';

        [$extractor, $css] = $this->extractor_for("<link rel='stylesheet' href='https://fonts.test/css?family=A&#038;display=swap'>");

        $this->assertStringContainsString('.box{color:red}', $css);
        $this->assertSame(['https://fonts.test/css?family=A&display=swap'], $extractor->covered);
    }

    // The used CSS sits in the page, so "../img/a.png" would point to the wrong folder
    public function test_image_addresses_are_made_absolute()
    {
        $GLOBALS['bqucss_test_remote_files']['https://cdn.test/css/a.css'] = '.box{background:url(../img/a.png)}';

        [, $css] = $this->extractor_for('<link rel="stylesheet" href="https://cdn.test/css/a.css">');

        $this->assertStringContainsString('url(https://cdn.test/img/a.png)', $css);
    }

    // url(#blur) is an SVG filter inside the page, an address in front of it breaks it
    public function test_a_link_to_an_svg_filter_is_left_alone()
    {
        [, $css] = $this->extractor_for('<style>.box{filter:url(#blur)}</style>');

        $this->assertStringContainsString('filter:url(#blur)', $css);
    }

    // Tailwind depends on these, older browsers read "--x:;" as an error
    public function test_an_empty_variable_keeps_its_space()
    {
        [, $css] = $this->extractor_for('<style>.box{--x: ;color:var(--x)}</style>');

        $this->assertStringContainsString('--x: ;', $css);
    }

    /**
     * @dataProvider addresses
     */
    public function test_relative_addresses(string $relative, string $expected)
    {
        $this->assertSame($expected, BQUCSS_Extractor::rel2abs($relative, 'https://site.test:8080/a/b/style.css'));
    }

    public function addresses(): array
    {
        return [
            'same folder'        => ['img.png', 'https://site.test:8080/a/b/img.png'],
            'one folder up'      => ['../img.png', 'https://site.test:8080/a/img.png'],
            'above the root'     => ['../../../img.png', 'https://site.test:8080/img.png'],
            'from the root'      => ['/img.png', 'https://site.test:8080/img.png'],
            'without a scheme'   => ['//cdn.test/img.png', 'https://cdn.test/img.png'],
            'already absolute'   => ['http://cdn.test/img.png', 'http://cdn.test/img.png'],
            'empty'              => ['', ''],
        ];
    }
}
