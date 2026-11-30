<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engage_whatsapp_syncs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->cascadeOnDelete();

            $table->foreignId('whatsapp_account_id')
                ->constrained('engage_whatsapp_accounts')
                ->cascadeOnDelete();

            $table->foreignId('whatsapp_number_id')
                ->constrained('engage_whatsapp_numbers')
                ->cascadeOnDelete();

            $table->string('sync_type', 40);

            $table->string('status', 20)->default('pending');

            $table->string('request_id')->nullable();

            $table->timestamp('requested_at')->nullable();

            $table->timestamp('completed_at')->nullable();

            $table->string('error_code')->nullable();

            $table->text('error_message')->nullable();

            $table->json('metadata')->nullable();

            $table->timestamps();

            // One synchronization request per number and sync type.
            $table->unique(
                ['whatsapp_number_id', 'sync_type'],
                'engage_wa_sync_number_type_unique'
            );

            $table->index(
                ['tenant_id', 'status'],
                'engage_wa_sync_tenant_status_idx'
            );

            $table->index('request_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engage_whatsapp_syncs');
    }
};
