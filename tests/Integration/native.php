<?php
/** Disposable WordPress site, synthetic Pancake responses, no WCS required. */
use WaffoPancake\Gateway\Checkout_Product;
use WaffoPancake\Gateway\WC_Gateway_Waffo_Pancake;
use WaffoPancake\Native\Access;
use WaffoPancake\Native\Account;
use WaffoPancake\Native\Catalog;
use WaffoPancake\Native\Checkout;
use WaffoPancake\Native\Guards;
use WaffoPancake\Native\Offer;
use WaffoPancake\Native\Payments;
use WaffoPancake\Native\Product_Editor;
use WaffoPancake\Native\Records;
use WaffoPancake\Native\Subscriptions;
use WaffoPancake\Native\Storefront;
use WaffoPancake\Native\Site_Binding;
use WaffoPancake\Native\Subscription_Checks;
use WaffoPancake\Order\Waffo_Order_Sync;
use WaffoPancake\Waffo_Settings as S;
use WaffoPancake\Webhook\Webhook_Setup as H;

if (!defined('WP_CLI') || !class_exists('WC_Order') || function_exists('wcs_get_subscription')) {
    throw new RuntimeException('Use a disposable installation without WCS.');
}
$check = static function ($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
};
add_filter('pre_wp_mail', '__return_true');
$key = openssl_pkey_new(['private_key_bits'=>2048]);
openssl_pkey_export($key, $pem);
$mode = wp_get_environment_type() === 'production' ? 'prod' : 'test';
$settings = ['enabled'=>'yes','environment'=>$mode,'merchant_id'=>'MER_n','private_key'=>$pem,'store_id'=>'STO_n'];
add_filter('pre_option_' . S::OPTION_NAME, static function () use (&$settings) {return $settings;});
add_filter('pre_option_home', static fn()=>'https://example.test');
add_filter('pre_option_woocommerce_currency',static fn()=>'USD');
add_filter('rest_url',static fn($url,$route)=>'https://example.test/wp-json/'.ltrim($route,'/'),11,2);
$apiOrder = null;
$posts = [];
$products = [];
$keys = [];
$lost = true;
add_filter('pre_http_request',static function ($pre,$args,$url) use (&$posts,&$apiOrder,&$products,&$keys,&$lost,$mode) {
    if (!str_starts_with($url, S::API_BASE_URL)) {
        return new WP_Error('offline');
    }
    $path = wp_parse_url($url, PHP_URL_PATH);
    $body = json_decode($args['body'],true);
    $posts[$path][] = $body;
    if ($path === '/v1/actions/subscription-product/create-product') {
        $keys[] = $args['headers']['X-Idempotency-Key'];
        $sku = ['id'=>count($products) ? 'PROD_next' : 'PROD_mock','status'=>'active',
            'prices'=>[['currency'=>'USD','priceInfo'=>$body['prices']['USD']]]] + $body;
        if ($lost) {
            $lost = false;
            return new WP_Error('lost','Response lost');
        }
        $products[$sku['id']] = $sku;
        $data = ['product'=>$sku];
    } elseif ($path === '/v1/actions/subscription-order/cancel-order') {
        $apiOrder['status'] = 'canceling';
        $data = ['orderId'=>$apiOrder['id'],'status'=>'canceling'];
    } elseif ($path === '/v1/graphql') {
        $data = ['store'=>['id'=>'STO_n','storeWebhooks'=>[[
            'id'=>'h','url'=>H::url(),'testMode'=>$mode==='test','channel'=>'http','events'=>H::events(),
        ]]],'subscriptionProduct'=>$products[$body['variables']['id'] ?? ''] ?? null,
            'subscriptionOrders'=>$apiOrder ? [$apiOrder] : []];
    } elseif ($path === '/v1/actions/checkout/create-session') {
        $data = ['sessionId'=>'session','checkoutUrl'=>'https://checkout.waffo.ai/store/qa'];
    } elseif ($path === '/v1/actions/auth/issue-session-token') {
        $data = ['token'=>'fixture'];
    } else {
        throw new RuntimeException('Unexpected network request');
    }
    return ['headers'=>['x-waffo-environment'=>$mode],'response'=>['code'=>200],'body'=>wp_json_encode(compact('data'))];
},10,3);
$fields = (new WC_Gateway_Waffo_Pancake())->get_form_fields();
$check($fields['native']['default']==='no','New installations default to built-in subscriptions off');
H::saved();
H::run();
$check(H::verified() && !Checkout::ready() && !in_array('subscription.plan_changed',H::events(),true),
    'Upgraded stores with a verified gateway do not opt in until the merchant enables subscriptions');
