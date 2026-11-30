<?php

namespace App\Services\Engage;

use App\Models\EngageWhatsAppAccount;
use App\Models\EngageWhatsAppNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EngageWhatsAppConnectionService
{
    public function connect(
        int $tenantId,
        int $userId,
        string $code,
        string $expectedWabaId,
        string $expectedPhoneNumberId
    ): array {
        $appId = config('services.whatsapp.app_id');
        $appSecret = config('services.whatsapp.app_secret');
        $version = config('services.whatsapp.graph_api_version');

        if (!$appId || !$appSecret || !$version) {
            throw new RuntimeException(
                'WhatsApp Meta API configuration is incomplete.'
            );
        }

        $baseUrl = "https://graph.facebook.com/{$version}";

        /*
         * 1. Exchange the one-time authorization code.
         * Do not retry this request: Meta authorization codes are single-use.
         */
        $tokenResponse = Http::acceptJson()
            ->timeout(20)
            ->get("{$baseUrl}/oauth/access_token", [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'code' => $code,
            ]);

        if (!$tokenResponse->successful()) {
            throw new RuntimeException(
                $this->metaError($tokenResponse->json())
                    ?? 'Meta authorization code exchange failed.'
            );
        }

        $accessToken = $tokenResponse->json('access_token');

        if (!is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException(
                'Meta did not return a valid access token.'
            );
        }

        $expiresIn = $tokenResponse->json('expires_in');

        /*
         * 2. Retrieve and verify the WABA.
         */
        $wabaResponse = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(20)
            ->get("{$baseUrl}/{$expectedWabaId}", [
                'fields' => 'id,name',
            ]);

        if (!$wabaResponse->successful()) {
            throw new RuntimeException(
                $this->metaError($wabaResponse->json())
                    ?? 'Unable to retrieve the WhatsApp Business Account.'
            );
        }

        $waba = $wabaResponse->json();

        if ((string) ($waba['id'] ?? '') !== $expectedWabaId) {
            throw new RuntimeException(
                'Meta returned a different WhatsApp Business Account.'
            );
        }

        /*
         * 3. Retrieve phone numbers belonging to this WABA.
         * Follow cursor pagination instead of assuming the first page
         * contains every number.
         */
        $phoneNumbers = [];
        $after = null;

        for ($page = 0; $page < 10; $page++) {
            $params = [
                'fields' => 'id,display_phone_number,verified_name,quality_rating',
                'limit' => 100,
            ];

            if ($after) {
                $params['after'] = $after;
            }

            $numbersResponse = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(20)
                ->get("{$baseUrl}/{$expectedWabaId}/phone_numbers", $params);

            if (!$numbersResponse->successful()) {
                throw new RuntimeException(
                    $this->metaError($numbersResponse->json())
                        ?? 'Unable to retrieve WhatsApp phone numbers.'
                );
            }

            $pageData = $numbersResponse->json('data', []);

            if (!is_array($pageData)) {
                throw new RuntimeException(
                    'Meta returned an invalid phone-number response.'
                );
            }

            $phoneNumbers = array_merge($phoneNumbers, $pageData);

            $after = $numbersResponse->json('paging.cursors.after');

            if (!$after || empty($numbersResponse->json('paging.next'))) {
                break;
            }
        }

        /*
         * 4. Verify that the selected phone number belongs to this WABA.
         */
        $selectedNumber = collect($phoneNumbers)->first(
            fn (array $number) =>
                (string) ($number['id'] ?? '') === $expectedPhoneNumberId
        );

        if (!$selectedNumber) {
            throw ValidationException::withMessages([
                'phone_number_id' => [
                    'The selected phone number does not belong to the connected WhatsApp Business Account.',
                ],
            ]);
        }

        /*
         * 5. Persist the account and numbers atomically.
         */
        $account = DB::transaction(function () use (
            $tenantId,
            $userId,
            $expectedWabaId,
            $waba,
            $accessToken,
            $expiresIn,
            $phoneNumbers,
            $expectedPhoneNumberId
        ) {
            $account = EngageWhatsAppAccount::query()
                ->where('tenant_id', $tenantId)
                ->where('waba_id', $expectedWabaId)
                ->lockForUpdate()
                ->first();

            $account ??= new EngageWhatsAppAccount();

            $account->fill([
                'tenant_id' => $tenantId,
                'waba_id' => $expectedWabaId,
                'name' => $waba['name'] ?? null,
                'access_token' => $accessToken,
                'token_expires_at' => $expiresIn
                    ? now()->addSeconds((int) $expiresIn)
                    : null,
                'status' => 'active',
                'connected_by' => $userId,
            ]);

            $account->save();

            foreach ($phoneNumbers as $numberData) {
                $phoneNumberId = (string) ($numberData['id'] ?? '');

                if ($phoneNumberId === '') {
                    continue;
                }

                /*
                 * A globally unique phone_number_id must not silently
                 * move from one tenant to another.
                 */
                $existingNumber = EngageWhatsAppNumber::query()
                    ->where('phone_number_id', $phoneNumberId)
                    ->lockForUpdate()
                    ->first();

                if (
                    $existingNumber &&
                    (int) $existingNumber->tenant_id !== $tenantId
                ) {
                    throw ValidationException::withMessages([
                        'phone_number_id' => [
                            'This WhatsApp phone number is already connected to another business.',
                        ],
                    ]);
                }

				if (
				    $existingNumber &&
				    (int) $existingNumber->whatsapp_account_id !== (int) $account->id
				) {
				    throw ValidationException::withMessages([
				        'phone_number_id' => [
				            'This phone number is already associated with another WhatsApp account.',
				        ],
				    ]);
				}

                $number = $existingNumber
                    ?? new EngageWhatsAppNumber();

                $number->fill([
                    'tenant_id' => $tenantId,
                    'whatsapp_account_id' => $account->id,
                    'phone_number_id' => $phoneNumberId,
                    'display_phone_number' =>
                        $numberData['display_phone_number'] ?? null,
                    'verified_name' =>
                        $numberData['verified_name'] ?? null,
                    'quality_rating' =>
                        $numberData['quality_rating'] ?? null,
                    'status' => 'active',
                ]);

                // Preserve existing defaults. If the tenant has no default,
                // make the number selected during signup the default.
                if ($number->exists) {
                    // Leave is_default unchanged.
                } else {
                    $hasDefault = EngageWhatsAppNumber::query()
                        ->where('tenant_id', $tenantId)
                        ->where('is_default', true)
                        ->exists();

                    $number->is_default =
                        !$hasDefault &&
                        $phoneNumberId === $expectedPhoneNumberId;
                }

                $number->save();
            }

            return $account->fresh()->load('numbers');
        }, 3);

        /*
         * 6. Subscribe the app to WABA webhooks.
         * This is deliberately after persistence. A subscription failure
         * must not erase an otherwise valid account connection.
         */
        $subscriptionResponse = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(20)
            ->post("{$baseUrl}/{$expectedWabaId}/subscribed_apps");

        $webhookSubscribed = $subscriptionResponse->successful();

        return [
            'account' => $account->makeHidden(['access_token']),
            'webhook_subscribed' => $webhookSubscribed,
            'webhook_subscription_error' => $webhookSubscribed
                ? null
                : (
                    $this->metaError($subscriptionResponse->json())
                    ?? 'The account was connected, but webhook subscription failed.'
                ),
        ];
    }

    private function metaError(?array $response): ?string
    {
        $message = data_get($response, 'error.message');

        return is_string($message) && $message !== ''
            ? $message
            : null;
    }
}
