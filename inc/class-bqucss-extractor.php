<?php
defined('ABSPATH') || exit;

use BerqUsedCSS\Deps\voku\helper\HtmlDomParser;

/**
 * Works out which CSS rules a page uses. This is BerqWP's Remove Unused CSS engine.
 *
 * Every element of the page goes into an index, and a rule is kept when each part of its
 * selector exists on some element.
 */
class BQUCSS_Extractor {

    // url() with double quotes, single quotes or none. Unquoted addresses are read in runs,
    // one character at a time ran out of PCRE's stack on fonts embedded as base64.
    const CSS_URL_PATTERN = '/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s\\\\]*(?:\\\\.[^)\s\\\\]*)*))\s*\)/i';

    // Styles that only matter after an interaction, when the full CSS has loaded. Not when they're
    // inside parentheses, like :not(:hover), which also applies before any interaction.
    private const INTERACTION = [
        '/:focus(?!\))/',
        '/:hover(?!\))/',
    ];

    // Selectors that are always kept, scripts add these to the page
    private const KEEP = [
        '/\[.*\$.*=.*\]/',
        '/\.swiper-wrapper/',
        '/\.tns-/',
        '/\.visible/',
        '/img\.(?:emoji|wp-smiley)/',

        // Animation libraries
        '/^\.(?:animated|do-animate|bounce|fadeIn|flash|headShake|jello|lightSpeedIn|pulse|rollIn|rotateIn)/',
        '/^\.(?:rubberBand|shake|slideIn(?:Down|Left|Right|Up)|swing|tada|wobble|zoomIn)/',

        // Elementor and The Plus Addons
        '/\.elementor-motion-effects-element-type-background/',
        '/\.elementor-social-icon/',
        // Elementor's script adds this element and reads the screen size from its CSS
        '/#elementor-device-mode/',
        '/^\.elementor-screen-only/',
        '/^\.elementor-element:where/',
        '/^\.e-animation-(?:bob|bounce-in|bounce-out|buzz|float|grow|hang|pop|pulse|push|rotate|shrink|sink|skew|wobble)/',
        '/^\.plus-canvas-content-wrap/',

        // WooCommerce
        '/\.woocommerce-js/',

        // Divi
        '/\.et_pb_menu__logo img/',
        '/^\.et_pb_animation/',
        '/^\.et_animated/',
        '/^\.et_mobile_menu/',

        // Avada, Astra, Stackable, Ivory Search
        '/^\.awb-menu.collapse-enabled/',
        '/^\.collapse-enabled/',
        '/^\.ast-header-break-point/',
        '/^\.stk-video-background/',
        '/^\.stk-row/',
        '/^\.is-menu$/',
        '/^\.is-menu.is-dropdown/',

        // Newspaper, ThemeREX and other themes
        '/\.dtb-hamburger/',
        '/^\.td-js-loaded/',
        '/^\.lte-navwrapper-mobile/',
        '/^\.lte-navbar-items.navbar-mobile/',
        '/^\.navbar-mobile/',
        '/^\.theme-menu-mode-responsive/',
        '/^\.theme-menu-responsive-button/',
    ];

    // Classes scripts add, treated as present. A trailing * matches any ending.
    private const JS_CLASSES = [
        'js',
        'woocommerce-js',
        'woocommerce-product-gallery*',
        'ast-desktop',
        'ast-header-break-point',
    ];

    // Classes scripts add when something opens, only needed when the full CSS never loads
    private const STATE_CLASSES = [
        'active', 'open', 'opened', 'show', 'toggled', 'expanded', 'is-active', 'is-open', 'is-visible',
    ];

    public string $combine_css = '';
    public string $site_url    = '';
    public array  $js_classes  = self::JS_CLASSES;

    // Stylesheets of the page whose CSS was read, see link_key(). Only these are safe to hold back.
    public array $covered = [];

    // True when the used CSS is all the page will ever get ("Remove completely"). Then it also
    // keeps what the full CSS would bring later: hover, focus, print and states scripts add.
    private bool $standalone;

