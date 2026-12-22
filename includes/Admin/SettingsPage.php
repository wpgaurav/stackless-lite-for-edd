<?php

namespace StacklessEDD\Admin;

use StacklessEDD\Core\Module;
use StacklessEDD\Core\ModuleRegistry;

defined('ABSPATH') || exit;

/**
 * Top-level "Stackless" admin menu.
 *
 *  Stackless → Dashboard   module cards with instant on/off switches, search and filters
 *            → (module screens: Subscriptions, Invoices, Licenses… register under PARENT)
 *            → Settings    grouped sidebar of enabled modules, same fields as Stackless for WooCommerce
 *            → Emails      the designed customer emails (EmailTemplates, when the build has it) and
 *                          every other Stackless email: on/off, subject, heading
 *            → License     plugin license + updates
 */
final class SettingsPage
{
    /** Parent slug for every Stackless admin screen. Modules: add_submenu_page(SettingsPage::PARENT, …). */
    public const PARENT = 'stackless-edd';
    public const SLUG = self::PARENT;
    public const SETTINGS = 'stackless-edd-settings';
    public const LICENSE = 'stackless-edd-license';
    public const EMAILS = 'stackless-edd-emails';
    public const CAP = 'manage_shop_settings';
    private const LICENSE_MODULE = '';

    /** The email template editor (Admin\EmailTemplates), not in every build. */
    private const EMAIL_TEMPLATES = 'StacklessEDD\\Admin\\EmailTemplates';

    /** @var ModuleRegistry */
    private $modules;

    /** @var string[] */
    private $hooks = [];

    /** @var bool Whether this build has the License screen. */
    private static $hasLicense = false;

    public function __construct(ModuleRegistry $modules)
    {
        $this->modules = $modules;
        self::$hasLicense = (bool) $modules->get(self::LICENSE_MODULE);
    }

    /** Whether the License screen exists (Lite has none). */
    public static function hasLicense(): bool
    {
        return self::$hasLicense;
    }

    /** Docs page of the License screen. */
    public static function licenseDocsKey(): string
    {
        return self::LICENSE_MODULE;
    }

