<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ProviderChain
{
    public function configured(): bool
    {
        return $this->providers() !== [];
    }

    /**
     * @return array{content: array, tokens: int, provider: string}|null
     */
    public function generate(string $systemPrompt, array $contents, array $tools = [], float $temperature = 0.7, int $maxTokens = 1600, ?string $geminiModel = null): ?array
    {
        $providers = $this->providers();
        $preferredProvider = Cache::get('ai:preferred_provider');
        if (is_string($preferredProvider)) {
            usort($providers, fn (array $a, array $b) =>
                ($b['name'] === $preferredProvider ? 1 : 0) <=> ($a['name'] === $preferredProvider ? 1 : 0)
            );
        }

        // Fase 1: intenta una clave disponible por cada proveedor distinto (evita bloquearse si un proveedor entero alcanzó límite RPM).
        // Fase 2: si ningún proveedor respondió en Fase 1, intenta las claves secundarias restantes que no estén en enfriamiento.
        $attemptedProviders = [];
        $attemptedSlots = [];

        foreach ([1, 2] as $pass) {
            foreach ($providers as $provider) {
                if (isset($attemptedSlots[$provider['slot']])) {
                    continue;
                }
                if ($pass === 1 && isset($attemptedProviders[$provider['name']])) {
                    continue;
                }
                $cooldown = 'ai:quota:'.hash('sha256', $provider['name'].':'.$provider['key']);
                if (Cache::has($cooldown)) {
                    continue;
                }
                $attemptedProviders[$provider['name']] = true;
                $attemptedSlots[$provider['slot']] = true;

                $connectTimeout = max(2, (int) config('chatbot.provider_connect_timeout_seconds', 4));
                $timeout = max(5, (int) config('chatbot.provider_timeout_seconds', 15));

                try {
                    if ($provider['name'] === 'gemini') {
                        $payload = [
                            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                            'contents' => $contents,
                            'generationConfig' => ['temperature' => $temperature, 'maxOutputTokens' => $maxTokens],
                        ];
                        if ($tools !== []) {
                            $payload['tools'] = [['functionDeclarations' => array_map(
                                fn (array $tool) => $this->geminiTool($tool),
                                $tools
                            )]];
                        }
                        $model = $geminiModel ?: config('chatbot.model');
                        $response = Http::withOptions(['verify' => config('services.gemini.ca_bundle') ?: config('http.ca_bundle') ?: true])
                            ->withHeaders(['x-goog-api-key' => $provider['key']])->connectTimeout($connectTimeout)->timeout($timeout)
                            ->post(rtrim(config('omnichannel.gemini.base_url'), '/').'/'.$model.':generateContent', $payload);
                        if ($response->successful()) {
                            $content = $response->json('candidates.0.content');
                            if (is_array($content) && ! empty($content['parts'])) {
                                Cache::put('ai:preferred_provider', $provider['name'], now()->addMinutes(10));
                                return ['content' => $content, 'tokens' => (int) $response->json('usageMetadata.totalTokenCount', 0), 'provider' => 'gemini'];
                            }
                        }
                    } else {
                        $payload = [
                            'model' => config('services.groq.model'),
                            'messages' => $this->groqMessages($systemPrompt, $contents),
                            'temperature' => $temperature,
                            'max_completion_tokens' => $maxTokens,
                        ];
                        if ($tools !== []) {
                            $payload['tools'] = array_map(fn ($tool) => ['type' => 'function', 'function' => [
                                'name' => $tool['name'], 'description' => $tool['description'],
                                'parameters' => $this->groqSchema($tool['parameters']),
                            ]], $tools);
                            $payload['tool_choice'] = 'auto';
                        }
                        $response = Http::withToken($provider['key'])->connectTimeout($connectTimeout)->timeout($timeout)
                            ->post('https://api.groq.com/openai/v1/chat/completions', $payload);
                        if ($response->successful()) {
                            $message = $response->json('choices.0.message', []);
                            $parts = [];
                            if (is_string($message['content'] ?? null) && trim($message['content']) !== '') {
                                $parts[] = ['text' => $message['content']];
                            }
                            foreach ($message['tool_calls'] ?? [] as $call) {
                                $parts[] = ['functionCall' => [
                                    'id' => $call['id'] ?? null,
                                    'name' => $call['function']['name'] ?? '',
                                    'args' => json_decode($call['function']['arguments'] ?? '{}', true) ?: [],
                                ]];
                            }
                            if ($parts !== []) {
                                Cache::put('ai:preferred_provider', $provider['name'], now()->addMinutes(10));
                                return ['content' => ['role' => 'model', 'parts' => $parts],
                                    'tokens' => (int) $response->json('usage.total_tokens', 0), 'provider' => 'groq'];
                            }
                        }
                    }

                    $status = $response->status();
                    $providerError = $response->json('error.message');
                    Log::warning('AI provider failed', [
                        'provider' => $provider['name'],
                        'slot' => $provider['slot'],
                        'status' => $status,
                        'api_error' => is_string($providerError)
                            ? mb_substr(preg_replace('/(?:AIza[0-9A-Za-z_-]{20,}|gsk_[A-Za-z0-9]{20,}|sk-[A-Za-z0-9_-]{20,})/', '[REDACTED]', strip_tags($providerError)), 0, 300)
                            : null,
                    ]);
                    if ($status === 429) {
                        $seconds = max(30, min(3600, (int) ($response->header('Retry-After') ?: 60)));
                        Cache::put($cooldown, true, $seconds);
                    }
                } catch (\Throwable $e) {
                    Log::warning('AI provider connection failed', ['provider' => $provider['name'], 'slot' => $provider['slot'], 'type' => get_class($e)]);
                }
            }
        }

        return null;
    }

    private function providers(): array
    {
        $slots = [
            ['name' => 'gemini', 'slot' => 1, 'key' => config('services.gemini.key')],
            ['name' => 'gemini', 'slot' => 2, 'key' => config('services.gemini.secondary_key')],
            ['name' => 'groq', 'slot' => 3, 'key' => config('services.groq.key')],
            ['name' => 'groq', 'slot' => 4, 'key' => config('services.groq.secondary_key')],
        ];

        return array_values(array_filter($slots, fn ($slot) => is_string($slot['key']) && trim($slot['key']) !== ''));
    }

    private function groqMessages(string $systemPrompt, array $contents): array
    {
        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        foreach ($contents as $content) {
            $role = ($content['role'] ?? 'user') === 'model' ? 'assistant' : 'user';
            $text = [];
            $calls = [];
            $results = [];
            foreach ($content['parts'] ?? [] as $part) {
                if (isset($part['text'])) {
                    $text[] = $part['text'];
                }
                if (isset($part['functionCall'])) {
                    $call = $part['functionCall'];
                    $calls[] = ['id' => $call['id'] ?? 'call_'.count($calls), 'type' => 'function',
                        'function' => ['name' => $call['name'], 'arguments' => json_encode($call['args'] ?? [])]];
                }
                if (isset($part['functionResponse'])) {
                    $results[] = $part['functionResponse'];
                }
            }
            if ($calls !== []) {
                $messages[] = ['role' => 'assistant', 'content' => implode("\n", $text) ?: null, 'tool_calls' => $calls];
            } elseif ($text !== []) {
                $messages[] = ['role' => $role, 'content' => implode("\n", $text)];
            }
            foreach ($results as $index => $result) {
                $messages[] = ['role' => 'tool', 'tool_call_id' => $result['id'] ?? 'call_'.$index,
                    'content' => is_string($result['response']['result'] ?? null)
                        ? $result['response']['result'] : json_encode($result['response']['result'] ?? null)];
            }
        }

        return $messages;
    }

    private function geminiTool(array $tool): array
    {
        if (isset($tool['parameters']['properties']) && $tool['parameters']['properties'] === []) {
            $tool['parameters']['properties'] = new \stdClass;
        }

        return $tool;
    }

    private function groqSchema(array $schema): array
    {
        $schema['type'] = strtolower($schema['type'] ?? 'object');
        if (empty($schema['properties'])) {
            $schema['properties'] = new \stdClass;

            return $schema;
        }

        foreach ($schema['properties'] as &$property) {
            $property['type'] = strtolower($property['type'] ?? 'string');
        }
        unset($property);

        return $schema;
    }
}