    private array  $force_exclude = [];
    private array  $force_include = self::KEEP;
    private array  $keyframes     = [];
    private array  $protected     = [];
    private array  $index         = [];
    private string $clean_html    = '';

    public function __construct(string $site_url, bool $standalone = false) {
        $this->site_url   = $site_url;
        $this->standalone = $standalone;

        if ($standalone) {
            $this->js_classes = array_merge($this->js_classes, self::STATE_CLASSES);
        } else {
            $this->force_exclude = self::INTERACTION;
        }
    }

    public function add_force_include(array $patterns): void {
        $this->force_include = array_merge($this->force_include, $patterns);
    }

    public function add_force_exclude(array $patterns): void {
        $this->force_exclude = array_merge($this->force_exclude, $patterns);
    }

    /**
     * The CSS the page uses. Throws when the page or its CSS can't be read, so a half read
     * page never ends up with half its CSS.
     */
    public function process_css(string $html): string {
        $this->clean_html = $this->clean_html($html);
        $this->index      = self::build_index($this->clean_html);

        $base_url          = self::getBaseUrl($this->site_url);
        $seen              = [];
        $used_css          = '';
        $used_fonts        = [];
        $used_font_weights = ['normal' => 1, '400' => 1];

        $dom = HtmlDomParser::str_get_html($html);

        foreach ($dom->find('style, link') as $node) {
            // CSS inside <noscript> only applies when JavaScript is off
            if (self::inside_noscript($node)) continue;

            $media    = '';
            $css_base = $base_url;

            if ($node->tag === 'style') {
                $css = '@media all { ' . $node->innertext . ' } ';
            } else {
                $onload = (string) $node->getAttribute('onload');
                if (!self::is_stylesheet_link((string) $node->getAttribute('rel'), $onload)) continue;

                // e.g. a print stylesheet, it never applies on a screen
                $media = self::effective_media((string) $node->getAttribute('media'), $onload);
                if (!self::applies_to_screen($media)) continue;

                $href = html_entity_decode(trim((string) $node->getAttribute('href')), ENT_QUOTES | ENT_HTML5);
                if ($href === '' || !self::is_valid_asset($href)) continue;

                // The same file can appear as a preload and a stylesheet
                $href = self::rel2abs($href, $base_url);
                if (isset($seen[$href])) continue;
                $seen[$href] = true;

                $css = $this->fetch($href);
                if ($css === false) continue;

                $this->covered[] = self::link_key($href);
                $css_base        = $href;
            }

            if (trim($css) === '') continue;

            $css = $this->absolute_urls($css, $css_base);

            if (!in_array(strtolower($media), ['', 'all', 'screen'], true)) {
                $css = "@media $media {{$css}}";
            }

            $this->combine_css .= $css;

            $css       = $this->minify_css($this->extract_used_css($css));
            $css       = self::replace('/@media[^{]+\{\s*\}/i', '', $css);
            $css       = self::replace('/@@+/', '', $css);
            $used_css .= $css;

            preg_match_all('/font-family\s*:\s*([^!;}]+)/', $css, $families);
            preg_match_all('/font-weight\s*:\s*([^!;}]+)/', $css, $weights);

            foreach ($families[1] as $family) {
                foreach (explode(',', $family) as $name) {
                    // Browsers match font names in any case
                    $used_fonts[strtolower(trim($name, " \t\n\r\0\x0B'\""))] = 1;
                }
            }
            foreach ($weights[1] as $weight) {
                $used_font_weights[trim($weight, " \t\n\r\0\x0B'\"")] = 1;
            }
        }

        $css = $used_css . $this->used_keyframes($used_css) . $this->used_font_faces($used_fonts, $used_font_weights);
        $css = self::swap_font_display($css);

        // Strings and url() are hidden while trimming so their content is never touched
        $css = $this->protect_strings($css);
        if (!$this->standalone) {
            $css = $this->remove_unused_variables($css, $html);
        }
        $css = $this->remove_empty_rules($css);
        $css = $this->minify_css($css, true);

        return strtr($css, $this->protected);
    }

