<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\Categoria;
use App\Models\ConfiguracionSitio;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Variante;
use App\Services\Shipping\PickupService;
use App\Services\Storefront\VariantPricing;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fuente oficial y centralizada de datos comerciales de productos para el chatbot
 * (Web y WhatsApp), sincronizada con las mismas reglas de precios, promociones
 * vigentes y stock de almacén ecommerce utilizadas por la tienda online.
 *
 * Nunca almacena precios ni stock en caché para evitar inconsistencias comerciales.
 */
class CommercialProductDataService
{
    private const VOCAB_CACHE_KEY = 'chatbot_catalog_vocabulary_v1';

    /**
     * Sinónimos comerciales y de intención frecuentes en ferretería peruana.
     *
     * @var array<string, list<string>>
     */
    private const DOMAIN_SYNONYMS = [
        'moladora' => ['amoladora'],
        'amoladroa' => ['amoladora'],
        'amoldora' => ['amoladora'],
        'amolador' => ['amoladora'],
        'esmeril' => ['amoladora', 'esmeril'],
        'esmeriladora' => ['amoladora', 'esmeril'],
        'galletera' => ['amoladora'],
        'taldro' => ['taladro'],
        'talador' => ['taladro'],
        'percutor' => ['taladro', 'rotomartillo', 'percutor'],
        'rotomartillo' => ['rotomartillo', 'taladro', 'sds'],
        'demoledor' => ['demoledor', 'martillo', 'demolicion'],
        'soldadora' => ['soldadora', 'soldar', 'inversor', 'inversora'],
        'inversora' => ['soldadora', 'soldar', 'inversor'],
        'compresor' => ['compresora', 'compresor'],
        'compresora' => ['compresora', 'compresor'],
        'compersora' => ['compresora'],
        'fierro' => ['metal', 'fierro', 'acero', 'corte'],
        'concreto' => ['concreto', 'percutor', 'rotomartillo', 'sds', 'cemento'],
        'cemento' => ['concreto', 'percutor', 'rotomartillo', 'sds'],
        'pared' => ['percutor', 'taladro', 'rotomartillo'],
        'madera' => ['madera', 'sierra', 'caladora', 'circular', 'lijadora'],
        'pequena' => ['4 1/2', '4.5', '115mm', '600w', '710w', '750w', '800w'],
        'pequeno' => ['4 1/2', '3/8', '1/2', '500w', '600w'],
        'chica' => ['4 1/2', '4.5', '600w', '750w'],
    ];

    /**
     * Intenciones compuestas por frase (ej. "herramienta para cortar metal").
     *
     * @var array<string, list<string>>
     */
    private const INTENT_PHRASES = [
        'cortar metal' => ['amoladora', 'tronzadora', 'disco', 'corte', 'metal'],
        'cortar fierro' => ['amoladora', 'tronzadora', 'disco', 'corte', 'metal'],
        'cortar acero' => ['amoladora', 'tronzadora', 'disco', 'corte', 'acero'],
        'cortar madera' => ['sierra', 'circular', 'caladora', 'madera'],
        'perforar concreto' => ['rotomartillo', 'taladro', 'percutor', 'sds'],
        'taladro para concreto' => ['rotomartillo', 'taladro', 'percutor', 'sds'],
        'disco para fierro' => ['disco', 'corte', 'metal', 'desbaste', 'amoladora'],
        'disco para metal' => ['disco', 'corte', 'metal', 'desbaste', 'amoladora'],
        'maquina de soldar' => ['soldadora', 'soldar', 'inversor'],
    ];

    /**
     * Mapa de accesorios y complementos reales sugeribles por familia de herramienta.
     *
     * @var array<string, list<string>>
     */
    private const COMPLEMENT_KEYWORDS = [
        'amoladora' => ['disco', 'lente', 'guante', 'careta', 'proteccion', 'escobilla'],
        'esmeril' => ['disco', 'lente', 'guante', 'piedra', 'proteccion'],
        'taladro' => ['broca', 'punta', 'lente', 'guante', 'accesorio'],
        'rotomartillo' => ['broca', 'cincel', 'sds', 'lente', 'guante'],
        'demoledor' => ['cincel', 'punta', 'guante', 'lente', 'proteccion'],
        'soldadora' => ['electrodo', 'careta', 'mascara', 'guante', 'soldar', 'escuadra'],
        'sierra' => ['disco', 'hoja', 'lente', 'guante'],
        'compresora' => ['manguera', 'pistola', 'neumatic', 'acople', 'inflador'],
        'lijadora' => ['lija', 'mascarilla', 'lente', 'guante'],
    ];

    private const STOP_WORDS = [
        'de', 'del', 'la', 'las', 'el', 'los', 'un', 'una', 'unos', 'unas',
        'para', 'por', 'con', 'sin', 'que', 'como', 'mas', 'menos', 'soles',
        'sol', 'pen', 'precio', 'cuesta', 'vale', 'esta', 'estan', 'tiene',
        'tienes', 'tienen', 'busco', 'quiero', 'necesito', 'herramienta',
        'herramientas', 'equipo', 'equipos', 'producto', 'productos', 'barato',
        'barata', 'baratos', 'baratas', 'economico', 'economica', 'economicos',
        'economicas', 'oferta', 'ofertas', 'descuento', 'descuentos', 'promocion',
        'algo', 'algun', 'alguna', 'mejor', 'bueno', 'buena', 'hasta', 'maximo',
        'minimo', 'entre', 'sobre', 'tienda', 'kimora', 'ferreteria', 'stock',
    ];

