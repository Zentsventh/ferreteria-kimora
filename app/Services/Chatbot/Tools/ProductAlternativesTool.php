<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Tools;

use App\Services\Catalog\CommercialProductDataService;
use App\Services\Chatbot\ConversationContextService;

class ProductAlternativesTool implements ToolInterface
{
    public function __construct(
        private ?int $conversationId = null,
    ) {}

    public function getName(): string
    {
        return 'consultar_detalle_alternativas_producto';
    }

    public function getDescription(): string
    {
        return 'Consulta en tiempo real el precio vigente, descuento activo, stock, especificaciones técnicas, alternativas más económicas reales, comparación con otro modelo y accesorios compatibles de un producto específico (por ID, slug, SKU o nombre). Úsala cuando pregunten "cuánto está", "ese producto tiene descuento", "tienes algo más económico", "qué accesorios le sirven" o pidan comparar dos herramientas.';
    }

    public function getParametersSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'producto_id' => [
                    'type' => 'INTEGER',
                    'description' => 'ID numérico del producto en foco (si aparece en la memoria de la conversación o en resultados previos).',
                ],
                'identificador' => [
                    'type' => 'STRING',
                    'description' => 'Nombre, slug o SKU del producto si no se conoce el producto_id.',
                ],
                'presupuesto_max' => [
                    'type' => 'NUMBER',
                    'description' => 'Presupuesto máximo opcional en soles para filtrar alternativas económicas.',
                ],
                'comparar_con' => [
                    'type' => 'STRING',
                    'description' => 'ID, SKU o nombre de un segundo producto si el cliente desea compararlos.',
                ],
            ],
        ];
    }

    public function execute(array $args): mixed
    {
        $identifier = $args['producto_id'] ?? ($args['identificador'] ?? null);

        // Si el modelo no pasó identificador explícito, recuperar el último producto de la conversación actual
        if (($identifier === null || trim((string) $identifier) === '') && $this->conversationId) {
            $ctx = app(ConversationContextService::class)->get($this->conversationId);
            $identifier = $ctx['ultimo_producto']['id'] ?? ($ctx['ultimo_producto']['nombre'] ?? null);
        }

        if ($identifier === null || trim((string) $identifier) === '') {
            return [
                'encontrado' => false,
                'mensaje' => 'No se indicó qué producto consultar y no hay un producto previo en la conversación. Pregunta amablemente al cliente de qué herramienta desea saber.',
            ];
        }

        $maxBudget = isset($args['presupuesto_max']) && is_numeric($args['presupuesto_max'])
            ? (float) $args['presupuesto_max']
            : null;
        $compareWith = $args['comparar_con'] ?? null;

        $result = app(CommercialProductDataService::class)->getAlternativesAndComplements(
            $identifier,
            $maxBudget,
            $compareWith
        );

        if (($result['encontrado'] ?? false) && $this->conversationId && ! empty($result['producto_consultado'])) {
            $tracked = [$result['producto_consultado']];
            if (! empty($result['alternativas_mas_economicas'])) {
                $tracked = array_merge($tracked, array_slice($result['alternativas_mas_economicas'], 0, 2));
            }
            app(ConversationContextService::class)->recordProductConsultation(
                $this->conversationId,
                $tracked,
                $maxBudget !== null ? ['precio_max_soles' => $maxBudget] : []
            );
        }

        return $result;
    }
}
