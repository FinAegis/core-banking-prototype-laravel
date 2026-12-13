<?php

declare(strict_types=1);

namespace App\Domain\Sepa\Finventi;

use OpenSSLAsymmetricKey;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Checks the signature Finventi puts on every webhook. The signed text is
 * the raw body, the receiving tenant id and the timestamp, joined by dots,
 * signed with RSASSA-PKCS1-v1_5 over SHA-256. The signature arrives in the
 * header finventi-signature-N, where N is the key version.
 *
 * Finventi signs the webhooks of every tenant with the same key, so the
 * tenant in the signed text must be ours. A webhook signed longer ago than
 * the configured age is refused, so a recorded webhook cannot be replayed
 * later; Finventi signs every retry again, so retries still pass.
 */
final class FinventiWebhookVerifier
{
    /**
     * The public keys Finventi publishes for checking its webhooks (key
     * version 1). A rotated key is set with SEPA_FINVENTI_WEBHOOK_PUBLIC_KEY.
     * A test pins the SHA-256 fingerprint of each key, so a copy that is
     * damaged or changed fails the build instead of every webhook.
     */
    public const array PUBLISHED_KEYS = [
        'sandbox' => "-----BEGIN PUBLIC KEY-----\n"
            . "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAvoc7GrFbduCeSVxFPJ3l\n"
            . "a0NRa0caUqBddQAOUxuHTOuShOvdKbxRYc5u1vb9YNLJWjx4XSHESp8Q7oocqXt8\n"
            . "+weBFsk/kAtJ4zjbYPY1PvAOLe+WObdxxZtfwzpwVxbtP6GQk5aUi2HbITe3EDf/\n"
            . "7WEmvnAcWm++Mo6+GSh2Ky1t6o4htrx1lH2gYVg0iRHx1W9lLXjMl/5oLi1C6dtx\n"
            . "TnBmXMlN/NT5YYU4lVlXQBZzS7a8ZgwosfW+v1uCimzbGcWytmmcFISjSNqkYaeg\n"
            . "IXDYwKLwlsWtm975ln6UL20KcSt7ia+Lpuv7cdxJlOY95y0ds/PCw1x0HEPxU+44\n"
            . "swIDAQAB\n"
            . "-----END PUBLIC KEY-----\n",
        'production' => "-----BEGIN PUBLIC KEY-----\n"
            . "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA1pTRk8oUoGAAgXE8Gni8\n"
            . "xvG2MJz6uYkZcNlXhPTrsxfqD4W5uDZOhy7APLz47Plcv+XL45kO0BFgjYHDRASx\n"
            . "IIb6K5+YVyf9p1biLdZgf047wxwuC65bT6ddhuSX9FrMEtgPvghltSSfTZjdwVck\n"
            . "QNE2JEV7vcIfq3ke5US+SP+6AHIcPyXypslp50CtO8wpZG+pz7rSdOoiRFTMhzVZ\n"
            . "efDetRcnFv6DoAdapOiNVG9MBPqnE+BT5mnAlgF6V551ZJFOMhFvm/cLtP3Gj2a9\n"
            . "/zNeCT1ZXHIuqxwrBUy/R8RSKJJIBWUbJEHF+pcPite+MgJm529Bt6K4mGCv1Nzv\n"
            . "GwIDAQAB\n"
            . "-----END PUBLIC KEY-----\n",
    ];

    public function verify(string $body, HeaderBag $headers): bool
    {
        $version = max(1, (int) config('sepa.finventi.webhook_signature_version', 1));
        $signature = (string) $headers->get("finventi-signature-{$version}", '');
        $tenant = (string) $headers->get('finventi-receiver-tenant-id', '');
        $timestamp = (string) $headers->get('finventi-signature-timestamp', '');
        $ourTenant = trim((string) config('sepa.finventi.tenant_id', ''));

        if ($signature === '' || $tenant === '' || $ourTenant === '' || ! hash_equals($ourTenant, $tenant)) {
            return false;
        }

        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return false;
        }

        $maxAge = max(1, (int) config('sepa.finventi.webhook_max_age_seconds', 300));
        if (abs(now()->getTimestamp() - (int) $timestamp) > $maxAge) {
            return false;
        }

        return $this->signatureMatches($body, $tenant, $timestamp, $signature);
    }

    public function signatureMatches(string $body, string $tenant, string $timestamp, string $signature): bool
    {
        $key = $this->publicKey();
        $raw = base64_decode($signature, true);
        if (! $key instanceof OpenSSLAsymmetricKey || $raw === false || $raw === '') {
            return false;
        }

        return openssl_verify($body . '.' . $tenant . '.' . $timestamp, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private function publicKey(): ?OpenSSLAsymmetricKey
    {
        $pem = trim((string) config('sepa.finventi.webhook_public_key', ''));
        if ($pem === '') {
            $pem = self::PUBLISHED_KEYS[(string) config('sepa.finventi.environment', 'sandbox')] ?? '';
        }
        if ($pem === '') {
            return null;
        }

        $key = openssl_pkey_get_public(str_replace('\n', "\n", $pem));

        return $key === false ? null : $key;
    }
}
