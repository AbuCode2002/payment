<?php

declare(strict_types=1);

namespace App\Payments\Webhooks;

/**
 * Verifies the `Stripe-Signature` header without pulling in stripe-php.
 *
 * Header shape: `t=1492774577,v1=5257a869e7…,v1=…`
 * Signed payload: `"{t}.{raw body}"`, HMAC-SHA256 with the endpoint secret.
 *
 * Two things matter and are easy to get wrong:
 *  - the RAW body must be hashed, not a re-encoded array (key order and
 *    whitespace change the hash);
 *  - the timestamp must be checked, otherwise a captured request can be
 *    replayed against you forever.
 */
class StripeSignatureVerifier
{
    public function verify(string $rawPayload, ?string $signatureHeader, ?string $secret = null, ?int $now = null): bool
    {
        $secret ??= (string) config('services.stripe.webhook_secret');
        $now ??= time();

        if ($signatureHeader === null || $signatureHeader === '' || $secret === '') {
            return false;
        }

        $parsed = $this->parseHeader($signatureHeader);

        if ($parsed['timestamp'] === null || $parsed['signatures'] === []) {
            return false;
        }

        $tolerance = (int) config('services.stripe.tolerance_seconds', 300);

        if ($tolerance > 0 && abs($now - $parsed['timestamp']) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $parsed['timestamp'].'.'.$rawPayload, $secret);

        foreach ($parsed['signatures'] as $candidate) {
            // Constant time: a timing-leaky compare here would let an attacker
            // brute-force a valid signature byte by byte.
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    public function sign(string $rawPayload, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$rawPayload, $secret);

        return "t={$timestamp},v1={$signature}";
    }

    /** @return array{timestamp: ?int, signatures: list<string>} */
    private function parseHeader(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            [$key, $value] = $pair;

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            }

            if ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        return ['timestamp' => $timestamp, 'signatures' => $signatures];
    }
}
