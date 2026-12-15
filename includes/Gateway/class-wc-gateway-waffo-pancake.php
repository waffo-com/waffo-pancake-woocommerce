<?php
// 文件名沿用WordPress传统的class-*.php惯例（而非其余类的PSR-4风格），
// 因为WC_Payment_Gateway基类只在plugins_loaded之后才存在，此文件必须由
// 插件入口手动require_once、不能走Composer autoload，命名差异是有意为之。
namespace WaffoPancake\Gateway;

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
     * 当前请求里刚创建、尚未提交给Waffo的WC退款标识。
     * wc_create_refund() 先触发 woocommerce_create_refund（tag_refund 在这里生成标识并写到退款记录上），
     * 再在同一请求内调用 process_refund()，后者取走该标识随工单发给Waffo。
     */
    private static ?string $pending_refund_ref = null;

    /**
     * woocommerce_create_refund 回调：给本网关订单的退款记录打上商户侧标识和退款前订单状态，
     * 使 refund.failed webhook 能定位并撤销这条记录。
     */
    public static function tag_refund($refund, $args): void
    {
        self::$pending_refund_ref = null;

        $order = wc_get_order($args['order_id'] ?? 0);
        if (empty($args['refund_payment']) || !$order || $order->get_payment_method() !== 'waffo_pancake') {
            return;
        }

        \WaffoPancake\Order\Refund_Entitlements::capture($order, $refund);
        $ref = sprintf('wc_%d_%s', $order->get_id(), wp_generate_password(16, false));
        $refund->update_meta_data(\WaffoPancake\Order\Waffo_Order_Sync::META_REFUND_REF, $ref);
        $refund->update_meta_data(\WaffoPancake\Order\Waffo_Order_Sync::META_REFUND_PRIOR_STATUS, $order->get_status());
        self::$pending_refund_ref = $ref;
    }

    public function __construct()
    {
        $this->id                 = 'waffo_pancake';
        $this->method_title       = 'Waffo Pancake';
        $this->method_description = 'Accept payments via Waffo Pancake hosted checkout.';
        $this->has_fields         = false;
        $this->supports           = array_merge(['products', 'refunds'], Subscription_Checkout::features());

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option('title', 'Waffo Pancake');
        $this->description = $this->get_option('description', 'Pay securely via Waffo Pancake.');
        $this->enabled      = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

        // webhook REST端点与Cron兜底任务不在网关实例里注册（网关只在结账/设置页被实例化），
        // 统一在插件入口 waffo-pancake-woocommerce.php 的 plugins_loaded 里接线。
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title'   => 'Enable/Disable',
                'type'    => 'checkbox',
                'label'   => 'Enable Waffo Pancake',
                'default' => 'no',
            ],
            'title' => [
                'title'       => 'Title',
                'type'        => 'text',
                'description' => 'Payment method title shown to customers at checkout.',
                'default'     => 'Waffo Pancake',
            ],
            'environment' => [
                'title'       => 'Environment',
                'type'        => 'select',
                'options'     => ['test' => 'Test', 'prod' => 'Production'],
                'default'     => 'test',
                'description' => 'Must match the environment your API key was created in (Waffo Dashboard → API & Development). This selects the webhook verification key; API requests always go to the same endpoint and the key itself determines test vs. production.',
            ],
            'merchant_id' => [
                'title'       => 'Merchant ID',
                'type'        => 'text',
                'description' => 'Your Waffo Merchant ID (MER_xxx), from Waffo Dashboard API key settings.',
            ],
            'private_key' => [
                'title'       => 'Private Key',
                'type'        => 'password',
                'description' => 'Paste the RSA private key copied from Waffo Dashboard. Both Base64 content and a complete PEM private key are accepted.',
            ],
            'store_id' => [
                'title'       => 'Store ID',
                'type'        => 'text',
                'description' => 'Your Waffo Store ID (STO_xxx), shown in Waffo Dashboard → store settings. Required to authorize incoming webhooks and recover orders when a webhook is missed.',
            ],
            'auto_webhook' => [
                'title' => __('Automatic webhooks', 'waffo-pancake-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Register this store’s HTTPS callback and add missing events when I save settings.', 'waffo-pancake-for-woocommerce'),
                'description' => __('Uses the merchant API key. Existing events stay subscribed. Turning this off leaves the remote webhook unchanged.', 'waffo-pancake-for-woocommerce'),
                'default' => 'yes',
            ],
            'waffo_tax_category' => [
                'title'       => 'Waffo Tax Category',
                'type'        => 'text',
                'description' => 'Tax category for pricing (e.g. "digital_goods", "saas"). See your Waffo Dashboard for valid values. Note: this gateway assumes your WooCommerce prices include tax (WooCommerce setting "Prices entered with tax" = Yes). If your store uses tax-exclusive pricing, contact support before enabling this gateway.',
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
                'title'   => 'Debug Log',
                'type'    => 'checkbox',
                'label'   => 'Enable logging (excludes private key and full signatures)',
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
            $notice = $e->getErrorCode() === 'product_mismatch'
                ? __('This product is not available through Waffo Pancake. Choose another payment method or contact the store.', 'waffo-pancake-for-woocommerce')
                : __('Payment could not be started. Please try again or contact the store.', 'waffo-pancake-for-woocommerce');
            wc_add_notice($notice, 'error');
            return ['result' => 'failure'];
        } catch (\Throwable $e) {
            // 纵深防御：捕获任何未预期的本地/运行时错误（例如未来新增的校验类型），
            // 避免绕过上面的Waffo_Api_Exception catch导致未捕获异常直达买家浏览器。
            $this->log_payment_error($order_id, $e->getMessage());
            wc_add_notice('Payment could not be started. Please try again or contact the store.', 'error');
            return ['result' => 'failure'];
        }
    }

    private function start_checkout(int $order_id): array
    {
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

        $client = $this->build_api_client();
        $client->verify_product($product->id, \WaffoPancake\Waffo_Settings::store_id(), $product->period);
        $payload = [
            'productId'               => $product->id,
            'allowPromotionCodes'     => false,
            'currency'                => $order->get_currency(),
            'orderMerchantExternalId' => (string) $order_id,
            'buyerEmail'              => $order->get_billing_email(),
            'successUrl'              => $this->get_return_url($order),
            'priceSnapshot'           => [
                'amount'      => $this->build_price_snapshot_amount($order),
                'taxIncluded' => true,
                'taxCategory' => $this->get_option('waffo_tax_category', 'digital_goods'),
            ],
        ];
        if ($subscription_id) {
            $payload['withTrial'] = false;
        }
        $attempt = Checkout_Attempt::reserve($order, $payload);
        $payload['metadata'] = ['wooCheckout' => $attempt];
        $session = $client->create_checkout_session($payload, $attempt);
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

    private function build_api_client(): \WaffoPancake\Api\Waffo_Api_Client
    {
        // test/prod共用同一个API域名：API Key在Dashboard创建时就绑定了环境，
        // 服务端按验签成功的那把Key决定环境，不需要也不存在独立的test域名
        // （见官方文档 api-reference/authentication：API Key认证不需要X-Environment头）。
        // 后台的Environment选项只用于选择webhook验签公钥（见Waffo_Webhook_Public_Keys）。
        // 构造逻辑收敛在Waffo_Settings，webhook控制器与Cron调度器复用同一份。
        return \WaffoPancake\Waffo_Settings::make_api_client();
    }

    /**
     * 把WC订单的服务端计算总额（$order->get_total()）转换成priceSnapshot需要的
     * 显示格式十进制字符串。金额必须来自订单总额，绝不能来自任何未经服务端验证的
     * 客户端原始输入，这是防止价格篡改的关键约束（见Task 6.6计划文档）。
     *
     * 转换逻辑本身在Waffo_Money::from_order_total()里实现并有纯PHPUnit测试覆盖
     * （不依赖WC_Order），这里只负责取值传递。
     */
    private function build_price_snapshot_amount(\WC_Order $order): string
    {
        return \WaffoPancake\Money\Waffo_Money::from_order_total($order->get_total(), $order->get_currency());
    }

    public function process_refund($order_id, $amount = null, $reason = ''): bool|\WP_Error
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new \WP_Error('invalid_order', 'Order not found.');
        }

        $payment_id = $order->get_meta('_waffo_payment_id');
        if (!$payment_id) {
            return new \WP_Error('missing_payment_id', 'No Waffo payment ID recorded on this order; cannot request refund.');
        }

        // $amount为null表示WooCommerce调用方要求全额退款（标准process_refund()契约，
        // 例如后台"Refund manually"未指定金额时）。退回订单总额，与process_payment()当初
        // 发给Waffo的priceSnapshot.amount保持一致（两者都源自$order->get_total()，
        // 见build_price_snapshot_amount()的同一约束）。
        $refund_amount = $amount !== null ? (string) $amount : $order->get_total();
        $refund_ref = self::$pending_refund_ref;
        self::$pending_refund_ref = null;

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

        try {
            $client = $this->build_api_client();

            $display_amount = \WaffoPancake\Money\Waffo_Money::from_order_total($refund_amount, $order->get_currency());

            $ticket = $client->create_refund_ticket($payment_id, $display_amount, $order->get_currency(), $reason ?: 'Refund requested via WooCommerce', $refund_ref);

            $order->add_order_note(sprintf(
                'Waffo refund ticket %s submitted (status: %s). The refund is recorded in WooCommerce now; if Waffo later reports it failed, this refund record will be removed automatically. Check the Waffo Dashboard for the final result.',
                $ticket['id'],
                $ticket['status']
            ));

            return true;
        } catch (\WaffoPancake\Api\Waffo_Api_Exception $e) {
            // 与process_payment()不同，这里的WP_Error是给后台商户看的诊断信息（不是买家notice），
            // 展示具体错误有助于商户排查；Waffo_Api_Exception的message只来自API业务错误或本地校验
            // 失败描述，不会包含私钥/签名等敏感材料，可以安全展示。
            return new \WP_Error('waffo_refund_failed', 'Refund request failed: ' . $e->getMessage());
        }
    }
}
