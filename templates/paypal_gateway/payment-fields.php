<?php
/**
 * PayPal payment fields inside EDD's purchase form.
 *
 * Override by copying to yourtheme/stackless-edd/paypal_gateway/payment-fields.php.
 * Since 2.0.0 the card fields, Fastlane and wallets need the #stackless-paypal-card,
 * #stackless-paypal-card-fields and #stackless-paypal-wallets containers and the two extra
 * hidden inputs; an older override keeps working with the PayPal buttons only.
 *
 * @var \StacklessEDD\Modules\PayPalGateway\Gateway $gateway
 * @var string $description
 * @var string $context        checkout
 * @var string $mode           order|setup
 * @var bool   $requires_vault
 * @var bool   $renews_by_invoice Subscriptions bought now renew by emailed invoice (nothing is saved at PayPal).
 * @var string $intent         capture|authorize
 * @var string $currency
 * @var string $total
 * @var bool   $wallets        Apple Pay and Google Pay may show (one-time payments only)
 *
 * @package StacklessEDD
 */

defined('ABSPATH') || exit;
?>
<fieldset id="stackless-paypal-fields" class="stackless-paypal" data-stackless-paypal="1">
	<legend><?php echo esc_html($gateway->checkoutLabel()); ?></legend>
	<?php if ($description !== '') : ?>
		<div class="stackless-paypal__description"><?php echo wp_kses_post(wpautop(wptexturize($description))); ?></div>
	<?php endif; ?>

	<?php if ($requires_vault) : ?>
		<p class="stackless-paypal__vault-note"><?php esc_html_e('Your PayPal account or card will be saved at PayPal so future subscription payments are taken automatically. You can remove it any time from your account page.', 'stackless-lite-edd'); ?></p>
	<?php elseif (!empty($renews_by_invoice)) : ?>
		<p class="stackless-paypal__vault-note"><?php esc_html_e('You pay with PayPal today. Before each renewal, we email you an invoice to pay.', 'stackless-lite-edd'); ?></p>
	<?php endif; ?>

	<div
		id="stackless-paypal-buttons"
		class="stackless-paypal__buttons"
		data-context="<?php echo esc_attr($context); ?>"
		data-mode="<?php echo esc_attr($mode); ?>"
		data-vault="<?php echo $requires_vault ? '1' : '0'; ?>"
		data-invoice="<?php echo !empty($renews_by_invoice) ? '1' : '0'; ?>"
		data-intent="<?php echo esc_attr($intent); ?>"
		data-currency="<?php echo esc_attr($currency); ?>"
		data-total="<?php echo esc_attr($total); ?>"
		data-wallets="<?php echo !empty($wallets) ? '1' : '0'; ?>"
	></div>
	<div class="stackless-paypal__messages" id="stackless-paypal-messages"></div>
	<div class="stackless-paypal__wallets" id="stackless-paypal-wallets"></div>
	<div class="stackless-paypal__card" id="stackless-paypal-card" hidden>
		<p class="stackless-paypal__or"><?php esc_html_e('Or pay with a card', 'stackless-lite-edd'); ?></p>
		<div class="stackless-paypal__card-fields" id="stackless-paypal-card-fields"></div>
	</div>
	<p class="stackless-paypal__status" role="status" aria-live="polite"></p>

	<input type="hidden" name="<?php echo esc_attr(\StacklessEDD\Modules\PayPalGateway\Gateway::FIELD_ORDER); ?>" value="" />
	<input type="hidden" name="<?php echo esc_attr(\StacklessEDD\Modules\PayPalGateway\Gateway::FIELD_SETUP); ?>" value="" />
	<input type="hidden" name="<?php echo esc_attr(\StacklessEDD\Modules\PayPalGateway\Gateway::FIELD_FASTLANE); ?>" value="" />
	<input type="hidden" name="<?php echo esc_attr(\StacklessEDD\Modules\PayPalGateway\Gateway::FIELD_FUNDING); ?>" value="" />
	<noscript><p><?php esc_html_e('Complete your purchase and you will be sent to PayPal to pay.', 'stackless-lite-edd'); ?></p></noscript>
</fieldset>
