<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Engine;

use App\Services\Chatbot\ChatbotSecurityGuard;
use App\Services\Chatbot\Engine\Nodes\ActionNode;
use App\Services\Chatbot\Engine\Nodes\AgentNode;

class ChatbotWorkflow
{
    public function __construct(
        private AgentNode $agentNode,
        private ActionNode $actionNode,
    ) {}

    public function run(EngineState $state): string
    {
        while ($state->iteration < $state->maxIterations) {
            $state->iteration++;

            // En la última iteración permitida, desactivar nuevas llamadas a herramientas para sintetizar respuesta final con los datos ya reunidos
            $allowTools = $state->iteration < $state->maxIterations;
            $this->agentNode->execute($state, $allowTools);

            if ($state->errorMessage) {
                return $state->errorMessage;
            }

            if ($state->pendingToolCall) {
                $this->actionNode->execute($state);
                continue;
            }

            if ($state->finalResponse) {
                return $state->finalResponse;
            }
        }

        return app(ChatbotSecurityGuard::class)->buildControlledFallbackReply();
    }
}
