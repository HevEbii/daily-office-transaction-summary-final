<?php

namespace App\Security;

use App\Domain\PermanentFailure;
use App\Domain\TransientFailure;
use App\Models\DailySummary;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Sender side of the sealed delivery (DR-11, DR-12): seals the minimized
 * summary and posts it over HTTPS, trusting only the configured CA. Each
 * failure is classified for the Week 13 retry policy.
 */
final class SealedDelivery
{
    /** cURL errors that mean the receiver's certificate or TLS handshake could not be trusted. */
    private const CERT_ERRORS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    public static function enabled(): bool
    {
        return (string) config('dots.receiver_url') !== '';
    }

    /**
     * The minimized record: only what the recipient needs. No names, notes,
     * failure reasons or transaction IDs (SECURE_DESIGN.md §3).
     */
    public static function minimized(DailySummary $s, string $idempotencyKey): array
    {
        return [
            // The summary's own ID makes the key unique to this summary, so a
            // different summary with the same date and version (e.g. after the
            // sender's database was reset) is never mistaken for a duplicate
            // (ISSUE-W14L-003). Retries of the same summary keep the same key.
            'idempotencyKey' => $idempotencyKey.'#'.$s->id,
            'businessDate' => $s->business_date->format('Y-m-d'),
            'version' => $s->version,
            'totals' => $s->totals,
            'byCategory' => $s->by_category,
            'amountCompleted' => (float) $s->amount_completed,
            'exceptions' => array_map(fn ($e) => [
                'kind' => $e['kind'] ?? null,
                'reference' => $e['reference'] ?? null,
                'category' => $e['category'] ?? null,
            ], $s->exceptions ?? []),
        ];
    }

    /**
     * @return array{channel: string, messageId: string, keyId: string}
     *
     * @throws TransientFailure|PermanentFailure
     */
    public function send(DailySummary $summary, string $idempotencyKey): array
    {
        $keyId = (string) config('dots.delivery_key_id');
        $key = KeyRing::decodeKey($keyId, config('dots.delivery_key'));
        // Every attempt is a new envelope, so a re-send is never mistaken for a
        // replay. The idempotency key inside lets the receiver record it once.
        $envelope = Envelope::seal(self::minimized($summary, $idempotencyKey), $keyId, $key, now(),
            (int) config('dots.envelope_ttl_seconds'));

        try {
            $response = Http::withOptions(['verify' => (string) config('dots.tls_ca')])
                ->acceptJson()->connectTimeout(5)->timeout(10)
                ->post(rtrim((string) config('dots.receiver_url'), '/').'/receiver/inbox', $envelope);
        } catch (ConnectionException $e) {
            if (in_array(self::curlError($e), self::CERT_ERRORS, true)) {
                throw new PermanentFailure('DELIVERY_CERT_INVALID', "The receiver's certificate could not be verified. Nothing was sent.");
            }
            throw new TransientFailure('RECEIVER_UNAVAILABLE', 'The receiver could not be reached.');
        }

        $status = $response->status();
        if ($status === 200 || $status === 201) {
            return ['channel' => 'sealed-https', 'messageId' => $envelope['mid'], 'keyId' => $keyId];
        }
        if ($status >= 500) {
            throw new TransientFailure('RECEIVER_UNAVAILABLE', "The receiver returned {$status}.");
        }
        $code = $response->json('error.code');

        throw new PermanentFailure('DELIVERY_REJECTED', 'The receiver refused the message: '.(is_string($code) ? $code : 'unknown reason').'.');
    }

    private static function curlError(ConnectionException $e): ?int
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if (method_exists($x, 'getHandlerContext') && isset($x->getHandlerContext()['errno'])) {
                return (int) $x->getHandlerContext()['errno'];
            }
            if (preg_match('/cURL error (\d+)/', $x->getMessage(), $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }
}
