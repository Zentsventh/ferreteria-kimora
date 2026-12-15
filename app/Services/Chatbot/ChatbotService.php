<?php

declare(strict_types=1);

namespace App\Services\Chatbot;

use App\Services\Ai\ProviderChain;
use App\Services\Chatbot\Engine\ChatbotWorkflow;
use App\Services\Chatbot\Engine\EngineState;
use App\Services\Chatbot\Engine\Nodes\ActionNode;
use App\Services\Chatbot\Engine\Nodes\AgentNode;
use App\Services\Chatbot\Tools\BestSellingProductsTool;
use App\Services\Chatbot\Tools\OrderStatusTool;
use App\Services\Chatbot\Tools\ProductAlternativesTool;
use App\Services\Chatbot\Tools\ProductSearchTool;
use App\Services\Chatbot\Tools\StoreInfoTool;
use App\Services\Chatbot\Tools\TransferToAgentTool;
use App\Services\Chatbot\Tools\UpdateContactInfoTool;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Motor conversacional unificado de Ferretería KIMORA para los canales Web y WhatsApp.
 */
class ChatbotService
{
    public function __construct(
        private ProviderChain $providers,
        private ChatbotPromptBuilder $promptBuilder,
        private ChatbotSecurityGuard $securityGuard,
        private ConversationContextService $contextService,
        private ChatbotReplyFormatter $formatter,
    ) {}

    /**
     * Genera la respuesta en texto lista para el usuario (mantiene firma compatible con llamadas existentes).
     *
     * @param  array<int, array<string, mixed>>  $userMessages
     */
    public function getReply(
        array $userMessages,
        ?int $conversationId = null,
        ?int $contactId = null,
        bool $sandbox = false,
        string $channel = 'web',
        ?string $customInstructions = null,
        ?int $verifiedCustomerId = null
    ): string {
        $result = $this->generateReplyResult(
            $userMessages,
            $conversationId,
            $contactId,
            $sandbox,
            $channel,
            $customInstructions,
            $verifiedCustomerId
        );

        return $result['reply'];
    }

