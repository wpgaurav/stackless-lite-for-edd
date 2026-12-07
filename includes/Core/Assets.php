<?php

namespace StacklessEDD\Core;

defined('ABSPATH') || exit;

/**
 * Plugin-wide asset delivery.
 *
 * - Serves assets/foo.min.js / foo.min.css in place of foo.js / foo.css whenever the minified
 *   sibling exists (scripts/minify.sh builds them) and SCRIPT_DEBUG is off. Modules keep
 *   registering the readable file; the swap happens at print time.
 * - Defers Stackless front-end scripts. WordPress (6.3+) checks every script's dependents
 *   and falls back to blocking when deferring would break the order, so this is safe to
 *   apply broadly. Payment gateway and block editor scripts are left alone because they
 *   must run before the checkout form or editor renders.
 */
final class Assets
{
    /** Dependencies that mark a script as a Cart/Checkout blocks integration. */
    private const BLOCKS_DEPS = ['wp-blocks', 'wp-element', 'wp-block-editor'];

    /** @var string */
    private static $base = '';

    public static function register(): void
    {
        self::$base = STACKLESS_EDD_PLUGIN_URL . 'assets/';
        add_filter('script_loader_src', [self::class, 'filterSrc'], 10, 1);
        add_filter('style_loader_src', [self::class, 'filterSrc'], 10, 1);
        add_filter('render_block', [self::class, 'dropEddBlockStyle'], 11, 2);

        if (!is_admin()) {
            add_action('wp_print_scripts', [self::class, 'deferScripts'], 1);
            add_action('wp_print_footer_scripts', [self::class, 'deferScripts'], 1);
        }
    }

    /**
     * EDD enqueues "build/<name>/style-index.css" from its own plugin for every block whose name
     * contains "edd/", which includes "stackless-edd/…". Those files don't exist (a 404 on every
     * page with a Stackless block), so take EDD's handle back out after it renders.
     *
     * @param mixed $content
     * @param mixed $block
     * @return mixed
     */
    public static function dropEddBlockStyle($content, $block)
    {
        $name = is_array($block) && isset($block['blockName']) && is_string($block['blockName']) ? $block['blockName'] : '';
        if ($name !== '' && strpos($name, 'stackless-edd/') === 0) {
            $handle = self::eddBlockStyleHandle($name);
            wp_dequeue_style($handle);
            wp_deregister_style($handle);
        }
        return $content;
    }

    /** The style handle EDD's block style loader builds for a block name. */
    public static function eddBlockStyleHandle(string $blockName): string
    {
        return 'edd-' . str_replace('edd/', '', $blockName) . '-style';
    }

    /** URL of a Stackless asset (path relative to assets/), minified when available. */
    public static function url(string $relative): string
    {
        $url = STACKLESS_EDD_PLUGIN_URL . 'assets/' . ltrim($relative, '/');
        return self::minifiedUrl($url);
    }

    /**
     * @param mixed $src
     * @return mixed
     */
    public static function filterSrc($src)
    {
        if (!is_string($src) || self::$base === '' || strpos($src, self::$base) !== 0) {
            return $src;
        }
        return self::versioned(self::minifiedUrl($src));
    }

    /**
     * Adds the file's modification time to its "ver" query argument ("2.4.0" becomes "2.4.0.1733580000"),
     * so a browser or CDN that cached an asset under the same plugin version fetches it again after
     * the file changes. Nothing changes for files that can't be read.
     */
    public static function versioned(string $url): string
    {
        $assets = STACKLESS_EDD_PLUGIN_URL . 'assets/';
        if (strpos($url, $assets) !== 0) {
            return $url;
        }
        $parts = explode('?', $url, 2);
        $file = STACKLESS_EDD_PLUGIN_PATH . 'assets/' . substr($parts[0], strlen($assets));
        if (strpos($file, '..') !== false || !is_readable($file)) {
            return $url;
        }
        $mtime = (string) filemtime($file);
        $query = [];
        parse_str($parts[1] ?? '', $query);
        $version = isset($query['ver']) && is_scalar($query['ver']) ? (string) $query['ver'] : '';
        if ($version !== '' && substr($version, -strlen($mtime)) === $mtime) {
            return $url;
        }
        $query['ver'] = $version !== '' ? $version . '.' . $mtime : $mtime;
        return $parts[0] . '?' . http_build_query($query, '', '&');
    }

    /** Swap foo.js → foo.min.js (and .css) when the minified file exists on disk. */
    public static function minifiedUrl(string $url): string
    {
        if (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG) {
            return $url;
        }
        $assets = STACKLESS_EDD_PLUGIN_URL . 'assets/';
        if (strpos($url, $assets) !== 0) {
            return $url;
        }
        $parts = explode('?', $url, 2);
        $relative = substr($parts[0], strlen($assets));
        $min = self::minifiedPath($relative);
        if ($min === null || !is_readable(STACKLESS_EDD_PLUGIN_PATH . 'assets/' . $min)) {
            return $url;
        }
        return $assets . $min . (isset($parts[1]) ? '?' . $parts[1] : '');
    }

    /** "dir/foo.js" → "dir/foo.min.js"; null for non js/css or already-minified files. */
    public static function minifiedPath(string $relative): ?string
    {
        if (strpos($relative, '..') !== false || !preg_match('/^(.+)\.(js|css)$/', $relative, $m)) {
            return null;
        }
        if (substr($m[1], -4) === '.min') {
            return null;
        }
        return $m[1] . '.min.' . $m[2];
    }

    /** Mark eligible Stackless front-end scripts as deferred before WordPress prints them. */
    public static function deferScripts(): void
    {
        $scripts = wp_scripts();
        foreach ($scripts->registered as $handle => $script) {
            // Only this plugin's own files: a theme or add-on may also use "stackless-edd-" handles.
            if (!is_string($handle) || !is_string($script->src) || strpos($script->src, self::$base) !== 0
                || !self::shouldDefer($handle, (array) $script->deps, (string) $scripts->get_data($handle, 'strategy'))) {
                continue;
            }
            /**
             * Filters whether a Stackless front-end script is deferred.
             *
             * @param bool   $defer
             * @param string $handle
             */
            if (apply_filters('stackless_edd_defer_script', true, $handle)) {
                $scripts->add_data($handle, 'strategy', 'defer');
            }
        }
    }

    /**
     * Pure eligibility rule for deferring a script.
     *
     * @param string[] $deps
     */
    public static function shouldDefer(string $handle, array $deps, string $strategy = ''): bool
    {
        if (strpos($handle, 'stackless-edd-') !== 0 || $strategy !== '') {
            return false;
        }
        // Payment scripts mount fields and wallets on load; keep their timing exact.
        foreach (['gateway', 'stripe', 'paypal', 'polar', '-blocks', '-editor', '-admin'] as $needle) {
            if (strpos($handle, $needle) !== false) {
                return false;
            }
        }
        foreach ($deps as $dep) {
            if (in_array($dep, self::BLOCKS_DEPS, true) || strpos((string) $dep, 'edd-') === 0) {
                return false;
            }
        }
        return true;
    }
}
