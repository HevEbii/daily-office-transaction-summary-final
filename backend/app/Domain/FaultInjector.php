<?php

namespace App\Domain;

use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Demo-only fault injection for the two automation stages. Stored in MySQL so
 * the web server, the queue worker and the scheduler all see the same switch.
 * Disabled with DOTS_DEV_TOOLS=false.
 */
final class FaultInjector
{
    public const NONE = 'none';

    public const TRANSIENT_ONCE = 'transient_once';

    public const TRANSIENT_ALWAYS = 'transient_always';

    public const PERMANENT = 'permanent';

    public const MODES = [self::NONE, self::TRANSIENT_ONCE, self::TRANSIENT_ALWAYS, self::PERMANENT];

    public const STAGES = ['aggregation', 'delivery'];

    /** @return array<string,string> */
    public static function modes(): array
    {
        $stored = DB::table('demo_faults')->pluck('mode', 'stage')->all();
        $out = [];
        foreach (self::STAGES as $stage) {
            $out[$stage] = $stored[$stage] ?? self::NONE;
        }

        return $out;
    }

    public static function set(string $stage, string $mode): void
    {
        self::setAll([$stage => $mode]);
    }

    /**
     * Week 15 (HL-03): validates every stage and mode first and changes nothing if
     * any is invalid; answers 422 like the rest of the API.
     *
     * @param  array<array-key, mixed>  $changes
     */
    public static function setAll(array $changes): void
    {
        $fields = [];
        foreach ($changes as $stage => $mode) {
            if (! in_array($stage, self::STAGES, true)) {
                $fields[(string) $stage] = 'Unknown stage.';
            } elseif (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
                $fields[(string) $stage] = 'Must be one of: '.implode(', ', self::MODES).'.';
            }
        }
        if ($fields !== []) {
            throw ApiError::validation('Check the fault settings.', $fields);
        }
        DB::transaction(function () use ($changes) {
            foreach ($changes as $stage => $mode) {
                DB::table('demo_faults')->updateOrInsert(['stage' => $stage], ['mode' => $mode, 'updated_at' => now(), 'created_at' => now()]);
            }
        });
    }

    /** Called at the start of each attempt of a stage. */
    public static function check(string $stage): void
    {
        $mode = DB::transaction(function () use ($stage) {
            $row = DB::table('demo_faults')->where('stage', $stage)->lockForUpdate()->first();
            $mode = $row->mode ?? self::NONE;
            if ($mode === self::TRANSIENT_ONCE) {
                // Fails this attempt only, then clears itself.
                DB::table('demo_faults')->where('stage', $stage)->update(['mode' => self::NONE, 'updated_at' => now()]);
            }

            return $mode;
        });

        $delivery = $stage === 'delivery';
        match ($mode) {
            self::TRANSIENT_ONCE, self::TRANSIENT_ALWAYS => throw new TransientFailure(
                $delivery ? 'MAIL_GATEWAY_UNAVAILABLE' : 'DATA_SOURCE_TIMEOUT',
                $delivery ? 'Simulated mail gateway returned 503 Service Unavailable.'
                    : 'Simulated transaction store read timed out after 5s.',
            ),
            self::PERMANENT => throw new PermanentFailure(
                $delivery ? 'RECIPIENT_REJECTED' : 'INCONSISTENT_SOURCE_DATA',
                $delivery ? 'Simulated mail gateway rejected the recipient address (550 mailbox unavailable).'
                    : 'Simulated integrity check failed: totals do not match the transaction count.',
            ),
            default => null,
        };
    }
}
