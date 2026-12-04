<?php

namespace App\Models;

use App\Support\Actor;
use Illuminate\Database\Eloquent\Model;

/** Who changed what, from which state to which. */
class AuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['at' => 'datetime'];

    public static function record(Actor $actor, string $action, string $entity, string $entityId,
        ?string $from = null, ?string $to = null, ?string $correlationId = null): void
    {
        self::create([
            'actor' => $actor->name,
            'role' => $actor->role,
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'from_state' => $from,
            'to_state' => $to,
            'correlation_id' => $correlationId,
            'at' => now(),
        ]);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'at' => $this->at?->toIso8601String(),
            'actor' => $this->actor,
            'role' => $this->role,
            'action' => $this->action,
            'entity' => $this->entity,
            'entityId' => $this->entity_id,
            'from' => $this->from_state,
            'to' => $this->to_state,
            'correlationId' => $this->correlation_id,
        ];
    }
}
