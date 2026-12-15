<?php
namespace WaffoPancake\Native;

use WaffoPancake\Gateway\Checkout_Product;
use WaffoPancake\Waffo_Settings as Settings;

final class Guards
{
    public static function register(): void
    {
        add_filter('woocommerce_available_payment_gateways', [self::class,'gateways'], 100);
        add_filter('woocommerce_coupon_is_valid_for_product', [self::class,'coupon'], 10, 2);
        add_action('woocommerce_check_cart_items', [self::class,'validate']);
        add_action('woocommerce_after_checkout_validation', [self::class,'classic'], 10, 2);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class,'blocks'], 10, 2);
        add_action('woocommerce_before_pay_action', [self::class,'pay']);
        add_filter('pre_update_option_' . Settings::OPTION_NAME, [self::class,'settings'], 10, 2);
        // WooCommerce removes order items and customer tokens at priority 10.
        add_action('woocommerce_before_delete_order', [self::class,'deletion'], 1);
        add_action('woocommerce_before_trash_order', [self::class,'deletion'], 1);
        add_action('delete_user', [self::class,'customer'], 1);
        add_filter('woocommerce_privacy_remove_order_personal_data_props', [self::class,'retain_binding'], 10, 2);
        add_action('woocommerce_privacy_remove_order_personal_data', [self::class,'erase_binding']);
        add_filter('pre_delete_post', [self::class,'product'], 10, 2);
        add_filter('pre_trash_post', [self::class,'protect_order'], 10, 2);
        add_filter('pre_delete_post', [self::class,'protect_order'], 10, 2);
    }

    public static function protect_order($result, $post)
    {
        if ($post->post_type === 'shop_order' && self::locked(wc_get_order($post->ID))) {
            return false;
        }
        return $result;
    }

    public static function product($result, $post)
    {
        if ($post->post_type === 'product' && Access::pages($post->ID)) {
            return false;
        }
        return $result;
    }

    public static function customer(int $user): void
    {
        if (Records::find(['_waffo_native_user'=>$user,Records::OPEN=>'yes','_waffo_native_mode'=>'prod'],1)) {
            wp_die(esc_html__('End the customer’s Pancake subscriptions before deleting this account.', 'waffo-pancake-for-woocommerce'));
        }
    }

    private static function locked($order): bool
    {
        $parent = Records::parent($order);
        return $parent && Records::ongoing($parent) && $parent->get_meta('_waffo_native_mode') === 'prod';
    }

    public static function retain_binding(array $props, $order): array
    {
        if (self::locked($order)) {
            unset($props['customer_id'], $props['transaction_id']);
        }
        return $props;
    }

    public static function erase_binding($order): void
    {
        if (!$order->get_meta(Records::PLAN) || self::locked($order)) {
            return;
        }
        self::forget_buyer($order);
        $order->save_meta_data();
    }

    /** Woo marks erased orders once, even when the active billing references were retained. */
    public static function finish_erasure(\WC_Order $parent, array $orders): void
    {
        foreach ($orders as $id) {
            if ($id === $parent->get_id()) {
                continue;
            }
            $order = wc_get_order($id);
            if ($order && $order->get_parent_id() === $parent->get_id() && $order->get_meta(Records::CHARGE)
                && $order->get_meta('_anonymized') === 'yes') {
                $order->set_customer_id(0);
                $order->set_transaction_id('');
                $order->save();
            }
        }
        if ($parent->get_meta('_anonymized') === 'yes') {
            self::forget_buyer($parent);
            $parent->set_customer_id(0);
            $parent->set_transaction_id('');
            $parent->save();
        }
    }

    private static function forget_buyer(\WC_Order $order): void
    {
        $plan = $order->get_meta(Records::PLAN);
        unset($plan['identity']);
        $order->update_meta_data(Records::PLAN, $plan);
        $order->delete_meta_data('_waffo_native_user');
        $order->delete_meta_data('_waffo_resume');
    }

    public static function deletion(int $id): void
    {
        if (self::locked(wc_get_order($id))) {
            throw new \WC_Data_Exception('waffo_active', esc_html__('Cancel the active Pancake subscription before deleting its order.', 'waffo-pancake-for-woocommerce'));
        }
    }

    public static function settings($next, $old)
    {
        if (!is_array($old) || ($old['environment'] ?? '') !== 'prod') {
            return $next;
        }
        foreach (['merchant_id','store_id','environment'] as $key) {
            if (($old[$key] ?? '') !== ($next[$key] ?? '')
                && Records::find([Records::OPEN=>'yes','_waffo_native_mode'=>'prod'],1)) {
                if (class_exists('WC_Admin_Settings')) {
                    \WC_Admin_Settings::add_error(__('Store change blocked. Resolve open Pancake subscriptions first.', 'waffo-pancake-for-woocommerce'));
                }
                return $old;
            }
        }
        return $next;
    }

    public static function coupon(bool $valid, $product): bool
    {
        return $valid && !Offer::read($product);
    }

    private static function in_cart(): bool
    {
        if (!WC()->cart) {
            return false;
        }
        foreach (WC()->cart->get_cart() as $item) {
            if (Offer::read($item['data'])) {
                return true;
            }
        }
        return false;
    }

    public static function gateways(array $gateways): array
    {
        $pay = absint(get_query_var('order-pay'));
        $order = $pay ? wc_get_order($pay) : null;
        if (($order && self::contains($order)) || (!$order && self::in_cart())) {
            return array_intersect_key($gateways,[Settings::GATEWAY_ID=>true]);
        }
        return $gateways;
    }

    public static function validate(): void
    {
        if (!self::in_cart()) {
            return;
        }
        $error = Checkout_Product::cart_message();
        if (WC()->cart->get_applied_coupons()) {
            $error = __('Remove WooCommerce coupons. Use a Pancake code on the hosted checkout.', 'waffo-pancake-for-woocommerce');
        }
        if ($error && !wc_has_notice($error, 'error')) {
            wc_add_notice($error, 'error');
        }
    }

    private static function contains(\WC_Order $order): bool
    {
        if ($order->get_meta(Records::PLAN) || $order->get_meta(Records::CHARGE)) {
            return true;
        }
        foreach ($order->get_items() as $item) {
            if (Offer::read($item->get_product())) {
                return true;
            }
        }
        return false;
    }

    private static function message(): string
    {
        return __('Sign in and buy one subscription using Waffo Pancake. Manage existing plans from My Account.', 'waffo-pancake-for-woocommerce');
    }

    public static function classic(array $data, $errors): void
    {
        if (self::in_cart() && (($data['payment_method'] ?? '') !== Settings::GATEWAY_ID || !is_user_logged_in()
            || WC()->cart->get_total('edit') <= 0)) {
            $errors->add('waffo_checkout',self::message());
        }
    }

    public static function blocks(\WC_Order $order, $request): void
    {
        if ($request->get_method() !== 'POST' || !self::contains($order)) {
            return;
        }
        if (!is_user_logged_in() || $request['payment_method'] !== Settings::GATEWAY_ID
            || $order->get_total() <= 0 || $order->get_coupon_codes()
            || Checkout_Product::from_order($order) instanceof \WP_Error) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('waffo_checkout',esc_html(self::message()),400);
        }
    }

    public static function pay(\WC_Order $order): void
    {
        // WC_Form_Handler::pay_action verifies the woocommerce-pay nonce before this hook.
        if (self::contains($order) && (!is_user_logged_in()
            || sanitize_key(wp_unslash($_POST['payment_method'] ?? '')) !== Settings::GATEWAY_ID
            || $order->get_customer_id() !== get_current_user_id() || $order->get_meta(Records::CHARGE))) {
            throw new \Exception(esc_html(self::message()));
        }
    }
}
