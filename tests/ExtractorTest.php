<?php

use PHPUnit\Framework\TestCase;

/**
 * Remove Unused CSS keeps only the CSS rules a page uses, so the first screen needs less CSS.
 * These tests check the main decision:
 * which rules are kept and which are dropped.
 *
 * Every test is a tiny page with its CSS in a <style> tag. A rule that should stay but is
 * dropped makes the page look broken until the visitor interacts. A rule that should go but
 * stays only makes the page a little slower.
 */
class ExtractorTest extends TestCase
{
    // ---- Classes, ids and tags ----

    public function test_a_rule_for_a_class_the_page_uses_is_kept()
    {
        // Arrange: a page with an element of class "box"
        $html = '<html><head><style>.box{color:red}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.box{color:red}', $css);
    }

    public function test_a_rule_for_a_missing_class_is_dropped()
    {
        // Arrange: the page has no element with class "ghost"
        $html = '<html><head><style>.ghost{color:red}</style></head><body><p>hi</p></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is gone
        $this->assertStringNotContainsString('.ghost', $css);
    }

    public function test_a_rule_for_an_id_the_page_uses_is_kept()
    {
        // Arrange: a page with an element whose id is "hero"
        $html = '<html><head><style>#hero{color:red}</style></head><body><div id="hero">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('#hero{color:red}', $css);
    }

    public function test_a_rule_for_a_tag_the_page_doesnt_have_is_dropped()
    {
        // Arrange: CSS for tables on a page without a table
        $html = '<html><head><style>table{color:red}p{color:blue}</style></head><body><p>hi</p></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the table rule is gone, the paragraph rule stays
        $this->assertStringNotContainsString('table{', $css);
        $this->assertStringContainsString('p{color:blue}', $css);
    }

    // ---- Combined selectors ----

    public function test_a_rule_for_an_element_inside_another_is_kept()
    {
        // Arrange: a link inside a menu
        $html = '<html><head><style>.menu a{color:red}</style></head><body><nav class="menu"><a href="/">Home</a></nav></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.menu a{color:red}', $css);
    }

    public function test_a_rule_is_dropped_when_one_part_of_it_is_missing()
    {
        // Arrange: the menu exists, but nothing has class "submenu"
        $html = '<html><head><style>.menu .submenu{color:red}</style></head><body><nav class="menu">hi</nav></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is gone
        $this->assertStringNotContainsString('.submenu', $css);
    }

    public function test_a_rule_for_two_classes_on_one_element_is_kept()
    {
        // Arrange: one element with both classes
        $html = '<html><head><style>.button.primary{color:red}</style></head><body><a class="button primary">Buy</a></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.button.primary{color:red}', $css);
    }

    public function test_a_rule_for_an_attribute_the_page_uses_is_kept()
    {
        // Arrange: an element with a data-open attribute
        $html = '<html><head><style>[data-open]{color:red}</style></head><body><div data-open="1">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('[data-open]{color:red}', $css);
    }

    public function test_a_list_of_selectors_is_kept_when_one_of_them_is_used()
    {
        // Arrange: only .b is on the page
        $html = '<html><head><style>.a,.b{color:red}</style></head><body><div class="b">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept for .b
        $this->assertStringContainsString('.b', $css);
        $this->assertStringContainsString('color:red', $css);
    }

    // ---- States and pseudo elements ----

    public function test_hover_styles_wait_for_the_full_css()
    {
        // Arrange: a hover style for a button that is on the page
        $html = '<html><head><style>.button{color:red}.button:hover{color:blue}</style></head><body><a class="button">Buy</a></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: on purpose, hovering only happens after an interaction, and the full CSS
        // loads on the first one. The normal style stays.
        $this->assertStringNotContainsString(':hover', $css);
        $this->assertStringContainsString('.button{color:red}', $css);
    }

    public function test_not_hover_styles_are_kept()
    {
        // Arrange: a style for when the card is NOT hovered, which applies right away
        $html = '<html><head><style>.card:not(:hover){opacity:.8}</style></head><body><div class="card">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: it's kept, the page needs it before any interaction
        $this->assertStringContainsString('.card:not(:hover)', $css);
    }

    public function test_before_and_after_content_is_kept()
    {
        // Arrange: an icon drawn with ::before on an element that is on the page
        $html = '<html><head><style>.icon::before{content:"x"}</style></head><body><i class="icon"></i></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.icon::before', $css);
    }

    public function test_a_not_selector_is_kept_when_the_element_is_there()
    {
        // Arrange: a box that isn't active
        $html = '<html><head><style>.box:not(.active){color:red}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.box:not(.active)', $css);
    }

    // ---- Classes scripts add ----

    public function test_a_rule_for_the_js_class_scripts_add_is_kept()
    {
        // Arrange: themes style ".js .menu" for when JavaScript runs. The page arrives without
        // the "js" class, a script adds it.
        $html = '<html><head><style>.js .menu{display:flex}</style></head><body><nav class="menu">hi</nav></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.js .menu{display:flex}', $css);
    }

    public function test_elementors_screen_size_rule_is_kept()
    {
        // Arrange: Elementor's script adds #elementor-device-mode and reads the screen size from
        // this rule. The page arrives without the element.
        $html = '<html><head><style>#elementor-device-mode:after{content:"desktop"}</style></head><body><p>hi</p></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('#elementor-device-mode:after{content:"desktop"}', $css);
    }

    // ---- Unusual class names ----

    public function test_an_escaped_class_name_is_matched()
    {
        // Arrange: Tailwind writes class="md:flex" as .md\:flex in CSS
        $html = '<html><head><style>.md\:flex{display:flex}</style></head><body><div class="md:flex">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept
        $this->assertStringContainsString('.md\:flex{display:flex}', $css);
    }

    // ---- At-rules ----

    public function test_media_queries_keep_only_their_used_rules()
    {
        // Arrange: a media query with one used and one unused rule
        $html = '<html><head><style>@media (max-width:600px){.box{color:red}.ghost{color:blue}}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the used rule stays inside its media query, the unused one is gone
        $this->assertMatchesRegularExpression('/@media \(max-width:600px\)\{[^}]*\.box\{color:red\}/', $css);
        $this->assertStringNotContainsString('.ghost', $css);
    }

    public function test_supports_blocks_keep_their_used_rules()
    {
        // Arrange: a rule inside @supports
        $html = '<html><head><style>@supports (display:grid){.grid{display:grid}}</style></head><body><div class="grid">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept, with its @supports around it
        $this->assertStringContainsString('@supports', $css);
        $this->assertStringContainsString('.grid{display:grid}', $css);
    }

    public function test_layer_blocks_keep_their_used_rules()
    {
        // Arrange: a rule inside @layer, newer themes use them
        $html = '<html><head><style>@layer base{.box{color:red}}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept, with its @layer around it
        $this->assertStringContainsString('@layer base', $css);
        $this->assertStringContainsString('.box{color:red}', $css);
    }

    public function test_container_queries_keep_their_used_rules()
    {
        // Arrange: a rule inside @container
        $html = '<html><head><style>@container (min-width:400px){.card{display:flex}}</style></head><body><div class="card">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the rule is kept, with its @container around it
        $this->assertStringContainsString('@container', $css);
        $this->assertStringContainsString('.card{display:flex}', $css);
    }

    // ---- Animations, variables and fonts ----

    public function test_an_animation_the_page_uses_is_kept()
    {
        // Arrange: .box uses the "spin" animation
        $html = '<html><head><style>.box{animation:spin 1s}@keyframes spin{to{transform:rotate(1turn)}}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the animation is kept
        $this->assertStringContainsString('@keyframes spin', $css);
    }

    public function test_an_animation_nothing_uses_is_dropped()
    {
        // Arrange: an animation no used rule refers to
        $html = '<html><head><style>.box{color:red}@keyframes unused{to{opacity:0}}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the animation is gone
        $this->assertStringNotContainsString('@keyframes unused', $css);
    }

    public function test_variables_the_used_css_needs_are_kept()
    {
        // Arrange: .box uses --brand, nothing uses --unused
        $html = '<html><head><style>:root{--brand:red;--unused:blue}.box{color:var(--brand)}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: --brand stays, --unused is gone
        $this->assertStringContainsString('--brand:red', $css);
        $this->assertStringNotContainsString('--unused', $css);
    }

    public function test_only_fonts_the_used_css_needs_are_kept()
    {
        // Arrange: two fonts, only "Used Font" is used by a rule on the page
        $html = '<html><head><style>'
            . '@font-face{font-family:"Used Font";src:url(/used.woff2)}'
            . '@font-face{font-family:"Other Font";src:url(/other.woff2)}'
            . '.box{font-family:"Used Font"}'
            . '</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: only the used font stays
        $this->assertStringContainsString('used.woff2', $css);
        $this->assertStringNotContainsString('other.woff2', $css);
    }

    /**
     * Browsers match font names in any case. titanpestpro.com's theme declares "oswald" and
     * its headings ask for "Oswald": the font was dropped, so headings used the fallback font
     * until the full CSS loaded on the first interaction.
     */
    public function test_a_font_is_kept_when_its_name_differs_in_case()
    {
        // Arrange: the @font-face says oswald, the rule says Oswald
        $html = '<html><head><style>'
            . '@font-face{font-family:oswald;src:url(/oswald.woff2)}'
            . 'h1{font-family:"Oswald",sans-serif}'
            . '</style></head><body><h1>hi</h1></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the font stays
        $this->assertStringContainsString('oswald.woff2', $css);
    }

    // ---- Tricky CSS ----

    public function test_braces_inside_text_dont_confuse_it()
    {
        // Arrange: CSS text that contains { and }
        $html = '<html><head><style>.quote::before{content:"a { b }"}.box{color:red}</style></head><body><div class="quote box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the text is kept as it was, and the rule after it too
        $this->assertStringContainsString('content:"a { b }"', $css);
        $this->assertStringContainsString('.box{color:red}', $css);
    }

    // Icon plugins like Iks Menu embed a whole font in their CSS, tens of kilobytes in quotes.
    // That used to overflow PHP's regex engine and empty the entire used CSS, so the page showed
    // with no styles until the first interaction. Found on a live site.
    public function test_a_large_embedded_font_doesnt_empty_the_used_css()
    {
        // Arrange: a page rule, and an icon font embedded as 40 KB of base64 the page uses
        $font = str_repeat('d09GRgABAAAAACAQAA8AAAAANfAAAQAAAAAAAAAA', 1000);
        $css = '.box{color:red}.icon{font-family:"Icons"}'
            . '@font-face{font-family:"Icons";src:url("data:application/octet-stream;base64,' . $font . '") format("woff")}';
        $html = '<html><head><style>' . $css . '</style></head><body><div class="box"><i class="icon"></i></div></body></html>';

        // Act: work out the used CSS
        $used = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the page's rules are there, and the font too
        $this->assertStringContainsString('.box{color:red}', $used);
        $this->assertStringContainsString($font, $used);
    }

    // The same with a font written as url(data:...) without quotes
    public function test_an_unquoted_large_embedded_font_doesnt_empty_the_used_css()
    {
        // Arrange: a page rule, and a 40 KB font in an unquoted url() the page uses
        $font = str_repeat('d09GRgABAAAAACAQAA8AAAAANfAAAQAAAAAAAAAA', 1000);
        $html = '<html><head><style>.box{color:red}.icon{font-family:Icons}@font-face{font-family:Icons;src:url(data:font/woff2;base64,' . $font . ')}</style></head>'
            . '<body><div class="box"><i class="icon"></i></div></body></html>';

        // Act: work out the used CSS
        $used = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the page's rule is there
        $this->assertStringContainsString('.box{color:red}', $used);
    }

    public function test_comments_are_removed()
    {
        // Arrange: CSS with a comment
        $html = '<html><head><style>/* header styles */.box{color:red}</style></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: the comment is gone, the rule stays
        $this->assertStringNotContainsString('header styles', $css);
        $this->assertStringContainsString('.box{color:red}', $css);
    }

    public function test_css_inside_noscript_is_left_out()
    {
        // Arrange: a style that only applies when JavaScript is off
        $html = '<html><head><noscript><style>.box{color:red}</style></noscript></head><body><div class="box">hi</div></body></html>';

        // Act: work out the used CSS
        $css = (new BQUCSS_Extractor('https://site.test'))->process_css($html);

        // Assert: it's not in the used CSS, visitors have JavaScript
        $this->assertStringNotContainsString('color:red', $css);
    }
}
