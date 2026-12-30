<?php
/** Run via wp eval-file on an isolated WooCommerce + Subscriptions site. No outbound traffic. */
use WaffoPancake\Order\Waffo_Order_Sync;
use WaffoPancake\Subscription\Subscription_Checkout;
use WaffoPancake\Subscription\Subscription_Sync;
use WaffoPancake\Waffo_Settings;

if (!defined('WP_CLI') || !Subscription_Checkout::installed()) {
    throw new RuntimeException('Install WooCommerce Subscriptions in a disposable test site.');
}
add_filter('pre_wp_mail', '__return_true');
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($key, $pem);
add_filter('pre_option_' . Waffo_Settings::OPTION_NAME, static fn () => [
    'enabled' => 'yes', 'subscriptions' => 'yes', 'store_id' => 'STO_demo',
    'merchant_id' => 'MER_demo', 'environment' => 'test', 'private_key' => $pem,
]);
$check = static function ($ok, $name) {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    echo "PASS $name\n";
};
$requests = [];
$period_end = gmdate('Y-m-d', strtotime('+1 month')) . 'T06:17:05.000Z';
$period_number = 1;
$remote_status = 'active';
$cancel_mode = null;
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$requests, &$period_end, &$period_number, &$id, &$remote_status, &$cancel_mode) {
    if (!str_starts_with($url, Waffo_Settings::API_BASE_URL)) {
        return new WP_Error('unexpected_request', 'No network in the integration test');
    }
    $path = wp_parse_url($url, PHP_URL_PATH);
    $body = json_decode($args['body'], true);
    $requests[$path][] = $body;
    $data = match ($path) {
        '/v1/graphql' => str_contains($body['query'], 'subscriptionOrder(')
            ? ['subscriptionOrder' => [
                'id' => $body['variables']['id'], 'storeId' => 'STO_demo', 'testMode' => true,
                'orderMerchantExternalId' => (string) $id, 'currentPeriodNumber' => $period_number,
                'currentPeriodEnd' => $period_end, 'status' => $remote_status, 'cancelEffectiveMode' => $cancel_mode,
            ]]
            : ['store'=>['id'=>'STO_demo'], 'product' => ['id' => 'PROD_demo', 'storeId' => 'STO_demo', 'status' => 'active', 'billingPeriod' => 'monthly']],
        '/v1/actions/checkout/create-session' => ['sessionId' => 'cs_' . wp_generate_uuid4(), 'checkoutUrl' => 'https://example.test/pay'],
        '/v1/actions/refund-ticket/create-ticket' => ['ticket' => ['id' => 'TKT_demo', 'status' => 'processing']],
        '/v1/actions/subscription-order/cancel-order' => ['status' => 'canceling', 'orderId' => 'ORD_demo'],
        default => throw new RuntimeException('Unexpected endpoint'),
    };
    return ['response' => ['code' => 200], 'headers' => ['x-waffo-environment' => 'test'], 'body' => wp_json_encode(['data' => $data])];
}, 10, 3);

