<?php

namespace App\Console\Commands;

use App\Models\EngageWhatsAppSync;
use App\Models\EngageWhatsAppSyncChunk;
use App\Services\Engage\EngageWhatsAppHistoryImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use App\Services\Engage\EngageWhatsAppAppContactSyncService;

class ProcessWhatsAppHistoryChunks extends Command
{
    protected $signature = 'engage:process-whatsapp-history
        {--limit=10 : Maximum chunks to process per execution}
        {--stale-minutes=30 : Minutes before a processing chunk is considered stale}
		{--contact-limit=100 : Maximum contact events to process per execution}
        {--max-attempts=5 : Maximum processing attempts per chunk}';

    protected $description = 'Process pending WhatsApp Coexistence history chunks';

    public function handle(
        EngageWhatsAppHistoryImportService $importService,
		EngageWhatsAppAppContactSyncService $contactSyncService
    ): int {
        $limit = max(1, (int) $this->option('limit'));
        $staleMinutes = max(1, (int) $this->option('stale-minutes'));
        $maxAttempts = max(1, (int) $this->option('max-attempts'));
		$contactLimit = max(1, (int) $this->option('contact-limit'));

        $this->recoverStaleChunks($staleMinutes, $maxAttempts);

		$this->recoverStaleAppContactEvents(
		    $staleMinutes,
		    $maxAttempts
		);

        $processed = 0;
        $failed = 0;

        // Prevent a failed chunk from being retried repeatedly
        // within the same command execution.
        $attemptedIds = [];

        while ($processed + $failed < $limit) {
            $chunk = $this->claimNextChunk(
                $attemptedIds,
                $maxAttempts
            );

            if (!$chunk) {
                break;
            }

            $attemptedIds[] = $chunk->id;

            try {
                $result = $importService->processChunk($chunk);

                $chunk->update([
                    'status' => 'completed',
                    'processed_at' => now(),
                    'processing_started_at' => null,
                    'error_message' => null,
                ]);

                $this->updateSyncProgress($chunk->whatsapp_sync_id);

                $processed++;

                $this->info(sprintf(
                    'Chunk %d completed: %d threads, %d messages, %d skipped.',
                    $chunk->id,
                    $result['threads_processed'] ?? 0,
                    $result['messages_processed'] ?? 0,
                    $result['messages_skipped'] ?? 0
                ));

            } catch (Throwable $exception) {
                $failed++;

                $status = $chunk->attempts >= $maxAttempts
                    ? 'failed'
                    : 'pending';

                $chunk->update([
                    'status' => $status,
                    'processing_started_at' => null,
                    'error_message' => mb_substr(
                        $exception->getMessage(),
                        0,
                        5000
                    ),
                ]);

                $this->updateSyncProgress($chunk->whatsapp_sync_id);

                Log::error(
                    'WhatsApp history chunk processing failed.',
                    [
                        'chunk_id' => $chunk->id,
                        'sync_id' => $chunk->whatsapp_sync_id,
                        'attempts' => $chunk->attempts,
                        'status' => $status,
                        'exception' => $exception->getMessage(),
                    ]
                );

                $this->error(sprintf(
                    'Chunk %d failed (attempt %d/%d).',
                    $chunk->id,
                    $chunk->attempts,
                    $maxAttempts
                ));
            }
        }

        $this->newLine();
		$contactResults = $this->processAppContactEvents(
		    $contactSyncService,
		    $contactLimit,
		    $maxAttempts
		);
		
		$this->newLine();
		
		$this->info(
		    "Contact events completed: {$contactResults['processed']}"
		);
		
		$this->info(
		    "Contact event failures: {$contactResults['failed']}"
		);

        $this->info("Completed chunks: {$processed}");
        $this->info("Failed attempts: {$failed}");

        return (
		    $failed > 0 ||
		    $contactResults['failed'] > 0
		) ? self::FAILURE : self::SUCCESS;
    }

