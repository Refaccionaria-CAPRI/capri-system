<?php
// Copia este archivo como config.local.php y completa los valores de MariaDB.
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'capri',
        'user' => 'capri_app',
        'password' => 'CAMBIA_ESTA_CONTRASENA',
    ],
    // La API crea este administrador la primera vez que arranca.
    'admin' => [
        'username' => 'admin',
        'password' => 'CAMBIA_ESTA_CONTRASENA',
    ],
    // Pagos en línea con Stripe Checkout (opcional). Deja las llaves vacías para deshabilitarlos.
    // El webhook debe apuntar a: https://tu-dominio/api/index.php?ruta=stripe-webhook
    'stripe' => [
        'modo' => 'prueba', // Usa 'produccion' solo al publicar y con llaves sk_live_/rk_live_.
        'secret_key' => '',
        'webhook_secret' => '',
        'moneda' => 'mxn',
        'expiracion_minutos' => 30,
        // Vigencia de la referencia OXXO en días (1 a 7). Solo aplica con moneda mxn.
        'oxxo_expira_dias' => 3,
        // URL canónica sin diagonal final. HTTPS es obligatorio salvo localhost en modo prueba.
        'url_base' => '',
        // Solo para pruebas automatizadas contra un mock en localhost.
        // 'api_base' => 'http://127.0.0.1:8091',
    ],
    // CAPTCHA de Google reCAPTCHA v2 (checkbox). Nunca publiques la clave secreta.
    'recaptcha' => [
        'habilitado' => false,
        'site_key' => '',
        'secret_key' => '',
        // Permite omitir CAPTCHA solo desde localhost/loopback mientras se prueba.
        'permitir_sin_captcha_local' => true,
        // Agrega el dominio de producción y localhost cuando las claves estén registradas.
        'dominios' => ['localhost', '127.0.0.1'],
    ],
    // Facturación CFDI 4.0 (base sin timbrado real).
    // Completa los datos del emisor para poder generar el XML de las facturas.
    // No hay PAC real ni CSD en esta etapa; pac solo admite el proveedor
    // 'simulado' en modo 'prueba' para pruebas locales.
    'facturacion' => [
        'emisor' => [
            'rfc' => '',
            'nombre' => '',
            'regimen_fiscal' => '',
            'lugar_expedicion' => '',
            'serie' => 'FAC',
        ],
        'pac' => [
            'habilitado' => false,
            'proveedor' => '', // 'simulado' solo para pruebas locales en modo prueba.
            'modo' => 'prueba',
        ],
    ],
    // Correo transaccional (recuperación de contraseña y avisos de pedidos).
    // Con 'habilitado' en false los correos no se envían: se escriben en archivo_log
    // (útil en desarrollo). Para enviarlos, configura un servidor SMTP y activa habilitado.
    'mail' => [
        'habilitado' => false,
        'host' => '',
        'puerto' => 587,
        'usuario' => '',
        'password' => '',
        // 'tls' usa STARTTLS (normalmente puerto 587), 'ssl' usa TLS directo (puerto 465).
        // Usa '' solo con un servidor SMTP local sin cifrar.
        'seguridad' => 'tls',
        'remitente' => 'no-reply@capri.mx',
        'remitente_nombre' => 'Capri',
        'responder_a' => '',
        // URL canónica para enlaces de correo; HTTPS salvo localhost durante pruebas.
        'url_base' => '',
        // Archivo donde se registran los correos cuando 'habilitado' es false.
        // Si queda vacío se usa el directorio temporal del sistema.
        'archivo_log' => '',
        'timeout' => 10,
    ],
];