    /** Dashboard URL, or a module's settings URL when $module is given. */
    public static function url(string $module = '', array $args = []): string
    {
        if ($module === '') {
            $base = ['page' => self::PARENT];
        } elseif ($module === self::LICENSE_MODULE) {
            $base = ['page' => self::LICENSE];
        } else {
            $base = ['page' => self::SETTINGS, 'module' => $module];
        }
        return add_query_arg(array_merge($base, $args), admin_url('admin.php'));
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menuTop'], 9);
        add_action('admin_menu', [$this, 'menuBottom'], 99);
        add_action('admin_init', [$this, 'legacyRedirect'], 1);
        add_action('admin_init', [$this, 'save']);
        add_action('admin_init', [$this, 'saveEmail']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('wp_ajax_stackless_edd_toggle_module', [$this, 'ajaxToggle']);
        UI::register();
        Toast::register();
        Documentation::register();
        // Stackless → Emails' template editor; a build without email modules leaves it out.
        $templates = self::EMAIL_TEMPLATES;
        if (self::hasEmails() && class_exists($templates)) {
            $templates::register();
        }
        add_filter('plugin_action_links_' . plugin_basename(STACKLESS_EDD_PLUGIN_FILE), function ($links) {
            array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Modules', 'stackless-lite-edd') . '</a>');
            return $links;
        });
        add_filter('plugin_row_meta', function ($meta, $file) {
            if ($file === plugin_basename(STACKLESS_EDD_PLUGIN_FILE)) {
                $docs = Documentation::link('dashboard');
                if ($docs !== '') {
                    $meta[] = $docs;
                }
                // Pro's changelog; Lite's lives in its WordPress.org listing.
                $changelog = Documentation::changelogUrl();
                if (!defined('STACKLESS_EDD_LITE') && $changelog !== '') {
                    $meta[] = '<a href="' . esc_url($changelog) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Changelog', 'stackless-lite-edd') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'stackless-lite-edd') . '</span></a>';
                }
            }
            return $meta;
        }, 10, 2);
    }

    public function menuTop(): void
    {
        $this->hooks[] = (string) add_menu_page(
            __('Stackless', 'stackless-lite-edd'),
            __('Stackless', 'stackless-lite-edd'),
            self::CAP,
            self::PARENT,
            [$this, 'renderDashboard'],
            Icons::menuDataUri(),
            26.7
        );
        $this->hooks[] = (string) add_submenu_page(self::PARENT, __('Stackless', 'stackless-lite-edd'), __('Dashboard', 'stackless-lite-edd'), self::CAP, self::PARENT, [$this, 'renderDashboard']);
    }

    /** The Emails screen exists in builds with a module that sends email; Lite has none. */
    public static function hasEmails(): bool
    {
        return !defined('STACKLESS_EDD_LITE');
    }

    public function menuBottom(): void
    {
        $this->hooks[] = (string) add_submenu_page(self::PARENT, __('Settings', 'stackless-lite-edd'), __('Settings', 'stackless-lite-edd'), self::CAP, self::SETTINGS, [$this, 'renderSettings']);
        if (self::hasEmails()) {
            // Email designers (Core\Staff, Pro only) open Emails from the WordPress Dashboard menu.
            $staff = '\\StacklessEDD\\Core\\Staff';
            $this->hooks[] = (string) add_submenu_page(class_exists($staff) ? $staff::parentPage() : self::PARENT, __('Emails', 'stackless-lite-edd'), __('Emails', 'stackless-lite-edd'), class_exists($staff) ? $staff::EMAILS : self::CAP, self::EMAILS, [$this, 'renderEmails']);
        }
        if (self::hasLicense()) {
            $this->hooks[] = (string) add_submenu_page(self::PARENT, __('License', 'stackless-lite-edd'), __('License', 'stackless-lite-edd'), self::CAP, self::LICENSE, [$this, 'renderLicense']);
        }
    }

    /** Old WooCommerce → Stackless URLs (?page=stackless&tab=id) keep working. */
    public function legacyRedirect(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification
        if (!isset($_GET['page'], $_GET['tab']) || $_GET['page'] !== self::PARENT || !current_user_can(self::CAP)) {
            return;
        }
        $tab = sanitize_key(wp_unslash($_GET['tab']));
        $extra = array_diff_key(wp_unslash($_GET), ['page' => 1, 'tab' => 1]);
        // phpcs:enable
        wp_safe_redirect(self::url($tab === 'modules' ? '' : $tab, array_map('sanitize_text_field', array_filter($extra, 'is_scalar'))));
        exit;
    }

    /** The shared admin CSS and script on every Stackless screen, module screens included. */
    public function assets(string $hook): void
    {
        if (!in_array($hook, $this->hooks, true) && !UI::isScreen()) {
            return;
        }
        wp_enqueue_style('stackless-edd-admin', STACKLESS_EDD_PLUGIN_URL . 'assets/css/admin.css', [], STACKLESS_EDD_VERSION);
        wp_enqueue_script('stackless-edd-admin', STACKLESS_EDD_PLUGIN_URL . 'assets/js/admin.js', [], STACKLESS_EDD_VERSION, true);
        wp_localize_script('stackless-edd-admin', 'stacklessEddAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('stackless_edd_toggle_module'),
            'icon' => Icons::svg('info-circle', 16),
            'i18n' => [
                'on' => __('On', 'stackless-lite-edd'),
                'off' => __('Off', 'stackless-lite-edd'),
                'failed' => __('Could not save. Reload and try again.', 'stackless-lite-edd'),
                /* translators: %s: module name */
                'turnedOn' => __('%s is on.', 'stackless-lite-edd'),
                /* translators: %s: module name */
                'turnedOff' => __('%s is off.', 'stackless-lite-edd'),
                /* translators: 1: enabled count, 2: total */
                'count' => __('%1$d of %2$d on', 'stackless-lite-edd'),
                'copied' => __('Copied', 'stackless-lite-edd'),
            ],
        ]);
    }

    /* ------------------------------------------------------------------ */

