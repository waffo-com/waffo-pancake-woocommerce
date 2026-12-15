<?php
namespace WaffoPancake\Native;

use WaffoPancake\Waffo_Settings as Settings;

final class Product_Editor
{
    public static function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', [self::class,'render']);
        add_action('woocommerce_admin_process_product_object', [self::class,'save']);
        add_action('woocommerce_single_product_summary', [self::class,'summary'], 22);
        add_filter('woocommerce_get_item_data', [self::class,'details'], 10, 2);
    }

    public static function render(): void
    {
        global $post;
        $product = wc_get_product($post->ID);
        $config = (array) get_post_meta($post->ID, Offer::KEY, true);
        if (Settings::get('native') !== 'yes' && empty($config['period'])) {
            return;
        }
        echo '<div class="options_group show_if_simple">';
        wp_nonce_field('waffo_offer_' . $post->ID, 'waffo_offer_nonce');
        woocommerce_wp_checkbox(['id'=>'waffo_recurring', 'label'=>__('Pancake subscription', 'waffo-pancake-for-woocommerce'),
            'value'=>!empty($config['period'])?'yes':'no', 'description'=>__('Use a virtual simple product. Pancake creates the plan at checkout. Leave Waffo Product ID blank.', 'waffo-pancake-for-woocommerce')]);
        woocommerce_wp_select(['id'=>'waffo_interval','label'=>__('Billing cycle', 'waffo-pancake-for-woocommerce'),
            'value'=>$config['period'] ?? 'monthly', 'options'=>[
                'weekly'=>__('Weekly', 'waffo-pancake-for-woocommerce'), 'monthly'=>__('Monthly', 'waffo-pancake-for-woocommerce'),
                'quarterly'=>__('Quarterly', 'waffo-pancake-for-woocommerce'), 'yearly'=>__('Yearly', 'waffo-pancake-for-woocommerce')]]);
        woocommerce_wp_text_input(['id'=>'waffo_days', 'type'=>'number', 'label'=>__('Trial days', 'waffo-pancake-for-woocommerce'),
            'custom_attributes'=>['min'=>'0','max'=>'365','step'=>'1'], 'value'=>$config['days'] ?? 0]);
        woocommerce_wp_text_input(['id'=>'waffo_trial', 'data_type'=>'price','label'=>__('Trial price', 'waffo-pancake-for-woocommerce'),
            'value'=>$config['trial'] ?? '0', 'description'=>__('Set a trial length and enter 0 for a free trial.', 'waffo-pancake-for-woocommerce')]);
        woocommerce_wp_checkbox(['id'=>'waffo_codes', 'label'=>__('Pancake coupons', 'waffo-pancake-for-woocommerce'),
            'value'=>!empty($config['codes'])?'yes':'no', 'description'=>__('Accept discount codes at the Pancake checkout.', 'waffo-pancake-for-woocommerce')]);
        woocommerce_wp_text_input(['id'=>'waffo_group','label'=>__('Plan group', 'waffo-pancake-for-woocommerce'),
            'value'=>$config['group'] ?? '', 'description'=>__('Enter the same group name on eligible plans to allow switching. Leave blank to disable.', 'waffo-pancake-for-woocommerce')]);
        $selected = Access::pages($post->ID);
        echo '<p class="form-field"><label for="waffo_pages">' . esc_html__('Member pages', 'waffo-pancake-for-woocommerce')
            . '</label><select multiple class="wc-enhanced-select" id="waffo_pages" name="waffo_pages[]">';
        foreach (get_pages(['post_status'=>'publish']) as $page) {
            if (Access::selectable($page->ID)) {
                printf('<option value="%d"%s>%s</option>', absint($page->ID), selected(in_array($page->ID, $selected, true),true,false), esc_html($page->post_title));
            }
        }
        echo '</select><span class="description">' .
            esc_html__('Changes affect existing subscribers. Removing the last plan makes a page public. Exclude these pages from shared caches. Media URLs are not protected.', 'waffo-pancake-for-woocommerce') . '</span></p>';
        $offer = Offer::read($product);
        if ($offer) {
            $mapping = Catalog::mapping($offer);
            echo '<p>' . esc_html(Settings::environment() . ' · ' . ($mapping['id'] ?? (!empty($mapping['operation'])
                ? __('Check the product in Pancake before retrying.', 'waffo-pancake-for-woocommerce')
                : __('Created at first checkout', 'waffo-pancake-for-woocommerce')))) . '</p>';
        }
        echo '</div>';
    }

    public static function save(\WC_Product $product): void
    {
        $id = $product->get_id();
        if (empty($_POST['waffo_offer_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['waffo_offer_nonce'])), 'waffo_offer_' . $id)
            || !current_user_can('edit_post', $id)) {
            return;
        }
        $pages = array_map('absint', (array)($_POST['waffo_pages'] ?? []));
        if (empty($_POST['waffo_recurring'])) {
            if (Access::pages($id) || Records::find([Records::OPEN=>'yes','_waffo_native_product'=>$id], 1)) {
                \WC_Admin_Meta_Boxes::add_error(__('Remove protected pages and end existing subscriptions before changing the product type.', 'waffo-pancake-for-woocommerce'));
                return;
            }
            $product->delete_meta_data(Offer::KEY);
            return;
        }
        $days = filter_var(wp_unslash($_POST['waffo_days'] ?? '0'), FILTER_VALIDATE_INT);
        $trial = sanitize_text_field(wp_unslash($_POST['waffo_trial'] ?? ''));
        $config = [
            'period'=>sanitize_key(wp_unslash($_POST['waffo_interval'] ?? '')),
            'days'=>$days === false ? -1 : $days,
            'trial'=>$trial === '' ? '0' : wc_format_decimal($trial),
            'group'=>sanitize_text_field(wp_unslash($_POST['waffo_group'] ?? '')),
            'codes'=>isset($_POST['waffo_codes']),
        ];
        if (!$product->is_type('simple') || !$product->is_virtual() || $product->is_downloadable() || $product->is_on_sale()
            || !Offer::valid($config + ['price'=>$product->get_regular_price(), 'currency'=>get_woocommerce_currency()])) {
            \WC_Admin_Meta_Boxes::add_error(__('Use a virtual simple product with a regular price, no sale or download, and a trial price below the regular price.', 'waffo-pancake-for-woocommerce'));
            if (!$product->get_meta(Offer::KEY)) {
                $product->set_status('draft');
            }
            return;
        }
        try {
            Access::protect($id, $pages);
        } catch (\RuntimeException $e) {
            \WC_Admin_Meta_Boxes::add_error(__('Member pages were not saved. Review their visibility and save again.', 'waffo-pancake-for-woocommerce'));
            if (!$product->get_meta(Offer::KEY)) {
                $product->set_status('draft');
            }
            return;
        }
        $product->update_meta_data(Offer::KEY, $config);
    }

    private static function description($product): string
    {
        $plan = Offer::read($product);
        if (!$plan) {
            return '';
        }
        foreach (Records::customer(get_current_user_id()) as $order) {
            $old = $order->get_meta(Records::PLAN);
            if (!empty(Records::state($order)['started']) && Offer::related($old, $plan)) {
                $plan['days'] = 0;
                break;
            }
        }
        return Offer::label($plan) . ($plan['codes'] ? ' ' . __('Enter your code at Pancake checkout.', 'waffo-pancake-for-woocommerce') : '');
    }

    public static function summary(): void
    {
        $label = self::description(wc_get_product(get_the_ID()));
        if ($label) {
            echo '<p>' . wp_kses_post($label) . '</p>';
        }
    }

    public static function details(array $details, array $item): array
    {
        $label = self::description($item['data']);
        if ($label) {
            $details[] = ['key'=>__('Subscription', 'waffo-pancake-for-woocommerce'), 'value'=>wp_kses_post($label)];
        }
        return $details;
    }
}
