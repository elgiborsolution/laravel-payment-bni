# elgibor-solution/laravel-payment-bni

Namespace: `ESolution\BNIPayment`

Laravel package to integrate **BNI Virtual Account / eCollection** and **BNI QRIS SNAP BI (MPM)** with:

- ✅ VA: create, update, inquiry
- ✅ QRIS SNAP BI (Dynamic QR MPM + Inquiry)
- ✅ Access Token B2B (SNAP)
- ✅ X-SIGNATURE (HMAC / RSA)
- ✅ Webhook payment notification
- ✅ Audit trail ke DB (request/response)
- ✅ Error handling granular (kode BNI)
- ✅ DB Config (override config file)
- ✅ Mirror billing + reconcile (scheduler)
- ✅ Events: `BniBillingPaid` (implements laravel-support `PaymentReceived`), `BniVaNotificationReceived`, `BniBillingExpired`, `BniPaymentMismatch`
- ✅ Unit tests (Orchestra), OpenAPI 3.1 spec (`docs/openapi.json`)

---

## Installation

```bash
composer require elgibor-solution/laravel-payment-bni
```

Publish config & migrations, then migrate. Migrations are **publish-only** (not auto-loaded), so always publish
them (`bni:install` or `vendor:publish --tag=bni-migrations`) then `migrate`, also after upgrading to a version that
adds a migration:

```bash
php artisan bni:install   # publishes bni-config + bni-migrations (existing files kept unless --force), prints next steps
php artisan migrate       # + php artisan tenants:migrate when you use the tenant QRIS routes
```

Requires PHP ^8.3, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed automatically).

See [AGENTS.md](AGENTS.md) for a compact reference (API, routes, events, invariants).

---

## Configuration

File utama konfigurasi: **`config/bni.php`**

### ENV minimal

```env
# General BNI
BNI_HOSTNAME=api.bni-ecollection.com
BNI_HOSTNAME_STAGING=apibeta.bni-ecollection.com
BNI_PORT=443
BNI_ORIGIN=https://your-domain.com
BNI_CLIENT_ID=your_bni_client_id
BNI_TIMEOUT=15
BNI_VERIFY_SSL=true
BNI_DEBUG=true        # true = sandbox / staging

# ==== QRIS SNAP / SNAP BI ====
BNI_SNAP_BASE_URL=https://merchant-api.qris-bni.com/apisnap
BNI_SNAP_BASE_URL_STAGING=https://qris-merchant-api.spesandbox.com/apisnap
BNI_SNAP_CLIENT_ID=your_snap_client_id
BNI_SNAP_CLIENT_KEY=your_snap_client_key
BNI_SNAP_CLIENT_SECRET=your_snap_client_secret
BNI_SNAP_PARTNER_ID=your_partner_id
BNI_SNAP_VERSION=v1.0
BNI_SNAP_PRIVATE_KEY_PATH=/full/path/to/private_key.pem
BNI_SNAP_SIGNATURE_TYPE=1   # 1=HMAC+Token, 2=RSA no token

# ==== QRIS Merchant Info ====
BNI_QRIS_MERCHANT_ID=00007100010926
BNI_QRIS_TERMINAL_ID=213141251124
BNI_QRIS_PATH_GENERATE_QR=/v1.0/debit/payment-qr/qr-mpm
BNI_QRIS_PATH_QUERY_PAYMENT=/v1.0/debit/payment-qr/qr-mpm/status
BNI_QRIS_PATH_ACCESS_TOKEN=/access-token/b2b
```

### Potongan `config/bni.php` (versi baru)

