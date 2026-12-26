# elgibor-solution/laravel-payment-bni

Laravel package for BNI eCollection Virtual Account (BniEnc) and BNI QRIS SNAP BI (MPM): outbound clients, verified + idempotent payment callbacks, a `bni_billings` mirror and a reconcile command. Namespace `ESolution\BNIPayment`.

## Install

```bash
composer require elgibor-solution/laravel-payment-bni
php artisan bni:install   # publishes bni-config + bni-migrations (REQUIRED: migrations are publish-only); --force overwrites
php artisan migrate
```

- Migrations are **publish-only** (the provider does not auto-load them): run `vendor:publish --tag=bni-migrations` then `migrate`, again after every upgrade that adds a migration. Multi-tenant apps (stancl/tenancy) also run them in every tenant DB (`tenants:migrate`) for the tenant-aware QRIS routes; VA tables are used on the central DB (see Tenancy scope).
- Requires PHP ^8.3, Laravel 12/13, `elgibor-solution/laravel-support` ^1.0.
- Routes and the `bni:reconcile` / `bni:install` commands are registered automatically.
- Required env: VA `BNI_CLIENT_ID`, `BNI_VA_SECRET` (without it every VA notification is rejected), `BNI_VA_PREFIX`; QRIS `BNI_SNAP_CLIENT_ID`, `BNI_SNAP_CLIENT_SECRET`, `BNI_SNAP_PARTNER_ID`, `BNI_SNAP_PRIVATE_KEY_PATH`, `BNI_QRIS_MERCHANT_ID`, `BNI_QRIS_TERMINAL_ID`; inbound SNAP clients in `bni.callback`.

## Public API

- `ESolution\BNIPayment\Clients\BniVaClient` (`app(BniVaClient::class)`):
  - `createVa(array $payload, $clientId = '', $prefix = '', $secret = ''): array` — create billing, upserts `BniBilling` by `trx_id`.
  - `updateVa(array $payload, $clientId = '', $prefix = '', $secret = ''): array`
  - `inquiryVa(string $trxId, ?string $clientId = null, $prefix = '', $secret = ''): array`
- `ESolution\BNIPayment\Clients\BniQrisClient` (`new BniQrisClient(array $config = [])`):
  - `generateQr(array $payload): array` — dynamic QR MPM; upserts `BniBilling` (`trx_id` = `partnerReferenceNo`, `qris_reference_no` = BNI `referenceNo`).
  - `queryPayment(string|array $payloadOrReferenceNo, $serviceCode = 51): array` — query status; settles the bill through `BniBillingSettler`.
- `ESolution\BNIPayment\Services\BniSnapAuth::getAccessToken(bool $forceRefresh = false): string`, `buildRequestSignature(...)`, `signWithPrivateKey(string): string`.
- `ESolution\BNIPayment\Services\BniEnc::encrypt(array $data, $cid, $secret)` / `decrypt($str, $cid, $secret)` — BNI eCollection payload cipher.
- `ESolution\BNIPayment\Services\BniBillingSettler::apply(...)` — the only code path that marks a bill paid (row lock, status + amount rule, events after commit).
- Models: `BniBilling` (`bni_billings`, unique `trx_id`), `BniCallbackLog` (`bni_callback_logs`, unique `external_id`), `BniPaymentLog` (`bni_payment_logs`, audit).
- Command: `php artisan bni:reconcile {--limit=100}` — inquires unpaid bills, settles paid ones, fires `BniBillingExpired`. Auto-scheduled on `bni.schedule.cron` with `onOneServer()` when `bni.schedule.enabled`.
- Exceptions (all extend `BniException`, a `RuntimeException`): `BniApiException` (every outbound failure incl. connection errors/timeouts = `bniCode` `CONNECTION_ERROR`; `bniCode`, `response`, `context`), `BniValidationException` (input/config; `BniConfigException` extends it), `BniBillingNotFoundException` (`queryPayment('<trx_id>')` of an unknown bill). `src/Testing` throws `LogicException`/`InvalidArgumentException`.
- Command: `php artisan bni:install {--force}` — publishes `bni-config` + `bni-migrations`, prints next steps.

### Routes (all provider callbacks via `PackageRoutes::webhooks()`: public, authenticated in the controller, middleware `bni.routes.webhook_middleware` = `['api']`; `bni.routes.enabled=false` registers none; bodies are BNI formats, never the envelope)