    /**
     * Busca productos aplicando reglas comerciales reales, tolerancia a errores
     * ortográficos, sinónimos de ferretería, presupuesto y stock de almacén.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function search(array $params): array
    {
        $rawQuery = trim((string) ($params['query'] ?? ''));
        $parsedBudget = $this->extractBudgetFromText($rawQuery);

        $precioMax = isset($params['precio_max']) && is_numeric($params['precio_max'])
            ? (float) $params['precio_max']
            : ($parsedBudget['max'] ?? null);
        $precioMin = isset($params['precio_min']) && is_numeric($params['precio_min'])
            ? (float) $params['precio_min']
            : ($parsedBudget['min'] ?? null);

        $categoriaFilter = trim((string) ($params['categoria'] ?? ''));
        $marcaFilter = trim((string) ($params['marca'] ?? ''));
        $soloConStock = filter_var($params['solo_con_stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $soloOfertas = filter_var($params['solo_ofertas'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || $this->detectsOfferIntent($rawQuery);
        $excluirIds = array_values(array_filter(array_map('intval', (array) ($params['excluir_ids'] ?? []))));
        $limit = max(1, min(8, (int) ($params['limit'] ?? 5)));

        $ordenarPor = trim((string) ($params['ordenar_por'] ?? ''));
        if ($ordenarPor === '' && $this->detectsCheapIntent($rawQuery)) {
            $ordenarPor = 'precio_asc';
        }

        $analysis = $this->analyzeQuery($rawQuery);

        $baseQuery = Producto::query()
            ->activos()
            ->with([
                'marca',
                'categorias',
                'imagenes',
                'productoEspecificaciones',
                'promociones',
                'variantes' => fn ($q) => $q->activos()->orderBy('precio', 'asc'),
            ])
            ->whereHas('variantes', fn ($q) => $q->activos());

        if ($excluirIds !== []) {
            $baseQuery->whereNotIn('id', $excluirIds);
        }

        if ($marcaFilter !== '') {
            $normBrand = $this->normalizeText($marcaFilter);
            $baseQuery->whereHas('marca', function ($q) use ($marcaFilter, $normBrand) {
                $q->where('nombre', 'like', '%'.$marcaFilter.'%')
                    ->orWhere('slug', 'like', '%'.str_replace(' ', '-', $normBrand).'%');
            });
        }

        if ($categoriaFilter !== '') {
            $categoryIds = $this->resolveCategoryTreeIds($categoriaFilter);
            if ($categoryIds !== []) {
                $baseQuery->whereHas('categorias', fn ($q) => $q->whereIn('categoria.id', $categoryIds));
            } else {
                $baseQuery->whereHas('categorias', fn ($q) => $q->where('nombre', 'like', '%'.$categoriaFilter.'%'));
            }
        }

        $searchGroups = $analysis['token_groups'];
        $hasCommercialFilter = $precioMax !== null || $precioMin !== null || $soloOfertas || $marcaFilter !== '' || $categoriaFilter !== '';
        $candidateProducts = $this->fetchCandidates($baseQuery, $rawQuery, $searchGroups, $hasCommercialFilter);

        if ($candidateProducts->isEmpty() && $searchGroups !== []) {
            // Fallback más amplio (OR sobre cualquier término expandido) cuando una palabra específica no coincide
            $candidateProducts = $this->fetchBroadCandidates(clone $baseQuery, $analysis['flat_terms']);
        }

        $formatted = $this->formatProductCollection($candidateProducts);

        // Filtrado comercial exacto sobre el precio vigente real (post-promoción)
        $filtered = $formatted->filter(function (array $item) use ($precioMax, $precioMin, $soloConStock, $soloOfertas): bool {
            if ($precioMax !== null && $item['precio_actual'] > $precioMax + 0.001) {
                return false;
            }
            if ($precioMin !== null && $item['precio_actual'] + 0.001 < $precioMin) {
                return false;
            }
            if ($soloConStock && $item['stock_disponible'] <= 0) {
                return false;
            }
            if ($soloOfertas && ! $item['tiene_descuento']) {
                return false;
            }

            return true;
        });

        // Puntuar relevancia comercial
        $scored = $filtered->map(function (array $item) use ($rawQuery, $analysis): array {
            $item['_score'] = $this->scoreProduct($item, $rawQuery, $analysis);

            return $item;
        });

        // Si hay consulta específica, descartar ruido con score 0 salvo que sea búsqueda abierta por presupuesto/oferta
        $isOpenBrowse = $searchGroups === [] && ($precioMax !== null || $precioMin !== null || $soloOfertas || $categoriaFilter !== '' || $marcaFilter !== '');
        if (! $isOpenBrowse && $searchGroups !== []) {
            $positive = $scored->filter(fn (array $item) => $item['_score'] > 0);
            if ($positive->isNotEmpty()) {
                $scored = $positive;
            }
        }

        $sorted = $this->sortScoredProducts($scored, $ordenarPor)
            ->take($limit)
            ->map(function (array $item): array {
                unset($item['_score'], $item['_search_blob']);

                return $item;
            })
            ->values();

        return [
            'encontrados' => $sorted->count(),
            'filtros_aplicados' => array_filter([
                'consulta_original' => $rawQuery !== '' ? $rawQuery : null,
                'terminos_interpretados' => $analysis['corrected_tokens'] !== [] ? $analysis['corrected_tokens'] : null,
                'precio_max_soles' => $precioMax,
                'precio_min_soles' => $precioMin,
                'marca' => $marcaFilter !== '' ? $marcaFilter : null,
                'categoria' => $categoriaFilter !== '' ? $categoriaFilter : null,
                'solo_ofertas' => $soloOfertas ?: null,
                'solo_con_stock' => $soloConStock ?: null,
            ], fn ($v) => $v !== null),
            'productos' => $sorted->all(),
        ];
    }

    /**
     * Obtiene la ficha comercial actualizada de un producto específico por ID, slug, SKU o nombre.
     *
     * @return array<string, mixed>|null
     */
    public function findOne(int|string|null $identifier): ?array
    {
        if ($identifier === null || trim((string) $identifier) === '') {
            return null;
        }

        $query = Producto::query()
            ->activos()
            ->with([
                'marca',
                'categorias',
                'imagenes',
                'productoEspecificaciones',
                'promociones',
                'variantes' => fn ($q) => $q->activos()->orderBy('precio', 'asc'),
            ])
            ->whereHas('variantes', fn ($q) => $q->activos());

        if (is_int($identifier) || ctype_digit((string) $identifier)) {
            $product = (clone $query)->where('id', (int) $identifier)->first();
            if ($product) {
                return $this->formatSingleProduct($product);
            }
        }

        $needle = trim((string) $identifier);
        $product = (clone $query)
            ->where(function ($q) use ($needle) {
                $q->where('slug', $needle)
                    ->orWhere('sku_base', $needle)
                    ->orWhereHas('variantes', fn ($vq) => $vq->activos()->where('sku', $needle));
            })
            ->first();

        if ($product) {
            return $this->formatSingleProduct($product);
        }

        $search = $this->search(['query' => $needle, 'limit' => 1]);

        return $search['productos'][0] ?? null;
    }

