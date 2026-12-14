<?php
namespace WaffoPancake\Subscription;

use WaffoPancake\Api\Waffo_Api_Exception;
use WaffoPancake\Waffo_Settings;

final class Subscription_Cancellation
{
    public static function register(): void
    {
        // A post-transition exception would leave WCS cancelled while Pancake still bills.
        add_action('woocommerce_subscription_pre_update_status', [self::class, 'cancel'], 10, 3);
    }

    public static function cancel(string $from, string $to, \WC_Subscription $subscription): void
    {
        if (!in_array($to, ['pending-cancel', 'cancelled'], true) || $from === $to
            || $subscription->get_payment_method() !== Waffo_Settings::GATEWAY_ID
            || $subscription->is_manual() || !$subscription->can_be_updated_to($to)) {
            return;
        }
        $id = $subscription->get_meta(Subscription_Sync::REMOTE_ID);
        $status = $subscription->get_meta(Subscription_Sync::STATUS);
        if (!$id || in_array($status, ['pending-cancel', 'cancelled'], true)) {
            return;
        }
        try {
            Waffo_Settings::make_api_client()->cancel_subscription($id);
            $subscription->update_meta_data(Subscription_Sync::STATUS, 'pending-cancel');
            $subscription->save_meta_data();
        } catch (Waffo_Api_Exception $e) {
            $subscription->add_order_note('Pancake cancellation was not confirmed. Check the Pancake dashboard immediately to prevent further charges.');
            Waffo_Settings::log('error', 'Cancellation not confirmed for subscription #' . $subscription->get_id());
            throw new \RuntimeException('Could not confirm cancellation. Contact the store before the next renewal.', 0, $e);
        }
    }
}