| Method | Path | Ability | Purpose |
|---|---|---|---|
| POST | `{prefix}/bni/va/callback` | none (BniEnc decrypt with `bni.va_callback` secret) | VA payment notification |
| POST | `{prefix}/bni/va/payment-notification` | none (same) | VA payment notification (same handler behaviour) |
| POST | `{prefix}/bni/qris/callback` | none (Bearer + `X-SIGNATURE` + `X-TIMESTAMP`) | QRIS MPM notify |
| POST | `/api/bni/{tenantId}/snap/v1.0/access-token/b2b` | none (RSA `X-SIGNATURE` + `X-TIMESTAMP`) | Issue SNAP B2B token to BNI |
| POST | `/api/bni/{tenantId}/snap/v1.0/qr/qr-mpm-notify` | none (as QRIS callback) | QRIS MPM notify, tenant-aware |
| POST/PUT | `/bni/va/mock-create`, `/bni/va/mock-update`, `/bni/va/mock-inquiry` | none | Only when `BNI_MOCK_ROUTES=true` (local dev) |

Machine-readable spec: `docs/openapi.json` (OpenAPI 3.1, includes the mock routes).

`{prefix}` = `bni.routes.prefix`. `{tenantId}` initializes stancl/tenancy (`config('tenancy.tenant_model')`) when `tenancy()` exists.

**Tenancy scope:** only the two `{tenantId}` routes (SNAP B2B token, QRIS `qr-mpm-notify`) are tenant-aware: they call
`initializeTenantIfNeeded($tenantId)` and then read/write the tenant connection. `/bni/va/callback`,
`/bni/va/payment-notification`, `/bni/qris/callback` and `bni:reconcile` never initialize a tenant: they run on the
central/default connection only, so VA bills (`bni_billings`) and their callback logs must live there. Per-tenant VA
bills are not settled by these routes or by the reconcile command.

## Config (`config/bni.php`, key `bni`)

| Key | Meaning |
|---|---|
| `hostname`, `hostname_staging`, `port`, `origin` | eCollection (VA) host |
| `client_id`, `secret`, `prefix` | VA credentials (used by `bni:reconcile`) |
| `timeout`, `verify_ssl`, `oauth_timeout_minutes` | Outbound HTTP / issued-token lifetime |
| `routes` | `enabled`, `prefix` (callbacks; SNAP tenant routes always under `api/`), `webhook_middleware`, `mock` (dev-only mock routes) |
| `callback_timestamp_tolerance` | Max `X-TIMESTAMP` skew in seconds (default 300) |
| `va_callback` | `client_id => secret` for decrypting VA notifications; unknown clients rejected |
| `snap` | QRIS SNAP base URLs, `timeout` for SNAP calls, version, client id/key/secret, partner id, key paths, `signature_type` (1 HMAC+token, 2 RSA) |
| `qris` | `merchant_id`, `terminal_id` (filled into QR requests), `path_access_token` (token path). `BniQrisClient` hardcodes `/qr/qr-mpm-generate` and `/qr/qr-mpm-query` (`path_generate_qr`/`path_query_payment` removed in 3.0; customized values throw `LegacyConfigException`) |
| `schedule` | `enabled`, `cron` for `bni:reconcile` |
| `logging` | `enabled`: controller request/response logs (masked) |
| `callback` | Inbound SNAP clients keyed by `X-CLIENT-KEY` (`client_secret`, `public_key_path`, `signature_type`) |

## Permissions

None. All routes are provider callbacks authenticated by signature/encryption; there are no admin or app-facing routes (VA/QRIS creation is done in PHP).

## Events (`ESolution\BNIPayment\Events\`)

| Event | When | Payload |
|---|---|---|
| `BniVaNotificationReceived` (was `BniPaymentReceived` < 3.0) | New (non-duplicate) verified VA notification, after commit | `array $payload` (decrypted VA data: `trx_id`, `payment_amount`, `payment_ntb`, `cumulative_payment_amount`, `datetime_payment`, ...), `int $apiCallId` (`bni_payment_logs.id`) |
| `BniBillingPaid` implements `ElgiborSolution\Support\Payments\PaymentReceived` | Bill marked paid (callback, reconcile or `queryPayment`), once, after commit | Snapshot getters: `provider()` `bni`, `channel()` `va`/`qris`, `reference()` = `trx_id`, `amount()` (`Amount::normalize`, cumulative for `i`), `currency()` (payload, else IDR), `paidAt()` (`paid_at`), `tenant()` (null for none/`''`/`default`), `verified()` true, `raw()`, `idempotencyKey()`; plus `BniBilling $billing`, `$tenantId` (compat) |
| `BniPaymentMismatch` | Success status but amount fails the `billing_type` rule; bill stays unpaid | `BniBilling $billing`, `string $paidAmount`, `array $payload`, `$tenantId` |
| `BniBillingExpired` | `bni:reconcile` sees an expired bill | `BniBilling $billing` |

