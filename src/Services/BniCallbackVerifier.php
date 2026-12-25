<?php

namespace ESolution\BNIPayment\Services;

/**
 * Inbound (BNI -> app) request verification helpers. All checks are timing-safe
 * and must run before any DB write or event.
 */
final class BniCallbackVerifier
{
    private const AMOUNT = '/^\d+(\.\d+)?$/';

    /** X-TIMESTAMP (ISO-8601) within bni.callback_timestamp_tolerance seconds of now. */
    public static function timestampIsFresh(?string $timestamp): bool
    {
        if (! $timestamp || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}:\d{2}|Z)$/', $timestamp)) {
            return false;
        }

        $time = strtotime($timestamp);

        return $time !== false && abs(time() - $time) <= (int) config('bni.callback_timestamp_tolerance', 300);
    }

    /**
     * SNAP inbound X-SIGNATURE.
     * signature_type 1: HMAC-SHA512(client_secret) incl. access token (same signer as outbound, BniQrisAuth).
     * signature_type 2: SHA256withRSA, verified with the client's public key.
     *
     * The body hash is tried over the raw request bytes first (what BNI actually signed),
     * then over the decoded + re-minified body.
     *
     * @param  string[]  $paths  candidate EndpointUrl values (full path and /snap/... suffix)
     */
    public static function snapSignatureIsValid(array $clientConfig, string $signature, array $paths, array $body, string $timestamp, string $token, ?string $rawBody = null): bool
    {
        if ($signature === '') {
            return false;
        }

        $paths = array_filter($paths);
        $bodies = array_values(array_unique(array_filter([
            $rawBody === null ? null : trim($rawBody),
            empty($body) ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ], 'is_string')));

        if ((int) ($clientConfig['signature_type'] ?? 1) === 1) {
            if (empty($clientConfig['client_secret'])) {
                return false;
            }
            $auth = new BniQrisAuth($clientConfig);
            foreach ($bodies as $bodyString) {
                foreach ($paths as $path) {
                    if (hash_equals($auth->buildRequestSignature('POST', $path, $bodyString, $timestamp, $token), $signature)) {
                        return true;
                    }
                }
            }

            return false;
        }

        $key = self::publicKey($clientConfig['public_key_path'] ?? null);
        $raw = base64_decode($signature, true);
        if (! $key || $raw === false) {
            return false;
        }

        foreach ($bodies as $bodyString) {
            $bodyHash = strtolower(hash('sha256', $bodyString));
            foreach ($paths as $path) {
                if (openssl_verify("POST:{$path}:{$bodyHash}:{$timestamp}", $raw, $key, OPENSSL_ALGO_SHA256) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Loads a PEM public key; relative paths resolve from base_path(). */
    public static function publicKey(?string $path): ?\OpenSSLAsymmetricKey
    {
        if (! $path) {
            return null;
        }

        $full = str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);
        if (! is_file($full) || ! is_readable($full)) {
            return null;
        }

        return openssl_pkey_get_public(file_get_contents($full)) ?: null;
    }

    /** Decimal-safe amount equality (bcmath, 2 decimals). Malformed input never matches. */
    public static function amountsMatch(mixed $paid, mixed $billed): bool
    {
        return self::compareAmounts($paid, $billed) === 0;
    }

    /** bccomp at 2 decimals; null when either side is not a plain non-negative decimal. */
    public static function compareAmounts(mixed $a, mixed $b): ?int
    {
        $a = (string) $a;
        $b = (string) $b;

        return preg_match(self::AMOUNT, $a) === 1 && preg_match(self::AMOUNT, $b) === 1
            ? bccomp($a, $b, 2)
            : null;
    }
}
