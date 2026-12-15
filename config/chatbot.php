<?php

return [
    'model' => env('CHATBOT_MODEL', 'gemini-2.5-flash'),
    'temperature' => (float) env('CHATBOT_TEMPERATURE', 0.3),
    'max_output_tokens' => (int) env('CHATBOT_MAX_OUTPUT_TOKENS', 1200),
    'max_context_messages' => (int) env('CHATBOT_MAX_CONTEXT_MESSAGES', 12),
    'max_iterations' => (int) env('CHATBOT_MAX_ITERATIONS', 5),
    'provider_timeout_seconds' => (int) env('CHATBOT_PROVIDER_TIMEOUT', 15),
    'provider_connect_timeout_seconds' => (int) env('CHATBOT_PROVIDER_CONNECT_TIMEOUT', 4),
    'fast_social_replies' => (bool) env('CHATBOT_FAST_SOCIAL_REPLIES', true),
    'human_inactivity_resume_minutes' => (int) env('CHATBOT_HUMAN_INACTIVITY_RESUME_MINUTES', 120),
    'rate_limit_per_minute' => (int) env('CHATBOT_RATE_LIMIT_PER_MINUTE', 14),
    'instructions' => '',
    'fallback' => 'En este momento tengo una alta demanda y no pude completar tu consulta al instante. Por favor intenta nuevamente en unos segundos o escríbenos a nuestro WhatsApp oficial +51 988 262 351 o a ventas@kimora.pe.',
    'semantic_search' => (bool) env('CHATBOT_SEMANTIC_SEARCH', false),
    'embedding_model' => env('CHATBOT_EMBEDDING_MODEL', 'gemini-embedding-001'),
];
