=== Waffo Pancake for WooCommerce ===
Contributors: weibaichao
Tags: payments, checkout, merchant of record, digital products, payment gateway
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.14
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept one-time payments and subscriptions for digital products, with trials, discount codes and member pages in WooCommerce.

== Description ==

Add Waffo Pancake to your WooCommerce store to sell software and digital products. Customers pay on Waffo's hosted checkout, and the plugin updates their order in WooCommerce after Waffo confirms payment.

Waffo Pancake acts as the Merchant of Record and handles payment processing and sales tax for these transactions.

**Features**

* Works with both the classic and block-based WooCommerce checkout.
* Card details are collected on Waffo's hosted checkout page.
* Register the store's HTTPS webhook automatically and add missing events to an existing webhook.
* Signed Waffo notifications update WooCommerce orders. A scheduled task checks unpaid one-time orders and batches of open built-in subscriptions every 15 minutes.
* Built-in subscriptions work with WooCommerce alone. Offer free or paid trials, Pancake promotion codes, plan changes and subscriber-only WordPress pages.
* Stores using [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) can use the separate fixed-price integration (beta). Pancake collects renewals and the plugin records each payment in WooCommerce.
* Request refunds from the WooCommerce order screen.

**Current limitations**

* Check out one virtual simple product at a time. Physical fulfillment and shipping are unsupported. Use separate orders for different products. Variable products are unsupported.
* Built-in subscriptions require a signed-in buyer and one unit of a virtual simple product. Use the regular price. Downloads, shipping, fees, sale prices and WooCommerce coupons are unsupported.
* For the WooCommerce Subscriptions extension, use one virtual simple subscription with equal initial and recurring totals. This integration excludes trials, coupons, sign-up fees, fixed end dates, synchronized billing and plan changes.
* Prices are assumed to include tax (WooCommerce setting "Prices entered with tax" = Yes).

