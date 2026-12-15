<?php
namespace WaffoPancake\Webhook;

use WaffoPancake\Api\Waffo_Api_Exception;
use WaffoPancake\Api\Webhook_Client;
use WaffoPancake\Waffo_Settings;

/** One background check per setup or event-list change. No API calls during checkout. */
final class Webhook_Setup
{
    public const HOOK = 'waffo_pancake_configure_webhook';
    private const STATE = 'waffo_pancake_webhook_setup';

    public static function register(): void
    {
        add_action('init', [self::class, 'check_upgrade']);
        add_action('add_option_' . Waffo_Settings::OPTION_NAME, [self::class, 'saved'], 10, 0);
        add_action('update_option_' . Waffo_Settings::OPTION_NAME, [self::class, 'saved'], 10, 0);
        // Saving unchanged gateway settings also lets the merchant retry after fixing permissions.
        add_action('woocommerce_update_options_payment_gateways_' . Waffo_Settings::GATEWAY_ID, [self::class, 'saved'], 30, 0);
        add_action(self::HOOK, [self::class, 'run']);
        add_action('admin_notices', [Webhook_Setup_Notice::class, 'show']);
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
        delete_option(self::STATE);
    }

    public static function status(): string
    {
        return get_option(self::STATE, [])['status'] ?? '';
    }

    public static function url(): string
    {
        return rest_url('waffo-pancake/v1/webhook');
    }

    public static function events(): array
    {
        $native = Waffo_Settings::get('native') === 'yes';
        $events = Webhook_Registration::events($native || Waffo_Settings::get('subscriptions') === 'yes');
        return $native ? array_merge($events, [
            'subscription.plan_changed', 'subscription.plan_change_scheduled', 'subscription.plan_change_failed',
        ]) : $events;
    }

    public static function verified(): bool
    {
        $state = get_option(self::STATE, []);
        return ($state['status'] ?? '') === 'ready' && ($state['key'] ?? '') === self::fingerprint();
    }

    private static function enabled(): bool
    {
        return Waffo_Settings::get('enabled') === 'yes'
            && (Waffo_Settings::get('auto_webhook', 'yes') === 'yes' || Waffo_Settings::get('native') === 'yes')
            && Waffo_Settings::is_api_configured() && Waffo_Settings::store_id() !== '';
    }

    private static function fingerprint(): string
    {
        return hash('sha256', wp_json_encode([
            Waffo_Settings::store_id(), Waffo_Settings::environment(), Waffo_Settings::get('merchant_id'),
            self::url(), self::events(), wp_get_environment_type(),
        ]));
    }

    public static function saved(): void
    {
        self::queue(true);
    }

    public static function check_upgrade(): void
    {
        self::queue(false);
    }

    private static function queue(bool $saved): void
    {
        $state = get_option(self::STATE, []);
        if (!self::enabled()) {
            if ($state) {
                self::deactivate();
            }
            return;
        }

        $key = self::fingerprint();
        $same = ($state['key'] ?? '') === $key;
        if ($same && !$saved && ($state['status'] !== 'pending' || wp_next_scheduled(self::HOOK))) {
            return;
        }
        // An upgrade may extend an existing subscription but never point production traffic at a clone.
        $job = [
            'key' => $key, 'status' => 'pending', 'attempt' => 0,
            'operation' => wp_generate_uuid4(), 'create' => $saved,
        ];
        if ($same && $state['status'] === 'pending') {
            $job = $state;
            $job['create'] = $saved || $state['create'];
        }
        self::schedule($job, 0);
    }

    private static function schedule(array $job, int $delay): void
    {
        update_option(self::STATE, $job, false);
        if (!wp_next_scheduled(self::HOOK) && !wp_schedule_single_event(time() + $delay, self::HOOK)) {
            self::finish($job, 'scheduler');
        }
    }

    public static function run(): void
    {
        $job = get_option(self::STATE, []);
        if (($job['status'] ?? '') !== 'pending' || !self::enabled() || $job['key'] !== self::fingerprint()) {
            return;
        }
        try {
            $status = self::configure($job);
        } catch (Waffo_Api_Exception $e) {
            $retry = $e->is_retryable() || $e->getErrorCode() === 'unconfirmed'
                || ($e->getStatusCode() === 0 && $e->getErrorCode() !== 'invalid_key');
            if ($retry && $job['attempt'] < 2 && self::current($job)) {
                $job['attempt']++;
                self::schedule($job, 60 * $job['attempt']);
                return;
            }
            $status = match (true) {
                $e->getErrorCode() === 'environment_mismatch' => 'environment',
                $e->getStatusCode() === 403 => 'permission',
                $e->getStatusCode() === 401 || $e->getErrorCode() === 'invalid_key' => 'credentials',
                default => 'failed',
            };
        } catch (\Throwable $e) {
            $status = 'failed';
        }
        self::finish($job, $status);
    }

    private static function configure(array $job): string
    {
        $url = self::url();
        $mode = Waffo_Settings::environment();
        if (!self::public_destination($url)) {
            return 'https';
        }
        if ($mode === 'prod' && wp_get_environment_type() !== 'production') {
            return 'environment';
        }
        $client = new Webhook_Client(Waffo_Settings::make_api_client(), Waffo_Settings::store_id(), $mode);
        $plan = Webhook_Registration::plan($client->all(), $url, $mode === 'test', self::events(), $job['create']);
        if ($plan['status'] === 'write' && Waffo_Settings::get('auto_webhook', 'yes') !== 'yes') {
            return 'manual';
        }
        if ($plan['status'] !== 'write' || !self::current($job)) {
            return $plan['status'];
        }
        $client->save($plan['url'], $plan['events'], $plan['id'], $job['operation']);
        return 'ready';
    }

    private static function public_destination(string $url): bool
    {
        $parts = wp_parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (!$host || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['fragment'])
            || $host !== strtolower((string) wp_parse_url(get_option('home'), PHP_URL_HOST))
            || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.localhost')) {
            return false;
        }
        $ip = trim($host, '[]');
        return !filter_var($ip, FILTER_VALIDATE_IP)
            || (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private static function current(array $job): bool
    {
        return get_option(self::STATE, []) === $job && self::enabled() && $job['key'] === self::fingerprint();
    }

    private static function finish(array $job, string $status): void
    {
        if (self::current($job)) {
            update_option(self::STATE, ['key' => $job['key'], 'status' => $status], false);
        }
    }
}
