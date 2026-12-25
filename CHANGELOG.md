# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased] - 2.0.0

### Security
- QRIS notify: `X-SIGNATURE` is now enforced (HMAC-SHA512 / RSA per `signature_type`), `X-TIMESTAMP` must be fresh, and the body is validated, all before any DB write or event.
- VA callback / payment notification: payload must decrypt with the configured client secret (`bni.va_callback`); unauthenticated requests are rejected.
- Idempotent callbacks via `bni_callback_logs.external_id` (unique); redelivery is a no-op.
- Bills are marked paid only when the status is success and the amount equals `trx_amount` (bcmath); `BniBillingPaid` fires once, after commit.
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
- `BaseClient::snapRequest()` referenced `BniSnapAuth` without importing it.