$settings['native']='yes';
H::saved();
H::run();
$check(Checkout::ready() && in_array('subscription.plan_changed',H::events(),true),'Subscription events are verified');
wp_set_current_user(1);
$page = wp_insert_post(['post_title'=>'Members','post_content'=>'Protected sample body','post_status'=>'publish','post_type'=>'page']);
$product = new WC_Product_Simple();
$product->set_virtual(true);
$product->set_name('Members');
$product->set_status('publish');
$product->set_regular_price('10');
$product->save();
$_POST = ['waffo_offer_nonce'=>wp_create_nonce('waffo_offer_'.$product->get_id()),'waffo_recurring'=>'yes','waffo_interval'=>'weekly',
    'waffo_days'=>'3','waffo_trial'=>'0','waffo_codes'=>'yes','waffo_group'=>'members','waffo_pages'=>[$page]];
Product_Editor::save($product);
$product->save();
$_POST = [];
$offer = Offer::read($product);
$check(Offer::eligible($product,$offer) && Access::pages($product->get_id())===[$page],'Edit a virtual subscription with member pages');
$otherPage = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Other']);
$stale = get_option('waffo_native_pages');
update_option('waffo_native_pages', $stale + [$otherPage=>[12901]], false);
wp_cache_set('waffo_native_pages',$stale,'options');
Access::protect($product->get_id(),[]);
wp_cache_delete('waffo_native_pages','options');
$check(Access::pages(12901)===[$otherPage],'Saving one product preserves other page rules despite stale options');
Access::protect($product->get_id(),[$page]);
wp_set_current_user(0);
$check(!Access::allowed($page) && is_wp_error(Checkout_Product::resolve(1,$product,1)),'Anonymous checkout and page access blocked');
$response = rest_do_request(new WP_REST_Request('GET','/wp/v2/pages/'.$page));
$check($response->get_status()===403 && !str_contains(wp_json_encode($response->get_data()),'Protected sample body'),'REST does not disclose page content');
$user = wc_create_new_customer('qa-'.wp_generate_password(9,false).'@example.com','',wp_generate_password());
wp_set_current_user($user);
$check(is_wp_error(Checkout_Product::resolve(1,$product,2)) && is_wp_error(Checkout_Product::resolve(2,$product,1)), 'Mixed and multi-unit subscriptions blocked');
$check(!Guards::coupon(true,$product),'Local coupon stacking disabled');
if (!WC()->cart) {
    wc_load_cart();
}
WC()->cart->empty_cart();
$check((bool) WC()->cart->add_to_cart($product->get_id()) && str_contains(Storefront::cart_terms()['trialLabel'], 'Due today $0.00')
    && str_contains(Storefront::cart_terms()['terms'], 'per week until cancelled')
    && str_contains(Storefront::total('REGULAR'), 'After 3 days') && str_contains(Storefront::total('REGULAR'), 'REGULAR')
    && WC()->cart->get_total('edit') == 10, 'Trial totals disclose the first charge and preserve the gateway amount');
