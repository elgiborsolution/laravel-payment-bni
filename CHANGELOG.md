# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-2x-to-30) for every change with a diff.
- Requires PHP ^8.3 and `elgibor-solution/laravel-support` ^1.1.
- Routes config: `routes.middleware` renamed `routes.webhook_middleware`, new `routes.enabled`; routes registered with
  `PackageRoutes::webhooks()` (SNAP tenant routes keep the literal `api/` prefix). URLs, names and middleware are
  unchanged with the defaults. Removed unread `qris.path_generate_qr` / `qris.path_query_payment`. Customized removed
  keys throw `LegacyConfigException` (HTTP, workers, `bni:reconcile`, `route:cache`); maintenance commands and
  `bni:install` warn.
- `BniPaymentReceived` renamed `BniVaNotificationReceived`.
- `BniBillingPaid` implements laravel-support `PaymentReceived` with plain values captured at settle time
  (`provider`, `channel`, `reference`, `amount`, `currency`, `paidAt`, `tenant`, `verified`, `raw`,
  `idempotencyKey`), built inside the settle transaction. `$billing`/`$tenantId` kept. No longer uses
  `SerializesModels`: queued listeners get the settled `$billing` as serialized, never a re-fetched row.
- `queryPayment()` and `bni:reconcile` set the event tenant from the current tenant (laravel-support
  `TenantResolver::current()`), so the idempotency key is per tenant (`bni:qris:t1:INV-1`).
- A paid amount with a non-zero digit past two decimals is a mismatch (`BniPaymentMismatch`, bill stays unpaid) in
  callbacks, `bni:reconcile` and `queryPayment()`.
- Outbound connection errors/timeouts throw `BniApiException` (`bniCode` `CONNECTION_ERROR`) instead of
  `ConnectionException`; `queryPayment()` of an unknown bill throws `BniBillingNotFoundException` instead of
  `InvalidArgumentException`; `BniConfigException` extends the new `BniValidationException`.
- Removed the stale docs for `BniQrisClient::createDynamic()` / `inquiryStatus()` (no longer in the code).

### Added
- `php artisan bni:install` (publishes `bni-config` + `bni-migrations`, idempotent, `--force`).
- Golden tests: callback responses are byte-identical to 2.4.0 with the response envelope off and on.
- PHPStan level 5 (baseline), money lint, README lint, 4-cell CI (PHP 8.3/8.4 × Laravel 12/13), dependabot,
  CODEOWNERS, `UPGRADE.md`.

## [2.4.0] - 2026-12-26

### Fixed
- `createVa()` / `updateVa()` read the response as `$res['data']`, but the client returns the decrypted payload itself, so a virtual account number assigned by BNI was never stored (`bni_billings.virtual_account` stayed null unless the request carried it).

### Added
- `ESolution\BNIPayment\Testing\BniFake`: `Http::fake`-based fake of the eCollection (VA create/update/inquiry, BniEnc) and
  QRIS SNAP (token, generate, query) hosts with generated test credentials, `failNext()`, `markVaPaid()` / `markQrisPaid()`
  and intent assertions (`assertVaCreated()`, `assertQrGenerated()`, `assertNothingSent()`, ...).
- `ESolution\BNIPayment\Testing\BniCallback`: builders for correctly encrypted VA notifications and signed QRIS notify /
  SNAP B2B token requests (`vaPaid()`, `legacy()`, `qrisPaid()`, `qrisFailed()`, `accessToken()`, `forTenant()`, `toRequest()`, `send()`;
  QRIS `send()` gets its token from the real token route).
- The fake rejects like BNI: undecryptable VA payload (`002`), duplicate create (`105`), unknown update/inquiry (`101`),
  bad SNAP token signature / Bearer token / `X-SIGNATURE` (HTTP 401). Both helpers throw `LogicException` outside tests.
- README "Testing" / AGENTS.md "Testing in apps" examples.

## [2.3.1] - 2026-12-26

### Documentation
- README / AGENTS.md: only the `{tenantId}` QRIS routes (SNAP B2B token, `qr-mpm-notify`) are tenant-aware;
  `/bni/va/callback`, `/bni/va/payment-notification`, `/bni/qris/callback` and `bni:reconcile` run on the
  central/default connection only, so VA bills must live there.

## [2.3.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every route (generated with dedoc/scramble 0.13.55 via Testbench,
  `tools/openapi.php`). QRIS/SNAP routes list `X-SIGNATURE` in `x-signature-header`; mock routes are included.
- `composer openapi` (regenerate) and `composer openapi:check` (fails on drift; CI, PHP 8.4/Laravel 13 cell).
- PHPDoc and Scramble attributes (`BodyParameter`, `HeaderParameter`, `Response`) on the callback/token/mock
  controllers to document headers and the BniEnc / raw-JSON bodies. Attributes are inert at runtime (dedoc/scramble
  is a dev dependency only).

