<?php
namespace WaffoPancake\Native;

use WaffoPancake\Api\Native_Client;
use WaffoPancake\Order\Order_Lock;

final class Catalog
{
    private static function key(array $offer): string
    {
        return '_waffo_product_' . hash('sha256', Offer::scope() . Offer::version($offer));
    }

    public static function mapping(array $offer): array
    {
        return (array) get_post_meta($offer['product'], self::key($offer), true);
    }

    public static function resolve(array $offer): string
    {
        return Order_Lock::run(self::key($offer), static function () use ($offer) {
            $api = new Native_Client();
            $key = self::key($offer);
            $id = $offer['product'];
            // The product may have been loaded before a different buyer saved the mapping.
            wp_cache_delete($id, 'post_meta');
            $mapping = self::mapping($offer);
            if (empty($mapping['operation'])) {
                $mapping = ['operation'=>wp_generate_uuid4(), 'name'=>get_the_title($id), 'created'=>time()];
                if (!update_post_meta($id, $key, $mapping)) {
                    throw new \RuntimeException('Cannot reserve product mapping.');
                }
            }
            if (empty($mapping['id'])) {
                if (time() - $mapping['created'] >= DAY_IN_SECONDS) {
                    throw new \RuntimeException('Unconfirmed product. Check the Pancake catalog.');
                }
                $mapping['id'] = $api->create($offer, $mapping['name'], $mapping['operation']);
                if (!update_post_meta($id, $key, $mapping)) {
                    throw new \RuntimeException('Cannot persist product mapping.');
                }
            }
            $api->verify_offer($mapping['id'], $offer, $mapping['operation']);
            return $mapping['id'];
        });
    }
}
