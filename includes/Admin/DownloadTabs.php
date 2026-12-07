<?php

namespace StacklessEDD\Admin;

defined('ABSPATH') || exit;

/**
 * The "Stackless" box on the download edit screen: one meta box with grouped vertical tabs
 * (Selling, Delivery, Download page), one tab per module, in place of a meta box per module.
 * The same grouping as the product data panel of Stackless for WooCommerce.
 *
 * Contract: on add_meta_boxes_download (any priority below 1000), a module calls
 *
 *     DownloadTabs::add('stackless-edd-product-details', [
 *         'module'   => 'product_enhancements',    // module id: the "?" help and the default icon
 *         'title'    => __('Details table', …),
 *         'group'    => 'page',                    // selling, delivery or page; anything else goes last
 *         'order'    => 10,                        // within the group, low first
 *         'callback' => [$this, 'panel'],          // prints the fields; gets the WP_Post like a meta box callback
 *         'saved'    => fn(int $download_id): bool => …, // or 'meta' => [meta keys, 'prefix*'] for the dot
 *         'icon'     => 'list-details',            // optional, a Tabler icon in assets/icons
 *         'help'     => ['more' => [docs key => link text]], // optional extra docs links in the "?"
 *         'show_if'  => 'checkbox_id',             // optional: tab shows only while that checkbox is ticked
 *     ]);
 *
 * The id is the old meta box id. It becomes the panel's element id, so scripts and styles keyed
 * on it keep working. Every panel is printed inside the post form (inactive ones are hidden),
 * so each module's fields, nonces and save handler stay exactly as they were. A module that is
 * switched off adds no tab; with no tabs there is no box. Boxes of other plugins are untouched.
 */
final class DownloadTabs
{
    public const BOX = 'stackless-edd-download';
    public const FIELD = 'stackless_edd_download_tab';
    public const NONCE = 'stackless_edd_download_tab_nonce';
    public const AJAX = 'stackless_edd_download_tab';
    /** User meta: the tab the user had open last, on any download. */
    public const USER_META = '_stackless_edd_download_tab';
    private const HANDLE = 'stackless-edd-download-tabs';

    /** Group order. Tabs in any other group go last, under "More". */
    private const GROUPS = ['selling', 'delivery', 'page'];

    /** @var array<string, array<string, mixed>> */
    private static $tabs = [];

    public static function register(): void
    {
        add_action('add_meta_boxes_download', [self::class, 'addBox'], 1000);
        add_action('save_post_download', [self::class, 'saveTab'], 10, 1);
        add_action('wp_ajax_' . self::AJAX, [self::class, 'ajaxTab']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
    }

    /**
     * Adds a module's tab to the Stackless box.
     *
     * @param string               $id   The panel's element id (the module's old meta box id).
     * @param array<string, mixed> $args See the class doc.
     */
    public static function add(string $id, array $args): void
    {
        $id = sanitize_key($id);
        if ($id === '' || !isset($args['callback']) || !is_callable($args['callback'])) {
            return;
        }
        $module = sanitize_key((string) ($args['module'] ?? ''));
        $icon = sanitize_key((string) ($args['icon'] ?? ''));
        self::$tabs[$id] = [
            'id' => $id,
            'module' => $module,
            'title' => (string) ($args['title'] ?? $id),
            'group' => sanitize_key((string) ($args['group'] ?? '')),
            'order' => (int) ($args['order'] ?? 50),
            'seq' => count(self::$tabs),
            'callback' => $args['callback'],
            'saved' => isset($args['saved']) && is_callable($args['saved']) ? $args['saved'] : null,
            'meta' => array_values(array_filter(array_map('strval', (array) ($args['meta'] ?? [])))),
            'icon' => $icon !== '' ? $icon : (Icons::MODULES[$module] ?? 'settings'),
            'help' => is_array($args['help'] ?? null) ? $args['help'] : [],
            'show_if' => sanitize_key((string) ($args['show_if'] ?? '')),
        ];
    }

    public static function remove(string $id): void
    {
        unset(self::$tabs[sanitize_key($id)]);
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$tabs = [];
    }

    /**
     * The tabs in display order: by group (Selling, Delivery, Download page, then the rest), then
     * by order, then in the order they were added.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function tabs(): array
    {
        /**
         * The download screen's Stackless tabs, after every module added its own. Remove one
         * with unset(), or change a tab's group, order or title.
         *
         * @param array<string, array<string, mixed>> $tabs id => tab
         */
        $tabs = apply_filters('stackless_edd_download_tabs', self::$tabs);
        $tabs = is_array($tabs) ? array_filter($tabs, static function ($tab): bool {
            return is_array($tab) && isset($tab['callback']) && is_callable($tab['callback']);
        }) : [];
        uasort($tabs, static function (array $a, array $b): int {
            return [self::groupRank((string) ($a['group'] ?? '')), (int) ($a['order'] ?? 50), (int) ($a['seq'] ?? 0)]
                <=> [self::groupRank((string) ($b['group'] ?? '')), (int) ($b['order'] ?? 50), (int) ($b['seq'] ?? 0)];
        });
        return $tabs;
    }

