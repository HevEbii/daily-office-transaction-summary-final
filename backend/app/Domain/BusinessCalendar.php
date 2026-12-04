<?php

namespace App\Domain;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Daily cutoff rules. Times are in the application timezone (APP_TIMEZONE).
 */
final class BusinessCalendar
{
    public static function cutoffLabel(): string
    {
        [$h, $m] = self::cutoffParts();

        return sprintf('%02d:%02d', $h, $m);
    }

    /** Business date a moment belongs to: at or after the cutoff it rolls to the next day. */
    public static function businessDateFor(CarbonInterface $t): string
    {
        $t = CarbonImmutable::instance($t)->setTimezone(config('app.timezone'));
        [$h, $m] = self::cutoffParts();
        $cutoff = $t->setTime($h, $m);

        return ($t->lt($cutoff) ? $t : $t->addDay())->format('Y-m-d');
    }

    /** The instant a business date closes. */
    public static function cutoffOf(string $businessDate): CarbonImmutable
    {
        [$h, $m] = self::cutoffParts();

        return CarbonImmutable::parse($businessDate, config('app.timezone'))->setTime($h, $m);
    }

    public static function isClosed(string $businessDate): bool
    {
        return ! now()->lt(self::cutoffOf($businessDate));
    }

    public static function isValidDate(string $value): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y);
    }

    /** @return array{0:int,1:int} */
    private static function cutoffParts(): array
    {
        $parts = explode(':', (string) config('dots.cutoff', '17:00'));

        return [(int) ($parts[0] ?? 17), (int) ($parts[1] ?? 0)];
    }
}
