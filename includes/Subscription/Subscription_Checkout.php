<?php
namespace WaffoPancake\Subscription;

use WaffoPancake\Waffo_Settings;
use WC_Subscriptions_Product as Product;

final class Subscription_Checkout
{
    public const SUBSCRIPTION = '_waffo_wc_subscription_id';
    public const REFERENCE = '_waffo_subscription_reference';

    public static function installed(): bool
    {
        return function_exists('wcs_get_subscriptions_for_order') && function_exists('wcs_create_renewal_order');
    }

    public static function enabled(): bool
    {
        return self::installed() && Waffo_Settings::get('subscriptions') === 'yes';
    }

    public static function features(): array
    {
        if (!self::installed()) {
            return [];
        }
        // Existing subscriptions must remain provider-scheduled even if sign-ups are disabled.
        $features = ['gateway_scheduled_payments', 'subscription_cancellation'];
        if (self::enabled()) {
            $features[] = 'subscriptions';
        }
        return $features;
    }

    public static function period(string $unit, int $interval): ?string
    {
        return match ([$unit, $interval]) {
            ['week', 1] => 'weekly',
            ['month', 1] => 'monthly',
            ['month', 3] => 'quarterly',
            ['year', 1] => 'yearly',
            default => null,
        };
    }

    public static function product_period(object $product, int $quantity): string|\WP_Error
    {
        if (!self::enabled() || $quantity !== 1 || !self::is_fixed_plan($product)) {
            return self::unsupported();
        }
        return self::period(Product::get_period($product), (int) Product::get_interval($product)) ?? self::unsupported();
    }

    private static function is_fixed_plan(object $product): bool
    {
        return !Product::get_trial_length($product)
            && (float) Product::get_sign_up_fee($product) === 0.0
            && !Product::get_length($product)
            && !\WC_Subscriptions_Synchroniser::is_product_synced($product);
    }

    public static function for_order(\WC_Order $order, string $period): int|\WP_Error
    {
        $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'parent']);
        $subscription = count($subscriptions) === 1 ? reset($subscriptions) : null;
        if ($order->get_meta(self::REFERENCE) !== '') {
            return new \WP_Error('waffo_already_started', __(
                'Checkout has already started for this subscription. Check your order before trying again.',
                'waffo-pancake-for-woocommerce'
            ));
        }
        if (!$subscription || !self::matches_signup($order, $subscription, $period)) {
            return self::unsupported();
        }
        return $subscription->get_id();
    }

    private static function matches_signup(\WC_Order $order, \WC_Subscription $subscription, string $period): bool
    {
        return $order->get_payment_method() === Waffo_Settings::GATEWAY_ID
            && $subscription->get_payment_method() === Waffo_Settings::GATEWAY_ID
            && $subscription->has_status('pending')
            && !$subscription->is_manual()
            && !$order->get_coupon_codes()
            && $subscription->get_currency() === $order->get_currency()
            && (float) $order->get_total() > 0
            && $subscription->get_total() === $order->get_total()
            && !$subscription->get_date('trial_end')
            && !$subscription->get_date('end')
            && self::period($subscription->get_billing_period(), (int) $subscription->get_billing_interval()) === $period;
    }

    private static function unsupported(): \WP_Error
    {
        return new \WP_Error('waffo_subscription_terms', __(
            'Waffo Pancake requires one fixed-price subscription with no trial, sign-up fee or coupon. Choose another payment method or contact the store.',
            'waffo-pancake-for-woocommerce'
        ));
    }
}
