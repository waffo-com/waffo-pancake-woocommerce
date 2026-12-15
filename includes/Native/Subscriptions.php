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
        $order = wc_get_order($id);
        if ($order && $order->get_meta(Records::CHARGE)) {
            $order = wc_get_order($order->get_parent_id());
        }
        if (Records::owns($order)) {
            $order->update_meta_data(Records::OPEN, 'yes');
            $order->save_meta_data();
        }
    }

    public static function batch(): void
    {
        $offset = (int) get_option('waffo_native_cursor', 0);
        $ids = Records::find([Records::SCOPE=>Offer::scope(),Records::OPEN=>'yes'], 10, $offset);
        foreach ($ids as $id) {
            try {
                self::refresh((int)$id);
            } catch (\Throwable $e) {
                Settings::log('warning', 'Pancake subscription needs reconciliation: #' . $id);
            }
        }
        update_option('waffo_native_cursor', count($ids) === 10 ? $offset + 10 : 0, false);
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

    public static function cancel(int $id): void
    {
        Order_Lock::run($id, static function () use ($id) {
            $order = wc_get_order($id);
            if (!Records::owns($order)) {
                throw new \RuntimeException('Unknown subscription.');
            }
            self::update($order);
            $state = Records::state($order);
            if (!self::cancellable($order)) {
                throw new \RuntimeException('Subscription is no longer cancellable.');
            }
            (new Native_Client())->cancel($state['id']);
            self::update($order);
            if (!in_array(Records::state($order)['status'], ['canceling','canceled','closed'], true)) {
                throw new \RuntimeException('Cancellation not yet confirmed.');
            }
        });
    }

    public static function cancellable(\WC_Order $order): bool
    {
        $state = Records::state($order);
        $status = $state['status'] ?? '';
        return !empty($state['id']) && empty($state['successor'])
            && in_array($status, ['active','trialing','past_due','pending'], true);
    }

    private static function update(\WC_Order $order, array $event = []): void
    {
        $ref = Checkout_Attempt::reference($order);
        $plan = $order->get_meta(Records::PLAN);
        $state = Records::state($order);
        if (!$ref
            || ($event && (($event['orderMetadata']['wooCheckout'] ?? '') !== $ref || empty($event['orderId'])))) {
            return;
        }
        $row = (new Native_Client())->lookup((string)$order->get_id(), $ref, $state['id'] ?? '');
        if (!$row) {
            if ($event) {
                throw new \RuntimeException('Subscription not available yet.');
            }
            $deadline = (int)$order->get_meta('_waffo_native_deadline');
            if (!$state && $deadline && time() >= $deadline && !$order->get_date_paid()) {
                $order->delete_meta_data('_waffo_resume');
                $order->update_status('cancelled', 'Expired Pancake checkout. No matching subscription.');
            }
            if ($order->has_status('cancelled')) {
                $order->delete_meta_data(Records::OPEN);
                $order->save_meta_data();
            }
            return;
        }
        if ($event && $event['orderId'] !== $row['id']) {
            return;
        }
        if ($row['subscriptionProduct']['id'] !== $plan['sku'] || $row['currency'] !== $plan['currency']
            || $row['billingPeriod'] !== $plan['period'] || ($row['changeOriginOrderId'] ?? '') !== $plan['origin']
            || ($row['priceSnapshot']['regularPhase']['listTotal'] ?? null) != $plan['price']
            || ($row['isInTrial'] && !$plan['grant_trial'])) {
            throw new \RuntimeException('Pancake subscription terms mismatch.');
        }
        $period = (int)$row['currentPeriodNumber'];
        $terminal = in_array($row['status'], self::TERMINAL, true);
        if ($period < ($state['period'] ?? 0)
            || (!$terminal && in_array($state['status'] ?? '', self::TERMINAL, true))) {
            throw new \RuntimeException('Stale subscription snapshot.');
        }
        $charges = Payments::verified($plan, $row);
        $current = $charges[$period] ?? null;
        $end = $row['end'];
        if (!$terminal && !empty($state['paid']) && $period === $state['paid']
            && (!$current || !$end || ($state['refunded'] && !$current['refunded']))) {
            throw new \RuntimeException('Incomplete subscription period. Retry reconciliation.');
        }
        $orders = $state['orders'] ?? [];
        $pending = false;
        foreach ($charges as $n=>$payment) {
            if ($n > 1 && empty($orders[1])) {
                throw new \RuntimeException('Missing initial payment.');
            }
            $orders[$n] = Payments::record($order, $n, $payment);
            if (empty($event['refundTicketMerchantExternalId'])) {
                $pending = Payments::reconcile_refunds($orders[$n], $payment) || $pending;
            } else {
                $pending = true;
            }
        }
        $next = [
            'id'=>$row['id'], 'status'=>$row['status'], 'trial'=>$row['isInTrial'],
            'period'=>$period, 'paid'=>$current ? $period : 0, 'end'=>$end,
            'refunded'=>$current['refunded'] ?? false, 'orders'=>$orders,
            'successor'=>$row['supersededByOrderId'] ?? '',
            'started'=>!empty($orders),
        ];
        if ($terminal && !$orders && Checkout_Attempt::unpaid($order)) {
            $order->update_status('cancelled', 'Pancake closed this unpaid subscription.');
        }
        if (!$pending && $terminal) {
            $order->delete_meta_data(Records::OPEN);
        }
        if ($row['status'] !== 'pending' || ($plan['origin'] && !empty($row['payments']))) {
            $order->delete_meta_data('_waffo_resume');
        }
        if ($state !== $next) {
            $order->update_meta_data(Records::STATE, $next);
            $order->add_order_note(sprintf('Pancake %s · %s · #%d', $row['id'], $row['status'], $period));
        }
        $order->save_meta_data();
        if ($plan['previous'] && ($state['status'] ?? '') !== $next['status']) {
            self::refresh($plan['previous']);
        }
    }
}
