<?php
namespace WaffoPancake\Subscription;

use WaffoPancake\Money\Waffo_Money;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Order\Order_Lock;
use WaffoPancake\Order\Order_Status_Mapper;
use WaffoPancake\Order\Payment_Confirmation;
use WaffoPancake\Order\Refund_Entitlements;
use WaffoPancake\Order\Waffo_Order_Sync;
use WaffoPancake\Waffo_Settings;

/** Receives only store-authorized events for a parent order created by this gateway. */
final class Subscription_Sync
{
    public const REMOTE_ID = '_waffo_subscription_order_id';
    public const STATUS = '_waffo_remote_subscription_status';
    private const UPDATED = '_waffo_subscription_updated';
    private const PERIOD_ORDER = '_waffo_period_order_';

    public static function apply(\WC_Order $parent, array $event): void
    {
        $id = $parent->get_id();
        Order_Lock::run($id, static fn () => self::sync(wc_get_order($id), $event));
    }

    private static function sync(\WC_Order $parent, array $event): void
    {
        $data = $event['data'];
        $reference = $parent->get_meta(Subscription_Checkout::REFERENCE);
        if (!$reference || ($data['orderMetadata']['wooCheckout'] ?? '') !== $reference
            || !Checkout_Attempt::matches($parent, $reference) || !Checkout_Attempt::belongs_to_store($parent)
            || $parent->get_payment_method() !== Waffo_Settings::GATEWAY_ID
            || !is_string($data['orderId'] ?? null) || $data['orderId'] === '') {
            return;
        }

        $type = $event['eventType'];
        $is_charge = $type === 'subscription.payment_succeeded';
        $status = Order_Status_Mapper::for_event($type);
        if (!$is_charge && !$status) {
            return;
        }
        $id = $parent->get_meta(Subscription_Checkout::SUBSCRIPTION);
        $subscription = wcs_get_subscription($id);
        if (!$subscription || $subscription->get_parent_id() !== $parent->get_id()
            || $subscription->get_payment_method() !== Waffo_Settings::GATEWAY_ID) {
            throw new \RuntimeException('Subscription is unavailable for its checkout order.');
        }
        $remote = $subscription->get_meta(self::REMOTE_ID);
        if ($remote && $remote !== $data['orderId']) {
            if ($is_charge) {
                Payment_Confirmation::review($parent, $data['paymentId'] ?? null, 'different subscription order');
            }
            return;
        }
        if ($subscription->has_status(['cancelled', 'expired'])) {
            if ($is_charge) {
                Payment_Confirmation::review($parent, $data['paymentId'] ?? null, 'subscription already ended');
            }
            if ($subscription->has_status('cancelled')) {
                Subscription_Cancellation::reconcile($subscription, $data['orderId']);
            }
            return;
        }
        $at = self::timestamp($event['timestamp'] ?? '');
        if (!$is_charge && (!$at || $at < (int) $subscription->get_meta(self::UPDATED))) {
            return;
        }

        // Resolve before changing state. A failed lookup must leave this delivery retryable.
        $end = null;
        if ($status === 'cancelled' && $subscription->has_status(['active', 'pending-cancel'])) {
            $end = self::paid_through($parent, $data['orderId']);
            if ($end !== null) {
                $status = 'pending-cancel';
            }
        } elseif ($is_charge || in_array($status, ['active', 'pending-cancel'], true)) {
            $end = Waffo_Settings::make_api_client()->subscription_period_end(
                $data['orderId'],
                Waffo_Settings::store_id(),
                (string) $parent->get_id(),
                Waffo_Settings::environment() === 'test',
                $data['periodNumber'] ?? null
            );
        }
        if (!$remote) {
            $subscription->update_meta_data(self::REMOTE_ID, $data['orderId']);
            $subscription->save_meta_data();
        }
        if ($is_charge) {
            self::record_payment($parent, $subscription, $data);
            // payment_complete can recalculate the next payment on a fresh WCS object.
            self::sync_schedule(wcs_get_subscription($id), $end);
            return;
        }

        $subscription->update_meta_data(self::UPDATED, $at);
        $subscription->update_meta_data(self::STATUS, $status);
        $subscription->save_meta_data();
        // Active access requires the signed charge too. Lifecycle messages never settle orders.
        if ($status === 'active' && !$parent->get_date_paid()) {
            return;
        }
        self::set_status($subscription, $status);
        if ($end !== null) {
            self::sync_schedule($subscription, $end);
        }
    }

