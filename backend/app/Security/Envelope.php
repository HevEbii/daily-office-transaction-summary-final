<?php

namespace App\Security;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Authenticated encryption of one message with AES-256-GCM through PHP's
 * OpenSSL extension (DR-11). The header is additional authenticated data,
 * so changing any of it makes the tag check fail.
 */
final class Envelope
{
    private const CIPHER = 'aes-256-gcm';

    private const TAG_BYTES = 16;

    private const NONCE_BYTES = 12;

    private static function aad(int $v, string $kid, string $mid, string $iat, string $exp): string
    {
        return json_encode([$v, $kid, $mid, $iat, $exp], JSON_UNESCAPED_SLASHES);
    }

    private static function stamp(DateTimeInterface $t): string
    {
        return DateTimeImmutable::createFromInterface($t)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @return array<string, int|string> */
    public static function seal(array $payload, string $keyId, string $key, DateTimeInterface $now, int $ttlSeconds): array
    {
        // 96 random bits: message IDs are not secrets, but this makes collisions negligible.
        $mid = 'MSG-'.bin2hex(random_bytes(12));
        $iat = self::stamp($now);
        $exp = self::stamp(DateTimeImmutable::createFromInterface($now)->modify("+{$ttlSeconds} seconds"));
        // A fresh random 96-bit nonce per message; never reused or derived.
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $cipher = openssl_encrypt(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad(1, $keyId, $mid, $iat, $exp), self::TAG_BYTES,
        );

        return [
            'v' => 1,
            'kid' => $keyId,
            'mid' => $mid,
            'iat' => $iat,
            'exp' => $exp,
            'n' => base64_encode($nonce),
            'c' => base64_encode($cipher),
            't' => base64_encode($tag),
        ];
    }

    /**
     * Authenticates first, then checks expiry. Throws EnvelopeInvalid for any
     * problem except expiry, so the caller cannot tell a wrong key from tampering.
     */
    public static function open(array $e, KeyRing $keys, DateTimeInterface $now): OpenedEnvelope
    {
        try {
            $v = $e['v'] ?? null;
            $kid = $e['kid'] ?? null;
            $mid = $e['mid'] ?? null;
            $iat = $e['iat'] ?? null;
            $exp = $e['exp'] ?? null;
            if ($v !== 1 || ! is_string($kid) || ! is_string($mid) || ! is_string($iat) || ! is_string($exp)) {
                throw new EnvelopeInvalid;
            }
            $key = $keys->get($kid);
            $nonce = base64_decode((string) ($e['n'] ?? ''), true);
            $cipher = base64_decode((string) ($e['c'] ?? ''), true);
            $tag = base64_decode((string) ($e['t'] ?? ''), true);
            if ($key === null || $nonce === false || strlen($nonce) !== self::NONCE_BYTES
                || $cipher === false || $tag === false || strlen($tag) !== self::TAG_BYTES) {
                throw new EnvelopeInvalid;
            }
            $clear = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad(1, $kid, $mid, $iat, $exp));
            if ($clear === false) {
                throw new EnvelopeInvalid;
            }
            $expiresAt = new DateTimeImmutable($exp);
            if ($expiresAt <= DateTimeImmutable::createFromInterface($now)) {
                throw new EnvelopeExpired;
            }
            $payload = json_decode($clear, true);
            if (! is_array($payload) || array_is_list($payload)) {
                throw new EnvelopeInvalid;
            }

            return new OpenedEnvelope($mid, $kid, $expiresAt, $payload);
        } catch (EnvelopeExpired $x) {
            throw $x;
        } catch (Throwable) {
            // Wrong tag, wrong key, malformed fields: all look the same to the caller.
            throw new EnvelopeInvalid;
        }
    }
}
