<?php
namespace WaffoPancake\Native;

use WaffoPancake\Api\Native_Client;
use WaffoPancake\Waffo_Settings as Settings;

/** POST-only subscription actions. Checkout credentials are minted just before redirect. */
final class Account
{
    public static function register(): void
    {
        add_action('woocommerce_account_dashboard', [self::class,'dashboard']);
        add_action('woocommerce_order_details_after_order_table', [self::class,'details']);
        add_action('woocommerce_admin_order_data_after_order_details', [self::class,'admin']);
        add_action('admin_post_waffo_subscription', [self::class,'handle']);
    }

    public static function dashboard(): void
    {
        $orders = array_filter(Records::customer(get_current_user_id()), static fn($order) =>
            Records::ongoing($order) || !empty(Records::state($order)['started']));
        if ($orders) {
            echo '<h2 id="pancake-subscriptions">' . esc_html__('Pancake subscriptions', 'waffo-pancake-for-woocommerce') . '</h2>';
            foreach ($orders as $order) {
                self::details($order);
            }
        }
    }

    public static function details($order): void
    {
        if (is_user_logged_in() && Records::owns($order) && $order->get_customer_id() === get_current_user_id()) {
            self::render($order, false);
        }
    }

    public static function admin($order): void
    {
        if (Records::bound($order) && current_user_can('edit_shop_order', $order->get_id())) {
            self::render($order, true);
        }
    }

    private static function render(\WC_Order $order, bool $admin): void
    {
        $state = Records::state($order);
        $plan = $order->get_meta(Records::PLAN);
        $status = $state['status'] ?? 'pending';
        $access = Payments::access($state, time());
        $label = match (true) {
            $status === 'pending' && (bool)$plan['origin'] => __('Plan change pending', 'waffo-pancake-for-woocommerce'),
            $status === 'pending' => __('Awaiting confirmation', 'waffo-pancake-for-woocommerce'),
            !empty($state['refunded']) => __('Current period refunded', 'waffo-pancake-for-woocommerce'),
            $status === 'past_due' => __('Payment overdue', 'waffo-pancake-for-woocommerce'),
            !$access => __('Access ended', 'waffo-pancake-for-woocommerce'),
            $status === 'canceling' => __('Auto-renewal off', 'waffo-pancake-for-woocommerce'),
            !empty($state['trial']) && $state['period'] === 1 => __('Trial active', 'waffo-pancake-for-woocommerce'),
            default => __('Active', 'waffo-pancake-for-woocommerce'),
        };
        $items = $order->get_items();
        $item = reset($items);
        echo '<section class="waffo-subscription"><h3>' . esc_html($item ? $item->get_name() : '#' . $order->get_id()) . '</h3>';
        echo '<p>' . esc_html($label);
        $end = $state['end'] ?? 0;
        $date = in_array($status, ['active','trialing'], true) ? __('Next billing date', 'waffo-pancake-for-woocommerce') : __('Period end', 'waffo-pancake-for-woocommerce');
        if ($status === 'pending' && $plan['previous'] && !$order->get_meta('_waffo_resume')) {
            $previous = wc_get_order($plan['previous']);
            if (Records::owns($previous) && $previous->get_customer_id() === $order->get_customer_id()) {
                $end = Records::state($previous)['end'] ?? 0;
                $date = __('Scheduled switch', 'waffo-pancake-for-woocommerce');
            }
        }
        if ($end) {
            echo ' · ' . esc_html($date) . ' ' . esc_html(wp_date('Y-m-d H:i:s T', $end));
        }
        echo '</p>';
        if (in_array($status, ['active','trialing','pending'], true)) {
            echo '<p>' . wp_kses_post(Offer::label(['days'=>0] + $plan)) . '</p>';
        }
        if ($admin) {
            echo '<p>' . esc_html($state['id'] ?? '') . '</p><p>' . esc_html__('Refunding a payment does not stop renewals.', 'waffo-pancake-for-woocommerce') . '</p>';
        }
        foreach ($state['orders'] ?? [] as $period=>$id) {
            $related = wc_get_order($id);
            if ($related && ($admin || $related->get_customer_id() === get_current_user_id())) {
                printf('<p><a href="%s">#%d</a> · %s</p>',
                    esc_url($admin ? $related->get_edit_order_url() : $related->get_view_order_url()),
                    absint($id), wp_kses_post($related->get_formatted_order_total()));
            }
        }
        if ($access && !$admin) {
            foreach (Access::pages($plan['product']) as $page) {
                printf('<p><a href="%s">%s</a></p>', esc_url(get_permalink($page)), esc_html(get_the_title($page)));
            }
        }
        if (!$admin && $status === 'pending' && $order->get_meta('_waffo_resume') && Checkout::ready()) {
            if (!empty($state['id'])) {
                echo '<p>' . esc_html__('Finish payment in the original Pancake tab. If you closed it, check the payment status before cancelling the unpaid order and starting again.', 'waffo-pancake-for-woocommerce') . '</p>';
            }
            self::button($order, 'resume', !empty($state['id']) ? __('Check payment status', 'waffo-pancake-for-woocommerce')
                : __('Continue checkout', 'waffo-pancake-for-woocommerce'));
        }
        if (Subscriptions::cancellable($state)) {
            $switch = $status === 'pending' && $plan['previous'] && !$order->get_meta('_waffo_resume');
            $action = match (true) {
                $switch => __('Cancel scheduled switch', 'waffo-pancake-for-woocommerce'),
                $status === 'pending' => __('Cancel unpaid order', 'waffo-pancake-for-woocommerce'),
                default => __('Cancel auto-renewal', 'waffo-pancake-for-woocommerce'),
            };
            echo '<details><summary>' . esc_html($action) . '</summary>';
            if ($switch) {
                echo '<p>' . esc_html__('The current plan will still end on its scheduled date. Subscribe again to continue after that date.', 'waffo-pancake-for-woocommerce') . '</p>';
            }
            self::button($order, $status === 'pending' ? 'cancel_pending' : 'cancel', __('Confirm cancellation', 'waffo-pancake-for-woocommerce'), $admin);
            echo '</details>';
        }
        if ($admin) {
            self::button($order, 'refresh', __('Check Pancake status', 'waffo-pancake-for-woocommerce'), true);
        } elseif ($access && $status === 'active' && $plan['group'] && Checkout::ready()) {
            self::choices($order, $plan);
        }
        echo '</section>';
    }

