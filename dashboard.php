<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');

$configPath = __DIR__ . '/api/config.local.php';
if (!is_file($configPath)) {
    http_response_code(503);
    exit('El panel no está disponible.');
}

$config = require $configPath;
if (!is_array($config) || !is_array($config['db'] ?? null)) {
    error_log('[Capri Dashboard] La configuración de MariaDB no es válida.');
    http_response_code(503);
    exit('No fue posible validar el acceso al panel.');
}

session_name('capri_session');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
ini_set('session.gc_maxlifetime', (string)(12 * 60 * 60));
session_set_cookie_params([
    'lifetime' => 12 * 60 * 60,
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
    'path' => '/',
]);
session_start();

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    header('Location: index.html?login=1', true, 302);
    exit;
}

try {
    $db = $config['db'];
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']),
        $db['user'],
        $db['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $stmt = $pdo->prepare('SELECT ROL, VERSION_SESION FROM USUARIOS WHERE ID_USUARIO = ? AND ESTADO = 1 LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
} catch (PDOException $e) {
    error_log('[Capri Dashboard] No se pudo validar la sesión: ' . $e->getMessage());
    http_response_code(503);
    exit('No fue posible validar el acceso al panel.');
}

$versionSesion = (int)($user['VERSION_SESION'] ?? 0);
if (!$user || $versionSesion <= 0 || (int)($_SESSION['version_sesion'] ?? 0) !== $versionSesion) {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: index.html?login=1', true, 302);
    exit;
}

if (($user['ROL'] ?? '') !== 'ADMIN') {
    http_response_code(403);
    exit('Acceso denegado.');
}

$dashboardPath = __DIR__ . '/dashboard.html';
if (!is_file($dashboardPath) || !is_readable($dashboardPath)) {
    error_log('[Capri Dashboard] No se pudo leer la vista del panel.');
    http_response_code(500);
    exit('El panel no está disponible.');
}
$dashboard = file_get_contents($dashboardPath);
if ($dashboard === false) {
    error_log('[Capri Dashboard] No se pudo cargar la vista del panel.');
    http_response_code(500);
    exit('El panel no está disponible.');
}
echo $dashboard;
