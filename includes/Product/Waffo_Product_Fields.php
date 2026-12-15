<?php
namespace WaffoPancake\Product;

if (!defined('ABSPATH')) {
    exit;
}

class Waffo_Product_Fields
{
    public static function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', [self::class, 'render_field']);
        add_action('woocommerce_process_product_meta', [self::class, 'save_field']);
    }

    public static function render_field(): void
    {
        global $post;

        woocommerce_wp_text_input([
            'id'          => '_waffo_product_id',
            'label'       => 'Waffo Product ID',
            'description' => __('Only virtual products without shipping are eligible. Leave blank for built-in Pancake subscriptions. For one-time products and WooCommerce Subscriptions, enter the matching Pancake product ID (PROD_xxx).', 'waffo-pancake-for-woocommerce'),
            'desc_tip'    => true,
            'value'       => get_post_meta($post->ID, '_waffo_product_id', true),
        ]);
    }

    public static function save_field(int $post_id): void
    {
        // WooCommerce 在触发 woocommerce_process_product_meta 前已校验过该 nonce，这里再校验一次以防其他代码直接触发此钩子
        $nonce = isset($_POST['woocommerce_meta_nonce']) ? sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'woocommerce_save_data') || !isset($_POST['_waffo_product_id'])) {
            return;
        }

        $value = sanitize_text_field(wp_unslash($_POST['_waffo_product_id']));

        if ($value === '') {
            delete_post_meta($post_id, '_waffo_product_id');
            return;
        }

        $product = wc_get_product($post_id);
        if ($product && $product->needs_shipping()) {
            \WC_Admin_Meta_Boxes::add_error(__('Pancake only accepts digital products. Mark this product as virtual if no shipping is needed.', 'waffo-pancake-for-woocommerce'));
            return;
        }
        update_post_meta($post_id, '_waffo_product_id', $value);
    }
}
