<?php

namespace App\Support;

use RuntimeException;

/**
 * An error returned to the client in the standard envelope:
 * {"error": {"code": "...", "message": "...", "details": {...}}}
 */
class ApiError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }

    public static function validation(string $message, array $fields): self
    {
        return new self(422, 'VALIDATION_FAILED', $message, ['fields' => $fields]);
    }
}