    /**
     * Obtiene alternativas más económicas reales, opciones similares y accesorios compatibles en stock.
     *
     * @return array<string, mixed>
     */
    public function getAlternativesAndComplements(
        int|string|null $productIdentifier,
        ?float $maxBudget = null,
        int|string|null $compareWithIdentifier = null
    ): array {
        $reference = $this->findOne($productIdentifier);
        if (! $reference) {
            return [
                'encontrado' => false,
                'mensaje' => 'No se encontró el producto de referencia en el catálogo activo.',
            ];
        }

        $productModel = Producto::with('categorias')->find($reference['id']);
        $categoryIds = $productModel
            ? $productModel->categorias->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $baseCandidates = Producto::query()
            ->activos()
            ->where('id', '!=', $reference['id'])
            ->when($categoryIds !== [], fn ($q) => $q->whereHas('categorias', fn ($cq) => $cq->whereIn('categoria.id', $categoryIds)))
            ->with([
                'marca',
                'categorias',
                'imagenes',
                'productoEspecificaciones',
                'promociones',
                'variantes' => fn ($q) => $q->activos()->orderBy('precio', 'asc'),
            ])
            ->whereHas('variantes', fn ($q) => $q->activos())
            ->limit(40)
            ->get();

        // Si la subcategoría exacta no tiene otros productos, ampliar a la categoría padre o tipo de herramienta
        if ($baseCandidates->isEmpty() && $productModel) {
            $parentIds = $productModel->categorias
                ->pluck('categoria_padre_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($parentIds !== []) {
                $treeIds = [];
                foreach ($parentIds as $pid) {
                    $treeIds = array_merge($treeIds, $this->getDescendantCategoryIds($pid));
                }
                $baseCandidates = Producto::query()
                    ->activos()
                    ->where('id', '!=', $reference['id'])
                    ->whereHas('categorias', fn ($cq) => $cq->whereIn('categoria.id', array_unique($treeIds)))
                    ->with([
                        'marca',
                        'categorias',
                        'imagenes',
                        'productoEspecificaciones',
                        'promociones',
                        'variantes' => fn ($q) => $q->activos()->orderBy('precio', 'asc'),
                    ])
                    ->whereHas('variantes', fn ($q) => $q->activos())
                    ->limit(40)
                    ->get();
            }
        }

        $formattedPeers = $this->formatProductCollection($baseCandidates)
            ->map(function (array $item): array {
                unset($item['_search_blob']);

                return $item;
            })
            ->filter(fn (array $item) => $item['stock_disponible'] > 0);

        $priceCeiling = $maxBudget !== null
            ? min($maxBudget, (float) $reference['precio_actual'])
            : ((float) $reference['precio_actual'] - 0.01);

        $cheaper = $formattedPeers
            ->filter(fn (array $item) => $item['precio_actual'] <= $priceCeiling)
            ->sortBy('precio_actual')
            ->take(3)
            ->values()
            ->all();

        $similar = $formattedPeers
            ->sortBy(fn (array $item) => abs($item['precio_actual'] - $reference['precio_actual']))
            ->take(3)
            ->values()
            ->all();

        $accessories = $this->findCompatibleAccessories($reference);

        $comparison = null;
        if ($compareWithIdentifier !== null && trim((string) $compareWithIdentifier) !== '') {
            $second = $this->findOne($compareWithIdentifier);
            if ($second) {
                $comparison = [
                    'producto_a' => $reference,
                    'producto_b' => $second,
                    'diferencia_precio_soles' => round(abs((float) $reference['precio_actual'] - (float) $second['precio_actual']), 2),
                    'mas_economico' => $reference['precio_actual'] <= $second['precio_actual'] ? $reference['nombre'] : $second['nombre'],
                ];
            }
        }

        unset($reference['_search_blob']);

        return [
            'encontrado' => true,
            'producto_consultado' => $reference,
            'es_el_mas_economico_disponible' => $cheaper === [],
            'alternativas_mas_economicas' => $cheaper,
            'alternativas_similares_en_stock' => $similar,
            'accesorios_y_complementos_en_stock' => $accessories,
            'comparacion' => $comparison,
        ];
    }

