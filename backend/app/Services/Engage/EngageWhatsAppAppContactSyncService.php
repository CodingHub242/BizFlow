<?php

namespace App\Services\Engage;

use App\Models\EngageWhatsAppAppContact;
use App\Models\EngageWhatsAppSync;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class EngageWhatsAppAppContactSyncService
{
    public function __construct(
        protected EngageContactService $contactService
    ) {}

    /**
     * Process contact updates received through smb_app_state_sync.
     *
     * This only updates the WhatsApp Business App address book.
     * It does not create or modify Engage CRM contacts.
     */
    public function processStateSync(
        EngageWhatsAppSync $sync,
        array $stateSync
    ): int {
        if ($sync->sync_type !== 'smb_app_state_sync') {
            throw new InvalidArgumentException(
                'The supplied sync is not an smb_app_state_sync record.'
            );
        }

        $sync->loadMissing(['number', 'account']);

        $number = $sync->number;
        $account = $sync->account;

        if (
            !$number ||
            !$account ||
            (int) $number->tenant_id !== (int) $sync->tenant_id ||
            (int) $account->tenant_id !== (int) $sync->tenant_id ||
            (int) $number->whatsapp_account_id !== (int) $account->id
        ) {
            throw new InvalidArgumentException(
                'WhatsApp sync tenant or account relationship is invalid.'
            );
        }

        $processed = 0;

        foreach ($stateSync as $item) {
            if (!is_array($item) || ($item['type'] ?? null) !== 'contact') {
                continue;
            }

            try {
                if ($this->processContactUpdate($sync, $item)) {
                    $processed++;
                }
            } catch (\Throwable $e) {
                Log::warning('WhatsApp App contact update could not be processed.', [
                    'sync_id' => $sync->id,
                    'whatsapp_number_id' => $number->id,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        return $processed;
    }

    private function processContactUpdate(
        EngageWhatsAppSync $sync,
        array $item
    ): bool {
        $contact = $item['contact'] ?? [];

        $phone = $contact['phone_number'] ?? null;
        $action = strtolower(trim($item['action'] ?? ''));

        if (!is_string($phone) || !in_array($action, ['add', 'remove'], true)) {
            return false;
        }

        $normalizedPhone = $this->contactService
            ->normalizePhoneNumber($phone);

        if (!$normalizedPhone) {
            Log::warning('Invalid phone number in WhatsApp App contact sync.', [
                'sync_id' => $sync->id,
                'phone_number' => $phone,
            ]);

            return false;
        }

        $sourceTimestamp = $item['metadata']['timestamp'] ?? null;

        if (!is_numeric($sourceTimestamp)) {
            Log::warning('Missing or invalid timestamp in WhatsApp App contact sync.', [
                'sync_id' => $sync->id,
                'phone_number' => $phone,
            ]);

            return false;
        }

        $updatedAt = Carbon::createFromTimestampUTC(
            (int) $sourceTimestamp
        );

        $name = $contact['full_name'] ?? null;
        $firstName = $contact['first_name'] ?? null;

        return DB::transaction(function () use (
            $sync,
            $phone,
            $normalizedPhone,
            $action,
            $updatedAt,
            $name,
            $firstName,
            $item
        ) {
            $attributes = [
                'tenant_id' => $sync->tenant_id,
                'whatsapp_account_id' => $sync->whatsapp_account_id,
                'whatsapp_number_id' => $sync->whatsapp_number_id,
                'phone_number' => $phone,
                'normalized_phone' => $normalizedPhone,
                'full_name' => $name,
                'first_name' => $firstName,
                'status' => $action === 'add' ? 'active' : 'removed',
                'source_updated_at' => $updatedAt,
                'metadata' => $item,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            // Insert if new. If it already exists, we lock and compare
            // the source timestamp before applying the update.
            $inserted = DB::table('engage_whatsapp_app_contacts')
			    ->insertOrIgnore($attributes);
			
			// A newly inserted contact already contains this event's data.
			if ($inserted > 0) {
			    return true;
			}


            $appContact = EngageWhatsAppAppContact::query()
			    ->where('whatsapp_number_id', $sync->whatsapp_number_id)
			    ->where('normalized_phone', $normalizedPhone)
			    ->lockForUpdate()
			    ->first();
			
			if (!$appContact) {
			    throw new \RuntimeException(
			        'WhatsApp App contact could not be persisted.'
			    );
			}

            // Ignore duplicate or out-of-order updates.
			if ($updatedAt->lte($appContact->source_updated_at)) {
				return false;
			}

            $appContact->phone_number = $phone;
            $appContact->status = $action === 'add'
                ? 'active'
                : 'removed';

            if ($name !== null && $name !== '') {
                $appContact->full_name = $name;
            }

            if ($firstName !== null && $firstName !== '') {
                $appContact->first_name = $firstName;
            }

            $appContact->source_updated_at = $updatedAt;
            $appContact->metadata = $item;
            $appContact->save();

            return true;
        });
    }
}