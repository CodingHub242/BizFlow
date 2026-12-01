<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engage_whatsapp_app_contacts', function (Blueprint $table) {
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

            $table->string('phone_number', 30);
            $table->string('normalized_phone', 30);

            $table->string('full_name')->nullable();
            $table->string('first_name')->nullable();

            // active or removed
            $table->string('status', 20)->default('active');

            // Timestamp supplied by Meta, not our receipt time.
            $table->timestamp('source_updated_at');

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->unique(
                ['whatsapp_number_id', 'normalized_phone'],
                'engage_wa_app_contacts_number_phone_unique'
            );

            $table->index(
                ['tenant_id', 'status'],
                'engage_wa_app_contacts_tenant_status_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engage_whatsapp_app_contacts');
    }
};