    private static function groupRank(string $group): int
    {
        $rank = array_search($group, self::GROUPS, true);
        return $rank === false ? count(self::GROUPS) : (int) $rank;
    }

    /** @return array<string, string> group => label */
    public static function groupLabels(): array
    {
        return [
            'selling' => __('Selling', 'stackless-lite-edd'),
            'delivery' => __('Delivery', 'stackless-lite-edd'),
            'page' => __('Download page', 'stackless-lite-edd'),
            'more' => __('More', 'stackless-lite-edd'),
        ];
    }

    private static function groupKey(string $group): string
    {
        return in_array($group, self::GROUPS, true) ? $group : 'more';
    }

    /**
     * Whether a tab's module has saved settings for this download: its own check, else any of
     * its meta keys holding a value ("prefix*" matches every key starting with prefix).
     *
     * @param array<string, mixed> $tab
     */
    public static function hasSettings(array $tab, int $downloadId): bool
    {
        if ($downloadId < 1) {
            return false;
        }
        if (isset($tab['saved']) && is_callable($tab['saved'])) {
            return (bool) call_user_func($tab['saved'], $downloadId);
        }
        $keys = (array) ($tab['meta'] ?? []);
        if (!$keys) {
            return false;
        }
        $all = null;
        foreach ($keys as $key) {
            $key = (string) $key;
            if (substr($key, -1) === '*') {
                $all = $all ?? (array) get_post_meta($downloadId);
                $prefix = substr($key, 0, -1);
                foreach ($all as $name => $values) {
                    if (strpos((string) $name, $prefix) === 0 && self::filled(is_array($values) ? ($values[0] ?? '') : $values)) {
                        return true;
                    }
                }
                continue;
            }
            if (self::filled(get_post_meta($downloadId, $key, true))) {
                return true;
            }
        }
        return false;
    }

