<?php

namespace App\Support;

/**
 * Short, sortable, collision-resistant identifiers, e.g. TXN-mw2y2nj1-655c.
 */
final class Ids
{
    public static function new(string $prefix): string
    {
        $time = base_convert((string) (int) floor(microtime(true) * 1000), 10, 36);
        $rand = str_pad(dechex(random_int(0, 0xFFFF)), 4, '0', STR_PAD_LEFT);

        return "{$prefix}-{$time}-{$rand}";
    }
}
