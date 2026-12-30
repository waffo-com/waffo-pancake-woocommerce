<?php
namespace WaffoPancake\Tests\Unit\Order;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Order\Waffo_Order_Sync;

/**
 * 模拟WC_Order的最小子集（鸭子类型），只实现Waffo_Order_Sync会调用的方法。
 */
class Fake_Order
{
    public string $status;
    public array $meta = ['_waffo_checkout_session_id' => 'CS_test'];
    public string $payment_method = 'waffo_pancake';
    public array $notes = [];
    public int $saves = 0;
    public ?string $completed_with_txn = null;

    public function __construct(string $status = 'on-hold')
    {
        $this->status = $status;
    }

    public function has_status($statuses): bool
    {
        return in_array($this->status, (array) $statuses, true);
    }

    public string $transaction = '';

    public function get_transaction_id(): string
    {
        return $this->transaction;
    }

    public function get_date_paid(): ?int
    {
        return $this->has_status(['processing', 'completed']) ? 1 : null;
    }

    public function get_currency(): string
    {
        return 'USD';
    }

    public function get_total(): string
    {
        return '10.00';
    }

    public function save_meta_data(): void
    {
        $this->save();
    }

    public function get_payment_method(): string
    {
        return $this->payment_method;
    }

    public function get_meta(string $key)
    {
        return $this->meta[$key] ?? '';
    }

    public function update_meta_data(string $key, $value): void
    {
        $this->meta[$key] = $value;
    }

    public function add_order_note(string $note): void
    {
        $this->notes[] = $note;
    }

    public function payment_complete($transaction_id = ''): bool
    {
        $this->transaction = $transaction_id;
        $this->save();
        $this->completed_with_txn = $transaction_id;
        $this->status = 'processing';
        return true;
    }

    public function update_status(string $status, string $note = ''): bool
    {
        $this->status = $status;
        if ($note !== '') {
            $this->notes[] = $note;
        }
        return true;
    }

    public function save(): void
    {
        $this->saves++;
    }

    /** @var Fake_Refund[] */
    public array $refunds = [];

    public function get_refunds(): array
    {
        return array_values(array_filter($this->refunds, fn (Fake_Refund $r) => !$r->deleted));
    }
}

class Fake_Refund
{
    public bool $deleted = false;

    public function __construct(public int $id, public string $amount, public array $meta = [])
    {
    }

    public function get_id(): int
    {
        return $this->id;
    }

    public function get_amount(): string
    {
        return $this->amount;
    }

    public function get_meta(string $key)
    {
        return $this->meta[$key] ?? '';
    }

    public function delete(bool $force = false): bool
    {
        $this->deleted = true;
        return true;
    }
}

class Waffo_Order_Sync_Test extends TestCase
{
    /** @var array<string, Fake_Order> */
    private array $orders = [];
    private array $logs = [];

    protected function setUp(): void
    {
        \WP_Mock::setUp();
        \WP_Mock::userFunction('wp_get_environment_type')->andReturn('local');
        \WP_Mock::userFunction('get_option')->andReturn([]);
        global $wpdb;
        $wpdb = \Mockery::mock();
        $wpdb->options = 'wp_options';
        $wpdb->shouldReceive('prepare')->andReturn('query');
        $wpdb->shouldReceive('get_var')->andReturn(null);
        $wpdb->shouldReceive('query', 'delete')->andReturn(1);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        \WP_Mock::tearDown();
    }

    private function payment(string $id): array
    {
        return ['paymentId' => $id, 'paymentStatus' => 'succeeded', 'currency' => 'USD', 'chargedAmount' => '10'];
    }

    private function make_sync(): Waffo_Order_Sync
    {
        return new Waffo_Order_Sync(
            fn (string $id) => $this->orders[$id] ?? null,
            function (string $message) {
                $this->logs[] = $message;
            }
        );
    }

    public function test_mark_paid_completes_payment_and_records_payment_id(): void
    {
        $this->orders['42'] = new Fake_Order('on-hold');

        $result = $this->make_sync()->mark_paid('42', $this->payment('PAY_1'), 'webhook order.completed');

        $this->assertTrue($result);
        $this->assertSame('PAY_1', $this->orders['42']->completed_with_txn);
        $this->assertSame('PAY_1', $this->orders['42']->meta['_waffo_payment_id']);
        $this->assertSame('processing', $this->orders['42']->status);
        $this->assertSame(1, $this->orders['42']->saves);
        $this->assertStringContainsString('webhook order.completed', $this->orders['42']->notes[0]);
    }

