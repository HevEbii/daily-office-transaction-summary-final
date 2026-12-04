<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Simulated delivery outbox: what was "sent" to the supervisor. */
class Delivery extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];
}
