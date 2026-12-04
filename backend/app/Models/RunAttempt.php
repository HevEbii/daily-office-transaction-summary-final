<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One attempt of one stage (aggregate or deliver) of a summary run. */
class RunAttempt extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'retryable' => 'boolean',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function toApi(): array
    {
        return [
            'stage' => $this->stage,
            'attempt' => $this->attempt,
            'startedAt' => $this->started_at?->toIso8601String(),
            'outcome' => $this->outcome,
            'errorCode' => $this->error_code,
            'error' => $this->error,
            'retryable' => $this->retryable,
            'nextDelayMs' => $this->next_delay_ms,
        ];
    }
}
