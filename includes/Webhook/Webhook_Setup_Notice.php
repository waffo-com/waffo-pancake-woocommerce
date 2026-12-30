<?php
namespace WaffoPancake\Webhook;

use WaffoPancake\Waffo_Settings as Settings;

final class Webhook_Setup_Notice
{
    public static function show(): void
    {
        if (!current_user_can('manage_woocommerce') || !in_array(get_current_screen()?->id, [
            'plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-admin',
        ], true)) {
            return;
        }
        $status = self::status();
        if (in_array($status, ['', 'pending', 'ready'], true)) {
            return;
        }
        $link = Settings::settings_url();
        echo '<div class="notice notice-warning"><p><strong>Waffo Pancake</strong> '
            . esc_html(self::message($status)) . ' <a href="' . esc_url($link) . '">'
            . esc_html__('Review payment settings', 'waffo-pancake-for-woocommerce') . '</a></p></div>';
    }

    private static function status(): string
    {
        if (Settings::get('enabled') === 'yes') {
            if (!Settings::environment_matches()) {
                return 'site_mode';
            }
            if (!Settings::credentials_ready()) {
                return 'incomplete';
            }
        }
        return Webhook_Setup::status();
    }

    public static function description(): string
    {
        $status = self::status();
        if (in_array($status, ['site_mode', 'incomplete'], true)) {
            return esc_html(self::message($status));
        }
        $text = Settings::get('native') === 'yes' || Settings::get('auto_webhook', 'yes') === 'yes'
            ? self::message($status)
            : __('Automatic setup is off. Existing webhooks are unchanged.', 'waffo-pancake-for-woocommerce');
        if ($status !== 'ready') {
            $text .= ' ' . __('For manual setup, use Waffo Dashboard → Settings → Webhooks. Select HTTP and the matching Test or Production environment. Save gateway settings to retry.', 'waffo-pancake-for-woocommerce');
        }
        return esc_html($text) . '<br><code>' . esc_html(Webhook_Setup::url()) . '</code><br>'
            . esc_html(implode(', ', Webhook_Setup::events()));
    }

    private static function message(string $status): string
    {
        return match ($status) {
            'site_mode' => __('Checkout is hidden. Use Test on an isolated site with WP_ENVIRONMENT_TYPE set to local, development or staging. Use Production and live credentials only on a production site.', 'waffo-pancake-for-woocommerce'),
            'incomplete' => __('Checkout is hidden. Enter your Merchant ID, complete RSA private key and Store ID, then save.', 'waffo-pancake-for-woocommerce'),
            '' => __('Enable the gateway and save your credentials to start automatic setup.', 'waffo-pancake-for-woocommerce'),
            'pending' => __('Webhook check queued. Refresh after the next WP-Cron run.', 'waffo-pancake-for-woocommerce'),
            'ready' => __('Required webhook events confirmed. Check delivery with a test payment.', 'waffo-pancake-for-woocommerce'),
            'permission' => __('Webhook setup requires an owner or admin API key. Configure the events manually or ask your store admin.', 'waffo-pancake-for-woocommerce'),
            'credentials' => __('Check your Pancake merchant ID and private key.', 'waffo-pancake-for-woocommerce'),
            'environment' => __('Check that the API key matches the selected environment. Production setup requires a production site.', 'waffo-pancake-for-woocommerce'),
            'https' => __('Automatic webhook setup requires the public HTTPS address of this store.', 'waffo-pancake-for-woocommerce'),
            'unmatched' => __('No webhook matched this site after upgrading. Verify the address below and save gateway settings to register it.', 'waffo-pancake-for-woocommerce'),
            'manual' => __('Check the webhook address, status and required events in Pancake.', 'waffo-pancake-for-woocommerce'),
            'scheduler' => __('Webhook setup could not be scheduled. Check WP-Cron.', 'waffo-pancake-for-woocommerce'),
            default => __('Webhook setup could not be confirmed. Check the store ID, permissions and existing webhooks in Pancake.', 'waffo-pancake-for-woocommerce'),
        };
    }
}
