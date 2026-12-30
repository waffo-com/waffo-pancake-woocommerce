<?php
namespace WaffoPancake\Api;

use WaffoPancake\Signing\Waffo_Signer;

class Waffo_Api_Client
{
    private const ORDER_PAGE_SIZE = 50;

    private Waffo_Signer $signer;
    private string $merchant_id;
    private string $base_url;
    /** @var callable */
    private $clock;

    public function __construct(Waffo_Signer $signer, string $merchant_id, string $base_url, ?callable $clock = null)
    {
        $this->signer = $signer;
        $this->merchant_id = $merchant_id;
        $this->base_url = rtrim($base_url, '/');
        $this->clock = $clock ?? fn () => (int) round(microtime(true) * 1000);
    }

    public function post(string $path, array $body, ?string $idempotency_key = null, ?string $expected_mode = null): array
    {
        $body_json = wp_json_encode($body);

        $headers = $this->signed_headers('POST', $path, $body_json);
        if ($idempotency_key !== null) {
            $headers['X-Idempotency-Key'] = $idempotency_key;
        }
        return $this->request('POST', $path, $body_json, [
            'method'  => 'POST',
            'headers' => $headers,
            'body'    => $body_json,
            'timeout' => 15,
        ] + ($expected_mode !== null ? ['redirection' => 0] : []), $expected_mode);
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path, '', [
            'headers' => $this->signed_headers('GET', $path, ''),
            'timeout' => 15,
        ]);
    }

    /**
     * 创建收银台checkout session，供process_payment真实实现调用以获取跳转用的hosted URL。
     */
    public function create_checkout_session(array $payload, string $attempt, ?string $mode = null): array
    {
        $response = $this->post('/v1/actions/checkout/create-session', $payload, $attempt, $mode);
        $session = $response['data'] ?? null;
        if (empty($session['sessionId']) || empty($session['checkoutUrl'])) {
            throw new Waffo_Api_Exception('Missing Waffo checkout session.');
        }
        return $session;
    }

    /** Prevent a mismatched product ID from turning a one-time purchase into recurring billing. */
    public function verify_product(string $id, string $store, ?string $period, string $mode): void
    {
        $selection = $period === null
            ? 'onetimeProduct(id: $id) { id storeId status }'
            : 'subscriptionProduct(id: $id) { id storeId status billingPeriod }';
        $result = $this->post('/v1/graphql', [
            'query'     => 'query CheckoutProduct($id: String!) { product: ' . $selection . ' }',
            'variables' => ['id' => $id],
        ], null, $mode);
        $product = $result['data']['product'] ?? [];
        if (!empty($result['errors']) || $store === '' || ($product['storeId'] ?? '') !== $store
            || ($product['id'] ?? '') !== $id || ($product['status'] ?? '') !== 'active'
            || ($product['billingPeriod'] ?? null) !== $period
        ) {
            throw new Waffo_Api_Exception('Check the linked product, store, product type and billing period.', 200, 'product_mismatch');
        }
    }

    /** Webhooks carry a calendar date. Only the order API supplies the paid-through instant. */
    public function subscription_period_end(
        string $id,
        string $store,
        string $external_id,
        bool $test_mode,
        ?int $period
    ): int {
        $order = $this->subscription_order($id, $store, $external_id, $test_mode);
        if ($period !== null && ($order['currentPeriodNumber'] ?? 0) < $period) {
            throw new Waffo_Api_Exception('The subscription period is not available yet.');
        }

        return self::period_end($order['currentPeriodEnd'] ?? null);
    }

    public static function period_end(?string $value): int
    {
        if (is_string($value)) {
            foreach ([\DateTimeInterface::RFC3339_EXTENDED, \DateTimeInterface::RFC3339] as $format) {
                $date = \DateTimeImmutable::createFromFormat($format, $value);
                $errors = \DateTimeImmutable::getLastErrors();
                if ($date && empty($errors['warning_count']) && empty($errors['error_count'])) {
                    return $date->getTimestamp();
                }
            }
        }
        throw new Waffo_Api_Exception('Missing or invalid subscription period end.');
    }

    public function subscription_order(string $id, string $store, string $external_id, bool $test_mode): array
    {
        $result = $this->post('/v1/graphql', [
            'query' => 'query SubscriptionPeriod($id: String!) { subscriptionOrder(id: $id) {'
                . ' id storeId orderMerchantExternalId status testMode currentPeriodNumber currentPeriodEnd cancelEffectiveMode } }',
            'variables' => ['id' => $id],
        ]);
        $order = $result['data']['subscriptionOrder'] ?? [];
        if (!empty($result['errors']) || $store === '' || ($order['id'] ?? null) !== $id
            || ($order['storeId'] ?? null) !== $store || ($order['testMode'] ?? null) !== $test_mode
            || ($order['orderMerchantExternalId'] ?? null) !== $external_id) {
            throw new Waffo_Api_Exception('Could not verify the subscription order.');
        }
        return $order;
    }

    public function cancel_subscription(string $id, ?string $mode = null): string
    {
        $result = $this->post('/v1/actions/subscription-order/cancel-order', ['orderId' => $id], null, $mode);
        if (($result['data']['orderId'] ?? '') !== $id
            || !in_array($result['data']['status'] ?? null, ['canceling', 'canceled', 'closed'], true)) {
            throw new Waffo_Api_Exception('Pancake did not confirm cancellation.');
        }
        return $result['data']['status'];
    }

    public function issue_session_token(array $payload, ?string $mode = null): array
    {
        $response = $this->post('/v1/actions/auth/issue-session-token', $payload, null, $mode);
        return $response['data'];
    }

    public function verify_store(string $store, string $mode): void
    {
        $result = $this->post('/v1/graphql', [
            'query'=>'query VerifyStore($id:String!){store(id:$id){id}}',
            'variables'=>['id'=>$store],
        ], null, $mode);
        if (!$store || !empty($result['errors']) || ($result['data']['store']['id'] ?? '') !== $store) {
            throw new Waffo_Api_Exception('Cannot verify the configured store.');
        }
    }

    public function refund_status(string $reference, string $payment, string $amount, string $currency, string $mode): ?string
    {
        $result = $this->post('/v1/graphql', [
            'query' => 'query RefundStatus($reference:String!, $payment:String!) {
                refundTickets(limit:2, filter:{refundTicketMerchantExternalId:{eq:$reference}, subjectId:{eq:$payment}}) {
                    status subjectId refundTicketMerchantExternalId versionData {requestedAmount {amount currency}}
                }
            }',
            'variables' => compact('reference', 'payment'),
        ], null, $mode);
        $rows = $result['data']['refundTickets'] ?? null;
        if (!empty($result['errors']) || !is_array($rows) || count($rows) > 1) {
            throw new Waffo_Api_Exception('Cannot identify a unique refund ticket.');
        }
        if (!$rows) {
            return null;
        }
        $ticket = $rows[0];
        $requested = $ticket['versionData']['requestedAmount'] ?? [];
        if (($ticket['subjectId'] ?? '') !== $payment || ($ticket['refundTicketMerchantExternalId'] ?? '') !== $reference
            || ($requested['currency'] ?? '') !== $currency
            || \WaffoPancake\Money\Waffo_Money::exact((string) ($requested['amount'] ?? ''), $currency) !== $amount) {
            throw new Waffo_Api_Exception('Refund does not match the original payment.');
        }
        return $ticket['status'] ?? '';
    }

    public function completed_refund(string $id, string $mode): array
    {
        $result = $this->post('/v1/graphql', [
            'query' => 'query CompletedRefund($id:String!) { refund(id:$id) {
                id status paymentId orderMerchantExternalId refundTicketMerchantExternalId pspAmountDetails { amount currency }
            } }',
            'variables' => ['id'=>$id],
        ], null, $mode);
        $refund = $result['data']['refund'] ?? [];
        if (!empty($result['errors']) || ($refund['id'] ?? '') !== $id || ($refund['status'] ?? '') !== 'succeeded') {
            throw new Waffo_Api_Exception('Pancake has not confirmed this refund yet.');
        }
        return $refund;
    }

    public function create_refund_ticket(string $payment_id, string $amount, string $currency, string $reason, ?string $merchant_ref = null, ?string $mode = null): array
    {
        $payload = [
            'paymentId' => $payment_id,
            'requestedAmount' => ['amount' => $amount, 'currency' => $currency],
            'reason' => $reason,
        ];
        if ($merchant_ref !== null && $merchant_ref !== '') {
            $payload['refundTicketMerchantExternalId'] = $merchant_ref;
        }

        $response = $this->post('/v1/actions/refund-ticket/create-ticket', $payload, $merchant_ref, $mode);

        $ticket = $response['data']['ticket'] ?? null;
        if (empty($ticket['id']) || empty($ticket['status'])) {
            throw new Waffo_Api_Exception('Refund confirmation is missing. Check the Waffo Dashboard before retrying.');
        }

        return $ticket;
    }

    /**
     * 按商户侧订单号（我们传给create-session的orderMerchantExternalId，即WC订单ID）反查
     * Waffo一次性订单，供WP-Cron兜底轮询调用。
     *
     * 为什么不用 onetimeOrder(id)：create-session 只返回 sessionId/checkoutUrl/expiresAt，
     * 插件在下单时拿不到 Waffo 订单ID（ORD_xxx），只能凭 orderMerchantExternalId 反查；
     * 而 onetimeOrders 列表查询要求 storeId，所以网关设置里需要商户填写 Store ID。
     *
     * 使用GraphQL variables参数化传参，避免订单号里的特殊字符破坏query语法或引入注入风险。
     * 返回同一次结账关联的所有候选订单，买家返回收银台重试时可能有多笔。
     *
     * @return list<array>
     */
    public function find_onetime_orders_by_external_id(string $store_id, string $external_id): array
    {
        $query = 'query FindOrderByRef($storeId: String!, $ref: String!) {'
            . ' onetimeOrders(storeId: $storeId, limit: ' . self::ORDER_PAGE_SIZE . ', filter: { orderMerchantExternalId: { eq: $ref } }) {'
            . ' id storeId testMode status currency orderMerchantExternalId metadata'
            . ' payments { id status pspAmountDetails { currency amount } } } }';

        $response = $this->post('/v1/graphql', [
            'query'     => $query,
            'variables' => ['storeId' => $store_id, 'ref' => $external_id],
        ]);

        if (!empty($response['errors'])) {
            $message = $response['errors'][0]['message'] ?? 'GraphQL query failed';
            throw new Waffo_Api_Exception(esc_html($message), 200);
        }

        $orders = $response['data']['onetimeOrders'] ?? null;
        // A full page may hide another successful charge.
        if (!is_array($orders) || !array_is_list($orders) || count($orders) >= self::ORDER_PAGE_SIZE) {
            throw new Waffo_Api_Exception('Incomplete one-time order lookup.', 200);
        }
        $test = \WaffoPancake\Waffo_Settings::environment() === 'test';
        foreach ($orders as $i => $order) {
            if (($order['storeId'] ?? null) !== $store_id || ($order['orderMerchantExternalId'] ?? null) !== $external_id
                || ($order['testMode'] ?? null) !== $test || !is_array($order['payments'] ?? null)) {
                throw new Waffo_Api_Exception('Unrelated or incomplete one-time order.', 200);
            }
            $metadata = $order['metadata'] ?? [];
            $orders[$i]['metadata'] = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        }
        return $orders;
    }

    private function signed_headers(string $method, string $path, string $body): array
    {
        $timestamp_ms = ($this->clock)();

        return [
            'Content-Type'  => 'application/json',
            'X-Merchant-Id' => $this->merchant_id,
            'X-Timestamp'   => (string) $timestamp_ms,
            'X-Signature'   => $this->signer->sign($method, $path, $timestamp_ms, $body),
        ];
    }

    private function request(string $method, string $path, string $body, array $args, ?string $expected_mode = null): array
    {
        $url = $this->base_url . $path;

        $response = $method === 'GET' ? wp_remote_get($url, $args) : wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            throw new Waffo_Api_Exception(esc_html($response->get_error_message()));
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $decoded = json_decode($raw_body, true);

        if (!is_array($decoded)) {
            throw new Waffo_Api_Exception('Malformed JSON response from Waffo API', (int) $status_code);
        }

        if ($status_code >= 400) {
            $first_error = $decoded['errors'][0] ?? null;
            $message = $first_error['message'] ?? ('Waffo API request failed with status ' . $status_code);
            $error_code = $first_error['code'] ?? null;

            // 调用方捕获此异常时，记录日志请脱敏请求/响应体中的支付凭证等敏感字段，避免泄漏到日志系统。
            throw new Waffo_Api_Exception(esc_html($message), (int) $status_code, $error_code === null ? null : esc_html((string) $error_code));
        }

        if ($expected_mode !== null && wp_remote_retrieve_header($response, 'x-waffo-environment') !== $expected_mode) {
            throw new Waffo_Api_Exception('Unverified API environment.', (int) $status_code, 'environment_mismatch');
        }

        return $decoded;
    }
}
