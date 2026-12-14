<?php
namespace WaffoPancake\Cron;

use WaffoPancake\Api\Waffo_Api_Client;
use WaffoPancake\Order\Waffo_Order_Sync;

/**
 * WP-Cron兜底轮询的核心对账逻辑：给定一个WC订单号，去Waffo反查一次性订单的最终状态，
 * 并通过 Waffo_Order_Sync 推进WC订单。用于webhook丢失/被防火墙拦截/站点当时不可达的场景。
 *
 * 一次性订单只有三种状态（见官方文档 One-Time Order Lifecycle）：
 *   pending   — 中间态，买家被拒后可在同一订单上重试，留给下一轮
 *   completed — 终态，付款成功
 *   canceled  — 终态，checkout过期或买家取消
 * 没有 failed 状态。
 *
 * 本类只负责"查一个、判一个"；筛选哪些WC订单需要轮询、注册定时任务在 Waffo_Reconcile_Scheduler。
 */
class Waffo_Order_Reconciler
{
    private Waffo_Api_Client $client;
    private string $store_id;
    private Waffo_Order_Sync $sync;
    /** @var callable(string): void */
    private $log;

    public function __construct(Waffo_Api_Client $client, string $store_id, Waffo_Order_Sync $sync, ?callable $log = null)
    {
        $this->client = $client;
        $this->store_id = $store_id;
        $this->sync = $sync;
        $this->log = $log ?? static function (string $message): void {
            error_log('[waffo_pancake] ' . $message);
        };
    }

    /**
     * @return string|null Waffo侧订单状态；查询失败或未找到返回null
     */
    public function reconcile_one(string $wc_order_id): ?string
    {
        try {
            return $this->reconcile($wc_order_id);
        } catch (\Throwable $e) {
            ($this->log)(sprintf('Reconcile failed for WC order #%s: %s', $wc_order_id, $e->getMessage()));
            return null;
        }
    }

    private function reconcile(string $wc_order_id): ?string
    {
        $orders = $this->client->find_onetime_orders_by_external_id($this->store_id, $wc_order_id);
        if (!$orders) {
            ($this->log)(sprintf('Reconcile: no Waffo order found for WC order #%s (store %s)', $wc_order_id, $this->store_id));
            return null;
        }

        $order = count($orders) === 1 ? $orders[0] : $this->resolve_retries($wc_order_id, $orders);
        $status = (string) ($order['status'] ?? '');
        $metadata = $order['metadata'] ?? [];
        if ($status === 'completed') {
            $this->sync->mark_paid($wc_order_id, $this->payment($order) + ['orderMetadata' => $metadata], 'cron reconcile');
        } elseif ($status === 'canceled') {
            $this->sync->mark_canceled($wc_order_id, 'checkout expired or canceled (cron reconcile)', $metadata['wooCheckout'] ?? null);
        }

        return $status !== '' ? $status : null;
    }

    /**
     * @param string[] $wc_order_ids
     * @return array<string, string|null> 每个订单号对应的Waffo状态
     */
    public function reconcile_many(array $wc_order_ids): array
    {
        $results = [];
        foreach ($wc_order_ids as $id) {
            $results[(string) $id] = $this->reconcile_one((string) $id);
        }
        return $results;
    }

    /** A buyer returning to checkout can leave unpaid orders alongside the paid one. */
    private function resolve_retries(string $wc_order_id, array $orders): array
    {
        $reference = $this->sync->checkout_reference($wc_order_id);
        $by_status = [];
        foreach ($orders as $order) {
            if (!$reference || ($order['metadata']['wooCheckout'] ?? null) !== $reference) {
                throw new \RuntimeException('Unrelated checkout attempts.');
            }
            $status = $order['status'] ?? '';
            if ($status !== 'completed' && !$this->is_unpaid_retry($order)) {
                throw new \RuntimeException('Inconsistent checkout payment status.');
            }
            $by_status[$status][] = $order;
        }
        if (count($by_status['completed'] ?? []) > 1) {
            throw new \RuntimeException('Multiple completed orders for one checkout.');
        }
        // Cancel only when every related order has been canceled.
        return $by_status['completed'][0] ?? $by_status['pending'][0] ?? $by_status['canceled'][0];
    }

    private function is_unpaid_retry(array $order): bool
    {
        return in_array($order['status'] ?? null, ['pending', 'canceled'], true) && !$this->successful_charges($order);
    }

    private function successful_charges(array $order): array
    {
        return array_values(array_filter($order['payments'] ?? [], static fn ($p) => ($p['status'] ?? '') === 'succeeded'));
    }

    private function payment(array $order): array
    {
        $charges = $this->successful_charges($order);
        if (count($charges) !== 1) {
            return [];
        }
        $charge = $charges[0];
        $details = $charge['pspAmountDetails'] ?? [];
        return [
            'paymentId' => $charge['id'] ?? null,
            'paymentStatus' => $charge['status'],
            'currency' => $details['currency'] ?? null,
            'chargedAmount' => $details['amount'] ?? null,
        ];
    }
}
