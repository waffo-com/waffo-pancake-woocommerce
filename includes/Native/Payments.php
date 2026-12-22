<?php
namespace WaffoPancake\Native;

use WaffoPancake\Money\Waffo_Money as Money;
use WaffoPancake\Order\Waffo_Order_Sync;
use WaffoPancake\Order\Refund_Entitlements;
use WaffoPancake\Waffo_Settings as Settings;

/** Fold a verified Pancake order into distinct Woo payments, never issue a charge here. */
final class Payments
{
    public static function access(array $state, int $now): bool
    {
        if (($state['paid'] ?? 0) <= 0 || $state['paid'] !== ($state['period'] ?? null)
            || !empty($state['refunded']) || $now >= ($state['end'] ?? 0)) {
            return false;
        }
        // The provider can confirm cancellation before the paid period ends.
        $mode = $state['cancelEffectiveMode'] ?? null;
        return match ($state['status'] ?? '') {
            'active', 'trialing', 'past_due' => true,
            'canceling' => $mode !== 'now',
            'canceled' => $mode === 'period_end' && empty($state['successor']),
            default => false,
        };
    }

    public static function verified(array $plan, array $row): array
    {
        $charges = [];
        $seen = [];
        foreach ($row['payments'] as $payment) {
            if ($payment['status'] !== 'succeeded') {
                continue;
            }
            $amount = $payment['pspAmountDetails']['amount'] ?? null;
            $n = $payment['periodNumber'] ?? null;
            $id = $payment['id'] ?? '';
            if ($row['status'] === 'pending' || (!$n && $amount !== null && $amount == 0 && $plan['origin'])) {
                continue;
            }
            if (!is_int($n) || $n < 1 || !$id || !is_bool($payment['isFullyRefunded'] ?? null) || $payment['orderId'] !== $row['id']
                || $payment['testMode'] !== $row['testMode'] || !self::matches($plan, $payment, $n, $amount)) {
                throw new \RuntimeException('Subscription charge needs verification.');
            }
            if (isset($seen[$id]) || isset($charges[$n])) {
                throw new \RuntimeException('Conflicting subscription charges.');
            }
            $seen[$id] = true;
            $charges[$n] = ['id'=>$id,'amount'=>$amount,'refunded'=>$amount > 0 && $payment['isFullyRefunded'] === true,
                'refunds'=>$payment['refunds'] ?? []];
        }
        ksort($charges);
        return $charges;
    }

    private static function matches(array $plan, array $p, int $period, mixed $amount): bool
    {
        $snapshot = $p['snapshotAmountDetails'] ?? [];
        $currency = $plan['currency'];
        $regular = $plan['price'];
        $expected = $plan['grant_trial'] && $period === 1 ? $plan['trial'] : $regular;
        $list = $snapshot['listTotal'] ?? null;
        $total = $snapshot['total'] ?? null;
        $discount = $snapshot['discountAmount'] ?? 0;
        foreach ([$list,$total,$discount,$amount] as $value) {
            if (!is_numeric($value) || $value < 0 || Money::exact((string)$value, $currency) === null) {
                return false;
            }
        }
        if (($p['pspAmountDetails']['currency'] ?? '') !== $currency || ($snapshot['currency'] ?? '') !== $currency
            || ($discount > 0 && !$plan['codes']) || $total > $list || $amount > $total) {
            return false;
        }
        $change = $period === 1 && $plan['origin'] !== '';
        // The change session already accounts for unused credit in listTotal.
        $validList = $change ? $list <= $regular && ($snapshot['phase'] ?? '') === 'regular' : $list == $expected;
        return $validList && $amount == $total
            && Money::from_order_total((string)($total + $discount), $currency) == $list;
    }