    public function ajaxToggle(): void
    {
        check_ajax_referer('stackless_edd_toggle_module', 'nonce');
        if (!current_user_can(self::CAP)) {
            wp_send_json_error(['message' => __('You are not allowed to change modules.', 'stackless-lite-edd')], 403);
        }
        $id = isset($_POST['module']) ? sanitize_key(wp_unslash($_POST['module'])) : '';
        $module = $this->modules->get($id);
        if (!$module) {
            wp_send_json_error(['message' => __('Unknown module.', 'stackless-lite-edd')], 400);
        }
        $on = !empty($_POST['enabled']) && $_POST['enabled'] !== 'false';
        $before = $this->modules->enabledIds();
        // Under the module-list lock: install (tables verified) every module being switched on, then save
        // only this module's entry and the modules it needs. A failed setup leaves everything off (409).
        try {
            $ids = $this->modules->setModuleEnabled($id, $on, true);
        } catch (\DomainException $error) {
            wp_send_json_error(['message' => $error->getMessage(), 'cards' => [$id => ['enabled' => false, 'settingsUrl' => '', 'note' => $error->getMessage()]]], 409);
        } catch (\Throwable $error) {
            \StacklessEDD\Core\Logger::log($id, 'Toggle failed: ' . $error->getMessage(), 'error');
            wp_send_json_error(['message' => __('Could not save. Another change may be in progress: reload the page and try again.', 'stackless-lite-edd')], 503);
        }
        update_option('stackless_edd_flush_rewrite', 1);
        $added = array_values(array_diff($ids, $before));
        // Every card whose switch or "Needs …" note changed, so the dashboard is right without a reload.
        $cards = [];
        foreach ($this->modules->all() as $cardId => $cardModule) {
            $cardOn = in_array($cardId, $ids, true);
            $wasOn = in_array($cardId, $before, true);
            $note = $this->modules->dependencyNote($cardId, $ids);
            if ($cardId !== $id && $cardOn === $wasOn && $note === $this->modules->dependencyNote($cardId, $before)) {
                continue;
            }
            $cards[$cardId] = [
                'enabled' => $cardOn,
                'settingsUrl' => ($cardOn && $cardModule->settingsFields()) ? self::url($cardId) : '',
                'note' => $note,
            ];
        }
        $also = array_values(array_filter(array_map(function (string $addedId) use ($id): string {
            $addedModule = $this->modules->get($addedId);
            return $addedId !== $id && $addedModule ? $addedModule->title() : '';
        }, $added)));
        wp_send_json_success([
            'enabled' => $on,
            'settingsUrl' => ($on && $module->settingsFields()) ? self::url($id) : '',
            'cards' => $cards,
            /* translators: %s: comma-separated module names */
            'also' => $also ? sprintf(__('Also switched on %s, which this module needs.', 'stackless-lite-edd'), implode(', ', $also)) : '',
            'count' => count($ids),
            'total' => count($this->modules->all()),
        ]);
    }

    public function save(): void
    {
        if (empty($_POST['stackless_edd_settings_nonce']) || !current_user_can(self::CAP)) {
            return;
        }
        check_admin_referer('stackless_edd_settings', 'stackless_edd_settings_nonce');
        $id = isset($_POST['stackless_edd_module']) ? sanitize_key(wp_unslash($_POST['stackless_edd_module'])) : '';
        $module = $this->modules->get($id);
        if (!$module || !$module->settingsFields()) {
            return;
        }
        Fields::save($module->settingsFields());
        do_action('stackless_edd_settings_saved_' . $module->id());
        // After the saved hook, so errors a module reports while validating the new values (gateway keys) show too.
        Fields::persistErrors();
        wp_safe_redirect(self::url($id, ['updated' => '1']));
        exit;
    }

    /* ------------------------------------------------------------------ */

    private function groups(): array
    {
        return [
            'subscriptions' => __('Subscriptions', 'stackless-lite-edd'),
            'payments' => __('Payments', 'stackless-lite-edd'),
            'checkout' => __('Checkout', 'stackless-lite-edd'),
            'sales' => __('Sales & invoices', 'stackless-lite-edd'),
            'currency' => __('Currency', 'stackless-lite-edd'),
            'access' => __('Access & licensing', 'stackless-lite-edd'),
            'catalog' => __('Catalog', 'stackless-lite-edd'),
            'store' => __('Store tools', 'stackless-lite-edd'),
            'admin' => __('Admin', 'stackless-lite-edd'),
        ];
    }

