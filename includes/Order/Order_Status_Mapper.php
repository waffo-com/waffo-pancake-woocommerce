<?php
namespace WaffoPancake\Order;

class Order_Status_Mapper
{
    private const EVENT_TO_STATUS = [
        'order.completed'                    => 'processing',
        'subscription.activated'             => 'active',
        'subscription.recovered'             => 'active',
        'subscription.renewed'               => 'active',
        'subscription.canceling'             => 'pending-cancel',
        'subscription.uncanceled'            => 'active',
        'subscription.canceled'              => 'cancelled',
        'subscription.past_due'              => 'on-hold',
    ];

    public static function subscription_events(): array
    {
        return array_values(array_filter(array_keys(self::EVENT_TO_STATUS),
            static fn (string $type) => str_starts_with($type, 'subscription.')));
    }

    public static function for_event(string $event_type): ?string
    {
        return self::EVENT_TO_STATUS[$event_type] ?? null;
    }
}
