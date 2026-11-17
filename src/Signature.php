<?php

namespace Central\Bridge;

/**
 * Assinatura HMAC do contrato (§2).
 *
 * payload   = UPPER(method) \n pathWithQuery \n timestamp \n sha256_hex(rawBody)
 * signature = hex(hmac_sha256(token, payload))
 */
final class Signature
{
    public const MAX_SKEW_SECONDS = 300;

    public static function payload(string $method, string $pathWithQuery, string|int $timestamp, string $rawBody): string
    {
        return implode("\n", [strtoupper($method), $pathWithQuery, (string) $timestamp, hash('sha256', $rawBody)]);
    }

    public static function sign(string $token, string $method, string $pathWithQuery, string|int $timestamp, string $rawBody): string
    {
        return hash_hmac('sha256', self::payload($method, $pathWithQuery, $timestamp, $rawBody), $token);
    }

    /**
     * Verifica na ordem do contrato.
     *
     * @return 'valid'|'unauthorized'|'timestamp_skew'|'signature_invalid'
     */
    public static function verify(
        ?string $token,
        string $method,
        string $pathWithQuery,
        string $rawBody,
        ?string $timestamp,
        ?string $signature,
        int $now,
        int $maxSkewSeconds = self::MAX_SKEW_SECONDS,
    ): string {
        $token = (string) $token;
        $signature = trim((string) $signature);
        $timestamp = trim((string) $timestamp);

        if ($token === '' || $signature === '' || preg_match('/\A[0-9]{1,12}\z/', $timestamp) !== 1) {
            return 'unauthorized';
        }
        if (abs($now - (int) $timestamp) > $maxSkewSeconds) {
            return 'timestamp_skew';
        }
        if (preg_match('/\A[0-9a-fA-F]{64}\z/', $signature) !== 1) {
            return 'signature_invalid';
        }

        $expected = self::sign($token, $method, $pathWithQuery, $timestamp, $rawBody);

        return hash_equals($expected, strtolower($signature)) ? 'valid' : 'signature_invalid';
    }
}
