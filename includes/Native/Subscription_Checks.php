<?php
namespace WaffoPancake\Native;

use WaffoPancake\Waffo_Settings as Settings;

/** Action Scheduler supplements the slow sweep with precise deadline and retry jobs. */
final class Subscription_Checks
{
    public const CHECK = 'waffo_pancake_check_subscription';
    private const SWEEP = 'waffo_pancake_continue_sweep';
    private const GROUP = 'waffo-pancake';

    public static function register(): void
    {
        add_action(self::CHECK, [self::class, 'check'], 10, 3);
        add_action(self::SWEEP, [self::class, 'resume']);
    }

    public static function at(int $id, int $due, int $attempt = 0): void
    {
        $when = $attempt ? time() + min(HOUR_IN_SECONDS, 60 * 2 ** ($attempt - 1)) : $due;
        as_schedule_single_action($when, self::CHECK, [$id, $due, $attempt], self::GROUP, true);
    }

    public static function check(int $id, int $due, int $attempt): void
    {
        $order = wc_get_order($id);
        if (!Records::owns($order) || !Records::ongoing($order)) {
            return;
        }
        $state = Records::state($order);
        if (($state['end'] ?? 0) > max(time(), $due) && !$attempt) {
            return;
        }
        $failed = false;
        try {
            Subscriptions::refresh($id);
            $order = wc_get_order($id);
            if (!Records::ongoing($order) || (Records::state($order)['end'] ?? 0) > time()) {
                return;
            }
        } catch (\Throwable $e) {
            $failed = true;
            Settings::log('warning', 'Pancake scheduled check failed for order #' . $id);
        }
        if ($attempt < 8) {
            self::at($id, $due, $attempt + 1);
        }
        if ($failed) {
            Membership::expire($id);
        }
    }

    public static function continue_sweep(int $cursor): void
    {
        if ($cursor) {
            as_schedule_single_action(time() + 15, self::SWEEP, [$cursor], self::GROUP, true);
        }
    }

    public static function resume(int $cursor): void
    {
        if ($cursor === (int)get_option('waffo_native_cursor')) {
            Subscriptions::batch();
        }
    }

    public static function deactivate(): void
    {
        delete_option('waffo_refund_checks_enabled');
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], self::GROUP);
        }
    }
}