    /** @param mixed $value */
    private static function filled($value): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }
        $value = is_scalar($value) ? trim((string) $value) : '';
        return $value !== '' && $value !== 'no' && $value !== '0' && $value !== 'a:0:{}';
    }

    /**
     * The tab to open: the one the user had open last when this download has it, else the first.
     *
     * @param array<string, array<string, mixed>> $tabs
     */
    public static function activeTab(array $tabs, string $remembered): string
    {
        if ($remembered !== '' && isset($tabs[$remembered])) {
            return $remembered;
        }
        $first = array_key_first($tabs);
        return $first === null ? '' : (string) $first;
    }

    public static function rememberedTab(int $userId): string
    {
        return $userId > 0 ? sanitize_key((string) get_user_meta($userId, self::USER_META, true)) : '';
    }

    /** Stores the user's last tab. Returns false for an empty or unchanged value. */
    public static function remember(int $userId, string $tab): bool
    {
        $tab = sanitize_key($tab);
        if ($userId < 1 || $tab === '' || strlen($tab) > 100 || self::rememberedTab($userId) === $tab) {
            return false;
        }
        return (bool) update_user_meta($userId, self::USER_META, $tab);
    }

    /* ------------------------------------------------------------------ hooks */

    public static function addBox(): void
    {
        if (!self::tabs()) {
            return;
        }
        add_meta_box(self::BOX, __('Stackless', 'stackless-lite-edd'), [self::class, 'render'], 'download', 'normal', 'default');
    }

    /**
     * Saves the open tab with the download. Runs on the post form's own submit (classic editor)
     * and on the block editor's meta box save.
     *
     * @param int|string $postId
     */
    public static function saveTab($postId): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked just below.
        if (!isset($_POST[self::FIELD], $_POST[self::NONCE]) || !is_string($_POST[self::FIELD]) || !is_string($_POST[self::NONCE])) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE])), self::AJAX) || !current_user_can('edit_product', (int) $postId)) {
            return;
        }
        self::remember(get_current_user_id(), sanitize_key(wp_unslash($_POST[self::FIELD])));
        // phpcs:enable
    }

    /** A tab click, so the next download opens on it too (saving is not needed). */
    public static function ajaxTab(): void
    {
        if (!check_ajax_referer(self::AJAX, 'nonce', false) || !current_user_can('edit_products')) {
            wp_send_json_error(null, 403);
        }
        $tab = isset($_POST['tab']) && is_string($_POST['tab']) ? sanitize_key(wp_unslash($_POST['tab'])) : '';
        self::remember(get_current_user_id(), $tab);
        wp_send_json_success();
    }

    public static function assets(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'download' || !defined('STACKLESS_EDD_PLUGIN_URL')) {
            return;
        }
        $version = defined('STACKLESS_EDD_VERSION') ? STACKLESS_EDD_VERSION : false;
        wp_enqueue_style(self::HANDLE, STACKLESS_EDD_PLUGIN_URL . 'assets/css/download-tabs.css', [], $version);
        wp_enqueue_script(self::HANDLE, STACKLESS_EDD_PLUGIN_URL . 'assets/js/download-tabs.js', [], $version, true);
        wp_localize_script(self::HANDLE, 'stacklessEddDownloadTabs', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action' => self::AJAX,
            'nonce' => wp_create_nonce(self::AJAX),
        ]);
    }

    /* ------------------------------------------------------------------ box */

    /**
     * Prints the box: the grouped tab list and one panel per tab.
     *
     * @param mixed $post
     * @param mixed $box
     */
    public static function render($post, $box = null): void
    {
        $tabs = self::tabs();
        if (!$tabs) {
            return;
        }
        $downloadId = is_object($post) && isset($post->ID) ? (int) $post->ID : 0;
        $active = self::activeTab($tabs, self::rememberedTab((int) get_current_user_id()));
        $labels = self::groupLabels();

        $groups = [];
        foreach ($tabs as $id => $tab) {
            $groups[self::groupKey((string) $tab['group'])][$id] = $tab;
        }

        echo '<div class="stackless-dt" data-stackless-dt>';
        echo '<input type="hidden" name="' . esc_attr(self::FIELD) . '" value="' . esc_attr($active) . '" data-stackless-dt-field>';
        wp_nonce_field(self::AJAX, self::NONCE, false);

        echo '<div class="stackless-dt__nav">';
        foreach ($groups as $group => $items) {
            $labelId = 'stackless-dt-group-' . $group;
            echo '<div class="stackless-dt__group" data-stackless-dt-group>';
            echo '<p class="stackless-dt__group-label" id="' . esc_attr($labelId) . '">' . esc_html($labels[$group] ?? $group) . '</p>';
            echo '<div class="stackless-dt__tabs" role="tablist" aria-orientation="vertical" aria-labelledby="' . esc_attr($labelId) . '">';
            foreach ($items as $id => $tab) {
                $on = $id === $active;
                $saved = self::hasSettings($tab, $downloadId);
                printf(
                    '<button type="button" class="stackless-dt__tab%1$s%2$s" role="tab" id="stackless-dt-tab-%3$s" aria-controls="%3$s" aria-selected="%4$s" tabindex="%5$s" data-stackless-dt-tab="%3$s"%6$s title="%7$s">%8$s<span class="stackless-dt__label">%9$s</span>%10$s</button>',
                    $on ? ' is-active' : '',
                    $saved ? ' has-settings' : '',
                    esc_attr($id),
                    $on ? 'true' : 'false',
                    $on ? '0' : '-1',
                    $tab['show_if'] !== '' ? ' data-stackless-dt-show-if="' . esc_attr($tab['show_if']) . '"' : '',
                    esc_attr($tab['title']),
                    Icons::svg((string) $tab['icon'], 18, 'stackless-dt__icon'), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- local SVG file.
                    esc_html($tab['title']),
                    $saved ? '<span class="stackless-dt__dot" aria-hidden="true"></span><span class="screen-reader-text"> ' . esc_html__('(has settings)', 'stackless-lite-edd') . '</span>' : ''
                );
            }
            echo '</div></div>';
        }
        echo '</div>';

        echo '<div class="stackless-dt__panels">';
        foreach ($tabs as $id => $tab) {
            $more = isset($tab['help']['more']) && is_array($tab['help']['more']) ? $tab['help']['more'] : [];
            printf(
                '<section class="stackless-dt__panel" id="%1$s" role="tabpanel" aria-labelledby="stackless-dt-tab-%1$s" tabindex="0" data-module="%2$s"%3$s>',
                esc_attr($id),
                esc_attr($tab['module']),
                $id === $active ? '' : ' hidden'
            );
            echo '<div class="stackless-dt__head"><h3 class="stackless-dt__title">' . esc_html($tab['title']) . '</h3>';
            if ($tab['module'] !== '') {
                echo Documentation::helpIcon((string) $tab['module'], (string) $tab['title'], $more); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Documentation.
            }
            echo '</div><div class="stackless-dt__body">';
            call_user_func($tab['callback'], $post, ['id' => $id, 'title' => $tab['title'], 'args' => null]);
            echo '</div></section>';
        }
        echo '</div></div>';
    }
}
