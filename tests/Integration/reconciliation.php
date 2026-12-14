<?php
/** Run on a disposable WooCommerce site. Keep the first 50 orders outstanding. */
use WaffoPancake\Cron\Waffo_Reconcile_Scheduler;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Waffo_Settings;

if (!defined('WP_CLI') || !class_exists('WC_Order')) {
    throw new RuntimeException('Run in a disposable WooCommerce installation.');
}
add_filter('pre_wp_mail', '__return_true');
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($key, $pem);
add_filter('pre_option_' . Waffo_Settings::OPTION_NAME, static fn () => [
    'enabled' => 'yes', 'store_id' => 'STO_demo', 'merchant_id' => 'MER_demo', 'private_key' => $pem,
]);
$check = static function ($ok, $name) {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    echo "PASS $name\n";
};
$ids = [];
$hits = [];
$time = time() - 2 * DAY_IN_SECONDS;
for ($k = 0; $k < 55; $k++) {
    $order = wc_create_order();
    $order->set_currency('USD');
    $order->set_total('10');
    $order->set_status('on-hold');
    $order->set_payment_method('waffo_pancake');
    $order->set_date_created($time + 5 * $k);
    $order->update_meta_data('_waffo_checkout_session_id', 'cs_' . wp_generate_uuid4());
    $order->save();
    if ($k === 54) {
        $checkout = Checkout_Attempt::reserve($order, [
            'currency' => 'USD', 'priceSnapshot' => ['amount' => '10.00'],
        ]);
    }
    $ids[] = $order->get_id();
}
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$hits, $ids, $checkout) {
    if (!str_ends_with($url, '/v1/graphql')) {
        return new WP_Error('offline', 'Offline');
    }
    $id = json_decode($args['body'], true)['variables']['ref'];
    $hits[] = (int) $id;
    $index = array_search((int) $id, $ids, true);
    $status = $index !== false && $index >= 50 ? 'completed' : 'pending';
    $order = [
        'id' => 'ORD_' . $id, 'orderMerchantExternalId' => $id, 'status' => $status,
        'storeId' => 'STO_demo', 'testMode' => true, 'currency' => 'USD',
        'payments' => $status === 'completed' ? [[
            'id' => 'PAY_' . $id, 'status' => 'succeeded',
            'pspAmountDetails' => ['amount' => $index === 51 ? '9.95' : '10.00', 'currency' => 'USD'],
        ]] : [],
    ];
    $rows = $index === 52 ? [$order, $order] : [$order];
    if ($index === 54) {
        $order['metadata'] = ['wooCheckout' => $checkout];
        $unpaid = ['id' => 'ORD_retry', 'status' => 'pending', 'payments' => [],
            'metadata' => wp_json_encode($order['metadata'])] + $order;
        $rows = [$unpaid, $order];
    }
    return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode(['data' => ['onetimeOrders' => $rows]])];
}, 10, 3);
add_action('woocommerce_pre_payment_complete', static function ($id) use ($ids) {
    if ($id === $ids[50]) {
        throw new RuntimeException('Simulate failed persistence for order 51');
    }
});
delete_option('waffo_reconcile_page');
Waffo_Reconcile_Scheduler::run();
$check(count($hits) === 50 && !in_array($ids[50], $hits, true), 'First batch bounded at 50');
$hits = [];
Waffo_Reconcile_Scheduler::run();
$check(in_array($ids[50], $hits, true) && !wc_get_order($ids[50])->is_paid(), 'Next batch reaches 51 and leaves failure retryable');
$check(wc_get_order($ids[51])->get_meta('_waffo_payment_review') && !wc_get_order($ids[51])->is_paid(), 'Cron rejects mismatched charge');
$check(!wc_get_order($ids[52])->is_paid(), 'Ambiguous remote order ignored');
$check(wc_get_order($ids[53])->get_transaction_id() === 'PAY_' . $ids[53], 'Later payment saved despite earlier failures');
$retry = wc_get_order($ids[54]);
$check($retry->is_paid() && $retry->get_transaction_id() === 'PAY_' . $ids[54], 'Cron recovers the only paid checkout after a return');
foreach ($ids as $id) {
    wc_get_order($id)->delete(true);
}
