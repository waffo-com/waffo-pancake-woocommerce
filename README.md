# Waffo Pancake for WooCommerce

WooCommerce payment gateway for [Waffo Pancake](https://pancake.waffo.ai), the
Merchant of Record for software and digital products. Buyers are redirected to
the Waffo hosted checkout. Signed webhooks update orders. Scheduled checks
also reconcile unpaid one-time orders and built-in subscriptions.

## Installation

1. Install and activate WooCommerce.
2. In WordPress, go to **Plugins → Add New Plugin** and search for **Waffo Pancake**.
3. Find [Waffo Pancake for WooCommerce](https://wordpress.org/plugins/waffo-pancake-for-woocommerce/), click **Install Now**, then **Activate**.
4. Click **Settings** next to the installed plugin. Follow the [official setup guide](https://docs.waffo.ai/integrate/woocommerce) to connect your store, verify your webhook and link products.
5. Complete a [test payment](https://docs.waffo.ai/features/test-mode) on an isolated HTTPS site with `WP_ENVIRONMENT_TYPE` set to `local`, `development` or `staging`. Use Production and live credentials on the production site.

For a manual installation, download the ZIP from the WordPress.org page and upload it under **Plugins → Add New Plugin → Upload Plugin**. GitHub's source archives omit the Composer autoloader.

## Built-in subscriptions

Built-in subscriptions are off by default. WooCommerce and this plugin are sufficient for recurring access to WordPress pages. Existing one-time and WooCommerce Subscriptions products keep their own checkout flows. Existing subscribers stay on their original billing terms.

1. Use an isolated HTTPS site with `WP_ENVIRONMENT_TYPE` set to `local`, `development` or `staging` and Pancake **Test** credentials. In **WooCommerce → Settings → Payments → Waffo Pancake**, enable **Built-in subscriptions**, save and check **Webhook setup**. If you manage webhooks manually, subscribe to every displayed event, then save again to verify. Production credentials require a production WordPress site.
2. Create a **Simple product**, select **Virtual** and **Pancake subscription**, and enter its regular tax-inclusive price. Choose weekly, monthly, quarterly or yearly billing. Leave **Waffo Product ID** blank. The first checkout creates the corresponding Pancake product. Price, trial or cycle changes apply to new sign-ups.
3. For a trial, set the number of days and enter zero for free access or a price below the regular price. Set days to zero to skip the trial. A returning subscriber or a buyer switching plans in the same group does not get another trial.
4. To accept codes created in Pancake, enable **Pancake coupons**. Buyers enter them on the hosted payment page. WooCommerce coupons, sale prices, shipping, additional fees, downloadable products and mixed carts are excluded. A signed-in buyer checks out one unit at a time.
5. Enter the same **Plan group** on products that buyers can switch between. Under **My Account → Pancake subscriptions**, buyers review changes at Pancake checkout, including any credit and the effective date. A scheduled downgrade keeps the current access until the switch. [Canceling a confirmed switch](https://docs.waffo.ai/api-reference/endpoints/subscriptions/cancel-subscription) stops the next plan. The original plan still ends on its scheduled date.
6. Select **Member pages** on each product. Anyone with a qualifying plan can read the page. This setting applies to existing subscribers too. Removing the last plan makes a page public. Purge shared caches and exclude restricted pages and logged-in traffic. This protects standard WordPress page content only. Media links, downloads, third-party course platforms and external apps require separate access controls.

Each verified payment is recorded once in WooCommerce. The original order links to renewals, cancellation and a status check. Signed webhooks and a scheduled check reconcile the same records. Buyers can stop renewal in My Account and retain access until the paid term ends. A confirmed full refund of the current period removes its access. Refunding a payment leaves automatic renewal unchanged.

**Before disabling the plugin**, stop remote billing separately and protect any private pages another way. To pause only new sales, turn off **Built-in subscriptions** and leave the plugin active.

## Supported in 0.1.14

- One virtual simple product per order. Shipping and physical goods are unsupported. One-time purchases can include multiple units.
- [Built-in subscriptions](#built-in-subscriptions) for one unit of a virtual simple product, with optional trials, Pancake discount codes, plan changes and member pages.
- Classic and block checkout and High-Performance Order Storage (HPOS).
- Refund requests from the WooCommerce order screen.

For one-time purchases, link each virtual simple product to an active one-time product in the configured Waffo store. Apply discounts in WooCommerce before continuing to the hosted checkout. Variable products are unsupported.

Stores already using WooCommerce Subscriptions can keep using the [fixed-price integration](#subscription-testing) (beta). That integration requires the separate extension and subscription webhooks.

> **Refunds** are processed asynchronously. WooCommerce records a submitted refund immediately.
> If Pancake sends `refund.failed`, the plugin removes the failed refund record and restores the order status.
> A failed line-item refund restores the remaining downloads and original expiry. A full refund of the latest subscription payment only ends pending-cancel access after confirmation.
> Wait for the previous refund to finish and check the final result in the Waffo Dashboard.

## Upgrading to 0.1.14

Check the site environment before you update. Both classic and block checkout hide Pancake when the site and payment modes do not match, a required credential is missing or the private key cannot be read. This applies to one-time purchases and subscriptions. Review the message in payment settings if the gateway is hidden.

After a successful refund notification from outside WooCommerce, the plugin verifies the refund against Pancake before recording it locally. A full refund closes download access. Do not issue the same refund again. WooCommerce Subscriptions keeps prepaid access until the verified end of the period when cancellation takes effect at period end.

### Upgrading from 0.1.12 or earlier

Waffo hosted checkout is moving to `checkout.waffo.ai`, and test mode to `checkout-sandbox.waffo.ai`. Built-in subscriptions in 0.1.11 and earlier only accept `pancake.waffo.ai` and cannot start or resume checkout on the new addresses. Version 0.1.12 accepts `checkout.waffo.ai` but not the test address. Upgrade before the move. One-time purchases and the WooCommerce Subscriptions integration are unaffected. No settings changes are required.

### Upgrading from 0.1.10 or earlier

Built-in subscriptions keep access through the paid period when Pancake confirms a scheduled cancellation early. Immediate cancellations end access immediately. If an earlier version already closed a membership before its paid period ended, open the original order and click **Check Pancake status** to verify and restore eligible access.

### Upgrading from 0.1.9 or earlier

Use virtual products and check that your API key and plugin environment match. The checkout total and refund amount must be exactly representable in the currency, including whole yen for JPY. Check tax and discount rounding before enabling the gateway.

If a refund request times out, keep the original WooCommerce refund. Use **Order actions → Check Pancake refund** to look up the same request. Action Scheduler retries pending checks. If the ticket cannot be found, verify its reference in Pancake before taking further action. Do not submit the refund again while its outcome is unknown.

**Moving a live store** — stop the previous site and its scheduled jobs. Review the old URL under Pancake webhooks and disable it. On the new site save gateway settings and verify the new HTTPS callback before confirming the permanent move in the WordPress notice. Keep the original merchant, store and environment. Do not confirm the move on a staging copy.

**Extension hooks** — `waffo_pancake_access_granted` and `waffo_pancake_access_revoked` receive the WordPress user ID, product ID, original WooCommerce order ID and paid-through Unix timestamp. These events describe a single subscription. Check other qualifying plans before removing a shared entitlement. Make listeners idempotent. Use WooCommerce → Status → Scheduled Actions to monitor the `waffo-pancake` group. Set up a system cron on low-traffic sites.

## Checkout and account management

Classic and block checkout show eligible buyers the trial charge and the regular price that follows. Under **My Account → Pancake subscriptions**, buyers can check payment status when a checkout link has already been used. Canceling an unpaid order from an older tab leaves a newly paid subscription active.

No settings changes are required for existing products. To offer a new built-in plan, enable **Built-in subscriptions** in the gateway settings, save and check **Webhook setup**. Follow the [setup steps](#built-in-subscriptions) before enabling sales.

### Upgrading from 0.1.6 or earlier

No settings changes are required. If a buyer returns to checkout and pays on a later attempt, the background order check can now recover a missed payment notification. It verifies that the attempts belong to the same checkout and that exactly one payment succeeded. If the records conflict, check the payment history in Pancake before fulfilling the order.

### Upgrading from 0.1.5 or earlier

Enabled stores get a background webhook check on upgrade. For a single active HTTP destination matching the WordPress REST URL, store and environment, the plugin adds missing events including `checkout.expired`. Other events, destinations and secrets stay unchanged. A copied site cannot register a new URL on upgrade. If there is no match, review the address and save the gateway settings to register it.

## What it does

- `WC_Payment_Gateway` integration: settings page, checkout option, refunds
- RSA-SHA256 request signing, webhook signature verification, `eventType`+`eventId` dedup
- Webhook → order status mapping with a WP-Cron reconciler as fallback
  (every 15 minutes, checks unpaid one-time orders and batches of open built-in subscriptions)

## Configuration

WooCommerce → Settings → Payments → Waffo Pancake:

| Setting | Where to find it |
|---------|------------------|
| Environment | Must match the environment your API key was created in. Selects the webhook verification key; API requests always go to `https://api.waffo.ai`. |
| Merchant ID / Private Key | Waffo Dashboard → API & Development. Create the key in Test or Production. |
| Store ID | Waffo Dashboard → store settings (`STO_xxx`). Required for webhook authorization and the reconciliation job. |
| Waffo Tax Category | Tax category sent in `priceSnapshot`; prices are assumed tax-inclusive. |
| Built-in subscriptions | Off by default. Enable to offer subscription plans on virtual simple products. |

### Webhook setup

On your public HTTPS site, enable the gateway, leave **Automatic webhooks** selected and save. The plugin checks the configured store using the merchant API key and registers the site's callback if needed. [Webhook creation](https://docs.waffo.ai/api-reference/endpoints/webhooks/add-webhook) and [updates](https://docs.waffo.ai/api-reference/endpoints/webhooks/update-webhook) require an owner or admin API key. Production setup requires a WordPress production site.

Refresh the payment settings after WP-Cron runs. **Webhook setup** shows the result, callback URL and required events. Test delivery with a test purchase. If the key lacks permission or the existing endpoint is paused or ambiguous, check **Waffo Dashboard → Settings → Webhooks**. Choose HTTP and the matching environment, then copy the exact displayed URL. For manual setup, select `order.completed`, `checkout.expired`, `refund.succeeded` and `refund.failed`.

Saving the settings runs another check. Turning off automatic setup or disabling the gateway leaves remote subscriptions unchanged.

One-time products and products managed by WooCommerce Subscriptions need their Waffo Product ID set in the product edit screen.

## Subscription testing

These steps apply to the separate WooCommerce Subscriptions extension. For the built-in option, follow the setup near the top of this page.

Keep production sign-ups disabled until you test on an isolated store. Turning off new sign-ups leaves existing subscriptions running in Pancake.

1. Install [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) on an isolated test store with HTTPS checkout and a webhook endpoint. Use the Pancake Test environment and a Test API key. The extension must allow automatic renewals. A copy of a live store can be locked to manual renewals.
2. Create one virtual simple subscription and enter the ID of an active Pancake subscription in the same store. Match the currency and billing interval. Weekly, monthly, quarterly and yearly plans are supported. The initial total and recurring total must match. Use one unit with no trial, coupon, sign-up fee, scheduled end or synchronized billing date.
3. Enabling sign-ups adds the subscription events automatically. If configuring manually, also subscribe to `subscription.activated`, `subscription.payment_succeeded`, `subscription.renewed`, `subscription.past_due`, `subscription.recovered`, `subscription.canceling`, `subscription.uncanceled` and `subscription.canceled`. Subscription updates depend on delivery of these [webhooks](https://docs.waffo.ai/api-reference/webhooks).
4. Under **WooCommerce → Settings → Payments → Waffo Pancake**, enable fixed-price subscriptions. Complete a test checkout and check the first transaction ID. Use [Test Mode](https://docs.waffo.ai/features/test-mode) to simulate a renewal, failure and recovery. Verify one WooCommerce order per charge. Cancel through WooCommerce and check the cancellation in Pancake.
5. Check missed deliveries in the Pancake dashboard. Review the remote subscription before retrying a cancellation. Plan switches and changes to renewal amounts or dates are outside this integration.

The gateway checks the linked product type and store before creating a session. Every checkout includes a unique reference. For products managed by WooCommerce Subscriptions, the gateway disables trials and hosted promotion codes. Pancake schedules the charges. WooCommerce records payments and uses the exact billing period end returned by the Pancake API to schedule access after cancellation. These products rely on webhook delivery.

## Requirements

PHP 8.1+, WordPress with WooCommerce. Composer for development.

## Release

Merging into `main` does not publish a release. To publish a tested revision:

1. Update the plugin header, `WAFFO_PANCAKE_WC_VERSION`, the stable tag and the changelog in `readme.txt`.
2. Run [Publish to WordPress.org](https://github.com/waffo-com/waffo-pancake-woocommerce/actions/workflows/publish-wordpress.yml) on `main` with the version and **dry run** selected. Review the SVN changes.
3. Push the matching Git tag (for example, `v0.1.14`). The workflow checks the version, runs PHPUnit and the WooCommerce integration suites, builds with production dependencies, publishes to SVN and verifies the tagged files.
4. Verify the public listing and downloadable ZIP. A GitHub Release and its ZIP attachment are separate from the WordPress.org workflow.

For screenshots, icons and listing text only, update `.wordpress-org/` and `readme.txt` on `main`, then run [Update WordPress.org listing](https://github.com/waffo-com/waffo-pancake-woocommerce/actions/workflows/update-wordpress-listing.yml) for the existing stable version.

## Development

CI tests a production build on WordPress and WooCommerce with MySQL. The subscription suite uses the public Subscriptions Core with simulated gateway eligibility. Test the commercial extension separately before enabling sign-ups.

```bash
composer install
vendor/bin/phpunit
```

On a disposable WordPress installation with WooCommerce and this build active, run the following from the repository root. The scripts create fixture orders and suppress email. Run `native.php` with WooCommerce Subscriptions disabled. Activate the extension only for `subscriptions.php`. Both suites simulate API responses.

```bash
wp eval-file tests/Integration/availability.php --path=/path/to/wordpress
wp eval-file tests/Integration/reconciliation.php --path=/path/to/wordpress
wp eval-file tests/Integration/webhook-setup.php --path=/path/to/wordpress
wp eval-file tests/Integration/webhook-authorization.php --path=/path/to/wordpress
wp eval-file tests/Integration/checkout.php --path=/path/to/wordpress
wp eval-file tests/Integration/native.php --path=/path/to/wordpress
wp eval-file tests/Integration/subscriptions.php --path=/path/to/wordpress
```

## Related

- [`@waffo/pancake-migrate`](https://github.com/waffo-com/waffo-pancake-migrate) — move your catalog from Stripe / Creem
- [TypeScript SDK](https://github.com/waffo-com/waffo-pancake-sdk-ts) · [Go SDK](https://github.com/waffo-com/waffo-pancake-sdk-go) · [Next.js checkout](https://github.com/waffo-com/waffo-pancake-sdk-nextjs)
- [Developer docs](https://docs.waffo.ai)

## License

GPL-2.0-or-later, as required by WordPress.org. See [LICENSE](./LICENSE).
