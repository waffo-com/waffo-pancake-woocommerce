<?php
// 文件名沿用WordPress传统的class-*.php惯例（而非其余类的PSR-4风格），
// 因为WC_Payment_Gateway基类只在plugins_loaded之后才存在，此文件必须由
// 插件入口手动require_once、不能走Composer autoload，命名差异是有意为之。
namespace WaffoPancake\Gateway;

use WaffoPancake\Money\Waffo_Money;
use WaffoPancake\Waffo_Settings;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Order\Order_Lock;
use WaffoPancake\Native\Records;
use WaffoPancake\Native\Subscriptions;
use WaffoPancake\Subscription\Subscription_Checkout;

if (!defined('ABSPATH')) {
    exit;
}

class WC_Gateway_Waffo_Pancake extends \WC_Payment_Gateway
{
    /**
     * woocommerce_create_refund 回调：给本网关订单的退款记录打上商户侧标识和退款前订单状态，
     * 使 refund.failed webhook 能定位并撤销这条记录。
     */
    public static function tag_refund($refund, $args): void
    {
        $order = wc_get_order($args['order_id'] ?? 0);
        if (empty($args['refund_payment']) || !$order || $order->get_payment_method() !== 'waffo_pancake') {
            return;
        }

        \WaffoPancake\Order\Refund_Entitlements::capture($order, $refund);
        $ref = sprintf('wc_%d_%s', $order->get_id(), wp_generate_password(16, false));
        $refund->update_meta_data(\WaffoPancake\Order\Waffo_Order_Sync::META_REFUND_REF, $ref);
        $refund->update_meta_data(\WaffoPancake\Order\Waffo_Order_Sync::META_REFUND_PRIOR_STATUS, $order->get_status());
    }