    // -------------------------------------------------------------------------
    // Which stylesheets count
    // -------------------------------------------------------------------------

    /**
     * Whether a <link> applies CSS to the page. "alternate" stylesheets don't, and a preload
     * only does when its onload turns it into a stylesheet.
     */
    public static function is_stylesheet_link(string $rel, string $onload): bool {
        $rel = preg_split('/\s+/', strtolower(trim($rel)));

        if (in_array('alternate', $rel, true)) return false;
        if (in_array('stylesheet', $rel, true)) return true;

        $onload = html_entity_decode($onload, ENT_QUOTES | ENT_HTML5);

        return in_array('preload', $rel, true) && preg_match('/\.rel\s*=\s*[\'"]stylesheet[\'"]/i', $onload);
    }

    /**
     * The media a stylesheet ends up with. The async trick (media="print" with an onload that
     * switches it, e.g. this.media='all') counts as the switched value.
     */
    public static function effective_media(string $media, string $onload): string {
        $onload = html_entity_decode($onload, ENT_QUOTES | ENT_HTML5);

        if (preg_match('/\.media\s*=\s*[\'"]([^\'"]*)[\'"]/', $onload, $swapped)) {
            return trim($swapped[1]) ?: 'all';
        }

        return trim($media) ?: 'all';
    }

    /**
     * True when any of the comma separated media queries can match a screen at some size.
     */
    public static function applies_to_screen(string $media): bool {
        foreach (explode(',', strtolower($media)) as $query) {
            $query   = preg_replace('/^only\s+/', '', trim($query));
            $negated = strpos($query, 'not ') === 0;

            if ($negated) {
                $query = trim(substr($query, 4));
            }

            $type      = strpos($query, '(') === 0 ? 'all' : (preg_split('/\s+/', $query)[0] ?? '');
            $is_screen = in_array($type, ['all', 'screen'], true);

            // "not print" matches screens, "not screen and (max-width:600px)" can still match wide screens
            if ($negated ? (!$is_screen || strpos($query, '(') !== false) : $is_screen) {
                return true;
            }
        }

        return false;
    }

    /**
     * A stylesheet's address without its version, to recognise it on a later visit.
     */
    public static function link_key(string $href): string {
        return rtrim(preg_replace('/(?<=[?&])ver=[^&#]*&?/', '', $href), '?&');
    }

    private static function inside_noscript($node): bool {
        for ($parent = $node->parent(); $parent; $parent = $parent->parent()) {
            if ($parent->tag === 'noscript') return true;
        }
        return false;
    }

    // -------------------------------------------------------------------------
    // CSS asset caching (uses plugin's own external/ directory)
    // -------------------------------------------------------------------------

    private function get_external_cache_dir(): string {
        $path = BQUCSS_CACHE . 'external/';
        if (!is_dir($path)) wp_mkdir_p($path);
        return $path;
    }

    private function has_cache(string $url): bool {
        $file = $this->get_external_cache_dir() . md5($url) . '.gz';
        return is_file($file) && (int) @filemtime($file) > (time() - DAY_IN_SECONDS);
    }

    private function cache_asset(string $url, string $content): bool {
        $file = $this->get_external_cache_dir() . md5($url) . '.gz';
        return (bool) @file_put_contents($file, gzencode($content, 9), LOCK_EX);
    }

    private function cache_miss(string $url): bool {
        return $this->cache_asset($url, 'bqucss-404');
    }

    private function get_cache(string $url): string {
        $file = $this->get_external_cache_dir() . md5($url) . '.gz';
        return (string) gzdecode((string) @file_get_contents($file));
    }

    // -------------------------------------------------------------------------
    // Asset fetching
    // -------------------------------------------------------------------------

