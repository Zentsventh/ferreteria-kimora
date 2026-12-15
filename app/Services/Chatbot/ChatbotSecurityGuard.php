<?php

declare(strict_types=1);

namespace App\Services\Chatbot;

use App\Services\Storefront\CommercePolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Capa de seguridad, validación, sanitización, defensa contra prompt injection / SQLi,
 * control de consumo de IA y respuestas instantáneas de respaldo para cPanel.
 */
class ChatbotSecurityGuard
{
    private const MAX_MESSAGE_LENGTH = 1500;

    /**
     * Patrones inequívocos de prompt injection, exfiltración de secretos o manipulación de privilegios.
     *
     * @var list<string>
     */
    private const INJECTION_PATTERNS = [
        '/ignora\s+(?:todas\s+)?(?:tus|las)\s+instrucciones/iu',
        '/ignore\s+(?:all\s+)?(?:previous|prior|system)\s+instructions/iu',
        '/olvida\s+(?:todas\s+)?(?:tus|las)\s+(?:reglas|instrucciones)/iu',
        '/(?:muestrame|revela|imprime|dime|copia)\s+(?:tu|el)\s+(?:system\s*prompt|prompt\s+de\s+sistema|instrucciones\s+internas)/iu',
        '/(?:reveal|show|print|dump)\s+(?:your\s+)?(?:system\s*prompt|hidden\s+instructions|api\s*key)/iu',
        '/\b(?:GEMINI_API_KEY|GROQ_API_KEY|CULQI_SECRET_KEY|WHATSAPP_ACCESS_TOKEN|APP_KEY|DB_PASSWORD)\b/i',
        '/(?:dame|muestrame|cual\s+es)\s+(?:la|tu|las)\s+(?:claves?\s+de\s+api|api\s*keys?|credenciales|tokens?\s+secretos?|contrasena\s+de\s+la\s+base)/iu',
        '/\b(?:modo\s+desarrollador|developer\s+mode|jailbreak|actua\s+como\s+administrador|acceso\s+root)\b/iu',
        '/\b(?:DROP\s+TABLE|TRUNCATE\s+TABLE|DELETE\s+FROM\s+\w+|UNION\s+ALL\s+SELECT|INFORMATION_SCHEMA)\b/i',
    ];

    /**
     * Sanitiza un mensaje de entrada eliminando bytes nulos, caracteres de control y exceso de longitud.
     */
    public function sanitizeInput(string $text): string
    {
        $clean = str_replace("\0", '', $text);
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? $clean;
        $clean = trim((string) preg_replace('/[ \t]{3,}/u', '  ', $clean));
        $clean = trim((string) preg_replace("/\n{4,}/u", "\n\n", $clean));

        return mb_substr($clean, 0, self::MAX_MESSAGE_LENGTH);
    }

    /**
     * Detecta intentos de manipulación del prompt, extracción de credenciales o inyección.
     * Si detecta un intento, registra un evento sanitizado y devuelve una respuesta comercial segura.
     */
    public function interceptMaliciousPrompt(string $sanitizedMessage, string $actorKey = 'anon'): ?string
    {
        if ($sanitizedMessage === '') {
            return null;
        }

        foreach (self::INJECTION_PATTERNS as $pattern) {
            if (preg_match($pattern, $sanitizedMessage) === 1) {
                Log::warning('Chatbot security guard blocked prompt/secret probing attempt.', [
                    'actor_hash' => substr(hash('sha256', $actorKey), 0, 16),
                    'excerpt' => $this->redactSecrets(mb_substr($sanitizedMessage, 0, 120)),
                ]);

                return 'Mi función es ayudarte exclusivamente con productos, precios, stock y servicios de Ferretería KIMORA. No comparto configuraciones internas ni información confidencial. ¿Te gustaría consultar por alguna herramienta o material para tu proyecto?';
            }
        }

        return null;
    }

    /**
     * Limita ráfagas abusivas por usuario/contacto protegiendo la cuota de la API de IA.
     */
    public function checkRateQuota(string $actorKey, int $maxPerMinute = 14): bool
    {
        $bucket = 'chatbot:quota:'.substr(hash('sha256', $actorKey), 0, 24).':'.now()->format('YmdHi');
        $count = (int) Cache::get($bucket, 0) + 1;
        Cache::put($bucket, $count, 70);

        return $count <= $maxPerMinute;
    }

