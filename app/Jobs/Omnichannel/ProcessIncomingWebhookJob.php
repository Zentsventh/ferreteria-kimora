<?php

declare(strict_types=1);

namespace App\Jobs\Omnichannel;

use App\Events\Omnichannel\ConversationUpdated;
use App\Events\Omnichannel\MessageStatusUpdated;
use App\Events\Omnichannel\NewMessageReceived;
use App\Models\Omnichannel\ChatbotConfig;
use App\Models\Omnichannel\OmnichannelContact;
use App\Models\Omnichannel\OmnichannelConversation;
use App\Models\Omnichannel\OmnichannelMessage;
use App\Services\Features\FeatureFlags;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessIncomingWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public array $change;

    public function __construct(array $change)
    {
        $this->change = $change;
    }

    public function handle(): void
    {
        if (! app(FeatureFlags::class)->active('whatsapp_business')) {
            return;
        }

        if (($this->change['field'] ?? '') !== 'messages') {
            return;
        }

        $value = $this->change['value'] ?? [];
        $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

        if (isset($value['messages'])) {
            foreach ($value['messages'] as $message) {
                $this->processIncomingMessage($message, $value, $phoneNumberId);
            }
        }

        if (isset($value['statuses'])) {
            foreach ($value['statuses'] as $status) {
                $this->processStatusUpdate($status);
            }
        }
    }

    protected function processIncomingMessage(array $message, array $value, ?string $phoneNumberId): void
    {
        $from = $message['from'] ?? null;
        $messageId = $message['id'] ?? null;
        if (! is_string($from) || ! preg_match('/^\d{6,20}$/', $from) || ! is_string($messageId) || $messageId === '') {
            Log::warning('WhatsApp message rejected: missing valid sender or identifier.');

            return;
        }
        DB::table('omnichannel_contact_locks')->insertOrIgnore(['phone_number' => $from]);
        DB::transaction(function () use ($from, $messageId, $message, $value, $phoneNumberId) {
            DB::table('omnichannel_contact_locks')->where('phone_number', $from)->lockForUpdate()->first();
            if (OmnichannelMessage::where('channel', 'whatsapp')->where('direction', 'inbound')->where('external_message_id', $messageId)->exists()) {
                return;
            }
            $this->persistIncomingMessage($message, $value, $phoneNumberId);
        });
    }

    protected function persistIncomingMessage(array $message, array $value, ?string $phoneNumberId): void
    {
        $from = $message['from'] ?? null;
        $messageId = $message['id'] ?? null;
        $type = $message['type'] ?? 'unknown';
        $contactName = $value['contacts'][0]['profile']['name'] ?? 'Sin nombre';
        $content = $this->extractContent($message, $type);

        $mediaId = null;

        // Descargar media asíncronamente
        $mediaMimeType = null;
        $mediaFileSize = null;

        if (in_array($type, ['image', 'audio', 'document', 'video', 'sticker'])) {
            $mediaObject = $message[$type] ?? [];
            $mediaId = $mediaObject['id'] ?? null;
            $mediaMimeType = $mediaObject['mime_type'] ?? null;
            $mediaFileSize = $mediaObject['file_size'] ?? null;

        }

        // Buscar o crear contacto
        $contact = OmnichannelContact::firstOrCreate(
            ['phone_number' => $from],
            ['name' => $contactName, 'first_interaction_at' => now()]
        );
        $contact->update(['last_interaction_at' => now()]);

        // Buscar o crear conversación
        $conversation = OmnichannelConversation::firstOrCreate(
            ['contact_id' => $contact->id, 'channel' => 'whatsapp'],
            ['status' => 'bot_active', 'priority' => 'normal', 'message_count' => 0, 'unread_count' => 0]
        );

        // Guardar mensaje
        $inboundMessage = OmnichannelMessage::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'channel' => 'whatsapp',
            'direction' => 'inbound',
            'message_type' => in_array($type, ['text', 'image', 'audio', 'video', 'document', 'sticker', 'location', 'interactive', 'reaction'], true)
                ? $type : ($type === 'contacts' ? 'contact' : 'unsupported'),
            'content' => $content,
            'media_url' => null,
            'media_mime_type' => $mediaMimeType,
            'media_file_size' => $mediaFileSize,
            'external_message_id' => $messageId,
            'metadata' => ['phone_number_id' => $phoneNumberId, 'media_id' => $mediaId],
            'status' => 'delivered',
        ]);

        $conversation->update([
            'last_message_at' => now(),
            'last_message_preview' => mb_substr($content ?? '', 0, 50),
            'unread_count' => DB::raw('unread_count + 1'),
            'message_count' => DB::raw('message_count + 1'),
        ]);
        $conversation->refresh();

        // Broadcast en tiempo real al panel
        if ($mediaId) {
            ProcessWhatsAppMediaJob::dispatch($inboundMessage->id, $mediaId, $inboundMessage->media_mime_type ?? 'application/octet-stream')
                ->onConnection('database')->onQueue('default');
        }
        DB::afterCommit(function () use ($inboundMessage, $conversation) {
            try {
                broadcast(new NewMessageReceived($inboundMessage))->toOthers();
                broadcast(new ConversationUpdated($conversation))->toOthers();
            } catch (\Throwable $exception) {
                Log::warning('WhatsApp realtime unavailable; inbox polling will refresh messages.', ['type' => get_class($exception)]);
            }
        });

        // Respuesta automática del bot
        if ($conversation->status === 'bot_active' && $from && $type === 'text') {
            $settings = ChatbotConfig::first();
            if ($settings && $settings->is_bot_active) {
                ProcessWhatsAppMessageJob::dispatch($inboundMessage->id)->onConnection('database')->onQueue('default')->afterCommit();
            }
        }
    }

    protected function extractContent(array $message, string $type): ?string
    {
        return match ($type) {
            'text' => $message['text']['body'] ?? null,
            'image' => $message['image']['caption'] ?? '[Imagen]',
            'video' => $message['video']['caption'] ?? '[Video]',
            'audio' => '[Audio]',
            'document' => $message['document']['filename'] ?? '[Documento]',
            'sticker' => '[Sticker]',
            'location' => sprintf('[Ubicación: %s, %s]', $message['location']['latitude'] ?? '?', $message['location']['longitude'] ?? '?'),
            'contacts' => '[Contacto compartido]',
            'reaction' => $message['reaction']['emoji'] ?? '[Reacción]',
            'interactive' => $message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? '[Interactivo]',
            'button' => $message['button']['text'] ?? '[Botón]',
            default => "[Tipo no soportado: {$type}]",
        };
    }

    protected function processStatusUpdate(array $status): void
    {
        $messageId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null; // 'sent', 'delivered', 'read', 'failed'

        if (! $messageId || ! $newStatus) {
            return;
        }

        $msg = OmnichannelMessage::where('external_message_id', $messageId)->first();
        if ($msg) {
            $msg->update(['status' => $newStatus]);
            try {
                broadcast(new MessageStatusUpdated($msg))->toOthers();
            } catch (\Throwable $exception) {
                Log::warning('WhatsApp status realtime unavailable', ['type' => get_class($exception)]);
            }
        }
    }
}
