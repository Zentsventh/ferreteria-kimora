<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Engine\Nodes;

use App\Services\Ai\ProviderChain;
use App\Services\Chatbot\ChatbotSecurityGuard;
use App\Services\Chatbot\ChatbotSettings;
use App\Services\Chatbot\Engine\EngineState;

class AgentNode
{
    public function __construct(
        private ProviderChain $providers,
        private string $systemPrompt,
        private array $toolsSchema,
    ) {}

    public function execute(EngineState $state, bool $allowTools = true): void
    {
        $settings = app(ChatbotSettings::class)->get();
        $result = $this->providers->generate(
            $this->systemPrompt,
            $state->messages,
            $allowTools ? $this->toolsSchema : [],
            (float) $settings['temperature'],
            (int) $settings['max_output_tokens'],
            $settings['model']
        );

        if ($result === null) {
            $state->errorMessage = app(ChatbotSecurityGuard::class)->buildControlledFallbackReply();

            return;
        }

        $state->totalTokens += (int) ($result['tokens'] ?? 0);
        $state->lastProvider = (string) ($result['provider'] ?? 'gemini');

        $content = $result['content'];
        $parts = is_array($content['parts'] ?? null) ? $content['parts'] : [];
        $calls = $allowTools
            ? array_values(array_filter(array_column($parts, 'functionCall')))
            : [];

        if ($calls !== []) {
            $state->addMessage($content);
            $state->pendingToolCalls = $calls;
            $state->pendingToolCall = $calls[0];

            return;
        }

        $text = implode("\n", array_map(
            fn ($part) => empty($part['thought']) ? ($part['text'] ?? '') : '',
            $parts
        ));

        $state->finalResponse = trim($text) ?: null;
        if ($state->finalResponse === null) {
            $state->errorMessage = app(ChatbotSecurityGuard::class)->buildControlledFallbackReply();
        }
    }
}
