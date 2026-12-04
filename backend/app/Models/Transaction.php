<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const STATUSES = [self::PENDING, self::COMPLETED, self::FAILED];

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'business_date' => 'date:Y-m-d',
        'captured_at' => 'datetime',
        'amount' => 'float',
    ];

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'type' => $this->type,
            'category' => $this->category,
            'status' => $this->status,
            'amount' => $this->amount,
            'description' => $this->description,
            'capturedAt' => $this->captured_at?->toIso8601String(),
            'businessDate' => $this->business_date->format('Y-m-d'),
            'capturedBy' => $this->captured_by,
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'failureReason' => $this->failure_reason,
        ];
    }
}
