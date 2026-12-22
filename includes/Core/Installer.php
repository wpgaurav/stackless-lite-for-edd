<?php

namespace StacklessEDD\Core;

defined('ABSPATH') || exit;

final class Installer
{
    /** Set to STACKLESS_EDD_VERSION only once every module has installed for that version. */
    public const VERSION_OPTION = 'stackless_edd_db_version';
    /** Module id => plugin version its install() last completed for. */
    public const MODULES_OPTION = 'stackless_edd_module_db_versions';
    /** Module id => ['title' => string, 'error' => string] for modules whose last install attempt failed. */
    public const FAILURES_OPTION = 'stackless_edd_install_failures';
    /** Held while a request merges its results into the options above. Never read with get_option(). */
    public const LOCK_OPTION = 'stackless_edd_install_lock';
    /** A lock older than this was left by a request that died and can be taken over. */
    private const LOCK_TTL = 30;
    /** Storefront requests retry a module whose install failed at most this often (admin, cron and WP-CLI always retry). */
    public const RETRY_AFTER = 600;
    /** When storefront requests may next retry failed installs. Never read before a failure exists. */
    public const RETRY_OPTION = 'stackless_edd_install_retry_at';
    /** Module id => tables its install() last asked dbDelta() to create, so a health check can see one go missing later. */
    public const TABLES_OPTION = 'stackless_edd_module_tables';

    /** @var int Seconds a request waits for another one to finish recording before it gives up. */
    private static $lockWait = 5;

    public static function activate(): void
    {
        // Modules install on the next load, when Easy Digital Downloads is available.
        delete_option(self::VERSION_OPTION);
        delete_option(self::MODULES_OPTION);
        LiveStore::activate();
        Account::install();
        flush_rewrite_rules(false);
    }

