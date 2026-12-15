<?php
namespace WaffoPancake\Gateway;

use WaffoPancake\Subscription\Subscription_Checkout;
use WaffoPancake\Native\Offer;
use WaffoPancake\Native\Records;
use WaffoPancake\Native\Checkout;

/** A Pancake session has one product and one server-calculated total. */
final class Checkout_Product
{
    private function __construct(public readonly string $id, public readonly ?string $period, public readonly bool $native = false)
    {
    }

    public static function from_order(\WC_Order $order): self|\WP_Error
    {
        if ($order->get_items('shipping') || $order->get_shipping_total() != 0) {
            return self::shipping_error();
        }
        $items = $order->get_items();
        $item = count($items) === 1 ? reset($items) : null;
        return self::resolve(count($items), $item?->get_product(), (int) $item?->get_quantity());
    }

    public static function native_cart(): bool
    {
        foreach (WC()->cart ? WC()->cart->get_cart() : [] as $item) {
            if (Offer::read($item['data'])) {
                return true;
            }
        }
        return false;
    }

    private static function shipping_error(): \WP_Error
    {
        return new \WP_Error('waffo_shipping', __(
            'Waffo Pancake only accepts digital products without shipping. Choose another payment method.',
            'waffo-pancake-for-woocommerce'
        ));
    }

    public static function cart_message(): string
    {
        $items = WC()->cart ? WC()->cart->get_cart() : [];
        if (!$items) {
            return '';
        }

        if (self::native_cart()) {
            if (count($items) !== 1) {
                return __('Check out the subscription separately. Remove the other products from your cart first.', 'waffo-pancake-for-woocommerce');
            }
            if (WC()->cart->get_applied_coupons()) {
                return __('Remove WooCommerce coupons. Use a Pancake code on the hosted checkout.', 'waffo-pancake-for-woocommerce');
            }
        }
        $item = reset($items);
        $result = self::resolve(count($items), $item['data'], (int) $item['quantity']);
        if ($result instanceof \WP_Error) {
            return $result->get_error_message();
        }
        if ($result->native && !Records::eligibility(Offer::read($item['data']), get_current_user_id())['available']) {
            return __('You already have a subscription or an unfinished checkout for this plan. Go to My Account to manage it.', 'waffo-pancake-for-woocommerce');
        }
        return '';
    }

    public static function resolve(int $lines, $product, int $quantity): self|\WP_Error
    {
        if ($lines !== 1) {
            return new \WP_Error('waffo_cart_size', __(
                'Waffo Pancake accepts one product per order. Check out each product separately or choose another payment method.',
                'waffo-pancake-for-woocommerce'
            ));
        }

        if (!$product || !$product->is_type(['simple', 'subscription'])) {
            return new \WP_Error('waffo_product_type', __(
                'Waffo Pancake cannot process this product type. Choose another payment method or contact the store.',
                'waffo-pancake-for-woocommerce'
            ));
        }

        if ($product->needs_shipping()) {
            return self::shipping_error();
        }
        $offer = Offer::read($product);
        if ($offer) {
            if (!is_user_logged_in()) {
                return new \WP_Error('waffo_login', __('Sign in before subscribing.', 'waffo-pancake-for-woocommerce'));
            }
            if ($quantity !== 1 || !Offer::eligible($product, $offer) || !Checkout::ready()) {
                return new \WP_Error('waffo_plan', __('Choose one available subscription. If it is unavailable, contact the store.', 'waffo-pancake-for-woocommerce'));
            }
            return new self('', $offer['period'], true);
        }
        $id = trim((string) $product->get_meta('_waffo_product_id'));
        if (!preg_match('/^PROD_[a-zA-Z0-9]+$/D', $id)) {
            return new \WP_Error('waffo_product_unlinked', __(
                'This product is not set up for Waffo Pancake. Choose another payment method or contact the store.',
                'waffo-pancake-for-woocommerce'
            ));
        }

        $period = $product->is_type('subscription') ? Subscription_Checkout::product_period($product, $quantity) : null;
        return $period instanceof \WP_Error ? $period : new self($id, $period);
    }
}
