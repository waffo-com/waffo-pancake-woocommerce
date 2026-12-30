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
        '/v1/graphql' => ['store'=>['id'=>'STO_demo'], 'product' => ['id' => 'PROD_demo', 'storeId' => 'STO_demo', 'status' => 'active']],
        '/v1/actions/checkout/create-session' => ['sessionId' => 'cs_' . wp_generate_uuid4(), 'checkoutUrl' => 'https://example.test/pay'],
        '/v1/actions/refund-ticket/create-ticket' => ['ticket' => ['id' => 'TKT_demo', 'status' => 'processing']],
        default => throw new RuntimeException('Unexpected endpoint'),
    };
    return ['response' => ['code' => 200], 'headers' => ['x-waffo-environment' => 'test'], 'body' => wp_json_encode(['data' => $data])];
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
$sync->apply_webhook_event(['eventType' => 'order.completed', 'data' => [
    'paymentId' => 'PAY_demo', 'orderMerchantExternalId' => (string) $id, 'orderMetadata' => $session['metadata'],
    'paymentStatus' => 'succeeded', 'chargedAmount' => '19.90', 'currency' => 'USD',
]]);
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

$path = '/v1/actions/checkout/create-session';
$payment = static function ($id, $amount = '9.95') use (&$requests, $path) {
    return [
        'orderMerchantExternalId' => (string) $id, 'paymentId' => 'PAY_' . $id,
        'orderMetadata' => end($requests[$path])['metadata'], 'paymentStatus' => 'succeeded',
        'currency' => 'USD', 'chargedAmount' => $amount,
    ];
};
$expire = static fn ($session) => $sync->apply_webhook_event(['eventType' => 'checkout.expired',
    'data' => ['sessionId' => $session, 'orderId' => null, 'status' => 'expired']]);
foreach (['price', 'currency', 'reference', 'cancelled', 'missing', 'snapshot'] as $fault) {
    $id = $create([$a]);
    $gateway->process_payment($id);
    $data = $payment($id);
    $order = wc_get_order($id);
    if ($fault === 'price' || $fault === 'snapshot') {
        $order->set_total('19.90');
        $order->save();
        if ($fault === 'snapshot') {
            $data['chargedAmount'] = '19.90';
        }
    } elseif ($fault === 'cancelled') {
        $order->update_status('cancelled');
    } elseif ($fault === 'currency') {
        $data['currency'] = 'EUR';
    } elseif ($fault === 'reference') {
        $data['orderMetadata'] = [];
    } else {
        unset($data['paymentId']);
    }
    $sync->apply_webhook_event(['eventType' => 'order.completed', 'data' => $data]);
    $fresh = wc_get_order($id);
    $check(!$fresh->get_date_paid() && !$fresh->get_transaction_id() && $fresh->get_meta('_waffo_payment_review'), "Manual review for $fault");
}
$id = $create([$a]);
$order = wc_get_order($id);
$order->set_total('7.50');
$order->save();
$gateway->process_payment($id);
$check($sync->mark_paid((string) $id, $payment($id, '7.50'), 'webhook'), 'Payment equals discounted checkout total');
$expire(wc_get_order($id)->get_meta('_waffo_checkout_session_id'));
$check(wc_get_order($id)->is_paid(), 'Expired session cannot undo payment');

$id = $create([$a]);
$keys = [];
$timeout = static function ($pre, $args, $url) use ($path, &$keys) {
    if (!str_ends_with($url, $path)) {
        return $pre;
    }
    $keys[] = [$args['headers']['X-Idempotency-Key'], $args['body']];
    return count($keys) === 1 ? new WP_Error('timeout', 'Response lost') : $pre;
};
add_filter('pre_http_request', $timeout, 11, 3);
$check($gateway->process_payment($id)['result'] === 'failure', 'Timeout leaves checkout retryable');
wc_clear_notices();
$check($gateway->process_payment($id)['result'] === 'success' && $keys[0] === $keys[1]
    && $keys[0][0] === $payment($id)['orderMetadata']['wooCheckout'], 'Lost response reuses both key and body');
remove_filter('pre_http_request', $timeout, 11);
$expire('cs_stale');
$check(wc_get_order($id)->has_status('on-hold'), 'Unrelated expiry ignored');
$expire(wc_get_order($id)->get_meta('_waffo_checkout_session_id'));
$check(wc_get_order($id)->has_status('cancelled'), 'Checkout without remote order expires by session');

