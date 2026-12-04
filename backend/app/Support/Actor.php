<?php

namespace App\Support;

/**
 * The person (or the scheduler) acting on a request. Since Week 14 it is built
 * from the signed-in account (users table), never from client headers.
 */
final class Actor
{
    public const ROLES = ['staff', 'supervisor', 'admin'];

    public function __construct(
        public readonly string $name,
        public readonly string $role,
    ) {}

    public static function scheduler(): self
    {
        return new self('scheduler', 'system');
    }
}
