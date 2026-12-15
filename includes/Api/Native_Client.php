<?php
namespace WaffoPancake\Api;

use WaffoPancake\Waffo_Settings as Settings;

/** Pancake contract for a single merchant and environment. */
final class Native_Client
{
    public const CHECKOUT_HOST = 'pancake.waffo.ai';

    private Waffo_Api_Client $api;
    private string $store;
    private string $mode;

    public function __construct()
    {
        $this->store = Settings::store_id();
        $this->mode = Settings::environment();
        $this->api = Settings::make_api_client();
    }

    private function query(string $query, array $variables): array
    {
        $result = $this->api->post('/v1/graphql', compact('query', 'variables'), null, $this->mode);
        if (!empty($result['errors']) || !is_array($result['data'] ?? null)) {
            throw new Waffo_Api_Exception('Could not verify subscription details.');
        }
        return $result['data'];
    }

    public function verify_store(): void
    {
        $data = $this->query('query VerifyStore($id:String!){ store(id:$id){ id } }', ['id'=>$this->store]);
        if (!$this->store || ($data['store']['id'] ?? '') !== $this->store) {
            throw new Waffo_Api_Exception('Invalid subscription store.');
        }
    }

    public function create(array $offer, string $name, string $operation): string
    {
        $this->verify_store();
        $price = ['amount'=>$offer['price'], 'taxCategory'=>$offer['tax'], 'taxIncluded'=>true];
        $metadata = ['wooOffer'=>$operation];
        if ($offer['days']) {
            $metadata['trialDays'] = $offer['days'];
            if ($offer['trial'] > 0) {
                $price['trialAmount'] = $offer['trial'];
            }
        }
        $result = $this->api->post('/v1/actions/subscription-product/create-product', [
            'storeId'=>$this->store, 'name'=>wp_html_excerpt($name, 64, ''),
            'billingPeriod'=>$offer['period'], 'prices'=>[$offer['currency']=>$price], 'metadata'=>$metadata,
        ], $operation, $this->mode);
        $id = $result['data']['product']['id'] ?? '';
        if (!preg_match('/^PROD_[a-zA-Z0-9]+$/D', $id)) {
            throw new Waffo_Api_Exception('Subscription product creation was not confirmed.');
        }
        return $id;
    }

    public function verify_offer(string $id, array $offer, string $operation): void
    {
        $row = $this->query('query Offer($id:String!){ subscriptionProduct(id:$id) {
            id storeId status billingPeriod metadata prices {currency priceInfo {amount trialAmount taxCategory}}
        }}', ['id'=>$id])['subscriptionProduct'] ?? [];
        $meta = self::metadata($row);
        $price = array_column($row['prices'] ?? [], 'priceInfo', 'currency')[$offer['currency']] ?? [];
        if (($row['id'] ?? '') !== $id || $row['storeId'] !== $this->store || $row['status'] !== 'active'
            || $row['billingPeriod'] !== $offer['period'] || ($meta['wooOffer'] ?? '') !== $operation
            || (int) ($meta['trialDays'] ?? 0) !== $offer['days'] || ($price['amount'] ?? null) != $offer['price']
            || ($price['trialAmount'] ?? 0) != $offer['trial'] || ($price['taxCategory'] ?? '') !== $offer['tax']) {
            throw new Waffo_Api_Exception('Review the linked Pancake product and price.', 200, 'product_mismatch');
        }
    }

    private static function metadata(array $row): array
    {
        $m = $row['metadata'] ?? [];
        return is_string($m) ? (array) json_decode($m, true) : (array) $m;
    }

    public function checkout(array $payload, string $key): array
    {
        $session = $this->api->create_checkout_session($payload, $key, $this->mode);
        $url = $session['checkoutUrl'] ?? '';
        if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https'
            || wp_parse_url($url, PHP_URL_HOST) !== self::CHECKOUT_HOST || str_contains($url, '#')) {
            throw new Waffo_Api_Exception('Invalid Pancake checkout response.');
        }
        return $session;
    }

    public function redirect(string $url, string $identity): string
    {
        if (wp_parse_url($url, PHP_URL_HOST) !== self::CHECKOUT_HOST || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new Waffo_Api_Exception('Invalid checkout host.');
        }
        $result = $this->api->issue_session_token(['storeId'=>$this->store,'buyerIdentity'=>$identity], $this->mode);
        $token = $result['token'] ?? '';
        if (!$token) {
            throw new Waffo_Api_Exception('Could not authenticate subscriber.');
        }
        return ($this->mode === 'test' ? add_query_arg('test', 'true', $url) : $url) . '#token=' . rawurlencode($token);
    }

    public function cancel(string $id): string
    {
        $this->verify_store();
        return $this->api->cancel_subscription($id, $this->mode);
    }

    public function lookup(string $ref, string $reference, string $remote): ?array
    {
        $data = $this->query('query Membership($store:String!,$ref:String!) {
            subscriptionOrders(storeId:$store,limit:50,filter:{orderMerchantExternalId:{eq:$ref}}) {
                id storeId orderMerchantExternalId metadata testMode status currency billingPeriod
                changeOriginOrderId supersededByOrderId currentPeriodNumber currentPeriodEnd isInTrial
                subscriptionProduct {id} priceSnapshot {currency regularPhase {listTotal total}}
                payments {id status periodNumber isFullyRefunded testMode orderId
                    pspAmountDetails {currency amount}
                    snapshotAmountDetails {currency listTotal discountAmount total phase}
                    refunds {id status amount {display} refundTicketMerchantExternalId}
                }
            }
        }', ['store'=>$this->store, 'ref'=>$ref]);
        $rows = $data['subscriptionOrders'] ?? null;
        if (!is_array($rows) || count($rows) >= 50) {
            throw new Waffo_Api_Exception('Incomplete subscription search.');
        }
        $matches = [];
        foreach ($rows as $row) {
            if (($row['storeId'] ?? '') !== $this->store || ($row['testMode'] ?? null) !== ($this->mode === 'test')
                || ($row['orderMerchantExternalId'] ?? '') !== $ref
                || (self::metadata($row)['wooCheckout'] ?? '') !== $reference) {
                continue;
            }
            if ($row['id'] !== $remote && in_array($row['status'], ['closed','canceled'], true)
                && !array_filter($row['payments'], static fn($p)=>$p['status']==='succeeded')) {
                continue;
            }
            $matches[] = $row;
        }
        if (count($matches)>1 || ($remote && ($matches[0]['id'] ?? '') !== $remote)) {
            throw new Waffo_Api_Exception('Ambiguous or missing subscription. Review Pancake orders.');
        }
        if (!$matches) {
            return null;
        }
        $row = $matches[0];
        $row['end'] = empty($row['currentPeriodEnd']) ? 0 : Waffo_Api_Client::period_end($row['currentPeriodEnd']);
        return $row;
    }
}
