<?php
namespace WaffoPancake\Native;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Waffo_Settings as Settings;

final class Records
{
    public const PLAN = '_waffo_native_plan';
    public const SCOPE = '_waffo_native_scope';
    public const STATE = '_waffo_native_state';
    public const CHARGE = '_waffo_native_charge';
    public const OPEN = '_waffo_native_open';

    public static function find(array $conditions, int $limit = -1, int $offset = 0): array
    {
        $meta = [];
        foreach ($conditions as $key=>$value) {
            $meta[] = ['key'=>$key, 'value'=>(string)$value];
        }
        $query = ['meta_query'=>$meta, 'orderby'=>'ID', 'order'=>'DESC', 'offset'=>$offset];
        if (OrderUtil::custom_orders_table_usage_is_enabled()) {
            return wc_get_orders($query + ['type'=>'shop_order','limit'=>$limit,'return'=>'ids']);
        }
        return get_posts($query + ['post_type'=>'shop_order','post_status'=>array_keys(wc_get_order_statuses()),
            'numberposts'=>$limit, 'fields'=>'ids']);
    }

    public static function customer(int $user): array
    {
        if (!$user || !Offer::environment_matches()) {
            return [];
        }
        $ids = self::find([self::SCOPE=>Offer::scope(), '_waffo_native_user'=>$user]);
        $orders = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (self::owns($order) && $order->get_customer_id() === $user) {
                $orders[] = $order;
            }
        }
        return $orders;
    }

    public static function owns($order): bool
    {
        return $order && Offer::environment_matches() && $order->get_payment_method() === Settings::GATEWAY_ID
            && $order->get_meta(self::SCOPE) === Offer::scope()
            && $order->get_meta(self::PLAN) && Checkout_Attempt::belongs_to_store($order)
            && (int)$order->get_meta('_waffo_native_user') === $order->get_customer_id();
    }

    public static function state(\WC_Order $order): array
    {
        $state = $order->get_meta(self::STATE);
        return is_array($state) ? $state : [];
    }

    public static function ongoing(\WC_Order $order): bool
    {
        return $order->get_meta(self::OPEN) === 'yes'
            && !($order->has_status(['cancelled','failed']) && !self::state($order));
    }
}
