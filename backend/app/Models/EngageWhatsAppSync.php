<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EngageWhatsAppSync extends Model
{
    protected $table = 'engage_whatsapp_syncs';

    protected $fillable = [
        'tenant_id',
        'whatsapp_account_id',
        'whatsapp_number_id',
        'sync_type',
        'status',
        'request_id',
        'requested_at',
        'completed_at',
        'error_code',
        'error_message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'completed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(EngageWhatsAppAccount::class, 'whatsapp_account_id');
    }

    public function number(): BelongsTo
    {
        return $this->belongsTo(EngageWhatsAppNumber::class, 'whatsapp_number_id');
    }

	public function chunks(): HasMany
	{
	    return $this->hasMany(
	        EngageWhatsAppSyncChunk::class,
	        'whatsapp_sync_id'
	    );
	}

    public function appContactEvents(): HasMany
	{
	    return $this->hasMany(
	        EngageWhatsAppAppContactSyncEvent::class,
	        'whatsapp_sync_id'
	    );
	}
}
