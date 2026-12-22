<?php

namespace StacklessEDD\Modules\CheckoutEnhancements;

defined('ABSPATH') || exit;

/**
 * Business address (optional, off by default): a digital store that needs no billing address from
 * personal buyers asks business buyers for a street address, city and postal code.
 *
 * It stays out of every checkout where EDD already asks everyone for the address: a free order
 * (EDD prints no address fields there), taxes, edd_require_billing_address (EDD's tax rule and
 * anything that answers it, such as Purchase Rules) and a payment method that needs the billing
 * address. A field EDD shows and requires is never touched.
 *
 * Two shapes, decided per field:
 * - EDD shows the field (Downloads → Settings → Payments → Checkout address fields) but does not
 *   require it: the checkbox hides it until it is ticked, then requires it. EDD saves it as usual.
 * - EDD does not show the field: the checkbox brings our own input (stackless_edd_business_{key}),
 *   and the value is written to the order's billing address when EDD builds the order.
 *
 * The answer is checked in edd_checkout_error_checks, kept in the session right before the gateway
 * (hosted gateways may build the order in a later request) and saved on edd_built_order with order
 * meta _stackless_edd_business_purchase = yes.
 */
final class BusinessAddress
{
    public const TOGGLE = 'stackless_edd_business';
    public const META = '_stackless_edd_business_purchase';
    public const SESSION = 'stackless_edd_checkout_enhancements_business';
    /** Our field key => EDD's checkout field key and posted name. */
    public const FIELDS = [
        'address' => ['edd' => 'address', 'name' => 'card_address'],
        'city' => ['edd' => 'city', 'name' => 'card_city'],
        'zip' => ['edd' => 'zip', 'name' => 'card_zip'],
    ];
    /** Where each value goes on the order's billing address. */
    private const ORDER_COLUMNS = ['address' => 'address', 'city' => 'city', 'zip' => 'postal_code'];

    public static function register(): void
    {
        if (!Settings::flag('business_address')) {
            return;
        }
        // Inside EDD's own Billing Details, when EDD prints them.
        add_action('edd_cc_billing_top', [self::class, 'renderInside'], 5);
        // Otherwise on its own, before the trust block (also at 1000, added later).
        add_action('edd_purchase_form_after_cc_form', [self::class, 'renderAlone'], 1000);
        add_action('edd_checkout_error_checks', [self::class, 'validate'], 20, 2);
        add_action('edd_checkout_before_gateway', [self::class, 'keep'], 20, 3);
        add_action('edd_built_order', [self::class, 'save'], 20, 2);
    }

    /* ---------------------------------------------------------------------
     * Rules (pure).
     * ------------------------------------------------------------------ */

    /**
     * What happens to each field.
     *
     * @param string[] $shown    EDD checkout field keys EDD prints (address, city, zip, …).
     * @param string[] $required Posted names EDD requires (card_address, card_city, card_zip, …).
     *
     * @return array<string, string> key => 'own' (our input), 'edd' (EDD's, optional: we toggle it)
     *                               or 'kept' (EDD's and required: left alone).
     */
    public static function plan(array $shown, array $required): array
    {
        $plan = [];
        foreach (self::FIELDS as $key => $field) {
            if (!in_array($field['edd'], $shown, true)) {
                $plan[$key] = 'own';
            } else {
                $plan[$key] = in_array($field['name'], $required, true) ? 'kept' : 'edd';
            }
        }

        return $plan;
    }

    /**
     * @param mixed $post Posted checkout fields.
     */
    public static function ticked($post): bool
    {
        $value = is_array($post) && isset($post[self::TOGGLE]) && is_scalar($post[self::TOGGLE]) ? (string) $post[self::TOGGLE] : '';

        return in_array(strtolower(trim($value)), ['1', 'yes', 'on', 'true'], true);
    }