$make = static function () use ($product,$user) {
    $order = wc_create_order(['customer_id'=>$user]);
    $order->set_billing_email(wp_get_current_user()->user_email);
    $order->set_payment_method(S::GATEWAY_ID);
    $order->add_product($product);
    $order->calculate_totals(false);
    $order->save();
    return $order;
};
$accessEvents = [];
foreach (['granted','revoked'] as $transition) {
    add_action('waffo_pancake_access_' . $transition, static function ($userId, $productId, $orderId, $end) use (&$accessEvents, $transition) {
        $accessEvents[] = [$transition, $userId, $productId, $orderId, $end];
    }, 10, 4);
}
$order = $make();
$id = $order->get_id();
$gateway = new WC_Gateway_Waffo_Pancake();
$check($gateway->process_payment($id)['result']==='failure','No fallback after lost product creation response');
$check($gateway->process_payment($id)['result']==='success' && count($keys)===2 && $keys[0]===$keys[1],'Retry reuses durable creation operation');
$warm = get_post_meta($product->get_id());
foreach (array_keys($warm) as $field) {
    if (str_starts_with($field,'_waffo_product_')) {
        unset($warm[$field]);
    }
}
wp_cache_set($product->get_id(),$warm,'post_meta');
$check(Catalog::resolve($offer)==='PROD_mock' && count($keys)===2,'Offer reused even with a stale product cache');
$payload = $posts['/v1/actions/checkout/create-session'][0];
$check($payload['withTrial'] && $payload['allowPromotionCodes'] && $payload['priceSnapshot']['amount']==='10.00','Trial and coupon use regular subscription price');
$check($gateway->process_payment($make()->get_id())['result']==='failure','Parallel signup blocked');
$check(str_contains(Checkout_Product::cart_message(), 'My Account') && Storefront::cart_terms()['trialLabel'] === '',
    'A pending signup blocks the cart with instructions before another order is created');
$extra = new WC_Product_Simple();
$extra->set_name('Additional purchase');
$extra->set_regular_price('1');
$extra->set_virtual(true);
$extra->save();
WC()->cart->add_to_cart($extra->get_id());
$cartErrors = new WP_Error();
Guards::cart_errors($cartErrors);
$check(str_contains(Checkout_Product::cart_message(), 'separately')
    && !str_contains(Checkout_Product::cart_message(), 'another payment method')
    && $cartErrors->has_errors() && count(Guards::gateways([S::GATEWAY_ID=>$gateway,'cod'=>new stdClass()])) === 1,
    'Mixed cart provides the same actionable explanation to both checkouts');
WC()->cart->empty_cart();
$check(Storefront::total('REGULAR') === 'REGULAR', 'An empty cart retains Woo totals');
$request = new WP_REST_Request('POST','/wc/store/v1/checkout');
$request['payment_method'] = 'cod';
$blocked = false;
try {
    Guards::blocks($order,$request);
} catch (\Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e) {
    $blocked = true;
}
$check($blocked, 'Block checkout disallows alternate payment gateway');
$apiOrder = ['id'=>'ORD_demo','storeId'=>'STO_n','orderMerchantExternalId'=>(string)$id,'metadata'=>$payload['metadata'],
    'subscriptionProduct'=>['id'=>'PROD_mock'],'testMode'=>$mode==='test','status'=>'trialing','currency'=>'USD','isInTrial'=>true,
    'currentPeriodNumber'=>1,'currentPeriodEnd'=>gmdate('Y-m-d\TH:i:s.000\Z',time()+3600),'billingPeriod'=>'weekly',
    'priceSnapshot'=>['regularPhase'=>['listTotal'=>'10.00']],'payments'=>[]];
$charge = static fn($n,$total)=>['id'=>"PAY_$n",'orderId'=>'ORD_demo','testMode'=>$mode==='test','periodNumber'=>$n,
    'status'=>'succeeded','isFullyRefunded'=>$total==0,'pspAmountDetails'=>['currency'=>'USD','amount'=>$total],
    'snapshotAmountDetails'=>['currency'=>'USD','listTotal'=>$total,'total'=>$total,'discountAmount'=>'0.00']];
$event = ['eventType'=>'subscription.payment_succeeded','data'=>['orderMerchantExternalId'=>(string)$id,
    'orderMetadata'=>$payload['metadata'],'orderId'=>'ORD_demo','paymentId'=>'PAY_1']];
