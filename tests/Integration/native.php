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
$settings = ['enabled'=>'yes','environment'=>$mode,'merchant_id'=>'MER_n','private_key'=>$pem,'native'=>'yes','store_id'=>'STO_n'];
add_filter('pre_option_' . S::OPTION_NAME, static function () use (&$settings) {return $settings;});
add_filter('pre_option_home', static fn()=>'https://example.test');
add_filter('pre_option_woocommerce_currency',static fn()=>'USD');
add_filter('rest_url',static fn($url,$route)=>'https://example.test/wp-json/'.ltrim($route,'/'),11,2);
$apiOrder = null;
$posts = [];
$sku = null;
$keys = [];
$lost = true;
add_filter('pre_http_request',static function ($pre,$args,$url) use (&$posts,&$apiOrder,&$sku,&$keys,&$lost,$mode) {
    if (!str_starts_with($url, S::API_BASE_URL)) {
        return new WP_Error('offline');
    }
    $path = wp_parse_url($url, PHP_URL_PATH);
    $body = json_decode($args['body'],true);
    $posts[$path][] = $body;
    if ($path === '/v1/actions/subscription-product/create-product') {
        $keys[] = $args['headers']['X-Idempotency-Key'];
        $sku = ['id'=>'PROD_mock','status'=>'active','prices'=>[['currency'=>'USD','priceInfo'=>$body['prices']['USD']]]] + $body;
        if ($lost) {
            $lost = false;
            return new WP_Error('lost','Response lost');
        }
        $data = ['product'=>$sku];
    } elseif ($path === '/v1/graphql') {
        $data = ['store'=>['id'=>'STO_n','storeWebhooks'=>[[
            'id'=>'h','url'=>H::url(),'testMode'=>$mode==='test','channel'=>'http','events'=>H::events(),
        ]]],'subscriptionProduct'=>$sku,'subscriptionOrders'=>$apiOrder ? [$apiOrder] : []];
    } elseif ($path === '/v1/actions/checkout/create-session') {
        $data = ['sessionId'=>'session','checkoutUrl'=>'https://pancake.waffo.ai/store/qa'];
    } elseif ($path === '/v1/actions/auth/issue-session-token') {
        $data = ['token'=>'fixture'];
    } else {
        throw new RuntimeException('Unexpected network request');
    }
    return ['headers'=>['x-waffo-environment'=>$mode],'response'=>['code'=>200],'body'=>wp_json_encode(compact('data'))];
},10,3);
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
wp_set_current_user(0);
$check(!Access::allowed($page) && is_wp_error(Checkout_Product::resolve(1,$product,1)),'Anonymous checkout and page access blocked');
$response = rest_do_request(new WP_REST_Request('GET','/wp/v2/pages/'.$page));
$check($response->get_status()===403 && !str_contains(wp_json_encode($response->get_data()),'Protected sample body'),'REST does not disclose page content');
$user = wc_create_new_customer('qa-'.wp_generate_password(9,false).'@example.com','',wp_generate_password());
wp_set_current_user($user);
$check(is_wp_error(Checkout_Product::resolve(1,$product,2)) && is_wp_error(Checkout_Product::resolve(2,$product,1)), 'Mixed and multi-unit subscriptions blocked');
$check(!Guards::coupon(true,$product),'Local coupon stacking disabled');
$make = static function () use ($product,$user) {
    $order = wc_create_order(['customer_id'=>$user]);
    $order->set_billing_email(wp_get_current_user()->user_email);
    $order->set_payment_method(S::GATEWAY_ID);
    $order->add_product($product);
    $order->calculate_totals(false);
    $order->save();
    return $order;
};
$order = $make();
$id = $order->get_id();
$gateway = new WC_Gateway_Waffo_Pancake();
$check($gateway->process_payment($id)['result']==='failure','No fallback after lost product creation response');
$check($gateway->process_payment($id)['result']==='success' && count($keys)===2 && $keys[0]===$keys[1],'Retry reuses durable creation operation');
$check(Catalog::resolve($offer)==='PROD_mock' && count($keys)===2,'Offer reused on subsequent checkout');
$payload = $posts['/v1/actions/checkout/create-session'][0];
$check($payload['withTrial'] && $payload['allowPromotionCodes'] && $payload['priceSnapshot']['amount']==='10.00','Trial and coupon use regular subscription price');
$check($gateway->process_payment($make()->get_id())['result']==='failure','Parallel signup blocked');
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
$sync->apply_webhook_event($event);
$check(!Access::allowed($page) && !wc_get_order($id)->get_date_paid(),'Trial status alone does not settle a payment');
$apiOrder['payments'][] = $charge(1,'0.00');
$sync->apply_webhook_event($event);
$check(Access::allowed($page) && wc_get_order($id)->get_total()==0,'Verified free trial grants access despite zero card check');
if ($mode === 'prod') {
    $check(Guards::settings(['store_id'=>'STO_other']+$settings,$settings)===$settings,'An open subscription blocks production store replacement');
    $blocked = false;
    try {
        Guards::deletion($id);
    } catch (WC_Data_Exception $e) {
        $blocked = true;
    }
    $check($blocked,'An open production subscription blocks deletion of its order');
}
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
$expectRejected = static function () use ($id) {
    try {
        Subscriptions::refresh($id);
    } catch (RuntimeException $e) {
        return true;
    }
    return false;
};
$good = $apiOrder;
foreach (['currentPeriodEnd'=>null,'payments'=>[],'currentPeriodNumber'=>1,'testMode'=>$mode!=='test','storeId'=>'STO_other'] as $field=>$badValue) {
    $apiOrder[$field]=$badValue;
    $check($expectRejected() && Records::state(wc_get_order($id))===$state && Access::allowed($page), 'Incomplete or stale '.$field.' cannot overwrite verified access');
    $apiOrder=$good;
}
$sync->apply_webhook_event($event);
$check(Records::state(wc_get_order($id))===$state && count(wc_get_orders(['parent'=>$id,'type'=>'shop_order']))===1,'Late event cannot duplicate renewal');
$check(Payments::access($state,$state['end']-1) && !Payments::access($state,$state['end']),'Cutoff is exact');
$apiOrder['status']='canceling';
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
$apiOrder['payments'][0]['isFullyRefunded']=true;
Subscriptions::refresh($id);
$check(Access::allowed($page),'An earlier refund cannot revoke the paid renewal');
$apiOrder['payments'][1]['isFullyRefunded']=true;
Subscriptions::refresh($id);
$check(!Access::allowed($page),'Refunded latest period ends access');
$apiOrder['status']='canceled';
Subscriptions::refresh($id);
$check(!Records::ongoing(wc_get_order($id)),'Terminated plan removed from scheduled reconciliation');
$apiOrder['status']='active';
$check($expectRejected() && !Access::allowed($page),'A delayed active snapshot cannot reopen a terminated subscription');
$product->set_regular_price('10');
$product->save();
$repeat = $make();
$check($gateway->process_payment($repeat->get_id())['result']==='success'
    && !$posts['/v1/actions/checkout/create-session'][1]['withTrial'],'Returning subscribers cannot claim the trial twice');
$apiOrder = null;
$repeat = wc_get_order($repeat->get_id());
$repeat->update_meta_data('_waffo_native_deadline', time()-1);
$repeat->save_meta_data();
Subscriptions::refresh($repeat->get_id());
$repeat = wc_get_order($repeat->get_id());
$check($repeat->has_status('cancelled') && !Records::ongoing($repeat),'An abandoned checkout without a remote order stops blocking a new subscription');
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
