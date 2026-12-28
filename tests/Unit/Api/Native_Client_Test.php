<?php
namespace WaffoPancake\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Api\Native_Client;

final class Native_Client_Test extends TestCase
{
    protected function setUp(): void
    {
        \WP_Mock::setUp();
        \WP_Mock::userFunction('wp_parse_url')->andReturnUsing('parse_url');
    }

    protected function tearDown(): void
    {
        \WP_Mock::tearDown();
    }

    public function test_accepts_current_and_new_checkout_hosts(): void
    {
        self::assertTrue(Native_Client::is_checkout_url('https://pancake.waffo.ai/store/qa'));
        self::assertTrue(Native_Client::is_checkout_url('https://checkout.waffo.ai/store/qa?test=true'));
        self::assertTrue(Native_Client::is_checkout_url('https://checkout-sandbox.waffo.ai/store/qa'));
    }

    public function test_rejects_other_hosts_and_plain_http(): void
    {
        foreach ([
            'http://checkout.waffo.ai/store/qa',
            'https://checkout.waffo.ai.example.com/store/qa',
            'https://checkout-sandbox.waffo.ai.example.com/store/qa',
            'https://evil.example/checkout.waffo.ai',
            'https://waffo.ai/store/qa',
            '',
        ] as $url) {
            self::assertFalse(Native_Client::is_checkout_url($url), $url);
        }
    }
}
