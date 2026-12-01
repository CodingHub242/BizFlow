<?php

namespace App\Services\Engage;

use App\Models\EngageWhatsAppSyncChunk;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class EngageWhatsAppHistoryImportService
{
    public function __construct(
        protected EngageContactService $contactService,
        protected EngageConversationService $conversationService
    ) {}

    /**
     * Process one persisted WhatsApp history chunk.
     *
     * This method does not dispatch jobs, send messages to Meta,
     * or trigger BeezBud.
     */
    public function processChunk(
        EngageWhatsAppSyncChunk $chunk
    ): array {
        $chunk->loadMissing('sync.number');

        $sync = $chunk->sync;
        $whatsappNumber = $sync?->number;

        if (!$sync || !$whatsappNumber) {
            throw new InvalidArgumentException(
                'History chunk has no associated sync or WhatsApp number.'
            );
        }

        if (
            (int) $sync->tenant_id !== (int) $whatsappNumber->tenant_id
        ) {
            throw new InvalidArgumentException(
                'WhatsApp sync tenant does not match its number.'
            );
        }

        if (
            (int) $chunk->whatsapp_sync_id !== (int) $sync->id
        ) {
            throw new InvalidArgumentException(
                'Invalid WhatsApp history chunk relationship.'
            );
        }

        $payload = $chunk->payload;

        if (!is_array($payload)) {
            throw new InvalidArgumentException(
                'Stored WhatsApp history payload is invalid.'
            );
        }

        $threads = $payload['threads'] ?? null;

        if (!is_array($threads)) {
            throw new InvalidArgumentException(
                'WhatsApp history chunk does not contain valid threads.'
            );
        }

        $businessPhone = $this->normalizePhone(
            $whatsappNumber->display_phone_number
        );

        $result = [
            'threads_processed' => 0,
            'messages_processed' => 0,
            'messages_skipped' => 0,
        ];

        foreach ($threads as $thread) {
            $customerPhone = $thread['id'] ?? null;
            $messages = $thread['messages'] ?? null;

            if (
                !is_string($customerPhone) ||
                trim($customerPhone) === '' ||
                !is_array($messages)
            ) {
                $result['messages_skipped'] += is_array($messages)
                    ? count($messages)
                    : 1;

                Log::warning(
                    'Invalid WhatsApp history thread skipped.',
                    [
                        'sync_id' => $sync->id,
                        'chunk_id' => $chunk->id,
                    ]
                );

                continue;
            }

            $contact = null;

            foreach ($messages as $message) {
                if (!is_array($message)) {
                    $result['messages_skipped']++;
                    continue;
                }

                $messageId = $message['id'] ?? null;
                $timestamp = $message['timestamp'] ?? null;

                if (
                    !is_string($messageId) ||
                    trim($messageId) === '' ||
                    !is_numeric($timestamp)
                ) {
                    $result['messages_skipped']++;

                    Log::warning(
                        'WhatsApp history message missing ID or timestamp.',
                        [
                            'sync_id' => $sync->id,
                            'chunk_id' => $chunk->id,
                        ]
                    );

                    continue;
                }

                try {
                    $messageTimestamp = Carbon::createFromTimestamp(
                        (int) $timestamp
                    );

                    $direction = $this->resolveDirection(
                        $message,
                        $customerPhone,
                        $businessPhone
                    );

                    if (!$contact) {
                        $contact = $this->contactService
                            ->resolveHistoricalContact(
                                (int) $sync->tenant_id,
                                $customerPhone,
                                null,
                                $messageTimestamp
                            );
                    } else {
                        // Update the contact's historical activity range
                        // for every message, not just the first one.
                        $contact = $this->contactService
                            ->resolveHistoricalContact(
                                (int) $sync->tenant_id,
                                $customerPhone,
                                null,
                                $messageTimestamp
                            );
                    }

                    $content = $this->extractMessageContent($message);

                    $status = $this->mapHistoricalStatus(
                        $message['history_context']['status'] ?? null,
                        $direction
                    );

                    $this->conversationService->importHistoricalMessage(
                        (int) $sync->tenant_id,
                        $contact,
                        [
                            'whatsapp_number_id' => $whatsappNumber->id,
                            'provider_message_id' => $messageId,
                            'direction' => $direction,
                            'timestamp' => $messageTimestamp,
                            'message_type' => $content['message_type'],
                            'body' => $content['body'],
                            'media' => $content['media'],
                            'status' => $status,
                            'metadata' => [
                                'history_phase' => $chunk->phase,
                                'history_chunk_order' => $chunk->chunk_order,
                                'history_progress' => $chunk->progress,
                                'history_context' => $message['history_context'] ?? null,
                            ],
                        ]
                    );

                    $result['messages_processed']++;

                } catch (\Throwable $exception) {
                    Log::error(
                        'WhatsApp historical message import failed.',
                        [
                            'sync_id' => $sync->id,
                            'chunk_id' => $chunk->id,
                            'message_id' => $messageId,
                            'exception' => $exception->getMessage(),
                        ]
                    );

                    throw $exception;
                }
            }

            $result['threads_processed']++;
        }

        return $result;
    }

    /**
     * Determine whether the message was sent by the business or customer.
     */
    protected function resolveDirection(
        array $message,
        string $customerPhone,
        ?string $businessPhone
    ): string {
        $from = $this->normalizePhone($message['from'] ?? '');
        $to = $this->normalizePhone($message['to'] ?? '');

        $customer = $this->normalizePhone($customerPhone);

        if (!$from || !$customer) {
            throw new InvalidArgumentException(
                'Cannot determine WhatsApp history message direction.'
            );
        }

        if (
            ($businessPhone && $from === $businessPhone) ||
            ($to && $to === $customer)
        ) {
            return 'outbound';
        }

        if ($from === $customer) {
            return 'inbound';
        }

        throw new InvalidArgumentException(
            'WhatsApp history message sender does not match its thread.'
        );
    }

    /**
     * Extract text and media information from a historical message.
     */
    protected function extractMessageContent(array $message): array
    {
        $type = $message['type'] ?? 'unknown';

        if ($type === 'media_placeholder') {
            return [
                'message_type' => 'media_placeholder',
                'body' => null,
                'media' => [
                    'placeholder' => true,
                    'availability' => 'not_available',
                    'source' => 'whatsapp_coexistence_history',
                ],
            ];
        }

        $body = null;
        $media = null;

        if ($type === 'text') {
            $body = $message['text']['body'] ?? null;

        } elseif (in_array($type, [
            'image',
            'video',
            'document',
            'audio',
            'sticker',
        ], true)) {
            $media = $message[$type] ?? null;
            $body = $media['caption'] ?? null;

        } elseif ($type === 'button') {
            $body = $message['button']['text'] ?? null;

        } elseif ($type === 'interactive') {
            $body = $message['interactive']['button_reply']['title']
                ?? $message['interactive']['list_reply']['title']
                ?? null;

        } else {
            // Preserve unknown message content instead of silently
            // discarding a historical message.
            $media = [
                'unsupported_type' => $type,
                'payload' => $message[$type] ?? null,
            ];
        }

        if ($body === null && $media === null) {
            $media = [
                'unsupported_type' => $type,
                'payload' => $message[$type] ?? null,
            ];
        }

        return [
            'message_type' => $type,
            'body' => $body,
            'media' => $media,
        ];
    }

    /**
     * Map Meta history status values to Engage message statuses.
     */
    protected function mapHistoricalStatus(
        ?string $status,
        string $direction
    ): string {
        return match (strtoupper((string) $status)) {
            'READ', 'PLAYED' => 'read',
            'DELIVERED' => 'delivered',
            'SENT' => 'sent',
            'ERROR' => 'failed',
            'PENDING' => $direction === 'outbound'
                ? 'sent'
                : 'received',
            default => $direction === 'outbound'
                ? 'sent'
                : 'received',
        };
    }

    /**
     * Normalize a phone number for sender comparison.
     */
    protected function normalizePhone(?string $phone): ?string
    {
        if (!is_string($phone) || trim($phone) === '') {
            return null;
        }

        return preg_replace('/\D+/', '', $phone);
    }
}
