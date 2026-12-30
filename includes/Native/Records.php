<?php
namespace WaffoPancake\Native;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WaffoPancake\Order\Checkout_Attempt;
use WaffoPancake\Waffo_Settings as Settings;

final class Records
{
    private const CANDIDATES = 'waffo_membership_candidates';

    public static function register(): void
    {
        wp_cache_add_non_persistent_groups([self::CANDIDATES]);
    }

    public static function invalidate(int $user): void
    {
        wp_cache_delete($user, self::CANDIDATES);
    }

    public const PLAN = '_waffo_native_plan';
    public const SCOPE = '_waffo_native_scope';
    public const STATE = '_waffo_native_state';
    public const CHARGE = '_waffo_native_charge';
    public const OPEN = '_waffo_native_open';

    public static function find(array $conditions, int $limit = -1, int $before = 0): array
    {
        $meta = [];
        foreach ($conditions as $key=>$value) {
            $meta[] = is_array($value) ? ['key'=>$key, 'value'=>$value, 'compare'=>'IN'] : ['key'=>$key, 'value'=>(string)$value];
        }
        $query = ['meta_query'=>$meta, 'orderby'=>'ID', 'order'=>'DESC'];
        if (OrderUtil::custom_orders_table_usage_is_enabled()) {
            if ($before) {
                $query['field_query'] = [['field'=>'id','compare'=>'<','value'=>$before,'type'=>'NUMERIC']];
            }
            return wc_get_orders($query + ['type'=>'shop_order','limit'=>$limit,'return'=>'ids']);
        }
        $query += ['post_type'=>'shop_order','post_status'=>array_keys(wc_get_order_statuses()),
            'posts_per_page'=>$limit, 'fields'=>'ids','no_found_rows'=>true];
        if (!$before) {
            return get_posts($query);
        }
        // WP_Query has no ID range argument. Limit the clause to this single legacy query.
        $orders = new \WP_Query();
        $where = static function ($sql, $request) use ($orders, $before) {
            global $wpdb;
            return $request === $orders ? $sql . $wpdb->prepare(" AND {$wpdb->posts}.ID < %d", $before) : $sql;
        };
        add_filter('posts_where', $where, 10, 2);
        try {
            return $orders->query($query);
        } finally {
            remove_filter('posts_where', $where);
        }
    }

    public static function customer(int $user, array $products = []): array
    {
        if (!$user || !Settings::environment_matches() || Site_Binding::moved()) {
            return [];
        }
        $conditions = [self::SCOPE=>Offer::scope(), '_waffo_native_user'=>$user];
        if ($products) {
            // Only cache candidate IDs, never the access decision or paid-through time.
            $conditions += [self::OPEN=>'yes', '_waffo_native_product'=>$products];
            $cache = wp_cache_get($user, self::CANDIDATES) ?: [];
            $key = md5(wp_json_encode($conditions));
            if (!isset($cache[$key])) {
                $cache[$key] = self::find($conditions);
                wp_cache_set($user, $cache, self::CANDIDATES, MINUTE_IN_SECONDS);
            }
            $ids = $cache[$key];
        } else {
            $ids = self::find($conditions);
        }
        $orders = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (self::owns($order) && $order->get_customer_id() === $user && (!$products || self::ongoing($order))) {
                $orders[] = $order;
            }
        }
        return $orders;
    }

    /** A buyer can use a trial only once across all products in the same plan group. */
    public static function eligibility(array $offer, int $user, int $order = 0, int $previous = 0): array
    {
        if (Site_Binding::moved()) {
            return ['available'=>false, 'trial'=>false];
        }
        $trial = !$previous && $offer['days'] > 0;
        foreach (self::customer($user) as $existing) {
            if (in_array($existing->get_id(), [$order, $previous], true)
                || !Offer::related($existing->get_meta(self::PLAN), $offer)) {
                continue;
            }
            if (self::ongoing($existing)) {
                return ['available'=>false, 'trial'=>false];
            }
            if (!empty(self::state($existing)['started'])) {
                $trial = false;
            }
        }
        return ['available'=>true, 'trial'=>$trial];
    }

    public static function bound($order): bool
    {
        return $order && !Site_Binding::moved() && Settings::environment_matches() && $order->get_payment_method() === Settings::GATEWAY_ID
            && $order->get_meta(self::SCOPE) === Offer::scope()
            && $order->get_meta(self::PLAN) && Checkout_Attempt::reference($order)
            && Checkout_Attempt::belongs_to_store($order);
    }

    public static function owns($order): bool
    {
        return self::bound($order) && $order->get_customer_id() > 0
            && (int)$order->get_meta('_waffo_native_user') === $order->get_customer_id();
    }

    public static function parent($order): ?\WC_Order
    {
        if (!$order instanceof \WC_Order) {
            return null;
        }
        if ($order->get_meta(self::CHARGE)) {
            $order = wc_get_order($order->get_parent_id());
        }
        return $order && $order->get_meta(self::PLAN) ? $order : null;
    }

    public static function state(\WC_Order $order): array
    {
        $state = $order->get_meta(self::STATE);
        return is_array($state) ? $state : [];
    }

    public static function ongoing(\WC_Order $order): bool
    {
        // A local cancellation does not invalidate an outstanding hosted checkout.
        return $order->get_meta(self::OPEN) === 'yes';
    }
}
