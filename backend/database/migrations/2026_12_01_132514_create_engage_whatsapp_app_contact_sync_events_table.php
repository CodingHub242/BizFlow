<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engage_whatsapp_app_contact_sync_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('whatsapp_sync_id')
                ->constrained('engage_whatsapp_syncs')
                ->cascadeOnDelete();

            $table->string('payload_hash', 64);
            $table->json('payload');

            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);

            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->unique(
                ['whatsapp_sync_id', 'payload_hash'],
                'engage_wa_app_events_sync_hash_unique'
            );

            $table->index(
                ['status', 'created_at'],
                'engage_wa_app_events_status_created_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engage_whatsapp_app_contact_sync_events');
    }
};
