<?php

namespace App\Security;

use DateTimeImmutable;

final class OpenedEnvelope
{
    public function __construct(
        public readonly string $messageId,
        public readonly string $keyId,
        public readonly DateTimeImmutable $expiresAt,
        public readonly array $payload,
    ) {}
}
