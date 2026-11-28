<?php

/*
|--------------------------------------------------------------------------
| Brevare AI Manager
|--------------------------------------------------------------------------
|
| Configuración del agente de ventas y administración por WhatsApp.
| La IA (Python + Ollama/DeepSeek) corre fuera de producción y consume
| trabajo a través del puente MCP; aquí solo viven las credenciales y los
| límites del lado Laravel.
|
*/

return [

    'enabled' => (bool) env('AI_MANAGER_ENABLED', false),

    /*
    | No envía nada a Meta: marca los mensajes salientes como enviados en la
    | base de datos. Solo para pruebas locales y staging.
    */
    'dry_run' => (bool) env('AI_MANAGER_DRY_RUN', false),

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Business Cloud API
    |--------------------------------------------------------------------------
    |
    | Dos números dentro de la misma WABA: uno comercial (clientes) y uno
    | privado (administración). Cada número se identifica por su
    | phone_number_id y usa su propio token, salvo que se reutilice uno.
    |
    */

    'whatsapp' => [
        'app_secret' => env('WHATSAPP_APP_SECRET'),

        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),

        'api_base' => env('WHATSAPP_API_BASE', 'https://graph.facebook.com'),

        'require_signature' => (bool) env('WHATSAPP_REQUIRE_SIGNATURE', true),

        'service_window_hours' => (int) env('WHATSAPP_SERVICE_WINDOW_HOURS', 24),

        'max_text_length' => 4096,

        'numbers' => [
            'commercial' => [
                'phone_number_id' => env('WHATSAPP_COMMERCIAL_PHONE_NUMBER_ID'),
                'token' => env('WHATSAPP_COMMERCIAL_TOKEN'),
                'display' => env('WHATSAPP_COMMERCIAL_DISPLAY'),
            ],
            'admin' => [
                'phone_number_id' => env('WHATSAPP_ADMIN_PHONE_NUMBER_ID'),
                'token' => env('WHATSAPP_ADMIN_TOKEN', env('WHATSAPP_COMMERCIAL_TOKEN')),
                'display' => env('WHATSAPP_ADMIN_DISPLAY'),
            ],
        ],

        /*
        | Números (en formato internacional sin +) que se tratan como
        | administrador principal. Cualquier otro remitente es cliente.
        */
        'admin_numbers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WHATSAPP_ADMIN_NUMBERS', '')),
        ))),

        'admin_display_name' => env('WHATSAPP_ADMIN_DISPLAY_NAME', 'Administrador'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Orquestador (laptop / agente externo)
    |--------------------------------------------------------------------------
    */

    'agent' => [
        'lease_seconds' => (int) env('AI_MANAGER_LEASE_SECONDS', 180),

        /*
        | Espera antes de responder para agrupar varios mensajes seguidos del
        | cliente en una sola respuesta.
        */
        'batch_wait_seconds' => (int) env('AI_MANAGER_BATCH_WAIT_SECONDS', 8),

        'max_attempts' => (int) env('AI_MANAGER_MAX_ATTEMPTS', 5),

        'max_tool_calls_per_run' => (int) env('AI_MANAGER_MAX_TOOL_CALLS', 12),

        /*
        | Números de familia/amistad que el agente nunca debe procesar.
        | Se pueden agregar también desde la tabla wa_contacts.is_personal.
        */
        'personal_numbers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AI_MANAGER_PERSONAL_NUMBERS', '')),
        ))),

        /*
        | Si el agente local no reclama el mensaje en este plazo, se envía una
        | respuesta de cortesía para no dejar al cliente en visto.
        */
        'offline_reply_delay_seconds' => (int) env('AI_MANAGER_OFFLINE_DELAY', 90),

        'offline_reply_enabled' => (bool) env('AI_MANAGER_OFFLINE_REPLY_ENABLED', true),

        'offline_reply' => env(
            'AI_MANAGER_OFFLINE_REPLY',
            '¡Hola! Gracias por escribir a Brevare. En un momento te atendemos.',
        ),

        'max_text_length' => 4096,
    ],

    /*
    |--------------------------------------------------------------------------
    | Modelos de IA
    |--------------------------------------------------------------------------
    |
    | Estrategia elegida: DeepSeek permitido como respaldo/principal remoto,
    | con Ollama + Qwen como opción local en la GPU.
    |
    */

    'llm' => [
        'preferred' => env('AI_MANAGER_LLM', 'ollama'),

        'ollama' => [
            'url' => env('OLLAMA_URL', 'http://127.0.0.1:11434'),
            'model' => env('OLLAMA_MODEL', 'qwen2.5:7b-instruct'),
            'timeout' => (int) env('OLLAMA_TIMEOUT', 120),
        ],

        'deepseek' => [
            'url' => env('DEEPSEEK_URL', 'https://api.deepseek.com'),
            'api_key' => env('DEEPSEEK_API_KEY'),
            'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
            'timeout' => (int) env('DEEPSEEK_TIMEOUT', 60),
        ],
    ],

    'reports' => [
        'timezone' => env('AI_MANAGER_TIMEZONE', 'America/Lima'),
        'currency' => 'PEN',
    ],

    /*
    |--------------------------------------------------------------------------
    | Datos de pago (Yape / Plin / transferencia)
    |--------------------------------------------------------------------------
    |
    | El agente solo informa estos datos; nunca inventa números ni titulares.
    |
    */

    'payment' => [
        'bank' => env('AI_MANAGER_PAY_BANK', 'BCP'),
        'account_type' => env('AI_MANAGER_PAY_ACCOUNT_TYPE', 'Cuenta Corriente Soles'),
        'account' => env('AI_MANAGER_PAY_ACCOUNT', '31007260777010'),
        'cci' => env('AI_MANAGER_PAY_CCI', '00231010726077701012'),
        'yape' => env('AI_MANAGER_PAY_YAPE', '902517849'),
        'holder' => env('AI_MANAGER_PAY_HOLDER', 'César Baca'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notificaciones al administrador
    |--------------------------------------------------------------------------
    |
    | Cada pedido creado se avisa por WhatsApp a estos números para que el
    | administrador verifique el pago. Si se deja vacío se usan los números
    | administradores de WhatsApp.
    |
    */

    'notifications' => [
        'admin_numbers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AI_MANAGER_NOTIFY_NUMBERS', '')),
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Visión (lectura de capturas de pago)
    |--------------------------------------------------------------------------
    */

    'vision' => [
        'enabled' => (bool) env('AI_MANAGER_VISION_ENABLED', true),
        'model' => env('OLLAMA_VISION_MODEL', 'qwen2.5vl:7b'),
        'max_image_bytes' => (int) env('AI_MANAGER_MEDIA_MAX_BYTES', 5_000_000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pedidos y ticket
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Campaña activa (para el panel de métricas)
    |--------------------------------------------------------------------------
    */

    'campaign' => [
        'product_id' => (int) env('AI_MANAGER_CAMPAIGN_PRODUCT_ID', 98),
        'slug' => env('AI_MANAGER_CAMPAIGN_SLUG', 'limpiavidrios-magnetico-doble-cara-cordon-seguridad'),
        'name' => env('AI_MANAGER_CAMPAIGN_NAME', 'Limpiavidrios Magnético Doble Cara'),
        'keyword' => env('AI_MANAGER_CAMPAIGN_KEYWORD', 'limpiavidrios'),
    ],

    'orders' => [
        'source' => 'whatsapp',
        'ticket_days' => (int) env('AI_MANAGER_TICKET_DAYS', 30),
        'warehouse' => [
            'name' => 'Recojo en almacén',
            'address' => 'On Apartments, Av. Los Topacios, La Victoria, Lima',
            'phone' => '900407353',
        ],
    ],

];
