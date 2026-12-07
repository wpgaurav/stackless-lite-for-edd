<?php

namespace StacklessEDD\Modules\PayPalGateway;

use EDD\Orders\Order;
use StacklessEDD\Core\LiveStore;

defined('ABSPATH') || exit;

/**
 * PayPal disputes (inquiries, claims and chargebacks) on PayPal (Stackless) orders.
 *
 * CUSTOMER.DISPUTE.CREATED, .UPDATED and .RESOLVED are recorded on the order (reason, amount,
 * response deadline, status) and noted, like the other gateways do: a new dispute puts a paid
 * order on hold through EDD's own dispute record, so file access pauses. While PayPal waits for
 * the store, the order screen offers "Refund customer" and "Accept dispute" (accepting the claim
 * in PayPal refunds the buyer). When PayPal closes the case for the store, an order this module
 * put on hold goes back to its paid status. Money PayPal returns to the buyer arrives
 * separately, as a capture refund or reversal.
 *
 * The helpers above apply() read plain dispute arrays, so they can be checked without a store.
 */
final class Disputes
{
    public const META = '_stackless_edd_paypal_dispute';

    /** Statuses in which the store can still refund or accept the claim. */
    public const SELLER_CAN_ACT = ['OPEN', 'WAITING_FOR_SELLER_RESPONSE'];

    /** Outcomes where the buyer gets the money back. */
    private const BUYER_WON = ['RESOLVED_BUYER_FAVOUR', 'ACCEPTED'];

    /** Paid statuses a dispute holds, and a closed case for the store restores. */
    private const PAID = ['complete', 'partially_refunded'];

    /** The dispute object, whether PayPal sent it as the resource or wrapped it. */
    public static function from(array $resource): array
    {
        return isset($resource['dispute']) && is_array($resource['dispute']) ? $resource['dispute'] : $resource;
    }

    public static function id(array $dispute): string
    {
        return (string) ($dispute['dispute_id'] ?? '');
    }

    public static function status(array $dispute): string
    {
        return strtoupper((string) ($dispute['status'] ?? ''));
    }

    public static function isResolved(array $dispute): bool
    {
        return self::status($dispute) === 'RESOLVED';
    }

