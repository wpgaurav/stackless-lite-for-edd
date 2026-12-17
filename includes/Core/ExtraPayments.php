<?php

namespace StacklessEDD\Core;

use EDD\Orders\Order;

defined('ABSPATH') || exit;

/**
 * Payments a provider took that their order was not waiting for: a replaced checkout paid later,
 * a payment after the buyer switched method, a second payment on a paid order.
 *
 * Each is noted on its order, which is held while it still awaits payment, and stays in an admin
 * notice, with the payment id to refund, until it is refunded or the merchant marks it handled.
 */
final class ExtraPayments
{
    public const OPTION = 'stackless_edd_extra_payments';
    public const ACTION = 'stackless_edd_extra_payment_done';

    /** Order meta, one row per payment flagged on the order, kept so a redelivery is noted once. */
    public const META = '_stackless_edd_extra_payment';

    /** Order meta, one row per subscription an extra payment started: never the order's own. */
    public const META_SUBSCRIPTION = '_stackless_edd_extra_subscription';

    private const CAPABILITY = 'edit_shop_payments';

    public static function boot(): void
    {
        add_action('admin_notices', [self::class, 'notice']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    /** @return array<string,array<string,mixed>> payment id => what is known about it */
    public static function all(): array
    {
        $all = get_option(self::OPTION, []);
        return is_array($all) ? $all : [];
    }

    /**
     * Record a payment the order was not waiting for. Call with the order's lock held.
     *
     * @param string $paymentId    The provider's payment id, the one to refund.
     * @param int    $minor        What was paid, in the lowest denomination (0 when not known).
     * @param string $amount       The same as plain text, '' when not known.
     * @param bool   $testOnLive   A test payment on a live order: noted, never holds the order.
     * @param string $subscription The provider's subscription it started, to cancel there.
     */
    public static function flag(string $provider, Order $order, string $paymentId, int $minor, string $amount, bool $testOnLive = false, string $subscription = ''): string
    {
        $orderId = (int) $order->id;
        if ($paymentId === '') {
            return 'extra payment';
        }
        $seen = in_array($paymentId, array_map('strval', (array) edd_get_order_meta($orderId, self::META, false)), true);
        // A provider may name the subscription only in a later event about the same payment.
        $named = $subscription !== '' && !self::extraSubscription($orderId, $subscription);
        if ($seen && !$named) {
            return 'extra payment';
        }
        if ($named) {
            edd_add_order_meta($orderId, self::META_SUBSCRIPTION, $subscription);
        }

        $row = [
            'provider' => $provider,
            'order' => $orderId,
            'minor' => $minor,
            'amount' => $amount,
            'test' => $testOnLive,
            'subscription' => $subscription,
        ];
        if ($seen) {
            self::change(static function (array $all) use ($paymentId, $subscription): array {
                if (isset($all[$paymentId])) {
                    $all[$paymentId]['subscription'] = $subscription;
                }
                return $all;
            });
            stackless_edd_add_order_note($orderId, self::sentence($paymentId, $row));
            return 'extra payment';
        }
        edd_add_order_meta($orderId, self::META, $paymentId);
        self::change(static function (array $all) use ($paymentId, $row): array {
            $all[$paymentId] = $row;
            return $all;
        });

        stackless_edd_add_order_note($orderId, self::sentence($paymentId, $row));
        $fresh = edd_get_order($orderId);
        // Held, so it is neither delivered nor charged again before the merchant has looked.
        if (!$testOnLive && $fresh instanceof Order && in_array((string) $fresh->status, edd_recoverable_order_statuses(), true)) {
            edd_update_order_status($orderId, 'on_hold');
        }
        return 'extra payment';
    }

    /** Whether a payment was flagged on this order and then refunded or handled: it never pays the order. */
    public static function handled(int $orderId, string $paymentId): bool
    {
        return $paymentId !== '' && !isset(self::all()[$paymentId])
            && in_array($paymentId, array_map('strval', (array) edd_get_order_meta($orderId, self::META, false)), true);
    }

    public static function hasExtra(int $orderId): bool
    {
        return (bool) array_filter((array) edd_get_order_meta($orderId, self::META, false));
    }

    /** Whether an extra payment started this subscription. Kept after the payment is refunded or handled. */
    public static function extraSubscription(int $orderId, string $id): bool
    {
        return $id !== '' && in_array($id, array_map('strval', (array) edd_get_order_meta($orderId, self::META_SUBSCRIPTION, false)), true);
    }

    /** Forget a payment. False when it was not listed. */
    public static function resolve(string $paymentId): bool
    {
        if ($paymentId === '' || !isset(self::all()[$paymentId])) {
            return false;
        }
        self::change(static function (array $all) use ($paymentId): array {
            unset($all[$paymentId]);
            return $all;
        });
        return true;
    }

    /**
     * A refund the provider reported: a listed payment is forgotten once it is refunded in full.
     *
     * @return bool Whether the refund is of a listed payment, and so not of the order's own.
     */
    public static function refunded(string $paymentId, int $minor): bool
    {
        $row = self::all()[$paymentId] ?? null;
        if ($paymentId === '' || !is_array($row)) {
            return false;
        }
        if ($minor >= max(1, (int) ($row['minor'] ?? 0))) {
            self::resolve($paymentId);
        }
        return true;
    }

    /** The merchant handled it by hand. */
    public static function dismiss(string $paymentId): bool
    {
        $row = self::all()[$paymentId] ?? null;
        if (!is_array($row) || !current_user_can(self::CAPABILITY) || !self::resolve($paymentId)) {
            return false;
        }
        /* translators: %s: payment id */
        stackless_edd_add_order_note((int) ($row['order'] ?? 0), sprintf(__('Extra payment %s was marked as handled.', 'stackless-lite-edd'), $paymentId));
        return true;
    }

    public static function handle(): void
    {
        $paymentId = isset($_GET['payment']) ? sanitize_text_field(wp_unslash($_GET['payment'])) : '';
        check_admin_referer(self::ACTION . $paymentId);
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to do that.', 'stackless-lite-edd'), '', ['response' => 403]);
        }
        self::dismiss($paymentId);
        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }

    public static function notice(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }
        $all = self::all();
        if (!$all) {
            return;
        }
        $items = [];
        foreach (array_slice($all, 0, 20, true) as $paymentId => $row) {
            $paymentId = (string) $paymentId;
            $order = admin_url('edit.php?post_type=download&page=edd-payment-history&view=view-order-details&id=' . (int) ($row['order'] ?? 0));
            $done = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION . '&payment=' . rawurlencode($paymentId)), self::ACTION . $paymentId);
            $items[] = esc_html(self::sentence($paymentId, (array) $row))
                . ' <a href="' . esc_url($order) . '">' . esc_html__('View order', 'stackless-lite-edd') . '</a>'
                . ' | <a href="' . esc_url($done) . '">' . esc_html__('Mark as handled', 'stackless-lite-edd') . '</a>';
        }
        /* translators: %d: number of payments */
        $line = sprintf(_n('%d payment may need a refund.', '%d payments may need a refund.', count($all), 'stackless-lite-edd'), count($all));
        self::box(__('Payments that may need a refund', 'stackless-lite-edd'), $items, count($all), $line);
    }

    /**
     * Whether the money notices fold to one line here: on Stackless screens other than the Dashboard
     * and the screens that add themselves to stackless_edd_attention_pages (Billing health). Store
     * screens and the rest of the admin keep the full list.
     */
    public static function folded(?string $page = null): bool
    {
        $page = $page ?? \StacklessEDD\Admin\UI::page();
        if (!\StacklessEDD\Admin\UI::isStacklessPage($page)) {
            return false;
        }
        /**
         * Stackless screens that show the full list of payments and refunds needing attention.
         *
         * @param string[] $pages Admin page slugs.
         */
        $full = (array) apply_filters('stackless_edd_attention_pages', [\StacklessEDD\Admin\SettingsPage::PARENT]);
        return !in_array($page, $full, true);
    }

    /** Where a folded notice's "Review" goes: Billing health when it is on, else the Dashboard. */
    public static function reviewUrl(): string
    {
        return (string) apply_filters('stackless_edd_attention_url', \StacklessEDD\Admin\SettingsPage::url());
    }

    /**
     * The notice for money only the merchant can settle (ExternalRefunds prints one too).
     *
     * @internal
     * @param string[] $items Escaped HTML, one per row.
     * @param int      $total How many there are, the rows shown included.
     * @param string   $line  The one-line version ("3 payments may need a refund.") shown where the notice folds.
     */
    public static function box(string $heading, array $items, int $total, string $line = ''): void
    {
        // Shown on every admin screen, most of which load no Stackless stylesheet: a tinted box, 1px all round.
        echo '<style>div.notice.stackless-extra-payments{border:1px solid #e6a7a9;border-radius:2px;background:#fcf0f1;box-shadow:none}</style>';
        if ($line !== '' && self::folded()) {
            echo '<div class="notice edd-notice notice-error stackless-extra-payments is-compact"><p><strong>' . esc_html($line) . '</strong> <a href="' . esc_url(self::reviewUrl()) . '">' . esc_html__('Review', 'stackless-lite-edd') . '</a></p></div>';
            return;
        }
        // edd-notice: without it EDD hides the notice on its own screens, Orders among them.
        echo '<div class="notice edd-notice notice-error stackless-extra-payments"><p><strong>' . esc_html($heading) . '</strong></p><ul>';
        foreach ($items as $item) {
            echo '<li>' . $item . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the callers, piece by piece.
        }
        echo '</ul>';
        if ($total > count($items)) {
            /* translators: %d: how many more payments or refunds */
            echo '<p>' . esc_html(sprintf(__('And %d more.', 'stackless-lite-edd'), $total - count($items))) . '</p>';
        }
        echo '</div>';
    }

    /** @param array<string,mixed> $row */
    private static function sentence(string $paymentId, array $row): string
    {
        $provider = (string) ($row['provider'] ?? '');
        $orderId = (int) ($row['order'] ?? 0);
        $amount = (string) ($row['amount'] ?? '');
        $text = $amount !== ''
            /* translators: 1: payment provider, 2: amount, 3: payment id, 4: order id */
            ? sprintf(__('%1$s took %2$s in payment %3$s for order #%4$d, which was not waiting for it. If the customer paid twice or the order will not be delivered, refund that payment in %1$s.', 'stackless-lite-edd'), $provider, $amount, $paymentId, $orderId)
            /* translators: 1: payment provider, 2: payment or subscription id, 3: order id */
            : sprintf(__('%1$s reported %2$s for order #%3$d, which was not waiting for it. Check it in %1$s and refund anything it took.', 'stackless-lite-edd'), $provider, $paymentId, $orderId);
        if (!empty($row['test'])) {
            $text .= ' ' . __('It is a test payment.', 'stackless-lite-edd');
        }
        if (!empty($row['subscription'])) {
            /* translators: 1: subscription id, 2: payment provider */
            $text .= ' ' . sprintf(__('Also cancel subscription %1$s in %2$s, or it keeps billing.', 'stackless-lite-edd'), (string) $row['subscription'], $provider);
        }
        return $text;
    }

    /** Read, change and write the list while no other request does the same. */
    private static function change(callable $change): void
    {
        global $wpdb;
        // Named for this site's database and table prefix: sites sharing a database server never wait on each other.
        $lock = 'stackless-edd-' . md5((isset($wpdb->dbname) ? (string) $wpdb->dbname : '') . ':' . $wpdb->prefix . self::OPTION);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock; webhooks arrive in parallel.
        $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock)) === '1';
        if (!$locked) {
            // Still record it (a payment to refund must not be dropped), but leave a trace: a parallel write may be lost.
            Logger::log('core', 'Payments to review were saved without the list lock after waiting 10 seconds.', 'warning');
        }
        try {
            wp_cache_delete(self::OPTION, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
            update_option(self::OPTION, $change(self::all()));
        } finally {
            if ($locked) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the named lock.
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }
}
