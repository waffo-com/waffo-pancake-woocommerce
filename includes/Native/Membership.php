<?php
namespace WaffoPancake\Native;

use WaffoPancake\Waffo_Settings as Settings;

/** Publish a transition per subscription, not per delivery or renewal payment. */
final class Membership
{
    private const GRANTED = '_waffo_access_granted';

    /** Local paid-through time still applies if the provider is temporarily unavailable. */
    public static function expire(int $id): void
    {
        \WaffoPancake\Order\Order_Lock::run($id, static function () use ($id) {
            $order = wc_get_order($id);
            if (Records::owns($order) && $order->get_meta(self::GRANTED) === 'yes'
                && !Payments::access(Records::state($order), time())) {
                self::save($order, Records::state($order));
            }
        });
    }

    public static function save(\WC_Order $order, array $next): void
    {
        $before = Records::state($order);
        $now = time();
        $access = Payments::access($next, $now);
        $flag = $order->get_meta(self::GRANTED);
        $prior = $flag === '' ? Payments::access($before, $now) : $flag === 'yes';
        if ($next !== $before) {
            $order->update_meta_data(Records::STATE, $next);
            $order->add_order_note(sprintf('Pancake %s · %s · #%d', $next['id'], $next['status'], $next['period'] ?? 0));
        }
        $order->update_meta_data(self::GRANTED, $access ? 'yes' : 'no');
        $order->save_meta_data();
        if (Records::ongoing($order) && ($next['end'] ?? 0) > $now) {
            Subscription_Checks::at($order->get_id(), $next['end']);
        }
        if ($next !== $before || $access !== $prior) {
            Records::invalidate($order->get_customer_id());
        }
        if ($prior === $access) {
            return;
        }
        try {
            $args = [$order->get_customer_id(), $order->get_meta(Records::PLAN)['product'], $order->get_id(), $next['end'] ?? 0];
            if ($access) {
                do_action('waffo_pancake_access_granted', ...$args);
            } else {
                do_action('waffo_pancake_access_revoked', ...$args);
            }
        } catch (\Throwable $e) {
            Settings::log('warning', 'Membership listener failed for order #' . $order->get_id());
        }
    }
}
