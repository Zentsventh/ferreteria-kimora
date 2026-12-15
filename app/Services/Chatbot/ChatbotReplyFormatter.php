<?php

declare(strict_types=1);

namespace App\Services\Chatbot;

/**
 * Normaliza la presentación final de las respuestas del asistente para cada canal (Web / WhatsApp),
 * eliminando marcas robóticas o restos de formato no deseado sin alterar enlaces ni montos en soles.
 */
class ChatbotReplyFormatter
{
    public function format(string $text, string $channel = 'web'): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        // Eliminar bloques de pensamiento si algún proveedor compatible con OpenAI los incluyó como etiquetas
        $clean = (string) preg_replace('/<think>.*?<\/think>/isu', '', $clean);

        // Limpiar encabezados Markdown ("### Título" -> "Título")
        $clean = (string) preg_replace('/^\s*#{1,6}\s+/mu', '', $clean);

        if ($channel === 'web') {
            // En el widget web de texto plano, quitar asteriscos dobles para que no se vean literales "**texto**"
            $clean = (string) preg_replace('/\*\*(.+?)\*\*/su', '$1', $clean);
            // Convertir enlaces Markdown "[Ver producto](https://...)" en texto legible con URL directa
            $clean = (string) preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/u', function (array $m): string {
                return str_contains($m[1], 'http') ? $m[2] : ($m[1].': '.$m[2]);
            }, $clean);
        } else {
            // En WhatsApp, "**texto**" se convierte a "*texto*" (negrita nativa de WhatsApp) y enlaces Markdown a URL directa
            $clean = (string) preg_replace('/\*\*(.+?)\*\*/su', '*$1*', $clean);
            $clean = (string) preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/u', function (array $m): string {
                return str_contains($m[1], 'http') ? $m[2] : ($m[1].': '.$m[2]);
            }, $clean);
        }

        // Evitar exceso de saltos de línea
        $clean = (string) preg_replace("/\n{3,}/u", "\n\n", $clean);

        return trim($clean);
    }
}