$sync = new Waffo_Order_Sync(static fn($value)=>wc_get_order((int)$value));
$bad = $event;
$bad['data']['orderMetadata']['wooCheckout'] = 'wrong';
$sync->apply_webhook_event($bad);
$check(!Access::allowed($page),'Unrelated checkout cannot grant access');
$apiOrder['payments'] = [$charge(1,'0.00'), ['id'=>'PAY_other'] + $charge(1,'0.00')];
$expectRejected = static function (int $id) {
    try {
        Subscriptions::refresh($id);
    } catch (RuntimeException $e) {
        return true;
    }
    return false;
};
$check($expectRejected($id) && Subscriptions::cancellable(Records::state(wc_get_order($id)))
    && !Access::allowed($page) && !wc_get_order($id)->get_date_paid(),
    'Conflicting initial charges keep cancellation available without a payment or access');
$apiOrder['payments'] = [];
$sync->apply_webhook_event($event);
$check(!Access::allowed($page) && !wc_get_order($id)->get_date_paid(),'Trial status alone does not settle a payment');
$apiOrder['payments'][] = $charge(1,'0.00');
add_filter('woocommerce_valid_order_statuses_for_payment_complete','__return_empty_array');
$refused = false;
try {
    Subscriptions::refresh($id);
} catch (RuntimeException $e) {
    $refused = true;
}
remove_filter('woocommerce_valid_order_statuses_for_payment_complete','__return_empty_array');
$check($refused && !wc_get_order($id)->get_date_paid() && !Access::allowed($page)
    && Subscriptions::cancellable(Records::state(wc_get_order($id))),'A failed Woo payment transition keeps cancellation available without granting access');
$sync->apply_webhook_event($event);
$check(Access::allowed($page) && wc_get_order($id)->get_total()==0,'Verified free trial grants access despite zero card check');
if ($mode === 'prod') {
    $check(Guards::settings(['store_id'=>'STO_other']+$settings,$settings)===$settings,'An open subscription blocks production store replacement');
    $check(has_action('delete_user',[Guards::class,'customer']) < has_action('delete_user','wc_delete_user_data'),
        'Open subscriptions are checked before Woo removes customer details');
}
$initialEnd = Records::state(wc_get_order($id))['end'];
$check($accessEvents === [['granted',$user,$product->get_id(),$id,$initialEnd]]
    && as_has_scheduled_action(Subscription_Checks::CHECK, [$id, $initialEnd, 0], 'waffo-pancake'),
    'First verified charge grants once and schedules a deadline check');
global $wpdb;
Records::invalidate($user);
$queries = $wpdb->num_queries;
for ($i=0; $i<5; $i++) {
    $canRead = Access::allowed($page);
}
$check($canRead && $wpdb->num_queries - $queries < 5, 'Repeat page checks reuse candidate IDs in the current request');
$beforeMove = Offer::scope();
$alias = static fn()=>'https://www.example.test';
$callback = static fn($url,$route)=>'https://www.example.test/wp-json/'.ltrim($route,'/');
add_filter('pre_option_home',$alias,50);
add_filter('rest_url',$callback,50,2);
$check(Site_Binding::moved() && !Checkout::ready() && !Access::allowed($page)
    && !Records::eligibility($offer,$user)['available'] && !Records::eligibility($offer,$user)['trial'],
    'A clone cannot enroll an existing buyer or issue a second trial');
wp_set_current_user(1);
$refusedMove = false;
try {
    Site_Binding::restore();
} catch (RuntimeException $e) {
    $refusedMove = true;
}
$check($refusedMove, 'Moved store must first verify the new callback');
H::saved();
H::run();
Site_Binding::restore();
wp_set_current_user($user);
$check(Checkout::ready() && Access::allowed($page) && count(Records::customer($user))===1
    && $beforeMove===Offer::scope() && !Records::eligibility($offer,$user)['available'],
    'Verified move preserves access, order scope and signup history');
remove_filter('pre_option_home',$alias,50);
remove_filter('rest_url',$callback,50);
wp_set_current_user(1);
H::saved();
H::run();
Site_Binding::restore();
wp_set_current_user($user);
$other = wc_create_new_customer('other-'.wp_generate_password(9,false).'@example.com','',wp_generate_password());
wp_set_current_user($other);
$query = new WP_Query(['post_type'=>'page','page_id'=>$page]);
ob_start();
Account::details(wc_get_order($id));
$check(!ob_get_clean() && !Access::allowed($page) && !str_contains($query->post->post_content,'Protected sample body')
    && get_the_excerpt($page)==='', 'Unrelated customer cannot read another subscription or the page');
