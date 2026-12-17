<?php

namespace StacklessEDD\Core;

defined('ABSPATH') || exit;

/**
 * Cross-request mutex on a row of the options table, for work that charges, issues or emails once.
 *
 * add_option() is not a lock: it reads the option, then writes with INSERT … ON DUPLICATE KEY UPDATE,
 * so two workers that both read "missing" both get true, and a stale notoptions cache in a long-running
 * worker (Action Scheduler batches) overwrites a lock another worker holds. Here a lock is an
 * INSERT IGNORE on the unique option_name index, so exactly one request wins. Each holder writes
 * "{time}:{token}": a lock left by a request that died is taken over with a compare-and-swap once it is
 * older than its time to live, and a holder whose lock was taken over can only release its own row.
 *
 * The rows bypass the options cache on purpose and are never read with get_option(). A value cast to
 * int still gives the time it was taken, so older readers of the same row keep working.
 */
final class Lock
{
    /**
     * @param string $name Option name of the lock row (191 characters at most).
     * @param int    $ttl  Seconds after which a held lock counts as abandoned; 0 = never taken over.
     * @return string|null The owner token to pass to release(), or null while another request holds it.
     */
    public static function acquire(string $name, int $ttl = 300): ?string
    {
        global $wpdb;
        $token = time() . ':' . bin2hex(random_bytes(10));
        if (self::insert($name, $token)) {
            return $token;
        }
        if ($ttl <= 0) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $current = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
        if ($current === null) {
            // Released between the two queries: one more try with a fresh token, still atomic.
            $retry = time() . ':' . bin2hex(random_bytes(10));
            return self::insert($name, $retry) ? $retry : null;
        }
        $since = (int) $current;
        if ($since > 0 && $since >= time() - $ttl) {
            return null;
        }
        // Abandoned by a request that died: take it over only if nobody else did first.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $taken = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, (string) $current));
        self::forgetCache($name);
        return $taken ? $token : null;
    }

    /** Release the lock, but only while $token still owns it. */
    public static function release(string $name, string $token): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete($wpdb->options, ['option_name' => $name, 'option_value' => $token]);
        self::forgetCache($name);
    }

    /** Remove the row whoever holds it (an expiring claim, or cleanup). */
    public static function clear(string $name): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete($wpdb->options, ['option_name' => $name]);
        self::forgetCache($name);
    }

    /** Keep a long job's lock fresh so it is not taken over while it still runs. */
    public static function touch(string $name, string $token): ?string
    {
        global $wpdb;
        $fresh = time() . ':' . substr($token, (int) strpos($token, ':') + 1);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $updated = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $fresh, $name, $token));
        return $updated ? $fresh : null;
    }

    /** INSERT IGNORE on the unique option_name index: true only for the one request that wrote the row. */
    private static function insert(string $name, string $token): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $written = (bool) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $token));
        if ($written) {
            self::forgetCache($name);
        }
        return $written;
    }

    /** Older code read some of these rows with get_option(): drop what this request cached about them. */
    private static function forgetCache(string $name): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($name, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }
}
