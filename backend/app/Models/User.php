<?php

namespace App\Models;

use App\Support\Actor;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A sign-in account (Week 14). The role comes from this row on every request,
 * never from the client.
 */
class User extends Authenticatable
{
    use HasApiTokens;

    public const ROLES = Actor::ROLES;

    protected $fillable = ['username', 'display_name', 'role', 'password', 'disabled_at'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'disabled_at' => 'datetime',
        ];
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function actor(): Actor
    {
        return new Actor($this->display_name, $this->role);
    }

    public function toApi(): array
    {
        return ['username' => $this->username, 'name' => $this->display_name, 'role' => $this->role];
    }
}
