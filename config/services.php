<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Asistente IA (Claude, de Anthropic): la clave se crea en platform.claude.com y va solo en el .env del servidor
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        // El más económico para empezar (claude-haiku-5-5); más capaz: claude-sonnet-5-5 o claude-opus-5-5
        'modelo' => env('ASISTENTE_MODELO', 'claude-haiku-5-5'),
        // Asistente de soporte del panel (diagnósticos con SQL de solo lectura): conviene uno más capaz
        'modelo_soporte' => env('ASISTENTE_MODELO_SOPORTE', 'claude-sonnet-5-5'),
        // Contar productos en una foto (inventario): necesita buena vista
        'modelo_conteo' => env('ASISTENTE_MODELO_CONTEO', 'claude-sonnet-5-5'),
        // Solo si se usa un proxy (normalmente vacío: va directo a api.anthropic.com)
        'base_url' => env('ANTHROPIC_BASE_URL'),
        // Tope de gasto de TODO el sistema en el mes (en dólares): llegando a él, el asistente se pausa hasta el mes siguiente
        'tope_mensual_usd' => (float) env('ASISTENTE_TOPE_USD', 20),
        // Preguntas al mes por empresa, si en el panel no se le puso otro límite
        'limite_empresa' => (int) env('ASISTENTE_LIMITE_EMPRESA', 100),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Consultas DNI (respaldo) y tipo de cambio SUNAT: https://apiperu.dev (token en "Api Tokens" de su panel)
    'apiperu' => [
        'token' => env('APIPERU_TOKEN'),
        'url' => env('APIPERU_URL', 'https://api.apiperu.dev'),
    ],

    // XML de las facturas de compra (con la Clave SOL principal del cliente): https://json.pe (token de su panel)
    // Centro de costo obligatorio en las compras con cuentas de gasto 62–68 (va en almaingr.IMP7). Se apaga con CENTRO_COSTO_COMPRAS=false
    'contabilidad' => [
        'centro_costo' => (bool) env('CENTRO_COSTO_COMPRAS', true),
    ],

    'jsonpe' => [
        'token' => env('JSONPE_TOKEN'),
        'url' => env('JSONPE_URL', 'https://api.json.pe/api'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // "Continuar con Google" en tushpa.app (Google One Tap). Vacío = no se muestra
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    // WhatsApp Business (API de Meta) del sistema: recordatorios de citas de las clínicas que no pusieron su propia cuenta
    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_id' => env('WHATSAPP_PHONE_ID'),
        'idioma' => env('WHATSAPP_IDIOMA', 'es'),
        'plantilla_paciente' => env('WHATSAPP_PLANTILLA_PACIENTE', 'recordatorio_cita'),
        'plantilla_doctor' => env('WHATSAPP_PLANTILLA_DOCTOR', 'agenda_doctor'),
    ],

    // Monitor de errores: avisa al Telegram del dueño cuando el sistema falla en alguna empresa. Vacío = solo se anota en el panel
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
        // Bot de los recordatorios de citas a los doctores (gratis). Si no se crea uno propio, se usa el de arriba
        'citas_token' => env('TELEGRAM_CITAS_BOT_TOKEN'),
        // RUC de las empresas propias (además de la de cada marca) que mandan sus comprobantes por el bot a los
        // clientes que usan el sistema. Separados por coma
        'emisores' => env('TELEGRAM_EMISORES', '20614580063'),
    ],

    // Cobro en línea del servicio TUSHPA (tarjeta, Yape y billeteras con QR) a las empresas que le pagan al dueño del
    // sistema. Llaves de prueba (pk_test / sk_test) o de producción (pk_live / sk_live) del CulqiPanel → Desarrollo → API Keys
    'culqi' => [
        // Apagado mientras no se use: aunque haya llaves, no se muestra "Pagar en línea" (CULQI_ACTIVO=true para prenderlo)
        'activo' => (bool) env('CULQI_ACTIVO', false),
        'publica' => env('CULQI_PUBLIC_KEY'),
        'privada' => env('CULQI_SECRET_KEY'),
    ],

    // Avisos al celular del mozo (Web Push). Las claves las crea: php artisan push:claves
    'push' => [
        'publica' => env('VAPID_PUBLIC_KEY'),
        'privada' => env('VAPID_PRIVATE_KEY'),
        'contacto' => env('VAPID_SUBJECT', 'mailto:soporte@tushpa.app'),
    ],

    // Buzón SOL de SUNAT (deploy/buzon-sol). Vacío = entra por el Menú SOL; si SUNAT cambia su entrada, se pone aquí la
    // dirección de su página de ingreso (la que abre el Menú SOL en el navegador)
    'sunat_buzon' => [
        'login_url' => env('SUNAT_BUZON_LOGIN_URL'),
        // Puente en Perú solo para la casilla de SUNAFIL (si no carga desde un servidor de otro país): socks5://host:puerto o http://host:puerto
        'proxy_sunafil' => env('SUNAFIL_PROXY'),
        // Apagado: SUNAFIL no responde a servidores fuera del Perú. Se prende cuando haya puente (SUNAFIL_PROXY)
        'sunafil_activo' => (bool) env('SUNAFIL_ACTIVO', false),
    ],

];
