<?php
// 与网关类同理：AbstractPaymentMethodType 只在 WooCommerce 加载后存在，
// 由插件入口在 woocommerce_blocks_payment_method_type_registration 回调里手动 require。
namespace WaffoPancake\Gateway;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use WaffoPancake\Subscription\Subscription_Checkout;
use WaffoPancake\Native\Storefront;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 让网关出现在区块结账页（WooCommerce 8.3+ 新店默认的 Checkout block）。
 * 付款仍走服务端 process_payment()，区块侧只负责展示支付方式并跟随重定向。
 */
class Waffo_Pancake_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'waffo_pancake';

    public static function register_cart_data(): void
    {
        woocommerce_store_api_register_endpoint_data([
            'endpoint'        => 'cart',
            'namespace'       => 'waffo_pancake',
            'data_callback'   => static function () {
                $message = Checkout_Product::cart_message();
                return [
                    'message' => $message,
                    'blocked' => $message !== '' && Checkout_Product::native_cart(),
                ] + ($message === '' ? Storefront::cart_terms() : []);
            },
            'schema_callback' => static fn () => [
                'blocked' => ['type' => 'boolean', 'readonly' => true, 'context' => ['view']],
                'terms' => ['type' => 'string', 'readonly' => true, 'context' => ['view']],
                'trialLabel' => ['type' => 'string', 'readonly' => true, 'context' => ['view']],
                'message' => ['type' => 'string', 'readonly' => true, 'context' => ['view']],
            ],
            'schema_type'     => ARRAY_A,
        ]);
    }

    public function initialize(): void
    {
        $settings = get_option('woocommerce_waffo_pancake_settings', []);
        $this->settings = is_array($settings) ? $settings : [];
    }

    public function is_active(): bool
    {
        return \WaffoPancake\Waffo_Settings::checkout_available();
    }

    public function get_payment_method_script_handles(): array
    {
        wp_register_script(
            'waffo-pancake-blocks',
            plugins_url('assets/js/blocks.js', WAFFO_PANCAKE_WC_PLUGIN_FILE),
            ['wc-blocks-registry', 'wc-blocks-checkout', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-data', 'wc-blocks-data-store'],
            WAFFO_PANCAKE_WC_VERSION,
            true
        );

        return ['waffo-pancake-blocks'];
    }

    public function get_payment_method_data(): array
    {
        return [
            'title'       => $this->settings['title'] ?? 'Waffo Pancake',
            'description' => $this->settings['description'] ?? __('Pay securely via Waffo Pancake.', 'waffo-pancake-for-woocommerce'),
            'supports'    => array_merge(['products'], Subscription_Checkout::features()),
        ];
    }
}