wp_set_current_user(1);
$dir = wp_upload_dir()['basedir'] . '/woocommerce_uploads';
wp_mkdir_p($dir);
$file = $dir . '/test-' . wp_generate_uuid4() . '.txt';
file_put_contents($file, 'Disposable integration fixture');
$product = $make_product('PROD_demo');
$product->set_downloadable(true);
$dl = new WC_Product_Download();
$dl->set_id(wp_generate_uuid4());
$dl->set_name('Ebook');
$dl->set_file($file);
$product->set_downloads([$dl]);
$product->set_download_limit(3);
$product->set_download_expiry(30);
$product->save();
foreach (['9.95', '4.00'] as $amount) {
    $id = $create([$product]);
    $order = wc_get_order($id);
    $order->set_billing_email('download@example.test');
    $order->save();
    $line = array_key_first($order->get_items());
    $gateway->process_payment($id);
    $sync->mark_paid((string) $id, $payment($id), 'webhook');
    $grants = static fn () => WC_Data_Store::load('customer-download')->get_downloads(['order_id' => $id]);
    $check(count($grants()) === 1, 'One download permission granted');
    $grant = $grants()[0];
    $grant->set_download_count(1);
    $grant->set_downloads_remaining(2);
    $grant->save();
    $expiry = $grant->get_access_expires()->getTimestamp();
    $refund = wc_create_refund([
        'order_id' => $id, 'amount' => $amount, 'refund_payment' => true,
        'line_items' => [$line => ['qty' => 1, 'refund_total' => $amount, 'refund_tax' => []]],
    ]);
    $check(!is_wp_error($refund) && !$grants(), 'WooCommerce revoked the refunded line');
    $event = ['eventType' => 'refund.failed', 'data' => [
        'orderMerchantExternalId' => (string) $id, 'paymentId' => 'PAY_' . $id,
        'refundTicketMerchantExternalId' => $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF),
    ]];
    if ($amount === '4.00') {
        $another = wc_create_refund(['order_id' => $id, 'amount' => '1.00', 'refund_payment' => true]);
        $check(is_wp_error($another) && count(wc_get_order($id)->get_refunds()) === 1, 'Overlapping refund cannot replace the original grant');
    }
    $sync->apply_webhook_event($event);
    $sync->apply_webhook_event($event);
    $check(wc_get_order($id)->is_paid() && count($grants()) === 1, "Failed refund $amount restores one permission");
    $grant = $grants()[0];
    $check((int) $grant->get_download_count() === 1 && (int) $grant->get_downloads_remaining() === 2
        && $grant->get_access_expires()->getTimestamp() === $expiry, 'No reset to download usage or expiry');
}
$id = $create([$product]);
$order = wc_get_order($id);
$order->set_billing_email('outside@example.test');
$order->save();
$gateway->process_payment($id);
$sync->mark_paid((string) $id, $payment($id), 'webhook');
$permissions = static fn () => WC_Data_Store::load('customer-download')->get_downloads(['order_id'=>$id]);
$check(count($permissions()) === 1, 'Dashboard refund fixture has download access');
$event = ['eventType'=>'refund.succeeded', 'eventId'=>'REF_partial', 'data'=>[
    'orderMerchantExternalId'=>(string)$id, 'paymentId'=>'PAY_'.$id, 'currency'=>'USD', 'refundedAmount'=>'2.95',
]];
$verified = ['paymentId'=>'PAY_'.$id, 'orderMerchantExternalId'=>(string)$id, 'status'=>'succeeded',
    'pspAmountDetails'=>['currency'=>'USD', 'amount'=>'2.95']];
$lookup = static function ($response, $args) use (&$verified) {
    $body = json_decode($args['body'], true);
    if (str_contains($body['query'] ?? '', 'query CompletedRefund')) {
        $response['body'] = wp_json_encode(['data'=>['refund'=>['id'=>$body['variables']['id']] + $verified]]);
    }
    return $response;
};
add_filter('pre_http_request', $lookup, 20, 2);
$before = count($requests['/v1/actions/refund-ticket/create-ticket']);
foreach (['paymentId'=>'PAY_other', 'orderMerchantExternalId'=>'0', 'pspAmountDetails'=>['currency'=>'EUR','amount'=>'2.95']] as $key=>$bad) {
    $old = $verified[$key];
    $verified[$key] = $bad;
    try {
        $sync->apply_webhook_event($event);
        throw new LogicException('Unverified refund accepted');
    } catch (RuntimeException $e) {
        $check(!wc_get_order($id)->get_refunds() && count($permissions()) === 1, 'External refund rejects wrong '.$key);
    }
    $verified[$key] = $old;
}
$sync->apply_webhook_event($event);
$sync->apply_webhook_event($event);
$check(count(wc_get_order($id)->get_refunds()) === 1 && wc_get_order($id)->get_total_refunded()==2.95
    && count($permissions()) === 1, 'Partial external refund without ticket reference preserves access once');
$event['eventId'] = 'REF_final';
$event['data']['refundTicketMerchantExternalId'] = 'outside';
$event['data']['refundedAmount'] = $verified['pspAmountDetails']['amount'] = '7.00';
$verified['refundTicketMerchantExternalId'] = 'outside';
$sync->apply_webhook_event($event);
$sync->apply_webhook_event($event);
$check(wc_get_order($id)->has_status('refunded') && count(wc_get_order($id)->get_refunds()) === 2
    && !$permissions(), 'Cumulative full external refund revokes access once');