    /**
     * Formatea una colección de productos con una sola precarga en bloque de stock y promociones.
     *
     * @param  EloquentCollection<int, Producto>|Collection<int, Producto>  $products
     * @return Collection<int, array<string, mixed>>
     */
    public function formatProductCollection(Collection $products): Collection
    {
        if ($products->isEmpty()) {
            return collect();
        }

        $variantIds = $products
            ->flatMap(fn (Producto $p) => $p->variantes->pluck('id'))
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        // Refresca el conjunto en memoria por lote de VariantPricing para evitar datos obsoletos en workers de larga vida
        $allVariants = $products->flatMap(fn (Producto $p) => $p->variantes);
        if ($allVariants->isNotEmpty()) {
            app(VariantPricing::class)->refresh();
        }

        $stockMap = $this->resolveRealTimeStocks($variantIds, $allVariants);
        $pickupAvailable = count(PickupService::options()) > 0;

        return $products->map(fn (Producto $product) => $this->buildProductPayload($product, $stockMap, $pickupAvailable));
    }

    /**
     * @return array<string, mixed>
     */
    public function formatSingleProduct(Producto $product): array
    {
        $item = $this->formatProductCollection(collect([$product]))->first();
        unset($item['_search_blob']);

        return $item;
    }

    /**
     * @param  array<int, int>  $stockMap
     * @return array<string, mixed>
     */
    private function buildProductPayload(Producto $product, array $stockMap, bool $pickupAvailable): array
    {
        $cleanName = (string) preg_replace('/\s+/u', ' ', trim((string) $product->nombre));

        $variantsQuoted = $product->variantes
            ->filter(fn (Variante $v) => (bool) $v->activo)
            ->map(function (Variante $v) use ($stockMap): array {
                $quote = VariantPricing::quote($v);
                $currentPrice = round((float) $quote['price'], 2);
                $reference = round(max((float) ($v->precio_anterior ?? 0), (float) $v->precio), 2);
                $hasDiscount = $reference > $currentPrice + 0.004;
                $previousPrice = $hasDiscount ? $reference : null;
                $discountPercent = ($hasDiscount && $reference > 0)
                    ? (int) round(100 * (1 - ($currentPrice / $reference)))
                    : 0;
                $stock = $stockMap[(int) $v->id] ?? 0;

                return [
                    'variante' => $v,
                    'variante_id' => (int) $v->id,
                    'sku' => (string) ($v->sku ?? ''),
                    'precio_actual' => $currentPrice,
                    'precio_anterior' => $previousPrice,
                    'tiene_descuento' => $hasDiscount,
                    'descuento_porcentaje' => $discountPercent,
                    'ahorro_soles' => $hasDiscount ? round($reference - $currentPrice, 2) : 0.0,
                    'promocion_id' => $quote['promotion_id'] ?? null,
                    'stock' => $stock,
                ];
            })
            ->sortBy(fn (array $vq) => [$vq['precio_actual'], $vq['variante_id']])
            ->values();

        // Misma regla exacta que CatalogQueryService::formatProducto: primera variante con stock > 0, o la de menor precio
        $primary = $variantsQuoted->first(fn (array $vq) => $vq['stock'] > 0) ?? $variantsQuoted->first();

        $precioActual = (float) ($primary['precio_actual'] ?? 0.0);
        $precioAnterior = $primary['precio_anterior'] ?? null;
        $tieneDescuento = (bool) ($primary['tiene_descuento'] ?? false);
        $descuentoPorcentaje = (int) ($primary['descuento_porcentaje'] ?? 0);
        $ahorroSoles = (float) ($primary['ahorro_soles'] ?? 0.0);
        $stockTotal = (int) $variantsQuoted->sum('stock');
        $stockVariantePrincipal = (int) ($primary['stock'] ?? 0);

        $activePromo = null;
        if ($product->relationLoaded('promociones')) {
            /** @var \App\Models\Promocion|null $matchedPromo */
            $matchedPromo = ! empty($primary['promocion_id'])
                ? $product->promociones->firstWhere('id', $primary['promocion_id'])
                : null;
            if ($matchedPromo) {
                $activePromo = [
                    'nombre' => (string) $matchedPromo->nombre,
                    'vigente_hasta' => $matchedPromo->fecha_fin ? $matchedPromo->fecha_fin->format('Y-m-d') : null,
                ];
            }
        }

        $specs = [];
        if ($product->relationLoaded('productoEspecificaciones')) {
            foreach ($product->productoEspecificaciones->take(8) as $spec) {
                $k = trim((string) $spec->clave);
                $v = trim((string) $spec->valor);
                if ($k !== '' && $v !== '') {
                    $specs[$k] = $v;
                }
            }
        }

        $brandName = $product->relationLoaded('marca') && $product->marca ? trim((string) $product->marca->nombre) : null;
        $categories = $product->relationLoaded('categorias')
            ? $product->categorias->pluck('nombre')->map(fn ($c) => trim((string) $c))->filter()->values()->all()
            : [];

        $slugOrId = ! empty($product->slug) ? $product->slug : (string) $product->id;
        $baseUrl = rtrim((string) config('app.url', 'https://ferreteriakimora.me'), '/');
        $productUrl = $baseUrl.'/producto/'.$slugOrId;

        $searchBlob = $this->normalizeText(implode(' ', array_filter([
            $cleanName,
            (string) ($primary['sku'] ?? ''),
            (string) ($product->sku_base ?? ''),
            $brandName,
            implode(' ', $categories),
            implode(' ', array_map(fn ($k, $v) => $k.' '.$v, array_keys($specs), array_values($specs))),
            strip_tags((string) ($product->descripcion ?? '')),
        ])));

        $payload = [
            'id' => (int) $product->id,
            'variante_id' => (int) ($primary['variante_id'] ?? 0),
            'nombre' => $cleanName,
            'modelo_sku' => (string) ($primary['sku'] ?: ($product->sku_base ?? '')),
            'marca' => $brandName,
            'categorias' => $categories,
            'precio_actual' => $precioActual,
            'precio_actual_formateado' => 'S/ '.number_format($precioActual, 2, '.', ','),
            'tiene_descuento' => $tieneDescuento,
            'precio_anterior' => $precioAnterior,
            'precio_anterior_formateado' => $precioAnterior !== null ? 'S/ '.number_format((float) $precioAnterior, 2, '.', ',') : null,
            'descuento_porcentaje' => $descuentoPorcentaje,
            'ahorro_formateado' => $tieneDescuento ? 'S/ '.number_format($ahorroSoles, 2, '.', ',') : null,
            'promocion_vigente' => $activePromo,
            'stock_disponible' => $stockVariantePrincipal,
            'stock_total_variantes' => $stockTotal,
            'disponible' => $stockTotal > 0,
            'estado_stock' => $stockTotal <= 0
                ? 'Agotado temporalmente'
                : ($stockVariantePrincipal <= 3 ? "Últimas {$stockVariantePrincipal} unidades disponibles" : "{$stockVariantePrincipal} unidades disponibles"),
            'especificaciones' => $specs,
            'garantia' => $product->garantias ? trim((string) $product->garantias) : null,
            'retiro_en_tienda_ate' => (bool) $product->retiro_tienda && $pickupAvailable,
            'envio_lima_metropolitana' => (bool) $product->envio_domicilio,
            'url' => $productUrl,
            '_search_blob' => $searchBlob,
        ];

        if ($variantsQuoted->count() > 1) {
            $payload['variantes'] = $variantsQuoted->map(fn (array $vq) => [
                'sku' => $vq['sku'],
                'precio_actual_formateado' => 'S/ '.number_format($vq['precio_actual'], 2, '.', ','),
                'precio_anterior_formateado' => $vq['precio_anterior'] !== null ? 'S/ '.number_format((float) $vq['precio_anterior'], 2, '.', ',') : null,
                'descuento_porcentaje' => $vq['descuento_porcentaje'],
                'stock_disponible' => $vq['stock'],
            ])->all();
        }

        return $payload;
    }