```php
return [
    'hostname' => env('BNI_HOSTNAME', 'api.bni-ecollection.com'),
    'hostname_staging' => env('BNI_HOSTNAME_STAGING', 'apibeta.bni-ecollection.com'),
    'port' => (int) env('BNI_PORT', 443),
    'origin' => env('BNI_ORIGIN', 'your-origin'),
    'client_id' => env('BNI_CLIENT_ID', '320'),
    'timeout' => (int) env('BNI_TIMEOUT', 15),
    'verify_ssl' => (bool) env('BNI_VERIFY_SSL', true),

    'debug' => (bool) env('BNI_DEBUG', false),

    'snap' => [
        'base_url' => env('BNI_SNAP_BASE_URL', 'https://merchant-api.qris-bni.com/apisnap'),
        'base_url_staging' => env('BNI_SNAP_BASE_URL_STAGING', 'https://qris-merchant-api.spesandbox.com/apisnap'),
        'version' => env('BNI_SNAP_VERSION', 'v1.0'),
        'client_id' => env('BNI_SNAP_CLIENT_ID', env('BNI_CLIENT_ID')),
        'client_key' => env('BNI_SNAP_CLIENT_KEY', env('BNI_CLIENT_ID')),
        'client_secret' => env('BNI_SNAP_CLIENT_SECRET', ''),
        'partner_id' => env('BNI_SNAP_PARTNER_ID', ''),
        'private_key_path' => env('BNI_SNAP_PRIVATE_KEY_PATH', storage_path('app/bni/snap_private_key.pem')),
        'public_key_path' => env('BNI_SNAP_PUBLIC_KEY_PATH', storage_path('app/bni/snap_public_key.pem')),
        'signature_type' => (int) env('BNI_SNAP_SIGNATURE_TYPE', 1),
        'timeout' => (int) env('BNI_SNAP_TIMEOUT', env('BNI_TIMEOUT', 15)),
        'verify_ssl' => (bool) env('BNI_SNAP_VERIFY_SSL', env('BNI_VERIFY_SSL', true)),
    ],

    'routes' => [
        'enabled' => true,                         // false: no routes at all
        'prefix' => env('BNI_ROUTE_PREFIX', ''),   // callback routes; SNAP tenant routes always live under api/
        'webhook_middleware' => ['api'],           // every callback route (signatures are checked in code)
        'mock' => (bool) env('BNI_MOCK_ROUTES', false),
    ],

    'qris' => [
        'merchant_id' => env('BNI_QRIS_MERCHANT_ID', ''),
        'terminal_id' => env('BNI_QRIS_TERMINAL_ID', ''),
        'path_access_token'  => env('BNI_QRIS_PATH_ACCESS_TOKEN', '/access-token/b2b'),
    ],

    'schedule' => [
        'enabled' => env('BNI_SCHEDULE_ENABLED', false),
        'cron' => env('BNI_SCHEDULE_CRON', '*/5 * * * *'),
    ],
];
```

> ⚠️ **Catatan:** Untuk VA / eCollection masih memakai mekanisme lama (BniEnc). SNAP BI khusus untuk channel `qris`.

Responses: every route is a BNI callback, so bodies always use BNI's formats (`{"status": "000"}`, SNAP
`responseCode`), also when the app sets `ELGIBOR_RESPONSE_ENVELOPE=true` (the envelope never applies to callbacks).

---

## Permissions

None. All routes are provider callbacks authenticated by signature/encryption; VA/QRIS creation is done in PHP.

---

## Events

All in `ESolution\BNIPayment\Events\`, dispatched after the DB transaction commits.

| Event | When | Payload |
| --- | --- | --- |
| `BniBillingPaid` | A bill became paid (callback, `bni:reconcile` or `queryPayment()`), once | implements `ElgiborSolution\Support\Payments\PaymentReceived`; also `$billing`, `$tenantId` |
| `BniVaNotificationReceived` | Every new verified VA notification (renamed from `BniPaymentReceived` in 3.0) | `array $payload` (decrypted VA data), `int $apiCallId` |
| `BniPaymentMismatch` | Success status but the amount fails the `billing_type` rule; bill stays unpaid | `$billing`, `string $paidAmount`, `array $payload`, `$tenantId` |
| `BniBillingExpired` | `bni:reconcile` sees an expired bill | `$billing` |

Mark invoices paid in one (queued) listener for every bank:

```php
use ElgiborSolution\Support\Payments\PaymentReceived;