    private static function choices(\WC_Order $order, array $plan): void
    {
        $ids = get_posts(['post_type'=>'product','post_status'=>'publish','fields'=>'ids','numberposts'=>-1,
            'meta_query'=>[['key'=>Offer::KEY,'compare'=>'EXISTS']]]);
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            $target = Offer::read($product);
            if (Offer::eligible($product, $target) && Offer::switchable($plan, $target)) {
                /* translators: %s: name of the new subscription product. */
                self::button($order, 'change', sprintf(__('Review switch to %s in Pancake', 'waffo-pancake-for-woocommerce'),
                    $product->get_name()), false, $id);
            }
        }
    }

    private static function button(\WC_Order $order, string $action, string $label, bool $admin = false, int $target = 0): void
    {
        $params = ['action'=>'waffo_subscription','op'=>$action,'id'=>$order->get_id(),'target'=>$target,'admin'=>(int)$admin];
        $params['_wpnonce'] = wp_create_nonce(implode('|', $params));
        $url = add_query_arg($params, admin_url('admin-post.php'));
        if ($admin) {
            $form = wp_unique_id('pancake-action-');
            add_action('admin_footer', static function () use ($form, $url) {
                printf('<form id="%s" method="post" action="%s"></form>', esc_attr($form), esc_url($url));
            });
            printf('<button type="submit" class="button" form="%s">%s</button>', esc_attr($form), esc_html($label));
            return;
        }
        printf('<form method="post" action="%s"><button class="button" type="submit">%s</button></form>', esc_url($url), esc_html($label));
    }

    public static function handle(): void
    {
        $id = absint($_GET['id'] ?? 0);
        $target = absint($_GET['target'] ?? 0);
        $op = sanitize_key(wp_unslash($_GET['op'] ?? ''));
        $admin = !empty($_GET['admin']);
        $order = wc_get_order($id);
        $token = implode('|', ['waffo_subscription',$op,$id,$target,(int)$admin]);
        $method = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''));
        if ($method !== 'POST' || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'] ?? '')), $token)
            || !is_user_logged_in() || ($admin ? !Records::bound($order) || !current_user_can('edit_shop_order',$id)
                : !Records::owns($order) || $order->get_customer_id() !== get_current_user_id())) {
            wp_die(esc_html__('This action is unavailable.', 'waffo-pancake-for-woocommerce'), '', ['response'=>403]);
        }
        nocache_headers();
        try {
            if (in_array($op, ['cancel', 'cancel_pending'], true)) {
                Subscriptions::cancel($id, $op === 'cancel_pending');
            } elseif ($op === 'refresh' && $admin) {
                Subscriptions::refresh($id);
            } elseif (!$admin && $op === 'change') {
                $result = self::change($order, $target);
                self::redirect_to_checkout($result['redirect']);
            } elseif (!$admin && $op === 'resume' && Checkout::ready() && $order->get_meta('_waffo_resume') && Records::ongoing($order)) {
                // A hosted link is single-use once Pancake has created a subscription order.
                Subscriptions::refresh($id);
                $current = wc_get_order($id);
                if (Records::owns($current) && $current->get_customer_id() === get_current_user_id()
                    && Records::ongoing($current) && $current->get_meta('_waffo_resume') && !Records::state($current)) {
                    $url = (new Native_Client())->redirect($current->get_meta('_waffo_resume'), $current->get_meta(Records::PLAN)['identity']);
                    self::redirect_to_checkout($url);
                }
            } else {
                throw new \RuntimeException('Invalid action.');
            }
        } catch (\Throwable $e) {
            $order->add_order_note('Pancake could not confirm the requested action. Review the subscription before retrying.');
            wp_die(esc_html__('Pancake could not confirm this request. Check the subscription before trying again.', 'waffo-pancake-for-woocommerce'),'', ['response'=>409,'back_link'=>true]);
        }
        wp_safe_redirect($admin ? $order->get_edit_order_url() : wc_get_page_permalink('myaccount'),303);
        exit;
    }

    private static function redirect_to_checkout(string $url): never
    {
        add_filter('allowed_redirect_hosts', static fn($hosts) => array_merge($hosts, [Native_Client::CHECKOUT_HOST]));
        wp_safe_redirect($url, 303);
        exit;
    }

    public static function change(\WC_Order $source, int $target): array
    {
        $product = wc_get_product($target);
        $plan = Offer::read($product);
        $old = $source->get_meta(Records::PLAN);
        if (!Records::owns($source) || !$source->get_customer_id() || $source->get_customer_id() !== get_current_user_id()
            || !Offer::eligible($product,$plan) || !Offer::switchable($old, $plan)) {
            throw new \RuntimeException('This product is not part of the current plan group.');
        }
        Subscriptions::refresh($source->get_id());
        $order = wc_create_order(['customer_id'=>$source->get_customer_id(), 'created_via'=>'waffo_change']);
        if (is_wp_error($order)) {
            throw new \RuntimeException('Cannot create plan change.');
        }
        $order->set_address($source->get_address('billing'), 'billing');
        $order->set_currency($source->get_currency());
        $order->set_payment_method(Settings::GATEWAY_ID);
        $order->add_product($product,1);
        $order->calculate_totals();
        $order->save();
        try {
            return Checkout::start($order, wc_get_order($source->get_id()));
        } catch (\Throwable $e) {
            if (!$order->get_meta(Records::PLAN)) {
                $order->update_status('cancelled','Plan change could not be started.');
            }
            throw $e;
        }
    }
}
