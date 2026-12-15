<?php

declare(strict_types=1);

namespace App\Services\Chatbot\Tools;

use App\Models\Pedido;

class OrderStatusTool implements ToolInterface
{
    public function __construct(private ?int $verifiedCustomerId = null, private ?int $contactId = null) {}

    public function getName(): string
    {
        return 'consultar_estado_pedido';
    }

    public function getDescription(): string
    {
        return 'Consulta el estado de un pedido que pertenece al cliente autenticado. Sin sesión iniciada, indica que inicie sesión o contacte a un asesor; DNI, correo y teléfono no prueban identidad.';
    }

    public function getParametersSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => ['codigo_pedido' => ['type' => 'STRING', 'description' => 'Código exacto del pedido.']],
            'required' => ['codigo_pedido'],
        ];
    }

    public function execute(array $args): mixed
    {
        if (! $this->verifiedCustomerId) {
            return [
                'verificado' => false,
                'requiere_validacion_identidad' => true,
                'message' => 'Para proteger tu privacidad, inicia sesión en la tienda para consultar tus pedidos o contacta a un asesor por los canales oficiales.',
            ];
        }

        $code = ltrim(strtoupper(trim((string) ($args['codigo_pedido'] ?? ''))), '#');
        if (mb_strlen($code) < 3) {
            return ['verificado' => false, 'requiere_datos' => true, 'message' => 'Indica el código exacto de tu pedido.'];
        }

        $order = Pedido::with('envio')->where('usuario_id', $this->verifiedCustomerId)
            ->whereRaw('UPPER(codigo) = ?', [$code])->first();
        if (! $order) {
            return ['verificado' => false, 'message' => 'No se encontró ese pedido en tu cuenta. Verifica el código o contacta a un asesor.'];
        }

        $shipping = is_array($order->direccion_envio_snapshot) ? $order->direccion_envio_snapshot : [];

        return [
            'verificado' => true,
            'codigo' => $order->codigo,
            'estado' => $order->estado,
            'fecha_creacion' => $order->created_at?->format('Y-m-d H:i'),
            'total_pagado_formateado' => 'S/ '.number_format((float) $order->total, 2, '.', ','),
            'modalidad_entrega' => ($shipping['delivery_type'] ?? '') === 'tienda' ? 'Retiro en tienda' : 'Envío a domicilio',
            'distrito_destino' => $shipping['distrito'] ?? null,
            'courier' => $order->envio?->empresa_envio ?? $order->courier_name,
            'tracking' => $order->envio?->codigo_seguimiento ?? $order->tracking_number,
        ];
    }
}