wp_set_current_user($user);
$product->set_regular_price('13');
$product->save();
$apiOrder['payments'][] = $charge(2,'10.00');
$apiOrder['currentPeriodNumber'] = 2;
$apiOrder['isInTrial'] = false;
$apiOrder['status'] = 'active';
$apiOrder['currentPeriodEnd'] = gmdate('Y-m-d\TH:i:s.000\Z',time()+604800);
Subscriptions::batch();
$state = Records::state(wc_get_order($id));
$check(count($state['orders'])===2 && wc_get_order($state['orders'][2])->get_total()==10,'Reconciliation recovers the original price after a catalog change');
$apiOrder['isInTrial'] = true;
$apiOrder['status'] = 'trialing';
Subscriptions::refresh($id);
ob_start();
Account::details(wc_get_order($id));
$summary = ob_get_clean();
$check(str_contains($summary,'Active') && !str_contains($summary,'Trial active'), 'A paid renewal ends the trial label even if the remote trial flag lags');
$apiOrder['isInTrial'] = false;
$apiOrder['status'] = 'active';
Subscriptions::refresh($id);
$good = $apiOrder;
foreach (['currentPeriodEnd'=>null,'payments'=>[],'currentPeriodNumber'=>1,'testMode'=>$mode!=='test','storeId'=>'STO_other'] as $field=>$badValue) {
    $apiOrder[$field]=$badValue;
    $check($expectRejected($id) && Records::state(wc_get_order($id))===$state && Access::allowed($page), 'Incomplete or stale '.$field.' cannot overwrite verified access');
    $apiOrder=$good;
}
$sync->apply_webhook_event($event);
$check(Records::state(wc_get_order($id))===$state && count(wc_get_orders(['parent'=>$id,'type'=>'shop_order']))===1,'Late event cannot duplicate renewal');
$check(Payments::access($state,$state['end']-1) && !Payments::access($state,$state['end']),'Cutoff is exact');
$child = $state['orders'][2];
$renewal = wc_get_order($child);
$check(Subscriptions::can_refund($renewal,'PAY_2') && !Subscriptions::can_refund($renewal,'PAY_1'),
    'A renewal can only refund the verified payment for its period');
$settings['store_id']='STO_other';
foreach ([$id,$child] as $orderId) {
    $error = $gateway->process_refund($orderId,'1.00');
    $check(is_wp_error($error) && $error->get_error_code()==='waffo_unverified_refund',
        'A different store cannot submit a refund for order '.$orderId);
}
$settings['store_id']='STO_n';
if ($mode==='prod') {
    foreach ([$id,$child] as $orderId) {
        $blocked = false;
        try {
            wc_get_order($orderId)->delete($orderId===$id);
        } catch (WC_Data_Exception $e) {
            $blocked = true;
        }
        $check($blocked && wc_get_order($orderId)->get_item_count()===1,'Blocked deletion leaves order items intact for '.$orderId);
        $props = apply_filters('woocommerce_privacy_remove_order_personal_data_props',
            ['customer_id'=>'numeric_id','transaction_id'=>'text','billing_email'=>'email'],wc_get_order($orderId));
        $check($props===['billing_email'=>'email'],'Anonymization preserves the open subscription binding for '.$orderId);
    }
}
$renewal->set_total('11');
$renewal->save();
Subscriptions::cancel($id, false);
$check(count($posts['/v1/actions/subscription-order/cancel-order'])===1 && Records::state(wc_get_order($id))['status']==='canceling',
    'A historical amount discrepancy cannot prevent verified cancellation');
