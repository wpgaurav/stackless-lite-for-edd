<?php

namespace StacklessEDD\Admin;

defined('ABSPATH') || exit;

/**
 * Links each module and screen to its page in the Stackless for EDD documentation.
 * Unmapped keys fall back to the documentation home.
 */
final class Documentation
{
    public const DOCS = 'https://gauravtiwari.org/docs/stackless-for-edd';
    public const CHANGELOG = 'https://gauravtiwari.org/changelogs/stackless-for-edd/';

    /** Module id (or screen key) => section/page. */
    private const PAGES = [
        'dashboard' => 'getting-started/dashboard-and-modules',
        'stripe_gateway' => 'payments/stripe',
        'paypal_gateway' => 'payments/paypal',
        'polar_gateway' => 'payments/polar',
        'paddle_gateway' => 'payments/paddle',
        'dodo_gateway' => 'payments/dodo-payments',
        'stripe_managed' => 'payments/stripe-managed-payments',
        'razorpay_gateway' => 'payments/razorpay',
        'mollie_gateway' => 'payments/mollie',
        'square_gateway' => 'payments/square',
        'paystack_gateway' => 'payments/paystack',
        'flutterwave_gateway' => 'payments/flutterwave',
        'mercadopago_gateway' => 'payments/mercado-pago',
        'creem_gateway' => 'payments/creem',
        'gateway_tools' => 'payments/payment-gateway-tools',
        'checkout_enhancements' => 'checkout-and-sales/checkout-enhancements',
        'extra_enhancements' => 'checkout-and-sales/extra-enhancements',
        'buy_links' => 'checkout-and-sales/buy-links',
        'pay_what_you_like' => 'checkout-and-sales/pay-what-you-like',
        'free_price_text' => 'catalog/free-price-text',
        'sold_count' => 'catalog/sold-count',
        'quantity_limits' => 'catalog/quantity-limits',
        'hide_price_until_login' => 'catalog/hide-price-until-login',
        'custom_cart_text' => 'catalog/custom-add-to-cart-text',
        'external_product' => 'catalog/external-products',
        'product_enhancements' => 'catalog/product-details',
        'wishlist' => 'store-tools/wishlist',
        'saved_carts' => 'store-tools/saved-carts',
        'service_products' => 'store-tools/service-products',
        'edd_optimizer' => 'store-tools/edd-optimizer',
        'emails' => 'getting-started/emails',
        'account' => 'getting-started/customer-account',
        'troubleshooting' => 'developer-reference/troubleshooting',
    ];

    /**
     * Module id => its step-by-step guide, linked from the download edit screen. The EDD docs
     * have no guides yet; add entries here as they are published.
     *
     * @var array<string,string>
     */
    private const GUIDES = [
    ];

    /** The changelog page, '' when a white-labeled site hides it. */
    public static function changelogUrl(): string
    {
        /** @param string $url Changelog URL; return '' to hide every changelog link. */
        return (string) apply_filters('stackless_edd_changelog_url', self::CHANGELOG);
    }

    public static function url(string $key = ''): string
    {
        $page = self::PAGES[$key] ?? '';
        $url = self::DOCS . '/' . ($page === '' ? '' : $page . '/');
        return (string) apply_filters('stackless_edd_documentation_url', $url, $key);
    }

    /**
     * An escaped link that opens the page in a new tab.
     *
     * @param string $class Extra CSS classes.
     */
    public static function link(string $key, string $label = '', string $class = ''): string
    {
        return self::anchor(self::url($key), $label !== '' ? $label : __('Documentation', 'stackless-lite-edd'), $class);
    }