    /**
     * Consulta en tiempo real el stock disponible en el almacén ecommerce descontando reservas activas.
     *
     * @param  list<int>  $variantIds
     * @param  Collection<int, Variante>  $variants
     * @return array<int, int>
     */
    private function resolveRealTimeStocks(array $variantIds, Collection $variants): array
    {
        if ($variantIds === []) {
            return [];
        }

        $warehouseId = (int) ConfiguracionSitio::obtener('almacen_ecommerce_id', 1);
        $warehouseRows = DB::table('stock_almacen')
            ->where('almacen_id', $warehouseId)
            ->whereIn('variante_id', $variantIds)
            ->pluck('cantidad', 'variante_id')->all();
        $reserved = DB::table('reservas_stock')
            ->whereIn('variante_id', $variantIds)
            ->where('expires_at', '>', now())
            ->where('session_id', '!=', session()->getId())
            ->selectRaw('variante_id, SUM(cantidad) as qty')
            ->groupBy('variante_id')
            ->pluck('qty', 'variante_id')->all();

        // Un registro ausente significa cero, igual que en el catálogo web.
        $map = [];
        foreach ($variantIds as $id) {
            $map[$id] = max(0, (int) ($warehouseRows[$id] ?? 0) - (int) ($reserved[$id] ?? 0));
        }

        return $map;
    }

    /**
     * @param  list<list<string>>  $tokenGroups
     * @return EloquentCollection<int, Producto>
     */
    private function fetchCandidates($baseQuery, string $rawQuery, array $tokenGroups, bool $hasCommercialFilter = false): EloquentCollection
    {
        $q = clone $baseQuery;

        if ($tokenGroups === []) {
            if ($hasCommercialFilter || $rawQuery === '') {
                return $q->limit(120)->get();
            }

            $trimmed = trim($rawQuery);
            $q->where(function ($sub) use ($trimmed) {
                $sub->where('nombre', 'like', '%'.$trimmed.'%')
                    ->orWhere('slug', 'like', '%'.str_replace(' ', '-', $this->normalizeText($trimmed)).'%')
                    ->orWhere('sku_base', 'like', '%'.$trimmed.'%')
                    ->orWhereHas('variantes', fn ($vq) => $vq->activos()->where('sku', 'like', '%'.$trimmed.'%'));
            });

            return $q->limit(50)->get();
        }

        foreach ($tokenGroups as $synonyms) {
            $q->where(function ($groupQuery) use ($synonyms) {
                foreach ($synonyms as $term) {
                    $groupQuery->orWhere('nombre', 'like', '%'.$term.'%')
                        ->orWhere('slug', 'like', '%'.str_replace(' ', '-', $term).'%')
                        ->orWhere('descripcion', 'like', '%'.$term.'%')
                        ->orWhere('sku_base', 'like', '%'.$term.'%')
                        ->orWhereHas('marca', fn ($mq) => $mq->where('nombre', 'like', '%'.$term.'%'))
                        ->orWhereHas('categorias', fn ($cq) => $cq->where('nombre', 'like', '%'.$term.'%'))
                        ->orWhereHas('variantes', fn ($vq) => $vq->activos()->where('sku', 'like', '%'.$term.'%'))
                        ->orWhereHas('productoEspecificaciones', fn ($sq) => $sq->where('valor', 'like', '%'.$term.'%')->orWhere('clave', 'like', '%'.$term.'%'));
                }
            });
        }

        return $q->limit(60)->get();
    }

