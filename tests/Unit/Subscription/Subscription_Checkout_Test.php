<?php
namespace WaffoPancake\Tests\Unit\Subscription;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Subscription\Subscription_Checkout;

final class Subscription_Checkout_Test extends TestCase
{
    /** @dataProvider plans */
    public function test_allowed_intervals(string $unit, int $interval, ?string $expected): void
    {
        self::assertSame($expected, Subscription_Checkout::period($unit, $interval));
    }

    public static function plans(): array
    {
        return [
            ['week', 1, 'weekly'],
            ['month', 1, 'monthly'],
            ['month', 3, 'quarterly'],
            ['year', 1, 'yearly'],
            ['month', 2, null],
            ['day', 1, null],
            ['week', 0, null],
        ];
    }

    public function test_no_features_without_the_extension(): void
    {
        self::assertFalse(Subscription_Checkout::enabled());
        self::assertSame([], Subscription_Checkout::features());
    }
}