    public static function record(\WC_Order $parent, int $period, array $payment, ?int $recorded): int
    {
        $key = hash('sha256', $parent->get_id() . ':' . $period);
        $order = $period === 1 ? $parent : self::renewal($parent, $key, $recorded);
        if ($order->get_currency() !== $parent->get_meta(Records::PLAN)['currency']
            || ($recorded && $recorded !== $order->get_id())) {
            throw new \RuntimeException('Unexpected subscription order or currency.');
        }
        $prior = $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID);
        if (($prior && $prior !== $payment['id']) || ($order->get_transaction_id() && $order->get_transaction_id() !== $payment['id'])) {
            throw new \RuntimeException('Subscription payment conflict.');
        }
        if ($order->get_date_paid() || $order->has_status('refunded')) {
            if (!$prior || $order->get_total() != $payment['amount']) {
                throw new \RuntimeException('Cannot match settled subscription order.');
            }
            return $order->get_id();
        }
        if ($order->has_status(['cancelled','failed'])) {
            throw new \RuntimeException('Charge for a closed order.');
        }
        self::apply_amount($order, $payment['amount']);
        $order->update_meta_data(Waffo_Order_Sync::META_PAYMENT_ID, $payment['id']);
        $order->save();
        $order->payment_complete($payment['id']);
        // Woo can return true without a transition, or false after a hook failed post-save.
        $saved = wc_get_order($order->get_id());
        if (!$saved || !$saved->get_date_paid() || $saved->get_transaction_id() !== $payment['id']
            || $saved->get_meta(Waffo_Order_Sync::META_PAYMENT_ID) !== $payment['id']
            || $saved->get_total() != $payment['amount']) {
            throw new \RuntimeException('Could not record subscription charge.');
        }
        return $order->get_id();
    }

    /** Keep Woo's original tax split when a trial, discount or credit reduces the inclusive price. */
    public static function apply_amount(\WC_Order $order, string $amount): void
    {
        $items = $order->get_items();
        if (count($items) !== 1) {
            throw new \RuntimeException('Expected one subscription item.');
        }
        $line = reset($items);
        $subtotal = $line->get_taxes()['subtotal'] ?? [];
        $gross = (float)$line->get_subtotal() + array_sum($subtotal);
        $total = [];
        foreach ($subtotal as $rate=>$tax) {
            $total[$rate] = $gross > 0 ? wc_round_tax_total($tax * $amount / $gross) : 0;
        }
        $line->set_total(wc_format_decimal($amount - array_sum($total), wc_get_price_decimals()));
        $line->set_taxes(compact('subtotal','total'));
        $line->save();
        $order->update_taxes();
        $order->calculate_totals(false);
        if ($order->get_total() != $amount) {
            throw new \RuntimeException('Unexpected tax or fees in subscription payment.');
        }
    }

    public static function reconcile_refunds(int $id, array $charge): bool
    {
        $order = wc_get_order($id);
        if (!$order || $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID) !== $charge['id']) {
            throw new \RuntimeException('Cannot verify payment for refund.');
        }
        $pending = false;
        foreach ($order->get_refunds() as $refund) {
            if (!Refund_Entitlements::pending($refund)) {
                continue;
            }
            $ref = $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF);
            $matches = array_values(array_filter($charge['refunds'], static fn($entry) =>
                $ref && ($entry['refundTicketMerchantExternalId'] ?? '') === $ref));
            $status = $matches[0]['status'] ?? '';
            if (count($matches) !== 1 || !in_array($status, ['succeeded','failed'], true)) {
                $pending = true;
                continue;
            }
            Waffo_Order_Sync::settle_refund($order, $refund, $status === 'succeeded');
        }
        return $pending;
    }

    private static function renewal(\WC_Order $parent, string $key, ?int $recorded): \WC_Order
    {
        // Only search by period on first write and when recovering an interrupted save.
        $known = $recorded ? [$recorded] : Records::find([Records::CHARGE=>$key], 2);
        if ($known) {
            $order = wc_get_order($known[0]);
            if (count($known)!==1 || !$order || $order->has_status('trash') || $order->get_meta(Records::CHARGE) !== $key
                || $order->get_parent_id() !== $parent->get_id()
                || $order->get_customer_id() !== $parent->get_customer_id() || $order->get_currency() !== $parent->get_currency()
                || $order->get_payment_method() !== Settings::GATEWAY_ID) {
                throw new \RuntimeException('Renewal does not match original order.');
            }
            return $order;
        }
        $plan = $parent->get_meta(Records::PLAN);
        $items = $parent->get_items();
        $source = reset($items);
        $renewal = new \WC_Order();
        $renewal->set_parent_id($parent->get_id());
        $renewal->set_created_via('waffo_renewal');
        $renewal->set_customer_id($parent->get_customer_id());
        $renewal->set_address($parent->get_address('billing'), 'billing');
        $renewal->set_currency($parent->get_currency());
        $renewal->set_payment_method(Settings::GATEWAY_ID);
        $renewal->set_payment_method_title('Waffo Pancake');
        $renewal->update_meta_data(Records::CHARGE, $key);
        $item = new \WC_Order_Item_Product();
        $item->set_product_id($plan['product']);
        $item->set_name($source->get_name());
        $item->set_quantity(1);
        $item->set_subtotal($source->get_subtotal());
        $item->set_total($source->get_subtotal());
        $taxes = $source->get_taxes()['subtotal'] ?? [];
        $item->set_taxes(['subtotal'=>$taxes,'total'=>$taxes]);
        $renewal->add_item($item);
        $renewal->save();
        return $renewal;
    }
}