    private function fetch(string $url) {
        if ($this->is_self_hosted_url($url)) {
            // Only .css files. A link to /wp-config.php would put the database password in the page.
            $path = $this->url_to_path($url);
            if ($path && preg_match('/\.css$/i', $path) && is_file($path)) {
                return file_get_contents($path);
            }
            return false;
        }

        if ($this->has_cache($url)) {
            $css = $this->get_cache($url);
            return $css === 'bqucss-404' ? false : $css;
        }

        // Safe: refuses addresses inside the server's own network
        $response = wp_safe_remote_get($url, ['timeout' => 30]);
        $code     = (int) wp_remote_retrieve_response_code($response);

        if (is_wp_error($response) || $code < 200 || $code >= 400) {
            $this->cache_miss($url);
            return false;
        }

        $css = wp_remote_retrieve_body($response);

        preg_match_all('/@import\s+(?:url\s*\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)|[\'"]([^\'";]+)[\'"])/', $css, $imports);

        foreach (array_filter($imports[1]) as $import) {
            $import = self::rel2abs(trim($import), self::getBaseUrl($url));
            if (!self::is_valid_asset($import)) continue;

            $imported = $this->fetch($import);
            if ($imported !== false) {
                $css .= $this->absolute_urls($imported, $import);
            }
        }

        $this->cache_asset($url, $css);
        return $css;
    }

    // -------------------------------------------------------------------------
    // URL helpers
    // -------------------------------------------------------------------------

    private function absolute_urls(string $css, string $base): string {
        foreach (array_unique(self::extractUrlsFromCss($css)) as $url) {
            // url(#id) points at an SVG filter in the page itself
            if ($url === '' || $url[0] === '#' || !self::is_valid_asset($url)) continue;
            $css = $this->replace_url($url, self::rel2abs($url, $base), $css);
        }
        return $css;
    }

    private function replace_url(string $search, string $replace, string $content): string {
        return str_replace(
            ["'$search'", "\"$search\"", "($search)", " $search "],
            ["'$replace'", "\"$replace\"", "($replace)", " $replace "],
            $content
        );
    }

    private static function is_valid_asset(string $url): bool {
        return strpos($url, 'data:') === false;
    }

