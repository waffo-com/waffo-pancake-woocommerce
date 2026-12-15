<?php
namespace WaffoPancake\Native;

use WaffoPancake\Money\Waffo_Money;
use WaffoPancake\Waffo_Settings as Settings;

final class Offer
{
    public const KEY = '_waffo_offer';
    public const PERIODS = ['weekly', 'monthly', 'quarterly', 'yearly'];

    public static function read($product): array
    {
        if (!$product || !method_exists($product, 'get_meta')) {
            return [];
        }
        $config = $product->get_meta(self::KEY);
        if (!is_array($config) || empty($config['period'])) {
            return [];
        }
        $currency = get_woocommerce_currency();
        return [
            'product' => $product->get_id(),
            'period' => $config['period'],
            'price' => Waffo_Money::from_order_total($product->get_regular_price(), $currency),
            'days' => (int) $config['days'],
            'trial' => Waffo_Money::from_order_total((string) $config['trial'], $currency),
            'currency' => $currency,
            'tax' => Settings::get('waffo_tax_category', 'digital_goods'),
            'group' => $config['group'],
            'codes' => !empty($config['codes']),
        ];
    }

    public static function version(array $offer): string
    {
        unset($offer['group'], $offer['codes']);
        ksort($offer);
        return hash('sha256', json_encode($offer, JSON_THROW_ON_ERROR));
    }

    public static function valid(array $offer): bool
    {
        return in_array($offer['period'], self::PERIODS, true)
            && is_numeric($offer['price']) && is_numeric($offer['trial'])
            && Waffo_Money::from_order_total((string)$offer['price'], $offer['currency']) == $offer['price']
            && Waffo_Money::from_order_total((string)$offer['trial'], $offer['currency']) == $offer['trial']
            && $offer['price'] > 0 && $offer['days'] >= 0 && $offer['days'] <= 365
            && $offer['trial'] >= 0 && $offer['trial'] < $offer['price']
            && ($offer['days'] > 0 || $offer['trial'] == 0);
    }

    public static function related(array $a, array $b): bool
    {
        return $a['product'] === $b['product'] || ($a['group'] !== '' && $a['group'] === $b['group']);
    }

    public static function switchable(array $source, array $target): bool
    {
        return $target && $source['product'] !== $target['product'] && self::related($source, $target)
            && $source['currency'] === $target['currency'];
    }

    public static function eligible($product, array $offer): bool
    {
        return $offer && self::valid($offer) && $product->is_type('simple') && $product->is_virtual()
            && !$product->is_downloadable() && !$product->is_on_sale() && $product->get_status() === 'publish'
            && $product->get_price() == $offer['price'] && $product->is_in_stock();
    }

    public static function environment_matches(): bool
    {
        return (Settings::environment() === 'prod') === (wp_get_environment_type() === 'production');
    }

    public static function scope(): string
    {
        return hash('sha256', implode('|', [
            home_url('/'), Settings::get('merchant_id'), Settings::store_id(), Settings::environment(),
        ]));
    }

    public static function label(array $offer): string
    {
        $unit = match ($offer['period']) {
            'weekly' => __('week', 'waffo-pancake-for-woocommerce'),
            'monthly' => __('month', 'waffo-pancake-for-woocommerce'),
            'quarterly' => __('quarter', 'waffo-pancake-for-woocommerce'),
            'yearly' => __('year', 'waffo-pancake-for-woocommerce'),
        };
        /* translators: 1: renewal price, 2: billing interval. */
        $regular = sprintf(__('Renews at %1$s per %2$s until cancelled.', 'waffo-pancake-for-woocommerce'),
            wc_price($offer['price'], ['currency'=>$offer['currency']]), $unit);
        if (!$offer['days']) {
            return $regular;
        }
        /* translators: 1: trial length in days, 2: total price of the trial. */
        return sprintf(__('First %1$d days for %2$s. ', 'waffo-pancake-for-woocommerce'),
            $offer['days'], wc_price($offer['trial'], ['currency'=>$offer['currency']])) . $regular;
    }
}
