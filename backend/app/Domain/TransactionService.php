<?php

namespace App\Domain;

use App\Models\AuditLog;
use App\Models\Transaction;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Ids;
use App\Support\StructuredLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Transaction capture: validation, classification, business date, and
 * duplicate prevention by the unique office reference number.
 */
final class TransactionService
{
    /**
     * @return array{0: Transaction, 1: bool} the transaction and whether this was a replay
     */
    public function capture(array $body, Actor $actor): array
    {
        $types = config('dots.transaction_types');
        $monetary = config('dots.monetary_types');

        $validator = Validator::make($body, [
            'reference' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-]{3,31}$/'],
            'type' => ['required', 'string', 'in:'.implode(',', array_keys($types))],
            'status' => ['sometimes', 'string', 'in:'.implode(',', Transaction::STATUSES)],
            'description' => ['nullable', 'string', 'max:200'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:1000000', 'required_if:type,'.implode(',', $monetary)],
            // Week 15 (HL-04): the same rule as both forms, 3 to 120 characters.
            'failureReason' => ['nullable', 'string', 'min:3', 'max:120', 'required_if:status,failed'],
        ], [
            'reference.*' => 'Use 4-32 letters, digits or hyphens (e.g. OR-2026-00123).',
            'type.*' => 'Must be one of: '.implode(', ', array_keys($types)).'.',
            'status.*' => 'Must be one of: '.implode(', ', Transaction::STATUSES).'.',
            'description.*' => 'At most 200 characters.',
            'amount.required_if' => 'Required for '.($body['type'] ?? 'this').' transactions.',
            'amount.*' => 'Must be a number from 0 to 1,000,000.',
            'failureReason.required_if' => 'Required when status is failed.',
            'failureReason.*' => '3 to 120 characters.',
        ]);
        if ($validator->fails()) {
            throw ApiError::validation('Some fields are invalid.', array_map(fn ($m) => $m[0], $validator->errors()->toArray()));
        }

        $reference = strtoupper(trim($body['reference']));
        $type = $body['type'];
        $status = $body['status'] ?? Transaction::PENDING;
        $amount = isset($body['amount']) && $body['amount'] !== '' ? round((float) $body['amount'], 2) : null;

        // Duplicate prevention: same reference + same data is a replay; different data is a conflict.
        if ($existing = Transaction::where('reference', $reference)->first()) {
            return [$this->duplicate($existing, $type, $amount), true];
        }

        $now = now();
        try {
            $txn = DB::transaction(function () use ($reference, $type, $types, $status, $amount, $body, $actor, $now) {
                $txn = Transaction::create([
                    'id' => Ids::new('TXN'),
                    'reference' => $reference,
                    'type' => $type,
                    'category' => $types[$type],
                    'status' => $status,
                    'amount' => $amount,
                    'description' => trim((string) ($body['description'] ?? '')),
                    'business_date' => BusinessCalendar::businessDateFor($now),
                    'captured_by' => $actor->name,
                    'failure_reason' => $status === Transaction::FAILED ? trim((string) $body['failureReason']) : null,
                    'captured_at' => $now,
                ]);
                AuditLog::record($actor, 'transaction.captured', 'transaction', $txn->id, null, $status, StructuredLog::$requestId);

                return $txn;
            });
        } catch (QueryException $e) {
            // Two requests with the same reference at the same moment: the unique index decides.
            if (($e->errorInfo[1] ?? null) === 1062 && ($existing = Transaction::where('reference', $reference)->first())) {
                return [$this->duplicate($existing, $type, $amount), true];
            }
            throw $e;
        }

        StructuredLog::info('transaction.captured', 'Transaction captured and classified', [
            'transactionId' => $txn->id,
            'category' => $txn->category,
            'status' => $txn->status,
            'businessDate' => $txn->business_date->format('Y-m-d'),
        ]);

        return [$txn, false];
    }

    private function duplicate(Transaction $existing, string $type, ?float $amount): Transaction
    {
        $same = $existing->type === $type && $existing->amount === $amount;
        StructuredLog::warn('transaction.duplicate_rejected', 'Reference already captured', [
            'reference' => $existing->reference,
            'existingId' => $existing->id,
            'identicalPayload' => $same,
        ]);
        if (! $same) {
            throw new ApiError(409, 'DUPLICATE_REFERENCE',
                "Reference {$existing->reference} was already captured with different details.",
                ['existingId' => $existing->id]);
        }

        return $existing;
    }

    /** Allowed transitions: pending -> completed | failed. Final states are final. */
    public function updateStatus(string $id, array $body, Actor $actor): Transaction
    {
        $to = (string) ($body['status'] ?? '');
        $reason = trim((string) ($body['failureReason'] ?? ''));
        if (! in_array($to, [Transaction::COMPLETED, Transaction::FAILED], true)) {
            throw ApiError::validation('Status must be completed or failed.', ['status' => 'Must be completed or failed.']);
        }
        if ($to === Transaction::FAILED && $reason === '') {
            throw ApiError::validation('A failure reason is required.', ['failureReason' => 'Required when status is failed.']);
        }
        if ($to === Transaction::FAILED && (mb_strlen($reason) < 3 || mb_strlen($reason) > 120)) {
            throw ApiError::validation('Some fields are invalid.', ['failureReason' => '3 to 120 characters.']);
        }

        return DB::transaction(function () use ($id, $to, $reason, $actor) {
            $txn = Transaction::whereKey($id)->lockForUpdate()->first();
            if (! $txn) {
                throw new ApiError(404, 'NOT_FOUND', "Transaction {$id} not found.");
            }
            if ($txn->status !== Transaction::PENDING) {
                throw new ApiError(409, 'INVALID_TRANSITION',
                    "Only pending transactions can change status (current: {$txn->status}).");
            }
            $from = $txn->status;
            $txn->update(['status' => $to, 'failure_reason' => $to === Transaction::FAILED ? $reason : null]);
            AuditLog::record($actor, 'transaction.status_changed', 'transaction', $id, $from, $to, StructuredLog::$requestId);
            StructuredLog::info('transaction.status_changed', 'Transaction status changed', [
                'transactionId' => $id, 'from' => $from, 'to' => $to,
            ]);

            return $txn;
        });
    }
}
