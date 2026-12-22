<?php

namespace StacklessEDD\Admin;

use StacklessEDD\Core\Plugin;

defined('ABSPATH') || exit;

/**
 * Shared building blocks for every screen under the Stackless menu, so the Dashboard, Settings,
 * Emails, License and module screens look and behave the same (see ARCHITECTURE.md, "Admin UI").
 * Names and markup match Stackless for WooCommerce's Admin\UI, so the two admins match.
 *
 *  - UI::open() / UI::close()   the page shell: <div class="wrap stackless-admin stackless-screen">
 *  - UI::header([...])          icon, title, "Documentation" link, one-line description, the
 *                               Dashboard / Settings / Emails / License / Docs nav, and the screen's actions
 *  - UI::emptyState(...)        the card a list shows while it has no rows
 *  - UI::token(...)             a long key or file name on one line, with an optional copy button
 *  - .stackless-table-scroll    wrapper for every custom table (scrolls sideways on a phone)
 *  - .stackless-stats           row of stat cards that always fills the screen width
 *
 * It also orders the Stackless menu (MENU_ORDER), keeps screens moved out of the menu (HIDDEN)
 * reachable, and marks Stackless screens with the body class "stackless-edd-screen".
 */
final class UI
{
    /** Width of every Stackless screen, notices and stat rows included (assets/css/admin.css). */
    public const WIDTH = 1280;

    /** Page slugs of the Stackless menu start with this. */
    public const PREFIX = 'stackless-edd';

    /**
     * Fixed order of the Stackless menu (page slugs), the same as Stackless for WooCommerce's; a
     * screen this plugin lacks (Stock alerts, Delivery slots) is skipped. Slugs not listed keep their
     * relative order just above Billing health.
     */
    public const MENU_ORDER = [
        SettingsPage::PARENT,
        'stackless-edd-subscriptions',
        'stackless-edd-invoices',
        'stackless-edd-quotes',
        'stackless-edd-licenses',
        'stackless-edd-gift-cards',
        'stackless-edd-affiliates',
        'stackless-edd-order-bumps',
        'stackless-edd-post-purchase',
        'stackless-edd-sale-campaigns',
        'stackless-edd-save-offers',
        'stackless-edd-checkout-recovery',
        'stackless-edd-quick-download',
        'stackless-edd-checkout-fields',
        'stackless-edd-product-feed',
        'stackless-edd-webhooks',
        'stackless-edd-billing-health',
        SettingsPage::SETTINGS,
        SettingsPage::EMAILS,
        SettingsPage::LICENSE,
    ];

