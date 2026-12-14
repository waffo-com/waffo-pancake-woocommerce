<?php
namespace WaffoPancake\Order;

use WaffoPancake\Subscription\Subscription_Checkout;
use WaffoPancake\Subscription\Subscription_Sync;
use WaffoPancake\Waffo_Settings;

/**
 * 把Waffo侧的订单结果同步到WooCommerce订单。
 *
 * webhook（Waffo_Webhook_Controller 的 on_event）和 WP-Cron 兜底轮询（Waffo_Order_Reconciler）
 * 两条链路都收敛到这里，保证"付款成功→WC订单变为已付款并记录PAY_id"只有一种实现，
 * 且天然幂等：同一笔付款不论先从哪条链路到达、到达几次，结果一致。
 *
 * 订单对象不做类型约束（鸭子类型），只依赖 WC_Order 的以下方法：
 * has_status / get_meta / update_meta_data / add_order_note / payment_complete / update_status / save，
 * 退款回滚另外用到 get_refunds()，退款对象只需 get_id / get_meta / get_amount / delete。
 * 这样纯逻辑可以在没有WooCommerce的PHPUnit环境里用假订单对象覆盖。
 */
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

    /**
     * 标记订单已付款。返回true表示本次真正把订单推进到了已付款；false表示订单不存在或已是已付款（幂等命中）。
     */
    public function mark_paid(string $wc_order_id, ?string $payment_id, string $source): bool
    {
        $order = $this->load($wc_order_id);
        if ($order === null || $order->get_meta(Subscription_Checkout::SUBSCRIPTION)) {
            return false;
        }

        if ($order->has_status(self::PAID_STATUSES)) {
            // 幂等：已付款订单只补齐缺失的payment id（退款依赖它），不重复走payment_complete
            if ($payment_id !== null && $payment_id !== '' && $order->get_meta(self::META_PAYMENT_ID) === '') {
                $order->update_meta_data(self::META_PAYMENT_ID, $payment_id);
                $order->save();
            }
            return false;
        }

        if ($payment_id !== null && $payment_id !== '') {
            $order->update_meta_data(self::META_PAYMENT_ID, $payment_id);
        }
        $order->add_order_note(sprintf('Waffo Pancake payment confirmed (%s). Payment ID: %s', $source, $payment_id ?? 'n/a'));
        // payment_complete() 会按商品类型决定 processing/completed，并触发WC标准的付款完成钩子
        $order->payment_complete($payment_id ?? '');
        $order->save();

        return true;
    }

    /**
     * 标记订单已取消（Waffo侧checkout过期或买家取消）。只处理仍在等待付款的订单，避免误伤已付款订单。
     */
    public function mark_canceled(string $wc_order_id, string $reason): bool
    {
        $order = $this->load($wc_order_id);
        if ($order === null || $order->get_meta(Subscription_Checkout::SUBSCRIPTION) || !$order->has_status(self::AWAITING_PAYMENT_STATUSES)) {
            return false;
        }

        $order->update_status('cancelled', 'Waffo Pancake: ' . $reason);
        $order->save();

        return true;
    }

    /**
     * webhook事件分发入口（已验签、已去重的事件）。
     * 不是本插件创建的订单（缺 orderMerchantExternalId）直接忽略。
     */
    public function apply_webhook_event(array $event): void
    {
        $type = (string) ($event['eventType'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $wc_order_id = $data['orderMerchantExternalId'] ?? '';

        if (!is_string($wc_order_id)) {
            return;
        }

        if ($type === 'order.completed') {
            $this->mark_paid($wc_order_id, $data['paymentId'] ?? null, 'webhook ' . $type);
            return;
        }

        if (str_starts_with($type, 'refund.')) {
            $order = $this->load($wc_order_id);
            if ($order === null) {
                return;
            }

            if ($order->get_meta(Subscription_Checkout::SUBSCRIPTION)) {
                $order = Subscription_Sync::refund_order($order, $data);
                if (!$order) {
                    return;
                }
            }
            $amount = (string) ($data['refundedAmount'] ?? $data['amount'] ?? '?');
            $order->add_order_note(sprintf(
                'Waffo Pancake refund %s: %s %s (event %s).',
                (string) ($data['refundStatus'] ?? substr($type, strlen('refund.'))),
                $amount,
                (string) ($data['currency'] ?? ''),
                (string) ($event['eventId'] ?? '')
            ));

            if ($type === 'refund.failed') {
                // WC在process_refund()提交工单成功时就已生成退款记录；Waffo最终退款失败时撤销它，
                // 避免后台显示"已退款"而买家实际没收到钱
                $this->roll_back_refund($order, (string) ($data['refundTicketMerchantExternalId'] ?? ''));
            }

            $order->save();
            return;
        }

        if (str_starts_with($type, 'subscription.')) {
            $order = $this->load($wc_order_id);
            if ($order && $order->get_meta(Subscription_Checkout::SUBSCRIPTION)) {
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

    /**
     * 按商户侧退款标识找到对应的WC退款记录并删除；若该退款把订单推成了 refunded，恢复到退款前状态。
     * 找不到对应记录（旧版本创建的退款、已被删除、重复事件）时只提示商户人工核对，不做其他改动。
     */
    private function roll_back_refund(object $order, string $refund_ref): void
    {
        $target = null;
        if ($refund_ref !== '' && method_exists($order, 'get_refunds')) {
            foreach ($order->get_refunds() as $refund) {
                if ($refund->get_meta(self::META_REFUND_REF) === $refund_ref) {
                    $target = $refund;
                    break;
                }
            }
        }

        if ($target === null) {
            $order->add_order_note('Waffo Pancake refund failed, but the matching WooCommerce refund record was not found. Please review this order\'s refunds manually.');
            return;
        }

        $prior_status = (string) $target->get_meta(self::META_REFUND_PRIOR_STATUS);
        $refund_id = $target->get_id();
        $refund_amount = $target->get_amount();
        $target->delete(true);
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
        ($this->log)(sprintf('Rolled back WooCommerce refund #%s on order after refund.failed', (string) $refund_id));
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
        if (!$this->is_pancake_order($order)) {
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
            && $order->get_meta('_waffo_checkout_session_id') !== '';
    }
}