$gateway = new WaffoPancake\Gateway\WC_Gateway_Waffo_Pancake();
$check($gateway->supports('subscriptions') && $gateway->supports('gateway_scheduled_payments'), 'Pancake owns renewals');
$item = new WC_Product_Subscription();
$item->set_name('Monthly test');
$item->set_virtual(true);
$item->set_regular_price('16.00');
$item->set_price('16.00');
foreach (['price' => '16.00', 'period' => 'month', 'period_interval' => 1, 'length' => 0, 'trial_length' => 0, 'sign_up_fee' => 0] as $key => $value) {
    $item->update_meta_data('_subscription_' . $key, $value);
}
$item->update_meta_data('_waffo_product_id', 'PROD_demo');
$item->save();
$check(Subscription_Checkout::product_period($item, 1) === 'monthly', 'Simple monthly subscription');
$check(is_wp_error(Subscription_Checkout::product_period($item, 2)), 'Multiple subscriptions rejected');
foreach (['trial_length' => 7, 'sign_up_fee' => 2, 'length' => 12, 'period_interval' => 2] as $term => $value) {
    $unsupported = clone $item;
    $unsupported->update_meta_data('_subscription_' . $term, $value);
    $check(is_wp_error(Subscription_Checkout::product_period($unsupported, 1)), 'Unsupported term rejected: ' . $term);
}
$signup = static function () use ($item, $gateway, $check) {
    $order = wc_create_order(['customer_id' => 1]);
    $order->set_currency('USD');
    $order->set_billing_email('integration@example.test');
    $order->set_payment_method($gateway);
    $order->add_product($item, 1);
    $order->calculate_totals();
    $order->save();
    $id = $order->get_id();
    $sub = wcs_create_subscription(['order_id' => $id, 'billing_period' => 'month', 'billing_interval' => 1]);
    $check(!is_wp_error($sub), 'Created WCS record');
    $sub->set_payment_method($gateway);
    $sub->set_requires_manual_renewal(false);
    $sub->add_product($item, 1);
    $sub->calculate_totals();
    $sub->update_dates(['next_payment' => gmdate('Y-m-d H:i:s', strtotime('+1 month'))]);
    $sub->save();
    $sid = $sub->get_id();
    return [$order, $sub, $id, $sid];
};
[$order, $sub, $id, $sid] = $signup();
$order->set_payment_method('cod');
$check(is_wp_error(Subscription_Checkout::for_order($order, 'monthly')), 'Another gateway owns the parent order');
$order->set_payment_method($gateway);
$sub->set_payment_method('cod');
$sub->save();
$check($gateway->process_payment($id)['result'] === 'failure' && !$requests, 'Another gateway owns the subscription');
wc_clear_notices();
$sub->set_payment_method($gateway);
$sub->save();
$overlap = static function ($response, $args, $url) use ($id, $gateway, &$second) {
    if (str_ends_with($url, '/checkout/create-session') && !isset($second)) {
        $second = true;
        $second = $gateway->process_payment($id);
    }
    return $response;
};
add_filter('pre_http_request', $overlap, 12, 3);
$result = $gateway->process_payment($id);
remove_filter('pre_http_request', $overlap, 12);
$check($second['result'] === 'failure', 'Overlapping session creation blocked');
wc_clear_notices();
$check($result['result'] === 'success', 'Subscription checkout');
$path = '/v1/actions/checkout/create-session';
$payload = $requests[$path][0];
$check($payload['withTrial'] === false && $payload['allowPromotionCodes'] === false && $payload['priceSnapshot']['amount'] === '16.00', 'No overrides for fixed price');
$check($gateway->process_payment($id)['result'] === 'failure' && count($requests[$path]) === 1, 'Duplicate checkout blocked');
$sync = new Waffo_Order_Sync(static fn ($order_id) => wc_get_order($order_id));
$send = static function ($type, $period, $time, $extra = []) use ($sync, &$id, &$payload) {
    $sync->apply_webhook_event([
        'eventType' => 'subscription.' . $type,
        'timestamp' => gmdate('c', $time),
        'data' => $extra + [
            'orderId' => 'ORD_demo', 'orderMerchantExternalId' => (string) $id,
            'orderMetadata' => $payload['metadata'], 'periodNumber' => $period,
            'paymentId' => 'PAY_' . $period, 'paymentStatus' => 'succeeded',
            'currency' => 'USD', 'chargedAmount' => '16.00',
        ],
    ]);
};
$now = time();
$send('payment_succeeded', 1, $now, ['orderMetadata' => []]);
$check(!wc_get_order($id)->is_paid(), 'Wrong checkout ignored');
$send('activated', 1, $now, ['currentPeriodEnd' => gmdate('Y-m-d', strtotime('+1 month'))]);
$check(!wc_get_order($id)->is_paid(), 'Lifecycle event alone cannot settle order');
$send('payment_succeeded', 1, $now);
$check(wc_get_order($id)->get_transaction_id() === 'PAY_1' && wcs_get_subscription($sid)->has_status('active'), 'First payment activates subscription');
$check(wcs_get_subscription($sid)->get_time('next_payment') === strtotime($period_end), 'First period retains the exact UTC second');
WC_Subscriptions_Manager::process_renewal($sid, 'active', 'Simulated local billing cycle');
$check(!wcs_get_subscription($sid)->get_related_orders('ids', 'renewal'), 'WooCommerce scheduler does not bill');
$send('past_due', 2, $now + 1, ['orderId' => 'ORD_unrelated']);
$check(wcs_get_subscription($sid)->has_status('active'), 'Unrelated subscription ignored');
$send('past_due', 2, $now + 1);
$check(wcs_get_subscription($sid)->has_status('on-hold'), 'Overdue subscription put on hold');
$period_number = 2;
$period_end = gmdate('Y-m-d', strtotime('+2 months')) . 'T21:43:28.000Z';
$send('payment_succeeded', 2, $now + 2);
$check(wcs_get_subscription($sid)->has_status('on-hold'), 'Charge before recovery retains the hold');
$send('recovered', 2, $now + 2);
$send('past_due', 2, $now + 1);
$check(wcs_get_subscription($sid)->has_status('active'), 'Recovery wins over late delivery');
$send('payment_succeeded', 2, $now + 2);
$next = substr($period_end, 0, 10);
$period_end = $next;
try {
    $send('renewed', 2, $now + 3, ['currentPeriodEnd' => $next]);
    throw new LogicException('A date-only API response must be retried');
} catch (WaffoPancake\Api\Waffo_Api_Exception $error) {
    $check(wcs_get_subscription($sid)->get_date('next_payment') === $next . ' 21:43:28', 'Failed lookup preserves the previous schedule');
}
$period_end = $next . 'T22:45:12.000Z';
$send('renewed', 2, $now + 3, ['currentPeriodEnd' => $next]);
$check(wcs_get_subscription($sid)->get_time('next_payment') === strtotime($period_end), 'Renewal retry applies the precise billing time');
$renewals = wcs_get_subscription($sid)->get_related_orders('ids', 'renewal');
$check(count($renewals) === 1, 'Exactly one renewal on duplicate charge');
$renewal = wc_get_order(reset($renewals));
$check($renewal->get_transaction_id() === 'PAY_2' && $renewal->is_paid(), 'Renewal records its own transaction');
$check(Subscription_Sync::refund_order(wc_get_order($id), ['periodNumber' => 2, 'paymentId' => 'PAY_2'])->get_id() === $renewal->get_id(), 'Refund resolves to renewal');
$check(Subscription_Sync::refund_order(wc_get_order($id), ['periodNumber' => 2, 'paymentId' => 'PAY_1']) === null, 'Wrong payment cannot touch renewal');
$scheduled_end = static fn () => as_next_scheduled_action('woocommerce_scheduled_subscription_end_of_prepaid_term', ['subscription_id' => $sid]);
$send('canceling', 2, $now + 4, ['currentPeriodEnd' => $next]);
$check(wcs_get_subscription($sid)->has_status('pending-cancel'), 'End-of-period cancellation');
$check($scheduled_end() === strtotime($period_end), 'Remote cancellation schedules the exact end');
$send('uncanceled', 2, $now + 5);
$check(wcs_get_subscription($sid)->has_status('active'), 'Cancellation withdrawn');
$cancel_path = '/v1/actions/subscription-order/cancel-order';
$check(empty($requests[$cancel_path]), 'Inbound cancellation is not sent back to Pancake');
$fail = static fn () => new WP_Error('not_confirmed', 'Temporary error');
add_filter('pre_http_request', $fail, 15);
try {
    wcs_get_subscription($sid)->update_status('pending-cancel');
    throw new LogicException('Cancellation should have failed');
} catch (RuntimeException $error) {
    $check(wcs_get_subscription($sid)->has_status('active'), 'Failed provider cancellation leaves subscription active');
} finally {
    remove_filter('pre_http_request', $fail, 15);
}
$requests[$cancel_path] = [];
wcs_get_subscription($sid)->update_status('pending-cancel');
$check(($requests[$cancel_path] ?? []) === [['orderId' => 'ORD_demo']], 'WooCommerce cancellation sent to Pancake once');
$check($scheduled_end() === strtotime($period_end), 'Local cancellation preserves the paid-through second');
wcs_get_subscription($sid)->update_dates(['end' => $next . ' 00:00:00']);
$send('canceling', 2, $now + 6, ['currentPeriodEnd' => $next]);
$check(wcs_get_subscription($sid)->get_time('end') === strtotime($period_end) && $scheduled_end() === strtotime($period_end), 'Canceling event repairs an existing midnight task');
$refund = wc_create_refund(['order_id' => $renewal->get_id(), 'amount' => '16.00', 'refund_payment' => true]);
$check(!is_wp_error($refund) && $scheduled_end() === strtotime($period_end), 'Refund pending preserves the paid-through task');
$cancel_mode = 'period_end';
$remote_status = 'canceled';
$send('canceled', 2, $now + 7);
$check(wcs_get_subscription($sid)->has_status('pending-cancel') && wcs_get_subscription($sid)->is_download_permitted()
    && $scheduled_end() === strtotime($period_end), 'Early cancellation while the full refund is pending preserves prepaid access');
