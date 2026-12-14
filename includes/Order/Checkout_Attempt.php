<?php
namespace WaffoPancake\Order;

use WaffoPancake\Waffo_Settings;

final class Checkout_Attempt
{
    public const SESSION = '_waffo_checkout_session_id';
    private const SNAPSHOT = '_waffo_checkout_attempt';

    /** Persist the same reference before sending a write, including on a lost response. */
    public static function reserve(\WC_Order $order, array $payload): string
    {
        $attempt = $order->get_meta(self::SNAPSHOT);
        $digest = hash('sha256', wp_json_encode($payload));
        if (!$attempt) {
            $attempt = [
                'id' => wp_generate_uuid4(),
                'created' => time(),
                'digest' => $digest,
                'store' => Waffo_Settings::store_id(),
                'mode' => Waffo_Settings::environment(),
                'amount' => $payload['priceSnapshot']['amount'],
                'currency' => $payload['currency'],
            ];
            $order->update_meta_data(self::SNAPSHOT, $attempt);
            $order->save_meta_data();
        } elseif ($attempt['digest'] !== $digest || !self::same_store($attempt)
            || time() >= $attempt['created'] + DAY_IN_SECONDS) {
            throw new \RuntimeException('Check the earlier Pancake checkout before starting another payment.');
        }
        return $attempt['id'];
    }

    public static function reference(object $order): ?string
    {
        return $order->get_meta(self::SNAPSHOT)['id'] ?? null;
    }

    public static function matches(object $order, ?string $reference): bool
    {
        $attempt = $order->get_meta(self::SNAPSHOT);
        // Pre-0.1.5 checkouts have a saved session but no attempt identifier.
        return !$attempt || $attempt['id'] === $reference;
    }

    public static function belongs_to_store(object $order): bool
    {
        $attempt = $order->get_meta(self::SNAPSHOT);
        return !$attempt || self::same_store($attempt);
    }

    public static function matches_amount(object $order, string $currency, string $amount): bool
    {
        $attempt = $order->get_meta(self::SNAPSHOT);
        return !$attempt || ($attempt['currency'] === $currency && $attempt['amount'] === $amount);
    }

    public static function unpaid(object $order): bool
    {
        return $order->has_status(['pending', 'on-hold']) && !$order->get_date_paid()
            && !$order->get_transaction_id() && !$order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID);
    }

    private static function same_store(array $attempt): bool
    {
        return $attempt['store'] === Waffo_Settings::store_id() && $attempt['mode'] === Waffo_Settings::environment();
    }
}
