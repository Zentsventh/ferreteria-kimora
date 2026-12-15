<?php

declare(strict_types=1);

namespace App\Services\Chatbot;

use App\Models\Omnichannel\OmnichannelConversation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Gestiona la memoria contextual estructurada y aislada por conversación.
 *
 * Recuerda productos consultados recientemente (solo sus identificadores, nombre y
 * categoría; NUNCA congela precios ni stock como verdad absoluta, forzando siempre
 * la verificación actualizada cuando el cliente pregunta de nuevo), presupuesto
 * indicado, preferencias de marca y necesidad del proyecto.
 */
class ConversationContextService
{
    private const MAX_RECENT_PRODUCTS = 5;

    private const CACHE_TTL_SECONDS = 86400; // 24 horas como respaldo si la migración aún no corrió

    private static ?bool $hasColumnCache = null;

    /**
     * Recupera el estado estructurado aislado de una conversación.
     *
     * @return array<string, mixed>
     */
    public function get(?int $conversationId): array
    {
        if (! $conversationId) {
            return $this->emptyState();
        }

        if ($this->hasContextColumn()) {
            $conversation = OmnichannelConversation::find($conversationId);
            if ($conversation && is_array($conversation->context_memory)) {
                return array_merge($this->emptyState(), $conversation->context_memory);
            }
        }

        $cached = Cache::get($this->cacheKey($conversationId));

        return is_array($cached) ? array_merge($this->emptyState(), $cached) : $this->emptyState();
    }

