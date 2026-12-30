<?php
namespace WaffoPancake\Order;

use WaffoPancake\Subscription\Subscription_Checkout;
use WaffoPancake\Subscription\Subscription_Sync;
use WaffoPancake\Waffo_Settings;
use WaffoPancake\Native\Records;
use WaffoPancake\Native\Subscriptions;

/** Authorized order transitions shared by webhook delivery and WP-Cron. */
class Waffo_Order_Sync
{
    public const META_PAYMENT_ID = '_waffo_payment_id';

    /** WC退款记录上的商户侧退款标识，提交工单时作为 refundTicketMerchantExternalId 发给Waffo */
    public const META_REFUND_REF = '_waffo_refund_ref';

    /** 创建WC退款记录前的订单状态，退款失败回滚时用来恢复 */
    public const META_REFUND_PRIOR_STATUS = '_waffo_refund_prior_status';

    /** WC里视为"已付款"的状态，再次收到付款成功不应重复触发payment_complete */
    private const PAID_STATUSES = ['processing', 'completed', 'refunded'];

    /** WC里视为"等待付款"的状态，只有这些状态允许被同步为已取消 */
    private const AWAITING_PAYMENT_STATUSES = ['pending', 'on-hold'];

    /** @var callable(string): (object|null) */
    private $find_order;
    /** @var callable(string): void */
    private $log;

    /**
     * @param callable $find_order 接收WC订单ID字符串，返回WC_Order或null（生产环境传 wc_get_order 的包装）
     * @param callable|null $log    接收一行日志文本；默认error_log
     */
    public function __construct(callable $find_order, ?callable $log = null)
    {
        $this->find_order = $find_order;
        $this->log = $log ?? static function (string $message): void {
            error_log('[waffo_pancake] ' . $message);
        };
    }

    public function checkout_reference(string $wc_order_id): ?string
    {
        $order = $this->load($wc_order_id);
        return $order ? Checkout_Attempt::reference($order) : null;
    }

    public function mark_paid(string $wc_order_id, array $data, string $source): bool
    {
        if (!$this->is_valid_order_id($wc_order_id)) {
            return false;
        }
        return Order_Lock::run((int) $wc_order_id, function () use ($wc_order_id, $data, $source) {
            $order = $this->load($wc_order_id);
            if (!$order || $order->get_meta(Records::PLAN) || $order->get_meta(Subscription_Checkout::SUBSCRIPTION)) {
                return false;
            }

            $payment = $data['paymentId'] ?? '';
            $reason = Payment_Confirmation::mismatch($order, $data);
            if ($reason) {
                Payment_Confirmation::review($order, $payment, $reason);
                return false;
            }
            if ($order->has_status(self::PAID_STATUSES) || $order->get_date_paid()) {
                if ($order->get_transaction_id() === $payment && !$order->get_meta(self::META_PAYMENT_ID)) {
                    $order->update_meta_data(self::META_PAYMENT_ID, $payment);
                    $order->save_meta_data();
                } elseif ($order->get_transaction_id() !== $payment) {
                    Payment_Confirmation::review($order, $payment, 'order already settled');
                }
                return false;
            }
            if (!$order->has_status(self::AWAITING_PAYMENT_STATUSES)) {
                Payment_Confirmation::review($order, $payment, 'order no longer awaiting payment');
                return false;
            }

            // WC can return false even after saving if a later extension hook throws.
            $order->update_meta_data(self::META_PAYMENT_ID, $payment);
            $completed = $order->payment_complete($payment);
            $saved = $this->load($wc_order_id);
            if (!$saved || !$saved->get_date_paid() || $saved->get_transaction_id() !== $payment
                || $saved->get_meta(self::META_PAYMENT_ID) !== $payment) {
                throw new \RuntimeException('WooCommerce did not persist the payment. Retry delivery.');
            }
            if (!$completed) {
                ($this->log)('Payment persisted but a completion hook failed for order #' . $wc_order_id);
            }
            $saved->add_order_note(sprintf('Waffo Pancake payment confirmed (%s). Payment ID: %s', $source, $payment));
            return true;
        });
    }

