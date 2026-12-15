<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Tools;

use App\Events\Omnichannel\ConversationUpdated;
use App\Models\Omnichannel\OmnichannelConversation;
use App\Models\Omnichannel\OmnichannelMessage;
use App\Services\Omnichannel\TicketAssignmentService;
use App\Services\Storefront\CommercePolicy;
use Illuminate\Support\Facades\Log;

class TransferToAgentTool implements ToolInterface
{
    public function __construct(
        private ?int $conversationId = null,
        private string $toolName = 'transferir_a_humano',
    ) {}

    public function getName(): string
    {
        return $this->toolName;
    }

    public function getDescription(): string
    {
        return 'Gestiona la derivación a un asesor humano cuando el cliente lo solicita expresamente, presenta un reclamo complejo, problemas con pagos, solicitudes de devolución/garantía o consultas técnicas especializadas no disponibles en catálogo. Informa siempre con honestidad si hay un asesor en línea o brinda los canales oficiales.';
    }

    public function getParametersSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'reason' => [
                    'type' => 'STRING',
                    'description' => 'Motivo concreto por el cual se requiere atención humana (ej. "Reclamo de pedido", "Problema con pago", "Solicitud expresa de asesor").',
                ],
            ],
            'required' => ['reason'],
        ];
    }

    public function execute(array $arguments): array
    {
        $identity = CommercePolicy::corporateIdentity();
        $whatsapp = $identity['telefono_contacto'] ?: 'no configurado';
        $email = $identity['email_contacto'] ?: 'no configurado';
        $hours = $identity['contact_hours'] ?: 'no configurado';
        $reason = trim((string) ($arguments['reason'] ?? 'Solicitud de asesor humano'));

        $officialChannels = [
            'whatsapp_oficial' => $whatsapp,
            'correo_atencion' => $email,
            'horario_atencion' => $hours,
        ];

        if (! $this->conversationId) {
            return [
                'transferencia_en_vivo' => false,
                'asesor_conectado_ahora' => false,
                'canales_oficiales' => $officialChannels,
                'instruccion_respuesta' => "NO afirmes haber transferido la conversación en vivo. Comparte amablemente los canales oficiales directos de atención humana: WhatsApp {$whatsapp} y correo {$email} ({$hours}).",
            ];
        }

        $conversation = OmnichannelConversation::find($this->conversationId);
        if (! $conversation) {
            return [
                'transferencia_en_vivo' => false,
                'asesor_conectado_ahora' => false,
                'canales_oficiales' => $officialChannels,
                'instruccion_respuesta' => "NO afirmes haber transferido el chat. Proporciona los canales oficiales: WhatsApp {$whatsapp} y correo {$email}.",
            ];
        }

        try {
            app(TicketAssignmentService::class)->handoffToHuman($conversation);
            $conversation->refresh();
        } catch (\Throwable $e) {
            Log::warning('Handoff assignment lock unavailable; falling back to channel guidance.', [
                'conversation_id' => $this->conversationId,
                'exception' => get_class($e),
            ]);
            return [
                'transferencia_en_vivo' => false,
                'solicitud_registrada' => false,
                'canales_oficiales' => $officialChannels,
                'instruccion_respuesta' => 'No afirmes haber registrado o transferido la solicitud. Ofrece los canales de contacto configurados.',
            ];
        }

        // Registrar nota interna de contexto para el equipo de soporte
        try {
            OmnichannelMessage::create([
                'conversation_id' => $conversation->id,
                'contact_id' => $conversation->contact_id,
                'channel' => $conversation->channel,
                'direction' => 'outbound',
                'message_type' => 'text',
                'content' => "Solicitud de atención humana registrada. Motivo: {$reason}",
                'is_internal_note' => true,
                'status' => 'sent',
            ]);
        } catch (\Throwable) {
            // Continuar aunque falle la nota interna
        }

        // Caso A: Sí hay un asesor conectado y fue asignado en tiempo real
        if ($conversation->status === 'human_active' && $conversation->assigned_user_id !== null) {
            try {
                broadcast(new ConversationUpdated($conversation))->toOthers();
            } catch (\Throwable) {
                // El panel usa polling si Reverb no está activo
            }

            return [
                'transferencia_en_vivo' => true,
                'asesor_conectado_ahora' => true,
                'canales_oficiales' => $officialChannels,
                'instruccion_respuesta' => "Se asignó la conversación a un asesor humano en línea. Infórmale al cliente con cordialidad que un asesor de Ferretería KIMORA atenderá su consulta en breve por este medio, y compártele también el WhatsApp oficial {$whatsapp} como canal directo.",
            ];
        }

        // Mantener el estado waiting para que la cola pueda asignar la conversación.
        $subjectPrefix = 'Requiere asesor: '.mb_substr($reason, 0, 80);
        $conversation->update([
            'priority' => in_array($conversation->priority, ['high', 'urgent'], true) ? $conversation->priority : 'high',
            'subject' => mb_substr($subjectPrefix, 0, 250),
        ]);

        try {
            broadcast(new ConversationUpdated($conversation->refresh()))->toOthers();
        } catch (\Throwable) {
            // Ignorar si Reverb está apagado
        }

        return [
            'transferencia_en_vivo' => false,
            'asesor_conectado_ahora' => false,
            'solicitud_registrada' => true,
            'canales_oficiales' => $officialChannels,
            'instruccion_respuesta' => "En este momento no hay un asesor conectado en vivo en este panel, por lo que NO debes afirmar que has transferido la conversación en tiempo real. Informa con total honestidad que dejaste registrada su solicitud prioritaria y bríndale atención inmediata a través de nuestros canales oficiales directos: WhatsApp {$whatsapp} o correo {$email} (horario: {$hours}).",
        ];
    }
}
