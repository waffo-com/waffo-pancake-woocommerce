=== Waffo Pancake for WooCommerce ===
Contributors: weibaichao
Tags: payments, checkout, merchant of record, digital products, payment gateway
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept one-time payments and optional fixed-price subscriptions (beta) for software and digital products with Waffo Pancake hosted checkout.

== Description ==

Add Waffo Pancake to your WooCommerce store to sell software and digital products. Customers pay on Waffo's hosted checkout, and the plugin updates their order in WooCommerce after Waffo confirms payment.

Waffo Pancake acts as the Merchant of Record and handles payment processing and sales tax for these transactions.

**Features**

* Works with both the classic and block-based WooCommerce checkout.
* Card details are collected on Waffo's hosted checkout page.
* Register the store's HTTPS webhook automatically and add missing events to an existing webhook.
* Signed Waffo notifications update WooCommerce orders. The plugin also checks unpaid one-time orders every 15 minutes.
* Optional fixed-price subscriptions (beta) require the separate [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) extension. Pancake collects renewals and the plugin records each payment in WooCommerce.
* Request refunds from the WooCommerce order screen.

**Current limitations**

* Check out one linked simple product at a time. Use separate orders for different products. Variable products are unsupported.
* For subscriptions, use one unit of a simple subscription with equal initial and recurring totals. Weekly, monthly, quarterly and yearly plans are supported. Trials, coupons, sign-up fees, fixed end dates, synchronized billing and plan changes are unsupported.
* Each WooCommerce product must be linked to a Waffo product by entering its Waffo Product ID.
* Prices are assumed to include tax (WooCommerce setting "Prices entered with tax" = Yes).

A Waffo Pancake merchant account is required. Sign up at [pancake.waffo.ai](https://pancake.waffo.ai).

== External services ==

This plugin connects to the Waffo Pancake service, operated by Waffo, to create payments, manage subscriptions, process refunds and confirm order status. It cannot work without this service.

**Waffo Pancake API** (`https://api.waffo.ai`)

* With automatic webhooks enabled, the plugin checks the configured store and environment after you save the gateway settings or upgrade. It reads webhook IDs, channels, URLs, event lists and environment flags. To register an endpoint, it sends this site's HTTPS callback URL, Store ID, environment, channel and event list. To add missing events it sends the matching webhook ID and merged event list.
* Before checkout, the plugin uses the Waffo Product ID to verify that the product is active in the configured store and matches the order type and, for subscriptions, the billing interval.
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
3. Go to WooCommerce → Settings → Payments → Waffo Pancake and fill in:
   * Environment: Test or Production. It must match the environment your API key was created in.
   * Merchant ID and Private Key: from Waffo Dashboard → API & Development.
   * Store ID (STO_xxx): from your Waffo store settings.
4. Enable the gateway, leave Automatic webhooks selected and save. Use your public HTTPS site and an owner or admin API key. WP-Cron runs the setup in the background. Refresh the payment settings to check the result under Webhook setup.
5. Edit each product you sell through Waffo and enter its Waffo Product ID (PROD_xxx) in the General tab.
6. Place a test order and verify the payment in WooCommerce before switching to Production.

**Existing stores and manual setup**

On upgrade the plugin checks the webhook for this site and environment. It keeps your existing events and adds missing ones. If the address is new, confirm the displayed URL and save the gateway settings to register it. Paused or ambiguous webhooks require manual review.

If your API key cannot manage webhooks, open Waffo Dashboard → Settings → Webhooks. Select HTTP and the matching environment. Use the exact callback URL shown under Webhook setup and select `order.completed`, `checkout.expired`, `refund.succeeded` and `refund.failed`. Turning off Automatic webhooks leaves remote settings unchanged.

**Optional subscription setup (beta)**

1. Install and activate WooCommerce Subscriptions. Create a simple subscription and link it to a Pancake subscription product in the same store with matching currency and billing interval.
2. Enabling subscription sign-ups adds the following events automatically. For manual setup, also select `subscription.activated`, `subscription.payment_succeeded`, `subscription.renewed`, `subscription.past_due`, `subscription.recovered`, `subscription.canceling`, `subscription.uncanceled` and `subscription.canceled`.
3. On an isolated test store that allows automatic renewals, select Test with a Test API key and enable fixed-price subscriptions in the gateway settings. Verify sign-up, renewal and cancellation before enabling subscriptions in production.

== Screenshots ==

1. Enable Waffo Pancake in WooCommerce → Settings → Payments. Choose Test and enter your merchant credentials and Store ID.
2. Link a simple product by entering its Waffo Product ID under Product data → General.
3. Customers select Waffo Pancake at checkout and place the order to continue to the hosted payment page.

== Frequently Asked Questions ==

= Do I need a Waffo account? =

Yes. You need a Waffo Pancake merchant account and products created in the Waffo Dashboard.

= Are subscriptions supported? =

Yes, as an opt-in beta for fixed-price plans with WooCommerce Subscriptions. It is off by default. Pancake bills the customer. Subscription updates rely on webhooks. Check failed deliveries in Pancake and retry them after correcting the problem. Turning off new sign-ups leaves existing subscriptions running.

= What happens when a customer cancels? =

For a cancellation at the end of the current period, WooCommerce uses the exact time reported by Pancake to schedule the end of access. Check the subscription in Pancake if a cancellation cannot be confirmed.

= How do refunds work? =

When you click Refund on an order, the plugin submits a refund request to Waffo and WooCommerce records the refund right away. Waffo processes the request asynchronously. If Waffo reports the refund as failed, the plugin removes that refund record from the order, restores the order status and adds an order note. Download permissions removed by that refund are restored with the original usage and expiry. Check the final result in the Waffo Dashboard before requesting another refund.

= How can a buyer retry a one-time payment? =

Before paying, the buyer can use Back to Merchant on the payment page or the browser's Back button to return to checkout. If the buyer closed the page and the original link has expired, check Pancake for successful or in-progress payments on the original order. If there are none, the buyer can start a new order in WooCommerce.

= The buyer paid but the order is still On hold. What should I check? =

Make sure the webhook is registered in the Waffo Dashboard with the correct URL and that the Environment setting matches your API key. The Store ID must match the store in the notification. Check order notes for a late charge or a mismatch in the total, currency or checkout reference. The background reconciliation job also checks unpaid one-time orders every 15 minutes. Enable Debug Log in the plugin settings and look at WooCommerce → Status → Logs (source `waffo_pancake`).

== Changelog ==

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
