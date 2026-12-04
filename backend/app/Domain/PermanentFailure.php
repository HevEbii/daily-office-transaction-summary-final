<?php

namespace App\Domain;

/** A failure that will not go away by retrying (e.g. recipient rejected). */
class PermanentFailure extends JobFailure
{
    public function retryable(): bool
    {
        return false;
    }
}
