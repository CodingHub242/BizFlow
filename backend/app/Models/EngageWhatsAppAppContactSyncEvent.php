<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EngageWhatsAppAppContactSyncEvent extends Model
{
    protected $table = 'engage_whatsapp_app_contact_sync_events';

    protected $fillable = [
        'whatsapp_sync_id',
        'payload_hash',
        'payload',
        'status',
        'attempts',
        'processing_started_at',
        'processed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'processing_started_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function sync(): BelongsTo
    {
        return $this->belongsTo(
            EngageWhatsAppSync::class,
            'whatsapp_sync_id'
        );
    }
}