Event::listen(PaymentReceived::class, WritePaymentJournal::class);
// $payment->provider() 'bni', channel() 'va'|'qris', reference() = trx_id, amount() "150000.00",
// currency() 'IDR', paidAt(), tenant() (tenant QRIS route, else the current tenant), verified() true, raw() = payload,
// idempotencyKey() "bni:va::INV-1" -> use it as the journal's unique key
```

Getters return values captured when the bill was settled (safe for queued listeners; they never re-read
`$billing`). Bill types: `BniBillingPaid` fires once, when a bill becomes paid. Installment (`i`) bills fire when the
cumulative total reaches `trx_amount` (`amount()` = cumulative total; partial instalments fire nothing). Open (`o`)
and min/max bills fire on the first accepted payment; later payments on an already-paid bill fire no paid event
(`already_paid`, still `BniVaNotificationReceived`), so reconcile those from BNI reports.

---

## 🧱 Arsitektur Singkat

| Class                      | Fungsi                                               |
| -------------------------- | ---------------------------------------------------- |
| `BaseClient`               | HTTP client, logger, routing ke host BNI (VA / SNAP) |
| `BniVaClient`              | Integrasi BNI Virtual Account / eCollection          |
| `BniQrisClient`            | Integrasi BNI QRIS SNAP BI (generate QR & inquiry)   |
| `BniSnapAuth`              | Access Token B2B, X-SIGNATURE (HMAC / RSA)           |
| `BniEnc`                   | Enkripsi / dekripsi payload BNI VA                   |
| `BniPaymentLog`            | Audit trail request/response                         |
| `BniBilling`               | Mirror data billing VA di DB                         |
| Event `BniVaNotificationReceived` | Dikirim saat ada webhook payment VA          |
| Event `BniBillingPaid`     | Dikirim saat VA sukses dibayar                       |
| Event `BniBillingExpired`  | Dikirim saat VA kedaluwarsa                          |

---

## 🧾 Penggunaan BNI VA / eCollection

### 1. Persiapan data kredensial

Untuk VA, kamu akan menerima dari BNI:

- `client_id`
- `secret_key` (kadang disebut `client_secret` atau `api_key` di dokumen lama)
- Prefix billing (optional, tergantung setup)

**Saran:** simpan di `.env` kamu sendiri:

```env
BNI_VA_CLIENT_ID=your_va_client_id
BNI_VA_SECRET=your_va_secret_key
BNI_VA_PREFIX=SAAS   # contoh prefix untuk nomor VA
```

Dan di `config/services.php` (opsional):

```php
'bni_va' => [
    'client_id' => env('BNI_VA_CLIENT_ID', env('BNI_CLIENT_ID')),
    'secret' => env('BNI_VA_SECRET', ''),
    'prefix' => env('BNI_VA_PREFIX', ''),
],
```

### 2. Membuat VA (Create Billing)

```php
use ESolution\BNIPayment\Clients\BniVaClient;

$clientId = config('services.bni_va.client_id');   // atau config('bni.client_id')
$secret   = config('services.bni_va.secret');
$prefix   = config('services.bni_va.prefix', '');

$client = app(BniVaClient::class);

$response = $client->createVa([
    'type'           => 'createbilling',
    'client_id'      => $clientId,
    'trx_id'         => 'INV-2025-0001',   // unique per invoice
    'trx_amount'     => '150000',          // tanpa desimal
    'billing_type'   => 'c',               // 'c' = closed / fixed amount
    'customer_name'  => 'PT Pelanggan Makmur',
    'customer_email' => 'finance@pelanggan.com',
    'customer_phone' => '08123456789',
    'datetime_expired' => '2025-12-31 23:59:00',
    'description'    => 'Tagihan langganan SaaS bulan Desember 2025',
], $clientId, $prefix, $secret);
```

Paket ini akan otomatis:

- Meng-enkripsi payload
- Memanggil endpoint BNI eCollection
- Menyimpan / mengupdate data ke tabel `bni_billings` via model `BniBilling`:
  - `trx_id`
  - `virtual_account`
  - `trx_amount`
  - `customer_name` / `customer_email` / `customer_phone`
  - `billing_type`
  - `description`
  - `expired_at`

### 3. Update VA (Update Billing)

```php
$response = $client->updateVa([
    'type'           => 'updatebilling',
    'client_id'      => $clientId,
    'trx_id'         => 'INV-2025-0001',
    'trx_amount'     => '200000',
    'customer_name'  => 'PT Pelanggan Makmur',
    'customer_email' => 'finance@pelanggan.com',
    'customer_phone' => '08123456789',
    'billing_type'   => 'c',
    'description'    => 'Update nominal tagihan',
    'datetime_expired' => '2026-01-15 23:59:00',
], $clientId, $prefix, $secret);
```

### 4. Inquiry VA (Cek Status Billing)

```php
$response = $client->inquiryVa('INV-2025-0001', $clientId, $prefix, $secret);