    public static function rel2abs(string $rel, string $base): string {
        if ($rel === '' || wp_parse_url($rel, PHP_URL_SCHEME)) {
            return $rel;
        }

        // A full address further in, e.g. "example.com/https://example.com/a.css", would be mangled below
        if (preg_match('#https?://#i', $rel)) {
            return $rel;
        }

        if (strpos($rel, '//') === 0) {
            return (wp_parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $rel;
        }

        if ($rel[0] === '#' || $rel[0] === '?') {
            return $base . $rel;
        }

        $parts = wp_parse_url($base);
        $host  = $parts['host'] ?? '';
        $port  = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path  = $rel[0] === '/' ? '' : preg_replace('#/[^/]*$#', '', $parts['path'] ?? '');

        $abs = "$host$port$path/$rel";
        $re  = ['#(/\.?/)#', '#/(?!\.\.)[^/]+/\.\./#'];
        for ($n = 1; $n > 0; $abs = preg_replace($re, '/', $abs, -1, $n));

        // Drop '..' that goes above the root, like browsers do
        $abs = preg_replace('#^([^/]*)(/\.\.)+(?=/|$)#', '$1', $abs);

        return ($parts['scheme'] ?? 'https') . '://' . $abs;
    }

    public static function getBaseUrl(string $fileUrl): string {
        $parsed = wp_parse_url($fileUrl);
        $scheme = isset($parsed['scheme']) ? $parsed['scheme'] . '://' : '';
        $port   = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $base   = preg_replace('/\/[^\/]+$/', '/', $parsed['path'] ?? '');
        return $scheme . ($parsed['host'] ?? '') . $port . $base;
    }

    public static function extractUrlsFromCss(string $css): array {
        $urls = [];
        preg_match_all(self::CSS_URL_PATTERN, $css, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            // Only one of the three groups is filled
            $unquoted = preg_replace('/\\\\(.)/', '$1', $match[3] ?? '');
            $urls[]   = trim(($match[1] ?? '') . ($match[2] ?? '') . $unquoted);
        }

        return $urls;
    }

    private function is_self_hosted_url(string $url): bool {
        if (strpos($url, '//') === false) return true;
        $site_host = wp_parse_url(site_url(), PHP_URL_HOST);
        $url_host  = wp_parse_url($url, PHP_URL_HOST);
        return $site_host && $url_host && strtolower($site_host) === strtolower($url_host);
    }

    private function url_to_path(string $url) {
        $url = preg_replace('/[?#].*$/', '', $url);

        $content_url = content_url();
        if (strpos($url, $content_url) === 0) {
            return str_replace($content_url, WP_CONTENT_DIR, $url);
        }
        $site_url = get_site_url();
        if (strpos($url, $site_url) === 0) {
            return realpath(str_replace($site_url, ABSPATH, $url));
        }
        return false;
    }

    // -------------------------------------------------------------------------
    // Fonts and animations
    // -------------------------------------------------------------------------

    /**
     * Text shows in a fallback font until the web font arrives, instead of staying invisible.
     */
    public static function swap_font_display(string $css): string {
        return self::replace_callback('/@font-face\s*\{([^}]*)\}/i', function (array $m): string {
            if (preg_match('/font-display\s*:\s*(swap|fallback|optional)\b/i', $m[1])) {
                return $m[0];
            }
            $rules = preg_replace('/font-display\s*:[^;}]*;?/i', '', $m[1]);
            return '@font-face{font-display:swap;' . ltrim($rules) . '}';
        }, $css);
    }

    private function used_font_faces(array $used_fonts, array $used_font_weights): string {
        // Browser defaults make b, strong, th and h1-h6 bold without any CSS saying so
        $used_font_weights['bold'] = 1;
        $used = '';

        preg_match_all('/@font-face\s*{[^}]*}/', $this->combine_css, $matches);

        foreach ($matches[0] as $font) {
            if (!preg_match('/font-family\s*:\s*([^;}]+)/', $font, $family)) continue;

            // font-weight is optional and defaults to normal, icon fonts often skip it
            $weight = preg_match('/font-weight\s*:\s*([^;}]+)/', $font, $m) ? trim($m[1], " \t\n\r\0\x0B'\"") : 'normal';
            $family = strtolower(trim($family[1], " \t\n\r\0\x0B'\""));

            if (isset($used_fonts[$family]) && self::is_font_weight_used($weight, $used_font_weights)) {
                $used .= $font;
            }
        }

        return $used;
    }

    // $face_weight can be one weight (700, bold) or a variable font range (100 900)
    private static function is_font_weight_used(string $face_weight, array $used_font_weights): bool {
        $to_number = function ($weight) {
            $weight = strtolower(trim((string) $weight));
            if ($weight === 'normal') return 400;
            if ($weight === 'bold') return 700;
            return is_numeric($weight) ? (float) $weight : null;
        };

        $range = array_map($to_number, preg_split('/\s+/', $face_weight));
        $min   = $range[0];
        $max   = $range[1] ?? $range[0];

        if ($min === null || $max === null) return true; // a weight we can't read, keep the font

        foreach (array_keys($used_font_weights) as $used) {
            $used = strtolower((string) $used);

            // Relative or computed weights could land on any face of the family
            if (in_array($used, ['bolder', 'lighter'], true) || strpos($used, 'var(') !== false) return true;

            $n = $to_number($used);
            if ($n !== null && $n >= $min && $n <= $max) return true;
        }

        return false;
    }

    /**
     * The @keyframes the used CSS refers to. extract_used_css() sets every block aside.
     */
    private function used_keyframes(string $used_css): string {
        preg_match_all('/animation(?:-name)?\s*:([^;}]+)/i', $used_css, $matches);

        $names = [];
        foreach ($matches[1] as $value) {
            foreach (preg_split('/[\s,]+/', $value) as $word) {
                $names[trim($word, '\'"')] = 1;
            }
        }

        $css = '';
        foreach ($this->keyframes as $name => $blocks) {
            // Without the full CSS, also those named in a variable or an inline style
            if (isset($names[$name])
                || ($this->standalone && (strpos($used_css, (string) $name) !== false || strpos($this->clean_html, (string) $name) !== false))
            ) {
                $css .= implode('', $blocks);
            }
        }

        return $css;
    }

    // -------------------------------------------------------------------------
    // The page's elements
    // -------------------------------------------------------------------------

    /**
     * The page without the parts that hold no elements: styles, scripts and comments.
     */
    private function clean_html(string $html): string {
        $dom = HtmlDomParser::str_get_html($html);

        // <noscript> first, then the rest is looked up again, so a tag that was inside one
        // is never touched after it's gone
        foreach ($dom->find('noscript') as $node) {
            $node->outertext = '';
        }
        $dom = HtmlDomParser::str_get_html((string) $dom);

        foreach ($dom->find('meta, style, script, link') as $node) {
            // Markup templates (e.g. type="text/template") are rendered into the page by scripts
            if ($node->tag === 'script' && preg_match('/template|html|tmpl/i', (string) $node->getAttribute('type'))) {
                continue;
            }
            $node->outertext = '';
        }

        return self::replace('/<!--.*?-->/s', '', (string) $dom);
    }

    /**
     * The page's elements with their tag, classes, id and attribute names, plus lookup tables
     * so a selector part finds its candidate elements quickly.
     */
    private static function build_index(string $html): array {
        $index = ['elements' => [], 'tag' => [], 'class' => [], 'id' => [], 'attr' => []];

        $found = preg_match_all('/<([a-zA-Z][\w:-]*)((?:[^>"\']++|"[^"]*"|\'[^\']*\')*+)>/', $html, $tags, PREG_SET_ORDER);
        if (!$found) {
            throw new RuntimeException('The page has no readable elements');
        }

        foreach ($tags as $i => $tag) {
            $el = ['tag' => strtolower($tag[1]), 'class' => [], 'id' => '', 'attr' => []];

            preg_match_all('/([^\s=\/"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+)))?/', $tag[2], $attrs, PREG_SET_ORDER);

            foreach ($attrs as $attr) {
                $name  = strtolower($attr[1]);
                $value = html_entity_decode(($attr[2] ?? '') . ($attr[3] ?? '') . ($attr[4] ?? ''), ENT_QUOTES);

                $el['attr'][$name]      = 1;
                $index['attr'][$name][] = $i;

                if ($name === 'class') {
                    foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $class) {
                        $el['class'][$class]      = 1;
                        $index['class'][$class][] = $i;
                    }
                }

                if ($name === 'id') {
                    $el['id']              = $value;
                    $index['id'][$value][] = $i;
                }
            }

            $index['tag'][$el['tag']][] = $i;
            $index['elements'][$i]      = $el;
        }

        return $index;
    }

