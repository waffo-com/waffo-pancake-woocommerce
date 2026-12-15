<?php
namespace WaffoPancake\Webhook;

final class Webhook_Setup_Notice
{
    public static function show(): void
    {
        if (!current_user_can('manage_woocommerce') || !in_array(get_current_screen()?->id, [
            'plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-admin',
        ], true)) {
            return;
        }
        $status = Webhook_Setup::status();
        if (in_array($status, ['', 'pending', 'ready'], true)) {
            return;
        }
        $link = admin_url('admin.php?page=wc-settings&tab=checkout&section=waffo_pancake');
        echo '<div class="notice notice-warning"><p><strong>Waffo Pancake</strong> '
            . esc_html(self::message($status)) . ' <a href="' . esc_url($link) . '">'
            . esc_html__('Review webhook settings', 'waffo-pancake-for-woocommerce') . '</a></p></div>';
    }

    public static function description(): string
    {
        $status = Webhook_Setup::status();
        $native = \WaffoPancake\Waffo_Settings::get('native') === 'yes';
        $text = $native || \WaffoPancake\Waffo_Settings::get('auto_webhook', 'yes') === 'yes'
            ? self::message($status)
            : __('Automatic setup is off. Existing webhooks are unchanged.', 'waffo-pancake-for-woocommerce');
        if ($native && !\WaffoPancake\Native\Offer::environment_matches()) {
            $text .= ' ' . __('Built-in subscriptions are unavailable. Use Test on a local, development or staging WordPress site, and Production on a production site.', 'waffo-pancake-for-woocommerce');
        }
        if ($status !== 'ready') {
            $text .= ' ' . __('For manual setup, use Waffo Dashboard → Settings → Webhooks. Select HTTP and the matching Test or Production environment. Save gateway settings to retry.', 'waffo-pancake-for-woocommerce');
        }
        return esc_html($text) . '<br><code>' . esc_html(Webhook_Setup::url()) . '</code><br>'
            . esc_html(implode(', ', Webhook_Setup::events()));
    }

    private static function message(string $status): string
    {
        return match ($status) {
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
