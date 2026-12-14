# Waffo Pancake for WooCommerce

WooCommerce payment gateway for [Waffo Pancake](https://pancake.waffo.ai), the
Merchant of Record for software and digital products. Buyers are redirected to
the Waffo hosted checkout. Signed webhooks update orders, with a polling fallback.

## Installation

1. Install and activate WooCommerce.
2. In WordPress, go to **Plugins → Add New Plugin** and search for **Waffo Pancake**.
3. Find [Waffo Pancake for WooCommerce](https://wordpress.org/plugins/waffo-pancake-for-woocommerce/), click **Install Now**, then **Activate**.
4. Follow the [official setup guide](https://wordpress.org/plugins/waffo-pancake-for-woocommerce/#installation) to configure payments, register the webhook and link your products.
5. Complete a [test payment](https://docs.waffo.ai/features/test-mode) and check the order in WooCommerce before switching to production.

For a manual installation, download the ZIP from the WordPress.org page and upload it under **Plugins → Add New Plugin → Upload Plugin**. GitHub's source archives omit the Composer autoloader.

## Supported in 0.1.3

- One linked simple product per order, including multiple units. Check out different products separately.
- Classic and block checkout, WooCommerce discounts and High-Performance Order Storage (HPOS).
- Refund requests from the WooCommerce order screen.

This release supports one-time payments only. Variable products and subscriptions are unsupported.
Link each product to an active one-time product in the configured Waffo store. Apply discounts in WooCommerce before continuing to the hosted checkout.

> **Refunds** are processed asynchronously. WooCommerce records a submitted refund immediately.
> If Pancake sends `refund.failed`, the plugin removes the failed refund record and restores the order status.
> Check the final refund status in the Waffo Dashboard.

## What it does

- `WC_Payment_Gateway` integration: settings page, checkout option, refunds
- RSA-SHA256 request signing, webhook signature verification, `eventType`+`eventId` dedup
- Webhook → order status mapping with a WP-Cron reconciler as fallback
  (every 15 minutes, looks up unpaid orders by `orderMerchantExternalId`)

## Configuration

WooCommerce → Settings → Payments → Waffo Pancake:

| Setting | Where to find it |
|---------|------------------|
| Environment | Must match the environment your API key was created in. Selects the webhook verification key; API requests always go to `https://api.waffo.ai`. |
| Merchant ID / Private Key | Waffo Dashboard → API & Development. Create the key in Test or Production. |
| Store ID | Waffo Dashboard → store settings (`STO_xxx`). Required for webhook authorization and the reconciliation job. |
| Waffo Tax Category | Tax category sent in `priceSnapshot`; prices are assumed tax-inclusive. |

Then register the webhook in Waffo Dashboard → Settings → Webhooks, channel
`http`, URL:

```
https://your-store.example/wp-json/waffo-pancake/v1/webhook
```

Subscribe at least to `order.completed`, `refund.succeeded` and `refund.failed`.
Each WooCommerce product that uses this gateway needs its Waffo Product ID set
in the product edit screen.

## Requirements

PHP 8.1+, WordPress with WooCommerce. Composer for development.

## Release

Merging into `main` does not publish a release. To publish a tested revision:

1. Update the plugin header, `WAFFO_PANCAKE_WC_VERSION`, the stable tag and the changelog in `readme.txt`.
2. Run [Publish to WordPress.org](https://github.com/waffo-com/waffo-pancake-woocommerce/actions/workflows/publish-wordpress.yml) on `main` with the version and **dry run** selected. Review the SVN changes.
3. Push the matching Git tag (for example, `v0.1.3`). The workflow checks the version, runs PHPUnit, builds with production dependencies, publishes to SVN and verifies the tagged files.
4. Verify the public listing and downloadable ZIP. A GitHub Release and its ZIP attachment are separate from the WordPress.org workflow.

For screenshots, icons and listing text only, update `.wordpress-org/` and `readme.txt` on `main`, then run [Update WordPress.org listing](https://github.com/waffo-com/waffo-pancake-woocommerce/actions/workflows/update-wordpress-listing.yml) for the existing stable version.

## Development

```bash
composer install
vendor/bin/phpunit
```

On a disposable WooCommerce site with the packaged plugin active, run the integration checks from the repository root. They create fixture orders and use simulated responses.

```bash
wp eval-file tests/Integration/webhook-authorization.php --path=/path/to/wordpress
wp eval-file tests/Integration/checkout.php --path=/path/to/wordpress
```

## Related

- [`@waffo/pancake-migrate`](https://github.com/waffo-com/waffo-pancake-migrate) — move your catalog from Stripe / Creem
- [TypeScript SDK](https://github.com/waffo-com/waffo-pancake-sdk-ts) · [Go SDK](https://github.com/waffo-com/waffo-pancake-sdk-go) · [Next.js checkout](https://github.com/waffo-com/waffo-pancake-sdk-nextjs)
- [Developer docs](https://docs.waffo.ai)

## License

GPL-2.0-or-later, as required by WordPress.org. See [LICENSE](./LICENSE).
