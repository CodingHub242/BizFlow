<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engage_whatsapp_sync_chunks', function (Blueprint $table) {
            $table->id();

            $table->foreignId('whatsapp_sync_id')
                ->constrained('engage_whatsapp_syncs')
                ->cascadeOnDelete();

            $table->unsignedInteger('phase');
            $table->unsignedInteger('chunk_order');

            $table->unsignedTinyInteger('progress')->nullable();

            $table->string('status', 20)->default('pending');

            // SHA-256 hash of the incoming chunk payload.
            $table->string('payload_hash', 64);

            $table->unsignedInteger('attempts')->default(0);

            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('processed_at')->nullable();

            $table->text('error_message')->nullable();

            $table->timestamps();

            // Prevent duplicate chunks within a synchronization.
            $table->unique(
                ['whatsapp_sync_id', 'phase', 'chunk_order'],
                'engage_wa_chunks_sync_phase_order_unique'
            );

            $table->index(
                ['status', 'created_at'],
                'engage_wa_chunks_status_created_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engage_whatsapp_sync_chunks');
    }
};
