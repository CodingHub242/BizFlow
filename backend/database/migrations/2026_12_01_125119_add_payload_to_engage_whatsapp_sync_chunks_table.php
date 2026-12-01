<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engage_whatsapp_sync_chunks', function (Blueprint $table) {
            $table->json('payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('engage_whatsapp_sync_chunks', function (Blueprint $table) {
            $table->dropColumn('payload');
        });
    }
};