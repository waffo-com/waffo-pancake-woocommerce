<?php
namespace WaffoPancake\Native;

use WaffoPancake\Order\Order_Lock;

/** Page IDs are independent of product visibility. Removing a product must not expose its pages. */
final class Access
{
    private const RULES = 'waffo_native_pages';

    public static function register(): void
    {
        add_action('template_redirect', [self::class,'cache'], 0);
        add_filter('the_posts', [self::class,'filter'], 1);
        add_filter('the_content', [self::class,'content'], 1);
        add_filter('get_the_excerpt', [self::class,'excerpt'], 99, 2);
        add_filter('rest_prepare_page', [self::class,'rest'], 10, 2);
        add_filter('rest_prepare_revision', [self::class,'rest'], 10, 2);
        add_filter('wp_headers', [self::class,'headers']);
    }

    public static function selectable(int $id): bool
    {
        return get_post_type($id) === 'page' && get_post_status($id) === 'publish'
            && !in_array($id, array_map('intval', [
                get_option('page_on_front'), get_option('page_for_posts'), get_option('wp_page_for_privacy_policy'),
                wc_get_page_id('shop'),wc_get_page_id('cart'),wc_get_page_id('checkout'),wc_get_page_id('myaccount'),
            ]), true) && current_user_can('edit_post', $id);
    }

    public static function pages(int $product): array
    {
        $ids = [];
        foreach (get_option(self::RULES, []) as $page=>$products) {
            if (in_array($product, $products, true)) {
                $ids[] = (int)$page;
            }
        }
        return $ids;
    }

    public static function protect(int $product, array $pages): void
    {
        Order_Lock::run('member_pages', static function () use ($product, $pages) {
            wp_cache_delete(self::RULES, 'options');
            if (isset(wp_cache_get('notoptions', 'options')[self::RULES])) {
                wp_cache_delete('notoptions', 'options');
            }
            self::save_pages($product, $pages);
        });
    }

    private static function save_pages(int $product, array $pages): void
    {
        $rules = get_option(self::RULES, []);
        $affected = array_unique(array_merge(self::pages($product), $pages));
        foreach ($affected as $page) {
            if (!self::selectable($page)) {
                continue;
            }
            $products = array_values(array_diff($rules[$page] ?? [], [$product]));
            if (in_array($page, $pages, true)) {
                $products[] = $product;
            }
            if ($products) {
                $rules[$page] = $products;
            } else {
                unset($rules[$page]);
            }
        }
        if ($rules === get_option(self::RULES, [])) {
            return;
        }
        if (!update_option(self::RULES, $rules, false)) {
            throw new \RuntimeException('Could not save member page permissions.');
        }
        foreach ($affected as $id) {
            clean_post_cache($id);
        }
    }

    public static function allowed(int $id): bool
    {
        $products = get_option(self::RULES, [])[$id] ?? [];
        if (!$products || current_user_can('edit_post', $id)) {
            return true;
        }
        foreach (Records::customer(get_current_user_id(), $products) as $order) {
            if (in_array($order->get_meta(Records::PLAN)['product'], $products, true)
                && Payments::access(Records::state($order), time())) {
                return true;
            }
        }
        return false;
    }

    public static function cache(): void
    {
        if (isset(get_option(self::RULES, [])[get_queried_object_id()])) {
            wc_nocache_headers();
        }
    }

    public static function headers(array $headers): array
    {
        if (get_option(self::RULES, []) && is_user_logged_in()) {
            return array_merge($headers, wp_get_nocache_headers());
        }
        return $headers;
    }

    public static function filter(array $posts): array
    {
        if (!get_option(self::RULES, [])) {
            return $posts;
        }
        foreach ($posts as $key=>$post) {
            if ($post instanceof \WP_Post && $post->post_type === 'page' && !self::allowed($post->ID)) {
                $copy = clone $post;
                $copy->post_content = self::prompt($post->ID);
                $copy->post_excerpt = $copy->post_content_filtered = '';
                $posts[$key] = $copy;
            }
        }
        return $posts;
    }

    private static function prompt(int $id): string
    {
        $html = '<p>' . esc_html__('An active subscription is required to view this page.', 'waffo-pancake-for-woocommerce') . '</p>';
        if (!is_user_logged_in()) {
            $html .= '<p><a href="' . esc_url(wp_login_url(get_permalink($id))) . '">' . esc_html__('Sign in', 'waffo-pancake-for-woocommerce') . '</a></p>';
        }
        foreach (get_option(self::RULES, [])[$id] ?? [] as $product) {
            if (get_post_status($product) === 'publish') {
                $html .= '<p><a href="' . esc_url(get_permalink($product)) . '">' . esc_html(get_the_title($product)) . '</a></p>';
            }
        }
        return $html;
    }

    public static function content(string $content): string
    {
        $id = (int)get_the_ID();
        return self::allowed($id) ? $content : self::prompt($id);
    }

    public static function excerpt(string $text, $post): string
    {
        return $post && !self::allowed($post->ID) ? '' : $text;
    }

    public static function rest($response, $post)
    {
        $id = $post->post_type === 'revision' ? $post->post_parent : $post->ID;
        if (!isset(get_option(self::RULES, [])[$id])) {
            return $response;
        }
        if (!self::allowed($id)) {
            return new \WP_REST_Response(['code'=>'waffo_members_only',
                'message'=>__('Subscription required.', 'waffo-pancake-for-woocommerce')], 403,
                ['Cache-Control'=>'private, no-store']);
        }
        $response->header('Cache-Control','private, no-store');
        return $response;
    }
}
