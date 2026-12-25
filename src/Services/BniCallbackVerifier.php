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
     * @param  string[]  $paths  candidate EndpointUrl values (full path and /snap/... suffix)
     */
    public static function snapSignatureIsValid(array $clientConfig, string $signature, array $paths, array $body, string $timestamp, string $token): bool
    {
        if ($signature === '') {
            return false;
        }

        $paths = array_filter($paths);

        if ((int) ($clientConfig['signature_type'] ?? 1) === 1) {
            if (empty($clientConfig['client_secret'])) {
                return false;
            }
            $auth = new BniQrisAuth($clientConfig);
            foreach ($paths as $path) {
                if (hash_equals($auth->buildRequestSignature('POST', $path, $body, $timestamp, $token), $signature)) {
                    return true;
                }
            }

            return false;
        }

        $key = self::publicKey($clientConfig['public_key_path'] ?? null);
        $raw = base64_decode($signature, true);
        if (! $key || $raw === false) {
            return false;
        }

        $bodyHash = strtolower(hash('sha256', empty($body) ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
        foreach ($paths as $path) {
            if (openssl_verify("POST:{$path}:{$bodyHash}:{$timestamp}", $raw, $key, OPENSSL_ALGO_SHA256) === 1) {
                return true;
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
        $paid = (string) $paid;
        $billed = (string) $billed;

        return preg_match(self::AMOUNT, $paid) === 1
            && preg_match(self::AMOUNT, $billed) === 1
            && bccomp($paid, $billed, 2) === 0;
    }
}
