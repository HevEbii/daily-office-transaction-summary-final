<?php

namespace App\Security;

use InvalidArgumentException;

/**
 * Named AES-256 keys. More than one is held during a rotation
 * (SECURE_DESIGN.md §6). Error messages never include key material.
 */
final class KeyRing
{
    /** @param array<string, string> $keys key ID => 32 raw bytes */
    public function __construct(public readonly array $keys) {}

    /** Parses "id:base64,id:base64". */
    public static function parse(?string $spec): self
    {
        if ($spec === null || trim($spec) === '') {
            throw new InvalidArgumentException('No delivery keys are configured.');
        }
        $keys = [];
        foreach (explode(',', $spec) as $part) {
            $i = strpos($part, ':');
            if ($i === false || $i === 0) {
                throw new InvalidArgumentException('Each key must be written as id:base64.');
            }
            $id = trim(substr($part, 0, $i));
            $keys[$id] = self::decodeKey($id, trim(substr($part, $i + 1)));
        }

        return new self($keys);
    }

    public static function decodeKey(string $id, ?string $value): string
    {
        $bytes = base64_decode((string) $value, true);
        if ($bytes === false) {
            throw new InvalidArgumentException("Delivery key \"{$id}\" is not valid base64.");
        }
        if (strlen($bytes) !== 32) {
            throw new InvalidArgumentException("Delivery key \"{$id}\" must be exactly 32 bytes.");
        }

        return $bytes;
    }

    public function get(string $id): ?string
    {
        return $this->keys[$id] ?? null;
    }
}