**The paid event is `BniBillingPaid`** (or `PaymentReceived` for every bank). Listen to it (not `BniVaNotificationReceived`) to mark your invoice paid. Laravel matches listeners by class/interface: string or wildcard listeners never fire.

### Callback behaviour

- **Signature verification** before any DB write or event: VA = payload must BniEnc-decrypt with the client's secret from `bni.va_callback` (else `401 {"status":"999"}`); QRIS = Bearer token issued by the access-token route + `X-SIGNATURE` (HMAC-SHA512 for `signature_type` 1, SHA256withRSA for 2; checked over the raw body, timing-safe) + fresh `X-TIMESTAMP`, IDR only (else SNAP error `responseCode`).
- **Idempotency key**: `bni_callback_logs.external_id` (unique) = `va:{trx_id}:{payment_ntb}` or `qris:{originalReferenceNo}:{latestTransactionStatus}`. A redelivery hits the unique constraint and returns success with no side effects.
- **Amount check**: the paid amount is compared with the stored `bni_billings.trx_amount` with bcmath per `billing_type` (`c`/qris exact, `o` any > 0, `m`/`n` >=, `x` <=, `i` cumulative >=). Failure fires `BniPaymentMismatch`, never `BniBillingPaid`.
- **Payment request id** = `BniBilling::$trx_id` (VA `trx_id` you sent to `createVa`, or QRIS `partnerReferenceNo`).

### Accounting journals (app responsibility)

There is no payment-to-accounting bridge package (company decision). Apps write their own journals in a (queued) listener on `PaymentReceived`, keyed on `$payment->idempotencyKey()` (unique journal key), so a replay or a second settle path can never post twice. Use `$payment->amount()` (decimal string, two decimals) with bcmath: it is the amount paid on the bill, i.e. the cumulative total for installment (`i`) bills, the single payment otherwise.

## Testing in apps

Use `ESolution\BNIPayment\Testing\BniFake` + `BniCallback` (since 2.4.0; never active unless called; `BniFake::fake()` and `BniCallback` token issuing throw `LogicException` outside the `testing` environment). They fake HTTP / build real requests, so the package's encryption, signatures, persistence, settlement and events really run.

```php
use ESolution\BNIPayment\Testing\{BniFake, BniCallback};

$bni = BniFake::fake();                       // test credentials in config('bni.*') + Http::fake for BNI hosts
Event::fake([BniBillingPaid::class]);
$this->postJson('/invoices', ['amount' => 150000])->assertCreated();   // your code calls BniVaClient::createVa()
$bni->assertVaCreated(fn (array $p) => $p['trx_amount'] === '150000');
$paid = BniCallback::vaPaid(BniBilling::latest('id')->first());
$paid->send($this)->assertJson(['status' => '000']);
$paid->send($this)->assertJson(['status' => '000']);   // redelivery: no-op
Event::assertDispatchedTimes(BniBillingPaid::class, 1);
```

- `BniFake::fake(array $overrides = []): static` sets `bni.client_id`/`secret`/`va_callback`, `bni.snap.*` (client id/secret, partner id, generated RSA key paths), `bni.qris.merchant_id`/`terminal_id` and one inbound `bni.callback` client to test values (`$overrides` = dot keys under `bni.`, applied last), and registers an `Http::fake` callback that answers only the configured eCollection host and SNAP base URL (VA create/update/inquiry with BniEnc-encrypted `data`; SNAP `access-token/b2b`, `qr/qr-mpm-generate`, `qr/qr-mpm-query`). Other hosts fall through to your own `Http::fake` stubs; call `BniFake::fake()` before them. The VA client must be called with a client id/secret the fake knows (`config('bni.va_callback')[$clientId]`, else `config('bni.secret')`; e.g. pass `config('bni.client_id')`, `config('bni.secret')`). State: created bills are remembered, so inquiry/query answer for them (unpaid by default).
  Like BNI it rejects bad requests: VA payload that does not decrypt → `002`, create on an existing `trx_id` → `105`, update/inquiry of an unknown `trx_id` → `101`; SNAP token `X-SIGNATURE` (RSA, `bni.snap.public_key_path`), Bearer token (must be one it issued) and `X-SIGNATURE` (HMAC-SHA512 with `bni.snap.client_secret`, or RSA without a token) are verified, else HTTP 401 with SNAP `responseCode`.
  - `failNext(string $operation, int|string|\Throwable $with = 500): static` — operation `create|update|inquiry|token|generate|query` (others throw `InvalidArgumentException`); int = HTTP status, string = BNI code (VA `status` like `'101'`, SNAP `responseCode` like `'4045101'`), Throwable = thrown (e.g. `ConnectionException`).
  - `markVaPaid(string $trxId, ?string $amount = null, ?string $paymentNtb = null): static`, `markQrisPaid(string $partnerReferenceNo, ?string $amount = null): static` — next inquiry/query reports paid (drives `bni:reconcile` / `queryPayment`).
  - `assertVaCreated(?callable $fn)`, `assertVaUpdated(?callable $fn)`, `assertVaInquired(?callable $fn)` (`$fn(array $decryptedPayload): bool`), `assertQrGenerated(?callable $fn)`, `assertQrQueried(?callable $fn)` (`$fn(array $body): bool`), `assertNothingSent()` (BNI hosts only).
