<?php

namespace App\Security;

use App\Support\ApiError;
use App\Support\StructuredLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The summary receiver (DR-11, DR-13). Runs in its own process with its own
 * database. Order of checks: authenticity, then expiry, then replay.
 */
final class Receiver
{
    /** @return array{status: int, body: array<string, mixed>} */
    public function accept(array $envelope): array
    {
        $keys = KeyRing::parse(config('dots.receiver_keys'));
        $now = now()->toImmutable();
        try {
            $opened = Envelope::open($envelope, $keys, $now);
        } catch (EnvelopeExpired) {
            $this->refuse(400, 'EXPIRED', 'The message has expired.');
        } catch (EnvelopeInvalid) {
            $this->refuse(400, 'INVALID_ENVELOPE', 'The message could not be authenticated.');
        }

        $key = $opened->payload['idempotencyKey'] ?? null;
        if (! is_string($key) || $key === '' || strlen($key) > 80) {
            $this->refuse(400, 'INVALID_ENVELOPE', 'The message could not be authenticated.');
        }

        return DB::transaction(function () use ($opened, $key, $now) {
            DB::table('receiver_seen_messages')->where('expires_at', '<=', $now)->delete();
            try {
                DB::table('receiver_seen_messages')->insert([
                    'message_id' => $opened->messageId,
                    'expires_at' => $opened->expiresAt->setTimezone($now->getTimezone()),
                ]);
            } catch (QueryException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                $this->refuse(409, 'REPLAYED', 'This message was already received.', $opened->messageId);
            }

            $duplicate = DB::table('receiver_inbox')->where('idempotency_key', $key)->exists();
            if (! $duplicate) {
                DB::table('receiver_inbox')->insert([
                    'idempotency_key' => $key,
                    'message_id' => $opened->messageId,
                    'key_id' => $opened->keyId,
                    'payload' => json_encode($opened->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'received_at' => $now,
                ]);
            }
            // Logs hold identifiers only, never the summary content.
            StructuredLog::info($duplicate ? 'receiver.duplicate' : 'receiver.accepted', 'Envelope accepted',
                ['messageId' => $opened->messageId, 'keyId' => $opened->keyId]);

            return ['status' => $duplicate ? 200 : 201, 'body' => ['status' => $duplicate ? 'duplicate' : 'accepted',
                'receiptId' => StructuredLog::$requestId]];
        });
    }

    private function refuse(int $status, string $code, string $message, ?string $messageId = null): never
    {
        StructuredLog::warn('receiver.refused', 'Envelope refused', array_filter(['code' => $code, 'messageId' => $messageId]));

        throw new ApiError($status, $code, $message);
    }
}
