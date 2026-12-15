<?php
namespace WaffoPancake\Tests\Unit\Gateway;

use PHPUnit\Framework\TestCase;
use WaffoPancake\Gateway\Checkout_Product;

final class Checkout_Product_Test extends TestCase
{
    protected function setUp(): void
    {
        \WP_Mock::setUp();
        \WP_Mock::userFunction('__')->andReturnUsing(static fn ($text) => $text);
    }

    protected function tearDown(): void
    {
        \WP_Mock::tearDown();
    }

    private function product(string $type, string $id): object
    {
        return new class ($type, $id) {
            public function __construct(private string $type, private string $id) {}
            public function needs_shipping(): bool { return false; }
            public function is_type($type): bool { return in_array($this->type, (array) $type, true); }
            public function get_meta(string $key): string { return $key === '_waffo_product_id' ? $this->id : ''; }
        };
    }

    public function test_single_linked_simple_product(): void
    {
        $product = $this->product('simple', ' PROD_123 ');
        self::assertSame('PROD_123', Checkout_Product::resolve(1, $product, 2)->id);
    }

    /** @dataProvider invalid_carts */
    public function test_invalid_cart_has_buyer_message(int $count, string $type, string $id, string $expected): void
    {
        $result = Checkout_Product::resolve($count, $type === '' ? null : $this->product($type, $id), 1);
        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame($expected, $result->get_error_code());
        self::assertNotSame('', $result->get_error_message());
    }

    public static function invalid_carts(): array
    {
        return [
            [0, '', '', 'waffo_cart_size'],
            [2, 'simple', 'PROD_123', 'waffo_cart_size'],
            [2, 'simple', '', 'waffo_cart_size'],
            [1, '', '', 'waffo_product_type'],
            [1, 'variation', 'PROD_123', 'waffo_product_type'],
            [1, 'variable', 'PROD_123', 'waffo_product_type'],
            [1, 'simple', '', 'waffo_product_unlinked'],
            [1, 'simple', 'STO_incorrect', 'waffo_product_unlinked'],
        ];
    }
}