    /**
     * Registra los productos consultados o recomendados en la conversación actual.
     * Guarda referencias (id, nombre, marca, categorías, url) sin fijar precios en caché.
     *
     * @param  list<array<string, mixed>>  $products
     * @param  array<string, mixed>  $appliedFilters
     */
    public function recordProductConsultation(?int $conversationId, array $products, array $appliedFilters = []): void
    {
        if (! $conversationId) {
            return;
        }

        $state = $this->get($conversationId);

        if (! empty($appliedFilters['precio_max_soles']) && is_numeric($appliedFilters['precio_max_soles'])) {
            $state['presupuesto_max_soles'] = (float) $appliedFilters['precio_max_soles'];
        }
        if (! empty($appliedFilters['marca']) && is_string($appliedFilters['marca'])) {
            $state['marca_preferida'] = trim($appliedFilters['marca']);
        }
        if (! empty($appliedFilters['categoria']) && is_string($appliedFilters['categoria'])) {
            $state['categoria_interes'] = trim($appliedFilters['categoria']);
        }
        if (! empty($appliedFilters['consulta_original']) && is_string($appliedFilters['consulta_original'])) {
            $state['ultima_busqueda'] = mb_substr(trim($appliedFilters['consulta_original']), 0, 120);
        }

        if ($products !== []) {
            $first = $products[0];
            $state['ultimo_producto'] = [
                'id' => (int) ($first['id'] ?? 0),
                'nombre' => (string) ($first['nombre'] ?? ''),
                'modelo_sku' => (string) ($first['modelo_sku'] ?? ''),
                'marca' => $first['marca'] ?? null,
                'categorias' => array_slice((array) ($first['categorias'] ?? []), 0, 2),
                'url' => (string) ($first['url'] ?? ''),
            ];

            $existing = is_array($state['productos_recientes'] ?? null) ? $state['productos_recientes'] : [];
            foreach (array_slice($products, 0, 3) as $prod) {
                $id = (int) ($prod['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $existing = array_values(array_filter($existing, fn (array $e) => (int) ($e['id'] ?? 0) !== $id));
                array_unshift($existing, [
                    'id' => $id,
                    'nombre' => (string) ($prod['nombre'] ?? ''),
                    'modelo_sku' => (string) ($prod['modelo_sku'] ?? ''),
                    'marca' => $prod['marca'] ?? null,
                    'url' => (string) ($prod['url'] ?? ''),
                ]);
            }
            $state['productos_recientes'] = array_slice($existing, 0, self::MAX_RECENT_PRODUCTS);
        }

        $state['updated_at'] = now()->toIso8601String();
        $this->save($conversationId, $state);
    }

    /**
     * Actualiza pistas comerciales detectadas en el mensaje del usuario (presupuesto, uso, intención).
     */
    public function updateFromUserMessage(?int $conversationId, string $message): void
    {
        if (! $conversationId || trim($message) === '') {
            return;
        }

        $state = $this->get($conversationId);
        $changed = false;

        if (preg_match('/\b(?:menos\s+de|hasta|maximo|presupuesto(?:\s+de)?|tengo)\s*(?:s\/\.?\s*)?(\d{2,5}(?:[.,]\d{1,2})?)\s*(?:soles|pen)?\b/iu', $message, $m)) {
            $state['presupuesto_max_soles'] = (float) str_replace(',', '.', $m[1]);
            $changed = true;
        }

        if (preg_match('/\b(?:uso\s+|trabajo\s+|para\s+)(casa|hogar|domestico|profesional|industrial|taller|obra|construccion)\b/iu', $message, $m)) {
            $state['tipo_uso'] = mb_strtolower($m[1], 'UTF-8');
            $changed = true;
        }

        if ($changed) {
            $state['updated_at'] = now()->toIso8601String();
            $this->save($conversationId, $state);
        }
    }

    /**
     * Genera un bloque compacto de contexto para inyectar en el prompt del sistema
     * sin exceder el presupuesto de tokens.
     */
    public function buildPromptSummary(?int $conversationId): string
    {
        if (! $conversationId) {
            return '';
        }

        $state = $this->get($conversationId);
        $lines = [];

        if (! empty($state['ultimo_producto']['id'])) {
            $up = $state['ultimo_producto'];
            $lines[] = sprintf(
                '- Último producto en foco: ID=%d | "%s" (SKU: %s%s). Si el cliente dice "ese producto", "cuánto está", "tiene descuento" o "algo más económico", usa este ID=%d en las herramientas para verificar su precio/descuento/alternativas EN TIEMPO REAL.',
                $up['id'],
                $up['nombre'],
                $up['modelo_sku'] ?: 'N/A',
                ! empty($up['marca']) ? ', Marca: '.$up['marca'] : '',
                $up['id']
            );
        }

        if (! empty($state['productos_recientes']) && count($state['productos_recientes']) > 1) {
            $others = array_map(
                fn (array $p) => sprintf('ID=%d (%s)', $p['id'], $p['nombre']),
                array_slice($state['productos_recientes'], 0, 4)
            );
            $lines[] = '- Productos consultados en esta sesión: '.implode('; ', $others);
        }

        if (! empty($state['presupuesto_max_soles'])) {
            $lines[] = '- Presupuesto indicado por el cliente: hasta S/ '.number_format((float) $state['presupuesto_max_soles'], 2, '.', ',');
        }

        if (! empty($state['marca_preferida'])) {
            $lines[] = '- Preferencia de marca mencionada: '.$state['marca_preferida'];
        }

        if (! empty($state['tipo_uso'])) {
            $lines[] = '- Tipo de trabajo/uso indicado: '.$state['tipo_uso'];
        }

        if ($lines === []) {
            return '';
        }

        return "<MEMORIA_CONVERSACION_ACTUAL>\n".implode("\n", $lines)."\n</MEMORIA_CONVERSACION_ACTUAL>";
    }

    /**
     * Acota el historial enviado al modelo de IA para evitar consumo excesivo de tokens
     * y latencia en cPanel, preservando el contexto reciente y resumiendo si es muy largo.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    public function boundMessageWindow(array $messages, int $maxMessages = 12): array
    {
        // Limpiar mensajes vacíos y colapsar duplicados consecutivos idénticos del mismo rol
        $normalized = [];
        foreach ($messages as $msg) {
            $role = ($msg['role'] ?? 'user') === 'user' ? 'user' : 'model';
            $text = trim((string) ($msg['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $text = mb_substr($text, 0, 1800);

            $lastIdx = count($normalized) - 1;
            if ($lastIdx >= 0 && $normalized[$lastIdx]['role'] === $role && $normalized[$lastIdx]['text'] === $text) {
                continue;
            }

            $normalized[] = ['role' => $role, 'text' => $text];
        }

        if (count($normalized) <= $maxMessages) {
            return $normalized;
        }

        return array_slice($normalized, -$maxMessages);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function save(int $conversationId, array $state): void
    {
        Cache::put($this->cacheKey($conversationId), $state, self::CACHE_TTL_SECONDS);

        if ($this->hasContextColumn()) {
            OmnichannelConversation::whereKey($conversationId)->update([
                'context_memory' => json_encode($state, JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    private function hasContextColumn(): bool
    {
        if (app()->runningUnitTests()) {
            return Schema::hasTable('omnichannel_conversations')
                && Schema::hasColumn('omnichannel_conversations', 'context_memory');
        }

        if (self::$hasColumnCache === null) {
            self::$hasColumnCache = Schema::hasTable('omnichannel_conversations')
                && Schema::hasColumn('omnichannel_conversations', 'context_memory');
        }

        return self::$hasColumnCache;
    }

    private function cacheKey(int $conversationId): string
    {
        return 'chatbot:conv_ctx:'.$conversationId;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyState(): array
    {
        return [
            'ultimo_producto' => null,
            'productos_recientes' => [],
            'presupuesto_max_soles' => null,
            'marca_preferida' => null,
            'categoria_interes' => null,
            'tipo_uso' => null,
            'ultima_busqueda' => null,
        ];
    }

    public static function resetColumnCache(): void
    {
        self::$hasColumnCache = null;
    }
}
