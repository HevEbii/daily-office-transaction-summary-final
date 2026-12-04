<?php

namespace App\Domain;

use RuntimeException;

/**
 * Failure classification drives the retry decision:
 *  - TransientFailure: retried by the queue with bounded backoff.
 *  - PermanentFailure: never retried; routed to the manual-review queue.
 */
abstract class JobFailure extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    abstract public function retryable(): bool;
}
