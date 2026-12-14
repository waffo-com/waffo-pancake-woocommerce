<?php
/** CI only. Exercise the public Subscriptions Core with simulated gateway eligibility. */
if (!defined('WP_CLI') || getenv('TEST_WCS') !== 'yes') {
    return;
}
add_action('plugins_loaded', static function () {
    $core = getenv('WCS_CORE') . '/includes/';
    require $core . 'class-wc-subscriptions-core-plugin.php';
    require_once $core . 'gateways/class-wc-subscriptions-core-payment-gateways.php';

    class Test_Gateway_Eligibility extends WC_Subscriptions_Core_Payment_Gateways
    {
        public static function get_available_payment_gateways($gateways)
        {
            if (!WC_Subscriptions_Cart::cart_contains_subscription()) {
                return $gateways;
            }
            return array_filter($gateways, static fn ($gateway) => $gateway->supports('subscriptions'));
        }

        public static function has_available_payment_method($subscription)
        {
            return (bool) self::get_payment_gateway($subscription->get_payment_method());
        }

        public static function gateway_supports_subscriptions($gateway)
        {
            return $gateway->supports('subscriptions');
        }
    }
    new class extends WC_Subscriptions_Core_Plugin {
        public function get_gateways_handler_class()
        {
            return Test_Gateway_Eligibility::class;
        }
    };
}, -1);
