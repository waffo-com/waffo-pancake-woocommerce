<?php
namespace WaffoPancake\Api;

/** Manage only the HTTP destination selected by the gateway. Never request webhook secrets. */
final class Webhook_Client
{
    public function __construct(
        private readonly Waffo_Api_Client $api,
        private readonly string $store,
        private readonly string $mode
    ) {
    }

    public function all(): array
    {
        $result = $this->api->post('/v1/graphql', [
            'query' => 'query StoreWebhooks($storeId: String!) { store(id: $storeId) {'
                . ' id storeWebhooks { id channel url events testMode } } }',
            'variables' => ['storeId' => $this->store],
        ], null, $this->mode);
        $store = $result['data']['store'] ?? null;
        $hooks = $store['storeWebhooks'] ?? null;
        if (!empty($result['errors']) || ($store['id'] ?? null) !== $this->store
            || !is_array($hooks) || !array_is_list($hooks)) {
            throw new Waffo_Api_Exception('Cannot verify the store webhook list.', 200);
        }
        foreach ($hooks as $hook) {
            if (!self::valid($hook)) {
                throw new Waffo_Api_Exception('Incomplete webhook record.', 200);
            }
        }
        return $hooks;
    }

    public function save(string $url, array $events, ?string $id, string $operation): void
    {
        $test = $this->mode === 'test';
        $path = $id === null ? '/v1/actions/store/add-webhook' : '/v1/actions/store/update-webhook';
        $body = $id === null
            ? ['storeId' => $this->store, 'channel' => 'http', 'url' => $url, 'testMode' => $test, 'events' => $events]
            : ['id' => $id, 'events' => $events];
        $key = hash('sha256', $operation . $path . wp_json_encode($body));
        $result = $this->api->post($path, $body, $key, $this->mode);
        $hook = $result['data']['webhook'] ?? null;
        if (!empty($result['errors']) || !self::valid($hook) || $hook['testMode'] !== $test
            || $hook['channel'] !== 'http' || $hook['url'] !== $url || ($id !== null && $hook['id'] !== $id)
            || array_diff($events, $hook['events'])) {
            throw new Waffo_Api_Exception('Webhook change not confirmed.', 200, 'unconfirmed');
        }
    }

    private static function valid(mixed $hook): bool
    {
        return is_array($hook) && is_string($hook['id'] ?? null) && $hook['id'] !== ''
            && is_string($hook['channel'] ?? null) && is_string($hook['url'] ?? null) && $hook['url'] !== ''
            && is_bool($hook['testMode'] ?? null) && is_array($hook['events'] ?? null)
            && array_is_list($hook['events']) && array_filter($hook['events'], 'is_string') === $hook['events'];
    }
}