A Waffo Pancake merchant account is required. Sign up at [pancake.waffo.ai](https://pancake.waffo.ai).

== External services ==

This plugin connects to the Waffo Pancake service, operated by Waffo, to create payments, manage subscriptions, process refunds and confirm order status. It cannot work without this service.

**Waffo Pancake API** (`https://api.waffo.ai`)

* With automatic webhooks enabled, the plugin checks the configured store and environment after you save the gateway settings or upgrade. It reads webhook IDs, channels, URLs, event lists and environment flags. To register an endpoint, it sends this site's HTTPS callback URL, Store ID, environment, channel and event list. To add missing events it sends the matching webhook ID and merged event list.
* Before checkout, the plugin uses the Waffo Product ID to verify that the product is active in the configured store and matches the order type and, for subscriptions, the billing interval.
* For built-in subscriptions, the plugin creates a plan using the store ID, product name, price, currency, tax category, cycle, trial settings and a unique reference. It sends a pseudonymous buyer ID to authenticate checkout. Plan changes include the original subscription ID. Reconciliation looks up payments, billing periods and refunds using the store ID and WooCommerce order number.
* While a live subscription is open, the plugin retains the customer and payment references needed to manage billing. End the subscription before deleting the account or its orders.
* When a buyer places an order with this payment method, the plugin sends the Waffo Product ID, order currency and total amount, tax category, the WooCommerce order number, the buyer's billing email address and the store's order-received URL, to create a checkout session.
* When the store manager issues a refund, the plugin sends the Waffo payment ID, refund amount, currency, refund reason and a refund reference.
* Each checkout also sends a random reference to match notifications to the correct checkout. The plugin sends the Pancake subscription order ID to look up the exact billing period end and to request cancellation.
* Every 15 minutes, for one-time orders still awaiting payment, the plugin sends the Waffo Store ID and the WooCommerce order number to look up the payment status.
* Every request includes the merchant's Waffo Merchant ID and a signature created with the merchant's private key. The private key itself is never sent.

**Waffo hosted checkout** (`https://checkout.waffo.ai`)

* The buyer is redirected to the Waffo checkout page to enter payment details. Payment details are collected by Waffo, not by this plugin.

**Waffo webhooks**

* Waffo sends payment, subscription and refund notifications to the store's REST endpoint `/wp-json/waffo-pancake/v1/webhook`. Each notification is verified with Waffo's public key and must belong to the configured Store ID. Order updates require the Waffo Pancake payment method and a saved checkout session.

**Waffo terms and policies**

* [Developer Terms](https://www.waffo.ai/developer-terms)
* [Buyer Terms](https://www.waffo.ai/buyer-terms)
* [Privacy Policy](https://www.waffo.ai/privacy)

== Installation ==

1. Install and activate WooCommerce.
2. Go to Plugins → Add New Plugin, search for "Waffo Pancake", click Install Now and then Activate.
3. Click Settings next to Waffo Pancake under Installed Plugins, or open WooCommerce → Settings → Payments → Waffo Pancake. Fill in:
   * Environment: choose Test on an isolated site with `WP_ENVIRONMENT_TYPE` set to local, development or staging. Use Production on your production site. Use the matching API key.
   * Merchant ID and Private Key: from Waffo Dashboard → API & Development.
   * Store ID (STO_xxx): from your Waffo store settings.
4. Enable the gateway, leave Automatic webhooks selected and save. Use your public HTTPS site and an owner or admin API key. WP-Cron runs the setup in the background. Refresh the payment settings to check the result under Webhook setup.
5. For one-time products and products managed by WooCommerce Subscriptions, enter the Waffo Product ID (PROD_xxx) in the General tab. For built-in subscriptions, follow the steps below.
6. Place a test order on the test site and verify the payment in WooCommerce. If checkout is hidden, check the site environment, Merchant ID, Store ID and private key. See the [WooCommerce setup guide](https://docs.waffo.ai/integrate/woocommerce).

**Existing stores and manual setup**

On upgrade the plugin checks the webhook for this site and environment. It keeps your existing events and adds missing ones. If the address is new, confirm the displayed URL and save the gateway settings to register it. Paused or ambiguous webhooks require manual review.

If your API key cannot manage webhooks, open Waffo Dashboard → Settings → Webhooks. Select HTTP and the matching environment. Use the exact callback URL shown under Webhook setup and select `order.completed`, `checkout.expired`, `refund.succeeded` and `refund.failed`. Turning off Automatic webhooks leaves remote settings unchanged.

**Built-in subscriptions**

1. On an isolated HTTPS site, set `WP_ENVIRONMENT_TYPE` to `local`, `development` or `staging` and use Test credentials. Enable Built-in subscriptions in the gateway settings, save and check Webhook setup. For manual configuration, select all events shown there and save again to verify. Use Production credentials only on a production site.
2. Create a virtual simple product, select Pancake subscription and enter a regular price. Choose weekly, monthly, quarterly or yearly billing. Leave Waffo Product ID blank. The first checkout creates the Pancake plan.
3. Set trial days and a trial price if desired. Zero is a free trial. Enable Pancake coupons to accept codes at checkout. Use the same Plan group on plans buyers can switch between. Returning subscribers in the group do not receive another trial.
4. Select Member pages and exclude them from shared caches. Clear existing caches. This protects standard WordPress page content. Direct media links and external course systems need separate protection. Removing the last plan from a page makes it public.
5. Test checkout, renewal and cancellation. Buyers manage their plans under My Account → Pancake subscriptions. Turning off new sign-ups leaves existing billing active. Before deactivating the plugin, stop billing in Pancake and secure restricted pages separately.

**WooCommerce Subscriptions extension (optional beta)**

1. Install and activate WooCommerce Subscriptions. Create a simple subscription and link it to a Pancake subscription product in the same store with matching currency and billing interval.
2. Enabling subscription sign-ups adds the following events automatically. For manual setup, also select `subscription.activated`, `subscription.payment_succeeded`, `subscription.renewed`, `subscription.past_due`, `subscription.recovered`, `subscription.canceling`, `subscription.uncanceled` and `subscription.canceled`.
3. On an isolated test store that allows automatic renewals, select Test with a Test API key and enable fixed-price subscriptions in the gateway settings. Verify sign-up, renewal and cancellation before enabling subscriptions in production.

== Screenshots ==

1. Enable Waffo Pancake in WooCommerce → Settings → Payments. Choose Test and enter your merchant credentials and Store ID.
2. Link a simple product by entering its Waffo Product ID under Product data → General.
3. Customers select Waffo Pancake at checkout and place the order to continue to the hosted payment page.

== Frequently Asked Questions ==

= Do I need a Waffo account? =

Yes. You need a Waffo Pancake merchant account. Built-in subscription plans are created automatically at checkout.

= Are subscriptions supported? =

Yes. Enable Built-in subscriptions to sell plans without a paid extension. Existing WooCommerce Subscriptions products can keep using the separate fixed-price integration. Both options are off by default. Check failed webhook deliveries in Pancake and retry them after correcting the problem.

= What happens when a customer cancels? =

For a cancellation at the end of the current period, WooCommerce uses the exact time reported by Pancake to schedule the end of access. Check the subscription in Pancake if a cancellation cannot be confirmed.

= How do refunds work? =

If you refund a payment in the Pancake Dashboard, the plugin checks the successful notification against Pancake and records the refund in WooCommerce. Full refunds remove download access. Do not refund the same payment again in WooCommerce.

For built-in subscriptions, a confirmed full refund of the current period removes access. Refunding a payment leaves automatic renewal active. Cancel the subscription separately to stop future billing.

When you click Refund on an order, the plugin submits a refund request to Waffo and WooCommerce records the refund right away. Waffo processes the request asynchronously. If Waffo reports the refund as failed, the plugin removes that refund record from the order, restores the order status and adds an order note. Download permissions removed by that refund are restored with the original usage and expiry. Check the final result in the Waffo Dashboard before requesting another refund.

= How can a buyer retry a one-time payment? =

Before paying, the buyer can use Back to Merchant on the payment page or the browser's Back button to return to checkout. If the buyer closed the page and the original link has expired, check Pancake for successful or in-progress payments on the original order. If there are none, the buyer can start a new order in WooCommerce.

= The buyer paid but the order is still On hold. What should I check? =

Make sure the webhook is registered in the Waffo Dashboard with the correct URL and that the Environment setting matches your API key. The Store ID must match the store in the notification. Check order notes for a late charge or a mismatch in the total, currency or checkout reference. The background reconciliation job also checks unpaid one-time orders every 15 minutes. Enable Debug Log in the plugin settings and look at WooCommerce → Status → Logs (source `waffo_pancake`).

== Changelog ==

= 0.1.14 =
* Record verified Dashboard refunds in WooCommerce without sending a second refund request.
* Keep prepaid WooCommerce Subscriptions access until the verified cutoff on scheduled cancellations.
* Hide checkout for incomplete credentials or mismatched site environments. Add a Settings shortcut in Installed Plugins.

= 0.1.13 =
* Accept the new Waffo test checkout address `checkout-sandbox.waffo.ai` for built-in subscriptions.

= 0.1.12 =
* Accept the new Waffo hosted checkout address `checkout.waffo.ai` for built-in subscriptions, alongside `pancake.waffo.ai`.

= 0.1.11 =
* Keep built-in membership access until the paid period ends when Pancake confirms a scheduled cancellation early.
* Show "Auto-renewal off" while access remains available. Immediate cancellations and confirmed full refunds of the current period end access immediately.

= 0.1.10 =
* Block mismatched API environments, shipping and totals that cannot be charged exactly in the order currency.
* Keep uncertain refund requests linked to their original reference. Check pending refunds in the background or from Order actions.
* Restore built-in subscriptions after a verified site move. Prioritize renewal checks and publish access changes for extensions.
* Reduce membership lookups and clarify unsupported carts and translated gateway settings.

= 0.1.9 =

* Show eligible buyers the trial amount due today and the regular price after the trial in classic and block checkout.
* Check payment status before resuming a built-in subscription. Prevent duplicate sign-ups and protect newly paid plans from older cancellation requests.
* Stop showing the trial badge once the first regular billing period starts.

= 0.1.8 =
* Add built-in subscriptions for virtual simple products. This option is off by default and requires no extra subscription extension.
* Offer free or paid trials, Pancake discount codes and plan changes. Buyers can manage renewals in My Account.
* Restrict selected WordPress pages to subscribers and record verified renewal payments in WooCommerce.
* Check outstanding subscriptions for missed notifications and verify the store and payment before submitting a subscription refund.

= 0.1.7 =
* Recover a missed payment notification when a buyer returns to checkout and completes a one-time payment on a later attempt.
* Check that all attempts belong to the same checkout and only one payment succeeded. Leave conflicting records for review.
* Keep the order open while another attempt is pending and no payment has succeeded.

= 0.1.6 =
* Register the HTTPS webhook on setup and add missing events on upgrade. Preserve existing events and other destinations.
* Display setup status and manual instructions when automatic configuration needs attention.
* Use direct links to Waffo's English terms and privacy policy.

= 0.1.5 =
* Verify the charge, currency and checkout reference before fulfilling one-time orders. Retry failed payment saves without repeating fulfillment.
* Restore downloads after failed line-item refunds and preserve scheduled subscription access until full refunds succeed.
* Prevent overlapping checkouts and cancel late activations after local subscription cancellation.
* Close expired unpaid checkouts and rotate through outstanding orders during payment checks.

= 0.1.4 =
* Add optional fixed-price subscriptions (beta) with WooCommerce Subscriptions. New sign-ups are off by default.
* Match the product, billing interval and payment method before checkout. Record each successful renewal once and sync failed renewals, recovery and cancellation through signed webhooks.
* Schedule the end of paid access using the full timestamp returned by Pancake.

= 0.1.3 =
* Explain unsupported carts in classic and block checkout. Buyers can order multiple units of one linked simple product.
* Verify that the linked one-time product is active in the configured Waffo store before starting checkout.
* Apply discounts in WooCommerce and keep the hosted checkout total consistent with the order.
* Record the refund ticket ID and status returned by Pancake. Report missing checkout or refund confirmations.

= 0.1.2 =
* Verify the signed webhook Store ID before processing notifications, including duplicate deliveries. Reject webhooks when no Store ID is configured.
* Only synchronize orders using Waffo Pancake with a recorded checkout session, and reject malformed external order IDs.

= 0.1.1 =
* Refunds that Waffo reports as failed are now removed from the WooCommerce order automatically, and the order status is restored.
* Security hardening: escaped error messages and an extra nonce check when saving the Waffo Product ID.
* Added plugin headers and readme for WordPress.org.

= 0.1.0 =
* First beta release: one-time payments through Waffo hosted checkout, signed webhooks, background reconciliation and refund requests.

== Upgrade Notice ==

= 0.1.14 =
Test mode requires a local, development or staging site. Verify your site environment and credentials before upgrading. Includes refund and subscription fixes.

= 0.1.13 =
Required to test built-in subscriptions after Waffo moves test checkout to checkout-sandbox.waffo.ai. No settings changes are required.

= 0.1.12 =
Required before Waffo moves hosted checkout to checkout.waffo.ai. Earlier versions cannot start or resume built-in subscription checkouts on the new address. No settings changes are required.

= 0.1.11 =
Fixes early loss of member page access after turning off renewal. For an affected order still within its paid period, use Check Pancake status.

= 0.1.10 =
Use virtual products without shipping. Check your API key environment. On a permanent move, verify the new callback and confirm the move in WordPress.

= 0.1.9 =
Clarifies trial prices and protects paid subscriptions when buyers return to an unfinished checkout. No settings changes are required.

= 0.1.8 =
Built-in subscriptions are off by default. Existing products keep their settings. To start selling plans, enable Built-in subscriptions and verify Webhook setup.

= 0.1.7 =
Fixes missed payment updates after checkout retries. No settings changes are required.

= 0.1.6 =
The plugin checks your matching webhook automatically. Review Webhook setup in gateway settings if the URL has changed or your API key lacks permission.

= 0.1.5 =
Add `checkout.expired` to your Pancake webhook. Check older failed refunds manually. Download recovery applies to refunds submitted after upgrading.

= 0.1.4 =
Subscriptions are optional and off by default. Install WooCommerce Subscriptions and test subscription webhooks before enabling sign-ups.

= 0.1.3 =
Check your Store ID and link each simple product to an active one-time product in that store. Different products require separate checkouts.

= 0.1.2 =
Security update: webhooks must match your configured Store ID. Set the Store ID before accepting payments.

= 0.1.1 =
Failed refunds are now rolled back in WooCommerce automatically.
