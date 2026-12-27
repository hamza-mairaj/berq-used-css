<?php
/**
 * Runs the plugin's classes without WordPress. The few WordPress functions they call are
 * replaced below by small stand-ins that read from $GLOBALS, so a test can set them up.
 */

define('ABSPATH', sys_get_temp_dir() . '/bqucss-tests-' . getmypid() . '/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('DAY_IN_SECONDS', 86400);

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Deletes the test files and settings, called before each test that uses them
function bqucss_test_reset(): void {
    if (is_dir(ABSPATH)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
    }
    wp_mkdir_p(WP_CONTENT_DIR);

    $GLOBALS['bqucss_test_options']      = ['home' => 'https://site.test'];
    $GLOBALS['bqucss_test_remote_files'] = [];
    $GLOBALS['bqucss_test_actions']      = [];
    $GLOBALS['bqucss_test_inline_css']   = '';
    $_SERVER['HTTP_HOST']                = 'site.test';
    $_SERVER['HTTPS']                    = 'on';
    $_SERVER['REQUEST_URI']              = '/page/';
}

// ---- Settings and hooks ----

function get_option($name, $default = false) { return $GLOBALS['bqucss_test_options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['bqucss_test_options'][$name] = $value; return true; }
function add_option($name, $value = '', $deprecated = '', $autoload = null) { return update_option($name, $value); }
function delete_option($name) { unset($GLOBALS['bqucss_test_options'][$name]); return true; }
function apply_filters($hook, $value) { return $value; }
function add_action(...$args) {}
function add_filter(...$args) {}
function do_action($hook, ...$args) { $GLOBALS['bqucss_test_actions'][] = $hook; }
function register_activation_hook(...$args) {}
function register_deactivation_hook(...$args) {}

// ---- The site ----

function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'https://site.test/wp-content/plugins/berq-used-css/'; }
function plugin_basename($file) { return 'berq-used-css/berq-used-css.php'; }
function site_url() { return 'https://site.test'; }
function get_site_url() { return 'https://site.test'; }
function content_url() { return 'https://site.test/wp-content'; }
function is_admin() { return false; }
function is_ssl() { return true; }
function is_user_logged_in() { return false; }
function wp_register_style(...$args) {}
function wp_enqueue_style(...$args) {}
function wp_add_inline_style($handle, $css) { $GLOBALS['bqucss_test_inline_css'] = $css; }

// ---- Text and files ----

function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_json_encode($data) { return json_encode($data); }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return $value; }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function wp_mkdir_p($path) { return is_dir($path) || mkdir($path, 0777, true); }
function wp_delete_file($path) { @unlink($path); }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }

// ---- Downloads: answered from $GLOBALS['bqucss_test_remote_files'], anything else is a 404 ----

function wp_remote_get($url, $args = []) {
    $body = $GLOBALS['bqucss_test_remote_files'][preg_replace('/\?bqucss_bypass=\d+/', '', $url)] ?? null;
    return ['code' => $body === null ? 404 : 200, 'body' => (string) $body];
}
function wp_safe_remote_get($url, $args = []) { return wp_remote_get($url, $args); }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_wp_error($thing) { return false; }

require_once dirname(__DIR__) . '/berq-used-css.php';

bqucss_test_reset();
register_shutdown_function(function () {
    bqucss_test_reset();
    rmdir(WP_CONTENT_DIR);
    rmdir(ABSPATH);
});