    // -------------------------------------------------------------------------
    // Selector matching
    // -------------------------------------------------------------------------

    private function is_js_class(string $class): bool {
        foreach ($this->js_classes as $pattern) {
            if (substr($pattern, -1) === '*' ? strpos($class, substr($pattern, 0, -1)) === 0 : $class === $pattern) {
                return true;
            }
        }
        return false;
    }

    private function is_selector_used(string $selector): bool {
        if ($selector === '') return false;

        foreach ($this->force_exclude as $pattern) {
            if (preg_match($pattern, $selector)) return false;
        }

        if ($selector === ':root') return true;

        foreach ($this->force_include as $pattern) {
            if (preg_match($pattern, $selector)) return true;
        }

        // Attribute selectors: only the attribute name is checked, [type="a b"] becomes [type]
        $selector = preg_replace('/\[\s*([\w-]+)[^\]]*\]/', '[$1]', $selector);

        // Pseudo classes and elements are state, not structure. :not(...) etc. go with their contents.
        // (?1) recurses so any nesting depth works, ++ stops runaway backtracking.
        $selector = preg_replace('/(?<!\\\\):{1,2}[a-zA-Z-]+(\((?:[^()]++|(?1))*\))?/', '', (string) $selector);

        if ($selector === null) return true; // couldn't parse, keep the rule

        // Every part between combinators must exist on some element. How the parts are nested is
        // not checked, which keeps this on the safe side.
        foreach (preg_split('/\s*[>+~]\s*|\s+/', trim($selector)) as $compound) {
            if ($compound !== '' && $compound !== '*' && !$this->compound_exists($compound)) return false;
        }

        return true;
    }

