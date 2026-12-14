<?php
/** Run only on a disposable WP-CLI site. All API requests use in-memory responses. */
use WaffoPancake\Gateway\WC_Gateway_Waffo_Pancake;
use WaffoPancake\Waffo_Settings;
use WaffoPancake\Webhook\Webhook_Registration;
use WaffoPancake\Webhook\Webhook_Setup;

if (!defined('WP_CLI') || !class_exists('WC_Order')) {
    throw new RuntimeException('Use a disposable WooCommerce site.');
}
add_filter('pre_wp_mail', '__return_true');
wp_set_current_user(1);
$check = static function ($ok, $name) {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    echo "PASS $name\n";
};
$home = 'https://shop.example.test';
add_filter('pre_option_home', static function () use (&$home) {
    return $home;
});
add_filter('home_url', static function ($url) use (&$home) {
    return preg_replace('#^https?://[^/]+#', $home, $url);
});
$option = Waffo_Settings::OPTION_NAME;
$original = get_option($option, null);
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($key, $pem);
$settings = [
    'enabled' => 'yes', 'store_id' => 'STO_demo', 'merchant_id' => 'MER_demo',
    'private_key' => $pem, 'environment' => 'test',
];
$mode = 'test';
$failure = '';
$requests = [];
$hooks = [];
$writes = [];
$api = static function ($pre, $args, $url) use (&$requests, &$hooks, &$writes, &$mode, &$failure) {
    if (!str_starts_with($url, Waffo_Settings::API_BASE_URL . '/v1/')) {
        return new WP_Error('offline', 'Offline');
    }
    $path = wp_parse_url($url, PHP_URL_PATH);
    $body = json_decode($args['body'], true);
    $requests[] = $path;
    if (!isset($args['headers']['X-Signature']) || str_contains($args['body'], 'PRIVATE KEY')) {
        throw new RuntimeException('Expected a signed request without key material');
    }
    $reply = static fn ($body, $code = 200) => [
        'headers' => ['x-waffo-environment' => $mode], 'response' => ['code' => $code], 'body' => wp_json_encode($body),
    ];
    if ($path === '/v1/graphql') {
        if ($failure === 'timeout') {
            return new WP_Error('timeout', 'Timeout');
        }
        if (str_contains($body['query'], 'secret') || $body['variables']['storeId'] !== 'STO_demo') {
            throw new RuntimeException('Unexpected store query');
        }
        $store = ['id' => $failure === 'store' ? 'STO_other' : 'STO_demo', 'storeWebhooks' => $hooks];
        return $reply(['data' => ['store' => $store], 'errors' => $failure === 'partial' ? [['message' => 'partial']] : []]);
    }
    $writes[] = [$path, $body, $args['headers']['X-Idempotency-Key'] ?? ''];
    if ($failure === 'denied') {
        return $reply(['errors' => [['message' => 'Private API detail for test']]], 403);
    }
    if ($path === '/v1/actions/store/add-webhook') {
        $hook = $body + ['id' => 'new'];
        $hooks[] = $hook;
    } elseif ($path === '/v1/actions/store/update-webhook') {
        $index = array_search($body['id'], array_column($hooks, 'id'), true);
        if ($index === false) {
            throw new RuntimeException('Unrelated webhook');
        }
        $hook = $hooks[$index] = $body + $hooks[$index];
    } else {
        throw new RuntimeException('Unexpected API operation');
    }
    if ($failure === 'lost') {
        return new WP_Error('timeout', 'Lost write response');
    }
    return $reply(['data' => ['webhook' => $hook]]);
};
add_filter('pre_http_request', $api, 10, 3);
$run = static function () {
    $time = wp_next_scheduled(Webhook_Setup::HOOK);
    if (!$time) {
        throw new RuntimeException('Missing webhook setup job');
    }
    wp_unschedule_event($time, Webhook_Setup::HOOK);
    do_action(Webhook_Setup::HOOK);
    return Webhook_Setup::status();
};
try {
    delete_option($option);
    Webhook_Setup::deactivate();
    $gateway = new WC_Gateway_Waffo_Pancake();
    $check($gateway->get_option('auto_webhook') === 'yes', 'New merchants default to automatic setup');
    $post = [];
    foreach ($settings + ['auto_webhook' => 'yes'] as $name => $value) {
        $post[$gateway->get_field_key($name)] = $value;
    }
    $gateway->set_post_data($post);
    $gateway->process_admin_options();
    $check(!$requests && Webhook_Setup::status() === 'pending', 'Real gateway save schedules work without remote calls');
    $check($run() === 'ready', 'New merchant registration confirmed');
    $url = Webhook_Setup::url();
    $events = Webhook_Registration::events(false);
    $check(count($writes) === 1 && $writes[0][0] === '/v1/actions/store/add-webhook'
        && $writes[0][1] === ['storeId' => 'STO_demo', 'channel' => 'http', 'url' => $url, 'testMode' => true, 'events' => $events]
        && $writes[0][2] !== '', 'Only the correct HTTPS destination, mode and events are sent with an idempotency key');
    Webhook_Setup::check_upgrade();
    do_action(Webhook_Setup::HOOK);
    $check(!wp_next_scheduled(Webhook_Setup::HOOK) && count($requests) === 2, 'No repeated work during normal page loads');
    Webhook_Setup::saved();
    $check($run() === 'ready' && count($writes) === 1, 'Saving twice never duplicates the endpoint');

    update_option($option, $settings);
    Webhook_Setup::deactivate();
    $other = $hooks[0];
    $other['url'] = 'https://other.example.test/hook';
    $legacy = $hooks[0];
    $legacy['id'] = 'legacy';
    $legacy['events'] = ['chargeback.filed', 'order.completed', 'refund.succeeded', 'refund.failed'];
    $hooks = [$other, $legacy];
    $writes = [];
    Webhook_Setup::check_upgrade();
    $check($run() === 'ready', 'Upgrade with old gateway settings needs no manual save');
    $check(count($writes) === 1 && $writes[0][0] === '/v1/actions/store/update-webhook'
        && $writes[0][1] === ['id' => 'legacy', 'events' => array_merge($legacy['events'], ['checkout.expired'])]
        && $other === $hooks[0], 'Only missing events appended without changing another endpoint or existing settings');
    update_option($option, $settings + ['subscriptions' => 'yes']);
    $check($run() === 'ready' && count($hooks[1]['events']) === 13, 'Subscription opt-in adds all eight events');
    update_option($option, $settings);
    $check($run() === 'ready' && count($writes) === 2 && count($hooks[1]['events']) === 13, 'Opting out keeps existing renewal delivery');

    $hooks = [$other];
    Webhook_Setup::deactivate();
    Webhook_Setup::check_upgrade();
    $check($run() === 'unmatched' && count($writes) === 2, 'Upgrade cannot register an unrelated local address');
    $failure = 'denied';
    Webhook_Setup::saved();
    $check($run() === 'permission' && !wp_next_scheduled(Webhook_Setup::HOOK), 'No retry loop on insufficient permissions');
    ob_start();
    $gateway->admin_options();
    $html = ob_get_clean();
    $check(str_contains($html, 'owner or admin') && str_contains($html, 'checkout.expired')
        && str_contains(html_entity_decode($html), $url) && !str_contains($html, 'Private API detail'), 'Gateway settings show a safe manual fallback, endpoint and event list');
    $check(Waffo_Settings::get('enabled') === 'yes', 'Payment settings remain enabled');
    $writes = [];
    foreach (['store', 'partial'] as $failure) {
        Webhook_Setup::saved();
        $check($run() === 'failed' && !$writes, "No write on $failure lookup");
    }
    $failure = '';
    foreach (['prod', ''] as $mode) {
        Webhook_Setup::saved();
        $check($run() === 'environment' && !$writes, 'Missing or wrong API environment prevents mutation');
    }
    $mode = 'test';
    $failure = 'lost';
    Webhook_Setup::saved();
    $check($run() === 'pending' && count($writes) === 1, 'An unacknowledged creation schedules a bounded recheck');
    $failure = '';
    $check($run() === 'ready' && count($writes) === 1, 'Read back on retry avoids another write');
    $failure = 'timeout';
    Webhook_Setup::saved();
    $check($run() === 'pending' && $run() === 'pending' && $run() === 'failed'
        && !wp_next_scheduled(Webhook_Setup::HOOK), 'Temporary failures stop after three attempts');
    $failure = '';
    $requests = [];
    $home = 'http://shop.example.test';
    Webhook_Setup::saved();
    $check($run() === 'https' && !$requests, 'Insecure HTTP is not registered');
    $home = 'https://shop.example.test';
    Webhook_Setup::saved();
    $home = 'https://clone.example.test';
    $run();
    $check(!$requests, 'A queued job copied to a new host cannot write');
    Webhook_Setup::check_upgrade();
    $check($run() === 'unmatched' && count($writes) === 1, 'Cloned site requires review');
    update_option($option, $settings + ['auto_webhook' => 'no']);
    Webhook_Setup::check_upgrade();
    $check(!wp_next_scheduled(Webhook_Setup::HOOK) && Webhook_Setup::status() === '', 'Manual mode disables future checks');
    $home = 'https://shop.example.test';
    update_option($option, $settings);
    update_option($option, ['enabled' => 'no'] + $settings);
    $check(!wp_next_scheduled(Webhook_Setup::HOOK), 'Disabling the gateway cancels pending setup');
} finally {
    if ($original === null) {
        delete_option($option);
    } else {
        update_option($option, $original);
    }
    Webhook_Setup::deactivate();
    remove_filter('pre_http_request', $api, 10);
}