### Removed
- Postman collection (`postman/`); use `docs/openapi.json` instead.

## [2.2.0] - 2026-12-26

### Fixed
- **Behaviour change:** installment bills (`billing_type` `i`) now keep the cumulative paid amount in
  `bni_billings.payment_amount` when the final payment marks them paid. Previously the final callback (or reconcile /
  `queryPayment`) overwrote it with only the last instalment, so listeners reading `$event->billing->payment_amount`
  understated the payment. Other billing types are unchanged.
- `--tag=bni-migrations` did not publish the 2.1.0 `qris_reference_no` index migration. The tag now publishes the whole
  `database/migrations` directory, so every package migration is covered (test added).
- 2.1.0 upgrade note: migrations are publish-only, so `php artisan migrate` alone does nothing. Run
  `php artisan vendor:publish --tag=bni-migrations` then `php artisan migrate` (already-published files are skipped).

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt`: package reference for developers and AI agents (API, routes, events,
  callback verification / idempotency / amount rules, app-side accounting journals).

## [2.1.0] - 2026-12-26

### Added
- Migration adding an index on `bni_billings.qris_reference_no` (QRIS notify / payment lookups no longer scan the table). Run `php artisan vendor:publish --tag=bni-migrations` then `php artisan migrate` (see 2.2.0: the tag missed this file in 2.1.0).
- `BniException` base exception (extends `RuntimeException`) and `BniConfigException` for missing/invalid keys or credentials.

### Changed
- Access-token failures throw `BniApiException` (HTTP error or empty token; `bniCode` from `responseCode` when present) and key/credential problems throw `BniConfigException` instead of a plain `RuntimeException`. Messages are unchanged; both still extend `RuntimeException`.
- `BniApiException` now extends `BniException`; its `bniCode` argument is optional.

## [2.0.1] - 2026-12-25

### Fixed
- SNAP/QRIS request logs store `amount` as the validated plain decimal string sent to BNI instead of casting it to float, so the decimal log column keeps every digit. Non-numeric or exponent-notation values are logged as `0`.

## [2.0.0] - 2026-12-25

### Security
- QRIS notify: `X-SIGNATURE` is now enforced (HMAC-SHA512 / RSA per `signature_type`), `X-TIMESTAMP` must be fresh, and the body is validated, all before any DB write or event.
- VA callback / payment notification: payload must decrypt with the configured client secret (`bni.va_callback`); unauthenticated requests are rejected.
- Idempotent callbacks via `bni_callback_logs.external_id` (unique); redelivery is a no-op.
- Bills are marked paid only when the status is success and the amount equals `trx_amount` (bcmath); `BniBillingPaid` fires once, after commit.
- `bni:reconcile` and `BniQrisClient::queryPayment()` now mark bills paid through the same path as callbacks (`BniBillingSettler`: row lock, success status + exact amount, event once after commit); inquiry responses no longer overwrite the stored `trx_amount`.
- Amount rules follow the BNI `billing_type` (`c` exact, `o` any > 0, `m`/`n` minimum, `x` maximum, `i` installment by cumulative amount).
- BniEnc ciphertext is masked in controller logs and no longer stored in `bni_payment_logs.response_payload`.
- QRIS notify only accepts `IDR`.
- Access-token endpoint checks `X-TIMESTAMP` freshness; issued tokens stored hashed.
- Removed the hard-coded sample SNAP client/secret from `config/bni.php`.
- Mock routes disabled unless `BNI_MOCK_ROUTES=true`.
- Controller logs no longer include stack traces; more secret keys masked.

### Added
- `BniPaymentMismatch` event, `BniCallbackLog` model, `bni.callback_timestamp_tolerance`, `bni.va_callback`, `bni.routes.mock`.
- Testbench test suite (`composer test`) and GitHub Actions CI.

### Changed
- `BniPaymentReceived::$payload` now carries the decrypted VA data.
- Requires Laravel 12/13 (Laravel 11 dropped: security advisories), PHP ^8.2, ext-bcmath.

### Fixed
- A bill with no `billing_type` and `trx_amount` 0 is settled as open payment, matching BNI eCollection spec 3.6.
- `BaseClient::snapRequest()` referenced `BniSnapAuth` without importing it.
- Reconciler read `data` from the already-decrypted inquiry response, so it never detected payments.
- `BniQrisAuth` / `BniQrisClient` default config read `bri.qris` (typo) and crashed on a missing `debug` key; default is now `bni.snap` + `bni.qris`.
- Inbound QRIS signatures are verified over the raw request body first, so bodies with `\/` or `\uXXXX` escapes are no longer rejected.
- SNAP requests now send exactly the minified JSON body that was signed (bodies containing `/` previously failed signature checks).
- `bni:reconcile` read undefined `bni.secret` / `bni.prefix`; added them (`BNI_VA_SECRET`, `BNI_VA_PREFIX`).
- Access-token migration is now publishable with `--tag=bni-migrations`.
