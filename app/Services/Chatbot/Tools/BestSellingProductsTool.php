<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Tools;

use App\Models\Producto;
use App\Services\Catalog\CommercialProductDataService;
use App\Services\Operations\ReportDataset;
use App\Services\Orders\OrderTransitions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BestSellingProductsTool implements ToolInterface
{
    public function getName(): string
    {
        return 'consultar_mas_vendidos';
    }

    public function getDescription(): string
    {
        return 'Obtiene los productos con más unidades vendidas según ventas reales registradas en POS y pedidos web pagados, incluyendo su precio vigente, descuentos activos y stock actual.';
    }

    public function getParametersSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'limit' => [
                    'type' => 'INTEGER',
                    'description' => 'Cantidad máxima de productos más vendidos a consultar (opcional, entre 1 y 5).',
                ],
            ],
        ];
    }

    public function execute(array $args): array
    {
        foreach (['variante', 'producto'] as $table) {
            if (! Schema::hasTable($table)) {
                return ['status' => 'unavailable'];
            }
        }

        $limit = max(1, min(5, (int) ($args['limit'] ?? 5)));
        $sales = [];

        if (Schema::hasTable('pedido_item') && Schema::hasTable('pedido')) {
            $webSales = DB::table('pedido_item as item')
                ->join('pedido as p', 'p.id', '=', 'item.pedido_id')
                ->whereRaw('LOWER(p.estado) IN (?, ?, ?, ?)', OrderTransitions::REVENUE_STATES)
                ->selectRaw('item.variante_id, item.cantidad, item.cantidad * item.precio_unitario as ingresos');
            ReportDataset::apply($webSales, 'pedido', 'p');
            $sales[] = $webSales;
        }

        if (Schema::hasTable('venta_pos_items') && Schema::hasTable('ventas_pos')) {
            $posSales = DB::table('venta_pos_items as item')
                ->join('ventas_pos as sale', 'sale.id', '=', 'item.venta_pos_id')
                ->selectRaw('item.variante_id, item.cantidad, item.cantidad * item.precio_unitario as ingresos');
            ReportDataset::apply($posSales, 'ventas_pos', 'sale');
            $sales[] = $posSales;
        }

        if ($sales === []) {
            return ['status' => 'unavailable'];
        }

        $combinedSales = array_shift($sales);
        foreach ($sales as $source) {
            $combinedSales->unionAll($source);
        }

        try {
            $rankedRows = DB::query()->fromSub($combinedSales, 'sold')
                ->join('variante', 'variante.id', '=', 'sold.variante_id')
                ->join('producto', 'producto.id', '=', 'variante.producto_id')
                ->where('producto.activo', 1)
                ->whereNull('producto.deleted_at')
                ->where('sold.cantidad', '>', 0)
                ->select('producto.id', 'producto.nombre')
                ->selectRaw('SUM(sold.cantidad) as unidades_vendidas, SUM(sold.ingresos) as ingresos_registrados')
                ->groupBy('producto.id', 'producto.nombre')
                ->orderByDesc('unidades_vendidas')
                ->orderBy('producto.id')
                ->limit($limit)
                ->get();
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        }

        if ($rankedRows->isEmpty()) {
            return ['status' => 'no_data'];
        }

        $productModels = Producto::query()
            ->activos()
            ->whereIn('id', $rankedRows->pluck('id')->all())
            ->with([
                'marca',
                'categorias',
                'promociones',
                'variantes' => fn ($q) => $q->activos()->orderBy('precio', 'asc'),
            ])
            ->get()
            ->keyBy('id');

        $catalogService = app(CommercialProductDataService::class);
        $formattedMap = $catalogService->formatProductCollection($productModels->values())->keyBy('id');

        $products = $rankedRows->map(function ($row) use ($formattedMap): array {
            $commercial = $formattedMap->get((int) $row->id);

            return [
                'id' => (int) $row->id,
                'nombre' => $commercial['nombre'] ?? trim((string) preg_replace('/\s+/u', ' ', (string) $row->nombre)),
                'unidades_vendidas' => (int) $row->unidades_vendidas,
                'precio_actual_formateado' => $commercial['precio_actual_formateado'] ?? null,
                'tiene_descuento' => $commercial['tiene_descuento'] ?? false,
                'precio_anterior_formateado' => $commercial['precio_anterior_formateado'] ?? null,
                'descuento_porcentaje' => $commercial['descuento_porcentaje'] ?? 0,
                'stock_disponible' => $commercial['stock_disponible'] ?? 0,
                'url' => $commercial['url'] ?? null,
            ];
        })->all();

        return [
            'status' => 'ok',
            'periodo' => 'ventas registradas históricas',
            'productos' => $products,
        ];
    }
}