$check(count($requests['/v1/actions/refund-ticket/create-ticket']) === $before, 'Import does not request another refund');
remove_filter('pre_http_request', $lookup, 20);
wp_delete_file($file);

$ship = $make_product('PROD_demo');
$ship->set_virtual(false);
$ship->save();
$count = count($requests[$path]);
$check($gateway->process_payment($create([$ship]))['result'] === 'failure', 'Free shipping still requires physical fulfillment');
$id = $create([$a]);
$order = wc_get_order($id);
$line = new WC_Order_Item_Shipping();
$line->set_method_title('Shipping');
$line->set_total('4.00');
$order->add_item($line);
$order->calculate_totals(false);
$order->save();
$check($gateway->process_payment($id)['result'] === 'failure', 'Order-pay rejects existing shipping charges');
$id = $create([$a]);
$order = wc_get_order($id);
$order->set_currency('JPY');
$order->set_total('1999.60');
$order->save();
$check($gateway->process_payment($id)['result'] === 'failure', 'Fractional yen never reach checkout');
$check(\WaffoPancake\Order\Payment_Confirmation::mismatch($order, ['currency'=>'JPY','chargedAmount'=>'2000'] + $payment($id)) !== null,
    'Rounded charge cannot fulfill an imprecise order');
foreach (['prod',''] as $mode) {
    $wrongMode = static function ($response) use ($mode) {
        $response['headers']['x-waffo-environment'] = $mode;
        return $response;
    };
    add_filter('pre_http_request', $wrongMode, 20);
    $check($gateway->process_payment($create([$a]))['result'] === 'failure', 'Mismatched or missing checkout environment blocked');
    remove_filter('pre_http_request', $wrongMode, 20);
}
$check(count($requests[$path]) === $count, 'Invalid orders make no session requests');
wc_clear_notices();

$remoteStatus = 'processing';
$lostRef = null;
$recover = static function ($response, $args, $url) use (&$remoteStatus, &$lostRef) {
    $request = json_decode($args['body'], true);
    if (str_ends_with($url, 'refund-ticket/create-ticket')) {
        $lostRef = $request['refundTicketMerchantExternalId'];
        if ($lostRef !== $args['headers']['X-Idempotency-Key']) {
            throw new RuntimeException('Refund is missing its original idempotency key');
        }
        return new WP_Error('timeout', 'Lost refund response');
    }
    if (str_contains($request['query'] ?? '', 'query RefundStatus')) {
        $vars = $request['variables'];
        $response['body'] = wp_json_encode(['data'=>['refundTickets'=>[[
            'status'=>$remoteStatus, 'subjectId'=>$vars['payment'], 'refundTicketMerchantExternalId'=>$vars['reference'],
            'versionData'=>['requestedAmount'=>['amount'=>'1.00','currency'=>'USD']],
        ]]]]);
    }
    return $response;
};
add_filter('pre_http_request', $recover, 20, 3);
foreach (['succeeded','failed'] as $end) {
    $id = $create([$a]);
    $gateway->process_payment($id);
    $sync->mark_paid((string)$id, $payment($id), 'webhook');
    $before = count($requests['/v1/actions/refund-ticket/create-ticket']);
    $check(is_wp_error($gateway->process_refund($id, '1.005')), 'Sub-cent refund rejected before submission');
    $args = ['order_id'=>$id,'amount'=>'1.00','refund_payment'=>true];
    $refund = wc_create_refund($args);
    $check(!is_wp_error($refund) && $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF) === $lostRef
        && as_has_scheduled_action('waffo_pancake_check_refund', [$id,0], 'waffo-pancake'), 'Uncertain refund retains the original reference and check');
    as_unschedule_all_actions('waffo_pancake_check_refund', [$id,0], 'waffo-pancake');
    delete_option('waffo_refund_checks_enabled');
    \WaffoPancake\Order\Refund_Requests::resume();
    $check(as_has_scheduled_action('waffo_pancake_check_refund', [$id,0], 'waffo-pancake'),
        'Upgrade restores outstanding refund checks');
    $remoteStatus = 'processing';
    do_action('waffo_pancake_check_refund', $id, 0);
    $check(as_has_scheduled_action('waffo_pancake_check_refund', [$id,1], 'waffo-pancake')
        && is_wp_error(wc_create_refund($args)), 'Retry checks status and blocks overlapping submissions');
    $remoteStatus = $end;
    if ($end === 'succeeded') {
        do_action('waffo_pancake_check_refund', $id, 1);
        $check(wc_get_order($refund->get_id())->get_meta('_waffo_refund_state') === 'confirmed', 'Missing success webhook recovered');
    } else {
        do_action('woocommerce_order_action_waffo_check_refund', wc_get_order($id));
        $check(!wc_get_order($id)->get_refunds(), 'Manual check restores failed refund');
    }
    do_action('waffo_pancake_check_refund', $id, 1);
    $check(count($requests['/v1/actions/refund-ticket/create-ticket']) === $before + 1, 'No duplicate refund request');
}
remove_filter('pre_http_request', $recover, 20);