    /**
     * Screens outside the menu (one-time tools), registered with UI::addHiddenPage(). Reached from
     * their Dashboard card and Settings section; the Stackless menu stays open on them.
     */
    public const HIDDEN = ['stackless-edd-recurring-migration'];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'sortMenu'], 1001);
        add_filter('admin_body_class', [self::class, 'bodyClass']);
        add_filter('parent_file', [self::class, 'parentFile']);
        add_filter('submenu_file', [self::class, 'submenuFile'], 10, 2);
    }

    /** The current admin page slug (?page=), or ''. */
    public static function page(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        return isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    }

    /** Whether a page slug is a Stackless screen (Dashboard, Settings, Emails, License, module screens). */
    public static function isStacklessPage(string $page): bool
    {
        return $page === self::PREFIX || strpos($page, self::PREFIX . '-') === 0;
    }

    /** Whether this request shows a Stackless screen (in the menu, or one of HIDDEN). */
    public static function isScreen(): bool
    {
        return is_admin() && self::isStacklessPage(self::page());
    }

    /** URL of a module's own screen (Module::screenUrl()), '' when it has none. */
    public static function screenUrl(string $module): string
    {
        if (!class_exists(Plugin::class)) {
            return '';
        }
        $instance = Plugin::instance()->modules()->get($module);
        return $instance ? $instance->screenUrl() : '';
    }

    /**
     * Registers a screen outside the menu (one of HIDDEN). Returns the page hook ('' without the capability).
     */
    public static function addHiddenPage(string $slug, string $title, string $capability, callable $callback): string
    {
        $hook = (string) add_submenu_page('', $title, '', $capability, $slug, $callback);
        if ($hook !== '') {
            add_action('load-' . $hook, static function () use ($title): void {
                // WordPress finds no title for a page outside every menu.
                $GLOBALS['title'] = $title; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the page's own title.
            });
        }
        return $hook;
    }

    /** admin_menu, after every module registered its screen. */
    public static function sortMenu(): void
    {
        self::orderMenu();
    }

    /**
     * Sort the Stackless submenu into MENU_ORDER.
     *
     * @param array<int,array<int,string>>|null $items Submenu items; the global $submenu when null.
     * @return array<int,array<int,string>>
     */
    public static function orderMenu($items = null): array
    {
        global $submenu;
        $global = $items === null;
        if ($global) {
            $items = isset($submenu[SettingsPage::PARENT]) && is_array($submenu[SettingsPage::PARENT]) ? $submenu[SettingsPage::PARENT] : [];
        }
        $rank = array_flip(self::MENU_ORDER);
        $fallback = (int) $rank['stackless-edd-billing-health'] - 0.5;
        $decorated = [];
        $i = 0;
        foreach ((array) $items as $item) {
            $slug = is_array($item) && isset($item[2]) ? (string) $item[2] : '';
            $decorated[] = [isset($rank[$slug]) ? (float) $rank[$slug] : $fallback, $i++, $item];
        }
        // Rank, then registration order: a stable sort.
        usort($decorated, static function (array $a, array $b): int {
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });
        $sorted = array_column($decorated, 2);
        if ($global && $sorted) {
            $submenu[SettingsPage::PARENT] = $sorted; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reordering our own submenu.
        }
        return $sorted;
    }

    /** @param mixed $classes */
    public static function bodyClass($classes): string
    {
        return self::isScreen() ? trim((string) $classes . ' stackless-edd-screen') : (string) $classes;
    }

    /**
     * Keep the Stackless menu open on screens outside it.
     *
     * @param mixed $parent
     * @return mixed
     */
    public static function parentFile($parent)
    {
        return in_array(self::page(), self::HIDDEN, true) ? SettingsPage::PARENT : $parent;
    }

    /**
     * Highlight Settings while a screen outside the menu is open.
     *
     * @param mixed $file
     * @param mixed $parent
     * @return mixed
     */
    public static function submenuFile($file, $parent = '')
    {
        if (!in_array(self::page(), self::HIDDEN, true)) {
            return $file;
        }
        // The menu is drawn right after this filter. get_admin_page_parent() runs in between and would
        // reset the parent to '' (the hidden page's own parent), closing the Stackless menu; without
        // the entry it keeps the parent from parentFile(). The page hook and title are resolved by now.
        global $submenu;
        foreach ((array) ($submenu[''] ?? []) as $i => $item) {
            if (is_array($item) && ($item[2] ?? '') === self::page()) {
                unset($submenu[''][$i]); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own hidden entry.
            }
        }
        return SettingsPage::SETTINGS;
    }

    /** Opens the page shell. $class: the screen's own class (stackless-invoices…). */
    public static function open(string $class = ''): void
    {
        echo '<div class="wrap stackless-admin stackless-screen' . ($class !== '' ? ' ' . esc_attr($class) : '') . '">';
    }

    public static function close(): void
    {
        echo '</div>';
    }

    /**
     * The screen header. Prints <hr class="wp-header-end"> after it, so WordPress puts notices below.
     *
     * @param array<string,mixed> $args {
     *     @type string      $title       Screen title (also the menu label).
     *     @type string      $description One line under the title.
     *     @type string      $module      Module id: sets the icon, the Documentation link and the Settings button.
     *     @type string      $icon        Icon name (assets/icons); defaults to the module's icon or the Stackless logo.
     *     @type string|null $docs        Documentation key; null = the module id, '' = no link.
     *     @type array[]     $actions     Buttons: ['label', 'url', 'primary' => bool, 'icon' => '', 'attrs' => []].
     *                                    Only a create/act action is primary, at most one per header.
     *     @type bool        $settings    Show "Settings" (secondary) when the module has settings. Default true.
     *     @type array|null  $back        ['label', 'url']: a link back to the list, above the title.
     *     @type bool        $nav         Show the Dashboard / Settings / Emails / License / Docs nav. Default true.
     * }
     */
    public static function header(array $args): void
    {
        echo self::headerHtml($args); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped while built.
    }

    /** @param array<string,mixed> $args See header(). */
    public static function headerHtml(array $args): string
    {
        $args = array_merge(['title' => '', 'description' => '', 'module' => '', 'icon' => '', 'docs' => null, 'actions' => [], 'settings' => true, 'back' => null, 'nav' => true], $args);
        $module = (string) $args['module'];
        $icon = (string) $args['icon'];
        if ($icon === '') {
            $icon = $module !== '' ? Icons::forModule($module, '') : 'stackless';
        }
        $docs = $args['docs'] === null ? $module : (string) $args['docs'];

        $html = '';
        if (is_array($args['back']) && count($args['back']) >= 2) {
            $back = array_values($args['back']);
            $html .= '<p class="stackless-header__back"><a href="' . esc_url((string) $back[1]) . '">&larr; ' . esc_html((string) $back[0]) . '</a></p>';
        }
        $html .= '<div class="stackless-header">';
        $logo = Icons::svg($icon, 24);
        if ($icon === 'stackless') {
            /**
             * The logo beside the Dashboard, Settings, Emails and License titles (escaped markup).
             *
             * @param string $logo Inline SVG of the plugin's logo.
             */
            $logo = (string) apply_filters('stackless_edd_admin_logo_html', $logo);
        }
        $html .= '<span class="stackless-header__logo">' . $logo . '</span>';
        $html .= '<div class="stackless-header__text"><div class="stackless-header__titlebar"><h1 class="stackless-header__title">' . esc_html((string) $args['title']) . '</h1>';
        if ($docs !== '') {
            $html .= self::docsLink($docs);
        }
        $html .= '</div>';
        if ((string) $args['description'] !== '') {
            $html .= '<p class="stackless-header__sub">' . esc_html((string) $args['description']) . '</p>';
        }
        $html .= '</div>';
        if ($args['nav']) {
            $html .= self::nav();
        }

        $buttons = [];
        $primary = false;
        foreach ((array) $args['actions'] as $action) {
            $action = (array) $action;
            // At most one primary button per header.
            if (!empty($action['primary'])) {
                $action['primary'] = !$primary;
                $primary = true;
            }
            $buttons[] = self::button($action);
        }
        if ($args['settings'] && $module !== '') {
            $settings = self::settingsUrl($module);
            if ($settings !== '') {
                $buttons[] = self::button(['label' => __('Settings', 'stackless-lite-edd'), 'url' => $settings, 'icon' => 'settings']);
            }
        }
        $buttons = array_filter($buttons);
        if ($buttons) {
            $html .= '<div class="stackless-header__actions">' . implode('', $buttons) . '</div>';
        }
        return $html . '</div><hr class="wp-header-end">';
    }

    /** "Documentation" beside a title: a text link that opens the docs page in a new tab ('' when the docs URL is empty). */
    public static function docsLink(string $key): string
    {
        $url = Documentation::url($key);
        if ($url === '') {
            return '';
        }
        return sprintf(
            '<a href="%s" class="stackless-header__docs" target="_blank" rel="noopener noreferrer">%s%s<span class="screen-reader-text"> %s</span></a>',
            esc_url($url),
            esc_html__('Documentation', 'stackless-lite-edd'),
            Icons::svg('external-link', 14),
            esc_html__('(opens in a new tab)', 'stackless-lite-edd')
        );
    }

    /** Settings URL for a module with settings fields that is switched on, for users who may change settings; else ''. */
    public static function settingsUrl(string $module): string
    {
        if (!class_exists(Plugin::class)) {
            return '';
        }
        $modules = Plugin::instance()->modules();
        $instance = $modules->get($module);
        if (!$instance || !$modules->isEnabled($module) || !$instance->settingsFields() || !current_user_can(SettingsPage::CAP)) {
            return '';
        }
        return SettingsPage::url($module);
    }

    /**
     * One header button.
     *
     * @param array<int|string,mixed> $action ['label', 'url', 'primary' => bool, 'icon' => '', 'attrs' => [], 'html' => ''].
     *                                        'html' prints ready-made markup (a form button) instead.
     */
    public static function button(array $action): string
    {
        if (isset($action['html'])) {
            return (string) $action['html'];
        }
        $label = (string) ($action['label'] ?? ($action[0] ?? ''));
        $url = (string) ($action['url'] ?? ($action[1] ?? ''));
        if ($label === '' || $url === '') {
            return '';
        }
        $attrs = '';
        foreach ((array) ($action['attrs'] ?? []) as $name => $value) {
            $attrs .= ' ' . esc_attr((string) $name) . '="' . esc_attr((string) $value) . '"';
        }
        $icon = (string) ($action['icon'] ?? '');
        return sprintf(
            '<a class="button%s" href="%s"%s>%s<span>%s</span></a>',
            !empty($action['primary']) ? ' button-primary' : '',
            esc_url($url),
            $attrs,
            $icon !== '' ? Icons::svg($icon, 16) : '',
            esc_html($label)
        );
    }

    /** The Dashboard / Settings / Emails / License / Docs nav, the current screen marked. */
    public static function nav(): string
    {
        $current = self::page();
        // Staff with a single task (Pro) see only the links they can open.
        $manager = current_user_can(SettingsPage::CAP);
        $staff = '\\StacklessEDD\\Core\\Staff';
        $links = $manager ? [
            SettingsPage::PARENT => ['layout-dashboard', __('Dashboard', 'stackless-lite-edd'), SettingsPage::url()],
            SettingsPage::SETTINGS => ['settings', __('Settings', 'stackless-lite-edd'), admin_url('admin.php?page=' . SettingsPage::SETTINGS)],
        ] : [];
        if (SettingsPage::hasEmails() && ($manager || (class_exists($staff) && current_user_can($staff::EMAILS)))) {
            $links[SettingsPage::EMAILS] = ['mail', __('Emails', 'stackless-lite-edd'), admin_url('admin.php?page=' . SettingsPage::EMAILS)];
        }
        if ($manager && SettingsPage::hasLicense()) {
            $links[SettingsPage::LICENSE] = ['license', __('License', 'stackless-lite-edd'), admin_url('admin.php?page=' . SettingsPage::LICENSE)];
        }
        /**
         * Filters the header navigation. Each link: [icon, label, url, opens in a new tab (bool, optional),
         * extra CSS class (optional)], keyed by the admin page slug it marks as current.
         *
         * @param array<string,array> $links
         * @param string              $current Current admin page slug.
         */
        $links = (array) apply_filters('stackless_edd_admin_header_links', $links, $current);
        $html = '<nav class="stackless-header__nav" aria-label="' . esc_attr__('Stackless', 'stackless-lite-edd') . '">';
        foreach ($links as $page => $link) {
            if (!is_array($link) || count($link) < 3) {
                continue;
            }
            $external = !empty($link[3]);
            $html .= sprintf(
                '<a href="%s" class="stackless-header__link%s%s"%s%s>%s<span>%s</span>%s</a>',
                esc_url((string) $link[2]),
                $current === $page ? ' is-current' : '',
                !empty($link[4]) ? ' ' . esc_attr((string) $link[4]) : '',
                $current === $page ? ' aria-current="page"' : '',
                $external ? ' target="_blank" rel="noopener noreferrer"' : '',
                Icons::svg((string) $link[0], 18),
                esc_html((string) $link[1]),
                $external ? '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'stackless-lite-edd') . '</span>' : ''
            );
        }
        $docs = Documentation::url();
        if ($docs !== '') {
            $html .= sprintf(
                '<a href="%s" class="stackless-header__link" target="_blank" rel="noopener noreferrer">%s<span>%s</span><span class="screen-reader-text"> %s</span></a>',
                esc_url($docs),
                Icons::svg('book', 18),
                esc_html__('Docs', 'stackless-lite-edd'),
                esc_html__('(opens in a new tab)', 'stackless-lite-edd')
            );
        }
        return $html . '</nav>';
    }

    /**
     * The card a list shows while it has no rows: a short title, one sentence, one primary action
     * and a docs link. While a list is empty, hide its filters, search, bulk actions and export.
     * When the header already has the create action, pass no $action, so the screen shows one.
     *
     * @param array<int|string,string>|null $action ['label', 'url'] (or ['label' => …, 'url' => …]).
     * @param string                        $extra  Escaped markup placed with the action (a form button).
     */
    public static function emptyState(string $title, string $text, ?array $action = null, string $docsKey = '', string $extra = ''): string
    {
        $html = '<div class="stackless-empty-state">';
        $html .= '<h2 class="stackless-empty-state__title">' . esc_html($title) . '</h2>';
        if ($text !== '') {
            $html .= '<p class="stackless-empty-state__text">' . esc_html($text) . '</p>';
        }
        $links = '';
        if ($action) {
            $links .= self::button(['label' => (string) ($action['label'] ?? ($action[0] ?? '')), 'url' => (string) ($action['url'] ?? ($action[1] ?? '')), 'primary' => true]);
        }
        $links .= $extra;
        if ($docsKey !== '') {
            $links .= Documentation::link($docsKey, __('Documentation', 'stackless-lite-edd'), 'stackless-empty-state__docs');
        }
        if ($links !== '') {
            $html .= '<div class="stackless-empty-state__actions">' . $links . '</div>';
        }
        return $html . '</div>';
    }

    /**
     * A long key, token or file name on one line: shortened with an ellipsis (full value in the
     * title), with an optional copy button (assets/js/admin.js).
     *
     * @param string $display Shown text (a masked key); the value itself when ''.
     */
    public static function token(string $value, string $display = '', bool $copy = false): string
    {
        $display = $display !== '' ? $display : $value;
        $html = '<span class="stackless-token"><code class="stackless-token__value" title="' . esc_attr($display) . '">' . esc_html($display) . '</code>';
        if ($copy && $value !== '') {
            $html .= self::copyButton($value);
        }
        return $html . '</span>';
    }

    /** A small button that copies $value to the clipboard (assets/js/admin.js). */
    public static function copyButton(string $value, string $label = ''): string
    {
        return '<button type="button" class="stackless-token__copy" data-stackless-copy-value="' . esc_attr($value) . '" data-copied="' . esc_attr__('Copied', 'stackless-lite-edd') . '">' . Icons::svg('copy', 16) . '<span class="screen-reader-text">' . esc_html($label !== '' ? $label : __('Copy', 'stackless-lite-edd')) . '</span></button>';
    }
}