    /**
     * The business address as posted: our own input when there is one, else EDD's field.
     *
     * @param mixed $post Posted checkout fields (unslashed).
     *
     * @return array{address: string, city: string, zip: string, own: string[]}
     */
    public static function values($post): array
    {
        $post = is_array($post) ? $post : [];
        $values = ['own' => []];
        foreach (self::FIELDS as $key => $field) {
            $ownName = self::TOGGLE . '_' . $key;
            if (isset($post[$ownName])) {
                $values['own'][] = $key;
                $raw = $post[$ownName];
            } else {
                $raw = $post[$field['name']] ?? '';
            }
            $values[$key] = is_scalar($raw) ? mb_substr(trim(sanitize_text_field((string) $raw)), 0, 200) : '';
        }

        return $values;
    }

    /**
     * @param array $values values() result.
     *
     * @return string[] Keys left empty.
     */
    public static function missing(array $values): array
    {
        $missing = [];
        foreach (array_keys(self::FIELDS) as $key) {
            if (!isset($values[$key]) || $values[$key] === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * Whether this checkout gets the checkbox: a paid cart, and EDD does not already ask every
     * buyer for the billing address.
     */
    public static function applies(bool $enabled, bool $paid, bool $addressRequired, bool $gatewayNeedsAddress): bool
    {
        return $enabled && $paid && !$addressRequired && !$gatewayNeedsAddress;
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            'address' => __('Street address', 'stackless-lite-edd'),
            'city' => __('City', 'stackless-lite-edd'),
            'zip' => __('Postcode / ZIP', 'stackless-lite-edd'),
        ];
    }

    /* ---------------------------------------------------------------------
     * Checkout.
     * ------------------------------------------------------------------ */

    /** Whether this checkout gets the checkbox, read from EDD now. */
    public static function active(): bool
    {
        if (!Settings::flag('business_address') || !function_exists('edd_get_cart_total')) {
            return false;
        }
        $total = (float) edd_get_cart_total();
        // EDD's own rule for a required billing address (taxes on a paid cart), with its filter.
        $required = (bool) apply_filters('edd_require_billing_address', edd_use_taxes() && $total > 0);
        // EDD's Stripe Payment Elements with a payment method that needs the billing address.
        $gateway = class_exists('\EDD\Gateways\Stripe\PaymentMethods') && \EDD\Gateways\Stripe\PaymentMethods::requires_billing_address();

        return self::applies(true, $total > 0, $required || edd_use_taxes(), $gateway);
    }

    /** @return string[] EDD checkout field keys EDD prints in its Billing Details. */
    private static function shownByEdd(): array
    {
        if (!class_exists('\EDD\Forms\Checkout\Registry')) {
            return [];
        }

        return array_map('strval', array_keys(array_filter(\EDD\Forms\Checkout\Registry::get_checkout_fields())));
    }

    /** @return string[] Posted names EDD requires right now. */
    private static function requiredByEdd(): array
    {
        return function_exists('edd_purchase_form_required_fields') ? array_map('strval', array_keys((array) edd_purchase_form_required_fields())) : [];
    }

    public static function renderInside(): void
    {
        if (!self::active()) {
            return;
        }
        echo self::html(self::plan(self::shownByEdd(), self::requiredByEdd())); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
    }

    public static function renderAlone(): void
    {
        // EDD printed its Billing Details (and this checkbox inside them) already.
        if (did_action('edd_cc_billing_top') || !self::active()) {
            return;
        }
        echo '<fieldset id="stackless-edd-business-fieldset" class="stackless-ce-business-fieldset">'
            . self::html(self::plan([], self::requiredByEdd()))
            . '</fieldset>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
    }

    /**
     * The checkbox and the inputs EDD does not print. EDD's optional fields are named for the
     * script, which hides them until the box is ticked.
     *
     * @param array<string, string> $plan plan() result.
     */
    public static function html(array $plan): string
    {
        $managed = array_keys(array_filter($plan, static function ($how) {
            return $how === 'edd';
        }));
        $html = '<div class="stackless-ce-business" data-stackless-business data-edd-fields="' . esc_attr(implode(' ', array_map(static function ($key) {
            return self::FIELDS[$key]['edd'];
        }, $managed))) . '">'
            . '<p class="stackless-ce-business-toggle"><label for="' . esc_attr(self::TOGGLE) . '">'
            . '<input type="checkbox" id="' . esc_attr(self::TOGGLE) . '" name="' . esc_attr(self::TOGGLE) . '" value="1"> '
            . esc_html__('I am purchasing as a business', 'stackless-lite-edd') . '</label></p>';
        foreach (self::labels() as $key => $label) {
            if (($plan[$key] ?? '') !== 'own') {
                continue;
            }
            $id = self::TOGGLE . '_' . $key;
            $html .= '<p id="' . esc_attr($id . '-wrap') . '" class="stackless-ce-business-field" data-stackless-business-field hidden>'
                . '<label class="edd-label" for="' . esc_attr($id) . '">' . esc_html($label) . ' <span class="edd-required-indicator">*</span></label>'
                . '<input type="text" class="edd-input" id="' . esc_attr($id) . '" name="' . esc_attr($id) . '" autocomplete="' . esc_attr(self::autocomplete($key)) . '" maxlength="200" disabled>'
                . '</p>';
        }

        return $html . '</div>';
    }

    private static function autocomplete(string $key): string
    {
        $map = ['address' => 'billing address-line1', 'city' => 'billing address-level2', 'zip' => 'billing postal-code'];

        return $map[$key] ?? 'off';
    }

    /**
     * @param mixed $validData
     * @param mixed $post
     */
    public static function validate($validData, $post): void
    {
        $post = is_array($post) ? wp_unslash($post) : [];
        if (!self::ticked($post) || !self::active()) {
            return;
        }
        if (self::missing(self::values($post))) {
            edd_set_error('stackless_edd_business_address', __('Enter a street address, city and postcode for your business.', 'stackless-lite-edd')); // @phpstan-ignore argument.type
        }
    }

    /**
     * Right before EDD hands over to the gateway: keep the answer for an order built later.
     *
     * @param mixed $post
     * @param mixed $userInfo
     * @param mixed $validData
     */
    public static function keep($post, $userInfo = [], $validData = []): void
    {
        $session = self::session();
        if (!$session) {
            return;
        }
        $post = is_array($post) ? wp_unslash($post) : [];
        $session->set(self::SESSION, self::ticked($post) && self::active() ? self::values($post) : null);
    }

    /**
     * @param mixed $orderId
     * @param mixed $orderData
     */
    public static function save($orderId, $orderData = []): void
    {
        $orderId = (int) $orderId;
        if ($orderId <= 0) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- EDD verified the checkout nonce; this only reads the answer.
        $post = wp_unslash($_POST);
        $session = self::session();
        if (isset($post['edd-process-checkout-nonce']) || isset($post[self::TOGGLE])) {
            $values = self::ticked($post) ? self::values($post) : null;
        } else {
            // A hosted gateway building the order later, or not a storefront checkout at all (renewals, invoices, admin).
            $kept = $session ? $session->get(self::SESSION) : null;
            $values = is_array($kept) ? $kept : null;
        }
        if ($session) {
            $session->set(self::SESSION, null);
        }
        if (!$values || self::missing($values)) {
            return;
        }
        $order = edd_get_order($orderId);
        if (!$order || (float) $order->total <= 0) {
            return;
        }
        $own = array_intersect_key(self::ORDER_COLUMNS, array_flip((array) ($values['own'] ?? [])));
        if ($own) {
            $data = [];
            foreach ($own as $key => $column) {
                $data[$column] = (string) $values[$key];
            }
            self::writeAddress($orderId, $data);
        }
        edd_update_order_meta($orderId, self::META, 'yes');
    }

    /** @return object|null EDD's session, when there is one. */
    private static function session()
    {
        $edd = function_exists('EDD') ? EDD() : null;
        $session = is_object($edd) ? $edd->session : null;

        return is_object($session) ? $session : null;
    }

    /**
     * @param array<string, string> $data Order address columns.
     */
    private static function writeAddress(int $orderId, array $data): void
    {
        $existing = edd_get_order_addresses(['order_id' => $orderId, 'type' => 'billing', 'number' => 1]);
        $address = is_array($existing) && $existing ? reset($existing) : null;
        if (is_object($address) && !empty($address->id)) {
            edd_update_order_address((int) $address->id, $data);
            return;
        }
        edd_add_order_address(['order_id' => $orderId, 'type' => 'billing'] + $data);
    }
}