    public function __construct()
    {
        $this->id                 = 'waffo_pancake';
        $this->method_title       = 'Waffo Pancake';
        $this->method_description = __('Accept payments via Waffo Pancake hosted checkout.', 'waffo-pancake-for-woocommerce');
        $this->has_fields         = false;
        $this->supports           = array_merge(['products', 'refunds'], Subscription_Checkout::features());

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option('title', 'Waffo Pancake');
        $this->description = $this->get_option('description', __('Pay securely via Waffo Pancake.', 'waffo-pancake-for-woocommerce'));
        $this->enabled      = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

        // webhook REST端点与Cron兜底任务不在网关实例里注册（网关只在结账/设置页被实例化），
        // 统一在插件入口 waffo-pancake-woocommerce.php 的 plugins_loaded 里接线。
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title'   => __('Enable/Disable', 'waffo-pancake-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Enable Waffo Pancake', 'waffo-pancake-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'waffo-pancake-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Payment method title shown to customers at checkout.', 'waffo-pancake-for-woocommerce'),
                'default'     => 'Waffo Pancake',
            ],
            'environment' => [
                'title'       => __('Environment', 'waffo-pancake-for-woocommerce'),
                'type'        => 'select',
                'options'     => ['test' => __('Test', 'waffo-pancake-for-woocommerce'), 'prod' => __('Production', 'waffo-pancake-for-woocommerce')],
                'default'     => 'test',
                'description' => __('Must match the environment your API key was created in (Waffo Dashboard → API & Development). This selects the webhook verification key; API requests always go to the same endpoint and the key itself determines test vs. production.', 'waffo-pancake-for-woocommerce'),
            ],
            'merchant_id' => [
                'title'       => __('Merchant ID', 'waffo-pancake-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Your Waffo Merchant ID (MER_xxx), from Waffo Dashboard API key settings.', 'waffo-pancake-for-woocommerce'),
            ],
            'private_key' => [
                'title'       => __('Private Key', 'waffo-pancake-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Paste the RSA private key copied from Waffo Dashboard. Both Base64 content and a complete PEM private key are accepted.', 'waffo-pancake-for-woocommerce'),
            ],
            'store_id' => [
                'title'       => __('Store ID', 'waffo-pancake-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Your Waffo Store ID (STO_xxx), shown in Waffo Dashboard → store settings. Required to authorize incoming webhooks and recover orders when a webhook is missed.', 'waffo-pancake-for-woocommerce'),
            ],
            'auto_webhook' => [
                'title' => __('Automatic webhooks', 'waffo-pancake-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Register this store’s HTTPS callback and add missing events when I save settings.', 'waffo-pancake-for-woocommerce'),
                'description' => __('Uses the merchant API key. Existing events stay subscribed. Turning this off leaves the remote webhook unchanged.', 'waffo-pancake-for-woocommerce'),
                'default' => 'yes',
            ],
            'waffo_tax_category' => [
                'title'       => __('Waffo Tax Category', 'waffo-pancake-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Tax category for pricing (e.g. "digital_goods", "saas"). See your Waffo Dashboard for valid values. Note: this gateway assumes your WooCommerce prices include tax (WooCommerce setting "Prices entered with tax" = Yes). If your store uses tax-exclusive pricing, contact support before enabling this gateway.', 'waffo-pancake-for-woocommerce'),
                'default'     => 'digital_goods',
            ],
            'native' => [
                'title' => __('Built-in subscriptions', 'waffo-pancake-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable Pancake subscriptions without an extra extension', 'waffo-pancake-for-woocommerce'),
                'description' => __('Save, check webhook setup, then edit a virtual simple product. The first checkout creates its Pancake plan. Disabling sales does not stop existing charges. Keep the plugin active for protected pages.', 'waffo-pancake-for-woocommerce'),
                'default' => 'no',
            ],
            'debug' => [
                'title'   => __('Debug Log', 'waffo-pancake-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Enable logging (excludes private key and full signatures)', 'waffo-pancake-for-woocommerce'),
                'default' => 'no',
            ],
        ];

        if (Subscription_Checkout::installed()) {
            $this->form_fields['subscriptions'] = [
                'title' => __('WooCommerce Subscriptions', 'waffo-pancake-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable fixed-price subscriptions billed by Pancake (beta)', 'waffo-pancake-for-woocommerce'),
                'description' => __('Requires WooCommerce Subscriptions. Confirm subscription webhooks and test renewal and cancellation in Test mode first. Disabling new sign-ups does not cancel existing subscriptions.', 'waffo-pancake-for-woocommerce'),
                'default' => 'no',
            ];
        }
    }

    public function admin_options()
    {
        parent::admin_options();
        echo '<h3>' . esc_html__('Webhook setup', 'waffo-pancake-for-woocommerce') . '</h3><p>'
            . wp_kses_post(\WaffoPancake\Webhook\Webhook_Setup_Notice::description()) . '</p>';
    }

    public function is_available(): bool
    {
        return parent::is_available() && Waffo_Settings::checkout_available();
    }

    public function get_description(): string
    {
        $message = is_checkout() && !is_checkout_pay_page() ? Checkout_Product::cart_message() : '';
        return $message !== '' ? $message : parent::get_description();
    }

    public function validate_fields(): bool
    {
        $message = is_checkout_pay_page() ? '' : Checkout_Product::cart_message();
        if ($message !== '') {
            wc_add_notice($message, 'error');
            return false;
        }
        return true;
    }

    public function process_payment($order_id): array
    {
        try {
            return Order_Lock::run((int) $order_id, fn () => $this->start_checkout((int) $order_id));
        } catch (\WaffoPancake\Api\Waffo_Api_Exception $e) {
            $this->log_payment_error($order_id, sprintf(
                '%s (status=%d, error_code=%s)',
                $e->getMessage(),
                $e->getStatusCode(),
                $e->getErrorCode() ?? 'n/a'
            ));
            if ($e->getErrorCode() === 'environment_mismatch') {
                $order = wc_get_order($order_id);
                if ($order) {
                    $order->add_order_note(__('Check the Pancake API key. Its environment could not be verified against the Test or Production setting.', 'waffo-pancake-for-woocommerce'));
                }
            }
            $notice = $e->getErrorCode() === 'product_mismatch'
                ? __('This product is not available through Waffo Pancake. Choose another payment method or contact the store.', 'waffo-pancake-for-woocommerce')
                : __('Payment could not be started. Please try again or contact the store.', 'waffo-pancake-for-woocommerce');
            wc_add_notice($notice, 'error');
            return ['result' => 'failure'];
        } catch (\Throwable $e) {
            // 纵深防御：捕获任何未预期的本地/运行时错误（例如未来新增的校验类型），
            // 避免绕过上面的Waffo_Api_Exception catch导致未捕获异常直达买家浏览器。
            $this->log_payment_error($order_id, $e->getMessage());
            wc_add_notice(__('Payment could not be started. Please try again or contact the store.', 'waffo-pancake-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }
    }

    private function start_checkout(int $order_id): array
    {
        if (!Waffo_Settings::checkout_available()) {
            wc_add_notice(__('Waffo Pancake is unavailable. Please choose another payment method or contact the store.', 'waffo-pancake-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }
        $order = wc_get_order($order_id);
        if (!$order || !$order->has_status(['pending', 'failed']) || $order->get_date_paid()
            || $order->get_payment_method() !== $this->id || $order->get_meta(Checkout_Attempt::SESSION)) {
            wc_add_notice(__('Check your existing order before starting another payment.', 'waffo-pancake-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        $product = Checkout_Product::from_order($order);
        if ($product instanceof \WP_Error) {
            wc_add_notice($product->get_error_message(), 'error');
            return ['result' => 'failure'];
        }

        if ($product->native) {
            return \WaffoPancake\Native\Checkout::start($order);
        }
        $subscription_id = $product->period !== null ? Subscription_Checkout::for_order($order, $product->period) : null;
        if ($subscription_id instanceof \WP_Error) {
            wc_add_notice($subscription_id->get_error_message(), 'error');
            return ['result' => 'failure'];
        }

        $amount = Waffo_Money::exact((string) $order->get_total(), $order->get_currency());
        if ($amount === null || $amount <= 0) {
            wc_add_notice(__('This total cannot be charged in the selected currency. Please contact the store.', 'waffo-pancake-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }
        $client = Waffo_Settings::make_api_client();
        $mode = Waffo_Settings::environment();
        $client->verify_product($product->id, Waffo_Settings::store_id(), $product->period, $mode);
        $payload = [
            'productId'               => $product->id,
            'allowPromotionCodes'     => false,
            'currency'                => $order->get_currency(),
            'orderMerchantExternalId' => (string) $order_id,
            'buyerEmail'              => $order->get_billing_email(),
            'successUrl'              => $this->get_return_url($order),
            'priceSnapshot'           => [
                'amount'      => $amount,
                'taxIncluded' => true,
                'taxCategory' => $this->get_option('waffo_tax_category', 'digital_goods'),
            ],
        ];
        if ($subscription_id) {
            $payload['withTrial'] = false;
        }
        $attempt = Checkout_Attempt::reserve($order, $payload);
        $payload['metadata'] = ['wooCheckout' => $attempt];
        $session = $client->create_checkout_session($payload, $attempt, $mode);
        if ($subscription_id) {
            $order->update_meta_data(Subscription_Checkout::SUBSCRIPTION, $subscription_id);
            $order->update_meta_data(Subscription_Checkout::REFERENCE, $payload['metadata']['wooCheckout']);
        }
        $order->update_meta_data(Checkout_Attempt::SESSION, $session['sessionId']);
        $order->set_status('on-hold', 'Awaiting Waffo Pancake payment confirmation.');
        $order->save();

        return [
            'result'   => 'success',
            'redirect' => $session['checkoutUrl'],
        ];
    }

    private function log_payment_error(int $order_id, string $detail): void
    {
        // 详细错误信息只写日志供商户/开发者排查，绝不通过wc_add_notice展示给买家，
        // 避免泄漏上游API的原始错误文案或未来可能包含的诊断细节。
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                sprintf('[waffo_pancake] process_payment failed for order #%d: %s', $order_id, $detail),
                ['source' => 'waffo_pancake']
            );
            return;
        }

        error_log(sprintf('[waffo_pancake] process_payment failed for order #%d: %s', $order_id, $detail));
    }

    public function process_refund($order_id, $amount = null, $reason = ''): bool|\WP_Error
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new \WP_Error('invalid_order', __('Order not found.', 'waffo-pancake-for-woocommerce'));
        }

        $payment_id = $order->get_meta('_waffo_payment_id');
        if (!$payment_id) {
            return new \WP_Error('missing_payment_id', __('No Waffo payment ID recorded on this order; cannot request refund.', 'waffo-pancake-for-woocommerce'));
        }

        $display_amount = Waffo_Money::exact((string) ($amount ?? $order->get_total()), $order->get_currency());
        if ($display_amount === null || $display_amount <= 0) {
            return new \WP_Error('waffo_precision', __('Enter a positive refund amount with the correct number of decimal places for this currency.', 'waffo-pancake-for-woocommerce'));
        }
        if ($order->get_meta(Records::PLAN) || $order->get_meta(Records::CHARGE)) {
            try {
                $verified = Subscriptions::can_refund($order, $payment_id);
            } catch (\Throwable $e) {
                $verified = false;
            }
            if (!$verified) {
                return new \WP_Error('waffo_unverified_refund', __('Could not verify this subscription payment in the configured store. Check the subscription before retrying.', 'waffo-pancake-for-woocommerce'));
            }
        }

        return \WaffoPancake\Order\Refund_Requests::submit($order, $payment_id, $display_amount, $reason);
    }
}
