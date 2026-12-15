<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Tools;

use App\Services\Catalog\CommercialProductDataService;
use App\Services\Chatbot\ConversationContextService;

class ProductSearchTool implements ToolInterface
{
    public function __construct(
        private ?int $conversationId = null,
    ) {}

    public function getName(): string
    {
        return 'buscar_productos';
    }

    public function getDescription(): string
    {
        return 'Busca herramientas, maquinarias y productos reales en el catálogo de Ferretería KIMORA con precios vigentes en soles (incluyendo promociones y descuentos activos), stock real de almacén, especificaciones técnicas y enlace directo. Tolera errores ortográficos, sinónimos (ej. esmeril/moladora -> amoladora, disco para fierro) y filtros por presupuesto, marca, categoría u ofertas.';
    }

    public function getParametersSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'query' => [
                    'type' => 'STRING',
                    'description' => 'Término de búsqueda, modelo, SKU, tipo de herramienta o trabajo (ej: "amoladora DWT 4 1/2 600W", "taladro para concreto", "disco para fierro"). Puede ir vacío si filtras por presupuesto u ofertas.',
                ],
                'precio_max' => [
                    'type' => 'NUMBER',
                    'description' => 'Presupuesto o precio máximo en soles (PEN), por ejemplo 100 para "menos de 100 soles".',
                ],
                'precio_min' => [
                    'type' => 'NUMBER',
                    'description' => 'Precio mínimo en soles (PEN), opcional.',
                ],
                'marca' => [
                    'type' => 'STRING',
                    'description' => 'Filtro opcional por marca (ej: "DWT", "Crown", "Bosch", "Dewalt", "Mitoshi").',
                ],
                'categoria' => [
                    'type' => 'STRING',
                    'description' => 'Filtro opcional por categoría o familia (ej: "Amoladoras", "Taladros", "Soldadoras", "Compresoras").',
                ],
                'solo_con_stock' => [
                    'type' => 'BOOLEAN',
                    'description' => 'Si es true, devuelve únicamente productos con stock disponible inmediato.',
                ],
                'solo_ofertas' => [
                    'type' => 'BOOLEAN',
                    'description' => 'Si es true, devuelve únicamente productos con promoción o descuento activo vigente.',
                ],
                'ordenar_por' => [
                    'type' => 'STRING',
                    'description' => 'Criterio opcional: "relevancia", "precio_asc" (más económicos primero), "precio_desc" o "descuento".',
                ],
            ],
        ];
    }

    public function execute(array $args): mixed
    {
        $catalog = app(CommercialProductDataService::class);
        $result = $catalog->search($args);

        if (($result['encontrados'] ?? 0) === 0) {
            return [
                'encontrados' => 0,
                'mensaje' => 'Herramienta no encontrada en el catálogo actual con esos criterios. Sugiere verificar el modelo/marca o ampliar el presupuesto.',
                'filtros_aplicados' => $result['filtros_aplicados'] ?? [],
            ];
        }

        if ($this->conversationId) {
            app(ConversationContextService::class)->recordProductConsultation(
                $this->conversationId,
                $result['productos'],
                $result['filtros_aplicados'] ?? []
            );
        }

        return $result;
    }
}
