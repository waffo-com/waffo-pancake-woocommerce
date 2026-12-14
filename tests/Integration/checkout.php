<?php
/** Run via wp eval-file on a disposable WooCommerce site, without external traffic. */
use WaffoPancake\Gateway\WC_Gateway_Waffo_Pancake;
use WaffoPancake\Order\Waffo_Order_Sync;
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

$requests = [];
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$requests) {
    if (!str_starts_with($url, Waffo_Settings::API_BASE_URL)) {
        return new WP_Error('unexpected_request', 'No network in the integration test');
    }
    $path = wp_parse_url($url, PHP_URL_PATH);
    $request = json_decode($args['body'], true);
    $requests[$path][] = $request;
    $data = match ($path) {
        '/v1/graphql' => ['product' => ['id' => 'PROD_demo', 'storeId' => 'STO_demo', 'status' => 'active']],
        '/v1/actions/checkout/create-session' => ['sessionId' => 'cs_demo', 'checkoutUrl' => 'https://example.test/pay'],
        '/v1/actions/refund-ticket/create-ticket' => ['ticket' => ['id' => 'TKT_demo', 'status' => 'processing']],
        default => throw new RuntimeException('Unexpected endpoint'),
    };
    return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode(['data' => $data])];
}, 10, 3);
$gateway = new WC_Gateway_Waffo_Pancake();
$check(!$gateway->supports('subscriptions'), 'Subscription sign-up requires opt-in');
$make_product = static function ($id) {
    $product = new WC_Product_Simple();
    $product->set_name('Checkout ' . $id);
    $product->set_regular_price('9.95');
    $product->set_virtual(true);
    $product->update_meta_data('_waffo_product_id', $id);
    $product->save();
    return $product;
};
$a = $make_product('PROD_demo');
$b = $make_product('PROD_other');
$c = $make_product('');
$create = static function (array $products, int $quantity = 1) use ($gateway) {
    $order = wc_create_order();
    $order->set_currency('USD');
    $order->set_payment_method($gateway);
    foreach ($products as $product) {
        $order->add_product($product, $quantity);
    }
    $order->calculate_totals();
    $order->save();
    return $order->get_id();
};
foreach ([[$a, $b], [$a, $c], [$c, $a], [$c]] as $products) {
    $id = $create($products);
    $check($gateway->process_payment($id)['result'] === 'failure', 'Invalid order blocked');
    $check(!$requests && wc_get_order($id)->has_status('pending'), 'Order unchanged, no API requests');
    wc_clear_notices();
}
$wrong = $create([$b]);
$check($gateway->process_payment($wrong)['result'] === 'failure', 'Mismatched remote product blocked');
$check(empty($requests['/v1/actions/checkout/create-session']), 'Mismatch cannot start checkout');
wc_clear_notices();
$id = $create([$a], 2);
$check($gateway->process_payment($id)['result'] === 'success', 'Two units of the same product');
$session = $requests['/v1/actions/checkout/create-session'][0];
$check($session['allowPromotionCodes'] === false, 'WooCommerce owns the checkout total');
$check($session['productId'] === 'PROD_demo' && $session['priceSnapshot']['amount'] === '19.90', 'Order total preserved');
$check(wc_get_order($id)->has_status('on-hold'), 'Awaiting payment');
$sync = new Waffo_Order_Sync(static fn ($order_id) => wc_get_order($order_id));
$sync->apply_webhook_event(['eventType' => 'order.completed', 'data' => ['paymentId' => 'PAY_demo', 'orderMerchantExternalId' => (string) $id]]);
$check(wc_get_order($id)->get_transaction_id() === 'PAY_demo', 'Payment saved');
$refund = wc_create_refund(['order_id' => $id, 'amount' => '19.90', 'refund_payment' => true, 'restock_items' => false]);
$check(!is_wp_error($refund) && wc_get_order($id)->has_status('refunded'), 'WooCommerce records submitted refund');
$ticket = $requests['/v1/actions/refund-ticket/create-ticket'][0];
$check($ticket['paymentId'] === 'PAY_demo' && $ticket['refundTicketMerchantExternalId'] === $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF), 'Ticket matches refund');
$sync->apply_webhook_event(['eventType' => 'refund.succeeded', 'eventId' => 'REF_demo', 'data' => [
    'paymentId' => 'PAY_demo', 'orderMerchantExternalId' => (string) $id,
    'refundTicketMerchantExternalId' => $ticket['refundTicketMerchantExternalId'], 'refundedAmount' => '19.90', 'currency' => 'USD',
]]);
$notes = implode("\n", wp_list_pluck(wc_get_order_notes(['order_id' => $id]), 'content'));
$check(str_contains($notes, 'TKT_demo') && str_contains($notes, 'REF_demo'), 'Ticket and final outcome both visible');