// Contoh akses data:
$status   = $response['status'] ?? null;
$paidAmt  = $response['payment_amount'] ?? null;
```

---

## 🔔 Webhook Payment Notification (VA)

Paket ini menyediakan route webhook default untuk notifikasi pembayaran BNI VA.

### 1. Route

Setelah publish config, route default:

```text
POST /bni/va/payment-notification
```

Route ini (juga `POST /bni/va/callback`, perilaku sama):

- Mendekripsi payload `{"client_id","data"}` dengan secret dari `bni.va_callback` (gagal / client tidak dikenal / timestamp BNI kedaluwarsa → `401 {"status":"999"}`, tanpa tulis DB / event)
- Idempoten per `trx_id` + `payment_ntb` (notifikasi ulang → `{"status":"000"}` tanpa efek)
- Menandai `BniBilling` lunas hanya jika `payment_amount` == `trx_amount`
- Mem-broadcast `BniVaNotificationReceived` (payload = data hasil dekripsi) dan `BniBillingPaid`, masing-masing sekali, setelah commit

### 2. Contoh Listener

Tandai invoice lunas di listener `PaymentReceived` / `BniBillingPaid` (lihat [Events](#events)), bukan di
`BniVaNotificationReceived`:

```php
namespace App\Listeners;

use ElgiborSolution\Support\Payments\PaymentReceived;

class MarkInvoicePaid
{
    public function handle(PaymentReceived $payment): void
    {
        // idempotent: $payment->idempotencyKey() unik per pembayaran
        Invoice::where('number', $payment->reference())->update(['paid_at' => $payment->paidAt()]);
    }
}
```

---

## 🕒 Scheduler & Reconcile

Aktifkan scheduler di `.env`:

```env
BNI_SCHEDULE_ENABLED=true
BNI_SCHEDULE_CRON=*/5 * * * *   # setiap 5 menit
```

Tambahkan ke `app/Console/Kernel.php`:

```php
protected function schedule(Schedule $schedule)
{
    if (config('bni.schedule.enabled')) {
        $schedule->command('bni:reconcile')->cron(config('bni.schedule.cron'));
    }
}
```

`bni:reconcile` memakai kredensial VA dari config: `bni.client_id` (`BNI_CLIENT_ID`), `bni.secret` (`BNI_VA_SECRET`), `bni.prefix` (`BNI_VA_PREFIX`). Tagihan hanya ditandai lunas bila nominal pembayaran sama dengan `trx_amount`.

Jalankan manual:

```bash
php artisan bni:reconcile
```

---

## 💳 Penggunaan BNI QRIS SNAP BI (MPM)

### 1. Inisialisasi Client

```php
use ESolution\BNIPayment\Clients\BniQrisClient;

$qris = new BniQrisClient();
```

### 2. Generate Dynamic QR (MPM)

```php
$response = $qris->generateQr([
    'partnerReferenceNo' => 'INV-2025-0001',
    'amount' => [
        'value' => '15000.00',
        'currency' => 'IDR',
    ],
    'merchantId'    => config('bni.qris.merchant_id'),
    'terminalId'    => config('bni.qris.terminal_id'),
    'validityPeriod'=> '2025-12-31T23:59:00+07:00',
    'additionalInfo'=> [
        'additionalData' => 'Tagihan SaaS Desember 2025',
    ],
]);

$qrContent = $response['qrContent'] ?? null;
```

### 3. Inquiry Payment (MPM Query Payment)

```php
// cukup dengan partnerReferenceNo
$response = $qris->queryPayment('INV-2025-0001');

// atau dengan payload lengkap
$response = $qris->queryPayment([
    'partnerReferenceNo' => 'INV-2025-0001',
]);

$status = $response['responseCode'] ?? null;
```

---

## 🔑 Access Token B2B SNAP

Access Token (`../{version}/access-token/b2b`) diambil otomatis oleh `BaseClient` ketika:

- Channel = `qris`
- `signature_type = 1` (Symmetric Signature with Get Token)

Token disimpan di Laravel Cache.

Jika ingin ambil manual:

```php
use ESolution\BNIPayment\Services\BniSnapAuth;

$token = BniSnapAuth::getAccessToken();
```

---

## 🔐 X-SIGNATURE (HMAC / RSA)

Implementasi mengikuti dokumen **MPM – BNI QR ACQUIRING MERCHANT API SNAP BI v1.5.5**.

### Signature Type 1 – Symmetric (HMAC SHA512)

```text
stringToSign =
  HTTPMethod + ":" +
  EndpointUrl + ":" +
  AccessToken + ":" +
  Lowercase(HexEncode(SHA-256(minify(RequestBody)))) + ":" +
  TimeStamp
