<?php

use PHPUnit\Framework\TestCase;

/**
 * With "Remove completely" the original stylesheets never load, so the used CSS is all the page
 * gets. It must also keep what the other modes leave to the full CSS: hover, print, and the
 * styles of things scripts open. Dropping those breaks menus and popups for good.
 */
class RemoveCompletelyTest extends TestCase
{
    private function used_css(string $css, string $body): string
    {
        $html = '<html><head><style>' . $css . '</style></head><body>' . $body . '</body></html>';

        // true: the used CSS stands on its own
        return (new BQUCSS_Extractor('https://site.test', true))->process_css($html);
    }

    public function test_hover_styles_are_kept()
    {
        $css = $this->used_css('.menu:hover .sub{display:block}', '<nav class="menu"><ul class="sub"></ul></nav>');

        $this->assertStringContainsString('.menu:hover .sub{display:block}', $css);
    }

    public function test_focus_styles_are_kept()
    {
        $css = $this->used_css('input:focus{outline:1px solid}', '<input type="text">');

        $this->assertStringContainsString('input:focus{outline:1px solid}', $css);
    }

    public function test_print_styles_are_kept()
    {
        $css = $this->used_css('@media print{.menu{display:none}}', '<nav class="menu"></nav>');

        $this->assertStringContainsString('@media print{.menu{display:none}}', $css);
    }

    // A script adds "modal-open" to <body> when a popup opens
    public function test_a_class_a_script_adds_to_an_element_is_kept()
    {
        $css = $this->used_css('body.modal-open{overflow:hidden}', '<p>hi</p>');

        $this->assertStringContainsString('body.modal-open{overflow:hidden}', $css);
    }

    public function test_common_open_and_active_classes_are_kept()
    {
        $css = $this->used_css('.is-open .sub{display:block}', '<ul class="sub"></ul>');

        $this->assertStringContainsString('.is-open .sub{display:block}', $css);
    }

    // Scripts and inline styles can read them
    public function test_variables_are_kept()
    {
        $css = $this->used_css(':root{--speed:300}', '<p>hi</p>');

        $this->assertStringContainsString('--speed:300', $css);
    }

    public function test_an_animation_named_in_an_inline_style_is_kept()
    {
        $css = $this->used_css('@keyframes spin{to{opacity:0}}', '<p style="animation:spin 1s">hi</p>');

        $this->assertStringContainsString('@keyframes spin', $css);
    }

    public function test_unused_rules_are_still_dropped()
    {
        $css = $this->used_css('.ghost{color:red}.box{color:blue}', '<div class="box"></div>');

        $this->assertStringNotContainsString('.ghost', $css);
    }
}
