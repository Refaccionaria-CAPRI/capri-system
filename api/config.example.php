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
        'secret_key' => '',
        'webhook_secret' => '',
        'moneda' => 'mxn',
        'expiracion_minutos' => 30,
        // Vigencia de la referencia OXXO en días (1 a 7). Solo aplica con moneda mxn.
        'oxxo_expira_dias' => 3,
        // URL pública del sitio sin diagonal final. Ejemplo: https://capri.mx
        // Si queda vacía se deduce del dominio de la solicitud.
        'url_base' => '',
        // Solo para pruebas automatizadas contra un servidor simulado de Stripe.
        // En producción no lo definas: se usa https://api.stripe.com.
        // 'api_base' => 'http://127.0.0.1:8091',
    ],
];