```

Header:

- `X-SIGNATURE = HMAC_SHA512(clientSecret, stringToSign)`
- `Authorization: Bearer {accessToken}`

### Signature Type 2 – Asymmetric (RSA SHA256)

```text
stringToSign =
  HTTPMethod + ":" +
  EndpointUrl + ":" +
  Lowercase(HexEncode(SHA-256(minify(RequestBody)))) + ":" +
  TimeStamp
```

Header:

- `X-SIGNATURE = base64(RSA-SHA256(privateKey, stringToSign))`

Paket ini menangani detail tersebut secara otomatis lewat `BniSnapAuth::buildRequestSignature()` dan `BaseClient::snapRequest()`.

---

## 🔒 Security

### Routes

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; no route needs a permission, so there is no `x-permission`; QRIS/SNAP operations list their signature header in `x-signature-header`, VA callbacks are authenticated by the encrypted body). Paths use the default prefix; the mock routes are included but absent at runtime unless `BNI_MOCK_ROUTES=true`.

| Method | Path | Auth |
| ------ | ---- | ---- |
| POST | `/bni/va/callback`, `/bni/va/payment-notification` | Public; BniEnc decryption with the client's secret (BNI eCollection spec) |
| POST | `/api/bni/{tenantId}/snap/v1.0/access-token/b2b` | Public; `X-SIGNATURE` SHA256withRSA verified with BNI public key + `X-TIMESTAMP` window |
| POST | `/api/bni/{tenantId}/snap/v1.0/qr/qr-mpm-notify`, `/bni/qris/callback` | Public; Bearer token from the endpoint above + `X-SIGNATURE` (HMAC-SHA512 for `signature_type` 1, RSA for 2) + `X-TIMESTAMP` window |
| POST/PUT | `/bni/va/mock-*` | Only registered when `BNI_MOCK_ROUTES=true` (local dev only) |

The package exposes no admin/app-facing HTTP routes (create VA / QRIS is done in PHP via the clients), so it defines no permissions.
Callback routes use `bni.routes.webhook_middleware` (default `['api']`); `bni.routes.enabled = false` registers none.

**Multi-tenancy:** only the `{tenantId}` routes (SNAP B2B token and QRIS `qr-mpm-notify`) initialize the tenant
(stancl/tenancy, `config('tenancy.tenant_model')`) and use the tenant connection. `/bni/va/callback`,
`/bni/va/payment-notification`, `/bni/qris/callback` and `php artisan bni:reconcile` run on the central/default
connection only, so VA bills must be stored there.

### Guarantees

- Every callback is authenticated **before** any DB write or event; invalid requests get the provider's error format (`{"status":"999"}` for VA, SNAP `responseCode` for QRIS).
- `X-TIMESTAMP` must be within `bni.callback_timestamp_tolerance` seconds (default 300).
- Idempotency: each notification is recorded in `bni_callback_logs` with a unique `external_id` (`va:{trx_id}:{payment_ntb}`, `qris:{originalReferenceNo}:{latestTransactionStatus}`); redelivery returns success without side effects.
- A bill is marked paid only if the status is success (QRIS `00`) and the amount satisfies its `billing_type` (bcmath, against the stored `trx_amount`):

  | `billing_type` | Rule |
  | --- | --- |
  | `c` (closed), `qris`, other, empty with `trx_amount` > 0 | paid == `trx_amount` |
  | empty with `trx_amount` = 0 | treated as `o` (BNI opens such bills) |
  | `o` (open) | any amount > 0 |
  | `m` / `n` (minimum / open minimum) | paid >= `trx_amount` |
  | `x` (open maximum) | 0 < paid <= `trx_amount` |
  | `i` (installment) | `cumulative_payment_amount` >= `trx_amount`; smaller payments are recorded in `payment_amount` but the bill stays unpaid. `payment_amount` always holds the cumulative total (also once paid, since 2.2.0) |

  Source: BNI eCollection Technical Specification v3.0.3, section 3.6 `billing_type` and Appendix A
  ("Fixed payment: ... exactly the same amount", "Minimum payment: ... greater than or equal",
  "Open maximum payment: ... less than or equal to the requested amount multiple times",
  "Installment/partial payment: ... multiple times as long as paid amount is less than the requested amount").
  BNI publishes this PDF to registered billers only (no public BNI URL); a public copy:
  https://crp.uid.ac.id/client/ujian/JadwalUjianID_4203/BNI_eCollection-API_V3.0.3.pdf

  When the rule fails, `BniPaymentMismatch` fires, a warning is logged and the bill stays unpaid. Later payments on an already-paid open/installment bill are still recorded (`bni_callback_logs`, `BniVaNotificationReceived`) but do not re-fire `BniBillingPaid`.
- QRIS signatures are verified over the raw request body (falling back to the re-minified JSON); only `IDR` amounts are accepted.
  The string-to-sign follows the Bank Indonesia SNAP standard (ASPI): symmetric
  `HMAC_SHA512(clientSecret, METHOD:EndpointUrl:AccessToken:Lowercase(HexEncode(SHA-256(minify(body)))):TimeStamp)`,
  asymmetric `SHA256withRSA` over `METHOD:EndpointUrl:Lowercase(HexEncode(SHA-256(minify(body)))):TimeStamp`
  (https://apidevportal.aspi-indonesia.or.id/api-services/keamanan). BNI's own QRIS portal is login-gated, so the
  BNI-specific page could not be checked; the verifier fails closed on anything else.
- BniEnc ciphertext (`data`) is masked in logs and never stored next to the decrypted payload (BniEnc has no integrity protection, so such pairs would expose the key).
- `BniBillingPaid` fires exactly once per bill, after the DB transaction commits. Callbacks, `bni:reconcile` and `BniQrisClient::queryPayment()` all mark bills paid through `BniBillingSettler`, so the same status + amount rules apply everywhere.
- SNAP access tokens issued to BNI are stored as SHA-256 hashes.
- Controller logs (`BNI_LOGGING_ENABLED`) mask authorization/signature/token/secret fields and omit stack traces. Outbound calls use `bni.timeout` and are never retried.

### Configuration

```php
'callback_timestamp_tolerance' => 300,
'va_callback' => ['<va client_id>' => '<va secret_key>'],   // default: BNI_CLIENT_ID => BNI_VA_SECRET
'callback' => [                                              // SNAP / QRIS inbound clients
    '<X-CLIENT-KEY>' => ['client_secret' => '...', 'public_key_path' => 'storage/keys/bni.pem', 'signature_type' => 1],
],
```

## Testing

### In your app

`BniFake` fakes the BNI hosts over HTTP (sets test credentials in `config('bni.*')`) and `BniCallback` builds correctly
encrypted / signed VA and QRIS callbacks, so your code and the package's real signing, settlement and events run:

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

QRIS: `BniCallback::qrisPaid($billing)` / `qrisFailed($billing, '06')` (after `generateQr()` through the fake), amount
mismatch via `['amount' => ['value' => '1.00']]`, outbound errors via `$bni->failNext('create', 500)`, reconcile via
`$bni->markVaPaid($trxId)`, legacy VA route via `->legacy()`. The fake verifies outbound encryption/signatures like BNI and only runs in the `testing` environment. Full API: [AGENTS.md › Testing in apps](AGENTS.md#testing-in-apps).

### This package

```bash
composer test
```

Atau dari Tinker:

```bash
php artisan tinker