    public static function deactivate(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            // Leave subscription schedules intact; only clear housekeeping.
            as_unschedule_all_actions('stackless_edd_housekeeping');
        }
        flush_rewrite_rules(false);
    }

    /**
     * Runs install() for each module not yet installed for this version. Modules that
     * succeed are recorded and skipped next time; failures are retried on the next
     * request, and the global version only advances when none remain.
     *
     * Concurrent requests can upgrade at the same moment. Each one merges its own results into
     * what is stored, module by module, so a request that finishes last neither drops another's
     * results nor leaves the version current next to a failure that would then never be retried.
     */
    public static function maybeUpgrade(ModuleRegistry $modules): void
    {
        if (get_option(self::VERSION_OPTION) === STACKLESS_EDD_VERSION) {
            return;
        }
        Account::install();
        $versions = get_option(self::MODULES_OPTION, []);
        $versions = is_array($versions) ? $versions : [];
        // A module whose install keeps failing (a missing database permission, say) must not slow every
        // storefront page: shoppers' requests retry it at most every RETRY_AFTER seconds.
        $failed = get_option(self::FAILURES_OPTION, []);
        $skip = is_array($failed) && $failed && self::isStorefrontRequest() && (int) get_option(self::RETRY_OPTION, 0) > time() ? $failed : [];
        $installed = [];
        $failures = [];
        foreach ($modules->all() as $id => $module) {
            if (($versions[$id] ?? '') === STACKLESS_EDD_VERSION || isset($skip[$id])) {
                continue;
            }
            try {
                self::install($module);
                $installed[] = (string) $id;
            } catch (\Throwable $e) {
                $failures[$id] = ['title' => $module->title(), 'error' => $e->getMessage()];
                Logger::log($id, 'Install failed: ' . $e->getMessage(), 'error');
            }
        }
        if (!self::record(array_keys($modules->all()), $installed, $failures)) {
            // Nothing was recorded and the version stays behind, so the next request installs again.
            Logger::log('core', 'Module install results were not recorded: another request held the install lock.', 'warning');
            return;
        }
        if ($installed) {
            // Endpoints registered by modules need a fresh rewrite map.
            add_action('init', function () {
                flush_rewrite_rules(false);
            }, 99);
        }
    }

    /**
     * Merges one request's results into the stored state under a lock: re-reads what other
     * requests recorded, applies this request's modules on top (the latest attempt at a module
     * wins), and marks the version current only when every module is current with no failure.
     *
     * @param string[] $ids Every registered module id.
     * @param string[] $installed Modules this request installed.
     * @param array<string,array{title:string,error:string}> $failures Modules this request failed.
     * @return bool False when the lock could not be taken and nothing was written.
     */
    private static function record(array $ids, array $installed, array $failures): bool
    {
        if (!self::lock()) {
            return false;
        }
        try {
            $versions = self::stored(self::MODULES_OPTION);
            $stored = self::stored(self::FAILURES_OPTION);
            foreach ($installed as $id) {
                $versions[$id] = STACKLESS_EDD_VERSION;
                unset($stored[$id]);
            }
            foreach ($failures as $id => $failure) {
                unset($versions[$id]);
                $stored[$id] = $failure;
            }
            // A module removed since it failed has nothing left to retry.
            $stored = array_intersect_key($stored, array_flip($ids));
            $pending = array_filter($ids, static function ($id) use ($versions): bool {
                return ($versions[$id] ?? '') !== STACKLESS_EDD_VERSION;
            });
            $current = !$stored && !$pending;
            if (!$current) {
                // First, so the version never reads as current next to a failure, even if this request dies here.
                delete_option(self::VERSION_OPTION);
            }
            update_option(self::MODULES_OPTION, $versions, false);
            if ($stored) {
                update_option(self::FAILURES_OPTION, $stored, false);
                update_option(self::RETRY_OPTION, time() + self::RETRY_AFTER, false);
                add_action('admin_notices', [self::class, 'failureNotice']);
            } else {
                delete_option(self::FAILURES_OPTION);
                delete_option(self::RETRY_OPTION);
            }
            if ($current) {
                update_option(self::VERSION_OPTION, STACKLESS_EDD_VERSION, false);
            }
        } finally {
            self::unlock();
        }
        return true;
    }

    /** A shopper's page view: not the dashboard, an AJAX or REST call, a scheduled job or WP-CLI. */
    private static function isStorefrontRequest(): bool
    {
        if ((defined('WP_CLI') && WP_CLI) || (function_exists('wp_doing_cron') && wp_doing_cron())) {
            return false;
        }
        return !(function_exists('is_admin') && is_admin()) && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    /** An option as stored now, not as this request cached it: another request may have written it since. */
    private static function stored(string $name): array
    {
        wp_cache_delete($name, 'options');
        $missing = wp_cache_get('notoptions', 'options');
        if (is_array($missing) && isset($missing[$name])) {
            unset($missing[$name]);
            wp_cache_set('notoptions', $missing, 'options');
        }
        $value = get_option($name, []);
        return is_array($value) ? $value : [];
    }

    /**
     * Cross-request mutex: an INSERT IGNORE on the options table's unique option_name, so exactly
     * one request wins. Waits up to $lockWait seconds; the holder only merges and writes options.
     */
    private static function lock(): bool
    {
        global $wpdb;
        $deadline = microtime(true) + self::$lockWait;
        while (true) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK_OPTION, (string) time()))) {
                return true;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $since = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION));
            // Abandoned by a request that died; take it over only if nobody else did first.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ($since > 0 && $since < time() - self::LOCK_TTL && $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), self::LOCK_OPTION, (string) $since))) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(100000);
        }
    }

    private static function unlock(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete($wpdb->options, ['option_name' => self::LOCK_OPTION]);
    }

    /**
     * Runs a module's install() and fails it when a table it passed to dbDelta() is missing
     * afterwards, with the database's reason for the CREATE TABLE that failed.
     */
    public static function install(Module $module): void
    {
        global $wpdb;
        $tables = [];
        // dbDelta() reports nothing on failure, so note every table it was asked to create.
        $record = static function ($queries) use (&$tables) {
            foreach (array_keys((array) $queries) as $table) {
                $tables[] = (string) $table;
            }
            return $queries;
        };
        // Every query resets wpdb's last_error, so read each one before the next query runs.
        $errors = [];
        $started = false;
        $watch = static function ($query) use (&$errors, &$started) {
            if ($started) {
                self::noteError($errors);
            }
            $started = true; // the error left before install() belongs to an earlier query
            return $query;
        };
        add_filter('dbdelta_create_queries', $record, PHP_INT_MAX);
        add_filter('query', $watch, PHP_INT_MAX);
        try {
            $module->install();
        } finally {
            remove_filter('dbdelta_create_queries', $record, PHP_INT_MAX);
            remove_filter('query', $watch, PHP_INT_MAX);
        }
        if (!$tables) {
            self::rememberTables($module->id(), []);
            return;
        }
        $last = (string) $wpdb->last_error; // read before the checks below reset it
        if ($started) {
            self::noteError($errors);
        }
        $missing = array_values(array_filter(array_unique($tables), static function (string $table): bool {
            return !self::tableExists($table);
        }));
        if ($missing) {
            $reasons = [];
            foreach ($missing as $table) {
                $reason = $errors[strtolower($table)] ?? $last;
                if ($reason !== '') {
                    $reasons[$reason] = true;
                }
            }
            // The message is stored in the failures option and escaped where the admin notice prints it.
            throw new \RuntimeException(sprintf('Table %s was not created.%s', implode(', ', $missing), $reasons ? ' Database error: ' . implode('; ', array_keys($reasons)) : '')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        self::rememberTables($module->id(), array_values(array_unique($tables)));
    }

    /**
     * Keeps the tables a module created, written only when they changed. Two installs finishing at
     * the same moment can drop each other's entry; that only skips a module in the health check until
     * its next install, it never reports a table as missing.
     *
     * @param string[] $tables
     */
    private static function rememberTables(string $id, array $tables): void
    {
        $known = get_option(self::TABLES_OPTION, []);
        $known = is_array($known) ? $known : [];
        if ((array) ($known[$id] ?? []) === $tables) {
            return;
        }
        $known = self::stored(self::TABLES_OPTION);
        if ($tables) {
            $known[$id] = $tables;
        } else {
            unset($known[$id]);
        }
        update_option(self::TABLES_OPTION, $known, false);
    }

    /**
     * Read only: the tables that the given modules created at their last install and that are gone
     * now (a partial restore, a manual cleanup). One SHOW TABLES query; nothing is installed or repaired.
     *
     * @param string[] $ids Module ids to check (the enabled ones).
     * @return array<string,string[]> module id => missing tables
     */
    public static function missingTables(array $ids): array
    {
        global $wpdb;
        $known = get_option(self::TABLES_OPTION, []);
        if (!is_array($known) || !$known) {
            return [];
        }
        $known = array_intersect_key($known, array_flip($ids));
        if (!$known) {
            return [];
        }
        $prefix = (string) $wpdb->prefix;
        foreach ($known as $tables) {
            foreach ((array) $tables as $table) {
                if (stripos((string) $table, $prefix) !== 0) {
                    $prefix = ''; // a table outside this site's prefix: list them all
                }
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see the live schema.
        $found = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
        if (!is_array($found) || !$found) {
            return []; // the query failed: the options table itself matches, so the list is never empty
        }
        // Case-insensitive: lower_case_table_names can lowercase what SHOW TABLES returns.
        $present = array_flip(array_map('strtolower', array_map('strval', $found)));
        $missing = [];
        foreach ($known as $id => $tables) {
            foreach ((array) $tables as $table) {
                if (is_string($table) && $table !== '' && !isset($present[strtolower($table)])) {
                    $missing[(string) $id][] = $table;
                }
            }
        }
        return $missing;
    }

    /** Keeps the database's error for the query that just ran when it was a CREATE TABLE, keyed by lowercased table. */
    private static function noteError(array &$errors): void
    {
        global $wpdb;
        $error = (string) $wpdb->last_error;
        if ($error !== '' && preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([^\s`(]+)/i', (string) $wpdb->last_query, $match)) {
            $errors[strtolower($match[1])] = $error;
        }
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- install check that must see the live schema.
        // Case-insensitive: lower_case_table_names can lowercase what SHOW TABLES returns.
        return is_string($found) && strcasecmp($found, $table) === 0;
    }

    public static function failureNotice(): void
    {
        $failures = get_option(self::FAILURES_OPTION, []);
        if (!is_array($failures) || !$failures || !current_user_can('manage_shop_settings')) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>' . esc_html__('Stackless could not finish setting up these modules:', 'stackless-lite-edd') . '</strong></p><ul>';
        foreach ($failures as $id => $failure) {
            $title = is_array($failure) && !empty($failure['title']) ? (string) $failure['title'] : (string) $id;
            $error = is_array($failure) && isset($failure['error']) ? (string) $failure['error'] : '';
            echo '<li><strong>' . esc_html($title) . '</strong>' . ($error !== '' ? ': ' . esc_html($error) : '') . '</li>';
        }
        echo '</ul><p>' . esc_html__('Setup will retry on the next page load. See Downloads → Tools → Debug Log (stackless-edd-*).', 'stackless-lite-edd') . '</p></div>';
    }
}
