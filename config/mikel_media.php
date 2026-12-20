<?php

return [
    'ai' => [
        // Supported: omniroute | openai | gemini | anthropic | heuristic
        'provider' => env('MIKEL_AI_PROVIDER', 'heuristic'),
        'base_url' => rtrim((string) env('MIKEL_AI_BASE_URL', ''), '/'),
        'model' => env('MIKEL_AI_MODEL', ''),
        'api_key' => env('MIKEL_AI_API_KEY', ''),
        'timeout' => (int) env('MIKEL_AI_TIMEOUT', 45),
        // Optional Cloudflare Access Service Token headers for Zero Trust-protected gateways (e.g. OmniRoute)
        'cf_access_client_id' => env('MIKEL_AI_CF_ACCESS_CLIENT_ID', ''),
        'cf_access_client_secret' => env('MIKEL_AI_CF_ACCESS_CLIENT_SECRET', ''),
    ],

    'webhook_secret' => env('MIKEL_WEBHOOK_SECRET', ''),

    'twenty' => [
        'api_url' => rtrim((string) env('MIKEL_TWENTY_API_URL', 'http://host.docker.internal:3007'), '/'),
        'api_key' => (string) env('MIKEL_TWENTY_API_KEY', ''),
        'calcom_secret' => (string) env('MIKEL_CALCOM_WEBHOOK_SECRET', ''),
    ],

    'pitchseal' => [
        'api_url' => rtrim((string) env('MIKEL_PITCHSEAL_API_URL', 'http://pitchseal:8080'), '/'),
        'public_url' => rtrim((string) env('MIKEL_PITCHSEAL_PUBLIC_URL', 'https://proposals.mikel.media'), '/'),
        'webhook_secret' => (string) env('MIKEL_PITCHSEAL_WEBHOOK_SECRET', ''),
        'booking_url' => (string) env('MIKEL_CALCOM_BOOKING_URL', 'https://cal.com/mikelmartinez'),
        'auto_send_invoice' => (bool) env('MIKEL_PITCHSEAL_AUTO_SEND_INVOICE', true),
    ],

    'telegram' => [
        'bot_token' => (string) env('MIKEL_TELEGRAM_BOT_TOKEN', ''),
        'chat_id' => (string) env('MIKEL_TELEGRAM_CHAT_ID', ''),
        'enabled' => (bool) env('MIKEL_TELEGRAM_ENABLED', true),
    ],

    'retainers' => [
        'default_min_balance' => (float) env('MIKEL_EVERGREEN_MIN_BALANCE', 250),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mikel Media Base Service Catalog
    |--------------------------------------------------------------------------
    | Seeded into Invoice Ninja's `products` table via `php artisan mikel:seed-services`.
    | Any additional services created directly inside Invoice Ninja's UI are also
    | automatically read by the AI Proposal Engine!
    */
    'services' => [
        [
            'product_key' => 'MM-SOCIAL-ESENCIAL',
            'name' => 'Redes Sociales — Plan Esencial',
            'category' => 'redes_sociales',
            'billing_cycle' => 'monthly',
            'price' => 650.00,
            'notes' => "Plan mensual de manejo de redes sociales (2 redes: Instagram + Facebook).\nIncluye: 12 publicaciones/mes, 2 reels editados, 8 stories, respuesta a comentarios L–V y reporte mensual.",
            'keywords' => ['redes', 'social media', 'instagram', 'facebook', 'publicaciones', 'posts', 'stories', 'manejo de redes', 'basico', 'esencial'],
        ],
        [
            'product_key' => 'MM-SOCIAL-CRECIMIENTO',
            'name' => 'Redes Sociales — Plan Crecimiento',
            'category' => 'redes_sociales',
            'billing_cycle' => 'monthly',
            'price' => 1150.00,
            'notes' => "Plan mensual de crecimiento en redes (3 redes: Instagram, Facebook + TikTok).\nIncluye: 16 publicaciones/mes, 4 reels editados, 12 stories, 1 sesión de grabación (2h), mensajes y comentarios L–V, reporte + llamada mensual.",
            'keywords' => ['redes', 'tiktok', 'reels', 'grabacion', 'crecimiento', 'social media', 'contenido mensual', 'varias redes'],
        ],
        [
            'product_key' => 'MM-SOCIAL-ESCALA',
            'name' => 'Redes Sociales — Plan Escala',
            'category' => 'redes_sociales',
            'billing_cycle' => 'monthly',
            'price' => 1850.00,
            'notes' => "Plan mensual agresivo (4 redes: IG, FB, TikTok + LinkedIn o YouTube Shorts).\nIncluye: 20 publicaciones/mes, 8 reels editados, stories diarias L–V, 2 sesiones de grabación, gestión L–S, estrategia y reporte quincenal.",
            'keywords' => ['escala', 'linkedin', 'youtube shorts', 'agresivo', 'diario', '2 sesiones', 'full redes', 'corporativo redes'],
        ],
        [
            'product_key' => 'MM-ADS-META',
            'name' => 'Manejo de Anuncios — Meta Ads',
            'category' => 'mercadeo',
            'billing_cycle' => 'monthly',
            'price' => 400.00,
            'notes' => "Gestión semanal de campañas en Meta Ads (Facebook + Instagram).\nHasta 2 campañas activas, pauta hasta $1,000/mes (pauta pagada directo a Meta), optimización semanal y reporte mensual.",
            'keywords' => ['meta ads', 'facebook ads', 'instagram ads', 'anuncios', 'pauta', 'publicidad', 'mercadeo', 'campanas', 'leads'],
        ],
        [
            'product_key' => 'MM-ADS-OMNICHANNEL',
            'name' => 'Manejo de Anuncios — Meta + Google Ads',
            'category' => 'mercadeo',
            'billing_cycle' => 'monthly',
            'price' => 650.00,
            'notes' => "Gestión integral de Meta Ads + Google Ads.\nHasta 5 campañas activas, pauta hasta $3,000/mes, píxel y conversiones, pruebas A/B de creativos y reporte quincenal.",
            'keywords' => ['google ads', 'sem', 'search', 'meta y google', 'conversiones', 'pixel', 'embudo', 'mercadeo digital', 'trafico'],
        ],
        [
            'product_key' => 'MM-ADS-SETUP',
            'name' => 'Setup Inicial de Campañas y Píxel',
            'category' => 'mercadeo',
            'billing_cycle' => 'one_time',
            'price' => 350.00,
            'notes' => "Configuración inicial de Business Manager, Píxel/CAPI, eventos de conversión y arquitectura de campañas. Bonificado ($0) al combinarse con un plan de Redes Sociales.",
            'keywords' => ['setup anuncios', 'pixel', 'configuracion campanas'],
        ],
        [
            'product_key' => 'MM-REELS-ADDON',
            'name' => 'Pack 4 Reels Adicionales',
            'category' => 'contenido',
            'billing_cycle' => 'monthly',
            'price' => 450.00,
            'notes' => "4 videos cortos verticales adicionales al mes optimizados para alcance orgánico y pauta.",
            'keywords' => ['reels', 'video corto', 'tiktok', 'contenido', 'creacion de contenido', 'shorts'],
        ],
        [
            'product_key' => 'MM-VIDEO-ADS-PACK',
            'name' => 'Producción de Video para Anuncios (3 Videos)',
            'category' => 'contenido',
            'billing_cycle' => 'one_time',
            'price' => 1200.00,
            'notes' => "3 videos terminados diseñados para anuncios (dos de 60s y uno de 30s).\nIncluye libreto, storyboard aprobado antes de grabar, grabación, edición y 1 ronda de cambios por video.",
            'keywords' => ['video para anuncios', 'comercial', 'guion', 'storyboard', 'produccion de video', 'video promocional', 'creacion de contenido'],
        ],
        [
            'product_key' => 'MM-EVENTO-VIDEO-FOTO',
            'name' => 'Cobertura de Evento en Video y Foto',
            'category' => 'contenido',
            'billing_cycle' => 'one_time',
            'price' => 397.00,
            'notes' => "Cobertura audiovisual completa de evento: video horizontal en alta calidad, clips verticales para Reels/TikTok/Stories y galería de fotos editadas.",
            'keywords' => ['evento', 'cobertura', 'actividad', 'recap', 'video y foto'],
        ],
        [
            'product_key' => 'MM-PODCAST-CAM',
            'name' => 'Grabación Mensual de Podcast (4 Sesiones)',
            'category' => 'contenido',
            'billing_cycle' => 'monthly',
            'price' => 150.00,
            'notes' => "Servicio mensual de camarógrafo con equipo propio: 4 sesiones de 1 hora al mes, entrega con corrección de color lista para edición.",
            'keywords' => ['podcast', 'episodio', 'camarografo', 'grabacion podcast'],
        ],
        [
            'product_key' => 'MM-FOTO-SESION',
            'name' => 'Sesión de Fotografía Profesional (2 Horas)',
            'category' => 'fotografia',
            'billing_cycle' => 'one_time',
            'price' => 350.00,
            'notes' => "Sesión fotográfica comercial/marca personal (2 horas) con dirección visual, selección y entrega editada en alta resolución lista para web y redes.",
            'keywords' => ['fotos', 'fotografia', 'sesion de fotos', 'branding photos', 'retratos', 'catalogo foto'],
        ],
        [
            'product_key' => 'MM-WEB-LANDING',
            'name' => 'Landing Page de Conversión',
            'category' => 'web',
            'billing_cycle' => 'one_time',
            'price' => 750.00,
            'notes' => "Diseño y desarrollo de landing page de alto impacto orientada a leads/ventas.\nIncluye copy estructurado, formulario/WhatsApp, analítica/píxel y versión móvil optimizada.",
            'keywords' => ['landing', 'landing page', 'pagina de aterrizaje', 'captura de leads', 'embudo web'],
        ],
        [
            'product_key' => 'MM-WEB-CORP',
            'name' => 'Sitio Web Corporativo (Hasta 5 Secciones)',
            'category' => 'web',
            'billing_cycle' => 'one_time',
            'price' => 1800.00,
            'notes' => "Sitio web completo a medida (hasta 5 páginas), diseño responsive, SEO técnico inicial, integración de formularios/CRM y capacitación de uso.",
            'keywords' => ['pagina web', 'sitio web', 'website', 'web corporativa', 'rediseño web', 'portal web'],
        ],
        [
            'product_key' => 'MM-TALLER-IA',
            'name' => 'Taller Corporativo / Comunitario (90 min)',
            'category' => 'talleres',
            'billing_cycle' => 'one_time',
            'price' => 450.00,
            'notes' => "Taller práctico presencial o virtual de 90 minutos en español (IA aplicada, ciberseguridad/prevención de fraudes o manejo de redes sociales).",
            'keywords' => ['taller', 'charla', 'capacitacion', 'workshop', 'ia', 'ciberseguridad', 'seminario'],
        ],
    ],
];
