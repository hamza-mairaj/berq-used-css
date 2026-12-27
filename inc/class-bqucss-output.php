<?php
defined('ABSPATH') || exit;

class BQUCSS_Output {

    // The id WordPress gives the inline style of the bqucss-used-css handle
    private const USED_CSS_ID = 'bqucss-used-css-inline-css';

    // Finds <link> and <style> tags. Comments, noscript, scripts and the like match first as a
    // whole, so tags written inside them are never touched.
    private const TAGS = '~<!--.*?-->|<(noscript|script|template|textarea)\b.*?</\1\s*>|<link\b(?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>|<style\b[^>]*>.*?</style\s*>~is';

    // Stylesheets that always load normally, as in BerqWP
    private const NEVER_HELD_BACK = [
        '/plugins/stackable-ultimate-gutenberg-blocks-premium/dist/frontend_blocks.css',
        '/plugins/stackable-v3-rc1/dist/frontend_blocks.css',
        '/plugins/stackable-v3-rc1/dist/frontend_blocks_responsive.css',
        '/public/css/ivory-search.min.css',
    ];

    private bool   $buffer_started = false;
    private string $lock_file;
    private int    $lock_timeout = 120;

    public function __construct() {
        $this->lock_file = BQUCSS_CACHE . '.lock';

        add_action('wp_enqueue_scripts',  [$this, 'maybe_enqueue_used_css'], 5);
        add_action('template_redirect',   [$this, 'maybe_generate_used_css'], 1);
        add_action('template_redirect',   [$this, 'maybe_start_buffer'], 2);
        add_action('shutdown',            [$this, 'close_buffer'], 0);
    }

    public function maybe_enqueue_used_css(): void {
        if (!$this->should_process()) return;

        $url     = $this->get_current_url();
        $storage = new BQUCSS_Storage();
        if (!$storage->has($url)) return;

        $used_css = $storage->get($url);
        if (empty($used_css)) return;

        wp_register_style('bqucss-used-css', false, [], BQUCSS_VERSION); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
        wp_enqueue_style('bqucss-used-css');
        // Only "</style" can end the style tag. Stripping all tags also ate valid CSS, like
        // @media (width<600px) and SVG images inside url().
        wp_add_inline_style('bqucss-used-css', str_ireplace('</style', '<\/style', $used_css));
    }

    public function maybe_start_buffer(): void {
        if (!$this->should_process()) return;
        $this->buffer_started = true;
        ob_start([$this, 'process_buffer']);
    }

    public function close_buffer(): void {
        if ($this->buffer_started && ob_get_level() > 0) {
            ob_end_flush();
            $this->buffer_started = false;
        }
    }

    public function maybe_generate_used_css(): void {
        if (!$this->should_process()) return;
        $url     = $this->get_current_url();
        $storage = new BQUCSS_Storage();
        if (!$storage->has($url)) {
            $this->generate_used_css($url);
        }
    }

    private function generate_used_css(string $url): void {
        if (!$this->acquire_lock()) return;

        try {
            $processor = new BQUCSS_Processor();
            if ($processor->process($url)) {
                do_action('bqucss_used_css_stored', $url);
            }
        } catch (\Throwable $e) {
            // Swallow — next visit will simply retry generation.
        } finally {
            $this->release_lock();
        }
    }

    // -------------------------------------------------------------------------
    // Lock management
    // -------------------------------------------------------------------------

    private function acquire_lock(): bool {
        if (!is_dir(BQUCSS_CACHE)) wp_mkdir_p(BQUCSS_CACHE);

        if (file_exists($this->lock_file)) {
            $mtime = (int) @filemtime($this->lock_file);
            if ($mtime > (time() - $this->lock_timeout)) {
                return false; // Lock is fresh — another request is generating.
            }
            wp_delete_file($this->lock_file); // Stale lock — remove
        }

        return (bool) @file_put_contents($this->lock_file, time(), LOCK_EX);
    }

    private function release_lock(): void {
        if (file_exists($this->lock_file)) {
            wp_delete_file($this->lock_file);
        }
    }

    public function process_buffer(string $buffer): string {
        if (strlen($buffer) < 255) return $buffer;
        if (strpos($buffer, '</html>') === false) return $buffer;

        $url     = $this->get_current_url();
        $storage = new BQUCSS_Storage();

        if (!$storage->has($url)) {
            // Generation was skipped (excluded URL, failed, or lock contention) — serve page unmodified.
            return $buffer;
        }

        // The page was printed without its used CSS, e.g. another visit generated it just now.
        // Its stylesheets must stay.
        if (strpos($buffer, self::USED_CSS_ID) === false) return $buffer;

        try {
            $buffer = $this->used_css_first($buffer);
            return $this->apply_stylesheet_mode($buffer, $storage->get_covered($url));
        } catch (\Throwable $e) {
            return $buffer;
        }
    }