    /**
     * @param  list<string>  $flatTerms
     * @return EloquentCollection<int, Producto>
     */
    private function fetchBroadCandidates($baseQuery, array $flatTerms): EloquentCollection
    {
        if ($flatTerms === []) {
            return new EloquentCollection();
        }

        $baseQuery->where(function ($q) use ($flatTerms) {
            foreach ($flatTerms as $term) {
                if (mb_strlen($term) < 2) {
                    continue;
                }
                $q->orWhere('nombre', 'like', '%'.$term.'%')
                    ->orWhere('slug', 'like', '%'.str_replace(' ', '-', $term).'%')
                    ->orWhere('sku_base', 'like', '%'.$term.'%')
                    ->orWhereHas('marca', fn ($mq) => $mq->where('nombre', 'like', '%'.$term.'%'))
                    ->orWhereHas('categorias', fn ($cq) => $cq->where('nombre', 'like', '%'.$term.'%'))
                    ->orWhereHas('variantes', fn ($vq) => $vq->activos()->where('sku', 'like', '%'.$term.'%'))
                    ->orWhereHas('productoEspecificaciones', fn ($sq) => $sq->where('valor', 'like', '%'.$term.'%'));
            }
        });

        return $baseQuery->limit(60)->get();
    }

    /**
     * Analiza una consulta natural: corrige errores ortográficos, aplica sinónimos e intenciones.
     *
     * @return array{token_groups: list<list<string>>, flat_terms: list<string>, corrected_tokens: list<string>}
     */
    private function analyzeQuery(string $rawQuery): array
    {
        if ($rawQuery === '') {
            return ['token_groups' => [], 'flat_terms' => [], 'corrected_tokens' => []];
        }

        // Limpiar expresiones monetarias antes de tokenizar para que "menos de 100 soles" no busque "100" en el nombre
        $cleaned = preg_replace('/\b(?:por\s+)?(?:menos|mas|hasta|maximo|minimo)\s+de\s+(?:s\/\.?\s*)?\d+(?:[.,]\d+)?\s*(?:soles|pen)?\b/iu', ' ', $rawQuery) ?? $rawQuery;
        $cleaned = preg_replace('/(?:s\/\.?\s*)\d+(?:[.,]\d+)?/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b\d+(?:[.,]\d+)?\s*(?:soles|pen)\b/iu', ' ', $cleaned) ?? $cleaned;

        $normalizedFull = $this->normalizeText($cleaned);

        $phraseGroups = [];
        foreach (self::INTENT_PHRASES as $phrase => $expansion) {
            if (str_contains($normalizedFull, $phrase)) {
                $phraseGroups[] = $expansion;
                $normalizedFull = str_replace($phrase, ' ', $normalizedFull);
            }
        }

        // Preservar medidas como "4 1/2"
        $tokenGroups = $phraseGroups;
        $correctedTokens = [];

        if (preg_match('/\b4\s*1\/2\b|\b4\.5\b/u', $normalizedFull)) {
            $tokenGroups[] = ['4 1/2', '4-1-2', '115'];
            $correctedTokens[] = '4 1/2"';
            $normalizedFull = (string) preg_replace('/\b4\s*1\/2\b|\b4\.5\b/u', ' ', $normalizedFull);
        }

        $rawTokens = preg_split('/[\s,;:"\'()\[\]?¡!¿]+/u', $normalizedFull, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $vocabulary = $this->getCatalogVocabulary();

        foreach ($rawTokens as $token) {
            if (in_array($token, self::STOP_WORDS, true)) {
                continue;
            }
            if (mb_strlen($token) < 2) {
                continue;
            }

            $expanded = [$token];

            // 1. Sinónimos directos del dominio
            if (isset(self::DOMAIN_SYNONYMS[$token])) {
                $expanded = array_merge($expanded, self::DOMAIN_SYNONYMS[$token]);
                $correctedTokens[] = self::DOMAIN_SYNONYMS[$token][0];
            } else {
                // 2. Variaciones singular/plural en español ("taladros" -> "taladro", "amoladoras" -> "amoladora")
                $singular = $this->singularizeSpanish($token);
                if ($singular !== $token) {
                    $expanded[] = $singular;
                    if (isset(self::DOMAIN_SYNONYMS[$singular])) {
                        $expanded = array_merge($expanded, self::DOMAIN_SYNONYMS[$singular]);
                    }
                }

                // 3. Corrección ortográfica difusa contra el vocabulario real del catálogo
                $fuzzy = $this->findClosestCatalogTerm($singular, $vocabulary);
                if ($fuzzy !== null && $fuzzy !== $singular && $fuzzy !== $token) {
                    $expanded[] = $fuzzy;
                    $correctedTokens[] = $fuzzy;
                    if (isset(self::DOMAIN_SYNONYMS[$fuzzy])) {
                        $expanded = array_merge($expanded, self::DOMAIN_SYNONYMS[$fuzzy]);
                    }
                } else {
                    $correctedTokens[] = $token;
                }
            }

            $tokenGroups[] = array_values(array_unique($expanded));
        }

        $flatTerms = array_values(array_unique(array_merge(...($tokenGroups ?: [[]]))));

        return [
            'token_groups' => $tokenGroups,
            'flat_terms' => $flatTerms,
            'corrected_tokens' => array_values(array_unique($correctedTokens)),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{token_groups: list<list<string>>, flat_terms: list<string>, corrected_tokens: list<string>}  $analysis
     */
    private function scoreProduct(array $item, string $rawQuery, array $analysis): int
    {
        $score = 0;
        $blob = (string) ($item['_search_blob'] ?? '');
        $normName = $this->normalizeText((string) $item['nombre']);
        $normSku = $this->normalizeText((string) $item['modelo_sku']);
        $normQuery = $this->normalizeText($rawQuery);

        if ($normQuery !== '' && ($normSku === $normQuery || $normName === $normQuery)) {
            $score += 120;
        } elseif ($normQuery !== '' && str_contains($normName, $normQuery)) {
            $score += 75;
        }

        foreach ($analysis['token_groups'] as $group) {
            $matchedInName = false;
            $matchedInBlob = false;
            foreach ($group as $term) {
                $normTerm = $this->normalizeText($term);
                if ($normTerm === '') {
                    continue;
                }
                if (str_contains($normName, $normTerm) || str_contains($normSku, $normTerm)) {
                    $matchedInName = true;
                    break;
                }
                if (str_contains($blob, $normTerm)) {
                    $matchedInBlob = true;
                }
            }

            if ($matchedInName) {
                $score += 30;
            } elseif ($matchedInBlob) {
                $score += 15;
            }
        }

        if ($analysis['token_groups'] === []) {
            $score += 10;
        }

        if ($score > 0) {
            if ($item['stock_disponible'] > 0) {
                $score += 20;
            }
            if ($item['tiene_descuento']) {
                $score += 5;
            }
        }

        return $score;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     * @return Collection<int, array<string, mixed>>
     */
    private function sortScoredProducts(Collection $items, string $ordenarPor): Collection
    {
        return match ($ordenarPor) {
            'precio_asc' => $items->sort(function (array $a, array $b): int {
                $stockCmp = (($b['stock_disponible'] > 0) <=> ($a['stock_disponible'] > 0));
                if ($stockCmp !== 0) {
                    return $stockCmp;
                }

                return ($a['precio_actual'] <=> $b['precio_actual']) ?: ($b['_score'] <=> $a['_score']);
            }),
            'precio_desc' => $items->sort(function (array $a, array $b): int {
                $stockCmp = (($b['stock_disponible'] > 0) <=> ($a['stock_disponible'] > 0));
                if ($stockCmp !== 0) {
                    return $stockCmp;
                }

                return ($b['precio_actual'] <=> $a['precio_actual']) ?: ($b['_score'] <=> $a['_score']);
            }),
            'descuento' => $items->sort(function (array $a, array $b): int {
                $stockCmp = (($b['stock_disponible'] > 0) <=> ($a['stock_disponible'] > 0));
                if ($stockCmp !== 0) {
                    return $stockCmp;
                }

                return ($b['descuento_porcentaje'] <=> $a['descuento_porcentaje']) ?: ($b['_score'] <=> $a['_score']);
            }),
            default => $items->sort(function (array $a, array $b): int {
                // Si ambos son altamente relevantes, priorizar el que tiene stock disponible
                if (abs($a['_score'] - $b['_score']) <= 25 && ($a['stock_disponible'] > 0) !== ($b['stock_disponible'] > 0)) {
                    return ($b['stock_disponible'] > 0) <=> ($a['stock_disponible'] > 0);
                }

                return ($b['_score'] <=> $a['_score']) ?: ($a['precio_actual'] <=> $b['precio_actual']);
            }),
        };
    }

    /**
     * Busca accesorios o EPP reales en stock compatibles con el producto consultado.
     *
     * @param  array<string, mixed>  $reference
     * @return list<array<string, mixed>>
     */
    private function findCompatibleAccessories(array $reference): array
    {
        $haystack = $this->normalizeText($reference['nombre'].' '.implode(' ', $reference['categorias'] ?? []));
        $keywords = [];

        foreach (self::COMPLEMENT_KEYWORDS as $family => $familyKeywords) {
            if (str_contains($haystack, $family)) {
                $keywords = array_merge($keywords, $familyKeywords);
            }
        }

        if ($keywords === []) {
            return [];
        }

        $keywords = array_values(array_unique($keywords));

        $accessoryCandidates = Producto::query()
            ->activos()
            ->where('id', '!=', $reference['id'])
            ->where(function ($q) use ($keywords) {
                foreach ($keywords as $kw) {
                    $q->orWhere('nombre', 'like', '%'.$kw.'%')
                        ->orWhereHas('categorias', fn ($cq) => $cq->where('nombre', 'like', '%'.$kw.'%'));
                }
            })
            ->with([
                'marca',
                'categorias',
                'imagenes',
                'productoEspecificaciones',
                'promociones',
                'variantes' => fn ($q) => $q->activos()->orderBy('precio', 'asc'),
            ])
            ->whereHas('variantes', fn ($q) => $q->activos())
            ->limit(15)
            ->get();

        return $this->formatProductCollection($accessoryCandidates)
            ->filter(fn (array $item) => $item['stock_disponible'] > 0 && $item['precio_actual'] < max(120.0, (float) $reference['precio_actual']))
            ->take(3)
            ->map(function (array $item): array {
                unset($item['_search_blob']);

                return $item;
            })
            ->values()
            ->all();
    }

    /**
     * Extrae límites de presupuesto expresados en lenguaje natural (ej. "menos de 100 soles", "entre 80 y 200").
     *
     * @return array{min: float|null, max: float|null}
     */
    private function extractBudgetFromText(string $text): array
    {
        if ($text === '') {
            return ['min' => null, 'max' => null];
        }

        $norm = $this->normalizeText($text);

        if (preg_match('/\bentre\s+(?:s\/\.?\s*)?(\d+(?:[.,]\d+)?)\s+(?:y|a)\s+(?:s\/\.?\s*)?(\d+(?:[.,]\d+)?)/u', $norm, $m)) {
            $a = (float) str_replace(',', '.', $m[1]);
            $b = (float) str_replace(',', '.', $m[2]);

            return ['min' => min($a, $b), 'max' => max($a, $b)];
        }

        if (preg_match('/\b(?:menos\s+de|hasta|maximo|no\s+pase\s+de|presupuesto(?:\s+de)?)\s*(?:s\/\.?\s*)?(\d+(?:[.,]\d+)?)/u', $norm, $m)) {
            return ['min' => null, 'max' => (float) str_replace(',', '.', $m[1])];
        }

        if (preg_match('/\b(?:mas\s+de|desde|minimo)\s*(?:s\/\.?\s*)?(\d+(?:[.,]\d+)?)/u', $norm, $m)) {
            return ['min' => (float) str_replace(',', '.', $m[1]), 'max' => null];
        }

        return ['min' => null, 'max' => null];
    }

    private function detectsCheapIntent(string $text): bool
    {
        $norm = $this->normalizeText($text);

        return (bool) preg_match('/\b(barat[oa]s?|economic[oa]s?|menor\s+precio|mas\s+comod[oa]s?|accesibles?)\b/u', $norm);
    }

    private function detectsOfferIntent(string $text): bool
    {
        $norm = $this->normalizeText($text);

        return (bool) preg_match('/\b(ofertas?|descuentos?|promocion(?:es)?|rebajad[oa]s?|remates?)\b/u', $norm);
    }

    /**
     * Vocabulario estático ligero de nombres de herramientas, categorías y marcas (sin precios ni stock).
     *
     * @return list<string>
     */
    private function getCatalogVocabulary(): array
    {
        return Cache::remember(self::VOCAB_CACHE_KEY, 900, function (): array {
            $words = array_keys(self::DOMAIN_SYNONYMS);

            if (Schema::hasTable('producto')) {
                foreach (DB::table('producto')->where('activo', 1)->whereNull('deleted_at')->pluck('nombre') as $name) {
                    foreach (preg_split('/[\s\-\/,()"]+/u', $this->normalizeText((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                        if (mb_strlen($w) >= 4 && ! ctype_digit($w)) {
                            $words[] = $w;
                            $words[] = $this->singularizeSpanish($w);
                        }
                    }
                }
            }

            if (Schema::hasTable('marca')) {
                foreach (DB::table('marca')->pluck('nombre') as $brand) {
                    $norm = $this->normalizeText((string) $brand);
                    if (mb_strlen($norm) >= 3) {
                        $words[] = $norm;
                    }
                }
            }

            if (Schema::hasTable('categoria')) {
                foreach (DB::table('categoria')->where('activa', 1)->pluck('nombre') as $cat) {
                    foreach (preg_split('/\s+/u', $this->normalizeText((string) $cat), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                        if (mb_strlen($w) >= 4) {
                            $words[] = $w;
                            $words[] = $this->singularizeSpanish($w);
                        }
                    }
                }
            }

            return array_values(array_unique($words));
        });
    }

    /**
     * @param  list<string>  $vocabulary
     */
    private function findClosestCatalogTerm(string $token, array $vocabulary): ?string
    {
        $len = mb_strlen($token);
        if ($len < 4 || ctype_digit($token) || preg_match('/\d/', $token)) {
            return null;
        }

        if (in_array($token, $vocabulary, true)) {
            return $token;
        }

        $maxDistance = $len >= 7 ? 2 : 1;
        $bestMatch = null;
        $bestDistance = $maxDistance + 1;

        foreach ($vocabulary as $candidate) {
            if (abs(mb_strlen($candidate) - $len) > $maxDistance) {
                continue;
            }
            $dist = levenshtein($token, $candidate);
            if ($dist > 0 && $dist <= $maxDistance && $dist < $bestDistance) {
                $bestDistance = $dist;
                $bestMatch = $candidate;
                if ($dist === 1) {
                    break;
                }
            }
        }

        return $bestMatch;
    }

    private function singularizeSpanish(string $word): string
    {
        if (mb_strlen($word) <= 4) {
            return $word;
        }
        if (str_ends_with($word, 'ces')) {
            return mb_substr($word, 0, -3).'z';
        }
        if (str_ends_with($word, 'ores') || str_ends_with($word, 'ones') || str_ends_with($word, 'iles')) {
            return mb_substr($word, 0, -2);
        }
        if (str_ends_with($word, 'as') || str_ends_with($word, 'os') || str_ends_with($word, 'es')) {
            $stem = mb_substr($word, 0, -1);

            return $stem;
        }

        return $word;
    }

    /**
     * @return list<int>
     */
    private function resolveCategoryTreeIds(string $categoryName): array
    {
        if (! Schema::hasTable('categoria')) {
            return [];
        }

        $norm = $this->normalizeText($categoryName);
        $matches = Categoria::query()
            ->where('activa', 1)
            ->where(function ($q) use ($categoryName, $norm) {
                $q->where('nombre', 'like', '%'.$categoryName.'%')
                    ->orWhere('slug', 'like', '%'.str_replace(' ', '-', $norm).'%');
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allIds = [];
        foreach ($matches as $id) {
            $allIds = array_merge($allIds, $this->getDescendantCategoryIds($id));
        }

        return array_values(array_unique($allIds));
    }

    /**
     * @return list<int>
     */
    private function getDescendantCategoryIds(int $categoryId): array
    {
        $ids = [$categoryId];
        $current = [$categoryId];

        while ($current !== []) {
            $next = DB::table('categoria')
                ->whereIn('categoria_padre_id', $current)
                ->where('activa', 1)
                ->whereNull('deleted_at')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $next = array_values(array_diff($next, $ids));
            if ($next === []) {
                break;
            }
            $ids = array_merge($ids, $next);
            $current = $next;
        }

        return $ids;
    }

    public function normalizeText(string $text): string
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        $map = [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n',
        ];

        return (string) preg_replace('/\s+/u', ' ', strtr($lower, $map));
    }
}
