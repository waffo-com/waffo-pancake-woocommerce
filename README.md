# Waffo Pancake for WooCommerce

WooCommerce payment gateway for [Waffo Pancake](https://pancake.waffo.ai), the
Merchant of Record for software and digital products. Buyers are redirected to
the Waffo hosted checkout. Signed webhooks update orders. A polling fallback
is available for one-time payments.

## Installation

1. Install and activate WooCommerce.
2. In WordPress, go to **Plugins → Add New Plugin** and search for **Waffo Pancake**.
3. Find [Waffo Pancake for WooCommerce](https://wordpress.org/plugins/waffo-pancake-for-woocommerce/), click **Install Now**, then **Activate**.
4. Follow the [official setup guide](https://wordpress.org/plugins/waffo-pancake-for-woocommerce/#installation) to configure payments, register the webhook and link your products.
5. Complete a [test payment](https://docs.waffo.ai/features/test-mode) and check the order in WooCommerce before switching to production.

For a manual installation, download the ZIP from the WordPress.org page and upload it under **Plugins → Add New Plugin → Upload Plugin**. GitHub's source archives omit the Composer autoloader.

## Supported in 0.1.5

- One linked simple product per order, including multiple units. Check out different products separately.
- Classic and block checkout, WooCommerce discounts and High-Performance Order Storage (HPOS).
- Refund requests from the WooCommerce order screen.

For one-time purchases, link each simple product to an active one-time product in the configured Waffo store. Apply discounts in WooCommerce before continuing to the hosted checkout. Variable products are unsupported.

[Fixed-price subscriptions](#subscription-testing) are an opt-in beta. They require the separate WooCommerce Subscriptions extension and subscription webhooks. Updating this gateway leaves new subscription sign-ups disabled by default.

> **Refunds** are processed asynchronously. WooCommerce records a submitted refund immediately.
> If Pancake sends `refund.failed`, the plugin removes the failed refund record and restores the order status.
> A failed line-item refund restores the remaining downloads and original expiry. A full refund of the latest subscription payment only ends pending-cancel access after confirmation.
> Wait for the previous refund to finish and check the final result in the Waffo Dashboard.

## Upgrading to 0.1.5

Add `checkout.expired` to your existing Pancake webhook to close unpaid checkouts. Buyers can then start a new order. Check the order notes if a payment arrives after cancellation or the amount, currency or checkout reference differs. Review any older failed refunds manually. Download snapshots are taken when a new refund is submitted.

## What it does

- `WC_Payment_Gateway` integration: settings page, checkout option, refunds
- RSA-SHA256 request signing, webhook signature verification, `eventType`+`eventId` dedup
- Webhook → order status mapping with a WP-Cron reconciler as fallback
  (every 15 minutes, looks up unpaid one-time orders by `orderMerchantExternalId`)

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

Subscribe at least to `checkout.expired`, `order.completed`, `refund.succeeded` and `refund.failed`.
Each WooCommerce product that uses this gateway needs its Waffo Product ID set
in the product edit screen.

## Subscription testing

Keep production sign-ups disabled until you test on an isolated store. Turning off new sign-ups leaves existing subscriptions running in Pancake.

1. Install [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) on an isolated test store with HTTPS checkout and a webhook endpoint. Use the Pancake Test environment and a Test API key. The extension must allow automatic renewals. A copy of a live store can be locked to manual renewals.
2. Create one simple subscription and enter the ID of an active Pancake subscription in the same store. Match the currency and billing interval. Weekly, monthly, quarterly and yearly plans are supported. The initial total and recurring total must match. Use one unit with no trial, coupon, sign-up fee, scheduled end or synchronized billing date.
3. In addition to the one-time and refund events, subscribe to `subscription.activated`, `subscription.payment_succeeded`, `subscription.renewed`, `subscription.past_due`, `subscription.recovered`, `subscription.canceling`, `subscription.uncanceled` and `subscription.canceled`. Subscription updates depend on delivery of these [webhooks](https://docs.waffo.ai/api-reference/webhooks).
4. Under **WooCommerce → Settings → Payments → Waffo Pancake**, enable fixed-price subscriptions. Complete a test checkout and check the first transaction ID. Use [Test Mode](https://docs.waffo.ai/features/test-mode) to simulate a renewal, failure and recovery. Verify one WooCommerce order per charge. Cancel through WooCommerce and check the cancellation in Pancake.
5. Check missed deliveries in the Pancake dashboard. Review the remote subscription before retrying a cancellation. Plan switches and changes to renewal amounts or dates are outside this integration.

The gateway checks the linked product type and store before creating a session. Every checkout includes a unique reference. For subscriptions the gateway disables trials and hosted promotion codes and sends the Pancake subscription order ID when requesting cancellation. Pancake schedules the charges. WooCommerce records payments and uses the exact billing period end returned by the Pancake API to schedule access after cancellation. The 15-minute order check only covers one-time payments.

## Requirements

PHP 8.1+, WordPress with WooCommerce. Composer for development.

## Release

Merging into `main` does not publish a release. To publish a tested revision:

1. Update the plugin header, `WAFFO_PANCAKE_WC_VERSION`, the stable tag and the changelog in `readme.txt`.
2. Run [Publish to WordPress.org](https://github.com/waffo-com/waffo-pancake-woocommerce/actions/workflows/publish-wordpress.yml) on `main` with the version and **dry run** selected. Review the SVN changes.
3. Push the matching Git tag (for example, `v0.1.5`). The workflow checks the version, runs PHPUnit and the WooCommerce integration suites, builds with production dependencies, publishes to SVN and verifies the tagged files.
4. Verify the public listing and downloadable ZIP. A GitHub Release and its ZIP attachment are separate from the WordPress.org workflow.

For screenshots, icons and listing text only, update `.wordpress-org/` and `readme.txt` on `main`, then run [Update WordPress.org listing](https://github.com/waffo-com/waffo-pancake-woocommerce/actions/workflows/update-wordpress-listing.yml) for the existing stable version.

## Development

CI tests a production build on WordPress and WooCommerce with MySQL. The subscription suite uses the public Subscriptions Core with simulated gateway eligibility. Test the commercial extension separately before enabling sign-ups.

```bash
composer install
vendor/bin/phpunit
```

On a disposable WordPress installation with WooCommerce and this build active, run the following from the repository root. The scripts create fixture orders and suppress email. The subscription test requires the extension and uses simulated API responses.

```bash
wp eval-file tests/Integration/reconciliation.php --path=/path/to/wordpress
wp eval-file tests/Integration/webhook-authorization.php --path=/path/to/wordpress
wp eval-file tests/Integration/checkout.php --path=/path/to/wordpress
wp eval-file tests/Integration/subscriptions.php --path=/path/to/wordpress
```

## Related

- [`@waffo/pancake-migrate`](https://github.com/waffo-com/waffo-pancake-migrate) — move your catalog from Stripe / Creem
- [TypeScript SDK](https://github.com/waffo-com/waffo-pancake-sdk-ts) · [Go SDK](https://github.com/waffo-com/waffo-pancake-sdk-go) · [Next.js checkout](https://github.com/waffo-com/waffo-pancake-sdk-nextjs)
- [Developer docs](https://docs.waffo.ai)

## License

GPL-2.0-or-later, as required by WordPress.org. See [LICENSE](./LICENSE).