    public function mark_canceled(string $wc_order_id, string $reason, ?string $reference = null): bool
    {
        if (!$this->is_valid_order_id($wc_order_id)) {
            return false;
        }
        return Order_Lock::run((int) $wc_order_id, function () use ($wc_order_id, $reason, $reference) {
            $order = $this->load($wc_order_id);
            if (!$order || $order->get_meta(Records::PLAN) || $order->get_meta(Subscription_Checkout::SUBSCRIPTION)
                || !Checkout_Attempt::matches($order, $reference) || !Checkout_Attempt::unpaid($order)) {
                return false;
            }
            return $order->update_status('cancelled', 'Waffo Pancake: ' . $reason);
        });
    }

    /**
     * webhook事件分发入口（已验签、已去重的事件）。
     * 不是本插件创建的订单（缺 orderMerchantExternalId）直接忽略。
     */
    public function apply_webhook_event(array $event): void
    {
        if (!Waffo_Settings::environment_matches()
            || (isset($event['mode']) && $event['mode'] !== Waffo_Settings::environment())) {
            throw new \RuntimeException('Pancake webhook environment does not match this site.');
        }
        $type = (string) ($event['eventType'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $wc_order_id = $data['orderMerchantExternalId'] ?? '';

        if ($type === 'checkout.expired') {
            Checkout_Expiry::apply($data);
            return;
        }

        if (!is_string($wc_order_id)) {
            return;
        }

        if ($type === 'order.completed') {
            $this->mark_paid($wc_order_id, $data, 'webhook ' . $type);
            return;
        }

        if (str_starts_with($type, 'refund.') && $this->is_valid_order_id($wc_order_id)) {
            $parent = $this->load($wc_order_id);
            if ($parent && $parent->get_meta(Records::PLAN)) {
                if (!Records::owns($parent)) {
                    return;
                }
                Subscriptions::refresh((int)$wc_order_id, $data);
            }
            Order_Lock::run((int) $wc_order_id, fn () => $this->refund($wc_order_id, $type, $data, $event));
            return;
        }

        if (str_starts_with($type, 'subscription.')) {
            $order = $this->load($wc_order_id);
            if ($order && $order->get_meta(Records::PLAN)) {
                Subscriptions::refresh((int)$wc_order_id, $data);
            } elseif ($order && $order->get_meta(Subscription_Checkout::SUBSCRIPTION)) {
                if (!Subscription_Checkout::installed()) {
                    throw new \RuntimeException('WooCommerce Subscriptions must be active to process renewals.');
                }
                Subscription_Sync::apply($order, $event);
            } elseif ($order !== null) {
                $order->add_order_note(sprintf('Waffo Pancake subscription event received: %s', $type));
                $order->save();
            }
        }
    }

    private function refund(string $wc_order_id, string $type, array $data, array $event): void
    {
        $order = $this->load($wc_order_id);
        if ($order === null) {
            return;
        }

        if ($order->get_meta(Records::PLAN)) {
            $state = Records::state($order);
            $target = $state['orders'][$data['periodNumber'] ?? 0] ?? null;
            if (!$target || ($state['id'] ?? null) !== ($data['orderId'] ?? '')
                || ($data['orderMetadata']['wooCheckout'] ?? '') !== Checkout_Attempt::reference($order)
                || empty($data['paymentId'])) {
                return;
            }
            $order = wc_get_order($target);
            if (!$order || $order->get_meta(self::META_PAYMENT_ID) !== $data['paymentId']) {
                return;
            }
        } elseif ($order->get_meta(Subscription_Checkout::SUBSCRIPTION)) {
            $order = Subscription_Sync::refund_order($order, $data);
            if (!$order) {
                return;
            }
        }
        $payment = $order->get_meta(self::META_PAYMENT_ID);
        if ($payment && isset($data['paymentId']) && $data['paymentId'] !== $payment) {
            $order->add_order_note('Refund payment ID differs from the recorded transaction. Review in Pancake.');
            return;
        }
        $amount = (string) ($data['refundedAmount'] ?? $data['amount'] ?? '?');
        $order->add_order_note(sprintf(
            'Waffo Pancake refund %s: %s %s (event %s).',
            (string) ($data['refundStatus'] ?? substr($type, strlen('refund.'))),
            $amount,
            (string) ($data['currency'] ?? ''),
            (string) ($event['eventId'] ?? '')
        ));

        if (!in_array($type, ['refund.failed', 'refund.succeeded'], true)) {
            return;
        }
        $refund_ref = (string) ($data['refundTicketMerchantExternalId'] ?? '');
        $target = null;
        if ($refund_ref !== '' && method_exists($order, 'get_refunds')) {
            foreach ($order->get_refunds() as $refund) {
                if ($refund->get_meta(self::META_REFUND_REF) === $refund_ref) {
                    $target = $refund;
                    break;
                }
            }
        }

        if (!$target && $type === 'refund.succeeded') {
            External_Refund::record($order, $event);
            return;
        }
        self::settle_refund($order, $target, $type === 'refund.succeeded');
    }

    /** Identical terminal effects for signed delivery and a verified refund lookup. */
    public static function settle_refund(object $order, ?object $target, bool $succeeded): void
    {
        if ($target && Refund_Entitlements::confirmed($target)) {
            return;
        }
        if ($succeeded) {
            if ($target) {
                Refund_Entitlements::confirm($order, $target);
            }
            return;
        }
        self::roll_back_refund($order, $target);
    }

    private static function roll_back_refund(object $order, ?object $target): void
    {
        if ($target === null) {
            $order->add_order_note('Waffo Pancake refund failed, but the matching WooCommerce refund record was not found. Please review this order\'s refunds manually.');
            return;
        }

        $prior_status = (string) $target->get_meta(self::META_REFUND_PRIOR_STATUS);
        $refund_id = $target->get_id();
        $refund_amount = $target->get_amount();
        Refund_Entitlements::restore($order, $target);
        if (!$target->delete(true)) {
            throw new \RuntimeException('Could not remove the failed refund.');
        }
        if (function_exists('wc_delete_shop_order_transients')) {
            wc_delete_shop_order_transients($order);
        }

        if ($order->has_status('refunded')) {
            $order->update_status($prior_status !== '' && $prior_status !== 'refunded' ? $prior_status : 'processing');
        }

        $order->add_order_note(sprintf(
            'Waffo Pancake refund failed: WooCommerce refund #%s (%s) has been removed. No money was returned to the customer.',
            (string) $refund_id,
            (string) $refund_amount
        ));
    }

    private function load(string $wc_order_id): ?object
    {
        if (!$this->is_valid_order_id($wc_order_id)) {
            return null;
        }

        $order = ($this->find_order)($wc_order_id);
        if (!is_object($order)) {
            ($this->log)(sprintf('Order sync skipped: WooCommerce order #%s not found', $wc_order_id));
            return null;
        }
        if (!$this->is_pancake_order($order) || !Checkout_Attempt::belongs_to_store($order)) {
            ($this->log)('Order sync skipped: order was not checked out with Waffo Pancake');
            return null;
        }
        return $order;
    }

    private function is_valid_order_id(string $id): bool
    {
        return ctype_digit($id) && (string) (int) $id === $id && (int) $id > 0;
    }

    private function is_pancake_order(object $order): bool
    {
        return $order->get_payment_method() === Waffo_Settings::GATEWAY_ID
            && $order->get_meta(Checkout_Attempt::SESSION) !== '';
    }
}
