<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;

final class AuditLogger
{
    /** @param array<int, array{actor_id: ?int, action: string, subject_type: string, subject_id: string, after: array, reason: string}> $entries */
    public function recordBatch(array $entries): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit records must share the transaction of the state change.');
        }
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = [
                'actor_id' => $entry['actor_id'], 'action' => $entry['action'],
                'subject_type' => $entry['subject_type'], 'subject_id' => $entry['subject_id'],
                'before' => null, 'after' => Crypt::encryptString(json_encode($entry['after'], JSON_THROW_ON_ERROR)),
                'reason' => Crypt::encryptString($entry['reason']), 'occurred_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('audit_logs')->insert($chunk);
        }
    }

    /** Caller supplies allowlisted domain fields, never credentials or raw request bodies. */
    public function record(?int $actorId, string $action, string $subjectType, ?string $subjectId = null, ?array $before = null, ?array $after = null, ?string $reason = null): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit records must share the transaction of the state change.');
        }

        DB::table('audit_logs')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'before' => $before === null ? null : Crypt::encryptString(json_encode($before, JSON_THROW_ON_ERROR)),
            'after' => $after === null ? null : Crypt::encryptString(json_encode($after, JSON_THROW_ON_ERROR)),
            'reason' => $reason === null ? null : Crypt::encryptString($reason),
            'occurred_at' => now(),
        ]);
    }
}
