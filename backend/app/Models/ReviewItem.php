<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A permanent failure waiting for a human decision. */
class ReviewItem extends Model
{
    public const OPEN = 'open';

    public const RETRIED = 'retried';

    public const DISMISSED = 'dismissed';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'business_date' => 'date:Y-m-d',
        'resolved_at' => 'datetime',
    ];

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'jobRunId' => $this->summary_run_id,
            'businessDate' => $this->business_date->format('Y-m-d'),
            'stage' => $this->stage,
            'errorCode' => $this->error_code,
            'message' => $this->message,
            'attempts' => $this->attempts,
            'createdAt' => $this->created_at?->toIso8601String(),
            'status' => $this->status,
            'resolvedBy' => $this->resolved_by,
            'resolvedAt' => $this->resolved_at?->toIso8601String(),
            'note' => $this->note,
        ];
    }
}
