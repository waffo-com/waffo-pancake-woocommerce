<?php
namespace WaffoPancake\Order;

use WaffoPancake\Money\Waffo_Money;

final class Payment_Confirmation
{
    private const REVIEW = '_waffo_payment_review';

    public static function mismatch(object $order, array $data): ?string
    {
        $payment = $data['paymentId'] ?? null;
        if (!is_string($payment) || trim($payment) === '' || ($data['paymentStatus'] ?? '') !== 'succeeded') {
            return 'missing or ambiguous successful transaction';
        }
        if (!Checkout_Attempt::matches($order, $data['orderMetadata']['wooCheckout'] ?? null)) {
            return 'checkout reference mismatch';
        }
        foreach ([$order->get_transaction_id(), $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID)] as $existing) {
            if ($existing && $existing !== $payment) {
                return 'conflicting transaction';
            }
        }
        $currency = $order->get_currency();
        $amount = $data['chargedAmount'] ?? null;
        if (($data['currency'] ?? '') !== $currency || !is_numeric($amount) || $amount <= 0) {
            return 'missing charge or wrong currency';
        }
        $total = Waffo_Money::exact((string) $order->get_total(), $currency);
        if ($total === null || Waffo_Money::exact((string) $amount, $currency) !== $total
            || !Checkout_Attempt::matches_amount($order, $currency, $total)) {
            return 'charge or original checkout total mismatch';
        }
        return null;
    }

    public static function review(object $order, mixed $payment, string $reason): void
    {
        $id = is_string($payment) && $payment !== '' ? $payment : 'unknown';
        $key = hash('sha256', $id . $reason);
        if ($order->get_meta(self::REVIEW) !== $key) {
            $order->add_order_note(sprintf('Review Pancake payment %s manually (%s). No automatic fulfillment.', $id, $reason));
            $order->update_meta_data(self::REVIEW, $key);
            $order->save_meta_data();
        }
    }
}
