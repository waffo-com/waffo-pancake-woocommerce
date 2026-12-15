<?php
namespace WaffoPancake\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Api\Waffo_Api_Client;
use WaffoPancake\Api\Waffo_Api_Exception;
use WaffoPancake\Signing\Waffo_Signer;

class Waffo_Api_Client_Test extends TestCase
{
    private string $private_key;

    protected function setUp(): void
    {
        \WP_Mock::setUp();
        $this->private_key = file_get_contents(__DIR__ . '/../../fixtures/test_private_key.pem');
    }

    protected function tearDown(): void
    {
        \WP_Mock::tearDown();
    }

    private function make_client(string $base_url = 'https://api.test.waffo.ai', ?callable $clock = null): Waffo_Api_Client
    {
        $signer = new Waffo_Signer($this->private_key);
        return new Waffo_Api_Client($signer, 'MER_test123', $base_url, $clock);
    }

    public function test_post_sends_signed_headers_and_returns_decoded_body(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/actions/checkout/create-session',
                \Mockery::on(function ($args) {
                    return $args['headers']['Content-Type'] === 'application/json'
                        && $args['headers']['X-Merchant-Id'] === 'MER_test123'
                        && isset($args['headers']['X-Timestamp'])
                        && isset($args['headers']['X-Signature'])
                        && $args['body'] === '{"currency":"USD"}';
                })
            )
            ->andReturn(['response' => ['code' => 200], 'body' => '{"data":{"sessionId":"cs_1","checkoutUrl":"https://pancake.waffo.ai/x"}}']);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{"sessionId":"cs_1","checkoutUrl":"https://pancake.waffo.ai/x"}}');

        $client = $this->make_client();

        $result = $client->post('/v1/actions/checkout/create-session', ['currency' => 'USD']);

        $this->assertSame('cs_1', $result['data']['sessionId']);
        $this->assertSame('https://pancake.waffo.ai/x', $result['data']['checkoutUrl']);
    }

    public function test_post_throws_on_wp_error(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')->andReturn(new \WP_Error('http_request_failed', 'Connection timed out'));
        \WP_Mock::userFunction('is_wp_error')->andReturn(true);

        $client = $this->make_client();

        $this->expectException(Waffo_Api_Exception::class);
        $this->expectExceptionMessage('Connection timed out');

        $client->post('/v1/actions/checkout/create-session', []);
    }

    public function test_post_throws_on_4xx_with_api_error_body(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')->andReturn(['response' => ['code' => 400], 'body' => '{"errors":[{"code":"invalid_currency","message":"Unsupported currency"}]}']);
        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(400);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"errors":[{"code":"invalid_currency","message":"Unsupported currency"}]}');

        $client = $this->make_client();

        try {
            $client->post('/v1/actions/checkout/create-session', ['currency' => 'XXX']);
            $this->fail('Expected Waffo_Api_Exception');
        } catch (Waffo_Api_Exception $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertSame('Unsupported currency', $e->getMessage());
            $this->assertSame('invalid_currency', $e->getErrorCode());
        }
    }

    public function test_post_throws_on_malformed_json_response(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')->andReturn(['response' => ['code' => 200], 'body' => 'not json']);
        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('not json');

        $client = $this->make_client();

        $this->expectException(Waffo_Api_Exception::class);

        $client->post('/v1/actions/checkout/create-session', []);
    }

    public function test_get_sends_signed_request_with_empty_body_hash(): void
    {
        \WP_Mock::userFunction('wp_remote_get')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/graphql?query=x',
                \Mockery::on(fn ($args) => isset($args['headers']['X-Signature']))
            )
            ->andReturn(['response' => ['code' => 200], 'body' => '{"data":{}}']);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{}}');

        $client = $this->make_client();

        $result = $client->get('/v1/graphql?query=x');

        $this->assertSame([], $result['data']);
    }

    public function test_injected_clock_produces_predictable_timestamp(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        $captured_args = null;

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->andReturnUsing(function ($url, $args) use (&$captured_args) {
                $captured_args = $args;
                return ['response' => ['code' => 200], 'body' => '{"data":{}}'];
            });

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{}}');

        $client = $this->make_client('https://api.test.waffo.ai', fn () => 1700000000000);

        $client->post('/v1/actions/checkout/create-session', []);

        $this->assertSame('1700000000000', $captured_args['headers']['X-Timestamp']);
    }

    public function test_is_retryable_reflects_status_code(): void
    {
        $this->assertTrue((new Waffo_Api_Exception('Server error', 500))->is_retryable());
        $this->assertTrue((new Waffo_Api_Exception('Too many requests', 429))->is_retryable());
        $this->assertFalse((new Waffo_Api_Exception('Bad request', 400))->is_retryable());
    }

    public function test_create_checkout_session_posts_expected_payload(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/actions/checkout/create-session',
                \Mockery::on(function ($args) {
                    $decoded = json_decode($args['body'], true);
                    return $decoded['productId'] === 'PROD_1'
                        && $decoded['currency'] === 'USD'
                        && $decoded['orderMerchantExternalId'] === 'wc_order_42'
                        && $args['headers']['X-Idempotency-Key'] === 'attempt-1'
                        && $decoded['successUrl'] === 'https://shop.example.com/thank-you';
                })
            )
            ->andReturn(['response' => ['code' => 200], 'body' => '{"data":{"sessionId":"cs_1","checkoutUrl":"https://pancake.waffo.ai/x","expiresAt":"2026-01-01T00:00:00Z"}}']);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{"sessionId":"cs_1","checkoutUrl":"https://pancake.waffo.ai/x","expiresAt":"2026-01-01T00:00:00Z"}}');

        $client = $this->make_client();

        $result = $client->create_checkout_session([
            'productId' => 'PROD_1',
            'currency' => 'USD',
            'orderMerchantExternalId' => 'wc_order_42',
            'successUrl' => 'https://shop.example.com/thank-you',
        ], 'attempt-1');

        $this->assertSame('https://pancake.waffo.ai/x', $result['checkoutUrl']);
    }

    public function test_create_refund_ticket_posts_expected_payload(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/actions/refund-ticket/create-ticket',
                \Mockery::on(function ($args) {
                    $decoded = json_decode($args['body'], true);
                    return $decoded['paymentId'] === 'PAY_1' && $decoded['requestedAmount']['amount'] === '10.00'
                        && !array_key_exists('refundTicketMerchantExternalId', $decoded);
                })
            )
            ->andReturn(['response' => ['code' => 200], 'body' => '{"data":{"ticket":{"id":"TKT_1","status":"processing"}}}']);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{"ticket":{"id":"TKT_1","status":"processing"}}}');

        $client = $this->make_client();

        $result = $client->create_refund_ticket('PAY_1', '10.00', 'USD', 'Customer requested refund');

        $this->assertSame('TKT_1', $result['id']);
        $this->assertSame('processing', $result['status']);
    }

    public function test_create_refund_ticket_sends_merchant_ref_when_given(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/actions/refund-ticket/create-ticket',
                \Mockery::on(function ($args) {
                    $decoded = json_decode($args['body'], true);
                    return $decoded['refundTicketMerchantExternalId'] === 'wc_42_abc'
                        && $args['headers']['X-Idempotency-Key'] === 'wc_42_abc';
                })
            )
            ->andReturn(['response' => ['code' => 200], 'body' => '{"data":{"ticket":{"id":"TKT_1","status":"processing"}}}']);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{"ticket":{"id":"TKT_1","status":"processing"}}}');

        $result = $this->make_client()->create_refund_ticket('PAY_1', '10.00', 'USD', 'reason', 'wc_42_abc');

        $this->assertSame('TKT_1', $result['id']);
    }

    public function test_find_onetime_orders_by_external_id_queries_by_store_and_ref(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('get_option')->andReturn(['environment' => 'test']);
        $body = '{"data":{"onetimeOrders":[{"id":"ORD_1","storeId":"STO_1","testMode":true,"status":"completed","orderMerchantExternalId":"42\"}_injected","payments":[{"id":"PAY_failed","status":"failed"},{"id":"PAY_ok","status":"succeeded"}]}]}}';

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/graphql',
                \Mockery::on(function ($args) {
                    $decoded = json_decode($args['body'], true);
                    // 变量化传参：query文本里不得内联任何用户可控值，storeId/ref都走variables
                    return strpos($decoded['query'], '$storeId') !== false
                        && strpos($decoded['query'], '$ref') !== false
                        && strpos($decoded['query'], '"') === false
                        && $decoded['variables'] === ['storeId' => 'STO_1', 'ref' => '42"}_injected'];
                })
            )
            ->andReturn(['response' => ['code' => 200], 'body' => $body]);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn($body);

        $client = $this->make_client();

        $result = $client->find_onetime_orders_by_external_id('STO_1', '42"}_injected');

        $this->assertSame('ORD_1', $result[0]['id']);
        $this->assertSame('completed', $result[0]['status']);
        $this->assertSame('PAY_ok', $result[0]['payments'][1]['id']);
    }

    public function test_find_onetime_orders_by_external_id_returns_empty_list_when_not_found(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('get_option')->andReturn(['environment' => 'test']);
        $body = '{"data":{"onetimeOrders":[]}}';
        \WP_Mock::userFunction('wp_remote_post')->once()->andReturn(['response' => ['code' => 200], 'body' => $body]);
        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn($body);

        $this->assertSame([], $this->make_client()->find_onetime_orders_by_external_id('STO_1', '404'));
    }

    /** @dataProvider incomplete_results */
    public function test_lookup_rejects_an_unverified_or_truncated_result(array $change, int $count): void
    {
        $order = ['id' => 'ORD_1', 'storeId' => 'STO_1', 'testMode' => true,
            'orderMerchantExternalId' => '42', 'status' => 'pending', 'payments' => []];
        $rows = array_fill(0, $count, $order);
        $rows[$count - 1] = $change + $order;
        $body = json_encode(['data' => ['onetimeOrders' => $rows]]);
        \WP_Mock::userFunction('wp_json_encode')->andReturnUsing(fn ($value) => json_encode($value));
        \WP_Mock::userFunction('get_option')->andReturn(['environment' => 'test']);
        \WP_Mock::userFunction('wp_remote_post')->once()->andReturn(['body' => $body]);
        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn($body);

        $this->expectException(Waffo_Api_Exception::class);
        $this->make_client()->find_onetime_orders_by_external_id('STO_1', '42');
    }

    public static function incomplete_results(): array
    {
        return [
            'other store' => [['storeId' => 'STO_other'], 2],
            'other environment' => [['testMode' => false], 2],
            'other order' => [['orderMerchantExternalId' => '43'], 2],
            'missing payments' => [['payments' => null], 2],
            'possibly incomplete page' => [[], 50],
        ];
    }

    public function test_find_onetime_orders_by_external_id_throws_on_graphql_errors_with_200(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        // GraphQL 语义错误通常伴随 HTTP 200，必须单独识别 errors 数组，否则会被当成"未找到"静默吞掉
        $body = '{"errors":[{"message":"Expected format: STO_xxx, got \"bad\""}],"data":null}';
        \WP_Mock::userFunction('wp_remote_post')->once()->andReturn(['response' => ['code' => 200], 'body' => $body]);
        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn($body);

        $this->expectException(Waffo_Api_Exception::class);
        $this->expectExceptionMessage('Expected format');
        $this->make_client()->find_onetime_orders_by_external_id('bad', '1');
    }

    public function test_issue_session_token_forwards_payload_and_returns_data(): void
    {
        \WP_Mock::userFunction('wp_json_encode')
            ->andReturnUsing(fn ($value) => json_encode($value));

        \WP_Mock::userFunction('wp_remote_post')
            ->once()
            ->with(
                'https://api.test.waffo.ai/v1/actions/auth/issue-session-token',
                \Mockery::on(function ($args) {
                    $decoded = json_decode($args['body'], true);
                    return $decoded['customerId'] === 'CUST_1';
                })
            )
            ->andReturn(['response' => ['code' => 200], 'body' => '{"data":{"sessionToken":"tok_1"}}']);

        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn('{"data":{"sessionToken":"tok_1"}}');

        $client = $this->make_client();

        $result = $client->issue_session_token(['customerId' => 'CUST_1']);

        $this->assertSame('tok_1', $result['sessionToken']);
    }

    private function respond(array $json): void
    {
        \WP_Mock::userFunction('wp_json_encode')->andReturnUsing('json_encode');
        \WP_Mock::userFunction('wp_remote_post')->once()->andReturn([]);
        \WP_Mock::userFunction('is_wp_error')->andReturn(false);
        \WP_Mock::userFunction('wp_remote_retrieve_response_code')->andReturn(200);
        \WP_Mock::userFunction('wp_remote_retrieve_body')->andReturn(json_encode($json));
    }

    /** @dataProvider mismatches */
    public function test_checkout_rejects_wrong_product(array $data, ?string $period): void
    {
        $this->respond(['data' => ['product' => $data]]);
        \WP_Mock::userFunction('wp_remote_retrieve_header')->andReturn('test');
        $this->expectException(Waffo_Api_Exception::class);
        $this->make_client()->verify_product('PROD_1', 'STO_1', $period, 'test');
    }

    public static function mismatches(): array
    {
        $details = ['id' => 'PROD_1', 'storeId' => 'STO_1', 'status' => 'active'];
        return [
            'wrong ID' => [['id' => 'PROD_2'] + $details, null],
            'wrong store' => [['storeId' => 'STO_2'] + $details, null],
            'inactive' => [['status' => 'inactive'] + $details, null],
            'missing product' => [[], null],
            'one-time sold as monthly' => [$details, 'monthly'],
            'annual sold as monthly' => [['billingPeriod' => 'yearly'] + $details, 'monthly'],
        ];
    }

    public function test_missing_refund_confirmation_is_not_success(): void
    {
        $this->respond(['data' => []]);
        $this->expectException(Waffo_Api_Exception::class);
        $this->make_client()->create_refund_ticket('PAY_1', '4.00', 'USD', 'Refund');
    }

    private const SUBSCRIPTION = [
        'id' => 'ORD_1', 'storeId' => 'STO_1', 'orderMerchantExternalId' => '125',
        'testMode' => true, 'currentPeriodNumber' => 2, 'currentPeriodEnd' => '2027-02-14T06:23:06.000Z',
    ];

    /** @dataProvider period_end_times */
    public function test_subscription_period_end_preserves_the_utc_second(string $end): void
    {
        $this->respond(['data' => ['subscriptionOrder' => ['currentPeriodEnd' => $end] + self::SUBSCRIPTION]]);
        self::assertSame(
            gmmktime(6, 23, 6, 2, 14, 2027),
            $this->make_client()->subscription_period_end('ORD_1', 'STO_1', '125', true, 2)
        );
    }

    public static function period_end_times(): array
    {
        return [
            'milliseconds' => ['2027-02-14T06:23:06.000Z'],
            'explicit offset' => ['2027-02-14T14:23:06+08:00'],
            'previous local day' => ['2027-02-13T22:23:06-08:00'],
        ];
    }

    /** @dataProvider invalid_periods */
    public function test_unverified_or_imprecise_period_end_is_rejected(array $changes, array $errors = []): void
    {
        $this->respond(['data' => ['subscriptionOrder' => $changes + self::SUBSCRIPTION], 'errors' => $errors]);
        $this->expectException(Waffo_Api_Exception::class);
        $this->make_client()->subscription_period_end('ORD_1', 'STO_1', '125', true, 2);
    }

    public static function invalid_periods(): array
    {
        return [
            'other order' => [['id' => 'ORD_2']],
            'other store' => [['storeId' => 'STO_2']],
            'other environment' => [['testMode' => false]],
            'other parent' => [['orderMerchantExternalId' => '124']],
            'previous period' => [['currentPeriodNumber' => 1]],
            'partial GraphQL failure' => [[], [['message' => 'Unavailable']]],
            'date only' => [['currentPeriodEnd' => '2027-02-14']],
            'missing' => [['currentPeriodEnd' => null]],
            'unknown zone' => [['currentPeriodEnd' => '2027-02-14T06:23:06']],
            'invalid date' => [['currentPeriodEnd' => '2027-02-30T06:23:06.000Z']],
        ];
    }

    public function test_wrong_subscription_cannot_confirm_cancellation(): void
    {
        $this->respond(['data' => ['orderId' => 'ORD_other', 'status' => 'canceling']]);
        $this->expectException(Waffo_Api_Exception::class);
        $this->make_client()->cancel_subscription('ORD_1');
    }
}