    // -------------------------------------------------------------------------
    // Stylesheet mode application
    // -------------------------------------------------------------------------

    /**
     * Moves the used CSS in front of the page's first stylesheet. After one, its rules would win
     * over that stylesheet's equally specific ones, like the style of an opened menu.
     */
    private function used_css_first(string $buffer): string {
        if (!preg_match_all(self::TAGS, $buffer, $tags, PREG_OFFSET_CAPTURE)) return $buffer;

        $first = null;
        foreach ($tags[0] as [$tag, $offset]) {
            if (strpos(substr($tag, 0, 200), self::USED_CSS_ID) !== false) {
                if ($first === null) return $buffer;

                $buffer = substr_replace($buffer, '', $offset, strlen($tag));
                return substr_replace($buffer, $tag, $first, 0);
            }
            if ($first === null && $this->is_css_tag($tag)) {
                $first = $offset;
            }
        }

        return $buffer;
    }

    private function apply_stylesheet_mode(string $buffer, array $covered): string {
        $mode = get_option('bqucss_stylesheet_mode', 'immediate');
        if ($mode !== 'defer' && $mode !== 'remove') return $buffer;

        $base   = BQUCSS_Extractor::getBaseUrl((string) get_option('home'));
        $result = preg_replace_callback(self::TAGS, function (array $m) use ($mode, $covered, $base): string {
            $tag = $m[0];
            if (!$this->is_css_tag($tag) || !$this->can_hold_back($tag, $covered, $base)) return $tag;
            if ($mode === 'remove') return '';
            return stripos($tag, '<style') === 0 ? $this->defer_style_tag($tag) : $this->defer_link_tag($tag);
        }, $buffer);

        if ($result === null) return $buffer;
        if ($mode === 'remove') return $result;

        $end = strripos($result, '</body>');
        if ($end === false) $end = strripos($result, '</html>');

        return substr_replace($result, $this->get_defer_css_script(), $end, 0);
    }

    /**
     * Whether a tag matched by TAGS is a style or stylesheet that applies on screens.
     */
    private function is_css_tag(string $tag): bool {
        if (stripos($tag, '<style') === 0) {
            $open_tag = substr($tag, 0, strpos($tag, '>'));
            return in_array(strtolower($this->get_attr($open_tag, 'type')), ['', 'text/css'], true);
        }

        $onload = $this->get_attr($tag, 'onload');

        return stripos($tag, '<link') === 0
            && BQUCSS_Extractor::is_stylesheet_link($this->get_attr($tag, 'rel'), $onload)
            && BQUCSS_Extractor::applies_to_screen(BQUCSS_Extractor::effective_media($this->get_attr($tag, 'media'), $onload));
    }

    /**
     * A stylesheet is only held back when the used CSS was made from it. One that couldn't be
     * read, or that wasn't on the page back then, loads normally.
     */
    private function can_hold_back(string $tag, array $covered, string $base): bool {
        $open_tag = substr($tag, 0, strpos($tag, '>') + 1);
        if (strpos($open_tag, 'data-bqucss') !== false || strpos($open_tag, self::USED_CSS_ID) !== false) return false;
        if (stripos($tag, '<style') === 0) return true;

        $href = $this->get_attr($tag, 'href');
        foreach (self::NEVER_HELD_BACK as $path) {
            if (strpos($href, $path) !== false) return false;
        }

        return in_array(BQUCSS_Extractor::link_key(BQUCSS_Extractor::rel2abs($href, $base)), $covered, true);
    }

    private function defer_style_tag(string $tag): string {
        $end      = strpos($tag, '>');
        $open_tag = $this->remove_attr(substr($tag, 0, $end), 'type');
        return substr_replace($open_tag, '<style type="text/bqucss-style"', 0, 6) . substr($tag, $end);
    }

