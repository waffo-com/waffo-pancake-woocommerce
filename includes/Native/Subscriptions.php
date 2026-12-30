<?php
namespace WaffoPancake\Native;

use WaffoPancake\Api\Native_Client;
use WaffoPancake\Cron\Waffo_Reconcile_Scheduler;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Order\Order_Lock;
use WaffoPancake\Waffo_Settings as Settings;

final class Subscriptions
{
    private const TERMINAL = ['canceled','closed','expired'];

    public static function register(): void
    {
        add_action(Waffo_Reconcile_Scheduler::HOOK, [self::class, 'batch']);
        add_action('waffo_pancake_refund_pending', [self::class, 'watch_refund']);
    }

    public static function watch_refund(int $id): void
    {
        $order = Records::parent(wc_get_order($id));
        if (Records::owns($order)) {
            $order->update_meta_data(Records::OPEN, 'yes');
            $order->save_meta_data();
        }
    }

    public static function batch(): void
    {
        if (Site_Binding::moved() || !Settings::environment_matches()) {
            return;
        }
        $before = (int) get_option('waffo_native_cursor', 0);
        $ids = Records::find([Records::SCOPE=>Offer::scope(),Records::OPEN=>'yes'], 10, $before);
        foreach ($ids as $id) {
            try {
                self::refresh((int)$id);
            } catch (\Throwable $e) {
                Subscription_Checks::at((int)$id, time() + MINUTE_IN_SECONDS);
                Settings::log('warning', 'Pancake subscription needs reconciliation: #' . $id);
            }
        }
        $cursor = count($ids) === 10 ? (int)end($ids) : 0;
        update_option('waffo_native_cursor', $cursor, false);
        Subscription_Checks::continue_sweep($cursor);
    }

    public static function refresh(int $id, array $event = []): void
    {
        Order_Lock::run($id, static function () use ($id, $event) {
            $order = wc_get_order($id);
            if (!Records::owns($order)) {
                return;
            }
            self::update($order, $event);
        });
    }

    public static function cancel(int $id, bool $pendingOnly): void
    {
        Order_Lock::run($id, static function () use ($id, $pendingOnly) {
            $order = wc_get_order($id);
            if (!Records::bound($order)) {
                throw new \RuntimeException('Unknown subscription.');
            }
            $state = Records::state($order);
            if ($pendingOnly && ($state['status'] ?? '') !== 'pending') {
                return;
            }
            if (!self::cancellable($state)) {
                throw new \RuntimeException('Subscription is no longer cancellable.');
            }
            // Stop billing against the verified remote binding even if local accounting needs repair.
            $remote = self::snapshot($order);
            if (!$remote || $remote['id'] !== $state['id']) {
                throw new \RuntimeException('Cannot verify the subscription.');
            }
            $status = $remote['status'];
            if ($state['status'] === 'pending' && $status !== 'pending') {
                // A stale "Cancel unpaid order" action must never cancel a newly paid plan.
                self::update($order);
                return;
            }
            if (self::cancellable($remote)) {
                $status = (new Native_Client())->cancel($state['id']);
            } elseif ($status !== 'canceling' && !in_array($status, self::TERMINAL, true)) {
                throw new \RuntimeException('Subscription is no longer cancellable.');
            }
            try {
                if (!Records::owns($order)) {
                    throw new \RuntimeException('Review the assigned buyer.');
                }
                self::update($order, [], $status);
            } catch (\Throwable $e) {
                // Read replicas can lag behind a successful cancellation.
                $state = Records::state($order);
                if (!in_array($state['status'] ?? '', self::TERMINAL, true)) {
                    $state['status'] = $status;
                    $order->delete_meta_data('_waffo_resume');
                    Membership::save($order, $state);
                }
                $order->add_order_note('Pancake confirmed cancellation. Check the buyer and payment history before reconciling this order.');
            }
        });
    }

    public static function cancellable(array $state): bool
    {
        $status = $state['status'] ?? '';
        return !empty($state['id']) && empty($state['successor']) && empty($state['supersededByOrderId'])
            && in_array($status, ['active','trialing','past_due','pending'], true);
    }

    private static function snapshot(\WC_Order $order): ?array
    {
        $plan = $order->get_meta(Records::PLAN);
        $row = (new Native_Client())->lookup(
            (string)$order->get_id(), Checkout_Attempt::reference($order), Records::state($order)['id'] ?? ''
        );
        if ($row && ($row['subscriptionProduct']['id'] !== $plan['sku'] || $row['currency'] !== $plan['currency']
            || $row['billingPeriod'] !== $plan['period'] || ($row['changeOriginOrderId'] ?? '') !== $plan['origin']
            || ($row['priceSnapshot']['regularPhase']['listTotal'] ?? null) != $plan['price']
            || ($row['isInTrial'] && !$plan['grant_trial']))) {
            throw new \RuntimeException('Pancake subscription terms mismatch.');
        }
        return $row;
    }

