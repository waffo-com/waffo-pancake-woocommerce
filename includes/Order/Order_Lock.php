<?php
namespace WaffoPancake\Order;

/** Serialize checkout, webhook and reconciliation writes for one parent order. */
final class Order_Lock
{
    public static function run(int|string $id, callable $operation): mixed
    {
        global $wpdb;
        $name = 'waffo_order_lock_' . $id;
        $lease = (time() + 120) . ':' . bin2hex(random_bytes(12));
        // add_option can update an existing row on a race. Only the unique insert wins.
        $previous = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM $wpdb->options WHERE option_name = %s",
            $name
        ));
        $row = ['option_name' => $name, 'option_value' => $lease];
        if ($previous === null) {
            $acquired = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name, $lease
            ));
        } else {
            $acquired = (int) $previous < time() && $wpdb->update(
                $wpdb->options, ['option_value' => $lease], ['option_name' => $name, 'option_value' => $previous]
            );
        }
        if (!$acquired) {
            throw new \RuntimeException('Order update in progress. Retry later.');
        }
        try {
            return $operation();
        } finally {
            $wpdb->delete($wpdb->options, $row);
        }
    }
}
