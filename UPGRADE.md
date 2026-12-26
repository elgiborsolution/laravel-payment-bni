# Upgrade guide

## From 2.x to 3.0

Requires PHP ^8.3, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed automatically).

Customized removed keys throw `LegacyConfigException` until they are moved: on HTTP requests, in queue workers,
scheduled commands (`bni:reconcile`), `route:cache`/`optimize`/`config:cache` and `migrate`. Only maintenance commands
(`package:discover`, `vendor:publish`, `config:clear`, `cache:clear`, `optimize:clear`, `route:clear`, `about`,
`list`, `help`, `bni:install`) warn instead, so you can fix the config. Untouched values from a 2.x published config
(same as the 2.x defaults) are ignored.

### Config: routes

Same URLs, route names and middleware with the defaults. The SNAP tenant routes (`/api/bni/{tenantId}/snap/...`)
keep their literal `api/` prefix (registered at BNI) and now also use `webhook_middleware`.

```diff
 'routes' => [
+    'enabled' => true,
     'prefix' => env('BNI_ROUTE_PREFIX', ''),
-    'middleware' => ['api'],
+    'webhook_middleware' => ['api'],
     'mock' => (bool) env('BNI_MOCK_ROUTES', false),
 ],
```

A published `routes` array without `prefix` throws `LegacyConfigException` (no route table is cached without the
callbacks).

### Config: unused QRIS paths removed

The client always calls `/qr/qr-mpm-generate` and `/qr/qr-mpm-query`; these keys were never read. Delete them:

```diff
 'qris' => [
     'merchant_id' => env('BNI_QRIS_MERCHANT_ID', ''),
     'terminal_id' => env('BNI_QRIS_TERMINAL_ID', ''),
     'path_access_token'  => env('BNI_QRIS_PATH_ACCESS_TOKEN', '/access-token/b2b'),
-    'path_generate_qr'   => env('BNI_QRIS_PATH_GENERATE_QR', '/v1.0/debit/payment-qr/qr-mpm'),
-    'path_query_payment' => env('BNI_QRIS_PATH_QUERY_PAYMENT', '/v1.0/debit/payment-qr/qr-mpm/status'),
 ],
```

### Events

`BniPaymentReceived` is renamed `BniVaNotificationReceived` (same payload, same moment). Listeners registered by the
old class name stop firing:

```diff
-Event::listen(\ESolution\BNIPayment\Events\BniPaymentReceived::class, HandleVaNotification::class);
+Event::listen(\ESolution\BNIPayment\Events\BniVaNotificationReceived::class, HandleVaNotification::class);
```

`BniBillingPaid` now implements `ElgiborSolution\Support\Payments\PaymentReceived`. `$event->billing` and
`$event->tenantId` still work; prefer the snapshot getters (values captured when the bill settled, safe in queued
listeners) and one listener for every bank:

```diff
-Event::listen(BniBillingPaid::class, function (BniBillingPaid $e) {
-    post_journal($e->billing->trx_id, $e->billing->payment_amount);
-});
+Event::listen(PaymentReceived::class, function (PaymentReceived $p) {
+    post_journal($p->idempotencyKey(), $p->amount()); // "bni:va::INV-1", "150000.00"
+});
```

The constructor gained optional `?string $channel = null, array $payload = []` (the settler passes both) and the event
is built inside the settling transaction. `tenant()` is null for `''`/`'default'`. The event no longer uses
`SerializesModels`: a queued listener receives `$event->billing` as it was when the bill settled (not re-fetched),
so re-read the row yourself if you need its current state. `queryPayment()` and `bni:reconcile` now fill the tenant
from the current tenant (`TenantResolver::current()`, e.g. an initialized stancl tenant); run them per tenant.

### Settlement

A paid amount with a non-zero digit past two decimals (e.g. `100.555`; for installment bills also the cumulative
total) is now a mismatch (`BniPaymentMismatch`, bill stays unpaid) instead of being compared at full precision:
`PaymentReceived` amounts never carry more than two decimals.

### Exceptions

- Connection errors and timeouts of every outbound call (VA, QRIS, SNAP token) throw `BniApiException` with
  `bniCode = 'CONNECTION_ERROR'` (previous = Laravel's `ConnectionException`) instead of the raw `ConnectionException`.
  `bni:reconcile` counts them as errors and continues.
- `BniQrisClient::queryPayment('<trx_id>')` for an unknown bill throws `BniBillingNotFoundException` (was
  `InvalidArgumentException`).
- New `BniValidationException`; `BniConfigException` now extends it (still a `BniException`).

```diff
-} catch (\Illuminate\Http\Client\ConnectionException $e) {
+} catch (\ESolution\BNIPayment\Exceptions\BniApiException $e) { // $e->bniCode === 'CONNECTION_ERROR'
```

### Removed

- The documented `BniQrisClient::createDynamic()` / `inquiryStatus()` aliases no longer exist (they were already
  gone from the code): use `generateQr()` / `queryPayment()`.

### Commands

New `php artisan bni:install` publishes `bni-config` and `bni-migrations` (existing files kept unless `--force`).

## To 2.2

- Installment (`billing_type` `i`) bills: once paid, `payment_amount` now holds the cumulative total instead of only the
  last instalment. If a listener added instalments itself on top of `payment_amount`, read `payment_amount` directly.

## To 2.1

Publish the new index migration, then migrate (`migrate` alone does nothing: migrations are publish-only; 2.1.0's tag
missed this file, fixed in 2.2.0):

```bash
php artisan vendor:publish --tag=bni-migrations
php artisan migrate
```

## To 2.0

1. Requires PHP 8.2+, Laravel 12 or 13, `ext-bcmath`.
2. Publish and run the new migration (`bni_callback_logs`; the `bni_access_tokens` migration is now published too, so skip/delete it if you already have that table):
   ```bash
   php artisan vendor:publish --tag=bni-migrations
   php artisan migrate
   ```
   Multi-tenant apps with per-tenant databases (e.g. stancl/tenancy) must run the new migrations in **every tenant database** (`php artisan tenants:migrate`), since the tenant-aware QRIS routes (`/api/bni/{tenantId}/...`) write tokens and callbacks to the tenant connection. VA callbacks and `bni:reconcile` use the central connection only.
3. Configure VA notification secrets: set `BNI_VA_SECRET` (with `BNI_CLIENT_ID`) or `bni.va_callback`. **Without it every VA notification is rejected.**
4. `bni.callback` no longer ships a sample client; define your SNAP clients explicitly.
5. QRIS notifications with an invalid signature, stale `X-TIMESTAMP` or invalid body are now rejected (previously accepted with HTTP 200).
6. `BniPaymentReceived::$payload` is now the **decrypted** VA data (previously the raw `{client_id, data}` request).
7. Access tokens are now stored hashed: tokens issued before the upgrade stop working (BNI re-requests one on 401; they expire within `oauth_timeout_minutes` anyway).
8. Mock routes are off by default; set `BNI_MOCK_ROUTES=true` for local development.
9. Listen to `BniPaymentMismatch` if you need to act on wrong-amount payments.
