<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailySummary extends Model
{
    public const GENERATED = 'generated';

    public const DELIVERED = 'delivered';

    public const DELIVERY_FAILED = 'delivery_failed';

    public const ACKNOWLEDGED = 'acknowledged';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'business_date' => 'date:Y-m-d',
        'totals' => 'array',
        'by_category' => 'array',
        'exceptions' => 'array',
        'amount_completed' => 'float',
        'generated_at' => 'datetime',
        'delivered_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'businessDate' => $this->business_date->format('Y-m-d'),
            'version' => $this->version,
            'status' => $this->status,
            'totals' => $this->totals,
            'byCategory' => (object) $this->by_category,
            'amountCompleted' => $this->amount_completed,
            'exceptions' => $this->exceptions,
            'generatedAt' => $this->generated_at?->toIso8601String(),
            'generatedBy' => $this->generated_by,
            'deliveredAt' => $this->delivered_at?->toIso8601String(),
            'deliveryId' => $this->delivery_id,
            'acknowledgedBy' => $this->acknowledged_by,
            'acknowledgedAt' => $this->acknowledged_at?->toIso8601String(),
            'acknowledgementNote' => $this->acknowledgement_note,
        ];
    }
}
