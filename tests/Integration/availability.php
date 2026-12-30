<?php
/** Run on a disposable WP installation in both production and local site modes. */
use WaffoPancake\Gateway\WC_Gateway_Waffo_Pancake;
use WaffoPancake\Gateway\Waffo_Pancake_Blocks;
use WaffoPancake\Waffo_Settings as Settings;
use WaffoPancake\Webhook\Webhook_Setup_Notice;

if (!defined('WP_CLI') || !class_exists('WC_Order')) {
    throw new RuntimeException('Run in a disposable WooCommerce installation.');
}
$check = static function ($ok, $label) {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
};
add_filter('pre_http_request', static function () {
    throw new LogicException('Availability must not make API requests.');
});
$links = static fn () => apply_filters('plugin_action_links_' . plugin_basename(WAFFO_PANCAKE_WC_PLUGIN_FILE), ['deactivate'=>'Deactivate']);
wp_set_current_user(0);
$check(count($links()) === 1, 'No settings link without WooCommerce management permission');
wp_set_current_user(1);
$check(str_contains(html_entity_decode($links()[0]), Settings::settings_url()), 'Manager gets direct payment settings link');
wp_set_current_user(0);
$key = openssl_pkey_new(['private_key_bits'=>2048]);
openssl_pkey_export($key, $pem);
$production = wp_get_environment_type() === 'production';
$valid = ['enabled'=>'yes', 'environment'=>$production ? 'prod' : 'test', 'merchant_id'=>'MER_demo', 'store_id'=>'STO_demo', 'private_key'=>$pem];
$settings = $valid;
add_filter('pre_option_' . Settings::OPTION_NAME, static function () use (&$settings) {
    return $settings;
});
$available = static function (bool $expected): bool {
    $blocks = new Waffo_Pancake_Blocks();
    $blocks->initialize();
    return (new WC_Gateway_Waffo_Pancake())->is_available() === $expected && $blocks->is_active() === $expected;
};
$check($available(true), 'Classic and block checkout ready for matching '.wp_get_environment_type().' site');
foreach (['merchant_id'=>' ', 'store_id'=>'', 'private_key'=>'invalid', 'enabled'=>'no'] as $field=>$value) {
    $settings = [$field=>$value] + $valid;
    $check($available(false), 'Classic and block checkout hidden for invalid '.$field);
}
$settings = ['environment'=>$production ? 'test' : 'prod'] + $valid;
$check($available(false) && str_contains(Webhook_Setup_Notice::description(), 'WP_ENVIRONMENT_TYPE'), 'Wrong site mode hides gateway and explains correction');
$order = wc_create_order();
$order->set_payment_method(Settings::GATEWAY_ID);
$order->save();
$gateway = new WC_Gateway_Waffo_Pancake();
$check($gateway->process_payment($order->get_id())['result'] === 'failure' && !$order->get_transaction_id(), 'Direct payment rejected on mismatched site');
$sync = new WaffoPancake\Order\Waffo_Order_Sync(static fn () => throw new LogicException('Unexpected order lookup'));
try {
    $sync->apply_webhook_event(['eventType'=>'order.completed', 'data'=>['orderMerchantExternalId'=>(string)$order->get_id()]]);
    throw new LogicException('Wrong site webhook accepted');
} catch (RuntimeException $e) {
    $check(str_contains($e->getMessage(), 'environment'), 'Wrong site cannot fulfill through notifications');
}
$order->delete(true);