    /**
     * Help for a feature set on the download edit screen: its docs page, any further pages, and
     * the step-by-step guide when the docs have one. Escaped HTML.
     *
     * @param array<string,string> $more Further docs pages: key => link text.
     */
    public static function helpLinks(string $key, string $label = '', array $more = [], ?string $separator = null): string
    {
        $links = [self::link($key, $label !== '' ? $label : __('How this works', 'stackless-lite-edd'))];
        foreach ($more as $moreKey => $moreLabel) {
            $links[] = self::link((string) $moreKey, $moreLabel);
        }
        /**
         * Step-by-step guides by module id, linked after the docs page.
         *
         * @param array<string,string> $guides module id => docs section/page
         */
        $guides = (array) apply_filters('stackless_edd_documentation_guides', self::GUIDES);
        if (isset($guides[$key]) && is_string($guides[$key]) && $guides[$key] !== '') {
            $url = (string) apply_filters('stackless_edd_documentation_url', self::DOCS . '/' . $guides[$key] . '/', $key . '_guide');
            $links[] = self::anchor($url, __('Step-by-step guide', 'stackless-lite-edd'));
        }
        // The stackless_edd_documentation_url filter may return '' to hide a link.
        $links = array_values(array_filter($links));
        if (!$links) {
            return '';
        }
        if ($separator === '') {
            return '<span class="stackless-help__link">' . implode('</span><span class="stackless-help__link">', $links) . '</span>';
        }
        return implode($separator ?? '<span class="stackless-docs-sep" aria-hidden="true">·</span>', $links);
    }

    /**
     * Help for one section: a small "?" that opens a popover with a one-sentence summary (when
     * the docs key has one), the docs page, any further pages and the step-by-step guide. A
     * <details> element, so it opens without JavaScript; assets/js/admin-help.js adds Esc, outside
     * click and one-open-at-a-time. Escaped HTML. Block-level: put it in a <div>, <label> or
     * heading, never inside a <p>.
     *
     * The stackless_edd_help_style filter ('icon' or 'links') brings back the visible links.
     *
     * @param string               $title Section name for the accessible label ("Help: Subscriptions") and the popover heading.
     * @param array<string,string> $more  Further docs pages: key => link text.
     */
    public static function helpIcon(string $key, string $title = '', array $more = []): string
    {
        return self::popover($key, $title, '', $more);
    }

    /** 'icon' (the default) or 'links'. */
    public static function helpStyle(string $key = ''): string
    {
        /**
         * How download-screen help shows: 'icon' for a "?" that opens a popover, 'links' for the
         * docs links in plain sight.
         *
         * @param string $style
         * @param string $key   Docs key of the section.
         */
        $style = apply_filters('stackless_edd_help_style', 'icon', $key);
        return $style === 'links' ? 'links' : 'icon';
    }

    /**
     * Help for a group of fields on the download edit screen. With the default icon style it is
     * a "?": right-aligned under the group, or ($pin) in the header of the group's own meta box,
     * next to its arrows, so it takes no row at all. With the 'links' style it is a row of docs
     * links, as before. Add data-stackless-show-if="<checkbox id>" to a wrapper yourself to show
     * it only while that option is ticked.
     *
     * @param array<string,string> $more Further docs pages: key => link text.
     * @param bool                 $pin  True when the group is a meta box of its own.
     */
    public static function helpField(string $key, string $label = '', array $more = [], bool $pin = false): string
    {
        if (self::helpStyle($key) === 'links') {
            return '<p class="stackless-docs-field">' . self::helpLinks($key, $label, $more) . '</p>';
        }
        return '<div class="stackless-help-anchor' . ($pin ? ' stackless-help-anchor--box' : '') . '">' . self::popover($key, '', $label, $more) . '</div>';
    }

    /** One sentence on what a section does, '' when the key has none. */
    public static function summary(string $key): string
    {
        $summaries = self::summaries();
        $text = isset($summaries[$key]) ? $summaries[$key][1] : '';
        /**
         * The sentence at the top of a help popover. Return '' to show only the links.
         *
         * @param string $text
         * @param string $key  Docs key.
         */
        return (string) apply_filters('stackless_edd_help_summary', $text, $key);
    }

    /** Short section name for a docs key, '' when unknown. */
    public static function title(string $key): string
    {
        $summaries = self::summaries();
        return isset($summaries[$key]) ? $summaries[$key][0] : '';
    }

