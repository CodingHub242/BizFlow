<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EngageWhatsAppSyncChunk extends Model
{
    protected $table = 'engage_whatsapp_sync_chunks';

    protected $fillable = [
        'whatsapp_sync_id',
        'phase',
        'chunk_order',
        'progress',
        'status',
        'payload_hash',
        'attempts',
        'processing_started_at',
        'processed_at',
        'error_message',
		'payload',
    ];

    protected function casts(): array
    {
        return [
            'phase' => 'integer',
            'chunk_order' => 'integer',
            'progress' => 'integer',
            'attempts' => 'integer',
            'processing_started_at' => 'datetime',
            'processed_at' => 'datetime',
            'payload' => 'array',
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
