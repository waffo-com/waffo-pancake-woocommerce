# Native subscriptions Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal** — Sell digital subscriptions with trials, discounts and plan changes using WooCommerce plus this gateway.
**Architecture** — Store a versioned offer on each checkout and a ledger on the first order. Signed hooks and scheduled reads share one reconciler. WooCommerce renders the catalog, account and restricted pages. Pancake owns charges, dates, discounts and proration.
**Tech Stack** — PHP 8.1+, WooCommerce CRUD, WordPress APIs, PHPUnit, WP-CLI.
**Spec** — [Native subscription design](../specs/2026-12-15-native-subscriptions-design.md).

## Global Constraints

One virtual simple product, one unit, signed-in buyer, Test isolation. Preserve one-time and WCS paths. No new runtime dependency, production writes or publishing in QA.

## Review Focus

- A zero card check on a scheduled downgrade cannot unlock the target.
- A refund for yesterday's period cannot revoke today's paid period.
- A lost response cannot create another catalog entry.
- A cached page or REST response cannot disclose content.
- Conflicting payments for the same period cannot be silently accepted.

### Task 1: Offers and checkout
Files — includes/Native/{Offer,Catalog,Checkout,Product_Editor}.php, includes/Api/Native_Client.php, includes/Gateway, includes/Webhook/Webhook_Setup.php, tests/Unit/NativeTest.php.
- [x] Cover offer keys and price validation in `vendor/bin/phpunit --filter NativeTest`.
- [x] Implement Offer::read($product), Catalog::resolve(array $offer), Checkout::start(WC_Order $order) using credential checks, per-offer serialization and a durable creation key. Never send a discounted Woo total as the recurring price. Validate plan eligibility in Blocks and classic checkout.
- [x] Verify lost-response reuse, amount and trial constraints. Run PHPUnit and check both old paths.

### Task 2: Charge reconciliation
Files — includes/Native/{Subscriptions,Payments,Records}.php, includes/Order/Waffo_Order_Sync.php, includes/Cron/Waffo_Reconcile_Scheduler.php, tests/Integration/native.php.
- [x] Assert one order after replay (`count($orders) === 1`), wrong store rejection, scheduled change and refund isolation.
- [x] Implement Subscriptions::refresh(int $id) using remote payment evidence and immutable checkout binding. Reuse for events and scheduled reads. Use Payments for pricing and per-period idempotence. Route refunds to matching payments.
- [x] Run the isolated WP integration script, inspect order IDs, period boundaries and conflict behavior.

### Task 3: Storefront and lifecycle
Files — includes/Native/{Account,Access,Guards}.php, waffo-pancake-woocommerce.php, README.md, tests/Integration/native.php.
- [x] Test logged-out, wrong-account, exact expiry, plan changes, cross-environment and REST disclosure.
- [x] Register account, order, page and checkout hooks. Authorize the buyer before sending them to a plan-change confirmation. Protect account actions with nonces.
- [x] Check integration and regression suites. Exercise Test checkout, code entry, trials, recurring charges, changes, cancellation, refunds and public callbacks. Log actual results separately from simulations. Clean up temporary endpoints. Commit only tested source, tests and docs.

- [ ] Verify scheduled activation, natural expiry and delivery against the real Test clock on 2026-12-22. Report webhook delivery separately from reconciliation.
