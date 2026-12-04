<?php

namespace App\Domain;

/** A failure that may succeed if tried again (e.g. gateway 503, timeout). */
class TransientFailure extends JobFailure
{
    public function retryable(): bool
    {
        return true;
    }
}
