<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engage_whatsapp_numbers', function (Blueprint $table) {
            $table->string('onboarding_mode', 20)
                ->nullable()
                ->after('messaging_limit_tier');

            $table->string('signup_event', 100)
                ->nullable()
                ->after('onboarding_mode');

            $table->boolean('is_on_biz_app')
                ->nullable()
                ->after('signup_event');

            $table->string('platform_type', 50)
                ->nullable()
                ->after('is_on_biz_app');

            $table->index(
                ['onboarding_mode', 'is_on_biz_app'],
                'engage_wa_numbers_coexistence_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('engage_whatsapp_numbers', function (Blueprint $table) {
            $table->dropIndex('engage_wa_numbers_coexistence_idx');

            $table->dropColumn([
                'onboarding_mode',
                'signup_event',
                'is_on_biz_app',
                'platform_type',
            ]);
        });
    }
};