	/**
 * Recover contact events abandoned by interrupted executions.
 */
protected function recoverStaleAppContactEvents(
    int $staleMinutes,
    int $maxAttempts
): void {
    $cutoff = now()->subMinutes($staleMinutes);

    DB::table('engage_whatsapp_app_contact_sync_events')
        ->where('status', 'processing')
        ->where('processing_started_at', '<=', $cutoff)
        ->orderBy('id')
        ->chunkById(100, function ($events) use ($maxAttempts) {
            foreach ($events as $event) {
                DB::transaction(function () use (
                    $event,
                    $maxAttempts
                ) {
                    $locked = DB::table(
                        'engage_whatsapp_app_contact_sync_events'
                    )
                        ->where('id', $event->id)
                        ->lockForUpdate()
                        ->first();

                    if (
                        !$locked ||
                        $locked->status !== 'processing'
                    ) {
                        return;
                    }

                    DB::table(
                        'engage_whatsapp_app_contact_sync_events'
                    )
                        ->where('id', $locked->id)
                        ->update([
                            'status' => $locked->attempts >= $maxAttempts
                                ? 'failed'
                                : 'pending',
                            'processing_started_at' => null,
                            'error_message' =>
                                'Recovered after stale processing timeout.',
                            'updated_at' => now(),
                        ]);
                });
            }
        });
}

	/**
 * Process persisted WhatsApp Business App contact events.
 *
 * Uses the existing event table and contact synchronization service.
 */
protected function processAppContactEvents(
    EngageWhatsAppAppContactSyncService $contactSyncService,
    int $limit,
    int $maxAttempts
): array {
    $processed = 0;
    $failed = 0;
    $attemptedIds = [];

    while ($processed + $failed < $limit) {
        $event = $this->claimNextAppContactEvent(
            $attemptedIds,
            $maxAttempts
        );

        if (!$event) {
            break;
        }

        $attemptedIds[] = $event->id;

        try {
            $sync = EngageWhatsAppSync::query()
                ->findOrFail($event->whatsapp_sync_id);

            $payload = json_decode(
                $event->payload,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($payload)) {
                throw new \UnexpectedValueException(
                    'Invalid WhatsApp App contact event payload.'
                );
            }

            // Each persisted row represents one state_sync event.
            $count = $contactSyncService->processStateSync(
                $sync,
                [$payload]
            );

            DB::table('engage_whatsapp_app_contact_sync_events')
                ->where('id', $event->id)
                ->update([
                    'status' => 'completed',
                    'processed_at' => now(),
                    'processing_started_at' => null,
                    'error_message' => null,
                    'updated_at' => now(),
                ]);

            $processed++;

            $this->line(sprintf(
                'Contact event %d completed: %d contact updates.',
                $event->id,
                $count
            ));

        } catch (Throwable $exception) {
            $failed++;

            $status = $event->attempts >= $maxAttempts
                ? 'failed'
                : 'pending';

            DB::table('engage_whatsapp_app_contact_sync_events')
                ->where('id', $event->id)
                ->update([
                    'status' => $status,
                    'processing_started_at' => null,
                    'error_message' => mb_substr(
                        $exception->getMessage(),
                        0,
                        5000
                    ),
                    'updated_at' => now(),
                ]);

            Log::error(
                'WhatsApp App contact event processing failed.',
                [
                    'event_id' => $event->id,
                    'sync_id' => $event->whatsapp_sync_id,
                    'attempts' => $event->attempts,
                    'status' => $status,
                    'exception' => $exception->getMessage(),
                ]
            );

            $this->error(sprintf(
                'Contact event %d failed (attempt %d/%d).',
                $event->id,
                $event->attempts,
                $maxAttempts
            ));
        }
    }

    return [
        'processed' => $processed,
        'failed' => $failed,
    ];
}

/**
 * Atomically claim one pending contact event.
 */
protected function claimNextAppContactEvent(
    array $excludedIds,
    int $maxAttempts
): ?object {
    return DB::transaction(function () use (
        $excludedIds,
        $maxAttempts
    ) {
        $query = DB::table('engage_whatsapp_app_contact_sync_events')
            ->where('status', 'pending')
            ->where('attempts', '<', $maxAttempts)
            ->whereExists(function ($subquery) {
                $subquery->selectRaw('1')
                    ->from('engage_whatsapp_syncs')
                    ->whereColumn(
                        'engage_whatsapp_syncs.id',
                        'engage_whatsapp_app_contact_sync_events.whatsapp_sync_id'
                    )
                    ->where(
                        'engage_whatsapp_syncs.sync_type',
                        'smb_app_state_sync'
                    );
            })
            ->orderBy('id')
            ->lockForUpdate();

        if (!empty($excludedIds)) {
            $query->whereNotIn('id', $excludedIds);
        }

        $event = $query->first();

        if (!$event) {
            return null;
        }

        DB::table('engage_whatsapp_app_contact_sync_events')
            ->where('id', $event->id)
            ->update([
                'status' => 'processing',
                'attempts' => $event->attempts + 1,
                'processing_started_at' => now(),
                'error_message' => null,
                'updated_at' => now(),
            ]);

        $event->attempts++;

        return $event;
    });
}