>>> app(ESolution\BNIPayment\Clients\BniVaClient::class)->createVa([...]);
>>> app(ESolution\BNIPayment\Clients\BniQrisClient::class)->generateQr([...]);
```

---

## Upgrading

3.0 changes the routes config (`routes.middleware` → `routes.webhook_middleware`), implements laravel-support's
`PaymentReceived` on `BniBillingPaid`, renames `BniPaymentReceived` to `BniVaNotificationReceived`, adds typed
exceptions and requires PHP ^8.3. Step-by-step diffs for every version: [UPGRADE.md](UPGRADE.md).

---

## 🤝 Contributing

Pull request dan issue sangat diterima.

1. Fork repository
2. Buat branch feature: `git checkout -b feature/nama-feature`
3. Commit & push
4. Buka Pull Request

---

## 📄 License

Apache 2.0

---

## 🧑‍💻 Maintainer

**PT Elgibor Solusi Digital**  
https://elgibor-solution.com

### Exceptions

All package exceptions extend `ESolution\BNIPayment\Exceptions\BniException` (a `RuntimeException`):
`BniApiException` (every outbound failure: HTTP error, BNI error code, or connection error/timeout with
`bniCode = 'CONNECTION_ERROR'`; `bniCode`, `response`, `context`), `BniValidationException` (invalid input or
configuration; `BniConfigException` = missing/invalid keys or credentials extends it) and
`BniBillingNotFoundException` (`BniQrisClient::queryPayment('<trx_id>')` for an unknown bill). Catch `BniException`
to handle all. `src/Testing` helpers throw `LogicException` / `InvalidArgumentException` (test misuse).
