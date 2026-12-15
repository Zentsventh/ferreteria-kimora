<?php

declare(strict_types=1);

namespace App\Jobs\Omnichannel;

use App\Models\Omnichannel\ChatbotConfig;
use App\Models\Omnichannel\OmnichannelConversation;
use App\Models\Omnichannel\OmnichannelMessage;
use App\Services\Chatbot\ChatbotService;
use App\Services\Omnichannel\WhatsAppService;
use App\Services\Features\FeatureFlags;
use App\Events\Omnichannel\NewMessageReceived;
use App\Events\Omnichannel\ConversationUpdated;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 90;

    public function __construct(
        protected int $messageId
    ) {}

    public function handle(ChatbotService $chatbotService, WhatsAppService $whatsapp): void
    {
        if (! app(FeatureFlags::class)->active('whatsapp_business')) {
            return;
        }

        $inboundMessage = OmnichannelMessage::with('conversation.contact')->find($this->messageId);
        if (! $inboundMessage) {
            return;
        }

        $conversation = $inboundMessage->conversation;
        if (! $conversation || $conversation->status !== 'bot_active') {
            return;
        }

        $settings = ChatbotConfig::first();
        if (! $settings || ! $settings->is_bot_active) {
            return;
        }

        if (OmnichannelMessage::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('metadata->inbound_message_id', $inboundMessage->id)
            ->exists()) {
            return;
        }

        $history = OmnichannelMessage::where('conversation_id', $conversation->id)
            ->where('is_internal_note', false)
            ->where('id', '<=', $inboundMessage->id)
            ->orderBy('id', 'desc')
            ->limit(max(4, (int) $settings->max_context_messages))
            ->get()
            ->reverse()
            ->map(fn ($msg) => [
                'role' => $msg->direction === 'inbound' ? 'user' : 'model',
                'text' => $msg->content ?? '[Media]',
            ])
            ->values()
            ->toArray();

        $result = $chatbotService->generateReplyResult(
            $history,
            $conversation->id,
            $conversation->contact_id,
            false,
            'whatsapp',
            $settings->custom_instructions
        );

        $botText = $this->formatForWhatsApp((string) ($result['reply'] ?? ''));
        $this->sendBotReply(
            $conversation,
            $inboundMessage,
            $botText,
            $whatsapp,
            (int) ($result['tokens'] ?? 0),
            (int) ($result['duration_ms'] ?? 0),
            (string) ($result['provider'] ?? 'chatbot'),
            (bool) ($result['is_ai_generated'] ?? false)
        );
    }

    private function formatForWhatsApp(string $text): string
    {
        $clean = preg_replace('/^#{1,6}\s+/m', '', $text) ?? $text;
        $clean = preg_replace('/\*\*(.+?)\*\*/s', '*$1*', $clean) ?? $clean;

        return trim($clean);
    }

    private function sendBotReply(
        OmnichannelConversation $conversation,
        OmnichannelMessage $inboundMessage,
        string $text,
        WhatsAppService $whatsapp,
        int $tokens,
        int $durationMs,
        string $provider,
        bool $isAiGenerated
    ): void {
        // 1. Guardar en BD
        $botMessage = DB::transaction(function () use ($conversation, $inboundMessage, $text, $provider, $tokens, $durationMs, $isAiGenerated) {
            OmnichannelConversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            if (OmnichannelMessage::where('conversation_id', $conversation->id)->where('direction', 'outbound')
                ->where('metadata->inbound_message_id', $inboundMessage->id)->exists()) {
                return null;
            }

            return OmnichannelMessage::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'channel' => 'whatsapp',
            'direction' => 'outbound',
            'message_type' => 'text',
            'content' => $text,
            'is_ai_generated' => $isAiGenerated,
            'ai_engine_used' => $provider,
            'ai_tokens_used' => $tokens,
            'ai_response_time_ms' => $durationMs,
            'status' => 'queued',
            'metadata' => ['inbound_message_id' => $inboundMessage->id],
            ]);
        });
        if (! $botMessage) {
            return;
        }

        // 2. Enviar por WhatsApp
        $phoneNumber = $conversation->contact->phone_number ?? null;
        try {
            if (! $phoneNumber) {
                throw new \RuntimeException('El contacto no tiene un número de WhatsApp válido.');
            }

            $result = $whatsapp->sendTextMessage($phoneNumber, $text);
            $externalMessageId = $result['data']['messages'][0]['id'] ?? null;

            if (($result['success'] ?? false) && is_string($externalMessageId) && $externalMessageId !== '') {
                $botMessage->update([
                    'external_message_id' => $externalMessageId,
                    'status' => 'sent',
                ]);
            } else {
                $statusCode = (int) ($result['status_code'] ?? 0);
                Log::error('BOT_REPLY_SEND_REJECTED', ['status_code' => $statusCode]);
                $botMessage->update([
                    'status' => 'failed',
                    'error_message' => $statusCode > 0
                        ? "WhatsApp rechazó el envío (HTTP {$statusCode})."
                        : 'WhatsApp no confirmó el envío del mensaje.',
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('BOT_REPLY_SEND_ERROR', ['type' => get_class($e)]);
            $botMessage->update([
                'status' => 'failed',
                'error_message' => 'No se pudo enviar la respuesta por WhatsApp.',
            ]);
        }

        // 3. Actualizar conversación
        $conversation->update([
            'last_message_preview' => substr($text, 0, 50),
            'last_message_at' => now(),
            'message_count' => DB::raw('message_count + 1'),
        ]);

        // 4. Broadcast al panel
        try {
            broadcast(new NewMessageReceived($botMessage))->toOthers();
            broadcast(new ConversationUpdated($conversation->refresh()))->toOthers();
        } catch (\Throwable $e) {
            Log::warning('WhatsApp realtime unavailable after reply', ['type' => get_class($e)]);
        }
    }
}
