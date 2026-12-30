<?php
namespace WaffoPancake\Order;

use WaffoPancake\Waffo_Settings;

/** Preserve exactly the access affected by an asynchronous WooCommerce refund. */
final class Refund_Entitlements
{
    public const STATE = '_waffo_refund_state';
    private const DOWNLOADS = '_waffo_refund_downloads';

    public static function register(): void
    {
        add_action('woocommerce_order_refunded', [self::class, 'submitted'], 10, 2);
        add_filter('woocommerce_can_subscription_be_updated_to_cancelled', [self::class, 'allow_cancel'], 10, 2);
    }

    public static function capture(\WC_Order $order, \WC_Order_Refund $refund): void
    {
        foreach ($order->get_refunds() as $previous) {
            if (in_array($previous->get_meta(self::STATE), ['creating', 'pending'], true)) {
                throw new \RuntimeException('Wait for the previous Pancake refund to finish before submitting another.');
            }
        }
        $refund->update_meta_data(self::STATE, 'creating');
        $downloads = [];
        $store = \WC_Data_Store::load('customer-download');
        foreach ($refund->get_items() as $item) {
            $filter = ['order_id' => $order->get_id(), 'product_id' => $item->get_product_id()];
            foreach ($store->get_downloads($filter) as $grant) {
                $downloads[$grant->get_id()] = [
                    'product_id' => $grant->get_product_id(),
                    'download_id' => $grant->get_download_id(),
                    'user_id' => $grant->get_user_id(),
                    'recipient' => hash('sha256', strtolower($grant->get_user_email())),
                    'downloads_remaining' => $grant->get_downloads_remaining(),
                    'download_count' => $grant->get_download_count(),
                    'access_granted' => $grant->get_access_granted()?->getTimestamp(),
                    'access_expires' => $grant->get_access_expires()?->getTimestamp(),
                ];
            }
        }
        if ($downloads) {
            $refund->update_meta_data(self::DOWNLOADS, $downloads);
        }
    }

    public static function submitted(int $order_id, int $refund_id): void
    {
        $refund = wc_get_order($refund_id);
        if ($refund && $refund->get_parent_id() === $order_id && $refund->get_meta(self::STATE) === 'creating') {
            self::suspend_downloads($order_id, $refund);
            $refund->update_meta_data(self::STATE, 'pending');
            $refund->save_meta_data();
            do_action('waffo_pancake_refund_pending', $order_id);
        }
    }

    /** Some Woo versions leave downloads in place. Only suspend grants captured for these lines. */
    private static function suspend_downloads(int $order_id, \WC_Order_Refund $refund): void
    {
        $captured = $refund->get_meta(self::DOWNLOADS);
        if (!$captured) {
            return;
        }
        $store = \WC_Data_Store::load('customer-download');
        foreach ($store->get_downloads(['order_id'=>$order_id]) as $grant) {
            $prior = $captured[$grant->get_id()] ?? null;
            if ($prior && $prior['product_id'] === $grant->get_product_id()
                && $prior['download_id'] === $grant->get_download_id()) {
                $store->delete_by_id($grant->get_id());
            }
        }
    }

    /** Let WCS keep its original cutoff task until the provider confirms a full refund. */
    public static function allow_cancel(bool $allowed, \WC_Subscription $subscription): bool
    {
        if (!$allowed || !doing_action('woocommerce_order_fully_refunded')
            || !$subscription->has_status('pending-cancel')
            || $subscription->get_payment_method() !== Waffo_Settings::GATEWAY_ID) {
            return $allowed;
        }
        $order = wc_get_order($subscription->get_last_order());
        if ($order) {
            foreach ($order->get_refunds() as $refund) {
                if ($refund->get_meta(self::STATE) === 'creating') {
                    return false;
                }
            }
        }
        return $allowed;
    }

    public static function confirmed(object $refund): bool
    {
        $state = $refund->get_meta(self::STATE);
        if ($state === 'creating') {
            throw new \RuntimeException('WooCommerce is still recording this refund. Retry delivery.');
        }
        return $state === 'confirmed';
    }

    public static function pending(object $refund): bool
    {
        return in_array($refund->get_meta(self::STATE), ['pending','creating'], true);
    }

    /** WooCommerce subtracts submitted refunds before Pancake has confirmed them. */
    public static function fully_refunded(\WC_Order $order): bool
    {
        return $order->get_remaining_refund_amount() <= 0
            && !array_filter($order->get_refunds(), [self::class, 'pending']);
    }

    public static function confirm(object $order, object $refund): void
    {
        if ($refund->get_meta(self::STATE) !== 'pending') {
            return;
        }
        if ($order->has_status('refunded') && is_callable(['WC_Subscriptions_Order', 'maybe_cancel_subscription_on_full_refund'])) {
            \WC_Subscriptions_Order::maybe_cancel_subscription_on_full_refund($order);
        }
        $refund->delete_meta_data(self::DOWNLOADS);
        $refund->update_meta_data(self::STATE, 'confirmed');
        $refund->save_meta_data();
    }

    public static function restore(object $order, object $refund): void
    {
        $downloads = $refund->get_meta(self::DOWNLOADS);
        if (!$downloads || $order->has_status(['cancelled', 'failed'])) {
            return;
        }
        $store = \WC_Data_Store::load('customer-download');
        foreach ($downloads as $grant) {
            $product = wc_get_product($grant['product_id']);
            if (!$product || !$product->is_downloadable() || !$product->has_file($grant['download_id'])
                || $order->get_customer_id() !== (int) $grant['user_id']
                || $grant['recipient'] !== hash('sha256', strtolower($order->get_billing_email()))) {
                $order->add_order_note('Download or customer changed during refund. Review access manually.');
                continue;
            }
            $filter = ['order_id' => $order->get_id(), 'product_id' => $grant['product_id'], 'download_id' => $grant['download_id']];
            if ($store->get_downloads($filter)) {
                continue;
            }
            unset($grant['recipient']);
            $download = new \WC_Customer_Download();
            $result = $download->set_props($grant + [
                'order_id' => $order->get_id(), 'order_key' => $order->get_order_key(),
                'user_email' => $order->get_billing_email(),
            ]);
            if (is_wp_error($result) || !$download->save()) {
                throw new \RuntimeException('Could not restore a download permission.');
            }
        }
    }
}
