<?php
namespace WaffoPancake\Subscription;

use WaffoPancake\Api\Waffo_Api_Exception;
use WaffoPancake\Waffo_Settings;

final class Subscription_Cancellation
{
    private const AWAITING_ID = '_waffo_cancel_when_identified';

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
        if (in_array($status, ['pending-cancel', 'cancelled'], true)) {
            return;
        }
        if (!$id) {
            $subscription->update_meta_data(self::AWAITING_ID, 'yes');
            $subscription->save_meta_data();
            $subscription->add_order_note('Local cancellation recorded. Any late Pancake activation will be checked for cancellation.');
            return;
        }
        self::request($subscription, $id);
    }

    public static function reconcile(\WC_Subscription $subscription, string $id): void
    {
        if (!$subscription->get_meta(self::AWAITING_ID)) {
            return;
        }
        $remote = Waffo_Settings::make_api_client()->subscription_order(
            $id, Waffo_Settings::store_id(), (string) $subscription->get_parent_id(),
            Waffo_Settings::environment() === 'test'
        );
        $status = $remote['status'] ?? '';
        if (!$status || $status === 'pending') {
            throw new \RuntimeException('Waiting for the Pancake subscription status. Retry delivery.');
        }
        $subscription->update_meta_data(Subscription_Sync::REMOTE_ID, $id);
        $subscription->save_meta_data();
        if (in_array($status, ['canceling', 'canceled', 'closed'], true)) {
            $subscription->update_meta_data(Subscription_Sync::STATUS, $status === 'canceling' ? 'pending-cancel' : 'cancelled');
        } else {
            self::request($subscription, $id);
        }
        $subscription->delete_meta_data(self::AWAITING_ID);
        $subscription->save_meta_data();
        $subscription->add_order_note('Pancake cancellation confirmed after delayed checkout notification.');
    }

    private static function request(\WC_Subscription $subscription, string $id): void
    {
        try {
            Waffo_Settings::make_api_client()->cancel_subscription($id);
            $subscription->update_meta_data(Subscription_Sync::STATUS, 'pending-cancel');
            $subscription->save_meta_data();
        } catch (Waffo_Api_Exception $e) {
            $subscription->add_order_note('Pancake cancellation was not confirmed. Check the Pancake dashboard immediately to prevent further charges.');
            Waffo_Settings::log('error', 'Cancellation not confirmed for subscription #' . $subscription->get_id() . ' (HTTP ' . $e->getStatusCode() . ')');
            throw new \RuntimeException('Could not confirm cancellation. Contact the store before the next renewal.');
        }
    }
}