    /**
     * Recover chunks abandoned by interrupted command executions.
     */
    protected function recoverStaleChunks(
        int $staleMinutes,
        int $maxAttempts
    ): void {
        $cutoff = now()->subMinutes($staleMinutes);

        EngageWhatsAppSyncChunk::query()
            ->where('status', 'processing')
            ->where('processing_started_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($chunks) use ($maxAttempts) {
                foreach ($chunks as $chunk) {
                    DB::transaction(function () use (
                        $chunk,
                        $maxAttempts
                    ) {
                        $locked = EngageWhatsAppSyncChunk::query()
                            ->whereKey($chunk->id)
                            ->lockForUpdate()
                            ->first();

                        if (
                            !$locked ||
                            $locked->status !== 'processing'
                        ) {
                            return;
                        }

                        $locked->update([
                            'status' => $locked->attempts >= $maxAttempts
                                ? 'failed'
                                : 'pending',
                            'processing_started_at' => null,
                            'error_message' => 'Recovered after stale processing timeout.',
                        ]);
                    });
                }
            });
    }

    /**
     * Atomically claim the next pending chunk.
     */
    protected function claimNextChunk(
        array $excludedIds,
        int $maxAttempts
    ): ?EngageWhatsAppSyncChunk {
        return DB::transaction(function () use (
            $excludedIds,
            $maxAttempts
        ) {
            $query = EngageWhatsAppSyncChunk::query()
                ->where('status', 'pending')
                ->where('attempts', '<', $maxAttempts)
                ->whereHas('sync', function ($syncQuery) {
                    $syncQuery->where('sync_type', 'history');
                })
                ->orderBy('id')
                ->lockForUpdate();

            if (!empty($excludedIds)) {
                $query->whereNotIn('id', $excludedIds);
            }

            $chunk = $query->first();

            if (!$chunk) {
                return null;
            }

            $chunk->update([
                'status' => 'processing',
                'attempts' => $chunk->attempts + 1,
                'processing_started_at' => now(),
                'error_message' => null,
            ]);

            // Return a fresh model after the transaction commits.
            return $chunk->fresh();
        });
    }

    /**
     * Update aggregate processing information for the parent sync.
     */
    protected function updateSyncProgress(int $syncId): void
    {
        $sync = EngageWhatsAppSync::query()->find($syncId);

        if (!$sync) {
            return;
        }

        $total = EngageWhatsAppSyncChunk::query()
            ->where('whatsapp_sync_id', $syncId)
            ->count();

        $completed = EngageWhatsAppSyncChunk::query()
            ->where('whatsapp_sync_id', $syncId)
            ->where('status', 'completed')
            ->count();

        $failed = EngageWhatsAppSyncChunk::query()
            ->where('whatsapp_sync_id', $syncId)
            ->where('status', 'failed')
            ->count();

        $metadata = $sync->metadata ?? [];

        $metadata['history_processing'] = [
            'total_chunks' => $total,
            'completed_chunks' => $completed,
            'failed_chunks' => $failed,
            'updated_at' => now()->toISOString(),
        ];

        $sync->update([
            'status' => 'processing',
            'metadata' => $metadata,
        ]);
    }
}
