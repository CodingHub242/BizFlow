<?php

namespace App\Services\Engage;

use App\Models\EngageWhatsAppAccount;
use App\Models\EngageWhatsAppNumber;
use App\Models\EngageWhatsAppSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class EngageWhatsAppConnectionService
{
    public function connect(
        int $tenantId,
        int $userId,
        string $code,
        string $expectedWabaId,
        string $expectedPhoneNumberId,
        ?string $businessId = null,
        string $onboardingMode = 'standard',
        string $signupEvent = 'FINISH'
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
         * 3. Retrieve all phone numbers belonging to this WABA.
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
         * 4. Verify the selected number belongs to the WABA.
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
         * 5. Independently verify Coexistence with Meta.
         *
         * Failure to verify does not destroy an otherwise valid
         * WhatsApp connection. It simply prevents sync initiation.
         */
        $coexistenceVerified = false;
        $isOnBizApp = null;
        $platformType = null;
        $verificationError = null;

        try {
            $verificationResponse = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(20)
                ->get("{$baseUrl}/{$expectedPhoneNumberId}", [
                    'fields' => 'is_on_biz_app,platform_type',
                ]);

            if ($verificationResponse->successful()) {
                $isOnBizApp = $verificationResponse->json('is_on_biz_app');
                $platformType = $verificationResponse->json('platform_type');

                $coexistenceVerified =
                    $isOnBizApp === true &&
                    $platformType === 'CLOUD_API';
            } else {
                $verificationError =
                    $this->metaError($verificationResponse->json())
                    ?? 'Unable to verify WhatsApp Coexistence status.';
            }
        } catch (Throwable $exception) {
            $verificationError = $exception->getMessage();

            Log::warning('WhatsApp Coexistence verification request failed.', [
                'tenant_id' => $tenantId,
                'phone_number_id' => $expectedPhoneNumberId,
                'reason' => $verificationError,
            ]);
        }

        /*
         * 6. Persist account and phone numbers atomically.
         */
        $account = DB::transaction(function () use (
            $tenantId,
            $userId,
            $expectedWabaId,
            $waba,
            $accessToken,
            $expiresIn,
            $phoneNumbers,
            $expectedPhoneNumberId,
            $businessId,
            $onboardingMode,
            $signupEvent,
            $isOnBizApp,
            $platformType
        ) {
            $account = EngageWhatsAppAccount::query()
                ->where('tenant_id', $tenantId)
                ->where('waba_id', $expectedWabaId)
                ->lockForUpdate()
                ->first();

            $account ??= new EngageWhatsAppAccount();

            $account->fill([
                'tenant_id' => $tenantId,
                'business_id' => $businessId,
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

                $number = $existingNumber ?? new EngageWhatsAppNumber();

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

                if ($phoneNumberId === $expectedPhoneNumberId) {
                    $number->fill([
                        'onboarding_mode' => $onboardingMode,
                        'signup_event' => $signupEvent,
                        'is_on_biz_app' => $isOnBizApp,
                        'platform_type' => $platformType,
                    ]);
                }

                if (!$number->exists) {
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
         * 7. Subscribe the app to WABA webhooks.
         */
        $webhookSubscribed = false;
        $webhookSubscriptionError = null;

        try {
            $subscriptionResponse = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(20)
                ->post("{$baseUrl}/{$expectedWabaId}/subscribed_apps");

            $webhookSubscribed = $subscriptionResponse->successful();

            if (!$webhookSubscribed) {
                $webhookSubscriptionError =
                    $this->metaError($subscriptionResponse->json())
                    ?? 'The account was connected, but webhook subscription failed.';
            }
        } catch (Throwable $exception) {
            $webhookSubscriptionError = $exception->getMessage();

            Log::warning('WhatsApp webhook subscription request failed.', [
                'tenant_id' => $tenantId,
                'waba_id' => $expectedWabaId,
                'reason' => $webhookSubscriptionError,
            ]);
        }

        /*
         * 8. Initiate Coexistence synchronization only when:
         * - Meta confirms the number is on the Business App.
         * - The platform type is CLOUD_API.
         * - The webhook subscription succeeded.
         *
         * Do not attempt sync for standard connections.
         */
        $syncResults = [];

        if (
            $onboardingMode === 'coexistence' &&
            $coexistenceVerified &&
            $webhookSubscribed
        ) {
            $selectedLocalNumber = EngageWhatsAppNumber::query()
                ->where('tenant_id', $tenantId)
                ->where('phone_number_id', $expectedPhoneNumberId)
                ->firstOrFail();

            $syncResults = $this->initiateCoexistenceSync(
                tenantId: $tenantId,
                account: $account,
                number: $selectedLocalNumber,
                accessToken: $accessToken,
                baseUrl: $baseUrl
            );
        }

		Log::info('WhatsApp Coexistence verification result.', [
		    'tenant_id' => $tenantId,
		    'phone_number_id' => $expectedPhoneNumberId,
		    'onboarding_mode' => $onboardingMode,
		    'is_on_biz_app' => $isOnBizApp,
		    'platform_type' => $platformType,
		    'verified' => $coexistenceVerified,
		]);

        return [
            'account' => $account->makeHidden(['access_token']),

            'webhook_subscribed' => $webhookSubscribed,
            'webhook_subscription_error' => $webhookSubscriptionError,

            'coexistence' => [
                'requested' => $onboardingMode === 'coexistence',
                'verified' => $coexistenceVerified,
                'is_on_biz_app' => $isOnBizApp,
                'platform_type' => $platformType,
                'verification_error' => $verificationError,
            ],

            'sync' => [
                'initiated' => !empty($syncResults),
                'results' => $syncResults,
                'skipped_reason' => $onboardingMode !== 'coexistence'
                    ? 'Standard WhatsApp connection.'
                    : (!$coexistenceVerified
                        ? 'Meta has not confirmed Coexistence for this number.'
                        : (!$webhookSubscribed
                            ? 'Webhook subscription was unsuccessful.'
                            : null)),
            ],
        ];
    }

    /**
     * Initiate each one-time Coexistence synchronization request.
     */
    private function initiateCoexistenceSync(
        int $tenantId,
        EngageWhatsAppAccount $account,
        EngageWhatsAppNumber $number,
        string $accessToken,
        string $baseUrl
    ): array {
        $results = [];

        foreach (['smb_app_state_sync', 'history'] as $syncType) {
            $results[$syncType] = $this->requestSync(
                tenantId: $tenantId,
                account: $account,
                number: $number,
                accessToken: $accessToken,
                baseUrl: $baseUrl,
                syncType: $syncType
            );
        }

        return $results;
    }

    /**
     * Create a durable attempt before calling Meta.
     *
     * Existing attempts are never automatically repeated. This is
     * important because a network timeout may occur after Meta accepted
     * the request but before our application received its response.
     */
    private function requestSync(
        int $tenantId,
        EngageWhatsAppAccount $account,
        EngageWhatsAppNumber $number,
        string $accessToken,
        string $baseUrl,
        string $syncType
    ): array {
        $sync = DB::transaction(function () use (
            $tenantId,
            $account,
            $number,
            $syncType
        ) {
            $lockedNumber = EngageWhatsAppNumber::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($number->id);

            $existing = EngageWhatsAppSync::query()
                ->where('whatsapp_number_id', $lockedNumber->id)
                ->where('sync_type', $syncType)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            return EngageWhatsAppSync::create([
                'tenant_id' => $tenantId,
                'whatsapp_account_id' => $account->id,
                'whatsapp_number_id' => $lockedNumber->id,
                'sync_type' => $syncType,
                'status' => 'requesting',
                'requested_at' => now(),
            ]);
        });

        if (!$sync->wasRecentlyCreated) {
            return [
                'status' => $sync->status,
                'request_id' => $sync->request_id,
                'already_attempted' => true,
                'error' => $sync->error_message,
            ];
        }

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(30)
                ->post(
                    "{$baseUrl}/{$number->phone_number_id}/smb_app_data",
                    [
                        'messaging_product' => 'whatsapp',
                        'sync_type' => $syncType,
                    ]
                );

            if (!$response->successful()) {
                $sync->update([
                    'status' => 'failed',
                    'error_code' => (string) (
                        data_get($response->json(), 'error.code') ?? ''
                    ),
                    'error_message' => $this->metaError($response->json())
                        ?? 'Meta rejected the synchronization request.',
                    'metadata' => [
                        'http_status' => $response->status(),
                        'response' => $response->json(),
                    ],
                ]);

                return [
                    'status' => 'failed',
                    'request_id' => null,
                    'already_attempted' => false,
                    'error' => $sync->fresh()->error_message,
                ];
            }

            $requestId = $response->json('request_id');

            if (!is_string($requestId) || $requestId === '') {
                $sync->update([
                    'status' => 'unknown',
                    'error_message' =>
                        'Meta returned success without a synchronization request ID.',
                    'metadata' => [
                        'response' => $response->json(),
                    ],
                ]);

                return [
                    'status' => 'unknown',
                    'request_id' => null,
                    'already_attempted' => false,
                    'error' => $sync->fresh()->error_message,
                ];
            }

            $sync = DB::transaction(function () use (
                $sync,
                $requestId,
                $response
            ) {
                $lockedSync = EngageWhatsAppSync::query()
                    ->whereKey($sync->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $metadata = $lockedSync->metadata ?? [];
                $metadata['response'] = $response->json();

                $updates = [
                    'request_id' => $requestId,
                    'metadata' => $metadata,
                ];

                // Do not overwrite a status already advanced by a webhook.
                if ($lockedSync->status === 'requesting') {
                    $updates['status'] = 'requested';
                }

                $lockedSync->update($updates);

                return $lockedSync->fresh();
            });

            return [
                'status' => 'requested',
                'request_id' => $requestId,
                'already_attempted' => false,
                'error' => null,
            ];

        } catch (Throwable $exception) {
            /*
             * Do not retry. Meta may have accepted the request even
             * though our application did not receive the response.
             */
            $sync->update([
                'status' => 'unknown',
                'error_message' => $exception->getMessage(),
            ]);

            Log::warning('WhatsApp Coexistence sync request outcome is unknown.', [
                'tenant_id' => $tenantId,
                'phone_number_id' => $number->phone_number_id,
                'sync_type' => $syncType,
                'reason' => $exception->getMessage(),
            ]);

            return [
                'status' => 'unknown',
                'request_id' => null,
                'already_attempted' => false,
                'error' => $exception->getMessage(),
            ];
        }
    }

    private function metaError(?array $response): ?string
    {
        $message = data_get($response, 'error.message');

        return is_string($message) && $message !== ''
            ? $message
            : null;
    }

	
/**
 * Manually request history synchronization for an existing
 * Coexistence number.
 *
 * A request is attempted only once. Existing attempts, including
 * failed or unknown attempts, are never repeated.
 */
public function requestHistorySync(
    int $tenantId,
    int $numberId
): array {
    $number = EngageWhatsAppNumber::query()
        ->with('account')
        ->where('tenant_id', $tenantId)
        ->whereKey($numberId)
        ->where('status', 'active')
        ->firstOrFail();

    $account = $number->account;

    if (
        !$account ||
        (int) $account->tenant_id !== $tenantId ||
        $account->status !== 'active'
    ) {
        throw ValidationException::withMessages([
            'number' => ['The WhatsApp account is not active.'],
        ]);
    }

    if (
        $number->onboarding_mode !== 'coexistence' ||
        $number->is_on_biz_app !== true ||
        $number->platform_type !== 'CLOUD_API'
    ) {
        throw ValidationException::withMessages([
            'number' => [
                'History synchronization is only available for verified Coexistence numbers.',
            ],
        ]);
    }

    $accessToken = $account->access_token;

    if (!is_string($accessToken) || $accessToken === '') {
        throw new RuntimeException(
            'The WhatsApp account does not have a valid access token.'
        );
    }

    $version = config('services.whatsapp.graph_api_version');

    if (!$version) {
        throw new RuntimeException(
            'WhatsApp Graph API version is not configured.'
        );
    }

    $baseUrl = "https://graph.facebook.com/{$version}";

    return $this->requestSync(
        tenantId: $tenantId,
        account: $account,
        number: $number,
        accessToken: $accessToken,
        baseUrl: $baseUrl,
        syncType: 'history'
    );
}

}