    public static function can_refund(\WC_Order $order, string $paymentId): bool
    {
        $parent = Records::parent($order);
        if (!Records::owns($parent) || $order->get_payment_method() !== Settings::GATEWAY_ID
            || $order->get_customer_id() !== $parent->get_customer_id()
            || $order->get_transaction_id() !== $paymentId) {
            return false;
        }
        $plan = $parent->get_meta(Records::PLAN);
        $state = Records::state($parent);
        $period = array_search($order->get_id(), $state['orders'] ?? [], true);
        if (!$period || empty($state['id']) || $plan['currency'] !== $order->get_currency()) {
            return false;
        }
        $row = self::snapshot($parent);
        $charge = $row ? Payments::verified($plan, $row)[$period] ?? null : null;
        return $charge && $charge['id'] === $paymentId && !$charge['refunded'] && $charge['amount'] == $order->get_total();
    }

    private static function update(\WC_Order $order, array $event = [], ?string $confirmed = null): void
    {
        $ref = Checkout_Attempt::reference($order);
        $plan = $order->get_meta(Records::PLAN);
        $state = Records::state($order);
        if (!$ref
            || ($event && (($event['orderMetadata']['wooCheckout'] ?? '') !== $ref || empty($event['orderId'])))) {
            return;
        }
        $row = self::snapshot($order);
        if (!$row) {
            if ($event) {
                throw new \RuntimeException('Subscription not available yet.');
            }
            $deadline = (int)$order->get_meta('_waffo_native_deadline');
            if (!$state && $deadline && time() >= $deadline && !$order->get_date_paid()) {
                $order->delete_meta_data('_waffo_resume');
                $order->update_status('cancelled', 'Expired Pancake checkout. No matching subscription.');
            }
            if ($order->has_status('cancelled') && $deadline && time() >= $deadline) {
                $order->delete_meta_data(Records::OPEN);
                Guards::finish_erasure($order, []);
                $order->save_meta_data();
            }
            return;
        }
        if ($event && $event['orderId'] !== $row['id']) {
            return;
        }
        $period = (int)$row['currentPeriodNumber'];
        $terminal = in_array($row['status'], self::TERMINAL, true);
        $mode = $row['cancelEffectiveMode'] ?? null;
        $reversesImmediateCancel = ($state['cancelEffectiveMode'] ?? null) === 'now' && $mode === 'period_end';
        if (($confirmed && !$terminal && $row['status'] !== $confirmed)
            || $period < ($state['period'] ?? 0)
            || $reversesImmediateCancel
            || (!$terminal && in_array($state['status'] ?? '', self::TERMINAL, true))) {
            throw new \RuntimeException('Stale subscription snapshot.');
        }
        $end = $row['end'];
        $orders = $state['orders'] ?? [];
        $pending = false;
        $charges = [];
        try {
            $charges = Payments::verified($plan, $row);
            $current = $charges[$period] ?? null;
            $losesRefund = !empty($state['refunded']) && empty($current['refunded']);
            if (!empty($state['paid']) && $period === $state['paid']
                && ($losesRefund || (!$terminal && (!$current || !$end)))) {
                throw new \RuntimeException('Incomplete subscription period. Retry reconciliation.');
            }
            foreach ($charges as $n=>$payment) {
                if ($n > 1 && empty($orders[1])) {
                    throw new \RuntimeException('Missing initial payment.');
                }
                $orders[$n] = Payments::record($order, $n, $payment, $orders[$n] ?? null);
                if (empty($event['refundTicketMerchantExternalId'])) {
                    $pending = Payments::reconcile_refunds($orders[$n], $payment) || $pending;
                } else {
                    $pending = true;
                }
            }
        } catch (\Throwable $error) {
            // Keep cancellation available on accounting conflicts. Never extend access here.
            $state['id'] = $row['id'];
            $state['status'] = $row['status'];
            if ($mode !== 'period_end') {
                $state['cancelEffectiveMode'] = $mode;
            }
            $state['successor'] = $row['supersededByOrderId'] ?? '';
            $state['orders'] = $orders;
            $state['started'] = !empty($charges) || !empty($state['started']);
            if (!empty($charges[$state['paid'] ?? 0]['refunded'])) {
                $state['refunded'] = true;
            }
            $order->delete_meta_data('_waffo_resume');
            Membership::save($order, $state);
            throw $error;
        }
        $next = [
            'id'=>$row['id'], 'status'=>$row['status'], 'trial'=>$row['isInTrial'],
            'cancelEffectiveMode'=>$mode,
            'period'=>$period, 'paid'=>$current ? $period : 0, 'end'=>$end,
            'refunded'=>$current['refunded'] ?? false, 'orders'=>$orders,
            'successor'=>$row['supersededByOrderId'] ?? '',
            'started'=>!empty($orders),
        ];
        if ($terminal && !$orders && Checkout_Attempt::unpaid($order)) {
            $order->update_status('cancelled', 'Pancake closed this unpaid subscription.');
        }
        if ($row['status'] !== 'pending' || ($plan['origin'] && !empty($row['payments']))) {
            $order->delete_meta_data('_waffo_resume');
        }
        $access = Payments::access($next, time());
        $settled = $terminal && !$pending && !$access;
        if ($settled) {
            $order->delete_meta_data(Records::OPEN);
        } elseif ($access && !Records::ongoing($order)) {
            // A status check can repair an early closure from a previous version.
            $order->update_meta_data(Records::OPEN, 'yes');
        }
        Membership::save($order, $next);
        if ($settled) {
            Guards::finish_erasure($order, $orders);
            $order->save_meta_data();
        }
        if ($plan['previous'] && ($state['status'] ?? '') !== $next['status']) {
            self::refresh($plan['previous']);
        }
    }
}