$sync->apply_webhook_event(['eventType' => 'refund.failed', 'data' => [
    'orderMerchantExternalId' => (string) $id, 'paymentId' => 'PAY_2', 'periodNumber' => 2,
    'refundTicketMerchantExternalId' => $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF),
]]);
$check(wc_get_order($renewal->get_id())->is_paid() && wcs_get_subscription($sid)->has_status('pending-cancel')
    && $scheduled_end() === strtotime($period_end), 'Failed renewal refund keeps original access and cancellation');
$send('canceled', 2, $now + 7);
$send('canceled', 2, $now + 7);
$check(wcs_get_subscription($sid)->has_status('pending-cancel') && wcs_get_subscription($sid)->is_download_permitted()
    && $scheduled_end() === strtotime($period_end), 'Early final cancellation retains prepaid renewal access and original cutoff');
$cancel_mode = 'now';
$send('canceled', 2, $now + 8);
$check(!wcs_get_subscription($sid)->is_download_permitted(), 'Immediate cancellation closes access even before the scheduled cutoff');
$remote_status = 'active';
$cancel_mode = null;
$send('activated', 1, $now, ['currentPeriodEnd' => gmdate('Y-m-d', strtotime('+1 month'))]);
$check(wcs_get_subscription($sid)->has_status('cancelled') && count($requests[$cancel_path]) === 1, 'Terminal cancellation stays final');

