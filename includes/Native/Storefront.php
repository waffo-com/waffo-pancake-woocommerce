<?php
namespace WaffoPancake\Native;

final class Storefront
{
    public static function register(): void
    {
        add_action('woocommerce_single_product_summary', [self::class,'summary'], 22);
        add_filter('woocommerce_get_item_data', [self::class,'details'], 10, 2);
        add_filter('woocommerce_cart_totals_order_total_html', [self::class,'total']);
    }

    private static function plan($product): array
    {
        $plan = Offer::read($product);
        if (!$plan || !$plan['days']) {
            return $plan;
        }
        if (!Records::eligibility($plan, get_current_user_id())['trial']) {
            $plan['days'] = 0;
        }
        return $plan;
    }

    private static function description(array $plan): string
    {
        return Offer::label($plan) . ($plan['codes'] ? ' ' . __('Enter your code at Pancake checkout.', 'waffo-pancake-for-woocommerce') : '');
    }

    public static function summary(): void
    {
        $plan = self::plan(wc_get_product(get_the_ID()));
        if ($plan) {
            echo '<p>' . wp_kses_post(self::description($plan)) . '</p>';
        }
    }

    public static function details(array $details, array $item): array
    {
        $plan = self::plan($item['data']);
        if ($plan) {
            $details[] = ['key'=>__('Subscription', 'waffo-pancake-for-woocommerce'), 'value'=>wp_kses_post(self::description($plan))];
        }
        return $details;
    }

    public static function cart_terms(): array
    {
        $items = WC()->cart ? WC()->cart->get_cart() : [];
        $item = count($items) === 1 ? reset($items) : null;
        if (!$item || (int)$item['quantity'] !== 1) {
            return [];
        }
        $plan = self::plan($item['data']);
        if (!Offer::eligible($item['data'], $plan)) {
            return [];
        }
        return [
            'terms'=>self::plain(self::description($plan)),
            'trialLabel'=>self::trial_label($plan),
        ];
    }

    private static function plain(string $html): string
    {
        return html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
    }

    /** Keep the regular price in Woo for gateway validation, including zero-cost trials. */
    private static function trial_label(array $plan): string
    {
        if (!$plan['days']) {
            return '';
        }
        $price = wc_price($plan['trial'], ['currency'=>$plan['currency']]);
        /* translators: 1: amount due today, 2: number of days until the regular rate applies. */
        return sprintf(_n('Due today %1$s · After %2$d day', 'Due today %1$s · After %2$d days',
            $plan['days'], 'waffo-pancake-for-woocommerce'), self::plain($price), $plan['days']);
    }

    public static function total(string $html): string
    {
        $label = self::cart_terms()['trialLabel'] ?? '';
        return $label === '' ? $html : '<strong>' . esc_html($label) . '</strong> ' . $html;
    }
}
