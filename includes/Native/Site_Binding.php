<?php
namespace WaffoPancake\Native;

use WaffoPancake\Api\Native_Client;
use WaffoPancake\Waffo_Settings as Settings;
use WaffoPancake\Webhook\Webhook_Setup;

/** Keep order, catalog and trial identities stable across an explicitly confirmed move. */
final class Site_Binding
{
    public static function register(): void
    {
        add_action('init', [self::class, 'remember']);
        add_action('admin_notices', [self::class, 'notice']);
        add_action('admin_post_waffo_confirm_move', [self::class, 'confirm']);
    }

    private static function merchant(): string
    {
        return implode('|', [Settings::get('merchant_id'), Settings::store_id(), Settings::environment()]);
    }

    private static function key(): string
    {
        return 'waffo_site_' . hash('sha256', self::merchant());
    }

    private static function location(): string
    {
        return hash('sha256', home_url('/') . '|' . self::merchant());
    }

    public static function remember(): void
    {
        if (!Settings::store_id() || !Settings::environment_matches() || get_option(self::key())) {
            return;
        }
        $location = self::location();
        // A 0.1.8/9 site may have been moved before upgrading. Do not silently adopt a copy.
        $ids = Records::find(['_waffo_native_mode' => Settings::environment()], 1);
        $prior = $ids ? wc_get_order($ids[0]) : null;
        if ($prior && \WaffoPancake\Order\Checkout_Attempt::belongs_to_store($prior)) {
            $location = $prior->get_meta(Records::SCOPE) ?: $location;
        }
        add_option(self::key(), ['location'=>$location, 'scope'=>$location], '', false);
    }

    public static function moved(): bool
    {
        $site = get_option(self::key());
        return $site && $site['location'] !== self::location();
    }

    public static function scope(): string
    {
        return get_option(self::key())['scope'] ?? self::location();
    }

    public static function notice(): void
    {
        if (!current_user_can('manage_woocommerce') || !self::moved()) {
            return;
        }
        echo '<div class="notice notice-warning"><p>' . esc_html__(
            'Pancake subscriptions paused on this copy. For a permanent move only, stop the previous site, check its webhook, then save the gateway settings and verify the new callback. Leave staging copies paused.',
            'waffo-pancake-for-woocommerce'
        ) . '</p>';
        if (Webhook_Setup::verified() && Settings::environment_matches()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="waffo_confirm_move">';
            wp_nonce_field('waffo_move_' . self::location());
            submit_button(__('I have stopped the old site. Restore subscriptions here.', 'waffo-pancake-for-woocommerce'), 'secondary');
            echo '</form>';
        }
        echo '</div>';
    }

    public static function confirm(): void
    {
        check_admin_referer('waffo_move_' . self::location());
        try {
            self::restore();
        } catch (\Throwable $e) {
            wp_die(esc_html__('Could not verify this move. Check the original store and webhook settings.', 'waffo-pancake-for-woocommerce'));
        }
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=waffo_pancake'));
        exit;
    }

    public static function restore(): void
    {
        if (!current_user_can('manage_woocommerce') || !self::moved() || !Settings::environment_matches()
            || !Webhook_Setup::verified()) {
            throw new \RuntimeException('Move not verified.');
        }
        $client = new Native_Client();
        $client->verify_store();
        $ids = Records::find([Records::SCOPE=>self::scope(), Records::OPEN=>'yes'], 1);
        if ($ids) {
            $order = wc_get_order($ids[0]);
            $state = Records::state($order);
            if (!empty($state['id'])) {
                $row = $client->lookup((string)$order->get_id(), \WaffoPancake\Order\Checkout_Attempt::reference($order), $state['id']);
                if (!$row || $row['id'] !== $state['id']) {
                    throw new \RuntimeException('Could not verify the original subscription.');
                }
            }
        }
        if (!update_option(self::key(), ['location'=>self::location(), 'scope'=>self::scope()], false)) {
            throw new \RuntimeException('Could not save site binding.');
        }
    }
}