    /**
     * Docs key => [section name, one-sentence summary] for the help popovers.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function summaries(): array
    {
        return [
            'buy_links' => [__('Buy links', 'stackless-lite-edd'), __('A link that fills the cart with this download and opens checkout, with an optional discount code and a signature so it cannot be edited.', 'stackless-lite-edd')],
            'hide_price_until_login' => [__('Hide price until login', 'stackless-lite-edd'), __('Hides this download\'s price and buying from guests, with a login link in place of the price.', 'stackless-lite-edd')],
            'external_product' => [__('External products', 'stackless-lite-edd'), __('How this download\'s outbound link opens and is counted. External downloads can never be added to the cart.', 'stackless-lite-edd')],
            'quantity_limits' => [__('Quantity limits', 'stackless-lite-edd'), __('Minimum, maximum and step quantities for this download, enforced in the cart and at checkout.', 'stackless-lite-edd')],
            'product_enhancements' => [__('Product details', 'stackless-lite-edd'), __('A specifications table on the download page. Empty boxes fill in from EDD data and also feed product schema.', 'stackless-lite-edd')],
            'custom_cart_text' => [__('Button text', 'stackless-lite-edd'), __('Renames the purchase button for this download only.', 'stackless-lite-edd')],
            'extra_enhancements' => [__('Checkout', 'stackless-lite-edd'), __('Which payment methods can pay for this download, and where buyers land after paying.', 'stackless-lite-edd')],
            'pay_what_you_like' => [__('Pay what you like', 'stackless-lite-edd'), __('Buyers choose what to pay, within the minimum and optional maximum you set.', 'stackless-lite-edd')],
            'sold_count' => [__('Sold count', 'stackless-lite-edd'), __('Shows an "X sold" badge once sales pass the threshold, using EDD\'s own sales count.', 'stackless-lite-edd')],
            'service_products' => [__('Service', 'stackless-lite-edd'), __('Instructions and an optional booking link the customer gets after paying.', 'stackless-lite-edd')],
            'free_price_text' => [__('Free price text', 'stackless-lite-edd'), __('Text shown instead of the price when this download costs nothing.', 'stackless-lite-edd')],
            'polar_gateway' => [__('Polar', 'stackless-lite-edd'), __('Links this download to a Polar product, so Polar\'s hosted checkout can sell it with sales tax and VAT handled for you.', 'stackless-lite-edd')],
        ];
    }

    /** @param array<string,string> $more */
    private static function popover(string $key, string $title, string $label, array $more): string
    {
        if (self::helpStyle($key) === 'links') {
            return '<span class="stackless-help-links stackless-docs-field">' . self::helpLinks($key, $label, $more) . '</span>';
        }
        $title = $title !== '' ? $title : self::title($key);
        /* translators: %s: section name, such as "Subscriptions" */
        $aria = $title !== '' ? sprintf(__('Help: %s', 'stackless-lite-edd'), $title) : __('Help', 'stackless-lite-edd');
        $summary = self::summary($key);
        $html = '<details class="stackless-help" data-stackless-help="' . esc_attr($key) . '">';
        $html .= '<summary class="stackless-help__toggle" aria-label="' . esc_attr($aria) . '" title="' . esc_attr($aria) . '"><span aria-hidden="true">?</span></summary>';
        $html .= '<span class="stackless-help__pop">';
        if ($title !== '') {
            $html .= '<strong class="stackless-help__title">' . esc_html($title) . '</strong>';
        }
        if ($summary !== '') {
            $html .= '<span class="stackless-help__text">' . esc_html($summary) . '</span>';
        }
        $html .= '<span class="stackless-help__links">' . self::helpLinks($key, $label, $more, '') . '</span>';
        return $html . '</span></details>';
    }

