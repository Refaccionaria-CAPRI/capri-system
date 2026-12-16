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
];
