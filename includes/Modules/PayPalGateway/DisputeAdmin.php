<?php

namespace StacklessEDD\Modules\PayPalGateway;

defined('ABSPATH') || exit;

/**
 * The "PayPal dispute" box on the order screen: reason, amount, response deadline and status,
 * and while PayPal waits for the store, "Refund customer" and "Accept dispute".
 */
final class DisputeAdmin
{
    public const ACTION = 'stackless_edd_paypal_dispute';
    private const NOTICE = 'stackless_edd_paypal_dispute_notice_';
    private const CAP = 'edit_shop_payments';

    public static function register(): void
    {
        add_action('edd_view_order_details_sidebar_after', [self::class, 'render'], 25);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
        add_action('admin_notices', [self::class, 'notice']);
    }

    /** @param mixed $orderId */
    public static function render($orderId): void
    {
        $orderId = (int) $orderId;
        if ($orderId <= 0 || !current_user_can(self::CAP)) {
            return;
        }
        $order = Orders::get($orderId);
        $stored = Disputes::stored($orderId);
        if (!$order || !$stored || (string) $order->gateway !== Gateway::ID) {
            return;
        }
        $rows = [
            __('Reason', 'stackless-lite-edd') => Disputes::reasonLabel((string) ($stored['reason'] ?? '')),
            __('Amount', 'stackless-lite-edd') => Disputes::amountText($stored),
            __('Status', 'stackless-lite-edd') => Disputes::statusLabel((string) ($stored['status'] ?? '')),
        ];
        $due = Disputes::dueText((string) ($stored['due'] ?? ''));
        if ($due !== '' && Disputes::sellerCanAct($stored)) {
            $rows[__('Respond by', 'stackless-lite-edd')] = $due;
        }
        if ((string) ($stored['outcome'] ?? '') !== '') {
            $rows[__('Outcome', 'stackless-lite-edd')] = ucfirst(Disputes::outcomeLabel((string) $stored['outcome']));
        }

        echo '<div class="postbox stackless-paypal-dispute"><h3 class="hndle"><span>' . esc_html__('PayPal dispute', 'stackless-lite-edd') . '</span></h3><div class="inside">';
        echo '<p><code>' . esc_html((string) ($stored['id'] ?? '')) . '</code></p><ul>';
        foreach ($rows as $label => $value) {
            echo '<li><strong>' . esc_html($label) . ':</strong> ' . esc_html($value) . '</li>';
        }
        echo '</ul>';
        if (!empty($stored['accepted_at'])) {
            echo '<p class="description">' . esc_html__('You accepted this dispute. PayPal refunds the buyer.', 'stackless-lite-edd') . '</p>';
        } elseif (!empty($stored['refunded_at'])) {
            echo '<p class="description">' . esc_html__('You refunded the customer. PayPal closes the case.', 'stackless-lite-edd') . '</p>';
        }
        $sandbox = Orders::meta($orderId, Gateway::META_ENV) === 'sandbox';
        $center = $sandbox ? 'https://www.sandbox.paypal.com/resolutioncenter' : 'https://www.paypal.com/resolutioncenter';
        echo '<p><a href="' . esc_url($center) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Respond in PayPal', 'stackless-lite-edd') . '</a></p>';

        if (Disputes::sellerCanAct($stored)) {
            echo '<p>';
            if ((float) edd_get_order_total($orderId) > 0) {
                echo '<a href="' . esc_url(self::url($orderId, 'refund')) . '" class="button" onclick="return confirm(\'' . esc_js(__('Refund what is left on this order to the customer through PayPal?', 'stackless-lite-edd')) . '\');">' . esc_html__('Refund customer', 'stackless-lite-edd') . '</a> ';
            }
            echo '<a href="' . esc_url(self::url($orderId, 'accept')) . '" class="button" onclick="return confirm(\'' . esc_js(__('Accept the buyer’s claim in PayPal? PayPal refunds the buyer and closes the case. This can’t be undone.', 'stackless-lite-edd')) . '\');">' . esc_html__('Accept dispute', 'stackless-lite-edd') . '</a>';
            echo '</p>';
        }
        echo '</div></div>';
    }

    public static function url(int $orderId, string $do): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION . '&do=' . rawurlencode($do) . '&order_id=' . $orderId), self::ACTION . '_' . $do . '_' . $orderId);
    }

    public static function orderUrl(int $orderId): string
    {
        return function_exists('edd_get_admin_url')
            ? (string) edd_get_admin_url(['page' => 'edd-payment-history', 'view' => 'view-order-details', 'id' => $orderId])
            : admin_url('edit.php?post_type=download&page=edd-payment-history&view=view-order-details&id=' . $orderId);
    }

    public static function handle(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked by check_admin_referer() below.
        $orderId = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;
        $do = isset($_GET['do']) ? sanitize_key(wp_unslash($_GET['do'])) : '';
        // phpcs:enable
        if (!in_array($do, ['refund', 'accept'], true)) {
            wp_die(esc_html__('Unknown action.', 'stackless-lite-edd'), '', ['response' => 400]);
        }
        check_admin_referer(self::ACTION . '_' . $do . '_' . $orderId);
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to change this order.', 'stackless-lite-edd'), '', ['response' => 403]);
        }
        $order = Orders::get($orderId);
        if (!$order || (string) $order->gateway !== Gateway::ID) {
            wp_die(esc_html__('Order not found.', 'stackless-lite-edd'), '', ['response' => 404]);
        }

        $result = Lock::run('order-' . $orderId, static function () use ($orderId, $do) {
            $fresh = Orders::get($orderId);
            if (!$fresh) {
                return new \WP_Error('stackless_edd_paypal_order', __('Order not found.', 'stackless-lite-edd'));
            }
            $gateway = Gateway::instance();
            return $do === 'accept' ? Disputes::accept($gateway, $fresh) : Disputes::refund($gateway, $fresh);
        }, new \WP_Error('stackless_edd_paypal_busy', __('This order is already being processed. Try again in a moment.', 'stackless-lite-edd')));

        if (is_wp_error($result)) {
            $message = $result->get_error_message();
            Orders::note($orderId, sprintf(
                /* translators: %s: error message */
                $do === 'accept' ? __('Accepting the PayPal dispute failed: %s', 'stackless-lite-edd') : __('Refunding the customer for the PayPal dispute failed: %s', 'stackless-lite-edd'),
                $message
            ));
            self::remember('error', $message);
        } else {
            self::remember('success', $do === 'accept' ? __('Dispute accepted in PayPal.', 'stackless-lite-edd') : __('Customer refunded through PayPal.', 'stackless-lite-edd'));
        }
        wp_safe_redirect(self::orderUrl($orderId));
        exit;
    }

    private static function remember(string $type, string $message): void
    {
        set_transient(self::NOTICE . get_current_user_id(), ['type' => $type, 'message' => $message], 60);
    }

    public static function notice(): void
    {
        $key = self::NOTICE . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $type = ($notice['type'] ?? '') === 'error' ? 'error' : 'success';
        if (class_exists(\StacklessEDD\Admin\Toast::class)) {
            echo \StacklessEDD\Admin\Toast::notice((string) $notice['message'], $type); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Toast::notice() escapes.
            return;
        }
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $notice['message']) . '</p></div>';
    }
}
