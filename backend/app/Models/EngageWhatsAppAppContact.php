<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EngageWhatsAppAppContact extends Model
{
    protected $table = 'engage_whatsapp_app_contacts';

    protected $fillable = [
        'tenant_id',
        'whatsapp_account_id',
        'whatsapp_number_id',
        'phone_number',
        'normalized_phone',
        'full_name',
        'first_name',
        'status',
        'source_updated_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'source_updated_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(
            EngageWhatsAppAccount::class,
            'whatsapp_account_id'
        );
    }

    public function number(): BelongsTo
    {
        return $this->belongsTo(
            EngageWhatsAppNumber::class,
            'whatsapp_number_id'
        );
    }
}