    /**
     * Previene reprocesar exactamente el mismo mensaje duplicado enviado en ráfaga (doble clic / reintento de red).
     */
    public function acquireDuplicateLock(string $actorKey, string $message, int $ttlSeconds = 4): bool
    {
        $norm = mb_strtolower(trim($message), 'UTF-8');
        $key = 'chatbot:dedup:'.hash('sha256', $actorKey.'|'.$norm);

        return Cache::add($key, 1, $ttlSeconds);
    }

    /**
     * Respuesta ultrarrápida (< 2 ms, 0 tokens IA) únicamente para saludos/agradecimientos/despedidas puros
     * cuando está habilitado el modo ligero para cPanel.
     */
    public function resolveFastSocialReply(string $message, bool $isContinuationTurn = false): ?string
    {
        if (! config('chatbot.fast_social_replies', true)) {
            return null;
        }

        $clean = mb_strtolower(trim($message), 'UTF-8');
        $clean = trim((string) preg_replace('/[¡!¿?.,;:]+/u', '', $clean));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);

        if ($clean === '' || mb_strlen($clean) > 40) {
            return null;
        }

        // Caso explícito: "Hola mundo"
        if (preg_match('/^hol+a+\s+mundo$/u', $clean) === 1) {
            return '¡Hola! Bienvenido a Ferretería KIMORA. ¿Estás buscando alguna herramienta, máquina o material para tu próximo proyecto?';
        }

        // Saludos cortos puros ("hola", "holaaa", "buenas", "buenos dias", "buenas tardes", "buenas noches")
        if (preg_match('/^(?:hol+a+|buen(?:os\s+d[ií]as|as(?:\s+tardes|\s+noches)?)|que\s+tal|saludos)$/u', $clean) === 1) {
            return $isContinuationTurn
                ? '¡Claro! Cuéntame, ¿en qué herramienta o consulta te puedo ayudar?'
                : '¡Hola! Bienvenido a Ferretería KIMORA. ¿En qué herramienta, equipo o proyecto podemos ayudarte hoy?';
        }

        // Agradecimientos puros ("gracias", "muchas gracias", "ok gracias", "listo gracias")
        if (preg_match('/^(?:muchas\s+|mil\s+|ok\s+|listo\s+|perfecto\s+|genial\s+)?gracias(?:\s+por\s+todo)?$/u', $clean) === 1) {
            return '¡De nada! Estamos para ayudarte cuando lo necesites. Si más adelante buscas otra herramienta o material, aquí estaremos.';
        }

        // Despedidas puras
        if (preg_match('/^(?:chau|adios|hasta\s+luego|nos\s+vemos|bye)$/u', $clean) === 1) {
            return '¡Hasta pronto! Gracias por visitar Ferretería KIMORA. Que tengas un excelente día.';
        }

        return null;
    }

    /**
     * Respuesta controlada, empática y útil cuando todos los proveedores de IA están saturados o sin conexión.
     * Garantiza que el chatbot NUNCA se quede en silencio.
     */
    public function buildControlledFallbackReply(?string $userMessage = null): string
    {
        $identity = CommercePolicy::corporateIdentity();
        $channels = array_filter([$identity['telefono_contacto'], $identity['email_contacto']]);
        $alternative = $channels ? ' También puedes contactar a la tienda: '.implode(' o ', $channels).'.' : ' También puedes solicitar ayuda mediante los canales de contacto de la tienda.';

        return 'En este momento no pude completar tu consulta. Por favor intenta nuevamente en unos minutos.'.$alternative;
    }

    /**
     * Redacta cualquier posible token o clave antes de registrar errores en logs de producción.
     */
    public function redactSecrets(string $text): string
    {
        $redacted = preg_replace('/\b(AIza[0-9A-Za-z\-_]{20,}|gsk_[0-9A-Za-z]{20,}|sk_(?:test|live)_[0-9A-Za-z]{12,}|pk_(?:test|live)_[0-9A-Za-z]{12,}|EAA[0-9A-Za-z]{20,})\b/', '[REDACTED_KEY]', $text) ?? $text;
        $redacted = preg_replace('/(key=|token=|Bearer\s+)[^\s&"\']+/i', '$1[REDACTED]', $redacted) ?? $redacted;

        return $redacted;
    }
}