$renewal->set_total('10');
$renewal->save();
Subscriptions::refresh($id);
$check(Access::allowed($page),'Pending cancellation preserves the paid term');
ob_start();
Account::dashboard();
$panel = ob_get_clean();
$check(str_contains($panel,'Auto-renewal off') && str_contains($panel,'Members'),'Buyer sees subscription and pages');
$settings['store_id']='STO_other';
$check(!Access::allowed($page),'No cross-store grant');
$settings['store_id']='STO_n';
$settings['environment']=$mode==='prod'?'test':'prod';
$check(!Access::allowed($page),'No cross-environment grant');
$settings['environment']=$mode;
$apiOrder['status']='canceled';
$apiOrder['cancelEffectiveMode']='period_end';
$canceled = ['eventType'=>'subscription.canceled'] + $event;
$sync->apply_webhook_event($canceled);
$sync->apply_webhook_event($canceled);
$ending = wc_get_order($id);
$end = Records::state($ending)['end'];
$response = rest_do_request(new WP_REST_Request('GET','/wp/v2/pages/'.$page));
ob_start();
Account::details($ending);
$summary = ob_get_clean();
$check(str_contains(end($posts['/v1/graphql'])['query'],'cancelEffectiveMode')
    && Records::ongoing($ending) && !Records::eligibility($offer,$user)['available']
    && as_has_scheduled_action(Subscription_Checks::CHECK, [$id, $end, 0], 'waffo-pancake')
    && Access::allowed($page) && $response->get_status()===200
    && str_contains($summary,'Auto-renewal off') && !str_contains($summary,'Cancel auto-renewal')
    && array_column($accessEvents,0)===['granted'],
    'Early cancellation confirmations preserve the paid pages, deadline and account status without duplicate grants');
$apiOrder['payments'][0]['isFullyRefunded']=true;
Subscriptions::refresh($id);
$check(Access::allowed($page),'An earlier refund cannot revoke the paid renewal');
$apiOrder['payments'][1]['isFullyRefunded']=true;
Subscriptions::refresh($id);
$check(!Access::allowed($page),'Refunded latest period ends access');
Subscriptions::refresh($id);
$check(array_column($accessEvents,0)===['granted','revoked'], 'Renewal and repeated refund deliveries do not duplicate membership transitions');
$check(!Records::ongoing(wc_get_order($id)),'Terminated plan removed from scheduled reconciliation');
$apiOrder['payments'][1]['isFullyRefunded']=false;
$check($expectRejected($id) && !Access::allowed($page) && !Records::ongoing(wc_get_order($id)),
    'A stale cancellation snapshot cannot undo a confirmed full refund');
$apiOrder['payments'][1]['isFullyRefunded']=true;
$renewal->delete(true);
$check($expectRejected($id) && !wc_get_orders(['parent'=>$id,'type'=>'shop_order']),'Replaying a deleted historical renewal never creates a replacement');
$apiOrder['status']='active';
$check($expectRejected($id) && !Access::allowed($page),'A delayed active snapshot cannot reopen a terminated subscription');
$product->set_regular_price('10');
$product->save();
WC()->cart->add_to_cart($product->get_id());
$check(!Checkout_Product::cart_message() && Storefront::cart_terms()['trialLabel'] === '' && Storefront::total('NORMAL') === 'NORMAL',
    'A returning buyer sees the regular rate without another trial');
WC()->cart->empty_cart();
$repeat = $make();
$check($gateway->process_payment($repeat->get_id())['result']==='success'
    && !$posts['/v1/actions/checkout/create-session'][1]['withTrial'],'Returning subscribers cannot claim the trial twice');