    /**
     * Capture ids the buyer disputed. A buyer can pick several PayPal payments in one case.
     *
     * @return string[]
     */
    public static function captureIds(array $dispute): array
    {
        $ids = [];
        foreach ((array) ($dispute['disputed_transactions'] ?? []) as $disputed) {
            $id = is_array($disputed) ? trim((string) ($disputed['seller_transaction_id'] ?? '')) : '';
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    public static function reasonLabel(string $reason): string
    {
        $labels = [
            'MERCHANDISE_OR_SERVICE_NOT_RECEIVED' => __('Item or service not received', 'stackless-lite-edd'),
            'MERCHANDISE_OR_SERVICE_NOT_AS_DESCRIBED' => __('Item or service not as described', 'stackless-lite-edd'),
            'UNAUTHORISED' => __('Unauthorized payment', 'stackless-lite-edd'),
            'CREDIT_NOT_PROCESSED' => __('Refund or credit not processed', 'stackless-lite-edd'),
            'DUPLICATE_TRANSACTION' => __('Duplicate payment', 'stackless-lite-edd'),
            'INCORRECT_AMOUNT' => __('Incorrect amount charged', 'stackless-lite-edd'),
            'PAYMENT_BY_OTHER_MEANS' => __('Paid another way', 'stackless-lite-edd'),
            'CANCELED_RECURRING_BILLING' => __('Canceled recurring payment', 'stackless-lite-edd'),
            'PROBLEM_WITH_REMITTANCE' => __('Problem with remittance', 'stackless-lite-edd'),
            'OTHER' => __('Other', 'stackless-lite-edd'),
        ];
        $reason = strtoupper(trim($reason));
        if (isset($labels[$reason])) {
            return $labels[$reason];
        }
        return $reason === '' ? __('Not given', 'stackless-lite-edd') : ucfirst(strtolower(str_replace('_', ' ', $reason)));
    }

    public static function outcomeLabel(string $outcome): string
    {
        $labels = [
            'RESOLVED_BUYER_FAVOUR' => __('decided for the buyer', 'stackless-lite-edd'),
            'RESOLVED_SELLER_FAVOUR' => __('decided for you', 'stackless-lite-edd'),
            'RESOLVED_WITH_PAYOUT' => __('closed with a payout from PayPal', 'stackless-lite-edd'),
            'CANCELED_BY_BUYER' => __('canceled by the buyer', 'stackless-lite-edd'),
            'ACCEPTED' => __('accepted (the buyer was refunded)', 'stackless-lite-edd'),
            'DENIED' => __('denied', 'stackless-lite-edd'),
        ];
        $outcome = strtoupper(trim($outcome));
        return $labels[$outcome] ?? ($outcome === '' ? __('closed', 'stackless-lite-edd') : strtolower(str_replace('_', ' ', $outcome)));
    }

    public static function statusLabel(string $status): string
    {
        $labels = [
            'OPEN' => __('Open', 'stackless-lite-edd'),
            'WAITING_FOR_SELLER_RESPONSE' => __('Waiting for your response', 'stackless-lite-edd'),
            'WAITING_FOR_BUYER_RESPONSE' => __('Waiting for the buyer', 'stackless-lite-edd'),
            'UNDER_REVIEW' => __('Under review by PayPal', 'stackless-lite-edd'),
            'RESOLVED' => __('Closed', 'stackless-lite-edd'),
        ];
        $status = strtoupper(trim($status));
        return $labels[$status] ?? ($status === '' ? __('Unknown', 'stackless-lite-edd') : ucfirst(strtolower(str_replace('_', ' ', $status))));
    }

    /** Whether the buyer got (or will get) the money back. */
    public static function buyerWon(array $dispute): bool
    {
        return in_array(self::outcome($dispute), self::BUYER_WON, true);
    }

    public static function outcome(array $dispute): string
    {
        return strtoupper((string) ($dispute['dispute_outcome']['outcome_code'] ?? ''));
    }

    /**
     * What the order keeps about a dispute.
     *
     * @return array{id:string,reason:string,status:string,stage:string,outcome:string,amount:string,currency:string,due:string}
     */
    public static function record(array $dispute): array
    {
        $amount = (array) ($dispute['dispute_amount'] ?? []);
        return [
            'id' => self::id($dispute),
            'reason' => strtoupper((string) ($dispute['reason'] ?? '')),
            'status' => self::status($dispute),
            'stage' => strtoupper((string) ($dispute['dispute_life_cycle_stage'] ?? '')),
            'outcome' => self::outcome($dispute),
            'amount' => (string) ($amount['value'] ?? ''),
            'currency' => strtoupper((string) ($amount['currency_code'] ?? '')),
            'due' => (string) ($dispute['seller_response_due_date'] ?? ''),
        ];
    }

    /** "Refund customer" and "Accept dispute" are offered while PayPal waits for the store. */
    public static function sellerCanAct(array $stored): bool
    {
        return in_array(strtoupper((string) ($stored['status'] ?? '')), self::SELLER_CAN_ACT, true)
            && empty($stored['accepted_at'])
            && empty($stored['refunded_at']);
    }

    /**
     * An event that would reopen a case this order already saw closed. PayPal can deliver
     * CREATED or UPDATED after RESOLVED when it retries.
     */
    public static function isStale(array $stored, array $dispute): bool
    {
        return !self::isResolved($dispute)
            && (string) ($stored['id'] ?? '') === self::id($dispute)
            && strtoupper((string) ($stored['status'] ?? '')) === 'RESOLVED';
    }

    /** The disputed amount for notes: "25.00 USD", or a fallback. */
    public static function amountText(array $stored): string
    {
        $text = trim((string) ($stored['amount'] ?? '') . ' ' . (string) ($stored['currency'] ?? ''));
        return $text !== '' ? $text : __('amount not given', 'stackless-lite-edd');
    }

    /** PayPal's response deadline in the site's date format, or ''. */
    public static function dueText(string $due): string
    {
        $time = $due !== '' ? strtotime($due) : false;
        if (!$time) {
            return '';
        }
        return function_exists('wp_date') ? (string) wp_date((string) get_option('date_format', 'Y-m-d') . ' ' . (string) get_option('time_format', 'H:i'), $time) : gmdate('Y-m-d H:i', $time);
    }

    /** @return array<string,mixed> */
    public static function stored(int $orderId): array
    {
        $value = edd_get_order_meta($orderId, self::META, true);
        return is_array($value) ? $value : [];
    }

    /* ---- Store ----------------------------------------------------------------------------- */

    /**
     * Apply a dispute event to each disputed payment of ours.
     *
     * @return string Outcome for the webhook log; "busy" when an order lock never freed up.
     */
    public function apply(array $dispute, string $environment): string
    {
        if (self::id($dispute) === '') {
            return 'no dispute id';
        }
        $outcomes = [];
        foreach (self::captureIds($dispute) as $captureId) {
            $order = Webhook::findOrderByMeta(Gateway::META_CAPTURE_ID, $captureId);
            if (!$order) {
                continue;
            }
            $orderEnvironment = Orders::meta((int) $order->id, Gateway::META_ENV);
            if (($orderEnvironment !== '' ? $orderEnvironment : $environment) !== $environment) {
                continue;
            }
            $orderId = (int) $order->id;
            $done = Lock::run('order-' . $orderId, function () use ($orderId, $dispute) {
                $fresh = Orders::get($orderId);
                return $fresh ? $this->applyTo($fresh, $dispute) : 'gone';
            }, 'busy');
            if ($done === 'busy') {
                return 'busy';
            }
            $outcomes[] = (string) $done;
        }
        return $outcomes ? implode(', ', array_unique($outcomes)) : 'not ours';
    }

    public function applyTo(Order $order, array $dispute): string
    {
        $orderId = (int) $order->id;
        $stored = self::stored($orderId);
        if (self::isStale($stored, $dispute)) {
            return 'stale';
        }
        $record = self::record($dispute);
        $known = (string) ($stored['id'] ?? '') === $record['id'];
        $kept = $known ? array_intersect_key($stored, array_flip(['held', 'held_from', 'accepted_at', 'refunded_at'])) : [];
        $next = array_merge($record, $kept);

        if (self::isResolved($dispute)) {
            $wasOpen = strtoupper((string) ($stored['status'] ?? '')) !== 'RESOLVED';
            $buyerWon = self::buyerWon($dispute) || !empty($next['accepted_at']);
            $restore = !$buyerWon && !empty($next['held']) && (string) $order->status === 'on_hold';
            $next['held'] = false;
            Orders::setMeta($orderId, self::META, $next);
            if (!$wasOpen) {
                return 'resolved';
            }
            $note = sprintf(
                /* translators: 1: PayPal dispute id, 2: outcome, e.g. "decided for you" */
                __('PayPal dispute %1$s was %2$s.', 'stackless-lite-edd'),
                $record['id'],
                self::outcomeLabel($record['outcome'])
            );
            if ($buyerWon) {
                $note .= ' ' . __('The order updates when PayPal reports the money returned to the buyer.', 'stackless-lite-edd');
            }
            if ($restore) {
                $to = in_array((string) ($next['held_from'] ?? ''), self::PAID, true) ? (string) $next['held_from'] : 'complete';
                Orders::setStatus($orderId, $to, $note . ' ' . __('The payment counts as paid again.', 'stackless-lite-edd'));
            } else {
                Orders::note($orderId, $note);
            }
            return 'resolved';
        }

        if (!$known) {
            $note = sprintf(
                /* translators: 1: PayPal dispute id, 2: reason, 3: disputed amount */
                __('The buyer opened PayPal dispute %1$s: %2$s (%3$s). Respond in PayPal, refund the customer, or accept the dispute from this order.', 'stackless-lite-edd'),
                $record['id'],
                self::reasonLabel($record['reason']),
                self::amountText($record)
            );
            $due = self::dueText($record['due']);
            if ($due !== '') {
                /* translators: %s: PayPal's response deadline */
                $note .= ' ' . sprintf(__('Respond by %s.', 'stackless-lite-edd'), $due);
            }
            // A dispute pauses delivery, like the other gateways: EDD's own dispute record.
            $hold = in_array((string) $order->status, self::PAID, true);
            $next['held'] = $hold;
            $next['held_from'] = $hold ? (string) $order->status : '';
            Orders::setMeta($orderId, self::META, $next);
            if ($hold) {
                if (function_exists('edd_record_order_dispute')) {
                    edd_record_order_dispute($orderId, $record['id'], self::reasonLabel($record['reason']));
                } else {
                    edd_update_order_status($orderId, 'on_hold');
                }
            }
            Orders::note($orderId, $note);
            do_action('stackless_edd_paypal_gateway_dispute_created', $order, $dispute);
            return 'opened';
        }

        Orders::setMeta($orderId, self::META, $next);
        if (($stored['status'] ?? '') !== $record['status'] || ($stored['stage'] ?? '') !== $record['stage']) {
            Orders::note($orderId, sprintf(
                /* translators: 1: PayPal dispute id, 2: status, e.g. "waiting for your response", 3: stage, e.g. "chargeback" */
                __('PayPal dispute %1$s is now %2$s (%3$s).', 'stackless-lite-edd'),
                $record['id'],
                strtolower(self::statusLabel($record['status'])),
                $record['stage'] !== '' ? strtolower(str_replace('_', ' ', $record['stage'])) : __('stage not given', 'stackless-lite-edd')
            ));
        }
        return 'updated';
    }

    /**
     * "Accept dispute": accept the claim in PayPal, which refunds the buyer. The refund is
     * recorded on the order when PayPal reports it (PAYMENT.CAPTURE.REFUNDED).
     *
     * @return true|\WP_Error
     */
    public static function accept(Gateway $gateway, Order $order, string $note = '')
    {
        if (class_exists(LiveStore::class) && !LiveStore::isLive()) {
            return new \WP_Error('stackless_edd_not_live_store', __('This site is a copy of the live store, so the dispute was not accepted in PayPal.', 'stackless-lite-edd'));
        }
        $orderId = (int) $order->id;
        $stored = self::stored($orderId);
        $id = (string) ($stored['id'] ?? '');
        if ($id === '') {
            return new \WP_Error('stackless_edd_paypal_no_dispute', __('No PayPal dispute is recorded on this order.', 'stackless-lite-edd'));
        }
        if (!self::sellerCanAct($stored)) {
            return new \WP_Error('stackless_edd_paypal_dispute_closed', __('PayPal no longer accepts a response from the store on this dispute.', 'stackless-lite-edd'));
        }
        $note = trim($note) !== '' ? trim($note) : __('Claim accepted by the store.', 'stackless-lite-edd');
        $environment = Orders::meta($orderId, Gateway::META_ENV);
        $api = $gateway->apiFor($environment !== '' ? $environment : $gateway->environment());
        $result = $api->acceptClaim($id, Amount::truncate($note, 2000), 'stackless-edd-accept-' . $id);
        if (is_wp_error($result)) {
            return $result;
        }
        $stored['accepted_at'] = gmdate('Y-m-d H:i:s');
        Orders::setMeta($orderId, self::META, $stored);
        Orders::note($orderId, sprintf(
            /* translators: %s: PayPal dispute id */
            __('Accepted PayPal dispute %s. PayPal refunds the buyer; the refund shows on this order when PayPal reports it.', 'stackless-lite-edd'),
            $id
        ));
        return true;
    }

    /**
     * "Refund customer": refund what is left on the order through PayPal and record it in EDD.
     *
     * @return true|\WP_Error
     */
    public static function refund(Gateway $gateway, Order $order)
    {
        $orderId = (int) $order->id;
        $stored = self::stored($orderId);
        if (!self::sellerCanAct($stored)) {
            return new \WP_Error('stackless_edd_paypal_dispute_closed', __('PayPal no longer accepts a response from the store on this dispute.', 'stackless-lite-edd'));
        }
        $amount = (float) edd_get_order_total($orderId);
        if ($amount <= 0) {
            return new \WP_Error('stackless_edd_paypal_refund', __('This order has nothing left to refund.', 'stackless-lite-edd'));
        }
        /* translators: %s: PayPal dispute id */
        $reason = sprintf(__('Refund for PayPal dispute %s', 'stackless-lite-edd'), (string) ($stored['id'] ?? ''));
        $result = $gateway->payments()->refund($order, $amount, $reason);
        if (is_wp_error($result)) {
            return $result;
        }
        $stored['refunded_at'] = gmdate('Y-m-d H:i:s');
        Orders::setMeta($orderId, self::META, $stored);
        try {
            Refunds::recordExternal($order, $amount, $result['id'], $reason . '.');
        } catch (\Throwable $e) {
            // The money has left in PayPal; only EDD's record is missing.
            Orders::note($orderId, sprintf(
                /* translators: %s: error message */
                __('The customer was refunded in PayPal, but EDD could not record the refund: %s Record it by hand and leave the box that refunds in PayPal unticked.', 'stackless-lite-edd'),
                $e->getMessage()
            ));
        }
        return true;
    }
}