$period_number = 1;
$requests[$cancel_path] = [];
[, , $id, $sid] = $signup();
$gateway->process_payment($id);
$payload = end($requests[$path]);
wcs_get_subscription($sid)->update_status('cancelled');
add_filter('pre_http_request', $fail, 15);
try {
    $send('payment_succeeded', 1, $now);
    throw new LogicException('A failed remote lookup must be retryable');
} catch (WaffoPancake\Api\Waffo_Api_Exception $error) {
    $check(!wc_get_order($id)->is_paid() && !$requests[$cancel_path], 'No fulfillment or cancellation before verifying a late charge');
} finally {
    remove_filter('pre_http_request', $fail, 15);
}
$send('payment_succeeded', 1, $now);
$send('activated', 1, $now + 1);
$check(count($requests[$cancel_path]) === 1 && wcs_get_subscription($sid)->has_status('cancelled')
    && !wc_get_order($id)->is_paid(), 'Late activation after cancellation stops billing once without fulfillment');
$check((bool) wc_get_order($id)->get_meta('_waffo_payment_review'), 'Late first charge requires manual review');

[, , $id, $sid] = $signup();
$gateway->process_payment($id);
$sync->apply_webhook_event(['eventType' => 'checkout.expired', 'data' => [
    'sessionId' => wc_get_order($id)->get_meta('_waffo_checkout_session_id'), 'status' => 'expired', 'orderId' => null,
]]);
$check(wc_get_order($id)->has_status('cancelled') && wcs_get_subscription($sid)->has_status('cancelled')
    && count($requests[$cancel_path]) === 1, 'Unpaid session expires without sending a remote cancellation');
$payload = end($requests[$path]);
$remote_status = 'canceling';
$send('activated', 1, $now);
$check(count($requests[$cancel_path]) === 1 && wcs_get_subscription($sid)->has_status('cancelled'),
    'Already canceling remote subscription receives no duplicate request');
$remote_status = 'active';

[, , $id, $sid] = $signup();
$gateway->process_payment($id);
$payload = end($requests[$path]);
$send('payment_succeeded', 1, $now);
$send('canceling', 1, $now + 1);
$refund = wc_create_refund(['order_id' => $id, 'amount' => '16.00', 'refund_payment' => true]);
$check(!is_wp_error($refund) && wcs_get_subscription($sid)->has_status('pending-cancel'), 'Full refund waits for final outcome');
$sync->apply_webhook_event(['eventType' => 'refund.succeeded', 'data' => [
    'orderMerchantExternalId' => (string) $id, 'paymentId' => 'PAY_1', 'periodNumber' => 1,
    'refundTicketMerchantExternalId' => $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF),
]]);
$check(wcs_get_subscription($sid)->has_status('cancelled'), 'Confirmed full refund releases the WCS cancellation');
