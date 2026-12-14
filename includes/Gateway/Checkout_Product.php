<?php
namespace WaffoPancake\Gateway;

/** A Pancake session has one product and one server-calculated total. */
final class Checkout_Product
{
    private function __construct(public readonly string $id)
    {
    }

    public static function from_order(\WC_Order $order): self|\WP_Error
    {
        $items = $order->get_items();
        return self::resolve(count($items), count($items) === 1 ? reset($items)->get_product() : null);
    }

    public static function cart_message(): string
    {
        $items = WC()->cart ? WC()->cart->get_cart() : [];
        if (!$items) {
            return '';
        }

        $result = self::resolve(count($items), reset($items)['data'] ?? null);
        return $result instanceof \WP_Error ? $result->get_error_message() : '';
    }

    public static function resolve(int $lines, $product): self|\WP_Error
    {
        if ($lines !== 1) {
            return new \WP_Error('waffo_cart_size', __(
                'Waffo Pancake accepts one product per order. Check out each product separately or choose another payment method.',
                'waffo-pancake-for-woocommerce'
            ));
        }

        if (!$product || !$product->is_type('simple')) {
            return new \WP_Error('waffo_product_type', __(
                'Waffo Pancake cannot process this product type. Choose another payment method or contact the store.',
                'waffo-pancake-for-woocommerce'
            ));
        }

        $id = trim((string) $product->get_meta('_waffo_product_id'));
        if (!preg_match('/^PROD_[a-zA-Z0-9]+$/D', $id)) {
            return new \WP_Error('waffo_product_unlinked', __(
                'This product is not set up for Waffo Pancake. Choose another payment method or contact the store.',
                'waffo-pancake-for-woocommerce'
            ));
        }

        return new self($id);
    }
}