    private function defer_link_tag(string $tag): string {
        $onload = $this->get_attr($tag, 'onload');
        $media  = BQUCSS_Extractor::effective_media($this->get_attr($tag, 'media'), $onload);
        $href   = $this->get_attr($tag, 'href');

        foreach (['href', 'rel', 'media', 'as'] as $name) {
            $tag = $this->remove_attr($tag, $name);
        }

        // The async trick switches rel or media on load, the script below does that now
        if (preg_match('/\.(?:rel|media)\s*=/', $onload)) {
            $tag = $this->remove_attr($tag, 'onload');
        }

        return substr_replace(
            $tag,
            // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- rewrites a tag WordPress already printed
            sprintf('<link rel="stylesheet" media="%s" data-bqucss-href="%s"', esc_attr($media), esc_attr($href)),
            0,
            5
        );
    }

    private const ATTR = '~(?<=[\s"\'])%s\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i';

    private function get_attr(string $tag, string $name): string {
        if (!preg_match(sprintf(self::ATTR, $name), $tag, $m)) return '';
        return trim(html_entity_decode(end($m), ENT_QUOTES | ENT_HTML5));
    }

    private function remove_attr(string $tag, string $name): string {
        return (string) preg_replace(sprintf(self::ATTR, $name), '', $tag, 1);
    }

    /**
     * Loads the held back stylesheets on the first interaction and applies them all in one frame.
     * One by one, the page would show with only part of its CSS and shift.
     */
    private function get_defer_css_script(): string {
        return '<script id="bqucss-defer-css">' .
            '(function(){' .
            'var started=false,events=["click","scroll","keydown","mousemove","touchstart"];' .
            'function load(){' .
                'if(started)return;started=true;' .
                'events.forEach(function(e){window.removeEventListener(e,load);});' .
                'var links=document.querySelectorAll("link[data-bqucss-href]"),pending=links.length;' .
                'function apply(){' .
                    'links.forEach(function(el){el.media=el.getAttribute("data-bqucss-media");});' .
                    'document.querySelectorAll("style[type=\'text/bqucss-style\']").forEach(function(el){el.type="text/css";});' .
                '}' .
                'function done(){if(--pending===0)apply();}' .
                'links.forEach(function(el){' .
                    'el.setAttribute("data-bqucss-media",el.getAttribute("media")||"all");' .
                    'el.media="print";' . // download without applying
                    'el.addEventListener("load",done,{once:true});' .
                    'el.addEventListener("error",done,{once:true});' .
                    'el.setAttribute("href",el.getAttribute("data-bqucss-href"));' .
                    'el.removeAttribute("data-bqucss-href");' .
                '});' .
                'if(!pending)apply();' .
            '}' .
            'events.forEach(function(e){window.addEventListener(e,load,{once:true,passive:true});});' .
            '})();' .
            '</script>';
    }

    // -------------------------------------------------------------------------
    // Guard / URL helpers
    // -------------------------------------------------------------------------

    public function should_process(): bool {
        if (is_admin()) return false;
        if (is_user_logged_in()) return false;
        if (defined('DOING_AJAX') && DOING_AJAX) return false;
        if (defined('REST_REQUEST') && REST_REQUEST) return false;
        if (defined('DOING_CRON') && DOING_CRON) return false;
        if (defined('WP_CLI') && WP_CLI) return false;

        // is_feed / is_404 require the query to be set up — check safely
        if (function_exists('is_feed') && is_feed()) return false;
        if (function_exists('is_404') && is_404()) return false;

        if (!empty($_SERVER['QUERY_STRING'])) return false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- boolean check only, value not used

        $url = $this->get_current_url();
        if (!$this->is_pretty_url($url)) return false;

        $excludes = get_option('bqucss_exclude_urls', []);
        foreach ($excludes as $excl) {
            $excl = trim($excl);
            if (empty($excl)) continue;
            if (substr($excl, -1) === '*') {
                if (strpos($url, rtrim($excl, '*')) !== false) return false;
            } elseif (rtrim($url, '/') === rtrim($excl, '/')) {
                return false;
            }
        }

        return (bool) apply_filters('bqucss_should_process', true, $url);
    }

    private function is_pretty_url(string $url): bool {
        $path = wp_parse_url($url, PHP_URL_PATH) ?? '/';
        if (preg_match('/\.[a-zA-Z0-9]{1,10}$/', $path)) {
            return (bool) preg_match('/\.html$/i', $path);
        }
        return true;
    }

    public function get_current_url(): string {
        $forwarded = isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_PROTO'])) : '';
        $proto     = (is_ssl() || $forwarded === 'https') ? 'https://' : 'http://';
        $host      = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
        $path      = strtok(isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/', '?');
        return $proto . $host . $path;
    }
}