    public function test_mark_paid_is_idempotent_for_already_paid_order(): void
    {
        $order = new Fake_Order('processing');
        $order->transaction = 'PAY_1';
        $this->orders['42'] = $order;

        $result = $this->make_sync()->mark_paid('42', $this->payment('PAY_1'), 'cron');

        // 已付款订单不再触发payment_complete（避免重复触发WC的付款完成钩子/邮件）
        $this->assertFalse($result);
        $this->assertNull($order->completed_with_txn);
        // 但缺失的payment id仍要补上，否则后续退款拿不到PAY_id
        $this->assertSame('PAY_1', $order->meta['_waffo_payment_id']);
        $this->assertSame(1, $order->saves);
    }

    public function test_mark_paid_does_not_overwrite_existing_payment_id(): void
    {
        $order = new Fake_Order('completed');
        $order->meta['_waffo_payment_id'] = 'PAY_old';
        $this->orders['42'] = $order;

        $this->make_sync()->mark_paid('42', $this->payment('PAY_new'), 'cron');

        $this->assertSame('PAY_old', $order->meta['_waffo_payment_id']);
        $this->assertStringContainsString('conflicting transaction', $order->notes[0]);
    }

    public function test_mark_paid_returns_false_and_logs_when_order_missing(): void
    {
        $result = $this->make_sync()->mark_paid('999', $this->payment('PAY_1'), 'webhook');

        $this->assertFalse($result);
        $this->assertCount(1, $this->logs);
        $this->assertStringContainsString('999', $this->logs[0]);
    }

    public function test_mark_canceled_only_touches_awaiting_payment_orders(): void
    {
        $this->orders['1'] = new Fake_Order('on-hold');
        $this->orders['2'] = new Fake_Order('pending');
        $this->orders['3'] = new Fake_Order('processing');

        $sync = $this->make_sync();
        $this->assertTrue($sync->mark_canceled('1', 'checkout expired'));
        $this->assertTrue($sync->mark_canceled('2', 'checkout expired'));
        $this->assertFalse($sync->mark_canceled('3', 'checkout expired'));

        $this->assertSame('cancelled', $this->orders['1']->status);
        $this->assertSame('cancelled', $this->orders['2']->status);
        $this->assertSame('processing', $this->orders['3']->status);
    }

    public function test_apply_webhook_event_routes_order_completed(): void
    {
        $this->orders['42'] = new Fake_Order('on-hold');

        $this->make_sync()->apply_webhook_event([
            'eventType' => 'order.completed',
            'eventId'   => 'PAY_1',
            'data'      => ['orderMerchantExternalId' => '42'] + $this->payment('PAY_1'),
        ]);

        $this->assertSame('processing', $this->orders['42']->status);
        $this->assertSame('PAY_1', $this->orders['42']->meta['_waffo_payment_id']);
    }

    public function test_apply_webhook_event_ignores_events_without_external_id(): void
    {
        // 不是本插件创建的订单（比如商户在Waffo Dashboard直接建的），没有WC订单号，直接跳过
        $this->make_sync()->apply_webhook_event([
            'eventType' => 'order.completed',
            'eventId'   => 'PAY_1',
            'data'      => ['paymentId' => 'PAY_1'],
        ]);

        $this->assertEmpty($this->logs);
    }

    public function test_refund_succeeded_only_adds_note(): void
    {
        $order = new Fake_Order('processing');
        $refund = new Fake_Refund(7, '10.00', [Waffo_Order_Sync::META_REFUND_REF => 'wc_42_abc']);
        $order->refunds = [$refund];
        $this->orders['42'] = $order;

        $this->make_sync()->apply_webhook_event([
            'eventType' => 'refund.succeeded',
            'eventId'   => 'REF_1',
            'data'      => ['orderMerchantExternalId' => '42', 'refundTicketMerchantExternalId' => 'wc_42_abc', 'refundedAmount' => '10.00', 'currency' => 'USD', 'refundStatus' => 'succeeded'],
        ]);

        $this->assertCount(1, $order->notes);
        $this->assertStringContainsString('10.00 USD', $order->notes[0]);
        $this->assertFalse($refund->deleted);
        $this->assertSame('processing', $order->status);
    }

    public function test_refund_failed_removes_matching_refund_and_restores_status(): void
    {
        $order = new Fake_Order('refunded');
        $other = new Fake_Refund(6, '1.00', [Waffo_Order_Sync::META_REFUND_REF => 'wc_42_other']);
        $target = new Fake_Refund(7, '10.00', [
            Waffo_Order_Sync::META_REFUND_REF          => 'wc_42_abc',
            Waffo_Order_Sync::META_REFUND_PRIOR_STATUS => 'completed',
        ]);
        $order->refunds = [$other, $target];
        $this->orders['42'] = $order;

        $this->make_sync()->apply_webhook_event([
            'eventType' => 'refund.failed',
            'eventId'   => 'REF_2',
            'data'      => ['orderMerchantExternalId' => '42', 'refundTicketMerchantExternalId' => 'wc_42_abc', 'refundedAmount' => '10.00', 'currency' => 'USD', 'refundStatus' => 'failed'],
        ]);

        $this->assertTrue($target->deleted);
        $this->assertFalse($other->deleted);
        $this->assertSame('completed', $order->status);
        $this->assertStringContainsString('failed', $order->notes[0]);
        $this->assertStringContainsString('#7', end($order->notes));
    }