    /** A final notice can precede the paid cutoff. Keep the original WCS expiry action. */
    private static function paid_through(\WC_Order $parent, string $remote_id): ?int
    {
        $remote = Waffo_Settings::make_api_client()->subscription_order(
            $remote_id, Waffo_Settings::store_id(), (string) $parent->get_id(), Waffo_Settings::environment() === 'test'
        );
        if (($remote['cancelEffectiveMode'] ?? '') !== 'period_end') {
            return null;
        }
        $period = (int) ($remote['currentPeriodNumber'] ?? 0);
        if ($period < 1) {
            throw new \RuntimeException('Unable to verify the paid subscription period.');
        }
        $order = $period === 1 ? $parent : wc_get_order((int) $parent->get_meta(self::PERIOD_ORDER . $period));
        if (!$order || !$order->get_date_paid() || $order->get_payment_method() !== Waffo_Settings::GATEWAY_ID
            || !$order->get_transaction_id() || $order->get_transaction_id() !== $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID)
            || Refund_Entitlements::fully_refunded($order)) {
            return null;
        }
        $end = \WaffoPancake\Api\Waffo_Api_Client::period_end($remote['currentPeriodEnd'] ?? null);
        return $end > time() ? $end : null;
    }

    private static function timestamp(string $timestamp): int
    {
        if ($timestamp === '') {
            return 0;
        }
        return (int) (new \DateTimeImmutable($timestamp))->format('Uv');
    }

    private static function sync_schedule(\WC_Subscription $subscription, int $end): void
    {
        // WCS moves next_payment to end on cancellation and reschedules its access cutoff.
        $field = match ($subscription->get_status()) {
            'active' => 'next_payment',
            'pending-cancel' => 'end',
            default => null,
        };
        if ($field && $end > time() && $subscription->get_time($field) !== $end) {
            $subscription->update_dates([$field => gmdate('Y-m-d H:i:s', $end)], 'gmt');
        }
    }

    private static function set_status(\WC_Subscription $subscription, string $status): void
    {
        if ($subscription->has_status($status)) {
            return;
        }
        // WCS gates suspend/reactivate on merchant controls. Only an incoming Pancake
        // notification can make these transitions; do not expose the controls to buyers.
        $hook = 'woocommerce_can_subscription_be_updated_to_' . $status;
        $allow = static function ($allowed, $target) use ($subscription, $status) {
            if ($target !== $subscription) {
                return $allowed;
            }
            return $allowed
                || ($status === 'on-hold' && $target->has_status('active'))
                || ($status === 'active' && $target->has_status(['on-hold', 'pending-cancel']));
        };
        add_filter($hook, $allow, 10, 2);
        try {
            $subscription->update_status($status, 'Waffo Pancake subscription updated.');
        } finally {
            remove_filter($hook, $allow);
        }
    }

    private static function record_payment(\WC_Order $parent, \WC_Subscription $subscription, array $data): void
    {
        $period = $data['periodNumber'] ?? null;
        $payment = $data['paymentId'] ?? null;
        if (!is_int($period) || $period < 1 || !is_string($payment) || $payment === ''
            || ($data['paymentStatus'] ?? '') !== 'succeeded') {
            throw new \RuntimeException('Incomplete subscription payment.');
        }
        $currency = $subscription->get_currency();
        $amount = $data['chargedAmount'] ?? $data['amount'] ?? '';
        $expected = Waffo_Money::exact((string)$subscription->get_total(), $currency);
        if (($data['currency'] ?? '') !== $currency || !is_numeric($amount) || $expected === null
            || Waffo_Money::exact((string)$amount, $currency) !== $expected) {
            throw new \RuntimeException('Subscription payment currency or total mismatch.');
        }
        $order = self::payment_order($parent, $subscription, $period);
        $previous = $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID);
        if ($previous && $previous !== $payment) {
            throw new \RuntimeException('Another payment is already recorded for this period.');
        }
        if ($order->get_date_paid() || $order->has_status('refunded')) {
            return;
        }
        if ($order->has_status('cancelled')) {
            $order->add_order_note('A payment arrived after cancellation. Review the charge in Pancake.');
            return;
        }

        $order->update_meta_data(Waffo_Order_Sync::META_PAYMENT_ID, $payment);
        // A recovery charge can arrive before the recovered event. WCS tries to
        // reactivate during payment_complete even though Pancake still reports a hold.
        $allow_recovery = static fn ($allowed, $target) => $allowed
            || ($target->get_id() === $subscription->get_id() && $target->has_status('on-hold'));
        add_filter('woocommerce_can_subscription_be_updated_to_active', $allow_recovery, 10, 2);
        try {
            if (!$order->payment_complete($payment)) {
                throw new \RuntimeException('WooCommerce could not record the subscription payment.');
            }
        } finally {
            remove_filter('woocommerce_can_subscription_be_updated_to_active', $allow_recovery);
        }
        // WCS updates access and advances the schedule on payment_complete. Preserve a newer hold or cancellation.
        $latest = wcs_get_subscription($subscription->get_id());
        $status = $latest->get_meta(self::STATUS);
        if (in_array($status, ['on-hold', 'pending-cancel'], true)) {
            self::set_status($latest, $status);
        }
    }

    private static function payment_order(\WC_Order $parent, \WC_Subscription $subscription, int $period): \WC_Order
    {
        if ($period === 1) {
            return $parent;
        }
        if (!$parent->get_date_paid()) {
            throw new \RuntimeException('Initial payment still pending.');
        }
        $key = self::PERIOD_ORDER . $period;
        $id = $parent->get_meta($key);
        if ($id) {
            return wc_get_order($id);
        }
        $renewal = wcs_create_renewal_order($subscription);
        if (is_wp_error($renewal)) {
            throw new \RuntimeException('Could not create a renewal order.');
        }
        $renewal->set_payment_method(Waffo_Settings::GATEWAY_ID);
        $renewal->save();
        $parent->update_meta_data($key, $renewal->get_id());
        $parent->save_meta_data();
        return $renewal;
    }

    public static function refund_order(\WC_Order $parent, array $data): ?\WC_Order
    {
        $period = $data['periodNumber'] ?? 0;
        $id = $parent->get_meta(self::PERIOD_ORDER . $period);
        $order = $period === 1 ? $parent : ($id ? wc_get_order($id) : null);
        if (!$order || $order->get_payment_method() !== Waffo_Settings::GATEWAY_ID
            || empty($data['paymentId']) || $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID) !== $data['paymentId']) {
            return null;
        }
        return $order;
    }
}