$apiOrder = null;
$repeat = wc_get_order($repeat->get_id());
$repeat->update_status('cancelled');
Subscriptions::refresh($repeat->get_id());
$check(Records::ongoing(wc_get_order($repeat->get_id())),'A local cancellation cannot unlock a still-valid hosted checkout');
$repeat->update_meta_data('_waffo_native_deadline', time()-1);
$repeat->save_meta_data();
Subscriptions::refresh($repeat->get_id());
$repeat = wc_get_order($repeat->get_id());
$check($repeat->has_status('cancelled') && !Records::ongoing($repeat),'An abandoned checkout without a remote order stops blocking a new subscription');
$manualId = $make()->get_id();
$check($gateway->process_payment($manualId)['result']==='success','Checkout for a merchant cancellation');
$apiOrder = [
    'id'=>'ORD_manual','orderMerchantExternalId'=>(string)$manualId,
    'metadata'=>end($posts['/v1/actions/checkout/create-session'])['metadata'],
    'currentPeriodNumber'=>1,'payments'=>[['id'=>'PAY_manual','orderId'=>'ORD_manual']+$charge(1,'10.00')],
] + $good;
Subscriptions::refresh($manualId);
$check(Access::allowed($page),'The paid plan is accessible before immediate cancellation');
$apiOrder['status']='canceling';
$apiOrder['cancelEffectiveMode']='now';
Subscriptions::refresh($manualId);
$check(!Access::allowed($page),'Immediate cancellation ends access before the final provider confirmation');
$apiOrder['status']='canceled';
Subscriptions::refresh($manualId);
$apiOrder['cancelEffectiveMode']='period_end';
$check($expectRejected($manualId) && !Records::ongoing(wc_get_order($manualId)) && !Access::allowed($page)
    && array_column(array_slice($accessEvents,2),0)===['granted','revoked'],
    'An older scheduled cancellation cannot reverse an immediate cancellation');

$source = $make();
$check($gateway->process_payment($source->get_id())['result']==='success','Returning buyer can restart after checkout expiry');
$apiOrder = $good;
$apiOrder['metadata'] = end($posts['/v1/actions/checkout/create-session'])['metadata'];
$apiOrder['orderMerchantExternalId'] = (string)$source->get_id();
$apiOrder['id'] = 'ORD_return';
$apiOrder['currentPeriodNumber'] = 1;
$apiOrder['currentPeriodEnd'] = gmdate('Y-m-d\TH:i:s.000\Z',time()+3600);
$discounted = ['id'=>'PAY_return','orderId'=>'ORD_return'] + $charge(1,'8.00');
$discounted['snapshotAmountDetails']['listTotal'] = '10.00';
$discounted['snapshotAmountDetails']['discountAmount'] = '2.00';
$paidSnapshot = $apiOrder;
$apiOrder['status'] = 'pending';
$apiOrder['currentPeriodNumber'] = null;
$apiOrder['currentPeriodEnd'] = null;
$apiOrder['payments'] = [];
Subscriptions::refresh($source->get_id());
ob_start();
Account::details(wc_get_order($source->get_id()));
$pending = ob_get_clean();
$check(str_contains($pending, 'Check payment status') && !str_contains($pending,'Continue checkout')
    && str_contains($pending,'op=cancel_pending') && str_contains($pending,'Cancel unpaid order'), 'A consumed checkout link offers payment status and cancellation instead of an expired link');
$apiOrder = $paidSnapshot;
$apiOrder['payments'] = [$discounted];
Subscriptions::cancel($source->get_id(), true);
$check(Records::state(wc_get_order($source->get_id()))['status'] === 'active',
    'A payment received before cancellation is reconciled without stopping renewal');
Subscriptions::cancel($source->get_id(), true);
$check(count($posts['/v1/actions/subscription-order/cancel-order'])===1 && $apiOrder['status']==='active',
    'A stale unpaid-order action cannot cancel an already paid subscription');
$source = wc_get_order($source->get_id());
$check($source->get_total()==8 && Access::allowed($page),'A verified Pancake coupon records the discounted price and grants access');
$target = new WC_Product_Simple();
$target->set_name('Members Plus');
$target->set_virtual(true);
$target->set_regular_price('20');
$target->set_status('publish');
$target->update_meta_data(Offer::KEY,$product->get_meta(Offer::KEY));
$target->save();
$switch = Checkout::change($source,$target->get_id());
$change = end($posts['/v1/actions/checkout/create-session']);
$check($switch['result']==='success' && $change['originOrderId']==='ORD_return' && !$change['withTrial']
    && $change['changeTiming']==='next_period' && $change['productId']==='PROD_next'
    && $change['priceSnapshot']['amount']==20,'A switch close to renewal uses the original buyer, next period and no second trial');
$check(Access::allowed($page) && !wc_get_order((int)$change['orderMerchantExternalId'])->get_date_paid(),
    'Starting a switch leaves the old plan accessible and the new order unpaid');
