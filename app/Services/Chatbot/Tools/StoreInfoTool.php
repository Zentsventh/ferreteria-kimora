<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Tools;

use App\Services\Chatbot\KnowledgeService;
use App\Services\Storefront\CommercePolicy;

class StoreInfoTool implements ToolInterface
{
    public function getName(): string { return 'consultar_informacion_tienda'; }

    public function getDescription(): string
    {
        return 'Consulta datos configurados de contacto, entrega y retiro, y fuentes aprobadas sobre políticas o medios de pago. Los campos ausentes no están confirmados.';
    }

    public function getParametersSchema(): array
    {
        return ['type' => 'OBJECT', 'properties' => ['tema' => ['type' => 'STRING', 'description' => 'Tema específico de consulta.']]];
    }

    public function execute(array $args): mixed
    {
        $policy = CommercePolicy::summary();
        $identity = CommercePolicy::corporateIdentity();
        $sources = [];
        $topic = trim((string) ($args['tema'] ?? ''));
        if ($topic !== '') {
            try {
                $sources = array_map(fn ($item) => ['titulo' => $item['title'] ?? '', 'contenido' => $item['content'] ?? ''], array_slice(app(KnowledgeService::class)->search($topic), 0, 3));
            } catch (\Throwable) {
                // Datos no disponibles no se sustituyen con supuestos.
            }
        }

        return [
            'empresa' => ['nombre' => $identity['business_trade_name'], 'razon_social' => $identity['business_legal_name'], 'ruc' => $identity['business_ruc']],
            'contacto' => ['telefono' => $identity['telefono_contacto'] ?: null, 'correo' => $identity['email_contacto'] ?: null, 'horario' => $identity['contact_hours'] ?: null],
            'entrega' => ['cobertura' => $policy['delivery_area'], 'dias_minimos' => $policy['delivery_min_business_days'], 'dias_maximos' => $policy['delivery_max_business_days'], 'envio_gratis_activo' => $policy['free_shipping_enabled'], 'umbral_envio_gratis' => $policy['free_shipping_enabled'] ? $policy['free_shipping_threshold'] : null],
            'retiro' => ['habilitado' => $identity['pickup_enabled'], 'direccion' => $identity['pickup_enabled'] ? $identity['pickup_address'] : null, 'horario' => $identity['pickup_enabled'] ? ($identity['pickup_hours'] ?: null) : null],
            'politica_devolucion' => $identity['return_policy'] ?: null,
            'fuentes_adicionales' => $sources,
            'instruccion' => 'Si la información solicitada no aparece en estos datos o fuentes, indica que no puedes confirmarla y ofrece los canales de contacto configurados.',
        ];
    }
}
