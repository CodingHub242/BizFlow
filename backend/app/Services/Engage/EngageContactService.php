<?php

namespace App\Services\Engage;

use App\Models\Customer;
use App\Models\EngageContact;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Carbon\Carbon;

class EngageContactService
{
    /**
     * Resolve or create an Engage contact from an incoming
     * WhatsApp message.
     *
     * This method never creates a Core customer.
     */
    public function resolveInboundContact(
        int $tenantId,
        string $phone,
        ?string $name = null
    ): EngageContact {
        $normalizedPhone = $this->normalizePhoneNumber($phone);

        if (!$normalizedPhone) {
            throw new InvalidArgumentException(
               'A valid international phone number is required.'
            );
        }

        return DB::transaction(function () use (
            $tenantId,
            $phone,
            $normalizedPhone,
            $name
        ) {
            $now = now();

            // Find an existing Engage contact, including soft-deleted ones.
            $contact = EngageContact::withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('normalized_phone', $normalizedPhone)
                ->lockForUpdate()
                ->first();

            // Find a matching Core customer within this tenant.
            $customer = $this->findCoreCustomer(
                $tenantId,
                $normalizedPhone
            );

            if ($contact) {
                if ($contact->trashed()) {
                    $contact->restore();
                }

                $contact->phone = $phone;

                if ($name && !$contact->name) {
                    $contact->name = $name;
                }

                if (!$contact->customer_id && $customer) {
                    $contact->customer_id = $customer->id;
                    $contact->lifecycle_status = 'customer';
                }

                $contact->last_contacted_at = $now;

                if (!$contact->first_contacted_at) {
                    $contact->first_contacted_at = $now;
                }

                $contact->save();

                return $contact->fresh();
            }

            return EngageContact::create([
                'tenant_id' => $tenantId,
                'customer_id' => $customer?->id,
                'name' => $name,
                'phone' => $phone,
                'normalized_phone' => $normalizedPhone,
                'source' => 'whatsapp',
                'lifecycle_status' => $customer
                    ? 'customer'
                    : 'prospect',
                'status' => 'active',
                'first_contacted_at' => $now,
                'last_contacted_at' => $now,
            ]);
        });
    }

	
/**
 * Normalize WhatsApp phone numbers to international E.164-style format.
 *
 * Supports:
 * - +233241234567
 * - 233241234567
 * - 00233241234567
 * - 0241234567 (Ghana local format)
 *
 * Other national-format numbers require a country code because their
 * country cannot safely be inferred from the number alone.
 */
public function normalizePhoneNumber(string $phone): ?string
{
    $phone = trim($phone);

    if ($phone === '') {
        return null;
    }

    // Remove common formatting characters but preserve a leading plus.
    $phone = preg_replace('/[\s().-]+/', '', $phone);

    // Convert international dialing prefix 00 to an international number.
    if (str_starts_with($phone, '00')) {
        $phone = '+' . substr($phone, 2);
    }

    $digits = preg_replace('/\D+/', '', $phone);

    if (!$digits) {
        return null;
    }

    // Preserve existing Ghana local-number support.
    if (preg_match('/^0[25]\d{8}$/', $digits)) {
        $digits = '233' . substr($digits, 1);
    }

    // E.164 allows a maximum of 15 digits, excluding the plus sign.
    if (
        !preg_match('/^[1-9]\d{6,14}$/', $digits)
    ) {
        return null;
    }

    return '+' . $digits;
}

/**
 * Backward-compatible alias for existing Ghana-specific callers.
 */
public function normalizeGhanaPhone(string $phone): ?string
{
    return $this->normalizePhoneNumber($phone);
}


    /**
     * Normalize supported Ghanaian phone formats to +233XXXXXXXXX.
     */
    // public function normalizeGhanaPhone(string $phone): ?string
    // {
    //     $digits = preg_replace('/\D+/', '', $phone);

    //     if (!$digits) {
    //         return null;
    //     }

    //    // Local Ghana format: 0241234567 or 0501234567
    //     if (preg_match('/^0[25]\d{8}$/', $digits)) {
    //         return '+233' . substr($digits, 1);
    //     }

    //     // International format: 233241234567 or 233501234567
    //     if (preg_match('/^233[25]\d{8}$/', $digits)) {
    //         return '+' . $digits;
    //     }

    //     return null;
    // }

    /**
     * Find an existing Core customer using tenant-scoped phone matching.
     */
    /**
 * Find an existing Core customer using tenant-scoped phone matching.
 *
 * Normalize existing customer numbers in PHP so this works with
 * both PostgreSQL and SQLite.
 */
protected function findCoreCustomer(
    int $tenantId,
    string $normalizedPhone
): ?Customer {
    return $this->findCoreCustomersByPhone(
        $tenantId,
        $normalizedPhone
    )->first();
}

public function findCoreCustomersByPhone(
    int $tenantId,
    string $normalizedPhone
): Collection {
    return Customer::query()
        ->where('tenant_id', $tenantId)
        ->whereNotNull('phone')
        ->get()
        ->filter(function (Customer $customer) use ($normalizedPhone) {
            return $this->normalizePhoneNumber($customer->phone)
                === $normalizedPhone;
        })
        ->values();
}
	
/**
 * Resolve or create an Engage contact from a historical WhatsApp message.
 *
 * Unlike live inbound resolution, this method preserves historical
 * contact activity timestamps and never marks an old interaction as new.
 */
public function resolveHistoricalContact(
    int $tenantId,
    string $phone,
    ?string $name,
    Carbon $messageTimestamp
): EngageContact {
    $normalizedPhone = $this->normalizePhoneNumber($phone);

    if (!$normalizedPhone) {
        throw new InvalidArgumentException(
            'A valid international phone number is required.'
        );
    }

    return DB::transaction(function () use (
        $tenantId,
        $phone,
        $normalizedPhone,
        $name,
        $messageTimestamp
    ) {
        $contact = EngageContact::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('normalized_phone', $normalizedPhone)
            ->lockForUpdate()
            ->first();

        $customer = $this->findCoreCustomer(
            $tenantId,
            $normalizedPhone
        );

        if ($contact) {
            if ($contact->trashed()) {
                $contact->restore();
            }

            $contact->phone = $phone;

            if ($name && !$contact->name) {
                $contact->name = $name;
            }

            if (!$contact->customer_id && $customer) {
                $contact->customer_id = $customer->id;
                $contact->lifecycle_status = 'customer';
            }

            // Historical imports must preserve the actual interaction range.
            $firstContactedAt = $contact->first_contacted_at;
            $lastContactedAt = $contact->last_contacted_at;

            if (
                !$firstContactedAt ||
                $messageTimestamp->lt($firstContactedAt)
            ) {
                $contact->first_contacted_at = $messageTimestamp;
            }

            if (
                !$lastContactedAt ||
                $messageTimestamp->gt($lastContactedAt)
            ) {
                $contact->last_contacted_at = $messageTimestamp;
            }

            $contact->save();

            return $contact->fresh();
        }

        return EngageContact::create([
            'tenant_id' => $tenantId,
            'customer_id' => $customer?->id,
            'name' => $name,
            'phone' => $phone,
            'normalized_phone' => $normalizedPhone,
            'source' => 'whatsapp',
            'lifecycle_status' => $customer
                ? 'customer'
                : 'prospect',
            'status' => 'active',
            'first_contacted_at' => $messageTimestamp,
            'last_contacted_at' => $messageTimestamp,
        ]);
    });
}

}