if ($mode==='prod') {
    $apiOrder['currentPeriodNumber'] = 2;
    $apiOrder['payments'][] = ['id'=>'PAY_return2','orderId'=>'ORD_return'] + $charge(2,'10.00');
    Subscriptions::refresh($source->get_id());
    $orderIds = Records::state(wc_get_order($source->get_id()))['orders'];
    foreach ($orderIds as $orderId) {
        WC_Privacy_Erasers::remove_order_personal_data(wc_get_order($orderId));
        $redacted = wc_get_order($orderId);
        $check($redacted->get_customer_id()===$user && $redacted->get_transaction_id()
            && $redacted->get_billing_email()!==wp_get_current_user()->user_email,'An open order retains billing references through Woo erasure');
    }
}
$apiOrder['status']='canceled';
$apiOrder['cancelEffectiveMode']='period_end';
$sourceId = $source->get_id();
Subscriptions::refresh($sourceId);
$check(Access::allowed($page) && Records::ongoing(wc_get_order($sourceId)), 'Paid access survives early cancellation until the deadline');
$due = Records::state(wc_get_order($sourceId))['end'];
$apiOrder['currentPeriodEnd']=gmdate('Y-m-d\TH:i:s.000\Z',time()-1);
Subscription_Checks::check($sourceId, $due, 0);
Subscription_Checks::check($sourceId, $due, 0);
$check(!Access::allowed($page) && !Records::ongoing(wc_get_order($sourceId))
    && array_column(array_filter($accessEvents,static fn($event)=>$event[3]===$sourceId),0)===['granted','revoked'],
    'The deadline closes the membership and revokes exactly once');
if ($mode==='prod') {
    foreach ($orderIds as $orderId) {
        $redacted = wc_get_order($orderId);
        $check(!$redacted->get_customer_id() && !$redacted->get_transaction_id() && !$redacted->get_meta('_waffo_native_user')
            && empty($redacted->get_meta(Records::PLAN)['identity']),'Settlement completes deferred erasure for order '.$orderId);
    }
}
$apiOrder=null;
$createOpen = static function () {
    $order=wc_create_order();
    $order->update_meta_data(Records::SCOPE,Offer::scope());
    $order->update_meta_data(Records::OPEN,'yes');
    $order->save_meta_data();
    return $order->get_id();
};
delete_option('waffo_native_cursor');
$oldest = $createOpen();
for ($i=0; $i<10; $i++) {
    $boundary = $createOpen();
}
Subscriptions::batch();
for ($i=0; $i<10; $i++) {
    $createOpen();
}
$check(as_has_scheduled_action('waffo_pancake_continue_sweep', [(int)get_option('waffo_native_cursor')], 'waffo-pancake'),
    'Full batch queues the next page before the next cron sweep');
$pageIds = Records::find([Records::SCOPE=>Offer::scope(),Records::OPEN=>'yes'],10,(int)get_option('waffo_native_cursor'));
$check(in_array($oldest,$pageIds) && !in_array($boundary,$pageIds),'Incoming orders cannot starve older subscriptions during reconciliation');
$taxOrder=$make();
add_filter('pre_option_woocommerce_calc_taxes',static fn()=>'yes');
$taxRate=WC_Tax::_insert_tax_rate(['tax_rate_country'=>'US','tax_rate'=>'20','tax_rate_name'=>'Test rate','tax_rate_priority'=>1]);
$lines=$taxOrder->get_items();
$line=reset($lines);
$line->set_subtotal(10);
$line->set_total(10);
$line->set_taxes(['subtotal'=>[$taxRate=>2],'total'=>[$taxRate=>2]]);
$line->save();
Payments::apply_amount($taxOrder,'6.00');
$check($taxOrder->get_total()==6 && $taxOrder->get_total_tax()==1,'Discount preserves the inclusive tax split');
Payments::apply_amount($taxOrder,'0.00');
$check($taxOrder->get_total()==0 && $taxOrder->get_total_tax()==0,'Free trial has zero order tax');
WC_Tax::_delete_tax_rate($taxRate);
