<?php
namespace WaffoPancake\Tests\Unit\Webhook;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Webhook\Webhook_Registration as Registration;

final class Webhook_Registration_Test extends TestCase
{
    private const URL = 'https://shop.example/wordpress/wp-json/waffo-pancake/v1/webhook';

    protected function setUp(): void
    {
        \WP_Mock::setUp();
        \WP_Mock::userFunction('wp_parse_url')->andReturnUsing('parse_url');
    }

    protected function tearDown(): void
    {
        \WP_Mock::tearDown();
    }

    private function hook(array $events, array $override = []): array
    {
        return $override + ['id' => 'primary', 'url' => self::URL, 'events' => $events, 'channel' => 'http', 'testMode' => true];
    }

    private function plan(array $hooks, bool $create = false): array
    {
        return Registration::plan($hooks, self::URL, true, Registration::events(false), $create);
    }

    public function test_subscription_opt_in_extends_one_time_events(): void
    {
        $this->assertSame(['order.completed', 'checkout.expired', 'refund.succeeded', 'refund.failed'], Registration::events(false));
        $events = Registration::events(true);
        $this->assertCount(12, array_unique($events));
        $this->assertContains('subscription.payment_succeeded', $events);
        $this->assertContains('subscription.canceled', $events);
        $this->assertSame([], array_diff(Registration::events(false), $events));
    }

    public function test_upgrade_only_appends_missing_events_and_keeps_the_saved_url(): void
    {
        $url = str_replace('shop.example', 'SHOP.Example:443', self::URL) . '/';
        $old = $this->hook(['order.completed', 'chargeback.filed', 'refund.failed', 'refund.succeeded'], ['url' => $url]);
        $this->assertSame(['status' => 'write', 'id' => 'primary', 'url' => $url,
            'events' => array_merge($old['events'], ['checkout.expired'])], $this->plan([$old]));
    }

    public function test_foreign_destinations_are_never_repurposed(): void
    {
        foreach ([
            ['url' => self::URL . '?tenant=other'], ['url' => str_replace('/wordpress/', '/', self::URL)],
            ['url' => 'https://other.example/hook'], ['channel' => 'slack'], ['testMode' => false],
        ] as $override) {
            $hook = $this->hook(['order.completed'], $override);
            $this->assertSame('unmatched', $this->plan([$hook])['status']);
            $this->assertNull($this->plan([$hook], true)['id']);
        }
    }

    public function test_empty_or_ambiguous_subscriptions_are_preserved(): void
    {
        $this->assertSame('manual', $this->plan([$this->hook([])], true)['status']);
        $a = $this->hook(['order.completed', 'checkout.expired']);
        $b = $this->hook(['refund.succeeded'], ['id' => 'second']);
        $this->assertSame('manual', $this->plan([$a, $b], true)['status']);
        $b['events'][] = 'refund.failed';
        $this->assertSame('ready', $this->plan([$a, $b], true)['status']);
    }

    public function test_plain_permalinks_use_the_actual_site_and_rest_route(): void
    {
        $route = '/waffo-pancake/v1/webhook';
        $url = 'https://shop.example/blog/?rest_route=';
        $hook = $this->hook(Registration::events(true), ['url' => $url . rawurlencode($route)]);
        $plan = Registration::plan([$hook], $url . $route, true, Registration::events(false), false);
        $this->assertSame(['status' => 'ready'], $plan);
    }
}
