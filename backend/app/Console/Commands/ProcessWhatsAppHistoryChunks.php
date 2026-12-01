<?php

namespace App\Console\Commands;

use App\Models\EngageWhatsAppSync;
use App\Models\EngageWhatsAppSyncChunk;
use App\Services\Engage\EngageWhatsAppHistoryImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWhatsAppHistoryChunks extends Command
{
    protected $signature = 'engage:process-whatsapp-history
        {--limit=10 : Maximum chunks to process per execution}
        {--stale-minutes=30 : Minutes before a processing chunk is considered stale}
        {--max-attempts=5 : Maximum processing attempts per chunk}';

    protected $description = 'Process pending WhatsApp Coexistence history chunks';

    public function handle(
        EngageWhatsAppHistoryImportService $importService
    ): int {
        $limit = max(1, (int) $this->option('limit'));
        $staleMinutes = max(1, (int) $this->option('stale-minutes'));
        $maxAttempts = max(1, (int) $this->option('max-attempts'));

        $this->recoverStaleChunks($staleMinutes, $maxAttempts);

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

        $this->info("Completed chunks: {$processed}");
        $this->info("Failed attempts: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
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
