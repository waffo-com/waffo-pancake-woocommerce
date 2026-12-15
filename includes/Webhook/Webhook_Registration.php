<?php
namespace WaffoPancake\Webhook;

use WaffoPancake\Order\Order_Status_Mapper;

/** Decide which events are missing without touching another site's destination. */
final class Webhook_Registration
{
    public static function events(bool $subscriptions): array
    {
        $events = ['order.completed', 'checkout.expired', 'refund.succeeded', 'refund.failed'];
        return $subscriptions
            ? array_merge($events, ['subscription.payment_succeeded'], Order_Status_Mapper::subscription_events())
            : $events;
    }

    public static function plan(array $hooks, string $url, bool $test, array $events, bool $allow_create): array
    {
        $matches = [];
        $missing = $events;
        foreach ($hooks as $hook) {
            if ($hook['channel'] !== 'http' || $hook['testMode'] !== $test
                || self::destination($hook['url']) !== self::destination($url)) {
                continue;
            }
            $matches[] = $hook;
            $missing = array_diff($missing, $hook['events']);
        }
        if (!$missing) {
            return ['status' => 'ready'];
        }
        if (!$matches) {
            return $allow_create
                ? ['status' => 'write', 'id' => null, 'url' => $url, 'events' => $events]
                : ['status' => 'unmatched'];
        }
        // Empty subscriptions explicitly pause delivery. Do not wake them or guess between duplicates.
        if (count($matches) !== 1 || !$matches[0]['events']) {
            return ['status' => 'manual'];
        }
        $hook = $matches[0];
        return [
            'status' => 'write', 'id' => $hook['id'], 'url' => $hook['url'],
            'events' => array_merge($hook['events'], array_values($missing)),
        ];
    }

    private static function destination(string $url): string
    {
        $parts = wp_parse_url($url);
        if (!$parts || !isset($parts['host']) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        $port = $parts['port'] ?? 443;
        $path = rtrim($parts['path'] ?? '', '/');
        $query = $parts['query'] ?? '';
        if (str_starts_with($query, 'rest_route=') && !str_contains($query, '&')) {
            $query = rtrim(rawurldecode($query), '/');
        }
        return strtolower($parts['host']) . ':' . $port . $path . '?' . $query;
    }
}
