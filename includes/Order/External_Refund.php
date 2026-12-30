<?php
namespace WaffoPancake\Order;

use WaffoPancake\Money\Waffo_Money;
use WaffoPancake\Waffo_Settings as Settings;

/** A Dashboard refund has no WooCommerce request. Only mirror a verified, executed refund. */
final class External_Refund
{
    private const REMOTE_ID = '_waffo_remote_refund_id';

    public static function record(\WC_Order $order, array $event): void
    {
        $data = $event['data'];
        $id = $event['eventId'] ?? '';
        $payment = $order->get_meta(Waffo_Order_Sync::META_PAYMENT_ID);
        if (!$id || !$payment || $payment !== ($data['paymentId'] ?? '')
            || $order->get_transaction_id() !== $payment || !$order->get_date_paid()
            || $order->get_payment_method() !== Settings::GATEWAY_ID) {
            throw new \RuntimeException('Waiting for the matching Pancake payment.');
        }
        foreach ($order->get_refunds() as $refund) {
            if ($refund->get_meta(self::REMOTE_ID) === $id) {
                self::close_downloads($order);
                return;
            }
        }
        $remote = Settings::make_api_client()->completed_refund($id, Settings::environment());
        $currency = $order->get_currency();
        $actual = $remote['pspAmountDetails'] ?? [];
        $amount = Waffo_Money::exact((string) ($actual['amount'] ?? ''), $currency);
        if (($remote['paymentId'] ?? '') !== $payment
            || ($remote['orderMerchantExternalId'] ?? '') !== $data['orderMerchantExternalId']
            || ($actual['currency'] ?? '') !== $currency || ($data['currency'] ?? '') !== $currency
            || $amount === null || $amount <= 0
            || (isset($data['refundedAmount']) && Waffo_Money::exact((string) $data['refundedAmount'], $currency) !== $amount)) {
            throw new \RuntimeException('Refund does not match the original Pancake payment.');
        }
        $ref = $remote['refundTicketMerchantExternalId'] ?? '';
        foreach ($order->get_refunds() as $refund) {
            if ($ref !== '' && $refund->get_meta(Waffo_Order_Sync::META_REFUND_REF) === $ref) {
                if (Waffo_Money::exact((string) $refund->get_amount(), $currency) !== $amount) {
                    throw new \RuntimeException('Refund amount differs from the request.');
                }
                Waffo_Order_Sync::settle_refund($order, $refund, true);
                return;
            }
            if (Refund_Entitlements::pending($refund)) {
                throw new \RuntimeException('Wait for the outstanding WooCommerce refund before importing another.');
            }
        }
        if ($amount > $order->get_remaining_refund_amount()) {
            $order->add_order_note('The Pancake refund exceeds the remaining order balance. Review refunds manually.');
            return;
        }
        // Save the remote ID with the first write, before WooCommerce runs status and email hooks.
        $tag = static function ($refund, $args) use ($id, $order) {
            if (($args['waffo_remote_id'] ?? '') === $id && $refund->get_parent_id() === $order->get_id()) {
                $refund->update_meta_data(self::REMOTE_ID, $id);
                $refund->update_meta_data(Refund_Entitlements::STATE, 'confirmed');
                $refund->set_refunded_payment(true);
            }
        };
        add_action('woocommerce_create_refund', $tag, 10, 2);
        try {
            $created = wc_create_refund([
                'order_id' => $order->get_id(), 'amount' => $amount, 'waffo_remote_id' => $id,
                'reason' => __('Refund completed in Waffo Pancake.', 'waffo-pancake-for-woocommerce'),
                'refund_payment' => false, 'restock_items' => false,
            ]);
        } finally {
            remove_action('woocommerce_create_refund', $tag);
        }
        if (is_wp_error($created)) {
            throw new \RuntimeException('Unable to record the Pancake refund.');
        }
        self::close_downloads(wc_get_order($order->get_id()));
    }

    private static function close_downloads(\WC_Order $order): void
    {
        if (!Refund_Entitlements::fully_refunded($order)) {
            return;
        }
        $store = \WC_Data_Store::load('customer-download');
        foreach ($store->get_downloads(['order_id'=>$order->get_id()]) as $grant) {
            $store->delete_by_id($grant->get_id());
        }
    }
}
