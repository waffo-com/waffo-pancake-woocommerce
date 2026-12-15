<?php
namespace WaffoPancake\Order;

use WaffoPancake\Api\Waffo_Api_Exception;
use WaffoPancake\Money\Waffo_Money;
use WaffoPancake\Waffo_Settings as Settings;

/** Woo persists the refund and its reference before calling process_refund. */
final class Refund_Requests
{
    private const CHECK = 'waffo_pancake_check_refund';
    private const GROUP = 'waffo-pancake';

    public static function register(): void
    {
        add_action('woocommerce_init', [self::class, 'resume']);
        add_action('waffo_pancake_refund_pending', [self::class, 'schedule']);
        add_action(self::CHECK, [self::class, 'check'], 10, 2);
        add_filter('woocommerce_order_actions', [self::class, 'actions'], 10, 2);
        add_action('woocommerce_order_action_waffo_check_refund', [self::class, 'manual']);
    }

    /** Resume refunds submitted before this scheduler was installed or deactivated. */
    public static function resume(): void
    {
        if (get_option('waffo_refund_checks_enabled') || !Settings::is_api_configured()) {
            return;
        }
        $meta = [['key'=>Refund_Entitlements::STATE, 'value'=>'pending']];
        $ids = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
            ? wc_get_orders(['type'=>'shop_order_refund', 'meta_query'=>$meta, 'return'=>'ids', 'limit'=>-1])
            : get_posts(['post_type'=>'shop_order_refund', 'post_status'=>'any', 'fields'=>'ids', 'meta_query'=>$meta, 'numberposts'=>-1]);
        foreach ($ids as $id) {
            $refund = wc_get_order($id);
            if ($refund instanceof \WC_Order_Refund) {
                self::schedule($refund->get_parent_id());
            }
        }
        update_option('waffo_refund_checks_enabled', 'yes', false);
    }

    public static function submit(\WC_Order $order, string $payment, string $amount, string $reason): bool|\WP_Error
    {
        $creating = array_filter($order->get_refunds(), static fn($item) =>
            $item->get_meta(Refund_Entitlements::STATE) === 'creating');
        $refund = reset($creating);
        $ref = $refund ? $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF) : '';
        $currency = $order->get_currency();
        if (count($creating) !== 1 || !$ref || !Checkout_Attempt::belongs_to_store($order)
            || $order->get_payment_method() !== Settings::GATEWAY_ID
            || Waffo_Money::exact((string)$refund->get_amount(), $currency) !== $amount) {
            return new \WP_Error('waffo_refund_context', __('Check the payment and refund record before continuing.', 'waffo-pancake-for-woocommerce'));
        }
        try {
            $client = Settings::make_api_client();
            $client->verify_store(Settings::store_id(), Settings::environment());
        } catch (\Throwable $e) {
            return new \WP_Error('waffo_store', __('Check the Pancake store, API key and environment. No refund was requested.', 'waffo-pancake-for-woocommerce'));
        }
        try {
            $ticket = $client->create_refund_ticket($payment, $amount, $currency, $reason ?: 'Refund requested via WooCommerce', $ref, Settings::environment());
            $order->add_order_note(sprintf(
                /* translators: %s: Pancake refund ticket. */
                __('Refund %s submitted. Awaiting final confirmation from Pancake.', 'waffo-pancake-for-woocommerce'),
                $ticket['id']
            ));
        } catch (Waffo_Api_Exception $e) {
            $code = $e->getStatusCode();
            if ($code >= 400 && $code < 500 && $code !== 408) {
                return new \WP_Error('waffo_refund_failed', __('Refund request failed.', 'waffo-pancake-for-woocommerce') . ' ' . $e->getMessage());
            }
            // Returning an error here would make Woo delete the only durable correlation record.
            $order->add_order_note(sprintf(
                /* translators: %s: merchant refund reference. */
                __('Refund %s is unconfirmed. Do not submit again. Use Check Pancake refund in Order actions to look up the original request.', 'waffo-pancake-for-woocommerce'),
                $ref
            ));
        }
        return true;
    }

    public static function schedule(int $id, int $attempt = 0): void
    {
        $delay = min(6 * HOUR_IN_SECONDS, 60 * (2 ** min(9, $attempt)));
        as_schedule_single_action(time() + $delay, self::CHECK, [$id, $attempt], self::GROUP, true);
    }

    public static function check(int $id, int $attempt): void
    {
        try {
            if (self::refresh($id)) {
                return;
            }
        } catch (\Throwable $e) {
            Settings::log('warning', 'Pancake refund needs review for order #' . $id);
        }
        if ($attempt < 36) {
            self::schedule($id, $attempt + 1);
        } elseif ($order = wc_get_order($id)) {
            $order->add_order_note(__('Refund still unconfirmed. Check the Pancake Dashboard and use Check Pancake refund in Order actions.', 'waffo-pancake-for-woocommerce'));
        }
    }

    public static function actions(array $actions, $order = null): array
    {
        if ($order instanceof \WC_Order && $order->get_payment_method() === Settings::GATEWAY_ID
            && array_filter($order->get_refunds(), [Refund_Entitlements::class, 'pending'])) {
            $actions['waffo_check_refund'] = __('Check Pancake refund', 'waffo-pancake-for-woocommerce');
        }
        return $actions;
    }

    public static function manual(\WC_Order $order): void
    {
        try {
            $done = self::refresh($order->get_id());
        } catch (\Throwable $e) {
            $done = false;
        }
        if (!$done) {
            $order->add_order_note(__('Pancake could not confirm this refund yet. Check the original request in the Dashboard before taking any further action.', 'waffo-pancake-for-woocommerce'));
            self::schedule($order->get_id());
        }
    }

    private static function refresh(int $id): bool
    {
        return Order_Lock::run($id, static function () use ($id) {
            $order = wc_get_order($id);
            if (!$order || $order->get_payment_method() !== Settings::GATEWAY_ID) {
                return true;
            }
            foreach ($order->get_refunds() as $refund) {
                if (!Refund_Entitlements::pending($refund)) {
                    continue;
                }
                $payment = $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID);
                $ref = $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF);
                $currency = $order->get_currency();
                $amount = Waffo_Money::exact((string)$refund->get_amount(), $currency);
                if (!$payment || !$ref || !$amount || !Checkout_Attempt::belongs_to_store($order)) {
                    return false;
                }
                $status = Settings::make_api_client()->refund_status($ref, $payment, $amount, $currency, Settings::environment());
                if (!in_array($status, ['succeeded','failed','rejected'], true)) {
                    return false;
                }
                Waffo_Order_Sync::settle_refund($order, $refund, $status === 'succeeded');
            }
            return true;
        });
    }
}
