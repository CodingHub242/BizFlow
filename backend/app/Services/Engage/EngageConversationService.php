<?php

namespace App\Services\Engage;

use App\Models\EngageContact;
use App\Models\EngageConversation;
use App\Models\EngageMessage;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use App\Models\EngageWhatsAppNumber;
use Carbon\Carbon;

class EngageConversationService
{
    /**
     * Persist an inbound message and resolve its conversation.
     *
     * Duplicate provider messages are returned without creating
     * another message or incrementing unread count.
     */
    public function receiveInboundMessage(
        int $tenantId,
        EngageContact $contact,
        array $payload
    ): EngageMessage {
        if ($contact->tenant_id !== $tenantId) {
            throw new InvalidArgumentException(
                'Contact does not belong to the specified tenant.'
            );
        }

        if (!$contact->exists || $contact->trashed()) {
            throw new InvalidArgumentException(
                'A valid active Engage contact is required.'
            );
        }

        $whatsappNumberId = $payload['whatsapp_number_id'] ?? null;

        if (empty($payload['body']) && empty($payload['media'])) {
            throw new InvalidArgumentException(
                'An inbound message must contain text or media.'
            );
        }

        $channel = $payload['channel'] ?? 'whatsapp';
        $providerMessageId = $payload['provider_message_id'] ?? null;

        return DB::transaction(function () use (
            $tenantId,
            $contact,
            $payload,
            $channel,
            $providerMessageId,
			$whatsappNumberId
        ) {
            // Check idempotency before creating or updating a conversation.
            if ($providerMessageId) {
                $existingMessage = EngageMessage::query()
                    ->where('tenant_id', $tenantId)
                    ->where('provider_message_id', $providerMessageId)
                    ->first();

                if ($existingMessage) {
                    return $existingMessage;
                }
            }

           $query = EngageConversation::query()
                ->where('tenant_id', $tenantId)
                ->where('contact_id', $contact->id)
                ->where('channel', $channel)
                ->where('status', 'open');

            if ($whatsappNumberId !== null) {
                $query->where('whatsapp_number_id', $whatsappNumberId);
            }

            $conversation = $query->lockForUpdate()->first();

            // if (!$conversation) {
            //     $conversation = EngageConversation::create([
            //         'tenant_id' => $tenantId,
            //         'contact_id' => $contact->id,
            //         'channel' => $channel,
            //         'status' => 'open',
            //         'unread_count' => 0,
            //         'whatsapp_number_id' => $whatsappNumberId,
            //     ]);
            // }
			if (!$conversation) {
			    $tenant = Tenant::query()->findOrFail($tenantId);
			
			    $handlingMode = $tenant->isBeezBudEnabled()
			        ? EngageConversation::HANDLING_AI
			        : EngageConversation::HANDLING_HUMAN;
			
			    $conversation = EngageConversation::create([
			        'tenant_id' => $tenantId,
			        'contact_id' => $contact->id,
			        'channel' => $channel,
			        'status' => 'open',
			        'handling_mode' => $handlingMode,
			        'handling_version' => 0,
			        'handling_changed_by' => null,
			        'handling_changed_at' => null,
			        'unread_count' => 0,
			        'whatsapp_number_id' => $whatsappNumberId,
			    ]);
			}

            $receivedAt = $payload['received_at'] ?? now();

            $message = EngageMessage::create([
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation->id,
                'provider_message_id' => $providerMessageId,
                'direction' => 'inbound',
				'handling_version' => $conversation->handling_version,
                'message_type' => $payload['message_type'] ?? 'text',
                'body' => $payload['body'] ?? null,
                'status' => 'received',
                'media' => $payload['media'] ?? null,
                'metadata' => $payload['metadata'] ?? null,
                'received_at' => $receivedAt,
            ]);

            $conversation->increment('unread_count');

            $conversation->update([
                'last_message_at' => $receivedAt,
                'last_inbound_at' => $receivedAt,
            ]);

            return $message;
        });
    }

	
/**
 * Persist an outbound message sent directly from the WhatsApp Business App.
 *
 * This is a webhook echo, not a message to dispatch to WhatsApp again.
 * Duplicate provider IDs are ignored.
 */
public function receiveOutboundMessageEcho(
    int $tenantId,
    EngageContact $contact,
    array $payload
): EngageMessage {
    if (!$contact->exists || $contact->trashed()) {
        throw new InvalidArgumentException(
            'A valid active Engage contact is required.'
        );
    }

    if ((int) $contact->tenant_id !== $tenantId) {
        throw new InvalidArgumentException(
            'Contact does not belong to the specified tenant.'
        );
    }

    $whatsappNumberId = $payload['whatsapp_number_id'] ?? null;
    $providerMessageId = $payload['provider_message_id'] ?? null;
    $timestampValue = $payload['timestamp'] ?? null;

    if (!$whatsappNumberId) {
        throw new InvalidArgumentException(
            'A WhatsApp number is required for an outbound echo.'
        );
    }

    if (!is_string($providerMessageId) || trim($providerMessageId) === '') {
        throw new InvalidArgumentException(
            'A provider message ID is required for an outbound echo.'
        );
    }

    if (!is_numeric($timestampValue)) {
        throw new InvalidArgumentException(
            'A valid original message timestamp is required.'
        );
    }

    $messageTimestamp = Carbon::createFromTimestamp(
        (int) $timestampValue
    );

    if (empty($payload['body']) && empty($payload['media'])) {
        throw new InvalidArgumentException(
            'An outbound echo must contain text or media.'
        );
    }

    return DB::transaction(function () use (
        $tenantId,
        $contact,
        $payload,
        $whatsappNumberId,
        $providerMessageId,
        $messageTimestamp
    ) {
        $whatsappNumber = EngageWhatsAppNumber::query()
            ->whereKey($whatsappNumberId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$whatsappNumber) {
            throw new InvalidArgumentException(
                'WhatsApp number does not belong to the specified tenant.'
            );
        }

        // Idempotency: a Meta webhook retry must not create another message.
        $existingMessage = EngageMessage::query()
            ->where('tenant_id', $tenantId)
            ->where('provider_message_id', $providerMessageId)
            ->first();

        if ($existingMessage) {
            return $existingMessage;
        }

        $conversation = EngageConversation::query()
            ->where('tenant_id', $tenantId)
            ->where('contact_id', $contact->id)
            ->where('channel', 'whatsapp')
            ->where('whatsapp_number_id', $whatsappNumberId)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if (!$conversation) {
            $conversation = EngageConversation::create([
                'tenant_id' => $tenantId,
                'contact_id' => $contact->id,
                'channel' => 'whatsapp',
                'status' => 'open',
                'handling_mode' => EngageConversation::HANDLING_HUMAN,
                'handling_version' => 0,
                'handling_changed_by' => null,
                'handling_changed_at' => null,
                'unread_count' => 0,
                'whatsapp_number_id' => $whatsappNumberId,
            ]);
        }

        /*
         * A phone-sent message is evidence of human activity.
         * Transfer AI ownership only if a newer explicit ownership
         * change has not occurred after this message was sent.
         */
        $handlingChangedAt = $conversation->handling_changed_at;

        $echoIsNewerThanHandlingChange =
            !$handlingChangedAt ||
            !$messageTimestamp->lt($handlingChangedAt);

        if (
            $conversation->handling_mode !== EngageConversation::HANDLING_HUMAN &&
            $echoIsNewerThanHandlingChange
        ) {
            $conversation->handling_mode = EngageConversation::HANDLING_HUMAN;
            $conversation->handling_version =
                ((int) $conversation->handling_version) + 1;
            $conversation->handling_changed_by = null;
            $conversation->handling_changed_at = $messageTimestamp;
        }

        $metadata = $payload['metadata'] ?? [];

        if (!is_array($metadata)) {
            $metadata = [];
        }

        $metadata['message_source'] = 'whatsapp_business_app_echo';
        $metadata['phone_number_id'] = $whatsappNumber->phone_number_id;

        $message = EngageMessage::create([
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation->id,
            'provider_message_id' => $providerMessageId,
            'direction' => 'outbound',
            'sender_type' => 'human',
            'handling_version' => $conversation->handling_version,
            'message_type' => $payload['message_type'] ?? 'text',
            'body' => $payload['body'] ?? null,
            'status' => 'sent',
            'media' => $payload['media'] ?? null,
            'metadata' => $metadata,
            'sent_at' => $messageTimestamp,

            // Echoes are already sent. Never dispatch them again.
            'dispatched_at' => null,
            'ai_processing_status' => null,
            'ai_processing_started_at' => null,
            'ai_response_message_id' => null,
            'ai_processing_token' => null,
        ]);

        // Preserve the newest conversation activity timestamp.
        if (
            !$conversation->last_message_at ||
            $messageTimestamp->gt($conversation->last_message_at)
        ) {
            $conversation->last_message_at = $messageTimestamp;
        }

        // Outbound messages do not change last_inbound_at or unread_count.
        $conversation->save();

        return $message;
    });
}


	
/**
 * Import a historical WhatsApp message without triggering live-message
 * behavior, unread-count changes, BeezBud processing or outbound dispatch.
 *
 * Required payload:
 * - whatsapp_number_id
 * - provider_message_id
 * - direction: inbound|outbound
 * - timestamp
 *
 * Optional payload:
 * - message_type
 * - body
 * - media
 * - status
 * - metadata
 */
public function importHistoricalMessage(
    int $tenantId,
    EngageContact $contact,
    array $payload
): EngageMessage {
    if (!$contact->exists || $contact->trashed()) {
        throw new InvalidArgumentException(
            'A valid active Engage contact is required.'
        );
    }

    if ((int) $contact->tenant_id !== $tenantId) {
        throw new InvalidArgumentException(
            'Contact does not belong to the specified tenant.'
        );
    }

    $whatsappNumberId = $payload['whatsapp_number_id'] ?? null;
    $providerMessageId = $payload['provider_message_id'] ?? null;
    $direction = $payload['direction'] ?? null;

    if (!$whatsappNumberId) {
        throw new InvalidArgumentException(
            'A WhatsApp number is required for historical import.'
        );
    }

    if (!is_string($providerMessageId) || trim($providerMessageId) === '') {
        throw new InvalidArgumentException(
            'A provider message ID is required for historical import.'
        );
    }

    if (!in_array($direction, ['inbound', 'outbound'], true)) {
        throw new InvalidArgumentException(
            'Historical message direction must be inbound or outbound.'
        );
    }

    if (!array_key_exists('timestamp', $payload)) {
        throw new InvalidArgumentException(
            'The original message timestamp is required.'
        );
    }

    $timestampValue = $payload['timestamp'];

    if ($timestampValue instanceof Carbon) {
        $messageTimestamp = $timestampValue;
    } elseif (is_numeric($timestampValue)) {
        $messageTimestamp = Carbon::createFromTimestamp(
            (int) $timestampValue
        );
    } elseif (is_string($timestampValue) && trim($timestampValue) !== '') {
        $messageTimestamp = Carbon::parse($timestampValue);
    } else {
        throw new InvalidArgumentException(
            'The historical message timestamp is invalid.'
        );
    }

    $messageTimestamp = $messageTimestamp->copy();

    if (empty($payload['body']) && empty($payload['media'])) {
        throw new InvalidArgumentException(
            'A historical message must contain text or media.'
        );
    }

    return DB::transaction(function () use (
        $tenantId,
        $contact,
        $payload,
        $whatsappNumberId,
        $providerMessageId,
        $direction,
        $messageTimestamp
    ) {
        // Verify that the WhatsApp number belongs to this tenant.
        $whatsappNumber = EngageWhatsAppNumber::query()
            ->whereKey($whatsappNumberId)
            ->where('tenant_id', $tenantId)
            ->first();

        if (!$whatsappNumber) {
            throw new InvalidArgumentException(
                'WhatsApp number does not belong to the specified tenant.'
            );
        }

        // Idempotency check before touching conversation state.
        $existingMessage = EngageMessage::query()
            ->where('tenant_id', $tenantId)
            ->where('provider_message_id', $providerMessageId)
            ->first();

        if ($existingMessage) {
            return $existingMessage;
        }

        // Find the existing open conversation for this contact and number.
        $conversation = EngageConversation::query()
            ->where('tenant_id', $tenantId)
            ->where('contact_id', $contact->id)
            ->where('channel', 'whatsapp')
            ->where('whatsapp_number_id', $whatsappNumberId)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        // Historical imports must not automatically assign AI ownership.
        if (!$conversation) {
            $conversation = EngageConversation::create([
                'tenant_id' => $tenantId,
                'contact_id' => $contact->id,
                'channel' => 'whatsapp',
                'status' => 'open',
                'handling_mode' => EngageConversation::HANDLING_HUMAN,
                'handling_version' => 0,
                'unread_count' => 0,
                'whatsapp_number_id' => $whatsappNumberId,
            ]);
        }

        $status = strtolower(
            (string) ($payload['status'] ?? (
                $direction === 'outbound' ? 'sent' : 'received'
            ))
        );

        if (!in_array($status, [
            'received',
            'sent',
            'delivered',
            'read',
            'failed',
        ], true)) {
            $status = $direction === 'outbound' ? 'sent' : 'received';
        }

        $metadata = $payload['metadata'] ?? [];

        if (!is_array($metadata)) {
            $metadata = [];
        }

        $metadata['import_source'] = 'whatsapp_coexistence_history';

        $message = EngageMessage::create([
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation->id,
            'provider_message_id' => $providerMessageId,
            'direction' => $direction,
            'message_type' => $payload['message_type'] ?? 'text',
            'body' => $payload['body'] ?? null,
            'status' => $status,
            'media' => $payload['media'] ?? null,
            'metadata' => $metadata,

            // Mobile-app outbound messages are human-sent.
            'sender_type' => $direction === 'outbound'
                ? 'human'
                : null,

            'handling_version' => $conversation->handling_version,

            // Preserve the original WhatsApp message timestamp.
            'sent_at' => $direction === 'outbound'
                ? $messageTimestamp
                : null,

            'received_at' => $direction === 'inbound'
                ? $messageTimestamp
                : null,

            // Imported messages are never dispatched or AI-processed.
            'dispatched_at' => null,
            'ai_processing_status' => null,
            'ai_processing_started_at' => null,
            'ai_response_message_id' => null,
            'ai_processing_token' => null,
        ]);

        // Update activity timestamps without moving them backwards.
        $lastMessageAt = $conversation->last_message_at;

        if (
            !$lastMessageAt ||
            $messageTimestamp->gt($lastMessageAt)
        ) {
            $conversation->last_message_at = $messageTimestamp;
        }

        if ($direction === 'inbound') {
            $lastInboundAt = $conversation->last_inbound_at;

            if (
                !$lastInboundAt ||
                $messageTimestamp->gt($lastInboundAt)
            ) {
                $conversation->last_inbound_at = $messageTimestamp;
            }
        }

        // Deliberately do not change unread_count.
        $conversation->save();

        return $message;
    });
}

}