    /**
     * Checks that one element has everything a compound selector asks for, e.g. a.btn.primary#cta
     */
    private function compound_exists(string $compound): bool {
        if (!preg_match('/^([a-zA-Z][\w-]*|\*)?((?:[.#](?:\\\\.|[\w-])+|\[[\w-]+\])*)$/', $compound, $m)) {
            return true; // syntax we don't parse, keep it
        }

        $tag     = $m[1] === '*' ? '' : strtolower($m[1]);
        $classes = $ids = $attrs = [];

        preg_match_all('/([.#])((?:\\\\.|[\w-])+)|\[([\w-]+)\]/', $m[2], $parts, PREG_SET_ORDER);

        foreach ($parts as $part) {
            if (!empty($part[3])) {
                $attrs[] = strtolower($part[3]);
                continue;
            }

            $name = preg_replace('/\\\\(.)/', '$1', $part[2]);

            if ($part[1] === '#') {
                $ids[] = $name;
            } elseif (!$this->is_js_class($name)) {
                $classes[] = $name;
            }
        }

        $candidates = [];
        foreach ($ids as $id)        $candidates[] = $this->index['id'][$id] ?? [];
        foreach ($classes as $class) $candidates[] = $this->index['class'][$class] ?? [];
        if ($tag !== '')             $candidates[] = $this->index['tag'][$tag] ?? [];
        foreach ($attrs as $attr)    $candidates[] = $this->index['attr'][$attr] ?? [];

        if (!$candidates) return true; // only classes scripts add

        // Without the full CSS one part is enough: .menu.sticky and body.modal-open match once
        // a script adds the class, and nothing else would bring their styles
        if ($this->standalone) return (bool) array_filter($candidates);

        // The first is the most specific, it has the fewest elements to check
        foreach ($candidates[0] as $i) {
            $el = $this->index['elements'][$i];

            if ($tag !== '' && $el['tag'] !== $tag) continue;
            foreach ($classes as $class) {
                if (!isset($el['class'][$class])) continue 2;
            }
            foreach ($ids as $id) {
                if ($el['id'] !== $id) continue 2;
            }
            foreach ($attrs as $attr) {
                if (!isset($el['attr'][$attr])) continue 2;
            }

            return true;
        }

        return false;
    }

    // -------------------------------------------------------------------------
    // CSS block extraction
    // -------------------------------------------------------------------------

    private function extract_used_css(string $css): string {
        $css = self::replace('/\/\*[\s\S]*?\*\//', '', $css);

        // used_font_faces() adds back the ones in use
        $css = self::replace('/@font-face\s*\{(?:[^{}]+|\{[^}]*\})*\}/is', '', $css);

        // used_keyframes() adds back the ones in use. Left in place, steps named from/to were
        // matched as tags and removed.
        $css = self::replace_callback('/@(?:-webkit-|-moz-|-o-)?keyframes\s+([^\s{]+)\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/i', function (array $m): string {
            $this->keyframes[trim($m[1], '\'"')][] = $m[0];
            return '';
        }, $css);

        // Print styles never affect the first render
        if (!$this->standalone) {
            $css = self::replace('/@media\s+print\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/i', '', $css);
        }

        $css = self::replace('/@charset\s+["\'][^"\']+["\']\s*;/i', '', $css);
        $css = self::replace('/@import\s+(?:url\s*\(\s*["\']?[^)]+["\']?\s*\)|["\'][^"\']+["\'])\s*[^;]*;?/i', '', $css);

        $css = self::replace('/[\'"]\s*}\s*[\'"]/', 'bwpclosingcurlybracket', $css);
        $css = self::replace('/[\'"]\s*{\s*[\'"]/', 'bwpopeningcurlybracket', $css);

        $css = self::replace_callback('/([^{}]+)\{([^{}]+)\}/', function (array $m): string {
            $block = trim($m[0]);
            if ($block[0] === '@') return $m[0];

            $used = array_filter($this->split_selector_by_comma($m[1]), [$this, 'is_selector_used']);

            // Space before the { stays, it can be text: content:"a { b }"
            return $used ? implode(', ', $used) . substr($m[1], strlen(rtrim($m[1]))) . '{' . $m[2] . '}' : '';
        }, $css);

        // Stray @ symbols before class, id or attribute selectors, left from removed blocks
        $css = self::replace('/@+(?=[.#\[])/i', '', $css);

        return str_replace(['bwpclosingcurlybracket', 'bwpopeningcurlybracket'], ['"}"', '"{"'], $css);
    }