    /**
     * Loads the "?" popover styles and script. The download screen gets them on its own; call
     * this on any other admin screen that prints helpIcon().
     */
    public static function enqueueHelp(): void
    {
        if (!defined('STACKLESS_EDD_PLUGIN_URL')) {
            return;
        }
        $version = defined('STACKLESS_EDD_VERSION') ? STACKLESS_EDD_VERSION : false;
        wp_enqueue_style('stackless-edd-admin-help', STACKLESS_EDD_PLUGIN_URL . 'assets/css/admin-help.css', [], $version);
        wp_enqueue_script('stackless-edd-admin-help', STACKLESS_EDD_PLUGIN_URL . 'assets/js/admin-help.js', [], $version, true);
    }

    /**
     * Module id => its meta box on the download edit screen. register() ends each box with the
     * module's help row, so the modules don't print it themselves. Lite drops the Pro rows.
     * Modules with a tab in the Stackless box (DownloadTabs) get their "?" in the tab instead.
     */
    private const BOXES = [
        'buy_links' => 'stackless-edd-buy-link',
    ];

    public static function register(): void
    {
        add_action('add_meta_boxes_download', [self::class, 'wrapBoxes'], 999);
        DownloadTabs::register();
        add_action('admin_print_styles-post.php', [self::class, 'downloadScreen']);
        add_action('admin_print_styles-post-new.php', [self::class, 'downloadScreen']);
    }

    /**
     * On the download edit screen: the help popovers, the old help-link rows (links style), and
     * a row marked data-stackless-show-if="<checkbox id>" shown only while that download option
     * is ticked.
     */
    public static function downloadScreen(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'download') {
            return;
        }
        self::enqueueHelp();
        echo '<style id="stackless-edd-docs-field">.stackless-docs-field .stackless-docs-link{text-decoration:none;white-space:nowrap}.stackless-docs-field .stackless-docs-link:is(:hover,:focus){text-decoration:underline}.stackless-docs-field .stackless-docs-link::after{content:"\\f504";font:normal 14px/1 dashicons;vertical-align:-2px;margin-left:2px}.stackless-docs-field .stackless-docs-sep{color:#8c8f94;margin:0 8px}</style>';
        wp_add_inline_script('jquery-core', 'jQuery(function($){$("[data-stackless-show-if]").each(function(){var row=$(this),box=$("#"+row.attr("data-stackless-show-if")),sync=function(){row.toggle(box.is(":checked"));};box.on("change",sync);sync();});});');
    }

    /** Ends each known Stackless meta box on the download screen with its module's help row. */
    public static function wrapBoxes(): void
    {
        global $wp_meta_boxes;
        if (!is_array($wp_meta_boxes) || empty($wp_meta_boxes['download']) || !is_array($wp_meta_boxes['download'])) {
            return;
        }
        $modules = array_flip(self::BOXES);
        foreach ($wp_meta_boxes['download'] as $context => $priorities) {
            foreach ((array) $priorities as $priority => $boxes) {
                foreach ((array) $boxes as $box_id => $box) {
                    if (!is_array($box) || !isset($modules[$box_id]) || !is_callable($box['callback'] ?? null)) {
                        continue;
                    }
                    $callback = $box['callback'];
                    $module = (string) $modules[$box_id];
                    $wp_meta_boxes['download'][$context][$priority][$box_id]['callback'] = static function (...$args) use ($callback, $module): void {
                        call_user_func_array($callback, $args);
                        echo self::helpField($module, '', [], true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helpLinks().
                    };
                }
            }
        }
    }

    /** An escaped new-tab link, or '' when $url is empty (a white-labeled site without docs). */
    private static function anchor(string $url, string $label, string $class = ''): string
    {
        if ($url === '') {
            return '';
        }
        return sprintf(
            '<a href="%s" class="stackless-docs-link%s" target="_blank" rel="noopener noreferrer">%s<span class="screen-reader-text"> %s</span></a>',
            esc_url($url),
            $class !== '' ? ' ' . esc_attr($class) : '',
            esc_html($label),
            esc_html__('(opens in a new tab)', 'stackless-lite-edd')
        );
    }
}
