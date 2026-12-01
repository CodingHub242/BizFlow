<?php

namespace App\Http\Controllers\Engage;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Http\Controllers\Controller;
use App\Models\EngageWhatsAppNumber;
use App\Services\Engage\EngageContactService;
use App\Services\Engage\EngageConversationService;
use Illuminate\Http\JsonResponse;
use App\Models\EngageMessage;
use Carbon\Carbon;
use App\Jobs\Engage\ProcessBeezBudInboundMessage;
use App\Models\EngageConversation;
use Illuminate\Support\Facades\Log;
use App\Models\EngageWhatsAppSync;
use App\Models\EngageWhatsAppSyncChunk;
use Illuminate\Support\Facades\DB;

class WhatsAppWebhookController extends Controller
{
    /**
     * Verify the WhatsApp webhook subscription.
     */
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        $verifyToken = config('services.whatsapp.webhook_verify_token');

        if (
            $mode === 'subscribe' &&
            filled($verifyToken) &&
            is_string($token) &&
            hash_equals($verifyToken, $token) &&
            is_string($challenge)
        ) {
            return response($challenge, 200)
                ->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    public function receive(
    Request $request,
    EngageContactService $contactService,
    EngageConversationService $conversationService
): JsonResponse {
    // 1. Verify Meta's request signature.
    $appSecret = config('services.whatsapp.app_secret');
    $signature = $request->header('X-Hub-Signature-256');

    if (
        !filled($appSecret) ||
        !is_string($signature) ||
        !str_starts_with($signature, 'sha256=')
    ) {
        return response()->json(['message' => 'Invalid signature.'], 401);
    }

    $expectedSignature = 'sha256=' . hash_hmac(
        'sha256',
        $request->getContent(),
        $appSecret
    );

    if (!hash_equals($expectedSignature, $signature)) {
        return response()->json(['message' => 'Invalid signature.'], 401);
    }

    // 2. Decode the original webhook payload.
    $payload = json_decode($request->getContent(), true);

    if (!is_array($payload)) {
        return response()->json(['message' => 'Invalid payload.'], 400);
    }

    // Ignore non-WhatsApp or status-only notifications.
    if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
        return response()->json(['message' => 'Event ignored.']);
    }

    // 3. Process each account notification and message.
    foreach ($payload['entry'] ?? [] as $entry) {
        foreach ($entry['changes'] ?? [] as $change) {
			// Coexistence historical message synchronization.
	        if (($change['field'] ?? null) === 'history') {
	            $this->ingestHistoryChange(
	                $change['value'] ?? [],
	                $entry['id'] ?? null
	            );
	
	            continue;
	        }

            // Coexistence WhatsApp Business App contact synchronization.
            if (($change['field'] ?? null) === 'smb_app_state_sync') {
                $this->ingestAppContactStateSync(
                    $change['value'] ?? [],
                    $entry['id'] ?? null
                );

                continue;
            }

			// Coexistence messages sent directly from WhatsApp Business App.
			if (($change['field'] ?? null) === 'smb_message_echoes') {
			    $this->ingestMessageEchoes(
			        $change['value'] ?? [],
			        $entry['id'] ?? null,
			        $contactService,
			        $conversationService
			    );
			
			    continue;
			}
			
            if (($change['field'] ?? null) !== 'messages') {
                continue;
            }

            $value = $change['value'] ?? [];
            $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

            if (!$phoneNumberId) {
                continue;
            }

            // 4. Resolve the receiving number and its tenant.
            $whatsappNumber = EngageWhatsAppNumber::query()
                ->with('account')
                ->where('phone_number_id', $phoneNumberId)
                ->where('status', 'active')
               ->whereHas('account', function ($query) {
                    $query->where('status', 'active')
                        ->whereColumn(
                            'engage_whatsapp_accounts.tenant_id',
                            'engage_whatsapp_numbers.tenant_id'
                        );
                })
                ->first();

            if (!$whatsappNumber) {
                Log::warning('WhatsApp webhook received for an unregistered number.', [
                    'phone_number_id' => $phoneNumberId,
                ]);

                continue;
            }

            $tenantId = (int) $whatsappNumber->tenant_id;

            // 5. Process outbound message status notifications.
            foreach ($value['statuses'] ?? [] as $statusUpdate) {
                $providerMessageId = $statusUpdate['id'] ?? null;
                $providerStatus = $statusUpdate['status'] ?? null;

                if (
                    !is_string($providerMessageId) ||
                    !is_string($providerStatus) ||
                    !in_array($providerStatus, [
                        'sent',
                        'delivered',
                        'read',
                        'failed',
                    ], true)
                ) {
                    continue;
                }

                // Find the outbound message belonging to this tenant
                // and this specific WhatsApp number.
                $message = EngageMessage::query()
                    ->where('tenant_id', $tenantId)
                    ->where('provider_message_id', $providerMessageId)
                    ->where('direction', 'outbound')
                    ->whereHas('conversation', function ($query) use ($tenantId, $whatsappNumber) {
                        $query
                            ->where('tenant_id', $tenantId)
                            ->where('whatsapp_number_id', $whatsappNumber->id);
                    })
                    ->first();

                if (!$message) {
                    Log::warning('WhatsApp status received for an unknown outbound message.', [
                        'tenant_id' => $tenantId,
                        'phone_number_id' => $phoneNumberId,
                        'provider_message_id' => $providerMessageId,
                        'provider_status' => $providerStatus,
                    ]);

                    continue;
                }

                $statusTimestamp = isset($statusUpdate['timestamp'])
                    ? Carbon::createFromTimestamp((int) $statusUpdate['timestamp'])
                    : now();

                // Prevent delayed webhook events from downgrading message status.
                $statusRank = [
                    'queued' => 0,
                    'sent' => 1,
                    'delivered' => 2,
                    'read' => 3,
                ];

                $currentRank = $statusRank[$message->status] ?? -1;
                $incomingRank = $statusRank[$providerStatus] ?? -1;

                if (
                    $message->status === 'failed' &&
                    $providerStatus !== 'failed'
                ) {
                    continue;
                }

                if (
                    $providerStatus !== 'failed' &&
                    $incomingRank <= $currentRank
                ) {
                    continue;
                }

                if (
                    $providerStatus === 'failed' &&
                    in_array($message->status, ['delivered', 'read'], true)
                ) {
                    continue;
                }

                $metadata = $message->metadata ?? [];
                $metadata['provider_status'] = $providerStatus;

                if ($providerStatus === 'failed') {
                    $metadata['provider_errors'] = $statusUpdate['errors'] ?? [];
                }

                $updates = [
                    'status' => $providerStatus,
                    'metadata' => $metadata,
                ];

                if ($providerStatus === 'sent') {
                    $updates['sent_at'] = $statusTimestamp;
                } elseif ($providerStatus === 'delivered') {
                    $updates['delivered_at'] = $statusTimestamp;
                } elseif ($providerStatus === 'read') {
                    $updates['read_at'] = $statusTimestamp;
                }

                $message->update($updates);
            }


            // 5. Process incoming messages.
            foreach ($value['messages'] ?? [] as $incoming) {
                $senderPhone = $incoming['from'] ?? null;

                if (!$senderPhone) {
                    continue;
                }

                $profileName = null;

                foreach ($value['contacts'] ?? [] as $contact) {
                    if (($contact['wa_id'] ?? null) === $senderPhone) {
                        $profileName = $contact['profile']['name'] ?? null;
                        break;
                    }
                }

                $contact = $contactService->resolveInboundContact(
                    $tenantId,
                    $senderPhone,
                    $profileName
                );

                $type = $incoming['type'] ?? 'text';

                $body = match ($type) {
                    'text' => $incoming['text']['body'] ?? null,
                    'image', 'video', 'document', 'audio', 'sticker'
                        => $incoming[$type]['caption'] ?? null,
                    'button' => $incoming['button']['text'] ?? null,
                    'interactive' => $incoming['interactive']['button_reply']['title']
                        ?? $incoming['interactive']['list_reply']['title']
                        ?? null,
                    default => null,
                };

                $media = null;

                if (in_array($type, [
                    'image', 'video', 'document', 'audio', 'sticker',
                ], true)) {
                    $media = $incoming[$type] ?? null;
                }

                // Unsupported types are retained as metadata for later handling.
                if ($body === null && $media === null) {
                    $media = [
                        'unsupported_type' => $type,
                        'payload' => $incoming[$type] ?? null,
                    ];
                }

                $timestamp = isset($incoming['timestamp'])
                    ? \Carbon\Carbon::createFromTimestamp((int) $incoming['timestamp'])
                    : now();

                // $conversationService->receiveInboundMessage(
                //     $tenantId,
                //     $contact,
                //     [
                //         'channel' => 'whatsapp',
                //         'whatsapp_number_id' => $whatsappNumber->id,
                //         'provider_message_id' => $incoming['id'] ?? null,
                //         'body' => $body,
                //         'media' => $media,
                //         'message_type' => $type,
                //         'received_at' => $timestamp,
                //         'metadata' => [
                //             'phone_number_id' => $phoneNumberId,
                //             'display_phone_number' =>
                //                 $value['metadata']['display_phone_number'] ?? null,
                //         ],
                //     ]
                // );
				$savedMessage = $conversationService->receiveInboundMessage(
                    $tenantId,
                    $contact,
                    [
                        'channel' => 'whatsapp',
                        'whatsapp_number_id' => $whatsappNumber->id,
                        'provider_message_id' => $incoming['id'] ?? null,
                        'body' => $body,
                        'media' => $media,
                        'message_type' => $type,
                        'received_at' => $timestamp,
                        'metadata' => [
                            'phone_number_id' => $phoneNumberId,
                            'display_phone_number' =>
                                $value['metadata']['display_phone_number'] ?? null,
                        ],
                    ]
                );

                // Only text messages are eligible for BeezBud processing.
                if ($type === 'text' && $savedMessage->wasRecentlyCreated) {
                    $isAiOwned = EngageConversation::query()
                        ->where('tenant_id', $tenantId)
                        ->whereKey($savedMessage->conversation_id)
                        ->where(
                            'handling_mode',
                            EngageConversation::HANDLING_AI
                        )
                        ->exists();

                    if ($isAiOwned) {
                        ProcessBeezBudInboundMessage::dispatch(
                            $tenantId,
                            (int) $savedMessage->conversation_id,
                            (int) $savedMessage->id
                        );
                    }
                }
            }
        }
    }

    return response()->json(['success' => true]);
}

	
/**
 * Persist incoming Coexistence history chunks for cron processing.
 *
 * This method does not import messages. The scheduled command
 * processes the persisted chunks separately.
 */
private function ingestHistoryChange(
    array $value,
    ?string $wabaId
): void {
    $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

    if (!is_string($phoneNumberId) || $phoneNumberId === '') {
        Log::warning(
            'WhatsApp history webhook missing phone_number_id.'
        );

        return;
    }

    // Resolve the registered WhatsApp number and its tenant.
    $whatsappNumber = EngageWhatsAppNumber::query()
        ->with('account')
        ->where('phone_number_id', $phoneNumberId)
        ->where('status', 'active')
        ->whereHas('account', function ($query) {
            $query->where('status', 'active')
                ->whereColumn(
                    'engage_whatsapp_accounts.tenant_id',
                    'engage_whatsapp_numbers.tenant_id'
                );
        })
        ->first();

    if (!$whatsappNumber) {
        Log::warning(
            'WhatsApp history received for an unregistered number.',
            [
                'phone_number_id' => $phoneNumberId,
            ]
        );

        return;
    }

    // Verify the webhook WABA belongs to the resolved account.
    if (
        !$wabaId ||
        (string) $whatsappNumber->account->waba_id !== (string) $wabaId
    ) {
        Log::warning(
            'WhatsApp history WABA does not match the registered account.',
            [
                'phone_number_id' => $phoneNumberId,
            ]
        );

        return;
    }

    // Find the existing history synchronization request.
    $sync = EngageWhatsAppSync::query()
        ->where('tenant_id', $whatsappNumber->tenant_id)
        ->where('whatsapp_account_id', $whatsappNumber->whatsapp_account_id)
        ->where('whatsapp_number_id', $whatsappNumber->id)
        ->where('sync_type', 'history')
        ->first();

    if (!$sync) {
        Log::warning(
            'WhatsApp history received without a matching sync request.',
            [
                'phone_number_id' => $phoneNumberId,
                'tenant_id' => $whatsappNumber->tenant_id,
            ]
        );

        return;
    }

    $historyItems = $value['history'] ?? null;

    if (!is_array($historyItems)) {
        Log::warning(
            'WhatsApp history webhook contains an invalid history field.',
            [
                'sync_id' => $sync->id,
            ]
        );

        return;
    }

    foreach ($historyItems as $historyItem) {
        if (!is_array($historyItem)) {
            continue;
        }

        // The business may decline to share its history.
        $errors = $historyItem['errors'] ?? null;

        if (is_array($errors) && !empty($errors)) {
            $error = $errors[0] ?? [];

            $metadata = $sync->metadata ?? [];

            $metadata['history_declined'] = true;
            $metadata['history_error'] = $error;
            $metadata['history_error_received_at'] = now()->toISOString();

            $sync->update([
                'status' => 'failed',
                'error_code' => isset($error['code'])
                    ? (string) $error['code']
                    : 'history_declined',
                'error_message' => $error['message']
                    ?? $error['title']
                    ?? 'History sharing was declined.',
                'completed_at' => now(),
                'metadata' => $metadata,
            ]);

            Log::info(
                'WhatsApp history sharing was declined.',
                [
                    'sync_id' => $sync->id,
                    'error_code' => $error['code'] ?? null,
                ]
            );

            continue;
        }

        $chunkMetadata = $historyItem['metadata'] ?? [];
        $threads = $historyItem['threads'] ?? null;

        $phase = $chunkMetadata['phase'] ?? null;
        $chunkOrder = $chunkMetadata['chunk_order'] ?? null;
        $progress = $chunkMetadata['progress'] ?? null;

        if (
            !is_numeric($phase) ||
            !is_numeric($chunkOrder) ||
            !is_array($threads)
        ) {
            Log::warning(
                'Invalid WhatsApp history chunk metadata.',
                [
                    'sync_id' => $sync->id,
                    'metadata_keys' => array_keys($chunkMetadata),
                ]
            );

            continue;
        }

        $phase = (int) $phase;
        $chunkOrder = (int) $chunkOrder;

        if ($phase < 0 || $chunkOrder < 1) {
            Log::warning(
                'WhatsApp history chunk has invalid phase or order.',
                [
                    'sync_id' => $sync->id,
                    'phase' => $phase,
                    'chunk_order' => $chunkOrder,
                ]
            );

            continue;
        }

        $progress = is_numeric($progress)
            ? max(0, min(100, (int) $progress))
            : null;

        // Hash the actual chunk to detect duplicate or conflicting deliveries.
        try {
            $serializedPayload = json_encode(
                $historyItem,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            Log::error(
                'Unable to encode WhatsApp history chunk.',
                [
                    'sync_id' => $sync->id,
                    'exception' => $exception->getMessage(),
                ]
            );

            continue;
        }

        $payloadHash = hash('sha256', $serializedPayload);

        $now = now();

        // Insert once. The database unique constraint handles concurrent
        // duplicate webhook deliveries safely.
        DB::table('engage_whatsapp_sync_chunks')->insertOrIgnore([
            'whatsapp_sync_id' => $sync->id,
            'phase' => $phase,
            'chunk_order' => $chunkOrder,
            'progress' => $progress,
            'status' => 'pending',
            'payload_hash' => $payloadHash,
            'payload' => $serializedPayload,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $storedChunk = EngageWhatsAppSyncChunk::query()
            ->where('whatsapp_sync_id', $sync->id)
            ->where('phase', $phase)
            ->where('chunk_order', $chunkOrder)
            ->first();

        if (!$storedChunk) {
            Log::error(
                'WhatsApp history chunk could not be persisted.',
                [
                    'sync_id' => $sync->id,
                    'phase' => $phase,
                    'chunk_order' => $chunkOrder,
                ]
            );

            continue;
        }

        if (!hash_equals($storedChunk->payload_hash, $payloadHash)) {
            Log::critical(
                'Conflicting WhatsApp history chunk received.',
                [
                    'sync_id' => $sync->id,
                    'chunk_id' => $storedChunk->id,
                    'phase' => $phase,
                    'chunk_order' => $chunkOrder,
                ]
            );

            continue;
        }

        // Preserve the latest observed progress without resetting chunk status.
        $syncMetadata = $sync->metadata ?? [];

        $syncMetadata['history_last_progress'] = $progress;
        $syncMetadata['history_last_chunk_received_at'] =
            now()->toISOString();

        $sync->update([
            'status' => 'processing',
            'metadata' => $syncMetadata,
        ]);

        Log::info(
            'WhatsApp history chunk persisted.',
            [
                'sync_id' => $sync->id,
                'chunk_id' => $storedChunk->id,
                'phase' => $phase,
                'chunk_order' => $chunkOrder,
                'progress' => $progress,
            ]
        );
    }
}


/**
 * Persist WhatsApp Business App contact-state events.
 *
 * Events are processed later by the scheduled synchronization pipeline.
 * This method does not create or modify Engage contacts.
 */
private function ingestAppContactStateSync(
    array $value,
    ?string $wabaId
): void {
    $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

    if (!is_string($phoneNumberId) || $phoneNumberId === '') {
        Log::warning(
            'WhatsApp App contact sync missing phone_number_id.'
        );

        return;
    }

    // Resolve the registered WhatsApp number and its tenant.
    $whatsappNumber = EngageWhatsAppNumber::query()
        ->with('account')
        ->where('phone_number_id', $phoneNumberId)
        ->where('status', 'active')
        ->whereHas('account', function ($query) {
            $query->where('status', 'active')
                ->whereColumn(
                    'engage_whatsapp_accounts.tenant_id',
                    'engage_whatsapp_numbers.tenant_id'
                );
        })
        ->first();

    if (!$whatsappNumber) {
        Log::warning(
            'WhatsApp App contact sync received for an unregistered number.',
            ['phone_number_id' => $phoneNumberId]
        );

        return;
    }

    // Verify that the webhook belongs to this registered WABA.
    if (
        !$wabaId ||
        (string) $whatsappNumber->account->waba_id !== (string) $wabaId
    ) {
        Log::warning(
            'WhatsApp App contact sync WABA does not match the registered account.',
            ['phone_number_id' => $phoneNumberId]
        );

        return;
    }

    // Find the corresponding synchronization request.
    $sync = EngageWhatsAppSync::query()
        ->where('tenant_id', $whatsappNumber->tenant_id)
        ->where(
            'whatsapp_account_id',
            $whatsappNumber->whatsapp_account_id
        )
        ->where('whatsapp_number_id', $whatsappNumber->id)
        ->where('sync_type', 'smb_app_state_sync')
        ->first();

    if (!$sync) {
        Log::warning(
            'WhatsApp App contact sync received without a matching sync request.',
            [
                'phone_number_id' => $phoneNumberId,
                'tenant_id' => $whatsappNumber->tenant_id,
            ]
        );

        return;
    }

    $stateSync = $value['state_sync'] ?? null;

    if (!is_array($stateSync)) {
        Log::warning(
            'WhatsApp App contact sync contains an invalid state_sync field.',
            ['sync_id' => $sync->id]
        );

        return;
    }

    $persisted = 0;

    foreach ($stateSync as $event) {
        if (!is_array($event)) {
            continue;
        }

        try {
            $serializedPayload = json_encode(
                $event,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            Log::error(
                'Unable to encode WhatsApp App contact sync event.',
                [
                    'sync_id' => $sync->id,
                    'exception' => $exception->getMessage(),
                ]
            );

            continue;
        }

        // The same event delivered more than once produces the same hash.
        $payloadHash = hash('sha256', $serializedPayload);
        $now = now();

        // The unique sync_id + payload_hash constraint prevents duplicates.
        $inserted = DB::table(
            'engage_whatsapp_app_contact_sync_events'
        )->insertOrIgnore([
            'whatsapp_sync_id' => $sync->id,
            'payload_hash' => $payloadHash,
            'payload' => $serializedPayload,
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $persisted += $inserted;
    }

    // Do not reset a completed sync when Meta redelivers old events.
    if ($persisted > 0 && $sync->status !== 'completed') {
        $metadata = $sync->metadata ?? [];

        $metadata['app_contact_last_event_received_at'] =
            now()->toISOString();

        $sync->update([
            'status' => 'processing',
            'metadata' => $metadata,
        ]);
    }

    Log::info(
        'WhatsApp App contact sync events persisted.',
        [
            'sync_id' => $sync->id,
            'phone_number_id' => $phoneNumberId,
            'received_events' => count($stateSync),
            'new_events_persisted' => $persisted,
        ]
    );
}


	
/**
 * Persist messages sent from the WhatsApp Business App.
 *
 * These are outbound echoes. They must never be sent to Meta again
 * or dispatched to BeezBud.
 */
private function ingestMessageEchoes(
    array $value,
    ?string $wabaId,
    EngageContactService $contactService,
    EngageConversationService $conversationService
): void {
    $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

    if (!is_string($phoneNumberId) || $phoneNumberId === '') {
        Log::warning(
            'WhatsApp message echo missing phone_number_id.'
        );

        return;
    }

    // Resolve the registered business number and tenant.
    $whatsappNumber = EngageWhatsAppNumber::query()
        ->with('account')
        ->where('phone_number_id', $phoneNumberId)
        ->where('status', 'active')
        ->whereHas('account', function ($query) {
            $query->where('status', 'active')
                ->whereColumn(
                    'engage_whatsapp_accounts.tenant_id',
                    'engage_whatsapp_numbers.tenant_id'
                );
        })
        ->first();

    if (!$whatsappNumber || !$whatsappNumber->account) {
        Log::warning(
            'WhatsApp message echo received for an unregistered number.',
            ['phone_number_id' => $phoneNumberId]
        );

        return;
    }

    // Verify the webhook WABA matches the registered account.
    if (
        !$wabaId ||
        (string) $whatsappNumber->account->waba_id !== (string) $wabaId
    ) {
        Log::warning(
            'WhatsApp message echo WABA does not match the registered account.',
            ['phone_number_id' => $phoneNumberId]
        );

        return;
    }

    $tenantId = (int) $whatsappNumber->tenant_id;

    // Meta delivers echoes separately from ordinary inbound messages.
    $echoes = $value['message_echoes'] ?? null;

    if (!is_array($echoes)) {
        Log::warning(
            'WhatsApp message echo webhook contains an invalid message_echoes field.',
            ['phone_number_id' => $phoneNumberId]
        );

        return;
    }

    foreach ($echoes as $echo) {
        if (!is_array($echo)) {
            continue;
        }

        $businessPhone = $echo['from'] ?? null;
        $customerPhone = $echo['to'] ?? null;
        $providerMessageId = $echo['id'] ?? null;
        $timestamp = $echo['timestamp'] ?? null;
        $type = $echo['type'] ?? 'unknown';

        if (
            !is_string($businessPhone) ||
            !is_string($customerPhone) ||
            !is_string($providerMessageId) ||
            $providerMessageId === '' ||
            !is_numeric($timestamp)
        ) {
            Log::warning(
                'WhatsApp message echo is missing required fields.',
                [
                    'phone_number_id' => $phoneNumberId,
                    'message_id' => $providerMessageId,
                ]
            );

            continue;
        }

        // Confirm that the echo's sender is the registered business number.
        $normalizedBusinessPhone =
            $contactService->normalizePhoneNumber($businessPhone);

        $normalizedRegisteredPhone =
            $whatsappNumber->display_phone_number
                ? $contactService->normalizePhoneNumber(
                    $whatsappNumber->display_phone_number
                )
                : null;

        if (
            $normalizedBusinessPhone &&
            $normalizedRegisteredPhone &&
            $normalizedBusinessPhone !== $normalizedRegisteredPhone
        ) {
            Log::warning(
                'WhatsApp message echo sender does not match the registered number.',
                [
                    'phone_number_id' => $phoneNumberId,
                    'message_id' => $providerMessageId,
                ]
            );

            continue;
        }

        try {
            $messageTimestamp = Carbon::createFromTimestamp(
                (int) $timestamp
            );

            // Resolve the customer using the echo recipient, not its sender.
            $contact = $contactService->resolveHistoricalContact(
                $tenantId,
                $customerPhone,
                null,
                $messageTimestamp
            );

            $body = match ($type) {
                'text' => $echo['text']['body'] ?? null,
                'image', 'video', 'document', 'audio', 'sticker'
                    => $echo[$type]['caption'] ?? null,
                'button' => $echo['button']['text'] ?? null,
                'interactive' =>
                    $echo['interactive']['button_reply']['title']
                    ?? $echo['interactive']['list_reply']['title']
                    ?? null,
                default => null,
            };

            $media = null;

            if (in_array($type, [
                'image',
                'video',
                'document',
                'audio',
                'sticker',
            ], true)) {
                $media = $echo[$type] ?? null;
            }

            // Preserve unsupported message payloads instead of discarding them.
            if ($body === null && $media === null) {
                $media = [
                    'unsupported_type' => $type,
                    'payload' => $echo[$type] ?? null,
                ];
            }

            $savedMessage = $conversationService->receiveOutboundMessageEcho(
                $tenantId,
                $contact,
                [
                    'whatsapp_number_id' => $whatsappNumber->id,
                    'provider_message_id' => $providerMessageId,
                    'timestamp' => $timestamp,
                    'message_type' => $type,
                    'body' => $body,
                    'media' => $media,
                    'metadata' => [
                        'phone_number_id' => $phoneNumberId,
                        'display_phone_number' =>
                            $value['metadata']['display_phone_number'] ?? null,
                        'echo_type' => $type,
						'echoed_from' => $businessPhone,
						'echoed_to' => $customerPhone,
                    ],
                ]
            );

            Log::info(
                'WhatsApp Business App message echo processed.',
                [
                    'tenant_id' => $tenantId,
                    'whatsapp_number_id' => $whatsappNumber->id,
                    'conversation_id' => $savedMessage->conversation_id,
                    'message_id' => $savedMessage->id,
                    'provider_message_id' => $providerMessageId,
                    'was_recently_created' => $savedMessage->wasRecentlyCreated,
                ]
            );
        } catch (\Throwable $exception) {
            Log::error(
                'Unable to process WhatsApp Business App message echo.',
                [
                    'tenant_id' => $tenantId,
                    'phone_number_id' => $phoneNumberId,
                    'provider_message_id' => $providerMessageId,
                    'exception' => $exception->getMessage(),
                ]
            );

            // Return a webhook failure so Meta can retry.
            // Already-persisted echoes are protected by provider_message_id.
            throw $exception;
        }
    }
}


}