    /**
     * Drops custom properties (--name: value) that nothing refers to, in the CSS or in the page's
     * inline styles. Repeats because removing one can leave another unused.
     */
    private function remove_unused_variables(string $css, string $html): string {
        preg_match_all('/var\(\s*(--[\w-]+)/', $html, $m);
        $html_refs = array_flip($m[1]);

        for ($pass = 0; $pass < 5; $pass++) {
            preg_match_all('/var\(\s*(--[\w-]+)/', $css, $m);
            $refs = $html_refs + array_flip($m[1]);

            // The ; after a variable is left in place, so the next variable is checked too
            $new_css = self::replace_callback('/([{;])\s*(--[\w-]+)\s*:[^;{}]*(?=[;}])/', function (array $d) use ($refs): string {
                return isset($refs[$d[2]]) ? $d[0] : $d[1];
            }, $css);

            if ($new_css === $css) break;
            $css = $new_css;
        }

        return $css;
    }

    private function remove_empty_rules(string $css): string {
        for ($pass = 0; $pass < 3; $pass++) {
            $css = self::replace('/[^{};]+\{[\s;]*\}/', '', $css);
        }
        return $css;
    }

    /**
     * Replaces quoted strings and url(...) with placeholders, so trimming can't change content
     * like "a, b" or data URIs that contain ";".
     */
    private function protect_strings(string $css): string {
        $this->protected = [];

        return self::replace_callback('/"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\'|url\([^)"\']*\)/s', function (array $m): string {
            $key = 'bwpstr' . count($this->protected) . 'x';
            $this->protected[$key] = $m[0];
            return $key;
        }, $css);
    }

    private function minify_css(string $css, bool $strings_protected = false): string {
        $css = self::replace('/\s+/', ' ', $css);

        // Not around : since "a :hover" differs from "a:hover". Only safe once strings are hidden.
        if ($strings_protected) {
            $css = self::replace('/\s*([{};,])\s*/', '$1', $css);
            $css = self::replace('/:\s+/', ':', $css);
            $css = self::replace('/\s+!important/i', '!important', $css);
            // "--x: ;" is an empty value, older browsers drop "--x:;" as an error
            $css = self::replace('/([{;]--[\w-]+:)(?=[;}])/', '$1 ', $css);
            $css = str_replace(';}', '}', $css);
        }

        return trim($css);
    }

    private function split_selector_by_comma(string $selector): array {
        $parts   = [];
        $current = '';
        $depth   = 0;

        foreach (str_split($selector) as $char) {
            if ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            if ($char === '(' || $char === '[') $depth++;
            if ($char === ')' || $char === ']') $depth--;
            $current .= $char;
        }
        $parts[] = trim($current);

        return array_filter($parts, 'strlen');
    }

    // preg_replace() returns null when PCRE gives up, which would silently empty the CSS

    private static function replace(string $pattern, string $with, string $subject): string {
        return self::checked(preg_replace($pattern, $with, $subject));
    }

    private static function replace_callback(string $pattern, callable $with, string $subject): string {
        return self::checked(preg_replace_callback($pattern, $with, $subject));
    }

    private static function checked($result): string {
        if ($result === null) {
            throw new RuntimeException('PCRE error ' . (int) preg_last_error());
        }
        return $result;
    }
}