    /**
     * Ejecuta el flujo completo (seguridad, contexto, herramientas comerciales e IA) y devuelve metadatos de telemetría.
     * Nunca lanza excepciones no controladas ni devuelve cadena vacía.
     *
     * @param  array<int, array<string, mixed>>  $userMessages
     * @return array{reply: string, is_ai_generated: bool, provider: string, tokens: int, duration_ms: int}
     */
    public function generateReplyResult(
        array $userMessages,
        ?int $conversationId = null,
        ?int $contactId = null,
        bool $sandbox = false,
        string $channel = 'web',
        ?string $customInstructions = null,
        ?int $verifiedCustomerId = null
    ): array {
        $startedAt = microtime(true);

        // 1. Acotar ventana de historial y sanitizar entradas
        $maxWindow = max(4, (int) config('chatbot.max_context_messages', 12));
        $sanitizedHistory = [];
        foreach ($userMessages as $msg) {
            $role = ($msg['role'] ?? 'user') === 'user' ? 'user' : 'model';
            $cleanText = $this->securityGuard->sanitizeInput((string) ($msg['text'] ?? ''));
            if ($cleanText !== '') {
                $sanitizedHistory[] = ['role' => $role, 'text' => $cleanText];
            }
        }

        $boundedMessages = $this->contextService->boundMessageWindow($sanitizedHistory, $maxWindow);

        $lastUserMessage = '';
        foreach (array_reverse($boundedMessages) as $msg) {
            if ($msg['role'] === 'user') {
                $lastUserMessage = $msg['text'];
                break;
            }
        }

        if ($lastUserMessage === '') {
            return [
                'reply' => '¡Hola! ¿En qué herramienta o consulta de Ferretería KIMORA podemos ayudarte?',
                'is_ai_generated' => false,
                'provider' => 'local',
                'tokens' => 0,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }

        $actorKey = $channel.':'.($conversationId ?? ($contactId ?? (auth('web')->id() ?? 'guest')));
        $userTurnsCount = count(array_filter($boundedMessages, fn (array $m) => $m['role'] === 'user'));
        $isContinuationTurn = $userTurnsCount > 1 || count($boundedMessages) > 1;

        // 2. Bloqueo determinista de prompt injection / extracción de secretos
        $securityBlock = $this->securityGuard->interceptMaliciousPrompt($lastUserMessage, $actorKey);
        if ($securityBlock !== null) {
            return [
                'reply' => $securityBlock,
                'is_ai_generated' => false,
                'provider' => 'security_guard',
                'tokens' => 0,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }

        // 3. Control de cuota por usuario para evitar abuso de la API de IA
        if (! $sandbox && ! $this->securityGuard->checkRateQuota($actorKey, (int) config('chatbot.rate_limit_per_minute', 14))) {
            return [
                'reply' => 'Has enviado varios mensajes muy rápido. Por favor espera unos segundos antes de enviar tu siguiente consulta, o escríbenos al WhatsApp oficial +51 988 262 351.',
                'is_ai_generated' => false,
                'provider' => 'rate_guard',
                'tokens' => 0,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }

        // 4. Actualizar pistas contextuales (presupuesto / tipo de uso)
        if (! $sandbox && $conversationId) {
            $this->contextService->updateFromUserMessage($conversationId, $lastUserMessage);
        }

        // 5. Atajo ultrarrápido (< 2 ms, 0 tokens) para saludos/agradecimientos/despedidas puros en producción cPanel
        if (! $sandbox) {
            $fastSocial = $this->securityGuard->resolveFastSocialReply($lastUserMessage, $isContinuationTurn);
            if ($fastSocial !== null) {
                return [
                    'reply' => $this->formatter->format($fastSocial, $channel),
                    'is_ai_generated' => false,
                    'provider' => 'fast_social',
                    'tokens' => 0,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ];
            }
        }

        // 6. Verificar disponibilidad de proveedores de IA
        if (! $this->providers->configured()) {
            Log::warning('Chatbot invoked without configured AI provider keys.');

            return [
                'reply' => $this->securityGuard->buildControlledFallbackReply($lastUserMessage),
                'is_ai_generated' => false,
                'provider' => 'fallback',
                'tokens' => 0,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }

        try {
            // 7. Registrar herramientas comerciales de solo lectura + acciones controladas
            $actionNode = new ActionNode();

            $productSearchTool = new ProductSearchTool($sandbox ? null : $conversationId);
            $productAlternativesTool = new ProductAlternativesTool($sandbox ? null : $conversationId);
            $storeInfoTool = new StoreInfoTool();
            $bestSellingProductsTool = new BestSellingProductsTool();
            $orderStatusTool = new OrderStatusTool($channel === 'web' ? $verifiedCustomerId : null);
            $updateContactTool = new UpdateContactInfoTool($conversationId, $contactId);
            $transferTool = new TransferToAgentTool($conversationId, 'transferir_a_humano');
            $transferAliasTool = new TransferToAgentTool($conversationId, 'transferir_a_asesor');

            $readOnlyTools = [
                $productSearchTool,
                $productAlternativesTool,
                $storeInfoTool,
                $bestSellingProductsTool,
            ];

            foreach ($readOnlyTools as $tool) {
                $actionNode->registerTool($tool);
            }

            $exposedTools = $readOnlyTools;

            if (! $sandbox) {
                $actionNode->registerTool($orderStatusTool);
                $actionNode->registerTool($updateContactTool);
                $actionNode->registerTool($transferTool);
                $actionNode->registerTool($transferAliasTool);

                $exposedTools[] = $orderStatusTool;
                $exposedTools[] = $updateContactTool;
                $exposedTools[] = $transferTool;
            }

            $toolsSchema = array_map(fn ($tool) => [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'parameters' => $tool->getParametersSchema(),
            ], $exposedTools);

            // 8. Construir prompt de sistema protegido con contexto reciente
            $recentUserTexts = array_slice(
                array_column(array_filter($boundedMessages, fn (array $m) => $m['role'] === 'user'), 'text'),
                -3
            );
            $retrievalQuery = mb_substr(implode("\n", $recentUserTexts), 0, 1500);

            $systemPrompt = $this->promptBuilder->build(
                lastUserMessage: $retrievalQuery,
                channel: $channel,
                conversationId: $sandbox ? null : $conversationId,
                isContinuationTurn: $isContinuationTurn,
                channelCustomInstructions: $customInstructions
            );

            if ($sandbox) {
                $systemPrompt .= "\n\nMODO DE PRUEBA: solo consulta productos y conocimiento; no guardes contactos ni transfieras conversaciones.";
            }

            $agentNode = new AgentNode($this->providers, $systemPrompt, $toolsSchema);
            $initialMessages = $this->formatMessages($boundedMessages);
            $maxIterations = max(3, (int) config('chatbot.max_iterations', 5));
            $state = new EngineState($initialMessages, maxIterations: $maxIterations);

            $workflow = new ChatbotWorkflow($agentNode, $actionNode);
            $rawReply = $workflow->run($state);
            $formattedReply = $this->formatter->format($rawReply, $channel);

            if ($formattedReply === '') {
                $formattedReply = $this->securityGuard->buildControlledFallbackReply($lastUserMessage);
            }

            return [
                'reply' => $formattedReply,
                'is_ai_generated' => $state->errorMessage === null,
                'provider' => $state->lastProvider,
                'tokens' => $state->totalTokens,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        } catch (Throwable $exception) {
            Log::error('Unhandled error inside ChatbotService.', [
                'conversation_id' => $conversationId,
                'channel' => $channel,
                'exception' => $exception::class,
                'message' => $this->securityGuard->redactSecrets($exception->getMessage()),
            ]);

            return [
                'reply' => $this->securityGuard->buildControlledFallbackReply($lastUserMessage),
                'is_ai_generated' => false,
                'provider' => 'fallback',
                'tokens' => 0,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }
    }

    /**
     * Convierte mensajes al esquema de turnos alternados requerido por Gemini / Groq.
     * Fusiona mensajes consecutivos del mismo rol para evitar errores HTTP 400 INVALID_ARGUMENT.
     *
     * @param  array<int, array<string, string>>  $userMessages
     * @return array<int, array<string, mixed>>
     */
    private function formatMessages(array $userMessages): array
    {
        $formatted = [];

        foreach ($userMessages as $msg) {
            $role = ($msg['role'] ?? 'user') === 'user' ? 'user' : 'model';
            $text = trim((string) ($msg['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            // Si el primer mensaje del historial acotado era del bot, omitirlo porque Gemini exige iniciar con 'user'
            if ($formatted === [] && $role === 'model') {
                continue;
            }

            $lastIndex = count($formatted) - 1;
            if ($lastIndex >= 0 && $formatted[$lastIndex]['role'] === $role) {
                $formatted[$lastIndex]['parts'][0]['text'] .= "\n".$text;
            } else {
                $formatted[] = [
                    'role' => $role,
                    'parts' => [['text' => $text]],
                ];
            }
        }

        return $formatted;
    }
}
