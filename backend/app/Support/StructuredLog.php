<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Structured JSON-lines logger. Every entry has ts, level, event and msg plus
 * event-specific fields (correlationId, jobRunId, businessDate, stage, ...).
 * Written to storage/logs/structured.log and read back by GET /api/logs.
 * Never pass passwords, tokens or free-text personal data in $fields.
 */
final class StructuredLog
{
    /** Correlation ID of the current HTTP request, added to every entry. */
    public static ?string $requestId = null;

    public static function path(): string
    {
        return config('dots.log_path') ?: storage_path('logs/structured.log');
    }

    public static function info(string $event, string $msg, array $fields = []): void
    {
        self::write('INFO', $event, $msg, $fields);
    }

    public static function warn(string $event, string $msg, array $fields = []): void
    {
        self::write('WARN', $event, $msg, $fields);
    }

    public static function error(string $event, string $msg, array $fields = []): void
    {
        self::write('ERROR', $event, $msg, $fields);
    }

    private static function write(string $level, string $event, string $msg, array $fields): void
    {
        $entry = [
            'ts' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'level' => $level,
            'event' => $event,
            'msg' => $msg,
        ];
        if (self::$requestId !== null && ! array_key_exists('correlationId', $fields)) {
            $entry['correlationId'] = self::$requestId;
        }
        $entry += $fields;

        File::ensureDirectoryExists(dirname(self::path()));
        file_put_contents(
            self::path(),
            json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL,
            FILE_APPEND | LOCK_EX,
        );
    }

    /**
     * Latest entries first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function recent(int $limit = 200, ?string $level = null, ?string $correlationId = null): array
    {
        $path = self::path();
        if (! is_file($path)) {
            return [];
        }

        // Read only the tail of the file (at most 2 MB).
        $size = filesize($path);
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, $size - 2 * 1024 * 1024));
        $lines = explode("\n", trim(stream_get_contents($handle)));
        fclose($handle);

        $out = [];
        foreach (array_reverse($lines) as $line) {
            $entry = json_decode($line, true);
            if (! is_array($entry)) {
                continue;
            }
            if ($level !== null && ($entry['level'] ?? null) !== $level) {
                continue;
            }
            if ($correlationId !== null && ($entry['correlationId'] ?? null) !== $correlationId) {
                continue;
            }
            $out[] = $entry;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