    /** @return array<string, Module[]> group => modules, in group order */
    private function byGroup(?callable $filter = null): array
    {
        $out = array_fill_keys(array_keys($this->groups()), []);
        foreach ($this->modules->all() as $id => $module) {
            if ($filter && !$filter($module)) {
                continue;
            }
            $out[$module->group()][$id] = $module;
        }
        foreach ($out as $group => $mods) {
            uasort($mods, function (Module $a, Module $b) {
                return strcasecmp($a->title(), $b->title());
            });
            $out[$group] = $mods;
        }
        return array_filter($out);
    }

    private function notices(): void
    {
        Fields::printErrors();
        if (!empty($_GET['updated'])) { // phpcs:ignore WordPress.Security.NonceVerification
            echo Toast::notice(__('Settings saved.', 'stackless-lite-edd'), 'success', 'is-dismissible stackless-notice'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Toast::notice().
        }
    }

    private function maybeFlush(): void
    {
        if (get_option('stackless_edd_flush_rewrite')) {
            delete_option('stackless_edd_flush_rewrite');
            flush_rewrite_rules(false);
        }
    }

    /* ---------------------------- Dashboard --------------------------- */

    public function renderDashboard(): void
    {
        $this->maybeFlush();
        $all = $this->modules->all();
        $enabled = count($this->modules->enabledIds());
        echo '<div class="wrap stackless-admin stackless-screen stackless-dashboard">';
        UI::header(['title' => __('Stackless', 'stackless-lite-edd'), 'description' => __('You don\'t need any other add-ons for Easy Digital Downloads. Switch on only what you use: switched-off modules start none of their features.', 'stackless-lite-edd'), 'docs' => 'dashboard']);
        $this->notices();

        echo '<div class="stackless-toolbar">';
        echo '<label class="stackless-search">' . Icons::svg('search', 18) . '<span class="screen-reader-text">' . esc_html__('Search modules', 'stackless-lite-edd') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<input type="search" id="stackless-module-search" placeholder="' . esc_attr__('Search modules', 'stackless-lite-edd') . '"></label>';
        echo '<div class="stackless-filters" role="group" aria-label="' . esc_attr__('Filter modules', 'stackless-lite-edd') . '">';
        /** Filters the dashboard filter buttons: card state (data-state) => label. */
        $filters = (array) apply_filters('stackless_edd_dashboard_filters', ['all' => __('All', 'stackless-lite-edd'), 'on' => __('On', 'stackless-lite-edd'), 'off' => __('Off', 'stackless-lite-edd')]);
        foreach ($filters as $key => $label) {
            printf('<button type="button" class="stackless-filter%s" data-filter="%s" aria-pressed="%s">%s</button>', $key === 'all' ? ' is-active' : '', esc_attr($key), $key === 'all' ? 'true' : 'false', esc_html($label));
        }
        echo '</div>';
        /* translators: 1: enabled count, 2: total */
        echo '<span class="stackless-count" id="stackless-module-count">' . esc_html(sprintf(__('%1$d of %2$d on', 'stackless-lite-edd'), $enabled, count($all))) . '</span>';
        echo '</div>';

        foreach ($this->byGroup() as $group => $mods) {
            $label = $this->groups()[$group] ?? ucfirst($group);
            echo '<section class="stackless-group" data-group="' . esc_attr($group) . '">';
            echo '<h2 class="stackless-group__title">' . Icons::svg(Icons::GROUPS[$group] ?? 'sparkles', 18) . esc_html($label) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput
            echo '<div class="stackless-grid">';
            foreach ($mods as $id => $module) {
                $this->card($id, $module);
            }
            echo '</div></section>';
        }
        /**
         * Prints extra dashboard sections after the module groups. Sections use .stackless-group and cards
         * .stackless-card with data-state and data-search, so the search box and filters cover them.
         *
         * @param array<string,string> $groups group id => label
         */
        do_action('stackless_edd_dashboard_after_groups', $this->groups());
        echo '<p class="stackless-empty" hidden>' . esc_html__('No modules match your search.', 'stackless-lite-edd') . '</p>';
        echo '</div>';
    }

    private function card(string $id, Module $module): void
    {
        $on = $this->modules->isEnabled($id);
        $needs = $this->modules->dependencyNote($id, $this->modules->enabledIds());
        $blocked = $on ? ($needs ?? $this->modules->blockedReason($id)) : $this->modules->setupFailure($id);
        $settings = $on && $module->settingsFields() ? self::url($id) : '';
        $switchId = 'stackless-switch-' . $id;
        printf(
            '<article class="stackless-card%s" data-module="%s" data-state="%s" data-search="%s">',
            $on ? ' is-on' : '',
            esc_attr($id),
            $on ? 'on' : 'off',
            esc_attr(strtolower($module->title() . ' ' . $module->description() . ' ' . $module->group()))
        );
        echo '<div class="stackless-card__head">';
        echo '<span class="stackless-card__icon">' . Icons::svg(Icons::forModule($id, $module->group()), 22) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<h3 class="stackless-card__title"><label for="' . esc_attr($switchId) . '">' . esc_html($module->title()) . '</label></h3>';
        printf(
            '<button type="button" role="switch" id="%s" class="stackless-switch" aria-checked="%s" data-module="%s"><span class="stackless-switch__track" aria-hidden="true"><span class="stackless-switch__thumb"></span></span><span class="screen-reader-text">%s</span></button>',
            esc_attr($switchId),
            $on ? 'true' : 'false',
            esc_attr($id),
            /* translators: %s: module name */
            esc_html(sprintf(__('Enable %s', 'stackless-lite-edd'), $module->title()))
        );
        echo '</div>';
        echo '<p class="stackless-card__desc">' . esc_html($module->description()) . '</p>';
        echo '<div class="stackless-card__foot">';
        if ($blocked) {
            echo '<span class="stackless-card__blocked"' . ($needs ? ' data-needs' : '') . (!$on ? ' data-setup' : '') . '>' . Icons::svg('info-circle', 16) . esc_html($blocked) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
        }
        echo Documentation::link($id, __('Docs', 'stackless-lite-edd'), 'stackless-card__docs'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Documentation::link().
        $screen = $module->screenUrl();
        if ($screen !== '') {
            // Shown while the module is on (its screen exists only then); admin.js toggles it with the switch.
            printf(
                '<a class="stackless-card__link stackless-card__link--open"%s href="%s">%s</a>',
                $on ? '' : ' hidden',
                esc_url($screen),
                esc_html__('Open', 'stackless-lite-edd')
            );
        }
        printf(
            '<a class="stackless-card__link stackless-card__link--settings"%s href="%s">%s%s</a>',
            $settings === '' ? ' hidden' : '',
            esc_url($settings ?: self::url($id)),
            esc_html__('Settings', 'stackless-lite-edd'),
            Icons::svg('chevron-right', 16) // phpcs:ignore WordPress.Security.EscapeOutput
        );
        echo '</div></article>';
    }

    /* ----------------------------- Settings --------------------------- */

    public function renderSettings(): void
    {
        $this->maybeFlush();
        $configurable = $this->byGroup(function (Module $m) {
            return $m->id() !== self::LICENSE_MODULE && $this->modules->isEnabled($m->id()) && $m->settingsFields();
        });
        $requested = isset($_GET['module']) ? sanitize_key(wp_unslash($_GET['module'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $current = null;
        foreach ($configurable as $mods) {
            if ($requested !== '' && isset($mods[$requested])) {
                $current = $mods[$requested];
                break;
            }
            if ($requested === '' && !$current) {
                $current = reset($mods) ?: null;
            }
        }

        /**
         * Filters the main panel of the Settings screen. Markup returned here (escaped by the callback)
         * replaces the module form, and no module is marked current in the sidebar.
         */
        $panel = (string) apply_filters('stackless_edd_settings_panel', '');
        // Extra sidebar groups (stackless_edd_settings_sidebar prints them after the module groups).
        ob_start();
        do_action('stackless_edd_settings_sidebar');
        $sidebarExtra = (string) ob_get_clean();
        if ($panel !== '') {
            $current = null;
        }

        echo '<div class="wrap stackless-admin stackless-screen stackless-settings">';
        UI::header(['title' => __('Settings', 'stackless-lite-edd'), 'description' => __('Configure the modules you have switched on.', 'stackless-lite-edd'), 'docs' => 'dashboard']);
        $this->notices();

        if (!$configurable && $panel === '' && $sidebarExtra === '') {
            echo UI::emptyState(__('No settings yet', 'stackless-lite-edd'), __('Switch on a module from the Dashboard to configure it here.', 'stackless-lite-edd'), [__('Open Dashboard', 'stackless-lite-edd'), self::url()], 'dashboard'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in UI::emptyState().
            echo '</div>';
            return;
        }

        echo '<div class="stackless-layout">';
        // The module list prints twice: a sidebar on wide screens and, under 782px, one folded
        // "Modules: current" disclosure above the form (CSS picks one), so phones see the form first.
        ob_start();
        foreach ($configurable as $group => $mods) {
            echo '<p class="stackless-sidebar__group">' . esc_html($this->groups()[$group] ?? ucfirst($group)) . '</p><ul>';
            foreach ($mods as $id => $module) {
                $active = $current && $current->id() === $id;
                printf(
                    '<li><a href="%s" class="stackless-sidebar__link%s"%s>%s<span>%s</span></a></li>',
                    esc_url(self::url($id)),
                    $active ? ' is-current' : '',
                    $active ? ' aria-current="page"' : '',
                    Icons::svg(Icons::forModule($id, $module->group()), 18), // phpcs:ignore WordPress.Security.EscapeOutput
                    esc_html($module->title())
                );
            }
            echo '</ul>';
        }
        echo $sidebarExtra; // phpcs:ignore WordPress.Security.EscapeOutput -- printed and escaped by the hooked callbacks.
        $sidebar = (string) ob_get_clean();
        echo '<nav class="stackless-sidebar" aria-label="' . esc_attr__('Modules', 'stackless-lite-edd') . '">' . $sidebar . '</nav>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        echo '<details class="stackless-sidebar-compact"><summary><span class="stackless-sidebar-compact__label">' . esc_html__('Modules', 'stackless-lite-edd') . '</span>'
            . ($current ? '<span class="stackless-sidebar-compact__current">' . esc_html($current->title()) . '</span>' : '')
            . '</summary><nav aria-label="' . esc_attr__('Modules', 'stackless-lite-edd') . '">' . $sidebar . '</nav></details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

        echo '<div class="stackless-main">';
        if ($panel !== '') {
            echo $panel; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the filter callback.
        } elseif (!$configurable) {
            echo '<div class="stackless-panel stackless-panel--empty"><p>' . esc_html__('Switch on a module from the Dashboard to configure it here.', 'stackless-lite-edd') . '</p></div>';
        } elseif (!$current) {
            echo '<div class="stackless-panel"><p>' . esc_html__('That module is switched off or has no settings.', 'stackless-lite-edd') . '</p></div>';
        } else {
            $this->moduleForm($current);
        }
        echo '</div></div></div>';
    }

    private function moduleForm(Module $module): void
    {
        echo '<div class="stackless-panel">';
        echo '<div class="stackless-panel__head"><span class="stackless-card__icon">' . Icons::svg(Icons::forModule($module->id(), $module->group()), 22) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<div><h2>' . esc_html($module->title()) . '</h2><p>' . esc_html($module->description()) . '</p></div>';
        $docs = Documentation::link($module->id(), sprintf(/* translators: %s: module name */ __('How to set up %s', 'stackless-lite-edd'), $module->title()));
        if ($docs !== '') {
            echo '<p class="stackless-panel__docs">' . Icons::svg('book', 16) . $docs . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- local SVG; link escaped in Documentation::link().
        }
        echo '</div>';
        echo '<form method="post" action="" class="stackless-form">';
        wp_nonce_field('stackless_edd_settings', 'stackless_edd_settings_nonce');
        echo '<input type="hidden" name="stackless_edd_module" value="' . esc_attr($module->id()) . '">';
        Fields::output($module->settingsFields());
        do_action('stackless_edd_settings_after_' . $module->id());
        /**
         * Whether a module's settings form shows "Save changes". Return false for a screen with nothing to save.
         *
         * @param bool   $show
         * @param string $module Module id.
         */
        if (apply_filters('stackless_edd_settings_show_save', true, $module->id())) {
            echo '<div class="stackless-form__actions">';
            submit_button(__('Save changes', 'stackless-lite-edd'), 'primary', 'submit', false);
            echo '</div>';
        }
        echo '</form></div>';
    }

    /* ------------------------------ License --------------------------- */

    public function renderLicense(): void
    {
        $module = $this->modules->get(self::LICENSE_MODULE);
        echo '<div class="wrap stackless-admin stackless-screen stackless-license">';
        UI::header(['title' => __('License', 'stackless-lite-edd'), 'description' => __('Activate your license for automatic updates and support. Every feature works without it.', 'stackless-lite-edd'), 'docs' => self::LICENSE_MODULE]);
        $active = $module && $this->modules->isEnabled(self::LICENSE_MODULE);
        // The license screen shows its own result notices; skip "Settings saved." when one is waiting.
        if ($active && method_exists($module, 'hasFlash') && $module->hasFlash()) {
            Fields::printErrors();
        } else {
            $this->notices();
        }
        if ($active && method_exists($module, 'renderScreen')) {
            $module->renderScreen();
        } elseif ($active && $module->settingsFields()) {
            echo '<div class="stackless-narrow">';
            $this->moduleForm($module);
            echo '</div>';
        } else {
            echo '<div class="stackless-narrow"><div class="stackless-panel"><p>' . esc_html__('Turn on the License & Updates module on the Dashboard to manage your license.', 'stackless-lite-edd') . '</p></div></div>';
        }
        echo '</div>';
    }

    /* ------------------------------ Emails ---------------------------- */

    /** @return array<int,array<string,mixed>> settings fields for one email */
    private function emailFields(\StacklessEDD\Core\Email $email): array
    {
        $option = $email->optionName();
        $defaults = $email->defaults();
        $fields = [
            ['type' => 'title', 'title' => $email->title(), 'desc' => $email->description()],
            ['id' => $option . '[enabled]', 'type' => 'checkbox', 'title' => __('Enable', 'stackless-lite-edd'), 'desc' => __('Send this email', 'stackless-lite-edd'), 'default' => $email->enabledByDefault() ? 'yes' : 'no'],
        ];
        if (!$email->isCustomerEmail()) {
            $fields[] = ['id' => $option . '[recipient]', 'type' => 'text', 'title' => __('Recipients', 'stackless-lite-edd'), 'desc' => __('Comma-separated. Empty uses the admin notification emails from Downloads → Settings → Emails.', 'stackless-lite-edd'), 'placeholder' => $email->adminRecipients()];
        }
        // A designed email's wording is edited in its template's editor (EmailTemplates), not here.
        if (!$email->isDesigned()) {
            /* translators: %s: list of placeholders */
            $help = sprintf(__('Leave empty for the default. Placeholders: %s', 'stackless-lite-edd'), implode(' ', $email->placeholders()));
            $fields[] = ['id' => $option . '[subject]', 'type' => 'text', 'title' => __('Subject', 'stackless-lite-edd'), 'placeholder' => $defaults['subject'], 'desc' => $help];
            $fields[] = ['id' => $option . '[heading]', 'type' => 'text', 'title' => __('Heading', 'stackless-lite-edd'), 'placeholder' => $defaults['heading'], 'desc' => $help];
        }
        $fields[] = ['type' => 'sectionend'];
        return $fields;
    }

    public function saveEmail(): void
    {
        if (empty($_POST['stackless_edd_email_nonce']) || !current_user_can(self::CAP)) {
            return;
        }
        check_admin_referer('stackless_edd_email', 'stackless_edd_email_nonce');
        $id = isset($_POST['stackless_edd_email']) ? sanitize_key(wp_unslash($_POST['stackless_edd_email'])) : '';
        $email = \StacklessEDD\Core\Emails::get($id);
        if (!$email) {
            return;
        }
        Fields::save($this->emailFields($email));
        wp_safe_redirect(add_query_arg(['page' => self::EMAILS, 'email' => $id, 'updated' => '1'], admin_url('admin.php')));
        exit;
    }

    /**
     * Stackless → Emails: one email's subject and heading form (?email=<id>), else the template
     * editor's list of designed emails with the other emails below it (EmailTemplates), else the list.
     */
    public function renderEmails(): void
    {
        $emails = \StacklessEDD\Core\Emails::all();
        $requested = isset($_GET['email']) ? sanitize_key(wp_unslash($_GET['email'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $templates = self::EMAIL_TEMPLATES;
        $editor = class_exists($templates);
        if ($requested !== '' && isset($emails[$requested]) && !$emails[$requested]->isDesigned() && !current_user_can(self::CAP)) {
            wp_die(esc_html__('Only store managers can change this email.', 'stackless-lite-edd'), '', ['response' => 403]);
        }
        if ($editor && !($requested !== '' && isset($emails[$requested]) && !$emails[$requested]->isDesigned())) {
            $templates::screen($emails, [$this, 'emailsTable']);
            return;
        }
        echo '<div class="wrap stackless-admin stackless-screen stackless-emails">';
        UI::header(['title' => __('Emails', 'stackless-lite-edd'), 'description' => __('Every email the modules you switched on can send. They use your EDD email template.', 'stackless-lite-edd'), 'docs' => 'emails']);
        $this->notices();

        if ($requested !== '' && isset($emails[$requested])) {
            $email = $emails[$requested];
            echo '<div class="stackless-narrow"><p class="stackless-header__back"><a href="' . esc_url(admin_url('admin.php?page=' . self::EMAILS)) . '">&larr; ' . esc_html__('All emails', 'stackless-lite-edd') . '</a></p>';
            echo '<div class="stackless-panel"><form method="post" action="" class="stackless-form">';
            wp_nonce_field('stackless_edd_email', 'stackless_edd_email_nonce');
            echo '<input type="hidden" name="stackless_edd_email" value="' . esc_attr($email->id()) . '">';
            Fields::output($this->emailFields($email));
            echo '<div class="stackless-form__actions">';
            submit_button(__('Save changes', 'stackless-lite-edd'), 'primary', 'submit', false);
            echo '</div></form></div></div></div>';
            return;
        }

        if (!$emails) {
            echo UI::emptyState(__('No emails yet', 'stackless-lite-edd'), __('Switch on a module that sends email (Subscriptions, Software Licensing, Invoices, Quotes) to manage its emails here.', 'stackless-lite-edd'), [__('Open Dashboard', 'stackless-lite-edd'), self::url()], 'emails'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in UI::emptyState().
            echo '</div>';
            return;
        }
        $this->emailsTable($emails);
        echo '</div>';
    }

    /**
     * The list of Stackless emails with their own subject and heading form.
     *
     * @param array<string,\StacklessEDD\Core\Email> $emails id => email.
     */
    public function emailsTable(array $emails): void
    {
        echo '<div class="stackless-panel stackless-panel--flush"><div class="stackless-table-scroll"><table class="widefat striped stackless-table"><thead><tr>';
        echo '<th scope="col">' . esc_html__('Email', 'stackless-lite-edd') . '</th><th scope="col">' . esc_html__('Module', 'stackless-lite-edd') . '</th><th scope="col">' . esc_html__('Recipient', 'stackless-lite-edd') . '</th><th scope="col">' . esc_html__('Status', 'stackless-lite-edd') . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__('Actions', 'stackless-lite-edd') . '</span></th>';
        echo '</tr></thead><tbody>';
        $manager = current_user_can(self::CAP);
        foreach ($emails as $id => $email) {
            if (!$manager && !$email->isDesigned()) {
                continue; // Email designers edit designed emails only.
            }
            $module = $this->modules->get($email->module());
            $url = $email->editUrl();
            echo '<tr>';
            echo '<td><a href="' . esc_url($url) . '"><strong>' . esc_html($email->title()) . '</strong></a><br><span class="description">' . esc_html($email->description()) . '</span></td>';
            echo '<td>' . esc_html($module ? $module->title() : $email->module()) . '</td>';
            echo '<td>' . esc_html($email->isCustomerEmail() ? __('Customer', 'stackless-lite-edd') : $email->adminRecipients()) . '</td>';
            echo '<td>' . ($email->isEnabled() ? '<span class="stackless-badge stackless-badge--on">' . esc_html__('On', 'stackless-lite-edd') . '</span>' : '<span class="stackless-badge">' . esc_html__('Off', 'stackless-lite-edd') . '</span>') . '</td>';
            echo '<td><a class="button" href="' . esc_url($url) . '">' . esc_html__('Manage', 'stackless-lite-edd') . '</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
    }
}
