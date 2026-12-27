<?php
defined('ABSPATH') || exit;

class BQUCSS_Storage {

    private string $cache_dir;

    public function __construct() {
        $this->cache_dir = BQUCSS_CACHE;
        if (!is_dir($this->cache_dir)) wp_mkdir_p($this->cache_dir);
    }

    /**
     * $covered lists the stylesheets the CSS was made from, see BQUCSS_Extractor::$covered.
     */
    public function store(string $page_url, string $css, array $covered = []): bool {
        $path = $this->get_path($page_url);
        @file_put_contents($this->get_covered_path($page_url), wp_json_encode($covered), LOCK_EX);
        return (bool) @file_put_contents($path, gzencode($css, 6), LOCK_EX);
    }

    public function get(string $page_url): string {
        $path = $this->get_path($page_url);
        if (!is_file($path)) return '';
        $raw = @file_get_contents($path);
        return $raw !== false ? (string) gzdecode($raw) : '';
    }

    public function get_covered(string $page_url): array {
        $path = $this->get_covered_path($page_url);
        return is_file($path) ? (array) json_decode((string) @file_get_contents($path), true) : [];
    }

    public function has(string $page_url): bool {
        $path = $this->get_path($page_url);
        return is_file($path) && filesize($path) > 0;
    }

    public function delete(string $page_url): void {
        $path = $this->get_path($page_url);
        if (is_file($path)) wp_delete_file($path);

        $covered = $this->get_covered_path($page_url);
        if (is_file($covered)) wp_delete_file($covered);
    }

    public function flush_all(): void {
        foreach (['*.css.gz', '*.links.json'] as $pattern) {
            foreach (glob($this->cache_dir . $pattern) ?: [] as $file) {
                wp_delete_file($file);
            }
        }
    }

    public function count(): int {
        return count(glob($this->cache_dir . '*.css.gz') ?: []);
    }

    private function get_path(string $page_url): string {
        return $this->cache_dir . md5($page_url) . '.css.gz';
    }

    private function get_covered_path(string $page_url): string {
        return $this->cache_dir . md5($page_url) . '.links.json';
    }
}
