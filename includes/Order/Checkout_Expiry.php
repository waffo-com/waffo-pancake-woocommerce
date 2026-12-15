<?php
namespace WaffoPancake\Order;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WaffoPancake\Native\Records;
use WaffoPancake\Native\Subscriptions;
use WaffoPancake\Subscription\Subscription_Checkout;
use WaffoPancake\Subscription\Subscription_Sync;
use WaffoPancake\Waffo_Settings;

final class Checkout_Expiry
{
    /** A session may expire before Pancake creates an order or returns an external ID. */
    public static function apply(array $data): void
    {
        $session = $data['sessionId'] ?? null;
        if (!is_string($session) || $session === '' || ($data['status'] ?? '') !== 'expired') {
            return;
        }
        $filter = [['key' => Checkout_Attempt::SESSION, 'value' => $session]];
        $ids = OrderUtil::custom_orders_table_usage_is_enabled()
            ? wc_get_orders(['type' => 'shop_order', 'meta_query' => $filter, 'limit' => 2, 'return' => 'ids'])
            : get_posts([
                'post_type' => 'shop_order', 'post_status' => array_keys(wc_get_order_statuses()),
                'meta_query' => $filter, 'numberposts' => 2, 'fields' => 'ids',
            ]);
        if (count($ids) === 1) {
            $order = wc_get_order($ids[0]);
            if ($order && $order->get_meta(Records::PLAN)) {
                // A scheduled plan change can outlive the checkout session.
                Subscriptions::refresh((int)$ids[0]);
                return;
            }
            Order_Lock::run($ids[0], static fn () => self::expire($ids[0], $session));
        }
    }

    private static function expire(int $id, string $session): void
    {
        $order = wc_get_order($id);
        if (!$order || $order->get_payment_method() !== Waffo_Settings::GATEWAY_ID
            || $order->get_meta(Checkout_Attempt::SESSION) !== $session
            || !Checkout_Attempt::belongs_to_store($order) || !Checkout_Attempt::unpaid($order)) {
            return;
        }
        $subscription_id = $order->get_meta(Subscription_Checkout::SUBSCRIPTION);
        if ($subscription_id) {
            if (!Subscription_Checkout::installed()) {
                throw new \RuntimeException('Subscriptions is required for checkout expiry.');
            }
            $sub = wcs_get_subscription($subscription_id);
            if (!$sub || $sub->get_parent_id() !== $id || $sub->get_payment_method() !== Waffo_Settings::GATEWAY_ID
                || $sub->get_meta(Subscription_Sync::REMOTE_ID) || !$sub->has_status(['pending', 'cancelled'])) {
                return;
            }
            if ($sub->has_status('pending')) {
                $sub->update_status('cancelled', 'Pancake checkout expired.');
            }
        }
        if (!$order->update_status('cancelled', 'Pancake checkout expired. Start a new order to try again.')) {
            throw new \RuntimeException('Could not close expired checkout.');
        }
    }
}
