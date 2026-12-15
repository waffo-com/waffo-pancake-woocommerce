<?php
namespace WaffoPancake\Native;

use WaffoPancake\Api\Native_Client;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Order\Order_Lock;
use WaffoPancake\Waffo_Settings as Settings;
use WaffoPancake\Webhook\Webhook_Setup;

final class Checkout
{
    public static function ready(): bool
    {
        return Settings::get('native') === 'yes' && Settings::get('enabled') === 'yes'
            && Settings::is_api_configured() && Webhook_Setup::verified() && Offer::environment_matches();
    }

    public static function start(\WC_Order $order, ?\WC_Order $origin = null): array
    {
        $items = $order->get_items();
        $item = reset($items);
        $product = $item ? $item->get_product() : null;
        $offer = Offer::read($product);
        $user = get_current_user_id();
        if (!self::ready() || !$user || $order->get_customer_id() !== $user
            || $order->get_payment_method() !== Settings::GATEWAY_ID || !Offer::eligible($product, $offer)
            || count($items) !== 1 || $item->get_quantity() !== 1 || $order->get_currency() !== $offer['currency']
            || $order->get_total() != $offer['price'] || $order->get_coupon_codes() || $order->get_fees()
            || $order->get_shipping_total() != 0 || $order->get_meta(Records::CHARGE)) {
            throw new \RuntimeException('Invalid subscription checkout.');
        }
        return Order_Lock::run('buyer_' . $user, static function () use ($order, $user, $offer, $origin) {
            $plan = $offer;
            $plan['origin'] = '';
            $plan['previous'] = 0;
            if ($origin) {
                $state = Records::state($origin);
                $source = $origin->get_meta(Records::PLAN);
                if (!Records::owns($origin) || $origin->get_customer_id() !== $user
                    || !Offer::switchable($source, $offer) || ($state['status'] ?? '') !== 'active'
                    || !Payments::access($state, time()) || !empty($state['successor'])) {
                    throw new \RuntimeException('Plan change is unavailable.');
                }
                $plan['origin'] = $state['id'];
                $plan['previous'] = $origin->get_id();
            }
            $plan['grant_trial'] = !$origin && $offer['days'] > 0;
            foreach (Records::customer($user) as $existing) {
                $old = $existing->get_meta(Records::PLAN);
                if (!Offer::related($old, $offer)) {
                    continue;
                }
                if ($existing->get_id() === $order->get_id() || $existing->get_id() === $plan['previous']) {
                    continue;
                }
                if (Records::ongoing($existing)) {
                    throw new \RuntimeException('Finish or manage the current subscription first.');
                }
                if (!empty(Records::state($existing)['started'])) {
                    $plan['grant_trial'] = false;
                }
            }
            $plan['sku'] = Catalog::resolve($offer);
            $plan['identity'] = $origin ? $source['identity'] : 'wc-' . hash('sha256', Offer::scope() . ':' . $user);
            $payload = [
                'productId'=>$plan['sku'], 'currency'=>$plan['currency'],
                'orderMerchantExternalId'=>(string)$order->get_id(), 'withTrial'=>$plan['grant_trial'],
                'allowPromotionCodes'=>$plan['codes'], 'expiresInSeconds'=>1800,
                'priceSnapshot'=>['amount'=>$plan['price'],'taxIncluded'=>true,'taxCategory'=>$plan['tax']],
            ];
            if ($origin) {
                $payload['originOrderId'] = $plan['origin'];
                if ($state['end'] - time() < DAY_IN_SECONDS) {
                    $payload['changeTiming'] = 'next_period';
                }
            } else {
                $payload['buyerEmail'] = $order->get_billing_email();
            }
            $return = $order->get_checkout_order_received_url();
            if (wp_parse_url($return, PHP_URL_SCHEME) === 'https') {
                $payload['successUrl'] = $return;
            }
            $attempt = Checkout_Attempt::reserve($order, $payload);
            $order->update_meta_data(Records::PLAN, $plan);
            $order->update_meta_data(Records::SCOPE, Offer::scope());
            $order->update_meta_data(Records::OPEN, 'yes');
            $order->update_meta_data('_waffo_native_user', $user);
            $order->update_meta_data('_waffo_native_mode', Settings::environment());
            $order->update_meta_data('_waffo_native_product', $plan['product']);
            if (!$order->get_meta('_waffo_native_deadline')) {
                $order->update_meta_data('_waffo_native_deadline', time() + $payload['expiresInSeconds'] + 120);
            }
            $order->save_meta_data();
            $payload['metadata'] = ['wooCheckout'=>$attempt];
            $client = new Native_Client();
            $session = $client->checkout($payload, $attempt);
            $order->update_meta_data(Checkout_Attempt::SESSION, $session['sessionId']);
            $order->update_meta_data('_waffo_resume', $session['checkoutUrl']);
            $order->set_status('on-hold', 'Awaiting Pancake subscription confirmation.');
            $order->save();
            return ['result'=>'success','redirect'=>$client->redirect($session['checkoutUrl'], $plan['identity'])];
        });
    }
}