- `BniCallback` builds inbound requests signed with the config credentials (works with `BniFake::fake()` or your own config):
  - `vaPaid(BniBilling $billing, array $overrides = []): static` — BniEnc-encrypted VA notification (first `bni.va_callback` client), default amount = `trx_amount`, random `payment_ntb`; `legacy(): static` targets `/bni/va/payment-notification` instead of `/bni/va/callback`.
  - `qrisPaid(BniBilling $billing, array $overrides = []): static`, `qrisFailed(BniBilling $billing, string $status = '06', array $overrides = []): static` — QRIS MPM notify with a Bearer token (`send()` obtains it from the real SNAP B2B token route, tenant `test` or `forTenant()`; a bare `toRequest()` stores one hashed in `bni_access_tokens` on the default connection) and `X-SIGNATURE` per the first `bni.callback` client's `signature_type`; `$overrides` merge recursively (e.g. `['amount' => ['value' => '1.00']]`).
  - `accessToken(string $tenantId = 'test'): static` — RSA-signed SNAP B2B token request; `forTenant(string $tenantId): static` targets `/api/bni/{tenantId}/snap/...` instead of `/bni/qris/callback`.
  - `toRequest(): array` = `[method, uri, rawJsonBody, headers]` (encrypted/signed at call time); `send($testCase): TestResponse` posts it via `$testCase->call()`. Sending the same builder twice is a redelivery (same idempotency key).

No model factories: create bills through the faked clients (`createVa`, `generateQr`) or `BniBilling::create([...])`.

## Invariants (do not break)

- Callbacks authenticate before any side effect; fail closed on unknown client / bad signature / stale timestamp.
- Idempotency via unique `bni_callback_logs.external_id`; repeat = no-op success.
- Installment (`i`) bills store the running total in `payment_amount` on partial and on paid settles.
- Bills become paid only via `BniBillingSettler` (row lock, status + amount rule, `BniBillingPaid` once after commit).
- PaymentReceived: fired once per first-time settlement, after commit; getters are plain values captured at settle time (never re-read `$billing`); `amount()` via `Amount::normalize()`; `idempotencyKey()` format `bni:{channel}:{tenant}:{trx_id}` is frozen (apps store it).
- Callback responses stay BNI formats (`webhooks()` routes) in both envelope modes (golden test `tests/LegacyResponsesTest.php`).
- Money: decimal strings + bcmath, never float. Inquiry responses never overwrite stored `trx_amount`.
- BniEnc ciphertext is never logged or stored next to plaintext. Secrets/tokens masked in logs; issued tokens stored as SHA-256.
- Outbound calls are never retried. VA (eCollection) uses `bni.timeout`; QRIS/SNAP calls and the SNAP token use `bni.snap.timeout` (falls back to `bni.timeout`).
- Released migrations are immutable: schema changes get a new, rerun-safe (guarded) migration; publish tag `bni-migrations` must cover every migration file (tested).
- Mock routes stay off unless `BNI_MOCK_ROUTES=true`.

## Working on this repo

- `composer install`, then `composer test` (PHPUnit + Orchestra Testbench, sqlite in-memory), `composer validate --strict`, `composer audit`, `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`; fix new findings, don't baseline them), `vendor/bin/esol-lint readme README.md`, `vendor/bin/esol-lint money src/Services src/Clients src/Models src/Events`.
- Tests in `tests/` (`TestingFakeTest` covers `src/Testing`, `CallbackSecurityTest`, `AmountMatchTest`, `InquirySettlementTest`, `OutboundClientTest`, `MigrationTest`, `PaymentReceivedTest`, `LegacyResponsesTest` (golden callback bodies, `tests/Fixtures/legacy`), `UpgradeTest`).
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13; OpenAPI check, PHPStan and both lints in the 8.4/13 cell.
- Versioning: SemVer, tags without prefix (e.g. `2.1.0`). Every change gets a `CHANGELOG.md` entry. Breaking change = next major + `UPGRADE.md` section.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