    public function test_partial_refund_failed_keeps_non_refunded_status(): void
    {
        $order = new Fake_Order('processing');
        $target = new Fake_Refund(7, '3.00', [
            Waffo_Order_Sync::META_REFUND_REF          => 'wc_42_abc',
            Waffo_Order_Sync::META_REFUND_PRIOR_STATUS => 'processing',
        ]);
        $order->refunds = [$target];
        $this->orders['42'] = $order;

        $this->make_sync()->apply_webhook_event([
            'eventType' => 'refund.failed',
            'eventId'   => 'REF_3',
            'data'      => ['orderMerchantExternalId' => '42', 'refundTicketMerchantExternalId' => 'wc_42_abc'],
        ]);

        $this->assertTrue($target->deleted);
        $this->assertSame('processing', $order->status);
    }

    public function test_refund_failed_without_matching_record_asks_for_manual_review(): void
    {
        $order = new Fake_Order('refunded');
        $order->refunds = [new Fake_Refund(7, '10.00')];
        $this->orders['42'] = $order;

        $this->make_sync()->apply_webhook_event([
            'eventType' => 'refund.failed',
            'eventId'   => 'REF_4',
            'data'      => ['orderMerchantExternalId' => '42', 'amount' => '10.00', 'currency' => 'USD'],
        ]);

        $this->assertFalse($order->refunds[0]->deleted);
        $this->assertSame('refunded', $order->status);
        $this->assertStringContainsString('manually', end($order->notes));
    }

    public function test_apply_webhook_event_adds_note_for_subscription_events_without_status_change(): void
    {
        $order = new Fake_Order('processing');
        $this->orders['42'] = $order;

        $this->make_sync()->apply_webhook_event([
            'eventType' => 'subscription.canceled',
            'eventId'   => 'ORD_1',
            'data'      => ['orderMerchantExternalId' => '42'],
        ]);

        $this->assertCount(1, $order->notes);
        $this->assertStringContainsString('subscription.canceled', $order->notes[0]);
        $this->assertSame('processing', $order->status);
    }
    /** @dataProvider unrelated_orders */
    public function test_all_sync_paths_leave_unrelated_orders_untouched(string $method, bool $session): void
    {
        $order = new Fake_Order('on-hold');
        $order->payment_method = $method;
        if (!$session) {
            unset($order->meta['_waffo_checkout_session_id']);
        }
        $refund = new Fake_Refund(7, '10.00', [Waffo_Order_Sync::META_REFUND_REF => 'wc_42_abc']);
        $order->refunds = [$refund];
        $this->orders['42'] = $order;
        $before = $order->meta;
        $sync = $this->make_sync();
        $this->assertFalse($sync->mark_paid('42', $this->payment('PAY_1'), 'cron'));
        $this->assertFalse($sync->mark_canceled('42', 'cron'));
        foreach (['order.completed', 'refund.succeeded', 'refund.failed', 'subscription.canceled'] as $type) {
            $sync->apply_webhook_event([
                'eventType' => $type, 'eventId' => 'EVT_1',
                'data' => ['orderMerchantExternalId' => '42', 'paymentId' => 'PAY_1', 'refundTicketMerchantExternalId' => 'wc_42_abc'],
            ]);
        }
        $this->assertSame('on-hold', $order->status);
        $this->assertSame($before, $order->meta);
        $this->assertSame([], $order->notes);
        $this->assertSame(0, $order->saves);
        $this->assertNull($order->completed_with_txn);
        $this->assertFalse($refund->deleted);
    }

    public static function unrelated_orders(): array
    {
        return [
            'another gateway' => ['stripe', true],
            'no gateway' => ['', true],
            'no checkout' => ['waffo_pancake', false],
        ];
    }

    /** @dataProvider invalid_external_ids */
    public function test_invalid_external_ids_never_trigger_order_lookup($id): void
    {
        $sync = new Waffo_Order_Sync(function () {
            $this->fail('Malformed external IDs must not resolve to a local order');
        });
        $sync->apply_webhook_event([
            'eventType' => 'order.completed', 'data' => ['orderMerchantExternalId' => $id],
        ]);
        $this->addToAssertionCount(1);
    }

    public static function invalid_external_ids(): array
    {
        return array_map(static fn ($id) => [$id], ['', '0', '-42', '042', '42bad', '4.2', '4e2', ' 42', '99999999999999999999999999999', 42, ['42'], null]);
    }

}
