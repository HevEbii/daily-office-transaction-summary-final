<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One execution of the daily-summary job for a business date. */
class SummaryRun extends Model
{
    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const INTERRUPTED = 'interrupted';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'business_date' => 'date:Y-m-d',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function attempts(): HasMany
    {
        return $this->hasMany(RunAttempt::class)->orderBy('id');
    }

    public function logFields(): array
    {
        return [
            'correlationId' => $this->correlation_id,
            'jobRunId' => $this->id,
            'job' => $this->job,
            'businessDate' => $this->business_date->format('Y-m-d'),
            'trigger' => $this->trigger,
            'stage' => $this->stage,
        ];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'job' => $this->job,
            'businessDate' => $this->business_date->format('Y-m-d'),
            'trigger' => $this->trigger,
            'correlationId' => $this->correlation_id,
            'status' => $this->status,
            'stage' => $this->stage,
            'attempts' => $this->attempts->map->toApi()->values()->all(),
            'startedAt' => $this->started_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'outcome' => $this->outcome,
            'reviewItemId' => $this->review_item_id,
        ];
    }
}
