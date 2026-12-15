<?php

namespace App\Jobs\Omnichannel;

use App\Events\Omnichannel\ConversationUpdated;
use App\Events\Omnichannel\NewMessageReceived;
use App\Models\Omnichannel\OmnichannelConversation;
use App\Models\Omnichannel\OmnichannelMessage;
use App\Services\Chatbot\ChatbotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWebChatbotMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120; // Allow 2 minutes for Gemini

    public function __construct(
        public int $conversationId,
        public int $contactId,
        public array $messagesHistory,
        public ?int $inboundMessageId = null,
        public ?int $verifiedCustomerId = null
    ) {}

    public function handle(ChatbotService $chatbotService): void
    {
        $conversation = OmnichannelConversation::find($this->conversationId);

        if (! $conversation || $conversation->is_bot_paused) {
            return; // If bot was paused in the meantime, abort.
        }

        if ($this->inboundMessageId && OmnichannelMessage::where('conversation_id', $this->conversationId)
            ->where('direction', 'outbound')
            ->where('metadata->inbound_message_id', $this->inboundMessageId)
            ->exists()) {
            return;
        }

        $history = OmnichannelMessage::where('conversation_id', $this->conversationId)
            ->where('is_internal_note', false)
            ->when($this->inboundMessageId, fn ($query) => $query->where('id', '<=', $this->inboundMessageId))
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reverse()
            ->map(fn ($message) => [
                'role' => $message->direction === 'inbound' ? 'user' : 'bot',
                'text' => $message->content,
            ])
            ->values()
            ->all();

        try {
            $verifiedCustomerId = (int) $conversation->contact_id === $this->contactId
                && $this->verifiedCustomerId !== null
                && (int) $conversation->contact?->usuario_id === $this->verifiedCustomerId
                ? $this->verifiedCustomerId : null;
            $reply = trim($chatbotService->getReply($history, $this->conversationId, $this->contactId, verifiedCustomerId: $verifiedCustomerId));
            $isAiGenerated = true;
        } catch (Throwable $exception) {
            // Keep provider credentials and raw errors out of logs and customer messages.
            Log::error('No se pudo generar la respuesta del chatbot.', [
                'conversation_id' => $this->conversationId,
                'exception' => $exception::class,
            ]);

            $reply = 'Disculpa, ahora mismo no puedo consultar esa información. Inténtalo nuevamente en unos minutos o solicita ayuda a un asesor.';
            $isAiGenerated = false;
        }

        if ($reply === '') {
            $reply = 'Disculpa, no pude preparar una respuesta. Inténtalo nuevamente o solicita ayuda a un asesor.';
            $isAiGenerated = false;
        }

        $outboundMessage = DB::transaction(function () use ($conversation, $reply, $isAiGenerated) {
            OmnichannelConversation::whereKey($this->conversationId)->lockForUpdate()->firstOrFail();
            if ($this->inboundMessageId && OmnichannelMessage::where('conversation_id', $this->conversationId)
                ->where('direction', 'outbound')->where('metadata->inbound_message_id', $this->inboundMessageId)->exists()) {
                return null;
            }
            $message = OmnichannelMessage::create([
                'conversation_id' => $this->conversationId,
                'contact_id' => $this->contactId,
                'channel' => 'web',
                'direction' => 'outbound',
                'message_type' => 'text',
                'content' => $reply,
                'status' => 'sent',
                'is_ai_generated' => $isAiGenerated,
                'metadata' => $this->inboundMessageId ? ['inbound_message_id' => $this->inboundMessageId] : null,
            ]);

            $conversation->update([
                'last_message_preview' => mb_substr($reply, 0, 50),
                'last_message_at' => now(),
                'message_count' => DB::raw('message_count + 1'),
            ]);

            return $message;
        });

        if (! $outboundMessage) {
            return;
        }

        // Polling is the fallback, so a realtime transport failure must not lose the reply.
        try {
            broadcast(new NewMessageReceived($outboundMessage))->toOthers();
            broadcast(new ConversationUpdated($conversation->refresh()))->toOthers();
        } catch (Throwable $exception) {
            Log::warning('Respuesta del chatbot guardada; no se pudo emitir el evento en tiempo real.', [
                'conversation_id' => $this->conversationId,
                'exception' => $exception::class,
            ]);
        }
    }
}
