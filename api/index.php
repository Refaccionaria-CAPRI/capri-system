<?php
declare(strict_types=1);

require_once __DIR__ . '/cfdi.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000');
}

function responder(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function obtenerJson(): array
{
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

function rotarCsrfToken(): string
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['csrf_token'];
}

function validarCsrf(): void
{
    $metodo = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($metodo, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return;
    // El webhook de Stripe se autentica con la firma Stripe-Signature, no con sesión.
    if ((string)($_GET['ruta'] ?? '') === 'stripe-webhook') return;
    $enviado = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($enviado === '' || !hash_equals(csrfToken(), $enviado)) {
        responder(419, ['error' => 'La sesión expiró o la solicitud no es válida. Recarga la página e inténtalo de nuevo.']);
    }
}

function ipCliente(): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'desconocida'));
    return $ip !== '' ? substr($ip, 0, 45) : 'desconocida';
}

function detectarMimeImagen(string $ruta): ?string
{
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($ruta);
        if (is_string($mime) && $mime !== '') return $mime;
    }
    $info = @getimagesize($ruta);
    return is_array($info) && !empty($info['mime']) ? (string)$info['mime'] : null;
}

function usuarioSesion(PDO $pdo): ?array
{
    if (empty($_SESSION['user_id'])) return null;
    $stmt = $pdo->prepare('SELECT U.ID_USUARIO, U.NOMBRE_USUARIO, U.ROL, U.ID_CLIENTE, U.FOTO_PERFIL, U.VERSION_SESION, C.NOMBRE_CLIENTE, C.CORREO_CLIENTE, C.RFC_CLIENTE, C.CONTACTO_CLIENTE, C.DIRECCION_CLIENTE FROM USUARIOS U LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE U.ID_USUARIO = ? AND U.ESTADO = 1 LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user) return null;
    $versionSesion = (int)($user['VERSION_SESION'] ?? 0);
    if ($versionSesion <= 0 || (int)($_SESSION['version_sesion'] ?? 0) !== $versionSesion) {
        $_SESSION = [];
        session_regenerate_id(true);
        rotarCsrfToken();
        return null;
    }
    return $user ?: null;
}

function usuarioAutenticadoRequerido(PDO $pdo): array
{
    $user = usuarioSesion($pdo);
    if (!$user) responder(401, ['error' => 'Se requiere iniciar sesión.']);
    return $user;
}

function usuarioAdminRequerido(PDO $pdo): array
{
    $user = usuarioAutenticadoRequerido($pdo);
    if (($user['ROL'] ?? '') !== 'ADMIN') responder(403, ['error' => 'Se requiere una sesión de administrador.']);
    return $user;
}

function datosSesion(array $user): array
{
    $esCliente = ($user['ROL'] ?? '') === 'CLIENTE';
    return [
        'authenticated' => true,
        'usuario' => ($user['NOMBRE_CLIENTE'] ?? '') ?: ($user['NOMBRE_USUARIO'] ?? ''),
        'email' => $esCliente ? (($user['CORREO_CLIENTE'] ?? '') ?: ($user['NOMBRE_USUARIO'] ?? '')) : '',
        'rol' => $user['ROL'] ?? '',
        'telefono' => $esCliente ? ($user['CONTACTO_CLIENTE'] ?? '') : '',
        'direccion' => $esCliente ? ($user['DIRECCION_CLIENTE'] ?? '') : '',
        'rfc' => $esCliente ? ($user['RFC_CLIENTE'] ?? '') : '',
        'foto' => (string)($user['FOTO_PERFIL'] ?? ''),
        'csrfToken' => csrfToken(),
    ];
}

function eliminarFotoPerfilAnterior(?string $ruta): void
{
    $ruta = trim((string)$ruta);
    if ($ruta === '' || str_contains($ruta, '..') || !preg_match('#^uploads/perfiles/[A-Za-z0-9][A-Za-z0-9._-]*$#', $ruta)) return;
    $absoluta = dirname(__DIR__) . '/' . $ruta;
    if (is_file($absoluta) && !@unlink($absoluta)) {
        error_log('[Capri API] No se pudo eliminar la foto de perfil reemplazada.');
    }
}

function obtenerPerfilCliente(PDO $pdo, array $user): array
{
    $foto = (string)($user['FOTO_PERFIL'] ?? '');
    $esCliente = ($user['ROL'] ?? '') === 'CLIENTE';
    $fiscalVacio = [
        'rfc' => '',
        'razonSocial' => '',
        'regimen' => '',
        'cp' => '',
        'calle' => '',
        'colonia' => '',
        'correoFiscal' => '',
    ];
    $actividadVacia = [
        'pedidos' => 0,
        'pedidosPendientes' => 0,
        'facturas' => 0,
        'gastoTotal' => 0.0,
        'ultimoPedido' => '',
        'miembroDesde' => '',
    ];
    if (!$esCliente) {
        return [
            'nombre' => (string)($user['NOMBRE_USUARIO'] ?? ''),
            'email' => '',
            'telefono' => '',
            'direccion' => '',
            'rfc' => '',
            'rol' => (string)($user['ROL'] ?? ''),
            'foto' => $foto,
            'fiscal' => $fiscalVacio,
            'actividad' => $actividadVacia,
            'correoPendiente' => null,
        ];
    }

    $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT C.ID_CLIENTE, C.ID_DATOS_FISCALES, C.NOMBRE_CLIENTE, C.CORREO_CLIENTE, C.RFC_CLIENTE,
                C.CONTACTO_CLIENTE, C.DIRECCION_CLIENTE, C.FECHA_REGISTRO,
                DF.RFC AS DF_RFC, DF.RAZON_SOCIAL, DF.REGIMEN_FISCAL, DF.CP, DF.CALLE, DF.COLONIA, DF.CORREO_FISCAL
         FROM CLIENTES C
         LEFT JOIN DATOS_FISCALES DF ON DF.ID_DATOS_FISCALES = C.ID_DATOS_FISCALES
         WHERE C.ID_CLIENTE = ? LIMIT 1'
    );
    $stmt->execute([$clienteId]);
    $cliente = $stmt->fetch() ?: [];

    $rfcCliente = strtoupper(trim((string)($cliente['RFC_CLIENTE'] ?? '')));
    $rfcFiscal = strtoupper(trim((string)($cliente['DF_RFC'] ?? '')));
    $fiscal = [
        'rfc' => $rfcFiscal !== '' ? $rfcFiscal : $rfcCliente,
        'razonSocial' => (string)($cliente['RAZON_SOCIAL'] ?? ''),
        'regimen' => (string)($cliente['REGIMEN_FISCAL'] ?? ''),
        'cp' => (string)($cliente['CP'] ?? ''),
        'calle' => (string)($cliente['CALLE'] ?? ''),
        'colonia' => (string)($cliente['COLONIA'] ?? ''),
        'correoFiscal' => (string)($cliente['CORREO_FISCAL'] ?? ''),
    ];
    $actividad = $actividadVacia;
    $actividad['miembroDesde'] = !empty($cliente['FECHA_REGISTRO'])
        ? date('Y-m-d', strtotime((string)$cliente['FECHA_REGISTRO']))
        : '';
    if ($clienteId > 0) {
        $resumen = $pdo->prepare(
            "SELECT COUNT(*) AS pedidos,
                    SUM(CASE WHEN UPPER(p.ESTADO_PEDIDO) = 'PENDIENTE' THEN 1 ELSE 0 END) AS pendientes,
                    COALESCE(SUM(CASE WHEN UPPER(p.ESTADO_PEDIDO) <> 'CANCELADO' THEN vt.TOTAL ELSE 0 END), 0) AS gasto,
                    MAX(CASE WHEN UPPER(p.ESTADO_PEDIDO) <> 'CANCELADO' THEN DATE(p.FECHA_PEDIDO) END) AS ultimo
             FROM PEDIDOS p
             LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
             WHERE p.ID_CLIENTE = ?"
        );
        $resumen->execute([$clienteId]);
        $filaResumen = $resumen->fetch() ?: [];
        $actividad['pedidos'] = (int)($filaResumen['pedidos'] ?? 0);
        $actividad['pedidosPendientes'] = (int)($filaResumen['pendientes'] ?? 0);
        $actividad['gastoTotal'] = round((float)($filaResumen['gasto'] ?? 0), 2);
        $actividad['ultimoPedido'] = !empty($filaResumen['ultimo'])
            ? date('Y-m-d', strtotime((string)$filaResumen['ultimo']))
            : '';
        $facturas = $pdo->prepare(
            "SELECT COUNT(*) FROM FACTURA f
             JOIN PEDIDOS p ON p.ID_PEDIDO = f.ID_PEDIDO
             WHERE p.ID_CLIENTE = ? AND UPPER(f.ESTADO_FACTURA) <> 'CANCELADA'"
        );
        $facturas->execute([$clienteId]);
        $actividad['facturas'] = (int)$facturas->fetchColumn();
    }

    $correoPendiente = null;
    try {
        $pendiente = $pdo->prepare(
            'SELECT CORREO_NUEVO, FECHA_EXPIRACION FROM CAMBIO_CORREO
             WHERE ID_USUARIO = ? AND FECHA_USO IS NULL AND FECHA_EXPIRACION >= NOW()
             ORDER BY ID_CAMBIO DESC LIMIT 1'
        );
        $pendiente->execute([(int)($user['ID_USUARIO'] ?? 0)]);
        $filaPendiente = $pendiente->fetch();
        if ($filaPendiente) {
            $correoPendiente = [
                'correo' => (string)$filaPendiente['CORREO_NUEVO'],
                'expira' => date('Y-m-d H:i', strtotime((string)$filaPendiente['FECHA_EXPIRACION'])),
            ];
        }
    } catch (PDOException $e) {
        // La migración 012_perfil_integral.sql aún no se aplica: el resto del perfil sigue disponible.
        $correoPendiente = null;
    }

    return [
        'nombre' => (string)($cliente['NOMBRE_CLIENTE'] ?? ($user['NOMBRE_USUARIO'] ?? '')),
        'email' => (string)(($cliente['CORREO_CLIENTE'] ?? '') ?: ($user['NOMBRE_USUARIO'] ?? '')),
        'telefono' => (string)($cliente['CONTACTO_CLIENTE'] ?? ''),
        'direccion' => (string)($cliente['DIRECCION_CLIENTE'] ?? ''),
        'rfc' => $rfcCliente !== '' ? $rfcCliente : $rfcFiscal,
        'rol' => 'CLIENTE',
        'foto' => $foto,
        'fiscal' => $fiscal,
        'actividad' => $actividad,
        'correoPendiente' => $correoPendiente,
    ];
}

function folioPedido(int|string $id): string { return 'PED-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT); }
function folioFactura(int|string $id): string { return 'FAC-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT); }
function folioOC(int|string $id): string { return 'OC-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT); }
function idDesdeFolio(string $folio, string $prefix): ?int
{
    $folio = trim(strtoupper($folio));
    if (preg_match('/^\d+$/', $folio)) return (int)$folio;
    if (!str_starts_with($folio, $prefix)) return null;
    $sufijo = substr($folio, strlen($prefix));
    if (!preg_match('/^\d+$/', $sufijo)) return null;
    $n = (int)$sufijo;
    return $n > 0 ? $n : null;
}

function fechaISOValida(string $fecha): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
    return $d !== false && $d->format('Y-m-d') === $fecha;
}

function longitudTexto(string $valor): int
{
    return function_exists('mb_strlen') ? mb_strlen($valor, 'UTF-8') : strlen($valor);
}

function enteroEnRango(mixed $valor, int $min, int $max): ?int
{
    if (is_int($valor)) return ($valor >= $min && $valor <= $max) ? $valor : null;
    if (!is_string($valor)) return null;
    $valor = trim($valor);
    if (!preg_match('/^\d{1,10}$/', $valor)) return null;
    $numero = (int)$valor;
    return ($numero >= $min && $numero <= $max) ? $numero : null;
}

function montoValido(mixed $valor, float $max = 9999999999.99): ?float
{
    if (is_string($valor)) $valor = trim($valor);
    if (!is_int($valor) && !is_float($valor) && !is_string($valor)) return null;
    if (!is_numeric($valor)) return null;
    $monto = (float)$valor;
    if (!is_finite($monto) || $monto < 0 || $monto > $max) return null;
    return round($monto, 2);
}

function resolverProveedorProducto(PDO $pdo, mixed $valor): ?int
{
    if ($valor === null) return 0;
    if (is_string($valor)) $valor = trim($valor);
    if ($valor === '' || $valor === 0 || $valor === '0') return 0;
    if (!is_int($valor) && !is_string($valor)) return null;
    $proveedorId = enteroEnRango($valor, 1, 4294967295);
    if ($proveedorId === null) return null;
    $stmt = $pdo->prepare('SELECT ID_PROVEEDOR FROM PROVEEDOR WHERE ID_PROVEEDOR = ? LIMIT 1');
    $stmt->execute([$proveedorId]);
    return $stmt->fetchColumn() ? $proveedorId : null;
}

// Descuenta el stock del pedido una sola vez, al confirmarlo el administrador.
function descontarStockPedido(PDO $pdo, int $pedidoId): void
{
    $lock = $pdo->prepare('SELECT STOCK_DESCONTADO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
    $lock->execute([$pedidoId]);
    $flag = $lock->fetchColumn();
    if ($flag === false) throw new DomainException('El pedido no existe.');
    if ((int)$flag === 1) return;

    $detalles = $pdo->prepare('SELECT ID_PRODUCTO, CANTIDAD FROM DETALLE_PEDIDO WHERE ID_PEDIDO = ? ORDER BY ID_PRODUCTO FOR UPDATE');
    $detalles->execute([$pedidoId]);
    $producto = $pdo->prepare('SELECT NOMBRE_PRODUCTO, STOCK FROM PRODUCTO WHERE ID_PRODUCTO = ? LIMIT 1 FOR UPDATE');
    $actualizar = $pdo->prepare('UPDATE PRODUCTO SET STOCK = STOCK - ? WHERE ID_PRODUCTO = ?');
    foreach ($detalles->fetchAll() as $detalle) {
        $productoId = (string)$detalle['ID_PRODUCTO'];
        $cantidad = (int)$detalle['CANTIDAD'];
        $producto->execute([$productoId]);
        $fila = $producto->fetch();
        if (!$fila) throw new DomainException('El producto ' . $productoId . ' del pedido ya no existe.');
        if ((int)$fila['STOCK'] < $cantidad) {
            throw new DomainException('Stock insuficiente para ' . $fila['NOMBRE_PRODUCTO'] . ' (' . $productoId . ') al confirmar el pedido.');
        }
        $actualizar->execute([$cantidad, $productoId]);
    }
    $pdo->prepare('UPDATE PEDIDOS SET STOCK_DESCONTADO = 1 WHERE ID_PEDIDO = ?')->execute([$pedidoId]);
}

// Repone el stock del pedido solo si antes se había descontado.
function reponerStockPedido(PDO $pdo, int $pedidoId): void
{
    $lock = $pdo->prepare('SELECT STOCK_DESCONTADO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
    $lock->execute([$pedidoId]);
    $flag = $lock->fetchColumn();
    if ($flag === false) throw new DomainException('El pedido no existe.');
    if ((int)$flag !== 1) return;

    $detalles = $pdo->prepare('SELECT ID_PRODUCTO, CANTIDAD FROM DETALLE_PEDIDO WHERE ID_PEDIDO = ? ORDER BY ID_PRODUCTO FOR UPDATE');
    $detalles->execute([$pedidoId]);
    $reponer = $pdo->prepare('UPDATE PRODUCTO SET STOCK = STOCK + ? WHERE ID_PRODUCTO = ?');
    foreach ($detalles->fetchAll() as $detalle) {
        $reponer->execute([(int)$detalle['CANTIDAD'], $detalle['ID_PRODUCTO']]);
    }
    $pdo->prepare('UPDATE PEDIDOS SET STOCK_DESCONTADO = 0 WHERE ID_PEDIDO = ?')->execute([$pedidoId]);
}

// ---------- PAGOS EN LÍNEA (STRIPE CHECKOUT) ----------
function metodosPagoStripe(): array
{
    return [
        'Tarjeta de crédito' => 'card',
        'Tarjeta de débito' => 'card',
        'Pago en establecimientos autorizados' => 'oxxo',
    ];
}

function metodosPagoEnLinea(): array
{
    return array_keys(metodosPagoStripe());
}

function tipoPagoStripe(?string $metodo): ?string
{
    $buscado = trim((string)$metodo);
    foreach (metodosPagoStripe() as $nombre => $tipo) {
        if (strcasecmp($buscado, $nombre) === 0) return $tipo;
    }
    return null;
}

function urlBaseConfigurada(string $valor, bool $permitirHttpLocal): string
{
    $url = rtrim(trim($valor), '/');
    $partes = parse_url($url);
    if ($url === '' || !is_array($partes) || empty($partes['scheme']) || empty($partes['host'])
        || isset($partes['user']) || isset($partes['pass']) || isset($partes['query']) || isset($partes['fragment'])) {
        throw new RuntimeException('La URL base debe ser absoluta y no incluir credenciales, consulta ni fragmento.');
    }
    $esquema = strtolower((string)$partes['scheme']);
    $host = strtolower(trim((string)$partes['host'], '[]'));
    $hostLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if ($esquema !== 'https' && !($permitirHttpLocal && $esquema === 'http' && $hostLocal)) {
        throw new RuntimeException('La URL base debe usar HTTPS; HTTP solo se permite en localhost durante pruebas.');
    }
    return $url;
}

function stripeConfig(array $config): ?array
{
    $stripe = $config['stripe'] ?? null;
    if (!is_array($stripe)) return null;
    $modo = strtolower(trim((string)($stripe['modo'] ?? 'prueba')));
    if (!in_array($modo, ['prueba', 'produccion'], true)) {
        error_log('[Capri API] Modo de Stripe no válido; usa prueba o produccion.');
        return null;
    }
    $secretKey = trim((string)($stripe['secret_key'] ?? ''));
    if ($secretKey === '' || stripos($secretKey, 'CAMBIA') !== false) {
        return null;
    }
    if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9_]+$/', $secretKey, $coincidencias)
        || $coincidencias[2] !== ($modo === 'prueba' ? 'test' : 'live')) {
        error_log('[Capri API] La clave de Stripe no coincide con el modo configurado.');
        return null;
    }
    $webhookSecret = trim((string)($stripe['webhook_secret'] ?? ''));
    if ($webhookSecret === '' || stripos($webhookSecret, 'CAMBIA') !== false) return null;
    $moneda = strtolower(trim((string)($stripe['moneda'] ?? 'mxn')));
    if (!preg_match('/^[a-z]{3}$/', $moneda)) $moneda = 'mxn';
    $expiracion = (int)($stripe['expiracion_minutos'] ?? 30);
    if ($expiracion < 30 || $expiracion > 1439) $expiracion = 30;
    $oxxoDias = (int)($stripe['oxxo_expira_dias'] ?? 3);
    if ($oxxoDias < 1 || $oxxoDias > 7) $oxxoDias = 3;
    $apiBase = rtrim(trim((string)($stripe['api_base'] ?? '')), '/');
    if ($apiBase === '') {
        $apiBase = 'https://api.stripe.com';
    } elseif ($apiBase !== 'https://api.stripe.com') {
        try {
            $apiBase = urlBaseConfigurada($apiBase, $modo === 'prueba');
        } catch (RuntimeException $e) {
            error_log('[Capri API] api_base de Stripe no válida: ' . $e->getMessage());
            return null;
        }
        $hostApi = strtolower(trim((string)parse_url($apiBase, PHP_URL_HOST), '[]'));
        if ($modo !== 'prueba' || !in_array($hostApi, ['localhost', '127.0.0.1', '::1'], true)) {
            error_log('[Capri API] api_base personalizada solo se permite en localhost y modo prueba.');
            return null;
        }
    }
    $urlBase = trim((string)($stripe['url_base'] ?? ''));
    if ($urlBase === '') {
        error_log('[Capri API] Configura stripe.url_base con una URL canónica HTTPS antes de habilitar pagos.');
        return null;
    }
    try {
        $urlBase = urlBaseConfigurada($urlBase, $modo === 'prueba');
    } catch (RuntimeException $e) {
        error_log('[Capri API] stripe.url_base no válida: ' . $e->getMessage());
        return null;
    }
    return [
        'secret_key' => $secretKey,
        'webhook_secret' => $webhookSecret,
        'modo' => $modo,
        'moneda' => $moneda,
        'expiracion_minutos' => $expiracion,
        'oxxo_expira_dias' => $oxxoDias,
        'api_base' => $apiBase,
        'url_base' => $urlBase,
    ];
}

function truncarDetallePago(string $texto, int $maximo = 255): string
{
    if (function_exists('mb_substr')) return mb_substr($texto, 0, $maximo, 'UTF-8');
    return substr($texto, 0, $maximo);
}

function stripeSolicitud(array $stripe, string $metodo, string $ruta, array $parametros = [], ?string $claveIdempotencia = null): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('La extensión cURL de PHP no está habilitada.');
    $metodo = strtoupper($metodo);
    $url = $stripe['api_base'] . $ruta;
    $cabeceras = [
        'Authorization: Bearer ' . $stripe['secret_key'],
        'Accept: application/json',
    ];
    $opciones = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($metodo === 'GET') {
        if ($parametros) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($parametros);
    } else {
        $cabeceras[] = 'Content-Type: application/x-www-form-urlencoded';
        $opciones[CURLOPT_POSTFIELDS] = http_build_query($parametros);
        if ($claveIdempotencia !== null && $claveIdempotencia !== '') {
            $cabeceras[] = 'Idempotency-Key: ' . $claveIdempotencia;
        }
    }
    $opciones[CURLOPT_HTTPHEADER] = $cabeceras;
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('No se pudo inicializar cURL.');
    curl_setopt_array($ch, $opciones);
    $respuesta = curl_exec($ch);
    $estadoHttp = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errorCurl = curl_error($ch);
    curl_close($ch);
    if (!is_string($respuesta)) {
        throw new RuntimeException('Stripe no respondió: ' . ($errorCurl !== '' ? $errorCurl : 'error de conexión'));
    }
    $datos = json_decode($respuesta, true);
    if (!is_array($datos)) {
        throw new RuntimeException('Stripe devolvió una respuesta no válida (HTTP ' . $estadoHttp . ').');
    }
    if ($estadoHttp < 200 || $estadoHttp >= 300) {
        $detalle = (string)($datos['error']['message'] ?? ('HTTP ' . $estadoHttp));
        throw new RuntimeException('Stripe rechazó la solicitud: ' . $detalle);
    }
    return $datos;
}

function stripeUrlBase(array $stripe): string
{
    $urlBase = trim((string)($stripe['url_base'] ?? ''));
    if ($urlBase === '') {
        throw new RuntimeException('Configura stripe.url_base con el dominio canónico del sitio.');
    }
    return urlBaseConfigurada($urlBase, ($stripe['modo'] ?? '') === 'prueba');
}

function stripeFirmaValida(string $payload, string $cabecera, string $secreto, int $toleranciaSegundos = 300): bool
{
    if ($cabecera === '' || $secreto === '') return false;
    $timestamp = null;
    $firmas = [];
    foreach (explode(',', $cabecera) as $parte) {
        $parte = trim($parte);
        if ($parte === '' || !str_contains($parte, '=')) continue;
        [$clave, $valor] = explode('=', $parte, 2);
        $clave = trim($clave);
        $valor = trim($valor);
        if ($clave === 't' && ctype_digit($valor)) $timestamp = (int)$valor;
        if ($clave === 'v1' && $valor !== '') $firmas[] = $valor;
    }
    if ($timestamp === null || !$firmas) return false;
    if (abs(time() - $timestamp) > $toleranciaSegundos) return false;
    $esperada = hash_hmac('sha256', $timestamp . '.' . $payload, $secreto);
    foreach ($firmas as $firma) {
        if (hash_equals($esperada, $firma)) return true;
    }
    return false;
}

// ---------- CORREO TRANSACCIONAL ----------
function configCorreo(array $config): array
{
    $mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];
    $remitente = trim((string)($mail['remitente'] ?? 'no-reply@capri.mx'));
    if (!filter_var($remitente, FILTER_VALIDATE_EMAIL)) $remitente = 'no-reply@capri.mx';
    $responderA = trim((string)($mail['responder_a'] ?? ''));
    if ($responderA !== '' && !filter_var($responderA, FILTER_VALIDATE_EMAIL)) $responderA = '';
    $seguridad = strtolower(trim((string)($mail['seguridad'] ?? 'tls')));
    if (!in_array($seguridad, ['tls', 'ssl', ''], true)) $seguridad = 'tls';
    $puerto = (int)($mail['puerto'] ?? 587);
    if ($puerto < 1 || $puerto > 65535) $puerto = $seguridad === 'ssl' ? 465 : 587;
    $timeout = (int)($mail['timeout'] ?? 10);
    if ($timeout < 3 || $timeout > 60) $timeout = 10;
    $nombre = trim((string)($mail['remitente_nombre'] ?? 'Capri'));
    if ($nombre === '') $nombre = 'Capri';
    $urlBase = rtrim(trim((string)($mail['url_base'] ?? '')), '/');
    if ($urlBase !== '' && !preg_match('#^https?://#i', $urlBase)) $urlBase = '';
    $host = trim((string)($mail['host'] ?? ''));
    return [
        'habilitado' => !empty($mail['habilitado']) && $host !== '',
        'host' => $host,
        'puerto' => $puerto,
        'usuario' => trim((string)($mail['usuario'] ?? '')),
        'password' => (string)($mail['password'] ?? ''),
        'seguridad' => $seguridad,
        'remitente' => $remitente,
        'remitente_nombre' => $nombre,
        'responder_a' => $responderA,
        'url_base' => $urlBase,
        'archivo_log' => trim((string)($mail['archivo_log'] ?? '')),
        'timeout' => $timeout,
    ];
}

function configRecaptcha(array $config): array
{
    $recaptcha = is_array($config['recaptcha'] ?? null) ? $config['recaptcha'] : [];
    $siteKey = trim((string)($recaptcha['site_key'] ?? ''));
    $secretKey = trim((string)($recaptcha['secret_key'] ?? ''));
    $dominios = array_values(array_filter(array_map(
        static fn($dominio): string => strtolower(trim((string)$dominio)),
        is_array($recaptcha['dominios'] ?? null) ? $recaptcha['dominios'] : []
    ), static fn(string $dominio): bool => $dominio !== ''));
    return [
        'habilitado' => !empty($recaptcha['habilitado']) && $siteKey !== '' && $secretKey !== '' && $dominios !== [],
        'site_key' => $siteKey,
        'secret_key' => $secretKey,
        'dominios' => $dominios,
        'permitir_sin_captcha_local' => !array_key_exists('permitir_sin_captcha_local', $recaptcha)
            || !empty($recaptcha['permitir_sin_captcha_local']),
    ];
}

function solicitudLocalSegura(): bool
{
    $hostsLocales = ['localhost', '127.0.0.1', '::1', '[::1]'];
    $hostSolicitud = strtolower((string)parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $hostServidor = strtolower(trim((string)($_SERVER['SERVER_NAME'] ?? '')));
    $ipRemota = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $esLoopback = $ipRemota === '::1' || $ipRemota === '127.0.0.1' || str_starts_with($ipRemota, '127.');
    return in_array($hostSolicitud, $hostsLocales, true)
        && in_array($hostServidor, $hostsLocales, true)
        && $esLoopback;
}

function verificarRecaptcha(array $config, string $token, string $ip): void
{
    $recaptcha = configRecaptcha($config);
    if (!$recaptcha['habilitado']) {
        if ($recaptcha['permitir_sin_captcha_local'] && solicitudLocalSegura()) return;
        responder(503, ['error' => 'Google reCAPTCHA no está configurado. Completa la configuración local del servidor.']);
    }
    if ($token === '' || strlen($token) > 4096) {
        responder(422, ['error' => 'Completa la verificación reCAPTCHA antes de continuar.']);
    }
    if (!function_exists('curl_init')) {
        error_log('[Capri API] reCAPTCHA requiere la extensión cURL de PHP.');
        responder(503, ['error' => 'La verificación de seguridad no está disponible en este servidor.']);
    }

    $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
    if ($ch === false) {
        responder(503, ['error' => 'No se pudo iniciar la verificación reCAPTCHA.']);
    }
    $parametrosGoogle = [
        'secret' => $recaptcha['secret_key'],
        'response' => $token,
    ];
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        $parametrosGoogle['remoteip'] = $ip;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($parametrosGoogle),
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $respuesta = curl_exec($ch);
    $estadoHttp = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errorCurl = curl_error($ch);
    curl_close($ch);
    if (!is_string($respuesta) || $estadoHttp !== 200) {
        error_log('[Capri API] No se pudo validar reCAPTCHA: ' . ($errorCurl !== '' ? $errorCurl : 'HTTP ' . $estadoHttp));
        responder(503, ['error' => 'No se pudo validar la verificación de seguridad. Inténtalo de nuevo.']);
    }
    $resultado = json_decode($respuesta, true);
    if (!is_array($resultado)) {
        error_log('[Capri API] Google reCAPTCHA devolvió una respuesta no válida.');
        responder(503, ['error' => 'El servicio de verificación devolvió una respuesta no válida.']);
    }
    if (($resultado['success'] ?? false) !== true) {
        responder(422, ['error' => 'La verificación reCAPTCHA no fue aceptada. Inténtalo de nuevo.']);
    }

    $hostSolicitud = strtolower((string)parse_url('https://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $hostValidado = strtolower(trim((string)($resultado['hostname'] ?? '')));
    if ($hostSolicitud === '' || $hostValidado !== $hostSolicitud || !in_array($hostValidado, $recaptcha['dominios'], true)) {
        error_log('[Capri API] reCAPTCHA rechazado por dominio no autorizado.');
        responder(403, ['error' => 'La verificación de seguridad no corresponde a este dominio.']);
    }
}

function validarLimiteVerificacion(PDO $pdo, string $ip, string $emailHash): void
{
    try {
        $porIp = $pdo->prepare('SELECT COUNT(*) FROM VERIFICACION_EMAIL WHERE IP_SOLICITUD = ? AND FECHA_CREACION >= (NOW() - INTERVAL 1 HOUR)');
        $porIp->execute([$ip]);
        $solicitudesIp = (int)$porIp->fetchColumn();
        $porCorreo = $pdo->prepare('SELECT COUNT(*) FROM VERIFICACION_EMAIL WHERE EMAIL_HASH = ? AND FECHA_CREACION >= (NOW() - INTERVAL 1 HOUR)');
        $porCorreo->execute([$emailHash]);
        $solicitudesCorreo = (int)$porCorreo->fetchColumn();
    } catch (PDOException $e) {
        error_log('[Capri API] Control de verificación de correo no disponible: ' . $e->getMessage());
        responder(503, ['error' => 'La verificación de correo no está preparada. Aplica la migración 011_verificacion_email.sql.']);
    }
    if ($solicitudesIp >= 10 || $solicitudesCorreo >= 3) {
        header('Retry-After: 3600');
        responder(429, ['error' => 'Se alcanzó el límite de solicitudes de verificación. Inténtalo más tarde.']);
    }
    if (random_int(1, 20) === 1) {
        try {
            $pdo->exec('DELETE FROM VERIFICACION_EMAIL WHERE FECHA_EXPIRACION < (NOW() - INTERVAL 1 DAY) OR FECHA_USO < (NOW() - INTERVAL 7 DAY)');
        } catch (PDOException $e) {
            error_log('[Capri API] No se pudieron limpiar tokens de verificación antiguos: ' . $e->getMessage());
        }
    }
}

function urlBaseSitio(array $config): string
{
    $mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];
    $stripe = is_array($config['stripe'] ?? null) ? $config['stripe'] : [];
    foreach ([$mail['url_base'] ?? '', $stripe['url_base'] ?? ''] as $candidata) {
        $url = trim((string)$candidata);
        if ($url !== '') return urlBaseConfigurada($url, strtolower((string)($stripe['modo'] ?? 'prueba')) === 'prueba');
    }
    throw new RuntimeException('Configura mail.url_base o stripe.url_base con el dominio canónico del sitio.');
}

function urlBaseSitioRequerida(array $config, string $mensaje): string
{
    try {
        return urlBaseSitio($config);
    } catch (RuntimeException $e) {
        error_log('[Capri API] URL canónica del sitio no disponible: ' . $e->getMessage());
        responder(503, ['error' => $mensaje]);
    }
}

function escaparCorreo(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function codificarCabeceraCorreo(string $texto): string
{
    if (preg_match('/^[\x20-\x7E]*$/', $texto)) return $texto;
    return '=?UTF-8?B?' . base64_encode($texto) . '?=';
}

function formatearMonedaCorreo(float $monto): string
{
    return '$' . number_format($monto, 2, '.', ',') . ' MXN';
}

function plantillaCorreo(string $titulo, string $cuerpoHtml, string $botonTexto = '', string $botonUrl = '', string $nota = ''): string
{
    $boton = ($botonTexto !== '' && $botonUrl !== '')
        ? '<p style="margin:26px 0;text-align:center;"><a href="' . escaparCorreo($botonUrl) . '" style="display:inline-block;padding:13px 24px;border-radius:10px;background:#dc2626;color:#ffffff;font-weight:700;text-decoration:none;">' . escaparCorreo($botonTexto) . '</a></p>'
        : '';
    $notaHtml = $nota !== ''
        ? '<p style="margin:20px 0 0;font-size:12px;line-height:1.6;color:#71717a;">' . escaparCorreo($nota) . '</p>'
        : '';
    return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . escaparCorreo($titulo) . '</title></head>'
        . '<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e4e4e7;border-radius:14px;overflow:hidden;">'
        . '<tr><td style="padding:22px 26px;background:#111114;color:#ffffff;font-size:18px;font-weight:800;letter-spacing:.04em;">Capri <span style="font-weight:400;color:#a1a1aa;font-size:13px;">· Refacciones y Servicio</span></td></tr>'
        . '<tr><td style="padding:26px;"><h1 style="margin:0 0 14px;font-size:22px;line-height:1.25;color:#18181b;">' . escaparCorreo($titulo) . '</h1>' . $cuerpoHtml . $boton . $notaHtml . '</td></tr>'
        . '<tr><td style="padding:16px 26px;background:#fafafa;border-top:1px solid #e4e4e7;font-size:12px;color:#71717a;">Correo automático de Capri. No respondas a este mensaje.</td></tr>'
        . '</table></body></html>';
}

function plantillaCorreoVerificacion(array $config, string $nombre, string $urlVerificacion): string
{
    $nombre = escaparCorreo($nombre);
    $urlVerificacion = escaparCorreo($urlVerificacion);
    $logo = escaparCorreo(urlBaseSitio($config) . '/assets/logo-capri.png');
    return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Verifica tu correo · Capri</title></head>'
        . '<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e4e4e7;">'
        . '<tr><td style="padding:22px 28px;border-bottom:3px solid #dc2626;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'
        . '<td><img src="' . $logo . '" alt="Capri Refacciones y Servicio" width="132" style="display:block;width:132px;height:auto;max-height:70px;object-fit:contain;"></td>'
        . '<td style="text-align:right;color:#71717a;font-size:12px;">CAPRI · REGISTRO DE CUENTA</td>'
        . '</tr></table></td></tr>'
        . '<tr><td style="padding:30px 28px;">'
        . '<p style="margin:0 0 8px;color:#71717a;font-size:12px;letter-spacing:.08em;text-transform:uppercase;">Verificación de correo</p>'
        . '<h1 style="margin:0 0 18px;color:#18181b;font-size:25px;line-height:1.25;">Confirma tu cuenta Capri</h1>'
        . '<p style="margin:0 0 14px;color:#3f3f46;font-size:15px;line-height:1.65;">Hola ' . $nombre . ', gracias por registrarte. Confirma que esta dirección de correo te pertenece para activar tu cuenta.</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:22px 0;background:#fafafa;border:1px solid #e4e4e7;"><tr><td style="padding:15px 17px;color:#52525b;font-size:13px;line-height:1.55;">El enlace es válido durante 24 horas y solo puede utilizarse una vez.</td></tr></table>'
        . '<p style="margin:26px 0;text-align:center;"><a href="' . $urlVerificacion . '" style="display:inline-block;padding:13px 26px;border-radius:7px;background:#dc2626;color:#ffffff;font-size:14px;font-weight:700;text-decoration:none;">Verificar mi correo</a></p>'
        . '<p style="margin:20px 0 6px;color:#71717a;font-size:12px;line-height:1.6;">Si el botón no funciona, copia y pega este enlace en tu navegador:</p>'
        . '<p style="margin:0;word-break:break-all;color:#991b1b;font-size:12px;line-height:1.6;">' . $urlVerificacion . '</p>'
        . '<p style="margin:22px 0 0;color:#71717a;font-size:12px;line-height:1.6;">Si no creaste esta cuenta, puedes ignorar este mensaje.</p>'
        . '</td></tr>'
        . '<tr><td style="padding:15px 28px;border-top:1px solid #e4e4e7;background:#fafafa;color:#71717a;font-size:12px;">Capri · Refacciones y Servicio · Mensaje automático</td></tr>'
        . '</table></body></html>';
}

function enviarCorreoVerificacion(array $config, string $correo, string $nombre, string $token): bool
{
    $url = urlBaseSitio($config) . '/index.html?verificar=' . rawurlencode($token);
    $asunto = 'Verifica tu correo · Capri';
    $html = plantillaCorreoVerificacion($config, $nombre, $url);
    $texto = "Hola {$nombre},\n\nConfirma tu dirección de correo para activar tu cuenta Capri. El enlace vence en 24 horas y solo puede usarse una vez:\n\n{$url}\n\nSi no creaste esta cuenta, ignora este mensaje.";
    return enviarCorreo($config, $correo, $asunto, $html, $texto);
}

function construirCorreo(string $deNombre, string $deCorreo, string $responderA, string $para, string $asunto, string $texto, string $html): string
{
    $boundary = 'capri-' . bin2hex(random_bytes(12));
    $dominio = substr(strrchr($deCorreo, '@') ?: '@localhost', 1);
    $cabeceras = [
        'Date: ' . date('r'),
        'From: ' . codificarCabeceraCorreo($deNombre) . ' <' . $deCorreo . '>',
        'To: <' . $para . '>',
        'Subject: ' . codificarCabeceraCorreo($asunto),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dominio . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    if ($responderA !== '') $cabeceras[] = 'Reply-To: <' . $responderA . '>';
    $cuerpo = "--{$boundary}\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($texto), 76, "\r\n") . "\r\n"
        . "--{$boundary}\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html), 76, "\r\n") . "\r\n"
        . "--{$boundary}--\r\n";
    return implode("\r\n", $cabeceras) . "\r\n\r\n" . $cuerpo;
}

function smtpLeerRespuesta($socket, int $esperado): void
{
    $respuesta = '';
    while (($linea = fgets($socket, 515)) !== false) {
        $respuesta .= $linea;
        if (strlen($linea) < 4 || $linea[3] === ' ') break;
    }
    $codigo = (int)substr($respuesta, 0, 3);
    if ($codigo !== $esperado) {
        throw new RuntimeException('SMTP respondió ' . trim($respuesta));
    }
}

function smtpEnviarComando($socket, string $comando, int $esperado): void
{
    if (@fwrite($socket, $comando . "\r\n") === false) {
        throw new RuntimeException('No se pudo escribir al servidor SMTP.');
    }
    smtpLeerRespuesta($socket, $esperado);
}

function enviarCorreo(array $config, string $para, string $asunto, string $html, string $texto = ''): bool
{
    $para = strtolower(trim($para));
    $asunto = trim(str_replace(["\r", "\n"], ' ', $asunto));
    if (!filter_var($para, FILTER_VALIDATE_EMAIL) || $asunto === '') return false;
    $mail = configCorreo($config);
    if ($texto === '') {
        $texto = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>|<\/tr>/i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = trim(preg_replace("/\n{3,}/", "\n\n", $texto));
    }
    if (!$mail['habilitado']) {
        // En desarrollo no se envía correo real: se guarda en un archivo fuera del sitio web.
        $ruta = $mail['archivo_log'] !== '' ? $mail['archivo_log'] : rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'capri-correo.log';
        $bloque = '[' . date('Y-m-d H:i:s') . "]\nPara: {$para}\nAsunto: {$asunto}\n\n{$texto}\n\n--- HTML ---\n{$html}\n\n============================================================\n";
        $directorio = dirname($ruta);
        if (!is_dir($directorio)) @mkdir($directorio, 0700, true);
        if (@file_put_contents($ruta, $bloque, FILE_APPEND | LOCK_EX) === false) {
            error_log('[Capri Mail] No se pudo escribir el correo en ' . $ruta);
            return false;
        }
        return true;
    }
    $mensaje = construirCorreo($mail['remitente_nombre'], $mail['remitente'], $mail['responder_a'], $para, $asunto, $texto, $html);
    $socket = null;
    try {
        $transporte = $mail['seguridad'] === 'ssl' ? 'ssl://' : 'tcp://';
        $contexto = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $mail['host']]]);
        $socket = @stream_socket_client($transporte . $mail['host'] . ':' . $mail['puerto'], $errno, $errstr, $mail['timeout'], STREAM_CLIENT_CONNECT, $contexto);
        if (!$socket) throw new RuntimeException('No se pudo conectar al SMTP: ' . $errstr . ' (' . $errno . ')');
        stream_set_timeout($socket, $mail['timeout']);
        smtpLeerRespuesta($socket, 220);
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        smtpEnviarComando($socket, 'EHLO ' . $ehloHost, 250);
        if ($mail['seguridad'] === 'tls') {
            smtpEnviarComando($socket, 'STARTTLS', 220);
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('No se pudo iniciar TLS con el servidor SMTP.');
            }
            smtpEnviarComando($socket, 'EHLO ' . $ehloHost, 250);
        }
        if ($mail['usuario'] !== '') {
            smtpEnviarComando($socket, 'AUTH LOGIN', 334);
            smtpEnviarComando($socket, base64_encode($mail['usuario']), 334);
            smtpEnviarComando($socket, base64_encode($mail['password']), 235);
        }
        smtpEnviarComando($socket, 'MAIL FROM:<' . $mail['remitente'] . '>', 250);
        smtpEnviarComando($socket, 'RCPT TO:<' . $para . '>', 250);
        smtpEnviarComando($socket, 'DATA', 354);
        $mensajeDot = preg_replace('/^\./m', '..', $mensaje);
        if (@fwrite($socket, $mensajeDot . "\r\n.\r\n") === false) {
            throw new RuntimeException('No se pudo enviar el mensaje al servidor SMTP.');
        }
        smtpLeerRespuesta($socket, 250);
        @fwrite($socket, "QUIT\r\n");
        fclose($socket);
        return true;
    } catch (Throwable $e) {
        if (is_resource($socket)) @fclose($socket);
        error_log('[Capri Mail] No se pudo enviar el correo a ' . $para . ': ' . $e->getMessage());
        return false;
    }
}

function enviarCorreoPedido(array $config, array $pedido, bool $actualizacion = false): void
{
    $para = trim((string)($pedido['correo'] ?? ''));
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) return;
    try {
        $urlBase = urlBaseSitio($config);
    } catch (RuntimeException $e) {
        error_log('[Capri Mail] No se envió el aviso del pedido por falta de URL canónica: ' . $e->getMessage());
        return;
    }
    $estado = strtoupper((string)($pedido['estado'] ?? 'PENDIENTE'));
    $folio = (string)($pedido['id'] ?? '');
    $cliente = trim((string)($pedido['cliente'] ?? '')) ?: 'cliente';
    $asuntos = [
        'PENDIENTE' => $actualizacion ? "Tu pedido {$folio} sigue pendiente · Capri" : "Pedido {$folio} registrado · Capri",
        'CONFIRMADO' => $actualizacion ? "Tu pedido {$folio} fue confirmado · Capri" : "Pedido {$folio} confirmado · Capri",
        'FACTURADO' => "Pedido {$folio} facturado · Capri",
        'ENTREGADO' => "Pedido {$folio} entregado · Capri",
        'CANCELADO' => "Pedido {$folio} cancelado · Capri",
    ];
    $asunto = $asuntos[$estado] ?? "Actualización de tu pedido {$folio} · Capri";
    $mensajes = [
        'PENDIENTE' => 'Recibimos tu pedido y quedó pendiente de confirmación por Capri. Te contactaremos para coordinar el pago y la entrega.',
        'CONFIRMADO' => 'Tu pedido fue confirmado. Prepararemos los productos para la entrega.',
        'FACTURADO' => 'Tu pedido fue facturado.',
        'ENTREGADO' => 'Tu pedido fue marcado como entregado. Gracias por comprar en Capri.',
        'CANCELADO' => 'Tu pedido fue cancelado. Si tienes dudas, contáctanos.',
    ];
    $mensaje = $mensajes[$estado] ?? 'Tu pedido tuvo una actualización de estado.';
    $filas = '';
    $textoItems = '';
    foreach (($pedido['items'] ?? []) as $item) {
        if (!is_array($item)) continue;
        $nombre = (string)($item['nombre'] ?? $item['id'] ?? '');
        $cantidad = (int)($item['cantidad'] ?? 0);
        $importe = (float)($item['importe'] ?? 0);
        $filas .= '<tr><td style="padding:8px 0;border-bottom:1px solid #f4f4f5;">' . escaparCorreo($nombre) . ' × ' . $cantidad . '</td><td style="padding:8px 0;border-bottom:1px solid #f4f4f5;text-align:right;white-space:nowrap;">' . escaparCorreo(formatearMonedaCorreo($importe)) . '</td></tr>';
        $textoItems .= $nombre . ' x' . $cantidad . ' - ' . formatearMonedaCorreo($importe) . "\n";
    }
    $subtotal = (float)($pedido['subtotal'] ?? 0);
    $iva = (float)($pedido['iva'] ?? 0);
    $total = (float)($pedido['total'] ?? 0);
    $fechaEntrega = trim((string)($pedido['fechaEntrega'] ?? ''));
    $metodoPago = trim((string)($pedido['metodoPago'] ?? ''));
    $cuerpo = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Hola ' . escaparCorreo($cliente) . ',</p>'
        . '<p style="margin:0 0 18px;font-size:15px;line-height:1.6;color:#3f3f46;">' . escaparCorreo($mensaje) . '</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px;font-size:14px;color:#18181b;">'
        . '<tr><td style="padding:4px 0;color:#71717a;">Folio</td><td style="padding:4px 0;text-align:right;font-weight:700;">' . escaparCorreo($folio) . '</td></tr>'
        . '<tr><td style="padding:4px 0;color:#71717a;">Estado</td><td style="padding:4px 0;text-align:right;font-weight:700;">' . escaparCorreo($estado) . '</td></tr>'
        . '<tr><td style="padding:4px 0;color:#71717a;">Método de pago</td><td style="padding:4px 0;text-align:right;">' . escaparCorreo($metodoPago) . '</td></tr>'
        . ($fechaEntrega !== '' ? '<tr><td style="padding:4px 0;color:#71717a;">Fecha de entrega</td><td style="padding:4px 0;text-align:right;">' . escaparCorreo($fechaEntrega) . '</td></tr>' : '')
        . '</table>'
        . ($filas !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 14px;font-size:14px;color:#18181b;">' . $filas . '</table>' : '')
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:14px;color:#18181b;">'
        . '<tr><td style="padding:3px 0;color:#71717a;">Subtotal</td><td style="padding:3px 0;text-align:right;">' . escaparCorreo(formatearMonedaCorreo($subtotal)) . '</td></tr>'
        . '<tr><td style="padding:3px 0;color:#71717a;">IVA</td><td style="padding:3px 0;text-align:right;">' . escaparCorreo(formatearMonedaCorreo($iva)) . '</td></tr>'
        . '<tr><td style="padding:8px 0 0;font-weight:700;">Total</td><td style="padding:8px 0 0;text-align:right;font-weight:700;color:#dc2626;">' . escaparCorreo(formatearMonedaCorreo($total)) . '</td></tr>'
        . '</table>';
    $url = $urlBase . '/index.html?pedidos=1';
    $html = plantillaCorreo($asunto, $cuerpo, 'Ver mis pedidos', $url, 'Consulta el estado de tus pedidos iniciando sesión en Capri.');
    $texto = "Hola {$cliente},\n\n{$mensaje}\n\nFolio: {$folio}\nEstado: {$estado}\nMétodo de pago: {$metodoPago}\n"
        . ($fechaEntrega !== '' ? "Fecha de entrega: {$fechaEntrega}\n" : '')
        . "\n{$textoItems}\nSubtotal: " . formatearMonedaCorreo($subtotal)
        . "\nIVA: " . formatearMonedaCorreo($iva)
        . "\nTotal: " . formatearMonedaCorreo($total)
        . "\n\nConsulta tus pedidos en: {$url}";
    enviarCorreo($config, $para, $asunto, $html, $texto);
}

function mapPago(array $p): array
{
    return [
        'id' => (int)$p['ID_PAGO'],
        'pedidoId' => folioPedido($p['ID_PEDIDO']),
        'proveedor' => (string)$p['PROVEEDOR'],
        'estado' => strtoupper((string)$p['ESTADO']),
        'monto' => (float)$p['MONTO'],
        'moneda' => (string)$p['MONEDA'],
        'fechaCreacion' => (string)($p['FECHA_CREACION'] ?? ''),
        'fechaPago' => (string)($p['FECHA_PAGO'] ?? ''),
        'detalle' => (string)($p['DETALLE'] ?? ''),
    ];
}

function agregarPagoPedidos(PDO $pdo, array $pedidos): array
{
    foreach ($pedidos as &$pedido) {
        $pedido['pagoEstado'] = '';
        $pedido['pagoProveedor'] = '';
        $pedido['pagoFecha'] = '';
    }
    unset($pedido);
    $ids = array_values(array_unique(array_filter(
        array_map(static fn(array $p): int => (int)($p['idInterno'] ?? 0), $pedidos),
        static fn(int $id): bool => $id > 0
    )));
    if (!$ids) return $pedidos;
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT ID_PEDIDO, ESTADO, PROVEEDOR, FECHA_PAGO FROM PAGOS WHERE ID_PEDIDO IN ($placeholders) ORDER BY ID_PAGO DESC");
    $stmt->execute($ids);
    $ultimo = [];
    foreach ($stmt->fetchAll() as $fila) {
        $idPedido = (int)$fila['ID_PEDIDO'];
        if (!isset($ultimo[$idPedido])) $ultimo[$idPedido] = $fila;
    }
    foreach ($pedidos as &$pedido) {
        $fila = $ultimo[(int)$pedido['idInterno']] ?? null;
        if (!$fila) continue;
        $pedido['pagoEstado'] = strtoupper((string)$fila['ESTADO']);
        $pedido['pagoProveedor'] = (string)$fila['PROVEEDOR'];
        $pedido['pagoFecha'] = !empty($fila['FECHA_PAGO']) ? date('Y-m-d H:i', strtotime((string)$fila['FECHA_PAGO'])) : '';
    }
    unset($pedido);
    return $pedidos;
}

function obtenerResumenPagoPedido(PDO $pdo, int $pedidoId, ?int $pagoId = null): ?array
{
    $stmtPedido = $pdo->prepare(
        "SELECT p.ID_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_PEDIDO, p.FECHA_ENTREGA, mp.METODO, vt.TOTAL
         FROM PEDIDOS p
         LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
         LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
         WHERE p.ID_PEDIDO = ? LIMIT 1"
    );
    $stmtPedido->execute([$pedidoId]);
    $pedido = $stmtPedido->fetch();
    if (!$pedido) return null;
    if ($pagoId !== null) {
        $stmtPago = $pdo->prepare('SELECT * FROM PAGOS WHERE ID_PAGO = ? AND ID_PEDIDO = ? LIMIT 1');
        $stmtPago->execute([$pagoId, $pedidoId]);
    } else {
        $stmtPago = $pdo->prepare('SELECT * FROM PAGOS WHERE ID_PEDIDO = ? ORDER BY ID_PAGO DESC LIMIT 1');
        $stmtPago->execute([$pedidoId]);
    }
    $filaPago = $stmtPago->fetch();
    return [
        'pago' => $filaPago ? mapPago($filaPago) : null,
        'pedido' => [
            'id' => folioPedido($pedido['ID_PEDIDO']),
            'estado' => strtoupper((string)($pedido['ESTADO_PEDIDO'] ?? 'PENDIENTE')),
            'fecha' => date('Y-m-d', strtotime((string)$pedido['FECHA_PEDIDO'])),
            'fechaEntrega' => (string)($pedido['FECHA_ENTREGA'] ?? ''),
            'metodoPago' => (string)($pedido['METODO'] ?? ''),
            'total' => (float)($pedido['TOTAL'] ?? 0),
        ],
    ];
}

// Sincroniza un pago local con la sesión de Stripe ya consultada o recibida por webhook.
function aplicarSesionStripe(PDO $pdo, array $sesion): ?array
{
    $sesionId = trim((string)($sesion['id'] ?? ''));
    if ($sesionId === '') return null;
    $buscar = $pdo->prepare('SELECT ID_PAGO, ID_PEDIDO FROM PAGOS WHERE ID_SESION = ? LIMIT 1');
    $buscar->execute([$sesionId]);
    $pagoRef = $buscar->fetch();
    if (!$pagoRef) return null;
    $pagoId = (int)$pagoRef['ID_PAGO'];
    $pedidoId = (int)$pagoRef['ID_PEDIDO'];

    $estadoSesion = strtolower(trim((string)($sesion['status'] ?? '')));
    $estadoPagoStripe = strtolower(trim((string)($sesion['payment_status'] ?? '')));
    $amountTotal = isset($sesion['amount_total']) && is_numeric($sesion['amount_total']) ? (int)$sesion['amount_total'] : null;
    $currency = strtolower(trim((string)($sesion['currency'] ?? '')));
    $intento = $sesion['payment_intent'] ?? '';
    if (is_array($intento)) $intento = $intento['id'] ?? '';
    $intento = trim((string)$intento);
    if ($intento !== '') $intento = substr($intento, 0, 255);

    $pdo->beginTransaction();
    try {
        // Orden de bloqueo: PEDIDOS -> PAGOS (igual que en la creación de sesiones y cancelación).
        $lockPedido = $pdo->prepare('SELECT ID_PEDIDO, ESTADO_PEDIDO, STOCK_DESCONTADO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
        $lockPedido->execute([$pedidoId]);
        $pedido = $lockPedido->fetch();
        if (!$pedido) { $pdo->rollBack(); return null; }
        $lockPago = $pdo->prepare('SELECT * FROM PAGOS WHERE ID_PAGO = ? LIMIT 1 FOR UPDATE');
        $lockPago->execute([$pagoId]);
        $pago = $lockPago->fetch();
        if (!$pago) { $pdo->rollBack(); return null; }

        $esperado = (int)round(((float)$pago['MONTO']) * 100);
        $monedaEsperada = strtolower(trim((string)$pago['MONEDA']));
        $montoCoincide = $amountTotal !== null && $amountTotal === $esperado && $currency === $monedaEsperada;
        $estadoLocalPago = strtoupper((string)$pago['ESTADO']);

        if (!$montoCoincide) {
            if ($estadoLocalPago === 'PENDIENTE' && ($estadoPagoStripe === 'paid' || $estadoPagoStripe === 'no_payment_required' || in_array($estadoSesion, ['complete', 'expired'], true))) {
                $pdo->prepare('UPDATE PAGOS SET DETALLE = ? WHERE ID_PAGO = ?')
                    ->execute([truncarDetallePago('La sesión de Stripe no coincide en monto o moneda; revisar manualmente.'), $pagoId]);
            }
            error_log('[Capri API] Sesión Stripe ' . $sesionId . ' con monto o moneda distinta al pago ' . $pagoId . '.');
            $pdo->commit();
        } else {
            $pagado = in_array($estadoPagoStripe, ['paid', 'no_payment_required'], true);
            if ($pagado) {
                $yaPagado = in_array($estadoLocalPago, ['PAGADO', 'REEMBOLSO_PENDIENTE'], true);
                if (!$yaPagado) {
                    $estadoPedido = strtoupper((string)$pedido['ESTADO_PEDIDO']);
                    $detalle = 'Pago confirmado por Stripe.';
                    if ($estadoPedido === 'CANCELADO') {
                        $nuevoEstadoPago = 'REEMBOLSO_PENDIENTE';
                        $detalle = 'Pago recibido con el pedido cancelado; gestionar reembolso en Stripe.';
                    } else {
                        $nuevoEstadoPago = 'PAGADO';
                        if ($estadoPedido === 'PENDIENTE') {
                            $pdo->exec('SAVEPOINT capri_pago_stock');
                            try {
                                descontarStockPedido($pdo, $pedidoId);
                                $pdo->prepare("UPDATE PEDIDOS SET ESTADO_PEDIDO = 'CONFIRMADO', FECHA_CONFIRMACION = COALESCE(FECHA_CONFIRMACION, NOW()) WHERE ID_PEDIDO = ? AND ESTADO_PEDIDO = 'PENDIENTE'")->execute([$pedidoId]);
                                $pdo->exec('RELEASE SAVEPOINT capri_pago_stock');
                            } catch (DomainException $e) {
                                $pdo->exec('ROLLBACK TO SAVEPOINT capri_pago_stock');
                                $pdo->exec('RELEASE SAVEPOINT capri_pago_stock');
                                $detalle = 'Pago recibido, pero el pedido no se confirmó: ' . $e->getMessage();
                                error_log('[Capri API] Pago ' . $sesionId . ' recibido sin stock suficiente para confirmar el pedido ' . $pedidoId . ': ' . $e->getMessage());
                            }
                        } else {
                            $detalle = 'Pago confirmado por Stripe; el pedido ya estaba en estado ' . $estadoPedido . '.';
                        }
                    }
                    $pdo->prepare('UPDATE PAGOS SET ESTADO = ?, FECHA_PAGO = COALESCE(FECHA_PAGO, NOW()), ID_INTENTO_PAGO = COALESCE(?, ID_INTENTO_PAGO), DETALLE = ? WHERE ID_PAGO = ?')
                        ->execute([$nuevoEstadoPago, $intento !== '' ? $intento : null, truncarDetallePago($detalle), $pagoId]);
                } elseif ($intento !== '' && empty($pago['ID_INTENTO_PAGO'])) {
                    $pdo->prepare('UPDATE PAGOS SET ID_INTENTO_PAGO = ? WHERE ID_PAGO = ?')->execute([$intento, $pagoId]);
                }
            } elseif ($estadoSesion === 'expired') {
                if ($estadoLocalPago === 'PENDIENTE') {
                    $pdo->prepare("UPDATE PAGOS SET ESTADO = 'EXPIRADO', DETALLE = ? WHERE ID_PAGO = ?")
                        ->execute(['La sesión de pago expiró sin completarse.', $pagoId]);
                }
            } elseif ($estadoSesion === 'complete' && $estadoPagoStripe === 'unpaid') {
                if ($estadoLocalPago === 'PENDIENTE') {
                    $tiposSesion = array_map('strval', (array)($sesion['payment_method_types'] ?? []));
                    $detalleProceso = in_array('oxxo', $tiposSesion, true)
                        ? 'Pago en proceso: voucher OXXO generado; esperando el pago en tienda.'
                        : 'Pago en proceso en Stripe (método de pago diferido).';
                    $pdo->prepare('UPDATE PAGOS SET DETALLE = ? WHERE ID_PAGO = ?')
                        ->execute([$detalleProceso, $pagoId]);
                }
            }
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return obtenerResumenPagoPedido($pdo, $pedidoId, $pagoId);
}

function marcarPagoFallidoStripe(PDO $pdo, string $sesionId): void
{
    $buscar = $pdo->prepare('SELECT ID_PAGO, ID_PEDIDO FROM PAGOS WHERE ID_SESION = ? LIMIT 1');
    $buscar->execute([$sesionId]);
    $pagoRef = $buscar->fetch();
    if (!$pagoRef) return;
    $pagoId = (int)$pagoRef['ID_PAGO'];
    $pedidoId = (int)$pagoRef['ID_PEDIDO'];
    $pdo->beginTransaction();
    try {
        $lockPedido = $pdo->prepare('SELECT ID_PEDIDO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
        $lockPedido->execute([$pedidoId]);
        if (!$lockPedido->fetch()) { $pdo->rollBack(); return; }
        $lockPago = $pdo->prepare('SELECT ESTADO FROM PAGOS WHERE ID_PAGO = ? LIMIT 1 FOR UPDATE');
        $lockPago->execute([$pagoId]);
        $estado = $lockPago->fetchColumn();
        if ($estado !== false && strtoupper((string)$estado) === 'PENDIENTE') {
            $pdo->prepare("UPDATE PAGOS SET ESTADO = 'FALLIDO', DETALLE = ? WHERE ID_PAGO = ?")
                ->execute(['Stripe reportó un pago fallido o el voucher expiró sin pagarse.', $pagoId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function mapPedido(array $p): array
{
    $estado = strtoupper((string)($p['ESTADO_PEDIDO'] ?? 'PENDIENTE'));
    $facturado = !empty($p['FACTURADO']);
    if ($estado === 'FACTURADO' && !$facturado) $estado = 'CONFIRMADO';
    if ($facturado && !in_array($estado, ['CANCELADO', 'ENTREGADO'], true)) $estado = 'FACTURADO';
    return [
        'id' => folioPedido($p['ID_PEDIDO']),
        'idInterno' => (int)$p['ID_PEDIDO'],
        'fecha' => date('Y-m-d', strtotime((string)$p['FECHA_PEDIDO'])),
        'cliente' => $p['NOMBRE_CLIENTE'] ?? '',
        'rfc' => $p['RFC_CLIENTE'] ?? '',
        'correo' => $p['CORREO_CLIENTE'] ?? '',
        'telefono' => $p['CONTACTO_CLIENTE'] ?? '',
        'direccion' => $p['DIRECCION_ENVIO'] ?? '',
        'metodoPago' => $p['METODO'] ?? '',
        'fechaEntrega' => $p['FECHA_ENTREGA'] ?? '',
        'observaciones' => $p['OBSERVACIONES'] ?? '',
        'subtotal' => (float)($p['SUBTOTAL'] ?? 0),
        'iva' => (float)($p['IVA'] ?? 0),
        'total' => (float)($p['TOTAL'] ?? 0),
        'facturado' => $facturado,
        'facturaId' => $p['FACTURA_ACTIVA'] ?? '',
        'estado' => $estado,
        'items' => [],
    ];
}

function mapFactura(array $f): array
{
    return [
        'id' => folioFactura($f['ID_FACTURA']),
        'idInterno' => (int)$f['ID_FACTURA'],
        'fecha' => date('Y-m-d', strtotime((string)$f['FECHA_HORA_FACTURA'])),
        'pedidoId' => folioPedido($f['ID_PEDIDO']),
        'pedidoIdInterno' => (int)$f['ID_PEDIDO'],
        'rfc' => $f['RFC'] ?? '',
        'razon' => $f['RAZON_SOCIAL'] ?? '',
        'regimen' => $f['REGIMEN_FISCAL'] ?? '',
        'cp' => $f['CP'] ?? '',
        'uso' => $f['USO_CFDI'] ?? '',
        'formaPago' => $f['FORMA_PAGO'] ?? '',
        'metodoPago' => $f['METODO_PAGO'] ?? '',
        'correo' => $f['CORREO_ENVIO'] ?? '',
        'subtotal' => (float)($f['SUBTOTAL'] ?? 0),
        'iva' => (float)($f['IVA'] ?? 0),
        'total' => (float)($f['TOTAL'] ?? 0),
        'estado' => $f['ESTADO_FACTURA'] ?? 'PENDIENTE',
        'estadoCfdi' => $f['ESTADO_CFDI'] ?? 'NO_TIMBRADO',
        'uuidFiscal' => $f['UUID_FISCAL'] ?? '',
        'fechaTimbrado' => !empty($f['FECHA_TIMBRADO']) ? date('Y-m-d H:i', strtotime((string)$f['FECHA_TIMBRADO'])) : '',
        'pacProveedor' => $f['PAC_PROVEEDOR'] ?? '',
        'mensajeCfdi' => $f['MENSAJE_CFDI'] ?? '',
        'fechaCancelacion' => !empty($f['FECHA_CANCELACION']) ? date('Y-m-d H:i', strtotime((string)$f['FECHA_CANCELACION'])) : '',
        'cliente' => $f['NOMBRE_CLIENTE'] ?? '',
    ];
}

function textoEscalar(mixed $valor): string
{
    return is_scalar($valor) ? trim((string)$valor) : '';
}

// Extrae el código SAT de un valor como "601 - General..." o lo deja listo para validar.
function normalizarCodigoSat(mixed $valor, string $patron): string
{
    $texto = strtoupper(textoEscalar($valor));
    if ($texto !== '' && preg_match($patron, $texto, $m)) return $m[1];
    return $texto;
}

function regimenesFiscalesValidos(): array
{
    return ['601','603','605','606','607','608','610','611','612','614','615','616','617','618','619','620','621','622','623','624','625','626','628','629','630'];
}

function usosCfdiValidos(): array
{
    return ['G01','G02','G03','I01','I02','I03','I04','I05','I06','I07','I08','D01','D02','D03','D04','D05','D06','D07','D08','D09','D10','C01','S01','CP01','CN01'];
}

function formasPagoSatValidas(): array
{
    return ['01','02','03','04','05','06','08','12','13','14','15','17','23','24','25','26','27','28','29','30','31','99'];
}

// Devuelve el código SAT de forma de pago que corresponde al método registrado del pedido.
function formaPagoDesdeMetodoPago(?string $metodo): ?string
{
    $clave = function_exists('mb_strtolower') ? mb_strtolower(trim((string)$metodo), 'UTF-8') : strtolower(trim((string)$metodo));
    $clave = strtr($clave, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    $mapa = [
        'tarjeta de credito' => '04',
        'tarjeta de credito o debito' => '04',
        'tarjeta de debito' => '28',
        'pago en establecimientos autorizados' => '01',
        'pago en oxxo o tiendas de servicio' => '01',
        'efectivo contra entrega' => '01',
        'transferencia bancaria' => '03',
    ];
    return $mapa[$clave] ?? null;
}

function agregarConceptosFacturas(PDO $pdo, array $facturas): array
{
    $pedidoIds = array_values(array_unique(array_filter(
        array_map(static fn(array $f): int => (int)($f['pedidoIdInterno'] ?? 0), $facturas),
        static fn(int $id): bool => $id > 0
    )));
    if (!$pedidoIds) {
        foreach ($facturas as &$factura) $factura['conceptos'] = [];
        unset($factura);
        return $facturas;
    }

    $placeholders = implode(',', array_fill(0, count($pedidoIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT dp.ID_PEDIDO, dp.ID_PRODUCTO, p.NOMBRE_PRODUCTO,
                dp.CANTIDAD, dp.PRECIO_UNITARIO, dp.DESCUENTO
         FROM DETALLE_PEDIDO dp
         JOIN PRODUCTO p ON p.ID_PRODUCTO = dp.ID_PRODUCTO
         WHERE dp.ID_PEDIDO IN ($placeholders)
         ORDER BY dp.ID_PEDIDO, dp.ID_DETALLE_PEDIDO"
    );
    $stmt->execute($pedidoIds);
    $conceptosPorPedido = [];
    foreach ($stmt->fetchAll() as $row) {
        $cantidad = (int)$row['CANTIDAD'];
        $precio = (float)$row['PRECIO_UNITARIO'];
        $descuento = (float)$row['DESCUENTO'];
        $conceptosPorPedido[(int)$row['ID_PEDIDO']][] = [
            'codigo' => $row['ID_PRODUCTO'],
            'descripcion' => $row['NOMBRE_PRODUCTO'],
            'cantidad' => $cantidad,
            'precioUnitario' => $precio,
            'descuento' => $descuento,
            'importe' => $cantidad * $precio - $descuento,
        ];
    }

    foreach ($facturas as &$factura) {
        $factura['conceptos'] = $conceptosPorPedido[(int)$factura['pedidoIdInterno']] ?? [];
    }
    unset($factura);
    return $facturas;
}

function agregarDetallePedidos(PDO $pdo, array $pedidos): array
{
    $pedidoIds = array_values(array_unique(array_filter(
        array_map(static fn(array $p): int => (int)($p['idInterno'] ?? 0), $pedidos),
        static fn(int $id): bool => $id > 0
    )));
    if (!$pedidoIds) {
        foreach ($pedidos as &$pedido) $pedido['items'] = [];
        unset($pedido);
        return $pedidos;
    }

    $placeholders = implode(',', array_fill(0, count($pedidoIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT dp.ID_PEDIDO, dp.ID_PRODUCTO, p.NOMBRE_PRODUCTO,
                dp.CANTIDAD, dp.PRECIO_UNITARIO, dp.DESCUENTO
         FROM DETALLE_PEDIDO dp
         JOIN PRODUCTO p ON p.ID_PRODUCTO = dp.ID_PRODUCTO
         WHERE dp.ID_PEDIDO IN ($placeholders)
         ORDER BY dp.ID_PEDIDO, dp.ID_DETALLE_PEDIDO"
    );
    $stmt->execute($pedidoIds);
    $itemsPorPedido = [];
    foreach ($stmt->fetchAll() as $row) {
        $cantidad = (int)$row['CANTIDAD'];
        $precio = (float)$row['PRECIO_UNITARIO'];
        $descuento = (float)$row['DESCUENTO'];
        $itemsPorPedido[(int)$row['ID_PEDIDO']][] = [
            'id' => $row['ID_PRODUCTO'],
            'nombre' => $row['NOMBRE_PRODUCTO'],
            'cantidad' => $cantidad,
            'precioUnitario' => $precio,
            'descuento' => $descuento,
            'importe' => $cantidad * $precio - $descuento,
        ];
    }

    foreach ($pedidos as &$pedido) {
        $pedido['items'] = $itemsPorPedido[(int)$pedido['idInterno']] ?? [];
    }
    unset($pedido);
    return $pedidos;
}

function mapOC(array $o, array $filasDetalle = []): array
{
    $items = [];
    foreach ($filasDetalle ?: [$o] as $fila) {
        if (empty($fila['ID_PRODUCTO'])) continue;
        $cantidad = (int)($fila['CANTIDAD'] ?? 0);
        $costo = (float)($fila['COSTO_UNITARIO'] ?? 0);
        $items[] = [
            'productoId' => (string)$fila['ID_PRODUCTO'],
            'producto' => $fila['NOMBRE_PRODUCTO'] ?? '',
            'cantidad' => $cantidad,
            'costoUnitario' => $costo,
            'importe' => round($cantidad * $costo, 2),
        ];
    }
    $primerItem = $items[0] ?? [];
    return [
        'id' => folioOC($o['ID_ORDEN_COMPRA']),
        'idInterno' => (int)$o['ID_ORDEN_COMPRA'],
        'fechaEmision' => date('Y-m-d', strtotime((string)$o['FECHA_ORDEN'])),
        'fechaEntrega' => $o['FECHA_ENTREGA'] ?? '',
        'proveedorId' => (string)$o['ID_PROVEEDOR'],
        'proveedor' => $o['NOMBRE_PROVEEDOR'] ?? '',
        'productoId' => $primerItem['productoId'] ?? '',
        'producto' => $primerItem['producto'] ?? '',
        'cantidad' => $primerItem['cantidad'] ?? 0,
        'costoUnitario' => $primerItem['costoUnitario'] ?? 0,
        'items' => $items,
        'moneda' => $o['MONEDA'] ?? 'MXN',
        'condiciones' => $o['CONDICIONES_PAGO'] ?? '',
        'observaciones' => $o['OBSERVACIONES'] ?? '',
        'subtotal' => (float)($o['SUBTOTAL'] ?? 0),
        'iva' => (float)($o['IVA'] ?? 0),
        'total' => (float)($o['TOTAL'] ?? 0),
        'estado' => $o['ESTADO_ORDEN'] ?? 'BORRADOR',
    ];
}

function mapOCs(array $rows): array
{
    $grupos = [];
    foreach ($rows as $row) {
        $id = (int)$row['ID_ORDEN_COMPRA'];
        if (!isset($grupos[$id])) $grupos[$id] = ['orden' => $row, 'filasDetalle' => []];
        $grupos[$id]['filasDetalle'][] = $row;
    }
    return array_values(array_map(
        static fn(array $grupo): array => mapOC($grupo['orden'], $grupo['filasDetalle']),
        $grupos
    ));
}

function obtenerPedidoPorId(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        "SELECT p.ID_PEDIDO, p.FECHA_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_ENTREGA, p.DIRECCION_ENVIO,
                p.OBSERVACIONES, p.ID_CLIENTE, c.NOMBRE_CLIENTE, c.RFC_CLIENTE, c.CORREO_CLIENTE, c.CONTACTO_CLIENTE,
                mp.METODO, vt.SUBTOTAL, vt.IVA, vt.TOTAL,
                EXISTS(SELECT 1 FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA') AS FACTURADO,
                (SELECT f.FOLIO FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA' ORDER BY f.ID_FACTURA DESC LIMIT 1) AS FACTURA_ACTIVA
         FROM PEDIDOS p
         JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
         LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
         LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
         WHERE p.ID_PEDIDO = ? LIMIT 1"
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

$configPath = __DIR__ . '/config.local.php';
if (!is_file($configPath)) {
    responder(503, ['error' => 'Falta api/config.local.php. Copia config.example.php y configura MariaDB.']);
}
$config = require $configPath;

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

try {
    $db = $config['db'];
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']),
        $db['user'],
        $db['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );

    // Provisionamiento inicial: nunca se guarda la contraseña en texto plano.
    $adminName = trim((string)($config['admin']['username'] ?? ''));
    $adminPassword = (string)($config['admin']['password'] ?? '');
    if ($adminName !== '' && $adminPassword !== '' && $adminPassword !== 'CAMBIA_ESTA_CONTRASENA') {
        $check = $pdo->prepare("SELECT ID_USUARIO FROM USUARIOS WHERE NOMBRE_USUARIO = ? AND ROL = 'ADMIN' LIMIT 1");
        $check->execute([$adminName]);
        if (!$check->fetch()) {
            $create = $pdo->prepare("INSERT INTO USUARIOS (NOMBRE_USUARIO, PASSWORD_HASH, ROL) VALUES (?, ?, 'ADMIN')");
            $create->execute([$adminName, password_hash($adminPassword, PASSWORD_DEFAULT)]);
        }
    }

    $route = (string)($_GET['ruta'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    validarCsrf();

    // ---------- WEBHOOK DE STRIPE ----------
    if ($method === 'POST' && $route === 'stripe-webhook') {
        $stripe = stripeConfig($config);
        if (!$stripe || ($stripe['webhook_secret'] ?? '') === '') {
            error_log('[Capri API] Webhook de Stripe recibido sin webhook_secret configurado.');
            responder(503, ['error' => 'Webhook de pagos no configurado.']);
        }
        $payload = (string)file_get_contents('php://input');
        $cabeceraFirma = (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
        if (!stripeFirmaValida($payload, $cabeceraFirma, (string)$stripe['webhook_secret'])) {
            error_log('[Capri API] Firma de webhook de Stripe inválida.');
            responder(400, ['error' => 'Firma de webhook no válida.']);
        }
        $evento = json_decode($payload, true);
        if (!is_array($evento) || empty($evento['type'])) {
            responder(400, ['error' => 'Evento de webhook no válido.']);
        }
        $tipoEvento = (string)$evento['type'];
        $objeto = $evento['data']['object'] ?? null;
        $sesionId = is_array($objeto) ? trim((string)($objeto['id'] ?? '')) : '';
        if ($sesionId === '' || !preg_match('/^cs_[A-Za-z0-9_]{5,240}$/', $sesionId)) {
            responder(200, ['received' => true, 'ignored' => true]);
        }
        try {
            if (in_array($tipoEvento, ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.expired'], true)) {
                // Se consulta la sesión en Stripe para aplicar el estado real y no depender solo del evento.
                $sesionStripe = stripeSolicitud($stripe, 'GET', '/v1/checkout/sessions/' . rawurlencode($sesionId));
                aplicarSesionStripe($pdo, $sesionStripe);
            } elseif ($tipoEvento === 'checkout.session.async_payment_failed') {
                marcarPagoFallidoStripe($pdo, $sesionId);
            }
        } catch (Throwable $e) {
            error_log('[Capri API] Error procesando webhook Stripe ' . $tipoEvento . ': ' . $e->getMessage());
            responder(500, ['error' => 'No se pudo procesar el evento de pago.']);
        }
        responder(200, ['received' => true]);
    }

    // ---------- SESIÓN / AUTH ----------
    if ($method === 'GET' && $route === 'session') {
        $user = usuarioSesion($pdo);
        if (!$user) responder(200, ['authenticated' => false, 'csrfToken' => csrfToken()]);
        responder(200, datosSesion($user));
    }

    if ($method === 'GET' && $route === 'registro/config') {
        $recaptcha = configRecaptcha($config);
        $sinCaptchaLocal = !$recaptcha['habilitado']
            && $recaptcha['permitir_sin_captcha_local']
            && solicitudLocalSegura();
        responder(200, [
            'captcha' => [
                'habilitado' => $recaptcha['habilitado'],
                'siteKey' => $recaptcha['habilitado'] ? $recaptcha['site_key'] : '',
                'localSinCaptcha' => $sinCaptchaLocal,
            ],
        ]);
    }

    if ($method === 'POST' && $route === 'email/verificar') {
        $input = obtenerJson();
        $token = trim((string)($input['token'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            responder(400, ['ok' => false, 'mensaje' => 'El enlace de verificación no es válido o ya venció.']);
        }
        try {
            $pdo->beginTransaction();
            $consulta = $pdo->prepare('SELECT ID_USUARIO FROM VERIFICACION_EMAIL WHERE TOKEN_HASH = ? AND FECHA_USO IS NULL AND FECHA_EXPIRACION > NOW() LIMIT 1 FOR UPDATE');
            $consulta->execute([hash('sha256', $token)]);
            $idUsuario = $consulta->fetchColumn();
            if (!$idUsuario) {
                $pdo->rollBack();
                responder(400, ['ok' => false, 'mensaje' => 'El enlace de verificación no es válido o ya venció. Solicita uno nuevo.']);
            }
            $pdo->prepare('UPDATE USUARIOS SET EMAIL_VERIFICADO = 1 WHERE ID_USUARIO = ? AND ROL = \'CLIENTE\'')
                ->execute([(int)$idUsuario]);
            $pdo->prepare('UPDATE VERIFICACION_EMAIL SET FECHA_USO = NOW() WHERE ID_USUARIO = ? AND FECHA_USO IS NULL')
                ->execute([(int)$idUsuario]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException) {
                error_log('[Capri API] No se pudo confirmar el correo: ' . $e->getMessage());
                responder(503, ['ok' => false, 'mensaje' => 'No se pudo completar la verificación. Inténtalo de nuevo más tarde.']);
            }
            throw $e;
        }
        responder(200, ['ok' => true, 'mensaje' => 'Correo verificado. Ya puedes iniciar sesión en Capri.']);
    }

    if ($method === 'POST' && $route === 'email/verificacion/reenviar') {
        $input = obtenerJson();
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $captchaToken = (string)($input['captchaToken'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            responder(422, ['error' => 'Escribe un correo electrónico válido.']);
        }
        urlBaseSitioRequerida($config, 'El envío de verificación no está disponible. Configura una URL canónica segura en mail.url_base o stripe.url_base.');
        $ip = ipCliente();
        verificarRecaptcha($config, $captchaToken, $ip);
        $emailHash = hash('sha256', $email);
        validarLimiteVerificacion($pdo, $ip, $emailHash);
        try {
            $pdo->beginTransaction();
            $buscar = $pdo->prepare("SELECT U.ID_USUARIO, U.EMAIL_VERIFICADO, C.NOMBRE_CLIENTE FROM USUARIOS U JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE U.NOMBRE_USUARIO = ? AND U.ROL = 'CLIENTE' LIMIT 1 FOR UPDATE");
            $buscar->execute([$email]);
            $usuario = $buscar->fetch();
            if (!$usuario || (int)$usuario['EMAIL_VERIFICADO'] === 1) {
                $registrarIntento = $pdo->prepare('INSERT INTO VERIFICACION_EMAIL (EMAIL_HASH, IP_SOLICITUD, FECHA_EXPIRACION, FECHA_USO) VALUES (?, ?, NOW(), NOW())');
                $registrarIntento->execute([$emailHash, $ip]);
                $pdo->commit();
                responder(200, ['mensaje' => 'Si la cuenta existe y necesita verificación, enviaremos un nuevo enlace.']);
            }
            $pdo->prepare('UPDATE VERIFICACION_EMAIL SET FECHA_USO = NOW() WHERE ID_USUARIO = ? AND FECHA_USO IS NULL')
                ->execute([(int)$usuario['ID_USUARIO']]);
            $token = bin2hex(random_bytes(32));
            $insertar = $pdo->prepare('INSERT INTO VERIFICACION_EMAIL (ID_USUARIO, EMAIL_HASH, TOKEN_HASH, IP_SOLICITUD, FECHA_EXPIRACION) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))');
            $insertar->execute([(int)$usuario['ID_USUARIO'], $emailHash, hash('sha256', $token), $ip]);
            $nombre = (string)$usuario['NOMBRE_CLIENTE'];
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException) {
                error_log('[Capri API] No se pudo preparar el reenvío de verificación: ' . $e->getMessage());
                responder(503, ['error' => 'No se pudo preparar el correo de verificación. Inténtalo más tarde.']);
            }
            throw $e;
        }
        if (!enviarCorreoVerificacion($config, $email, $nombre, $token)) {
            error_log('[Capri API] Falló el envío del correo de verificación para el hash ' . $emailHash . '.');
            responder(503, ['error' => 'La cuenta sigue pendiente. No se pudo enviar el correo; revisa la configuración SMTP e inténtalo de nuevo.']);
        }
        responder(200, ['mensaje' => 'Si la cuenta existe y necesita verificación, enviaremos un nuevo enlace.']);
    }

    if ($method === 'POST' && $route === 'login') {
        $input = obtenerJson();
        $usuarioLogin = trim((string)($input['usuario'] ?? ''));
        $passwordLogin = (string)($input['password'] ?? '');
        if ($usuarioLogin === '' || strlen($usuarioLogin) > 100 || $passwordLogin === '' || strlen($passwordLogin) > 200) {
            responder(422, ['error' => 'El usuario o la contraseña no tienen un formato válido.']);
        }
        if (str_contains($usuarioLogin, '@') && !filter_var($usuarioLogin, FILTER_VALIDATE_EMAIL)) {
            responder(422, ['error' => 'Escribe un correo electrónico válido o el nombre de usuario configurado.']);
        }
        $ip = ipCliente();
        try {
            $cuentaFallos = $pdo->prepare('SELECT COUNT(*) FROM INTENTOS_LOGIN WHERE IP = ? AND USUARIO = ? AND EXITOSO = 0 AND FECHA_INTENTO >= (NOW() - INTERVAL 15 MINUTE)');
            $cuentaFallos->execute([$ip, strtolower($usuarioLogin)]);
            $fallosUsuario = (int)$cuentaFallos->fetchColumn();
            $cuentaFallosIp = $pdo->prepare('SELECT COUNT(*) FROM INTENTOS_LOGIN WHERE IP = ? AND EXITOSO = 0 AND FECHA_INTENTO >= (NOW() - INTERVAL 15 MINUTE)');
            $cuentaFallosIp->execute([$ip]);
            $fallosIp = (int)$cuentaFallosIp->fetchColumn();
        } catch (PDOException $e) {
            error_log('[Capri API] Control de intentos no disponible: ' . $e->getMessage());
            responder(503, ['error' => 'El control de seguridad del inicio de sesión no está disponible. Aplica la migración 004_seguridad_login.sql.']);
        }
        if ($fallosUsuario >= 5 || $fallosIp >= 20) {
            header('Retry-After: 900');
            responder(429, ['error' => 'Demasiados intentos fallidos. Espera 15 minutos antes de volver a intentarlo.']);
        }
        $stmt = $pdo->prepare("SELECT U.ID_USUARIO, U.NOMBRE_USUARIO, U.PASSWORD_HASH, U.EMAIL_VERIFICADO, U.VERSION_SESION, U.ROL, U.ID_CLIENTE, U.FOTO_PERFIL, C.NOMBRE_CLIENTE, C.CORREO_CLIENTE, C.RFC_CLIENTE, C.CONTACTO_CLIENTE, C.DIRECCION_CLIENTE FROM USUARIOS U LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE (U.NOMBRE_USUARIO = ? OR C.CORREO_CLIENTE = ?) AND U.ESTADO = 1 LIMIT 1");
        $stmt->execute([$usuarioLogin, $usuarioLogin]);
        $user = $stmt->fetch();
        $exito = $user && password_verify($passwordLogin, (string)$user['PASSWORD_HASH']);
        try {
            $registrar = $pdo->prepare('INSERT INTO INTENTOS_LOGIN (IP, USUARIO, EXITOSO) VALUES (?, ?, ?)');
            $registrar->execute([$ip, strtolower($usuarioLogin), $exito ? 1 : 0]);
            if ($exito) {
                $limpiar = $pdo->prepare('DELETE FROM INTENTOS_LOGIN WHERE IP = ? AND USUARIO = ? AND EXITOSO = 0');
                $limpiar->execute([$ip, strtolower($usuarioLogin)]);
            }
        } catch (PDOException $e) {
            error_log('[Capri API] No se pudo registrar el intento de acceso: ' . $e->getMessage());
            responder(503, ['error' => 'No se pudo registrar el intento de inicio de sesión. Inténtalo más tarde.']);
        }
        if (random_int(1, 100) === 1) {
            try {
                $pdo->exec('DELETE FROM INTENTOS_LOGIN WHERE FECHA_INTENTO < (NOW() - INTERVAL 7 DAY)');
            } catch (PDOException $e) {
                error_log('[Capri API] No se pudieron limpiar intentos de acceso antiguos: ' . $e->getMessage());
            }
        }
        if (!$exito) {
            responder(401, ['error' => 'Usuario inexistente o contraseña incorrecta.']);
        }
        if ($user['ROL'] === 'CLIENTE' && (int)$user['EMAIL_VERIFICADO'] !== 1) {
            responder(403, ['error' => 'Confirma tu correo desde el enlace que enviamos antes de iniciar sesión.']);
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['ID_USUARIO'];
        $_SESSION['version_sesion'] = (int)$user['VERSION_SESION'];
        $_SESSION['role'] = $user['ROL'];
        $_SESSION['username'] = $user['NOMBRE_USUARIO'];
        rotarCsrfToken();
        responder(200, datosSesion($user));
    }

    if ($method === 'POST' && $route === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => (bool)$params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_destroy();
        responder(200, ['ok' => true]);
    }

    if ($method === 'POST' && $route === 'clientes') {
        $input = obtenerJson();
        $nombre = trim((string)($input['nombre'] ?? ''));
        $apellido = trim((string)($input['apellido'] ?? ''));
        $name = trim($nombre . ' ' . $apellido);
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $password = (string)($input['password'] ?? '');
        $confirmacion = (string)($input['confirmacion'] ?? '');
        $captchaToken = (string)($input['captchaToken'] ?? '');
        if ($password !== $confirmacion) {
            responder(422, ['error' => 'Las contraseñas no coinciden.']);
        }
        if ($nombre === '' || $apellido === '' || strlen($name) > 80 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100 || strlen($password) < 8 || strlen($password) > 200) {
            responder(422, ['error' => 'Completa los datos y usa una contraseña de entre 8 y 200 caracteres.']);
        }
        if (preg_match('/[A-ZÁÉÍÓÚÜÑ]/u', $password) !== 1 || preg_match('/[0-9]/', $password) !== 1) {
            responder(422, ['error' => 'La contraseña debe incluir al menos una mayúscula y un número.']);
        }
        urlBaseSitioRequerida($config, 'El registro no está disponible. Configura una URL canónica segura en mail.url_base o stripe.url_base.');
        $ip = ipCliente();
        verificarRecaptcha($config, $captchaToken, $ip);
        $emailHash = hash('sha256', $email);
        validarLimiteVerificacion($pdo, $ip, $emailHash);
        $pdo->beginTransaction();
        try {
            $findClient = $pdo->prepare('SELECT ID_CLIENTE FROM CLIENTES WHERE CORREO_CLIENTE = ? LIMIT 1 FOR UPDATE');
            $findClient->execute([$email]);
            $existingClientId = $findClient->fetchColumn();
            $findUser = $pdo->prepare('SELECT ID_USUARIO FROM USUARIOS WHERE NOMBRE_USUARIO = ? OR (ID_CLIENTE IS NOT NULL AND ID_CLIENTE = ?) LIMIT 1');
            $findUser->execute([$email, $existingClientId ?: 0]);
            if ($findUser->fetch()) {
                $pdo->rollBack();
                responder(409, ['error' => 'Ya existe una cuenta con ese correo.']);
            }
            if ($existingClientId) {
                // Un pedido de invitado pudo crear el cliente sin usuario; se reutiliza al registrarse.
                $clientId = (int)$existingClientId;
                $pdo->prepare('UPDATE CLIENTES SET NOMBRE_CLIENTE = ?, ESTADO_CLIENTE = 1 WHERE ID_CLIENTE = ?')->execute([$name, $clientId]);
            } else {
                $createClient = $pdo->prepare('INSERT INTO CLIENTES (NOMBRE_CLIENTE, CORREO_CLIENTE) VALUES (?, ?)');
                $createClient->execute([$name, $email]);
                $clientId = (int)$pdo->lastInsertId();
            }
            $createUser = $pdo->prepare("INSERT INTO USUARIOS (ID_CLIENTE, NOMBRE_USUARIO, PASSWORD_HASH, EMAIL_VERIFICADO, ROL) VALUES (?, ?, ?, 0, 'CLIENTE')");
            $createUser->execute([$clientId, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$pdo->lastInsertId();
            $token = bin2hex(random_bytes(32));
            $insertarVerificacion = $pdo->prepare('INSERT INTO VERIFICACION_EMAIL (ID_USUARIO, EMAIL_HASH, TOKEN_HASH, IP_SOLICITUD, FECHA_EXPIRACION) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))');
            $insertarVerificacion->execute([$userId, $emailHash, hash('sha256', $token), $ip]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException && str_contains($e->getMessage(), '1062')) {
                responder(409, ['error' => 'Ya existe una cuenta con ese correo.']);
            }
            throw $e;
        }
        if (!enviarCorreoVerificacion($config, $email, $name, $token)) {
            error_log('[Capri API] Falló el envío del correo de verificación para el hash ' . $emailHash . '.');
            responder(503, [
                'error' => 'La cuenta se creó, pero no se pudo enviar el correo. Verifica la configuración SMTP y usa Reenviar correo de verificación.',
                'verificationPending' => true,
            ]);
        }
        responder(201, ['id' => $clientId, 'nombre' => $name, 'email' => $email, 'mensaje' => 'Cuenta creada. Revisa tu correo para activarla.']);
    }

    if ($method === 'GET' && $route === 'perfil') {
        $user = usuarioAutenticadoRequerido($pdo);
        responder(200, ['perfil' => obtenerPerfilCliente($pdo, $user)]);
    }

    if ($method === 'PATCH' && $route === 'perfil') {
        $user = usuarioAutenticadoRequerido($pdo);
        if (($user['ROL'] ?? '') !== 'CLIENTE') {
            responder(403, ['error' => 'Solo las cuentas de cliente pueden editar este perfil.']);
        }
        $input = obtenerJson();
        $name = trim((string)($input['nombre'] ?? ''));
        $phone = trim((string)($input['telefono'] ?? ''));
        $address = trim((string)($input['direccion'] ?? ''));
        $fiscalInput = is_array($input['fiscal'] ?? null) ? $input['fiscal'] : [];
        $rfc = strtoupper(trim((string)($input['rfc'] ?? $fiscalInput['rfc'] ?? '')));
        if ($name === '' || longitudTexto($name) > 80) {
            responder(422, ['error' => 'El nombre es obligatorio y debe tener máximo 80 caracteres.']);
        }
        if (longitudTexto($phone) > 20 || longitudTexto($address) > 500) {
            responder(422, ['error' => 'Revisa los datos de contacto y la dirección.']);
        }
        if ($rfc !== '' && !preg_match('/^[A-ZÑ&0-9]{12,13}$/', $rfc)) {
            responder(422, ['error' => 'El RFC no es válido.']);
        }

        $clavesFiscales = ['razonSocial', 'regimen', 'cp', 'calle', 'colonia', 'correoFiscal'];
        $incluyeFiscal = is_array($input['fiscal'] ?? null);
        foreach ($clavesFiscales as $claveFiscal) {
            if (array_key_exists($claveFiscal, $input)) {
                $incluyeFiscal = true;
                break;
            }
        }
        $fiscal = [
            'rfc' => $rfc,
            'razonSocial' => trim((string)($fiscalInput['razonSocial'] ?? $input['razonSocial'] ?? '')),
            'regimen' => trim((string)($fiscalInput['regimen'] ?? $input['regimen'] ?? '')),
            'cp' => trim((string)($fiscalInput['cp'] ?? $input['cp'] ?? '')),
            'calle' => trim((string)($fiscalInput['calle'] ?? $input['calle'] ?? '')),
            'colonia' => trim((string)($fiscalInput['colonia'] ?? $input['colonia'] ?? '')),
            'correoFiscal' => strtolower(trim((string)($fiscalInput['correoFiscal'] ?? $input['correoFiscal'] ?? ''))),
        ];
        if (preg_match('/^(\d{3})/', $fiscal['regimen'], $coincidenciaRegimen)) {
            $fiscal['regimen'] = $coincidenciaRegimen[1];
        }
        $tieneDetalleFiscal = $fiscal['razonSocial'] !== '' || $fiscal['regimen'] !== '' || $fiscal['cp'] !== ''
            || $fiscal['calle'] !== '' || $fiscal['colonia'] !== '' || $fiscal['correoFiscal'] !== '';
        if ($tieneDetalleFiscal) {
            if ($fiscal['rfc'] === '') {
                responder(422, ['error' => 'El RFC es obligatorio para guardar los datos fiscales.']);
            }
            if ($fiscal['razonSocial'] === '' || longitudTexto($fiscal['razonSocial']) > 150) {
                responder(422, ['error' => 'La razón social es obligatoria y debe tener máximo 150 caracteres.']);
            }
            if (!preg_match('/^\d{3}$/', $fiscal['regimen'])) {
                responder(422, ['error' => 'Selecciona un régimen fiscal válido de 3 dígitos.']);
            }
            if (!preg_match('/^\d{5}$/', $fiscal['cp'])) {
                responder(422, ['error' => 'El código postal fiscal debe tener 5 dígitos.']);
            }
            if (longitudTexto($fiscal['calle']) > 80 || longitudTexto($fiscal['colonia']) > 60) {
                responder(422, ['error' => 'La calle admite máximo 80 caracteres y la colonia máximo 60.']);
            }
            if ($fiscal['correoFiscal'] !== '' && (!filter_var($fiscal['correoFiscal'], FILTER_VALIDATE_EMAIL) || longitudTexto($fiscal['correoFiscal']) > 100)) {
                responder(422, ['error' => 'El correo fiscal no es válido.']);
            }
        }

        $pdo->beginTransaction();
        try {
            if ($incluyeFiscal && $tieneDetalleFiscal) {
                // Reutiliza la misma ficha fiscal que usaría la facturación; si los datos clave cambian,
                // se crea una nueva ficha para no alterar el historial de facturas ya emitidas.
                $calle = $fiscal['calle'] ?: null;
                $colonia = $fiscal['colonia'] ?: null;
                $correoFiscal = $fiscal['correoFiscal'] ?: null;
                $buscarFiscal = $pdo->prepare(
                    'SELECT ID_DATOS_FISCALES
                     FROM DATOS_FISCALES
                     WHERE RFC = ? AND RAZON_SOCIAL = ? AND REGIMEN_FISCAL = ? AND CP = ?
                       AND CALLE <=> ? AND COLONIA <=> ? AND CORREO_FISCAL <=> ?
                     ORDER BY ID_DATOS_FISCALES LIMIT 1 FOR UPDATE'
                );
                $buscarFiscal->execute([
                    $fiscal['rfc'],
                    $fiscal['razonSocial'],
                    $fiscal['regimen'],
                    $fiscal['cp'],
                    $calle,
                    $colonia,
                    $correoFiscal,
                ]);
                $fiscalId = (int)($buscarFiscal->fetchColumn() ?: 0);
                if ($fiscalId <= 0) {
                    $pdo->prepare('INSERT INTO DATOS_FISCALES (RFC, RAZON_SOCIAL, REGIMEN_FISCAL, CP, CALLE, COLONIA, CORREO_FISCAL) VALUES (?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$fiscal['rfc'], $fiscal['razonSocial'], $fiscal['regimen'], $fiscal['cp'], $calle, $colonia, $correoFiscal]);
                    $fiscalId = (int)$pdo->lastInsertId();
                }
                $pdo->prepare('UPDATE CLIENTES SET NOMBRE_CLIENTE = ?, CONTACTO_CLIENTE = ?, DIRECCION_CLIENTE = ?, RFC_CLIENTE = ?, ID_DATOS_FISCALES = ? WHERE ID_CLIENTE = ?')
                    ->execute([$name, $phone ?: null, $address ?: null, $fiscal['rfc'], $fiscalId, (int)$user['ID_CLIENTE']]);
            } elseif ($incluyeFiscal) {
                $pdo->prepare('UPDATE CLIENTES SET NOMBRE_CLIENTE = ?, CONTACTO_CLIENTE = ?, DIRECCION_CLIENTE = ?, RFC_CLIENTE = ?, ID_DATOS_FISCALES = NULL WHERE ID_CLIENTE = ?')
                    ->execute([$name, $phone ?: null, $address ?: null, $fiscal['rfc'] ?: null, (int)$user['ID_CLIENTE']]);
            } else {
                $pdo->prepare('UPDATE CLIENTES SET NOMBRE_CLIENTE = ?, CONTACTO_CLIENTE = ?, DIRECCION_CLIENTE = ?, RFC_CLIENTE = ? WHERE ID_CLIENTE = ?')
                    ->execute([$name, $phone ?: null, $address ?: null, $rfc ?: null, (int)$user['ID_CLIENTE']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $actualizado = usuarioSesion($pdo);
        responder(200, ['perfil' => obtenerPerfilCliente($pdo, $actualizado ?: $user)]);
    }

    if ($method === 'POST' && $route === 'perfil/foto') {
        $user = usuarioAutenticadoRequerido($pdo);
        $archivo = $_FILES['foto'] ?? null;
        if (!is_array($archivo)) {
            responder(422, ['error' => 'Selecciona una foto de perfil JPG, PNG o WebP de máximo 3 MB.']);
        }
        $codigoError = (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($codigoError === UPLOAD_ERR_INI_SIZE || $codigoError === UPLOAD_ERR_FORM_SIZE) {
            responder(422, ['error' => 'La foto de perfil debe pesar máximo 3 MB.']);
        }
        $tmpName = (string)($archivo['tmp_name'] ?? '');
        $tamano = (int)($archivo['size'] ?? 0);
        if ($codigoError !== UPLOAD_ERR_OK || $tmpName === '' || !is_uploaded_file($tmpName) || $tamano <= 0 || $tamano > 3 * 1024 * 1024) {
            responder(422, ['error' => 'La foto de perfil debe ser JPG, PNG o WebP y pesar máximo 3 MB.']);
        }
        $info = @getimagesize($tmpName);
        if (!is_array($info) || (int)$info[0] < 1 || (int)$info[1] < 1 || (int)$info[0] > 8000 || (int)$info[1] > 8000) {
            responder(422, ['error' => 'La foto de perfil no es una imagen válida de máximo 8000 px por lado.']);
        }
        $mime = detectarMimeImagen($tmpName);
        $extensiones = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if ($mime === null || !isset($extensiones[$mime]) || ($info['mime'] ?? '') !== $mime) {
            responder(422, ['error' => 'Solo se aceptan fotos de perfil JPG, PNG o WebP válidas.']);
        }
        $directorio = dirname(__DIR__) . '/uploads/perfiles';
        if (!is_dir($directorio) && !mkdir($directorio, 0755, true) && !is_dir($directorio)) {
            error_log('[Capri API] No se pudo crear la carpeta uploads/perfiles.');
            responder(500, ['error' => 'No se pudo preparar la carpeta de fotos de perfil.']);
        }
        $nombreArchivo = bin2hex(random_bytes(16)) . '.' . $extensiones[$mime];
        $destino = $directorio . '/' . $nombreArchivo;
        if (!move_uploaded_file($tmpName, $destino)) {
            responder(500, ['error' => 'No se pudo guardar la foto de perfil.']);
        }
        @chmod($destino, 0644);
        $rutaRelativa = 'uploads/perfiles/' . $nombreArchivo;
        $anterior = (string)($user['FOTO_PERFIL'] ?? '');
        try {
            $actualizarFoto = $pdo->prepare('UPDATE USUARIOS SET FOTO_PERFIL = ? WHERE ID_USUARIO = ? AND ESTADO = 1');
            $actualizarFoto->execute([$rutaRelativa, (int)$user['ID_USUARIO']]);
            if ($actualizarFoto->rowCount() !== 1) {
                if (is_file($destino) && !@unlink($destino)) {
                    error_log('[Capri API] No se pudo eliminar una foto de perfil que no quedó asociada a una cuenta.');
                }
                responder(401, ['error' => 'La sesión ya no está disponible. Inicia sesión e inténtalo de nuevo.']);
            }
        } catch (Throwable $e) {
            if (is_file($destino) && !@unlink($destino)) {
                error_log('[Capri API] No se pudo eliminar una foto de perfil tras fallar su actualización.');
            }
            throw $e;
        }
        if ($anterior !== '' && $anterior !== $rutaRelativa) eliminarFotoPerfilAnterior($anterior);
        $actualizado = usuarioSesion($pdo);
        responder(200, [
            'ok' => true,
            'foto' => $rutaRelativa,
            'perfil' => $actualizado ? obtenerPerfilCliente($pdo, $actualizado) : null,
        ]);
    }

    if ($method === 'POST' && $route === 'perfil/correo') {
        $user = usuarioAutenticadoRequerido($pdo);
        if (($user['ROL'] ?? '') !== 'CLIENTE') {
            responder(403, ['error' => 'El cambio de correo solo está disponible para cuentas de cliente.']);
        }
        $input = obtenerJson();
        $nuevoCorreo = strtolower(trim((string)($input['correo'] ?? $input['email'] ?? '')));
        if ($nuevoCorreo === '' || !filter_var($nuevoCorreo, FILTER_VALIDATE_EMAIL) || longitudTexto($nuevoCorreo) > 100) {
            responder(422, ['error' => 'Escribe un correo electrónico válido de máximo 100 caracteres.']);
        }
        $correoActual = strtolower(trim((string)(($user['CORREO_CLIENTE'] ?? '') ?: ($user['NOMBRE_USUARIO'] ?? ''))));
        if ($nuevoCorreo === $correoActual) {
            responder(422, ['error' => 'Ese ya es tu correo electrónico actual.']);
        }
        $urlBase = urlBaseSitioRequerida($config, 'El cambio de correo no está disponible. Configura una URL canónica segura en mail.url_base o stripe.url_base.');
        $userId = (int)$user['ID_USUARIO'];
        $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
        $ip = ipCliente();
        try {
            $porIp = $pdo->prepare('SELECT COUNT(*) FROM CAMBIO_CORREO WHERE IP_SOLICITUD = ? AND FECHA_CREACION >= (NOW() - INTERVAL 15 MINUTE)');
            $porIp->execute([$ip]);
            if ((int)$porIp->fetchColumn() >= 5) {
                header('Retry-After: 900');
                responder(429, ['error' => 'Se solicitaron demasiados cambios de correo. Espera unos minutos antes de intentarlo de nuevo.']);
            }
            $porUsuario = $pdo->prepare('SELECT COUNT(*) FROM CAMBIO_CORREO WHERE ID_USUARIO = ? AND FECHA_CREACION >= (NOW() - INTERVAL 10 MINUTE)');
            $porUsuario->execute([$userId]);
            if ((int)$porUsuario->fetchColumn() >= 3) {
                header('Retry-After: 600');
                responder(429, ['error' => 'Solicitaste demasiados enlaces de verificación. Espera unos minutos antes de intentarlo de nuevo.']);
            }
            $duplicadoCliente = $pdo->prepare("SELECT ID_CLIENTE FROM CLIENTES WHERE LOWER(COALESCE(CORREO_CLIENTE, '')) = ? AND ID_CLIENTE <> ? LIMIT 1");
            $duplicadoCliente->execute([$nuevoCorreo, $clienteId]);
            $duplicadoUsuario = $pdo->prepare('SELECT ID_USUARIO FROM USUARIOS WHERE LOWER(NOMBRE_USUARIO) = ? AND ID_USUARIO <> ? LIMIT 1');
            $duplicadoUsuario->execute([$nuevoCorreo, $userId]);
            if ($duplicadoCliente->fetchColumn() || $duplicadoUsuario->fetchColumn()) {
                responder(409, ['error' => 'Ese correo ya está registrado en otra cuenta.']);
            }
        } catch (PDOException $e) {
            error_log('[Capri API] Cambio de correo no disponible: ' . $e->getMessage());
            responder(503, ['error' => 'El cambio de correo no está disponible. Aplica la migración 012_perfil_integral.sql.']);
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $cambioId = 0;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE CAMBIO_CORREO SET FECHA_USO = NOW() WHERE ID_USUARIO = ? AND FECHA_USO IS NULL')->execute([$userId]);
            $pdo->prepare('INSERT INTO CAMBIO_CORREO (ID_USUARIO, CORREO_NUEVO, TOKEN_HASH, IP_SOLICITUD, FECHA_EXPIRACION) VALUES (?, ?, ?, ?, (NOW() + INTERVAL 30 MINUTE))')
                ->execute([$userId, $nuevoCorreo, $tokenHash, $ip]);
            $cambioId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException) {
                error_log('[Capri API] No se pudo crear el token de cambio de correo: ' . $e->getMessage());
                responder(503, ['error' => 'El cambio de correo no está disponible. Aplica la migración 012_perfil_integral.sql.']);
            }
            throw $e;
        }

        $enlace = $urlBase . '/index.html?cambiar-correo=1&token=' . rawurlencode($token);
        $nombre = trim((string)(($user['NOMBRE_CLIENTE'] ?? '') ?: ($user['NOMBRE_USUARIO'] ?? ''))) ?: 'cliente';
        $cuerpo = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Hola ' . escaparCorreo($nombre) . ',</p>'
            . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Solicitaste cambiar el correo de acceso de tu cuenta Capri de <strong>' . escaparCorreo($correoActual) . '</strong> a <strong>' . escaparCorreo($nuevoCorreo) . '</strong>.</p>'
            . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Confirma el cambio con el siguiente enlace. Es válido durante 30 minutos y solo puede usarse una vez.</p>'
            . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Si no solicitaste este cambio, ignora este correo y tu cuenta conservará su correo actual.</p>';
        $html = plantillaCorreo('Confirma tu nuevo correo', $cuerpo, 'Confirmar nuevo correo', $enlace, 'Por seguridad, no compartas este enlace con nadie.');
        $texto = "Hola {$nombre},\n\nSolicitaste cambiar el correo de acceso de tu cuenta Capri de {$correoActual} a {$nuevoCorreo}.\n\nAbre este enlace para confirmar el cambio (válido 30 minutos y un solo uso):\n{$enlace}\n\nSi no solicitaste este cambio, ignora este correo y tu cuenta conservará su correo actual.";
        if (!enviarCorreo($config, $nuevoCorreo, 'Confirma tu nuevo correo · Capri', $html, $texto)) {
            try {
                $pdo->prepare('UPDATE CAMBIO_CORREO SET FECHA_USO = NOW() WHERE ID_CAMBIO = ?')->execute([$cambioId]);
            } catch (PDOException $e) {
                error_log('[Capri API] No se pudo invalidar el token tras fallar el envío: ' . $e->getMessage());
            }
            responder(503, ['error' => 'No se pudo enviar el correo de verificación. Inténtalo de nuevo más tarde.']);
        }
        if (random_int(1, 20) === 1) {
            try {
                $pdo->exec('DELETE FROM CAMBIO_CORREO WHERE FECHA_EXPIRACION < (NOW() - INTERVAL 1 DAY) OR FECHA_USO < (NOW() - INTERVAL 7 DAY)');
            } catch (PDOException $e) {
                error_log('[Capri API] No se pudieron limpiar tokens de cambio de correo antiguos: ' . $e->getMessage());
            }
        }
        $actualizado = usuarioSesion($pdo);
        responder(200, [
            'ok' => true,
            'mensaje' => 'Te enviamos un enlace de verificación a ' . $nuevoCorreo . '. Revisa tu bandeja de entrada para confirmar el cambio.',
            'perfil' => $actualizado ? obtenerPerfilCliente($pdo, $actualizado) : null,
        ]);
    }

    if ($method === 'POST' && $route === 'perfil/correo/confirmar') {
        $input = obtenerJson();
        $token = strtolower(trim((string)($input['token'] ?? '')));
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            responder(422, ['error' => 'El enlace de verificación no es válido o ya expiró. Solicita uno nuevo.']);
        }
        $tokenHash = hash('sha256', $token);
        $userId = 0;
        $correoNuevo = '';
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "SELECT C.ID_CAMBIO, C.ID_USUARIO, C.CORREO_NUEVO, U.ID_CLIENTE, U.ROL, U.ESTADO
                 FROM CAMBIO_CORREO C
                 INNER JOIN USUARIOS U ON U.ID_USUARIO = C.ID_USUARIO
                 WHERE C.TOKEN_HASH = ? AND C.FECHA_USO IS NULL AND C.FECHA_EXPIRACION >= NOW()
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$tokenHash]);
            $registro = $stmt->fetch();
            if (!$registro || (int)$registro['ESTADO'] !== 1 || ($registro['ROL'] ?? '') !== 'CLIENTE') {
                $pdo->rollBack();
                responder(422, ['error' => 'El enlace de verificación no es válido o ya expiró. Solicita uno nuevo.']);
            }
            $userId = (int)$registro['ID_USUARIO'];
            $clienteId = (int)($registro['ID_CLIENTE'] ?? 0);
            $correoNuevo = strtolower(trim((string)$registro['CORREO_NUEVO']));
            if ($clienteId <= 0 || $correoNuevo === '' || !filter_var($correoNuevo, FILTER_VALIDATE_EMAIL) || longitudTexto($correoNuevo) > 100) {
                $pdo->rollBack();
                responder(422, ['error' => 'El enlace de verificación no es válido o ya expiró. Solicita uno nuevo.']);
            }
            $bloquearCliente = $pdo->prepare('SELECT ID_CLIENTE FROM CLIENTES WHERE ID_CLIENTE = ? LIMIT 1 FOR UPDATE');
            $bloquearCliente->execute([$clienteId]);
            if (!$bloquearCliente->fetch()) {
                $pdo->rollBack();
                responder(422, ['error' => 'La cuenta asociada ya no está disponible.']);
            }
            $duplicadoCliente = $pdo->prepare("SELECT ID_CLIENTE FROM CLIENTES WHERE LOWER(COALESCE(CORREO_CLIENTE, '')) = ? AND ID_CLIENTE <> ? LIMIT 1 FOR UPDATE");
            $duplicadoCliente->execute([$correoNuevo, $clienteId]);
            if ($duplicadoCliente->fetch()) {
                $pdo->rollBack();
                responder(409, ['error' => 'Ese correo ya está registrado en otra cuenta. Solicita otro correo.']);
            }
            $duplicadoUsuario = $pdo->prepare('SELECT ID_USUARIO FROM USUARIOS WHERE LOWER(NOMBRE_USUARIO) = ? AND ID_USUARIO <> ? LIMIT 1 FOR UPDATE');
            $duplicadoUsuario->execute([$correoNuevo, $userId]);
            if ($duplicadoUsuario->fetch()) {
                $pdo->rollBack();
                responder(409, ['error' => 'Ese correo ya está registrado en otra cuenta. Solicita otro correo.']);
            }
            $pdo->prepare('UPDATE CLIENTES SET CORREO_CLIENTE = ? WHERE ID_CLIENTE = ?')->execute([$correoNuevo, $clienteId]);
            $pdo->prepare("UPDATE USUARIOS SET NOMBRE_USUARIO = ? WHERE ID_USUARIO = ? AND ESTADO = 1 AND ROL = 'CLIENTE'")->execute([$correoNuevo, $userId]);
            $pdo->prepare('UPDATE CAMBIO_CORREO SET FECHA_USO = NOW() WHERE ID_USUARIO = ? AND FECHA_USO IS NULL')->execute([$userId]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (str_contains($e->getMessage(), '1062')) {
                responder(409, ['error' => 'Ese correo ya está registrado en otra cuenta. Solicita otro correo.']);
            }
            error_log('[Capri API] Confirmación de cambio de correo no disponible: ' . $e->getMessage());
            responder(503, ['error' => 'El cambio de correo no está disponible. Aplica la migración 012_perfil_integral.sql.']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $mismoUsuario = !empty($_SESSION['user_id']) && (int)$_SESSION['user_id'] === $userId;
        $perfil = null;
        if ($mismoUsuario) {
            $_SESSION['username'] = $correoNuevo;
            session_regenerate_id(true);
            rotarCsrfToken();
            $actualizado = usuarioSesion($pdo);
            if ($actualizado) $perfil = obtenerPerfilCliente($pdo, $actualizado);
        }
        $respuesta = [
            'ok' => true,
            'email' => $correoNuevo,
            'mensaje' => 'Tu correo de acceso se actualizó correctamente. Ya puedes iniciar sesión con ' . $correoNuevo . '.',
        ];
        if ($perfil !== null) {
            $respuesta['perfil'] = $perfil;
            $respuesta['csrfToken'] = csrfToken();
        }
        responder(200, $respuesta);
    }

    if ($method === 'PATCH' && $route === 'password') {
        $user = usuarioAutenticadoRequerido($pdo);
        $input = obtenerJson();
        $actual = (string)($input['actual'] ?? '');
        $nueva = (string)($input['nueva'] ?? '');
        if (strlen($nueva) < 8) responder(422, ['error' => 'La nueva contraseña debe tener al menos 8 caracteres.']);
        if (strlen($nueva) > 200) responder(422, ['error' => 'La nueva contraseña es demasiado larga.']);
        $stmt = $pdo->prepare('SELECT PASSWORD_HASH FROM USUARIOS WHERE ID_USUARIO = ? LIMIT 1');
        $stmt->execute([(int)$user['ID_USUARIO']]);
        $hash = (string)$stmt->fetchColumn();
        if ($hash === '' || !password_verify($actual, $hash)) {
            responder(401, ['error' => 'La contraseña actual no es correcta.']);
        }
        $pdo->prepare('UPDATE USUARIOS SET PASSWORD_HASH = ?, VERSION_SESION = VERSION_SESION + 1 WHERE ID_USUARIO = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), (int)$user['ID_USUARIO']]);
        $version = $pdo->prepare('SELECT VERSION_SESION FROM USUARIOS WHERE ID_USUARIO = ? LIMIT 1');
        $version->execute([(int)$user['ID_USUARIO']]);
        $_SESSION['version_sesion'] = (int)$version->fetchColumn();
        session_regenerate_id(true);
        rotarCsrfToken();
        responder(200, ['ok' => true, 'csrfToken' => csrfToken()]);
    }

    if ($method === 'POST' && $route === 'password/recuperar') {
        $input = obtenerJson();
        $email = strtolower(trim((string)($input['correo'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            responder(422, ['error' => 'Escribe un correo electrónico válido.']);
        }
        urlBaseSitioRequerida($config, 'La recuperación no está disponible. Configura una URL canónica segura en mail.url_base o stripe.url_base.');
        $ip = ipCliente();
        try {
            $porIp = $pdo->prepare('SELECT COUNT(*) FROM RECUPERACION_PASSWORD WHERE IP_SOLICITUD = ? AND FECHA_CREACION >= (NOW() - INTERVAL 15 MINUTE)');
            $porIp->execute([$ip]);
            if ((int)$porIp->fetchColumn() >= 5) {
                header('Retry-After: 900');
                responder(429, ['error' => 'Se solicitaron demasiados enlaces de recuperación. Espera unos minutos antes de intentarlo de nuevo.']);
            }
            $stmt = $pdo->prepare("SELECT U.ID_USUARIO, COALESCE(NULLIF(C.NOMBRE_CLIENTE, ''), U.NOMBRE_USUARIO) AS NOMBRE, COALESCE(NULLIF(C.CORREO_CLIENTE, ''), U.NOMBRE_USUARIO) AS CORREO
                FROM USUARIOS U
                LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE
                WHERE U.ROL = 'CLIENTE' AND U.ESTADO = 1
                  AND (LOWER(COALESCE(C.CORREO_CLIENTE, '')) = ? OR LOWER(U.NOMBRE_USUARIO) = ?)
                LIMIT 1");
            $stmt->execute([$email, $email]);
            $cuenta = $stmt->fetch();
        } catch (PDOException $e) {
            error_log('[Capri API] Recuperación de contraseña no disponible: ' . $e->getMessage());
            responder(503, ['error' => 'El servicio de recuperación de contraseña no está disponible. Aplica la migración 010_recuperacion_password.sql.']);
        }
        if ($cuenta) {
            $userId = (int)$cuenta['ID_USUARIO'];
            $porUsuario = $pdo->prepare('SELECT COUNT(*) FROM RECUPERACION_PASSWORD WHERE ID_USUARIO = ? AND FECHA_CREACION >= (NOW() - INTERVAL 10 MINUTE)');
            $porUsuario->execute([$userId]);
            if ((int)$porUsuario->fetchColumn() < 3) {
                $token = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $token);
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('UPDATE RECUPERACION_PASSWORD SET FECHA_USO = NOW() WHERE ID_USUARIO = ? AND FECHA_USO IS NULL')->execute([$userId]);
                    $pdo->prepare('INSERT INTO RECUPERACION_PASSWORD (ID_USUARIO, TOKEN_HASH, IP_SOLICITUD, FECHA_EXPIRACION) VALUES (?, ?, ?, (NOW() + INTERVAL 30 MINUTE))')
                        ->execute([$userId, $tokenHash, $ip]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('[Capri API] No se pudo crear el token de recuperación: ' . $e->getMessage());
                    $token = '';
                }
                if ($token !== '') {
                    $enlace = urlBaseSitio($config) . '/index.html?recuperar=1&token=' . rawurlencode($token);
                    $nombre = trim((string)($cuenta['NOMBRE'] ?? '')) ?: 'cliente';
                    $cuerpo = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Hola ' . escaparCorreo($nombre) . ',</p>'
                        . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">Recibimos una solicitud para restablecer la contraseña de tu cuenta Capri.</p>'
                        . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#3f3f46;">El enlace es válido durante 30 minutos y solo puede usarse una vez. Si no solicitaste este cambio, ignora este correo.</p>';
                    $html = plantillaCorreo('Restablece tu contraseña', $cuerpo, 'Crear nueva contraseña', $enlace, 'Por seguridad, no compartas este enlace con nadie.');
                    $texto = "Hola {$nombre},\n\nRecibimos una solicitud para restablecer la contraseña de tu cuenta Capri.\n\nAbre este enlace para crear una nueva contraseña (válido 30 minutos y un solo uso):\n{$enlace}\n\nSi no solicitaste este cambio, ignora este correo.";
                    enviarCorreo($config, (string)$cuenta['CORREO'], 'Restablece tu contraseña · Capri', $html, $texto);
                }
            }
            if (random_int(1, 20) === 1) {
                try {
                    $pdo->exec('DELETE FROM RECUPERACION_PASSWORD WHERE FECHA_EXPIRACION < (NOW() - INTERVAL 1 DAY) OR FECHA_USO < (NOW() - INTERVAL 7 DAY)');
                } catch (PDOException $e) {
                    error_log('[Capri API] No se pudieron limpiar tokens de recuperación antiguos: ' . $e->getMessage());
                }
            }
        }
        responder(200, ['ok' => true, 'mensaje' => 'Si el correo está registrado, recibirás un enlace para restablecer tu contraseña.']);
    }

    if ($method === 'POST' && $route === 'password/restablecer') {
        $input = obtenerJson();
        $token = strtolower(trim((string)($input['token'] ?? '')));
        $password = (string)($input['password'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            responder(422, ['error' => 'El enlace de recuperación no es válido o ya expiró. Solicita uno nuevo.']);
        }
        if (strlen($password) < 8) responder(422, ['error' => 'La nueva contraseña debe tener al menos 8 caracteres.']);
        if (strlen($password) > 200) responder(422, ['error' => 'La nueva contraseña es demasiado larga.']);
        $tokenHash = hash('sha256', $token);
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT R.ID_RECUPERACION, R.ID_USUARIO FROM RECUPERACION_PASSWORD R INNER JOIN USUARIOS U ON U.ID_USUARIO = R.ID_USUARIO AND U.ESTADO = 1 WHERE R.TOKEN_HASH = ? AND R.FECHA_USO IS NULL AND R.FECHA_EXPIRACION >= NOW() LIMIT 1 FOR UPDATE');
            $stmt->execute([$tokenHash]);
            $registro = $stmt->fetch();
            if (!$registro) {
                $pdo->rollBack();
                responder(422, ['error' => 'El enlace de recuperación no es válido o ya expiró. Solicita uno nuevo.']);
            }
            $userId = (int)$registro['ID_USUARIO'];
            $actualizar = $pdo->prepare('UPDATE USUARIOS SET PASSWORD_HASH = ?, VERSION_SESION = VERSION_SESION + 1 WHERE ID_USUARIO = ? AND ESTADO = 1');
            $actualizar->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            if ($actualizar->rowCount() !== 1) {
                $pdo->rollBack();
                responder(422, ['error' => 'El enlace de recuperación no es válido o ya expiró. Solicita uno nuevo.']);
            }
            $pdo->prepare('UPDATE RECUPERACION_PASSWORD SET FECHA_USO = NOW() WHERE ID_USUARIO = ? AND FECHA_USO IS NULL')
                ->execute([$userId]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[Capri API] Restablecer contraseña no disponible: ' . $e->getMessage());
            responder(503, ['error' => 'El servicio de recuperación de contraseña no está disponible. Aplica la migración 010_recuperacion_password.sql.']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        try {
            $nombreUsuario = $pdo->prepare('SELECT NOMBRE_USUARIO FROM USUARIOS WHERE ID_USUARIO = ? LIMIT 1');
            $nombreUsuario->execute([$userId]);
            $usuarioNombre = strtolower((string)$nombreUsuario->fetchColumn());
            if ($usuarioNombre !== '') {
                $pdo->prepare('DELETE FROM INTENTOS_LOGIN WHERE USUARIO = ? AND EXITOSO = 0')->execute([$usuarioNombre]);
            }
        } catch (PDOException $e) {
            error_log('[Capri API] No se pudieron limpiar intentos fallidos tras recuperar contraseña: ' . $e->getMessage());
        }
        responder(200, ['ok' => true, 'mensaje' => 'Tu contraseña se actualizó correctamente. Ya puedes iniciar sesión.']);
    }

    // ---------- CATÁLOGOS ----------
    if ($method === 'GET' && $route === 'contenido-index') {
        $user = usuarioSesion($pdo);
        $esAdmin = $user !== null && ($user['ROL'] ?? '') === 'ADMIN';
        if ($esAdmin) {
            $stmt = $pdo->query('SELECT CLAVE, VALOR FROM CONTENIDO_INDEX');
        } else {
            $stmt = $pdo->prepare('SELECT CLAVE, VALOR FROM CONTENIDO_INDEX WHERE CLAVE IN (?, ?, ?)');
            $stmt->execute(['hero', 'mensajes', 'noticias']);
        }
        $contenido = [];
        foreach ($stmt->fetchAll() as $fila) {
            $decodificado = json_decode((string)$fila['VALOR'], true);
            $contenido[(string)$fila['CLAVE']] = $decodificado;
        }
        responder(200, ['contenido' => (object)$contenido]);
    }

    if (($method === 'PUT' || $method === 'PATCH') && $route === 'contenido-index') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $clavesPermitidas = ['hero', 'mensajes', 'noticias', 'mercadolibre', 'amazon', 'shopify', 'tiktok', 'facebook'];
        $contenido = [];
        foreach ($input as $clave => $valor) {
            if (!in_array($clave, $clavesPermitidas, true)) responder(422, ['error' => "Sección de contenido no válida: $clave"]);
            if (!is_array($valor) && !is_object($valor)) responder(422, ['error' => "El contenido de $clave no es válido."]);
            $json = json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) responder(422, ['error' => "No se pudo codificar el contenido de $clave."]);
            $contenido[$clave] = $json;
        }
        if (!$contenido) responder(422, ['error' => 'No se recibió contenido para guardar.']);
        $guardar = $pdo->prepare('INSERT INTO CONTENIDO_INDEX (CLAVE, VALOR) VALUES (?, ?) ON DUPLICATE KEY UPDATE VALOR = VALUES(VALOR)');
        $pdo->beginTransaction();
        try {
            foreach ($contenido as $clave => $json) $guardar->execute([$clave, $json]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(200, ['ok' => true]);
    }

    if ($method === 'GET' && $route === 'catalogos') {
        $categories = $pdo->query("SELECT NOMBRE_CATEGORIA FROM CATEGORIA ORDER BY NOMBRE_CATEGORIA")->fetchAll(PDO::FETCH_COLUMN);
        $paymentMethodsDb = $pdo->query("SELECT METODO FROM METODOS_PAGO WHERE ACTIVO = 1 ORDER BY ID_METODO_PAGO")->fetchAll(PDO::FETCH_COLUMN);
        $paymentMethods = array_values(array_intersect(metodosPagoEnLinea(), array_map('strval', $paymentMethodsDb)));
        $user = usuarioSesion($pdo);
        $esAdmin = $user !== null && ($user['ROL'] ?? '') === 'ADMIN';
        $payload = [
            'categorias' => array_values($categories),
            'metodosPago' => array_values($paymentMethods),
        ];
        $stripeEnLinea = stripeConfig($config);
        $metodosEnLinea = array_values(array_intersect($paymentMethods, metodosPagoEnLinea()));
        $payload['pagoEnLinea'] = [
            'proveedor' => 'STRIPE',
            'habilitado' => $stripeEnLinea !== null && count($metodosEnLinea) > 0,
            'metodos' => $metodosEnLinea,
        ];
        if ($esAdmin) {
            $suppliers = $pdo->query("SELECT ID_PROVEEDOR, NOMBRE_PROVEEDOR FROM PROVEEDOR WHERE ESTADO_PROVEEDOR = 1 ORDER BY NOMBRE_PROVEEDOR")->fetchAll();
            $payload['proveedores'] = array_map(static fn(array $p): array => ['id' => (string)$p['ID_PROVEEDOR'], 'nombre' => $p['NOMBRE_PROVEEDOR']], $suppliers);
        }
        responder(200, $payload);
    }
    // ---------- PRODUCTOS ----------
    if ($method === 'GET' && $route === 'productos') {
        $images = [];
        foreach ($pdo->query('SELECT ID_PRODUCTO, RUTA_IMAGEN FROM PRODUCTO_IMAGEN ORDER BY POSICION, ID_IMAGEN')->fetchAll() as $imageRow) {
            $images[(string)$imageRow['ID_PRODUCTO']][] = $imageRow['RUTA_IMAGEN'];
        }
        $user = usuarioSesion($pdo);
        $esAdmin = $user !== null && ($user['ROL'] ?? '') === 'ADMIN';
        $includeDisabled = ($_GET['todos'] ?? '') === '1' && $esAdmin;
        $sql = "SELECT p.ID_PRODUCTO, p.NOMBRE_PRODUCTO, COALESCE(c.NOMBRE_CATEGORIA, 'Sin categoría') AS CATEGORIA,
                    p.MARCA, p.MODELO, p.DESCRIPCION_PRODUCTO, p.COMPATIBILIDADES, p.CLAVE_PROD_SERV, p.CLAVE_UNIDAD,
                    p.COSTO, p.PRECIO_VENTA, p.STOCK, p.STOCK_MINIMO, p.DISPONIBLE,
                    (SELECT pp.ID_PROVEEDOR FROM PRODUCTO_PROVEEDOR pp WHERE pp.ID_PRODUCTO = p.ID_PRODUCTO LIMIT 1) AS ID_PROVEEDOR
             FROM PRODUCTO p LEFT JOIN CATEGORIA c ON c.ID_CATEGORIA = p.ID_CATEGORIA";
        if (!$includeDisabled) $sql .= " WHERE p.DISPONIBLE = 1";
        $sql .= " ORDER BY p.NOMBRE_PRODUCTO";
        $products = $pdo->query($sql)->fetchAll();
        $productos = array_map(static function (array $p) use ($images, $esAdmin): array {
            $item = [
                'id' => $p['ID_PRODUCTO'], 'nombre' => $p['NOMBRE_PRODUCTO'], 'categoria' => $p['CATEGORIA'],
                'marca' => $p['MARCA'] ?? '', 'modelo' => $p['MODELO'] ?? '', 'caracteristicas' => $p['DESCRIPCION_PRODUCTO'] ?? '',
                'compatibilidades' => $p['COMPATIBILIDADES'] ?? '',
                'claveProdServ' => trim((string)($p['CLAVE_PROD_SERV'] ?? '')) ?: '01010101',
                'claveUnidad' => strtoupper(trim((string)($p['CLAVE_UNIDAD'] ?? ''))) ?: 'H87',
                'precio' => (float)$p['PRECIO_VENTA'], 'stock' => (int)$p['STOCK'],
                'disponible' => (int)$p['DISPONIBLE'] === 1,
                'imagenes' => $images[(string)$p['ID_PRODUCTO']] ?? [],
            ];
            if ($esAdmin) {
                $item['costo'] = (float)$p['COSTO'];
                $item['stockMin'] = (int)$p['STOCK_MINIMO'];
                $item['proveedorId'] = $p['ID_PROVEEDOR'] === null ? '' : (string)$p['ID_PROVEEDOR'];
            }
            return $item;
        }, $products);
        $payload = ['productos' => $productos];
        if ($esAdmin) {
            $suppliers = $pdo->query("SELECT ID_PROVEEDOR, NOMBRE_PROVEEDOR FROM PROVEEDOR WHERE ESTADO_PROVEEDOR = 1 ORDER BY NOMBRE_PROVEEDOR")->fetchAll();
            $payload['proveedores'] = array_map(static fn(array $p): array => ['id' => (string)$p['ID_PROVEEDOR'], 'nombre' => $p['NOMBRE_PROVEEDOR']], $suppliers);
        }
        responder(200, $payload);
    }

    if ($method === 'POST' && $route === 'productos') {
        usuarioAdminRequerido($pdo);
        $id = trim((string)($_POST['id'] ?? ''));
        $name = trim((string)($_POST['nombre'] ?? ''));
        $category = trim((string)($_POST['categoria'] ?? ''));
        $brand = trim((string)($_POST['marca'] ?? ''));
        $model = trim((string)($_POST['modelo'] ?? ''));
        $features = trim((string)($_POST['caracteristicas'] ?? ''));
        $compatibilities = trim((string)($_POST['compatibilidades'] ?? ''));
        $claveProdServ = trim((string)($_POST['claveProdServ'] ?? ''));
        if ($claveProdServ === '') $claveProdServ = '01010101';
        $claveUnidad = strtoupper(trim((string)($_POST['claveUnidad'] ?? '')));
        if ($claveUnidad === '') $claveUnidad = 'H87';
        $images = $_FILES['imagenes'] ?? null;
        $fileCount = is_array($images['name'] ?? null) ? count($images['name']) : 0;
        if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $id) || $name === '' || longitudTexto($name) > 80 || $category === '' || longitudTexto($category) > 40 || $fileCount > 8) {
            responder(422, ['error' => 'Revisa el SKU, el nombre, la categoría y el máximo de 8 fotos.']);
        }
        if (longitudTexto($brand) > 30 || longitudTexto($model) > 30 || longitudTexto($features) > 2000 || longitudTexto($compatibilities) > 2000) {
            responder(422, ['error' => 'La marca y el modelo admiten máximo 30 caracteres; las características y compatibilidades, máximo 2000.']);
        }
        if (!preg_match('/^[0-9]{8}$/', $claveProdServ) || !preg_match('/^[A-Z0-9]{1,20}$/', $claveUnidad)) {
            responder(422, ['error' => 'Las claves SAT del producto deben tener 8 dígitos (producto/servicio) y hasta 20 caracteres alfanuméricos (unidad).']);
        }
        $cost = montoValido($_POST['costo'] ?? 0);
        $price = montoValido($_POST['precio'] ?? 0);
        $stock = enteroEnRango($_POST['stock'] ?? 0, 0, 1000000000);
        $stockMin = enteroEnRango($_POST['stockMin'] ?? 0, 0, 1000000000);
        if ($cost === null || $price === null || $stock === null || $stockMin === null) {
            responder(422, ['error' => 'Revisa el costo, el precio, el stock y el stock mínimo.']);
        }
        $providerId = resolverProveedorProducto($pdo, $_POST['proveedorId'] ?? '');
        if ($providerId === null) responder(422, ['error' => 'El proveedor seleccionado no existe.']);
        $categoryQuery = $pdo->prepare('SELECT ID_CATEGORIA FROM CATEGORIA WHERE NOMBRE_CATEGORIA = ? LIMIT 1');
        $categoryQuery->execute([$category]);
        $categoryId = $categoryQuery->fetchColumn();
        if (!$categoryId) responder(422, ['error' => 'La categoría seleccionada no existe en la base de datos.']);
        $uploaded = [];
        try {
            $pdo->beginTransaction();
            $create = $pdo->prepare('INSERT INTO PRODUCTO (ID_PRODUCTO, ID_CATEGORIA, ID_USUARIO_ALTA, NOMBRE_PRODUCTO, DESCRIPCION_PRODUCTO, COMPATIBILIDADES, MARCA, MODELO, CLAVE_PROD_SERV, CLAVE_UNIDAD, COSTO, PRECIO_VENTA, STOCK, STOCK_MINIMO) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $create->execute([$id, $categoryId, (int)($_SESSION['user_id'] ?? 0) ?: null, $name, $features, $compatibilities ?: null, $brand ?: null, $model ?: null, $claveProdServ, $claveUnidad, $cost, $price, $stock, $stockMin]);
            if ($providerId > 0) {
                $pdo->prepare('INSERT INTO PRODUCTO_PROVEEDOR (ID_PRODUCTO, ID_PROVEEDOR, COSTO_ACORDADO) VALUES (?, ?, ?)')->execute([$id, $providerId, $cost]);
            }
            if ($fileCount) {
                $uploadRoot = dirname(__DIR__) . '/uploads/productos/' . rawurlencode($id);
                if (!is_dir($uploadRoot) && !mkdir($uploadRoot, 0755, true) && !is_dir($uploadRoot)) throw new RuntimeException('No se pudo crear la carpeta para las fotos.');
                $mimeExtensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
                $insertImage = $pdo->prepare('INSERT INTO PRODUCTO_IMAGEN (ID_PRODUCTO, RUTA_IMAGEN, POSICION) VALUES (?, ?, ?)');
                for ($i = 0; $i < $fileCount; $i++) {
                    $tmpName = (string)($images['tmp_name'][$i] ?? '');
                    if (($images['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int)$images['size'][$i] > 5 * 1024 * 1024 || $tmpName === '' || !is_uploaded_file($tmpName)) throw new DomainException('Cada foto debe pesar máximo 5 MB.');
                    $info = @getimagesize($tmpName);
                    if (!is_array($info) || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000) throw new DomainException('Solo se aceptan fotos JPG, PNG o WebP válidas de hasta 8000 px por lado.');
                    $mime = detectarMimeImagen($tmpName);
                    if ($mime === null || !isset($mimeExtensions[$mime]) || ($info['mime'] ?? '') !== $mime) throw new DomainException('Solo se aceptan fotos JPG, PNG o WebP válidas.');
                    $filename = bin2hex(random_bytes(16)) . '.' . $mimeExtensions[$mime];
                    if (!move_uploaded_file($tmpName, $uploadRoot . '/' . $filename)) throw new RuntimeException('No se pudo guardar una de las fotos.');
                    @chmod($uploadRoot . '/' . $filename, 0644);
                    $relativePath = 'uploads/productos/' . rawurlencode($id) . '/' . $filename;
                    $uploaded[] = dirname(__DIR__) . '/' . $relativePath;
                    $insertImage->execute([$id, $relativePath, $i]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($uploaded as $filePath) if (is_file($filePath)) @unlink($filePath);
            if ($e instanceof DomainException) responder(422, ['error' => $e->getMessage()]);
            if ($e instanceof PDOException && str_contains($e->getMessage(), '1062')) responder(409, ['error' => 'Ese SKU ya está registrado.']);
            throw $e;
        }
        responder(201, ['producto' => ['id'=>$id, 'nombre'=>$name, 'categoria'=>$category, 'marca'=>$brand, 'modelo'=>$model, 'caracteristicas'=>$features, 'compatibilidades'=>$compatibilities, 'claveProdServ'=>$claveProdServ, 'claveUnidad'=>$claveUnidad, 'costo'=>$cost, 'precio'=>$price, 'stock'=>$stock, 'stockMin'=>$stockMin, 'proveedorId'=>$providerId > 0 ? (string)$providerId : '', 'disponible'=>true, 'imagenes'=>array_map(static fn($file) => 'uploads/productos/' . rawurlencode($id) . '/' . basename($file), $uploaded)]]);
    }

    if (($method === 'PUT' || $method === 'PATCH') && $route === 'productos') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $id = trim((string)($input['id'] ?? $_GET['id'] ?? ''));
        if ($id === '' || longitudTexto($id) > 20) responder(422, ['error' => 'Falta el SKU del producto.']);
        $stmt = $pdo->prepare('SELECT * FROM PRODUCTO WHERE ID_PRODUCTO = ? LIMIT 1');
        $stmt->execute([$id]);
        $current = $stmt->fetch();
        if (!$current) responder(404, ['error' => 'El producto no existe.']);
        $name = trim((string)($input['nombre'] ?? $current['NOMBRE_PRODUCTO']));
        if ($name === '' || longitudTexto($name) > 80) responder(422, ['error' => 'El nombre del producto es obligatorio y admite máximo 80 caracteres.']);
        $features = array_key_exists('caracteristicas', $input) ? trim((string)$input['caracteristicas']) : (string)($current['DESCRIPCION_PRODUCTO'] ?? '');
        if (longitudTexto($features) > 2000) responder(422, ['error' => 'Las características admiten máximo 2000 caracteres.']);
        $compatibilities = array_key_exists('compatibilidades', $input) ? trim((string)$input['compatibilidades']) : (string)($current['COMPATIBILIDADES'] ?? '');
        if (longitudTexto($compatibilities) > 2000) responder(422, ['error' => 'Las compatibilidades admiten máximo 2000 caracteres.']);
        $brand = array_key_exists('marca', $input) ? trim((string)$input['marca']) : (string)($current['MARCA'] ?? '');
        $model = array_key_exists('modelo', $input) ? trim((string)$input['modelo']) : (string)($current['MODELO'] ?? '');
        if (longitudTexto($brand) > 30 || longitudTexto($model) > 30) responder(422, ['error' => 'La marca y el modelo admiten máximo 30 caracteres.']);
        $claveProdServ = array_key_exists('claveProdServ', $input) ? trim((string)$input['claveProdServ']) : (string)($current['CLAVE_PROD_SERV'] ?? '01010101');
        if ($claveProdServ === '') $claveProdServ = '01010101';
        $claveUnidad = array_key_exists('claveUnidad', $input) ? strtoupper(trim((string)$input['claveUnidad'])) : strtoupper(trim((string)($current['CLAVE_UNIDAD'] ?? 'H87')));
        if ($claveUnidad === '') $claveUnidad = 'H87';
        if (!preg_match('/^[0-9]{8}$/', $claveProdServ) || !preg_match('/^[A-Z0-9]{1,20}$/', $claveUnidad)) {
            responder(422, ['error' => 'Las claves SAT del producto deben tener 8 dígitos (producto/servicio) y hasta 20 caracteres alfanuméricos (unidad).']);
        }
        $categoryId = $current['ID_CATEGORIA'];
        if (array_key_exists('categoria', $input)) {
            $category = trim((string)$input['categoria']);
            if (longitudTexto($category) > 40) responder(422, ['error' => 'La categoría seleccionada no es válida.']);
            if ($category !== '') {
                $categoryQuery = $pdo->prepare('SELECT ID_CATEGORIA FROM CATEGORIA WHERE NOMBRE_CATEGORIA = ? LIMIT 1');
                $categoryQuery->execute([$category]);
                $categoryId = $categoryQuery->fetchColumn() ?: null;
                if (!$categoryId) responder(422, ['error' => 'La categoría seleccionada no existe en la base de datos.']);
            }
        }
        $cost = array_key_exists('costo', $input) ? montoValido($input['costo']) : (float)$current['COSTO'];
        $price = array_key_exists('precio', $input) ? montoValido($input['precio']) : (float)$current['PRECIO_VENTA'];
        $stock = array_key_exists('stock', $input) ? enteroEnRango($input['stock'], 0, 1000000000) : (int)$current['STOCK'];
        $stockMin = array_key_exists('stockMin', $input) ? enteroEnRango($input['stockMin'], 0, 1000000000) : (int)$current['STOCK_MINIMO'];
        if ($cost === null || $price === null || $stock === null || $stockMin === null) {
            responder(422, ['error' => 'Revisa el costo, el precio, el stock y el stock mínimo.']);
        }
        $providerProvided = array_key_exists('proveedorId', $input);
        $providerId = 0;
        if ($providerProvided) {
            $providerId = resolverProveedorProducto($pdo, $input['proveedorId']);
            if ($providerId === null) responder(422, ['error' => 'El proveedor seleccionado no existe.']);
        }
        $disponible = array_key_exists('disponible', $input) ? ((int)!empty($input['disponible'])) : (int)$current['DISPONIBLE'];
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE PRODUCTO SET ID_CATEGORIA = ?, NOMBRE_PRODUCTO = ?, DESCRIPCION_PRODUCTO = ?, COMPATIBILIDADES = ?, MARCA = ?, MODELO = ?, CLAVE_PROD_SERV = ?, CLAVE_UNIDAD = ?, COSTO = ?, PRECIO_VENTA = ?, STOCK = ?, STOCK_MINIMO = ?, DISPONIBLE = ? WHERE ID_PRODUCTO = ?')->execute([
                $categoryId,
                $name,
                $features,
                $compatibilities ?: null,
                $brand ?: null,
                $model ?: null,
                $claveProdServ,
                $claveUnidad,
                $cost,
                $price,
                $stock,
                $stockMin,
                $disponible,
                $id,
            ]);
            if ($providerProvided) {
                $pdo->prepare('DELETE FROM PRODUCTO_PROVEEDOR WHERE ID_PRODUCTO = ?')->execute([$id]);
                if ($providerId > 0) $pdo->prepare('INSERT INTO PRODUCTO_PROVEEDOR (ID_PRODUCTO, ID_PROVEEDOR, COSTO_ACORDADO) VALUES (?, ?, ?)')->execute([$id, $providerId, $cost]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $stmt = $pdo->prepare("SELECT p.ID_PRODUCTO, p.NOMBRE_PRODUCTO, COALESCE(c.NOMBRE_CATEGORIA, 'Sin categoría') AS CATEGORIA, p.MARCA, p.MODELO, p.DESCRIPCION_PRODUCTO, p.COMPATIBILIDADES, p.CLAVE_PROD_SERV, p.CLAVE_UNIDAD, p.COSTO, p.PRECIO_VENTA, p.STOCK, p.STOCK_MINIMO, p.DISPONIBLE, (SELECT pp.ID_PROVEEDOR FROM PRODUCTO_PROVEEDOR pp WHERE pp.ID_PRODUCTO = p.ID_PRODUCTO LIMIT 1) AS ID_PROVEEDOR FROM PRODUCTO p LEFT JOIN CATEGORIA c ON c.ID_CATEGORIA = p.ID_CATEGORIA WHERE p.ID_PRODUCTO = ? LIMIT 1");
        $stmt->execute([$id]); $p = $stmt->fetch();
        $imgs = $pdo->prepare('SELECT RUTA_IMAGEN FROM PRODUCTO_IMAGEN WHERE ID_PRODUCTO = ? ORDER BY POSICION, ID_IMAGEN'); $imgs->execute([$id]);
        responder(200, ['producto' => ['id'=>$p['ID_PRODUCTO'],'nombre'=>$p['NOMBRE_PRODUCTO'],'categoria'=>$p['CATEGORIA'],'marca'=>$p['MARCA'] ?? '','modelo'=>$p['MODELO'] ?? '','caracteristicas'=>$p['DESCRIPCION_PRODUCTO'] ?? '','compatibilidades'=>$p['COMPATIBILIDADES'] ?? '','claveProdServ'=>trim((string)($p['CLAVE_PROD_SERV'] ?? '')) ?: '01010101','claveUnidad'=>strtoupper(trim((string)($p['CLAVE_UNIDAD'] ?? ''))) ?: 'H87','costo'=>(float)$p['COSTO'],'precio'=>(float)$p['PRECIO_VENTA'],'stock'=>(int)$p['STOCK'],'stockMin'=>(int)$p['STOCK_MINIMO'],'proveedorId'=>$p['ID_PROVEEDOR']===null?'':(string)$p['ID_PROVEEDOR'],'disponible'=>(int)$p['DISPONIBLE']===1,'imagenes'=>$imgs->fetchAll(PDO::FETCH_COLUMN)]]);
    }

    if ($method === 'DELETE' && $route === 'productos') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $id = trim((string)($input['id'] ?? $_GET['id'] ?? ''));
        if ($id === '') responder(422, ['error' => 'Falta el SKU del producto.']);
        $stmt = $pdo->prepare('UPDATE PRODUCTO SET DISPONIBLE = 0 WHERE ID_PRODUCTO = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() < 1) {
            $exists = $pdo->prepare('SELECT 1 FROM PRODUCTO WHERE ID_PRODUCTO = ? LIMIT 1'); $exists->execute([$id]);
            if (!$exists->fetch()) responder(404, ['error' => 'El producto no existe.']);
        }
        responder(200, ['ok' => true, 'id' => $id, 'disponible' => false]);
    }
    // ---------- PEDIDOS ----------
    if ($method === 'GET' && $route === 'pedidos') {
        usuarioAdminRequerido($pdo);
        $rows = $pdo->query(
            "SELECT p.ID_PEDIDO, p.FECHA_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_ENTREGA, p.DIRECCION_ENVIO,
                    p.OBSERVACIONES, c.NOMBRE_CLIENTE, c.RFC_CLIENTE, c.CORREO_CLIENTE, c.CONTACTO_CLIENTE,
                    mp.METODO, vt.SUBTOTAL, vt.IVA, vt.TOTAL,
                    EXISTS(SELECT 1 FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA') AS FACTURADO,
                    (SELECT f.FOLIO FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA' ORDER BY f.ID_FACTURA DESC LIMIT 1) AS FACTURA_ACTIVA
             FROM PEDIDOS p
             JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
             LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
             LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
             ORDER BY p.ID_PEDIDO DESC"
        )->fetchAll();
        $pedidos = agregarDetallePedidos($pdo, array_map('mapPedido', $rows));
        responder(200, ['pedidos' => agregarPagoPedidos($pdo, $pedidos)]);
    }

    if ($method === 'GET' && $route === 'mis-pedidos') {
        $user = usuarioAutenticadoRequerido($pdo);
        $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
        if ($clienteId <= 0) responder(200, ['pedidos' => []]);
        $stmt = $pdo->prepare(
            "SELECT p.ID_PEDIDO, p.FECHA_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_ENTREGA, p.DIRECCION_ENVIO,
                    p.OBSERVACIONES, c.NOMBRE_CLIENTE, c.RFC_CLIENTE, c.CORREO_CLIENTE, c.CONTACTO_CLIENTE,
                    mp.METODO, vt.SUBTOTAL, vt.IVA, vt.TOTAL,
                    EXISTS(SELECT 1 FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA') AS FACTURADO,
                    (SELECT f.FOLIO FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA' ORDER BY f.ID_FACTURA DESC LIMIT 1) AS FACTURA_ACTIVA
             FROM PEDIDOS p
             JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
             LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
             LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
             WHERE p.ID_CLIENTE = ?
             ORDER BY p.ID_PEDIDO DESC"
        );
        $stmt->execute([$clienteId]);
        $pedidos = agregarDetallePedidos($pdo, array_map('mapPedido', $stmt->fetchAll()));
        responder(200, ['pedidos' => agregarPagoPedidos($pdo, $pedidos)]);
    }

    if ($method === 'POST' && $route === 'pedidos') {
        $input = obtenerJson();
        $name = trim((string)($input['cliente'] ?? ''));
        $email = strtolower(trim((string)($input['correo'] ?? '')));
        $items = $input['items'] ?? [];
        $user = usuarioSesion($pdo);
        $clienteAutenticado = $user !== null && ($user['ROL'] ?? '') === 'CLIENTE' && (int)($user['ID_CLIENTE'] ?? 0) > 0;
        if ($clienteAutenticado) {
            if ($name === '') $name = trim((string)(($user['NOMBRE_CLIENTE'] ?? '') ?: ($user['NOMBRE_USUARIO'] ?? '')));
            $email = strtolower(trim((string)($user['CORREO_CLIENTE'] ?? '')));
            if ($email === '') $email = strtolower(trim((string)($user['NOMBRE_USUARIO'] ?? '')));
        }
        $rfc = strtoupper(trim((string)($input['rfc'] ?? '')));
        $phone = trim((string)($input['telefono'] ?? ''));
        $address = trim((string)($input['direccion'] ?? ''));
        $obs = trim((string)($input['observaciones'] ?? ''));
        if ($name === '' || strlen($name) > 80 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100 || !is_array($items) || count($items) === 0 || count($items) > 100) {
            responder(422, ['error' => 'Revisa los datos del cliente y agrega entre 1 y 100 productos al pedido.']);
        }
        if (strlen($phone) > 20 || strlen($address) > 500 || strlen($obs) > 1000) {
            responder(422, ['error' => 'Revisa la longitud del teléfono, la dirección o las observaciones.']);
        }
        if ($rfc !== '' && !preg_match('/^[A-ZÑ&0-9]{12,13}$/', $rfc)) {
            responder(422, ['error' => 'El RFC no es válido.']);
        }
        $fechaEntrega = trim((string)($input['fechaEntrega'] ?? ''));
        if ($fechaEntrega !== '' && !fechaISOValida($fechaEntrega)) {
            responder(422, ['error' => 'La fecha de entrega no es válida.']);
        }
        $methodName = trim((string)($input['metodoPago'] ?? ''));
        if ($methodName === '' || longitudTexto($methodName) > 40) {
            responder(422, ['error' => 'Selecciona un método de pago válido.']);
        }
        $metodosPermitidos = metodosPagoEnLinea();
        if (!in_array($methodName, $metodosPermitidos, true)) {
            responder(422, ['error' => 'Solo puedes pagar con tarjeta de crédito, tarjeta de débito o pago en establecimientos autorizados.']);
        }
        $findMethod = $pdo->prepare('SELECT ID_METODO_PAGO FROM METODOS_PAGO WHERE METODO = ? AND ACTIVO = 1 LIMIT 1');
        $findMethod->execute([$methodName]);
        $paymentMethodId = $findMethod->fetchColumn();
        if (!$paymentMethodId) {
            responder(422, ['error' => 'El método de pago seleccionado no está disponible.']);
        }

        if (array_key_exists('sesionPago', $input)) {
            responder(410, ['error' => 'El flujo de pago cambió. Registra el pedido pendiente y después inicia el pago.']);
        }

        $pdo->beginTransaction();
        try {
            if ($clienteAutenticado) {
                $clientId = (int)$user['ID_CLIENTE'];
                $updateClient = $pdo->prepare('UPDATE CLIENTES SET NOMBRE_CLIENTE = ?, RFC_CLIENTE = COALESCE(?, RFC_CLIENTE), CONTACTO_CLIENTE = COALESCE(?, CONTACTO_CLIENTE), DIRECCION_CLIENTE = COALESCE(?, DIRECCION_CLIENTE) WHERE ID_CLIENTE = ?');
                $updateClient->execute([$name, $rfc ?: null, $phone ?: null, $address ?: null, $clientId]);
            } else {
                $findClient = $pdo->prepare('SELECT ID_CLIENTE FROM CLIENTES WHERE CORREO_CLIENTE = ? LIMIT 1 FOR UPDATE');
                $findClient->execute([$email]);
                $client = $findClient->fetch();
                if ($client) {
                    $clientId = (int)$client['ID_CLIENTE'];
                    $checkUser = $pdo->prepare('SELECT ID_USUARIO FROM USUARIOS WHERE ID_CLIENTE = ? LIMIT 1');
                    $checkUser->execute([$clientId]);
                    if ($checkUser->fetch()) {
                        $pdo->rollBack();
                        responder(409, ['error' => 'Ese correo ya tiene una cuenta. Inicia sesión para realizar el pedido.']);
                    }
                    // Cliente invitado ya existente: no se actualizan sus datos sin sesión.
                } else {
                    $createClient = $pdo->prepare('INSERT INTO CLIENTES (NOMBRE_CLIENTE, CORREO_CLIENTE, RFC_CLIENTE, CONTACTO_CLIENTE, DIRECCION_CLIENTE) VALUES (?, ?, ?, ?, ?)');
                    $createClient->execute([$name, $email, $rfc ?: null, $phone ?: null, $address ?: null]);
                    $clientId = (int)$pdo->lastInsertId();
                }
            }

            $createOrder = $pdo->prepare("INSERT INTO PEDIDOS (ID_CLIENTE, ID_METODO_PAGO, ESTADO_PEDIDO, STOCK_DESCONTADO, DIRECCION_ENVIO, FECHA_ENTREGA, OBSERVACIONES) VALUES (?, ?, 'PENDIENTE', 0, ?, ?, ?)");
            $createOrder->execute([$clientId, (int)$paymentMethodId, $address ?: null, $fechaEntrega ?: null, $obs ?: null]);
            $orderId = (int)$pdo->lastInsertId();
            // El stock solo se valida aquí; se descuenta al confirmar el pedido o al acreditarse un pago en línea.
            $getProduct = $pdo->prepare('SELECT NOMBRE_PRODUCTO, PRECIO_VENTA, STOCK FROM PRODUCTO WHERE ID_PRODUCTO = ? AND DISPONIBLE = 1 FOR UPDATE');
            $createDetail = $pdo->prepare('INSERT INTO DETALLE_PEDIDO (ID_PEDIDO, ID_PRODUCTO, CANTIDAD, PRECIO_UNITARIO) VALUES (?, ?, ?, ?)');
            $subtotal = 0.0;
            $vistos = [];
            $pedidoItems = [];
            foreach ($items as $item) {
                if (!is_array($item)) throw new DomainException('Hay un producto no válido en el pedido.');
                $productId = trim((string)($item['id'] ?? ''));
                $quantity = filter_var($item['cant'] ?? null, FILTER_VALIDATE_INT);
                if ($productId === '' || !$quantity || $quantity < 1 || $quantity > 10000) {
                    throw new DomainException('Hay una cantidad de producto no válida.');
                }
                if (isset($vistos[$productId])) {
                    throw new DomainException('No se puede repetir el mismo producto en el pedido.');
                }
                $vistos[$productId] = true;
                $getProduct->execute([$productId]);
                $product = $getProduct->fetch();
                if (!$product || (int)$product['STOCK'] < $quantity) {
                    throw new DomainException('Stock insuficiente para el producto ' . $productId . '.');
                }
                $price = (float)$product['PRECIO_VENTA'];
                $createDetail->execute([$orderId, $productId, $quantity, $price]);
                $subtotal += $price * $quantity;
                $pedidoItems[] = [
                    'id' => $productId, 'nombre' => $product['NOMBRE_PRODUCTO'], 'cantidad' => $quantity,
                    'precioUnitario' => $price, 'descuento' => 0.0, 'importe' => $price * $quantity,
                ];
            }
            $totalPedido = round($subtotal * 1.16, 2);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof DomainException) {
                responder(409, ['error' => $e->getMessage()]);
            }
            throw $e;
        }

        $pedidoRespuesta = [
            'id' => folioPedido($orderId), 'idInterno' => $orderId, 'fecha' => date('Y-m-d'), 'cliente' => $name, 'rfc' => $rfc,
            'correo' => $email, 'telefono' => $phone, 'direccion' => $address,
            'metodoPago' => $methodName, 'fechaEntrega' => $fechaEntrega ?: date('Y-m-d'),
            'observaciones' => $obs, 'subtotal' => round($subtotal, 2),
            'iva' => round($subtotal * .16, 2), 'total' => round($subtotal * 1.16, 2), 'facturado' => false,
            'facturaId' => '', 'estado' => 'PENDIENTE', 'items' => $pedidoItems,
        ];
        try {
            enviarCorreoPedido($config, $pedidoRespuesta);
        } catch (Throwable $e) {
            error_log('[Capri API] No se pudo enviar el correo del pedido ' . $pedidoRespuesta['id'] . ': ' . $e->getMessage());
        }
        responder(201, ['pedido' => $pedidoRespuesta]);
    }

    if ($method === 'PATCH' && $route === 'pedidos') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $pedidoId = idDesdeFolio((string)($input['id'] ?? $_GET['id'] ?? ''), 'PED-');
        $estado = strtoupper(trim((string)($input['estado'] ?? '')));
        $permitidos = ['PENDIENTE', 'CONFIRMADO', 'FACTURADO', 'ENTREGADO', 'CANCELADO'];
        $transiciones = [
            'PENDIENTE' => ['CONFIRMADO', 'CANCELADO'],
            'CONFIRMADO' => ['ENTREGADO', 'CANCELADO'],
            'FACTURADO' => ['ENTREGADO', 'CANCELADO'],
            'ENTREGADO' => [],
            'CANCELADO' => [],
        ];
        if (!$pedidoId || !in_array($estado, $permitidos, true)) {
            responder(422, ['error' => 'Pedido o estado no válido.']);
        }
        $sesionesPagoACancelar = [];
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT ID_PEDIDO, ESTADO_PEDIDO, STOCK_DESCONTADO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$pedidoId]);
            $pedido = $stmt->fetch();
            if (!$pedido) { $pdo->rollBack(); responder(404, ['error' => 'El pedido no existe.']); }
            $estadoActual = strtoupper((string)$pedido['ESTADO_PEDIDO']);
            if ($estadoActual !== $estado) {
                if (!in_array($estado, $transiciones[$estadoActual] ?? [], true)) {
                    $mensaje = $estado === 'CANCELADO' && $estadoActual === 'FACTURADO'
                        ? 'Cancela primero la factura activa del pedido antes de cancelarlo.'
                        : "No se puede cambiar un pedido de $estadoActual a $estado.";
                    $pdo->rollBack();
                    responder(409, ['error' => $mensaje]);
                }
                if ($estado === 'CANCELADO') {
                    $facturaActiva = $pdo->prepare("SELECT FOLIO FROM FACTURA WHERE ID_PEDIDO = ? AND ESTADO_FACTURA <> 'CANCELADA' LIMIT 1 FOR UPDATE");
                    $facturaActiva->execute([$pedidoId]);
                    $folioActivo = $facturaActiva->fetchColumn();
                    if ($folioActivo) {
                        $pdo->rollBack();
                        responder(409, ['error' => 'Cancela primero la factura activa ' . $folioActivo . ' antes de cancelar el pedido.']);
                    }
                    $pagosPendientes = $pdo->prepare("SELECT ID_SESION FROM PAGOS WHERE ID_PEDIDO = ? AND ESTADO = 'PENDIENTE' FOR UPDATE");
                    $pagosPendientes->execute([$pedidoId]);
                    $sesionesPagoACancelar = array_values(array_filter($pagosPendientes->fetchAll(PDO::FETCH_COLUMN)));
                    $pdo->prepare("UPDATE PAGOS SET ESTADO = 'CANCELADO', DETALLE = 'Pedido cancelado por administrador.' WHERE ID_PEDIDO = ? AND ESTADO = 'PENDIENTE'")->execute([$pedidoId]);
                    reponerStockPedido($pdo, $pedidoId);
                } elseif ($estado === 'CONFIRMADO') {
                    descontarStockPedido($pdo, $pedidoId);
                }
                $pdo->prepare(
                    "UPDATE PEDIDOS
                     SET ESTADO_PEDIDO = ?,
                         FECHA_CONFIRMACION = CASE WHEN ? = 'CONFIRMADO' AND FECHA_CONFIRMACION IS NULL THEN NOW() ELSE FECHA_CONFIRMACION END
                     WHERE ID_PEDIDO = ?"
                )->execute([$estado, $estado, $pedidoId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof DomainException) responder(409, ['error' => $e->getMessage()]);
            throw $e;
        }
        if ($sesionesPagoACancelar) {
            $stripe = stripeConfig($config);
            if ($stripe) {
                foreach ($sesionesPagoACancelar as $sesionPago) {
                    try {
                        stripeSolicitud($stripe, 'POST', '/v1/checkout/sessions/' . rawurlencode((string)$sesionPago) . '/expire');
                    } catch (Throwable $e) {
                        error_log('[Capri API] No se pudo expirar la sesión Stripe ' . $sesionPago . ': ' . $e->getMessage());
                    }
                }
            }
        }
        $row = obtenerPedidoPorId($pdo, $pedidoId);
        if (!$row) responder(404, ['error' => 'El pedido no existe.']);
        $pedidoActualizado = agregarPagoPedidos($pdo, agregarDetallePedidos($pdo, [mapPedido($row)]))[0];
        if ($estado !== $estadoActual) {
            try {
                enviarCorreoPedido($config, $pedidoActualizado, true);
            } catch (Throwable $e) {
                error_log('[Capri API] No se pudo enviar el correo de cambio de estado del pedido ' . $pedidoActualizado['id'] . ': ' . $e->getMessage());
            }
        }
        responder(200, ['pedido' => $pedidoActualizado]);
    }

    // ---------- PAGOS EN LÍNEA (STRIPE CHECKOUT) ----------
    if ($method === 'GET' && $route === 'pagos/estado') {
        $sesionId = trim((string)($_GET['sesion'] ?? ''));
        $pedidoParam = trim((string)($_GET['pedido'] ?? ''));
        $verificar = ($_GET['verificar'] ?? '') === '1';
        $pagoId = null;
        $pedidoId = 0;
        if ($sesionId !== '') {
            if (!preg_match('/^cs_[A-Za-z0-9_]{5,240}$/', $sesionId)) responder(422, ['error' => 'Sesión de pago no válida.']);
            $stmt = $pdo->prepare('SELECT * FROM PAGOS WHERE ID_SESION = ? LIMIT 1');
            $stmt->execute([$sesionId]);
            $pagoRow = $stmt->fetch();
            if (!$pagoRow) responder(404, ['error' => 'No se encontró el pago solicitado.']);
            $pagoId = (int)$pagoRow['ID_PAGO'];
            $pedidoId = (int)$pagoRow['ID_PEDIDO'];
        } elseif ($pedidoParam !== '') {
            $user = usuarioAutenticadoRequerido($pdo);
            $pedidoId = idDesdeFolio($pedidoParam, 'PED-');
            if (!$pedidoId) responder(422, ['error' => 'Pedido no válido.']);
            $pedido = obtenerPedidoPorId($pdo, $pedidoId);
            if (!$pedido) responder(404, ['error' => 'El pedido no existe.']);
            if (($user['ROL'] ?? '') !== 'ADMIN' && (int)($user['ID_CLIENTE'] ?? 0) !== (int)$pedido['ID_CLIENTE']) {
                responder(403, ['error' => 'No puedes consultar el pago de este pedido.']);
            }
            $stmt = $pdo->prepare('SELECT * FROM PAGOS WHERE ID_PEDIDO = ? ORDER BY ID_PAGO DESC LIMIT 1');
            $stmt->execute([$pedidoId]);
            $pagoRow = $stmt->fetch();
            if ($pagoRow) {
                $pagoId = (int)$pagoRow['ID_PAGO'];
                $sesionId = (string)($pagoRow['ID_SESION'] ?? '');
            }
        } else {
            responder(422, ['error' => 'Indica la sesión o el pedido a consultar.']);
        }
        if ($verificar && $pagoId !== null && $sesionId !== ''
            && !in_array(strtoupper((string)($pagoRow['ESTADO'] ?? '')), ['PAGADO', 'REEMBOLSO_PENDIENTE'], true)) {
            $stripe = stripeConfig($config);
            if ($stripe) {
                try {
                    $sesionStripe = stripeSolicitud($stripe, 'GET', '/v1/checkout/sessions/' . rawurlencode($sesionId));
                    aplicarSesionStripe($pdo, $sesionStripe);
                } catch (Throwable $e) {
                    error_log('[Capri API] No se pudo verificar la sesión Stripe ' . $sesionId . ': ' . $e->getMessage());
                }
            }
        }
        $resumen = obtenerResumenPagoPedido($pdo, $pedidoId, $pagoId);
        if (!$resumen) responder(404, ['error' => 'No se encontró el pago solicitado.']);
        responder(200, $resumen);
    }

    if ($method === 'POST' && $route === 'pagos/stripe/precheckout') {
        responder(410, ['error' => 'El flujo de pago cambió. Registra el pedido antes de iniciar el pago y recarga la página.']);
    }

    if ($method === 'POST' && $route === 'pagos/stripe/checkout') {
        $input = obtenerJson();
        $pedidoId = idDesdeFolio((string)($input['pedidoId'] ?? ''), 'PED-');
        if (!$pedidoId) responder(422, ['error' => 'Pedido no válido para pago en línea.']);
        $stripe = stripeConfig($config);
        if (!$stripe) responder(503, ['error' => 'El pago en línea no está disponible por el momento.']);
        $pedido = obtenerPedidoPorId($pdo, $pedidoId);
        if (!$pedido) responder(404, ['error' => 'El pedido no existe.']);

        $user = usuarioSesion($pdo);
        $rol = (string)($user['ROL'] ?? '');
        if ($rol === 'CLIENTE') {
            if ((int)($user['ID_CLIENTE'] ?? 0) !== (int)$pedido['ID_CLIENTE']) {
                responder(403, ['error' => 'No puedes pagar un pedido de otra cuenta.']);
            }
        } elseif ($rol !== 'ADMIN') {
            // Los pedidos de una cuenta registrada solo los paga su dueño con sesión iniciada.
            $cuentaPedido = $pdo->prepare('SELECT ID_USUARIO FROM USUARIOS WHERE ID_CLIENTE = ? LIMIT 1');
            $cuentaPedido->execute([(int)$pedido['ID_CLIENTE']]);
            if ($cuentaPedido->fetchColumn()) {
                responder(401, ['error' => 'Este pedido pertenece a una cuenta registrada. Inicia sesión para pagarlo.']);
            }
            $correo = strtolower(trim((string)($input['correo'] ?? '')));
            $correoPedido = strtolower(trim((string)($pedido['CORREO_CLIENTE'] ?? '')));
            if ($correo === '' || $correoPedido === '' || !hash_equals($correoPedido, $correo)) {
                responder(403, ['error' => 'El correo no coincide con el registrado en el pedido.']);
            }
        }
        $metodoPedido = trim((string)($pedido['METODO'] ?? ''));
        $tipoPagoStripe = tipoPagoStripe($metodoPedido);
        if ($tipoPagoStripe === null) {
            responder(409, ['error' => 'Este pedido no usa un método de pago en línea.']);
        }
        if (strtoupper((string)($pedido['ESTADO_PEDIDO'] ?? '')) !== 'PENDIENTE') {
            responder(409, ['error' => 'El pedido ya no está pendiente de pago.']);
        }
        $total = round((float)($pedido['TOTAL'] ?? 0), 2);
        $montoCentavos = (int)round($total * 100);
        if ($montoCentavos <= 0) responder(422, ['error' => 'El total del pedido no es válido para pago en línea.']);
        $moneda = $stripe['moneda'];
        if ($tipoPagoStripe === 'oxxo' && $moneda !== 'mxn') {
            responder(409, ['error' => 'El pago en OXXO solo está disponible en pesos mexicanos (MXN).']);
        }
        $folio = folioPedido($pedidoId);
        $buscarPagado = $pdo->prepare("SELECT ID_PAGO FROM PAGOS WHERE ID_PEDIDO = ? AND ESTADO IN ('PAGADO','REEMBOLSO_PENDIENTE') LIMIT 1");
        $buscarPagado->execute([$pedidoId]);
        if ($buscarPagado->fetchColumn()) responder(409, ['error' => 'El pedido ya tiene un pago registrado.']);

        $buscarPendiente = $pdo->prepare("SELECT * FROM PAGOS WHERE ID_PEDIDO = ? AND ESTADO = 'PENDIENTE' ORDER BY ID_PAGO DESC LIMIT 1");
        $buscarPendiente->execute([$pedidoId]);
        $pagoPendiente = $buscarPendiente->fetch();
        if ($pagoPendiente && !empty($pagoPendiente['ID_SESION'])) {
            $sesionPreviaId = (string)$pagoPendiente['ID_SESION'];
            try {
                $sesionPrevia = stripeSolicitud($stripe, 'GET', '/v1/checkout/sessions/' . rawurlencode($sesionPreviaId));
            } catch (Throwable $e) {
                error_log('[Capri API] No se pudo consultar la sesión Stripe pendiente ' . $sesionPreviaId . ': ' . $e->getMessage());
                responder(502, ['error' => 'No se pudo consultar el pago en línea. Inténtalo de nuevo en unos momentos.']);
            }
            $estadoSesionPrevia = strtolower((string)($sesionPrevia['status'] ?? ''));
            $estadoPagoPrevio = strtolower((string)($sesionPrevia['payment_status'] ?? ''));
            if ($estadoSesionPrevia === 'open' && !empty($sesionPrevia['url'])
                && !in_array($estadoPagoPrevio, ['paid', 'no_payment_required'], true)
                && strtolower((string)($sesionPrevia['currency'] ?? '')) === $moneda
                && isset($sesionPrevia['amount_total']) && (int)$sesionPrevia['amount_total'] === $montoCentavos) {
                $urlPrevia = (string)$sesionPrevia['url'];
                if ($urlPrevia !== (string)($pagoPendiente['URL_PAGO'] ?? '')) {
                    $pdo->prepare('UPDATE PAGOS SET URL_PAGO = ? WHERE ID_PAGO = ?')->execute([$urlPrevia, (int)$pagoPendiente['ID_PAGO']]);
                    $pagoPendiente['URL_PAGO'] = $urlPrevia;
                }
                responder(200, ['pago' => mapPago($pagoPendiente), 'url' => $urlPrevia]);
            }
            if ($estadoSesionPrevia === 'open') {
                try {
                    stripeSolicitud($stripe, 'POST', '/v1/checkout/sessions/' . rawurlencode($sesionPreviaId) . '/expire');
                } catch (Throwable $e) {
                    error_log('[Capri API] No se pudo expirar la sesión Stripe ' . $sesionPreviaId . ': ' . $e->getMessage());
                }
            }
            aplicarSesionStripe($pdo, $sesionPrevia);
            $buscarPagado->execute([$pedidoId]);
            if ($buscarPagado->fetchColumn()) responder(409, ['error' => 'El pedido ya tiene un pago registrado.']);
            $pedido = obtenerPedidoPorId($pdo, $pedidoId);
            if (!$pedido || strtoupper((string)($pedido['ESTADO_PEDIDO'] ?? '')) !== 'PENDIENTE') {
                responder(409, ['error' => 'El pedido ya no está pendiente de pago.']);
            }
            if ($estadoSesionPrevia === 'complete' && $estadoPagoPrevio !== 'paid') {
                responder(409, ['error' => 'Ya existe un pago en proceso para este pedido.']);
            }
        }

        try {
            $urlBase = stripeUrlBase($stripe);
            $parametrosStripe = [
                'mode' => 'payment',
                'payment_method_types[0]' => $tipoPagoStripe,
                'locale' => 'es',
                'success_url' => $urlBase . '/pages/carrito.html?pago=exito&pedido=' . rawurlencode($folio) . '&sesion={CHECKOUT_SESSION_ID}',
                'cancel_url' => $urlBase . '/pages/carrito.html?pago=cancelado&pedido=' . rawurlencode($folio),
                'client_reference_id' => $folio,
                'expires_at' => time() + ((int)$stripe['expiracion_minutos']) * 60,
                'line_items[0][quantity]' => 1,
                'line_items[0][price_data][currency]' => $moneda,
                'line_items[0][price_data][unit_amount]' => $montoCentavos,
                'line_items[0][price_data][product_data][name]' => 'Pedido ' . $folio . ' · Capri',
                'line_items[0][price_data][product_data][description]' => 'Refacciones Capri. Precio con IVA incluido.',
                'metadata[pedido]' => $folio,
                'metadata[pedido_id]' => (string)$pedidoId,
                'payment_intent_data[metadata][pedido]' => $folio,
                'payment_intent_data[metadata][pedido_id]' => (string)$pedidoId,
            ];
            if ($tipoPagoStripe === 'oxxo') {
                $parametrosStripe['payment_method_options[oxxo][expires_after_days]'] = (string)$stripe['oxxo_expira_dias'];
            }
            $correoPedido = trim((string)($pedido['CORREO_CLIENTE'] ?? ''));
            if (filter_var($correoPedido, FILTER_VALIDATE_EMAIL)) $parametrosStripe['customer_email'] = $correoPedido;
            $sesionCreada = stripeSolicitud($stripe, 'POST', '/v1/checkout/sessions', $parametrosStripe, 'capri-' . $folio . '-' . bin2hex(random_bytes(8)));
        } catch (Throwable $e) {
            error_log('[Capri API] No se pudo crear la sesión Stripe para ' . $folio . ': ' . $e->getMessage());
            responder(502, ['error' => 'No se pudo iniciar el pago en línea. Inténtalo de nuevo en unos momentos.']);
        }
        $sesionId = trim((string)($sesionCreada['id'] ?? ''));
        $urlStripe = trim((string)($sesionCreada['url'] ?? ''));
        if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $sesionId) || !preg_match('#^https://#i', $urlStripe)) {
            error_log('[Capri API] Respuesta inesperada de Stripe al crear la sesión del pedido ' . $folio . '.');
            responder(502, ['error' => 'No se pudo iniciar el pago en línea. Inténtalo de nuevo en unos momentos.']);
        }

        $nuevoPagoId = 0;
        $pdo->beginTransaction();
        try {
            $lockPedido = $pdo->prepare('SELECT ID_PEDIDO, ESTADO_PEDIDO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
            $lockPedido->execute([$pedidoId]);
            $pedidoLock = $lockPedido->fetch();
            $puedeGuardar = $pedidoLock && strtoupper((string)$pedidoLock['ESTADO_PEDIDO']) === 'PENDIENTE';
            if ($puedeGuardar) {
                $pagosLock = $pdo->prepare("SELECT * FROM PAGOS WHERE ID_PEDIDO = ? AND ESTADO IN ('PENDIENTE','PAGADO','REEMBOLSO_PENDIENTE') ORDER BY ID_PAGO DESC FOR UPDATE");
                $pagosLock->execute([$pedidoId]);
                foreach ($pagosLock->fetchAll() as $abierto) {
                    if (in_array(strtoupper((string)$abierto['ESTADO']), ['PAGADO', 'REEMBOLSO_PENDIENTE'], true)) {
                        $puedeGuardar = false;
                        break;
                    }
                    if (!empty($abierto['ID_SESION']) && (string)$abierto['ID_SESION'] !== $sesionId) {
                        // Otro intento simultáneo ya generó una sesión pendiente: se reutiliza y se descarta la nueva.
                        $pdo->rollBack();
                        try {
                            stripeSolicitud($stripe, 'POST', '/v1/checkout/sessions/' . rawurlencode($sesionId) . '/expire');
                        } catch (Throwable $e) {
                            error_log('[Capri API] No se pudo expirar la sesión Stripe duplicada ' . $sesionId . ': ' . $e->getMessage());
                        }
                        if (!empty($abierto['URL_PAGO'])) {
                            responder(200, ['pago' => mapPago($abierto), 'url' => (string)$abierto['URL_PAGO']]);
                        }
                        responder(409, ['error' => 'Ya existe otro intento de pago en curso para este pedido.']);
                    }
                }
            }
            if (!$puedeGuardar) {
                $pdo->rollBack();
                try {
                    stripeSolicitud($stripe, 'POST', '/v1/checkout/sessions/' . rawurlencode($sesionId) . '/expire');
                } catch (Throwable $e) {
                    error_log('[Capri API] No se pudo expirar la sesión Stripe ' . $sesionId . ': ' . $e->getMessage());
                }
                responder(409, ['error' => 'El pedido ya no está pendiente de pago.']);
            }
            $pdo->prepare("UPDATE PAGOS SET ESTADO = 'CANCELADO', DETALLE = 'Reemplazado por un nuevo intento de pago.' WHERE ID_PEDIDO = ? AND ESTADO = 'PENDIENTE'")->execute([$pedidoId]);
            $pdo->prepare("INSERT INTO PAGOS (ID_PEDIDO, PROVEEDOR, ID_SESION, ESTADO, MONTO, MONEDA, URL_PAGO) VALUES (?, 'STRIPE', ?, 'PENDIENTE', ?, ?, ?)")
                ->execute([$pedidoId, $sesionId, $total, strtoupper($moneda), $urlStripe]);
            $nuevoPagoId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[Capri API] No se pudo guardar el pago Stripe del pedido ' . $folio . ': ' . $e->getMessage());
            try {
                stripeSolicitud($stripe, 'POST', '/v1/checkout/sessions/' . rawurlencode($sesionId) . '/expire');
            } catch (Throwable $e2) {
                error_log('[Capri API] No se pudo expirar la sesión Stripe ' . $sesionId . ': ' . $e2->getMessage());
            }
            throw $e;
        }
        $resumen = obtenerResumenPagoPedido($pdo, $pedidoId, $nuevoPagoId);
        responder(201, ['pago' => $resumen['pago'] ?? null, 'url' => $urlStripe]);
    }
    // ---------- FACTURAS ----------
    if ($method === 'GET' && $route === 'facturacion/estado') {
        usuarioAdminRequerido($pdo);
        responder(200, ['facturacion' => cfdiEstadoConfiguracion($config)]);
    }

    if ($method === 'GET' && $route === 'facturas/cfdi') {
        $user = usuarioAutenticadoRequerido($pdo);
        $facturaId = idDesdeFolio(trim((string)($_GET['id'] ?? '')), 'FAC-');
        if (!$facturaId) responder(422, ['error' => 'Folio de factura no válido.']);
        $factura = cfdiObtenerFactura($pdo, $facturaId);
        if (!$factura) responder(404, ['error' => 'La factura no existe.']);
        if (($user['ROL'] ?? '') !== 'ADMIN') {
            $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
            if ($clienteId <= 0 || (int)$factura['ID_CLIENTE'] !== $clienteId) {
                responder(403, ['error' => 'No puedes consultar el CFDI de esta factura.']);
            }
        }
        $xmlGuardado = trim((string)($factura['XML_CFDI'] ?? ''));
        $estadoCfdi = (string)($factura['ESTADO_CFDI'] ?? 'NO_TIMBRADO');
        if ($xmlGuardado !== '') {
            responder(200, [
                'facturaId' => folioFactura($facturaId),
                'estadoCfdi' => $estadoCfdi,
                'uuidFiscal' => (string)($factura['UUID_FISCAL'] ?? ''),
                'fechaTimbrado' => !empty($factura['FECHA_TIMBRADO']) ? date('Y-m-d H:i', strtotime((string)$factura['FECHA_TIMBRADO'])) : '',
                'pacProveedor' => (string)($factura['PAC_PROVEEDOR'] ?? ''),
                'xml' => $xmlGuardado,
                'avisos' => [],
                'timbrado' => $estadoCfdi === 'TIMBRADO',
            ]);
        }
        $preparado = cfdiPrepararFactura($pdo, $factura, $config);
        if (!$preparado['ok']) {
            responder((int)$preparado['status'], [
                'error' => $preparado['errores'][0] ?? 'No se pudo generar el CFDI.',
                'errores' => $preparado['errores'],
                'avisos' => $preparado['avisos'],
            ]);
        }
        responder(200, [
            'facturaId' => folioFactura($facturaId),
            'estadoCfdi' => $estadoCfdi,
            'uuidFiscal' => (string)($factura['UUID_FISCAL'] ?? ''),
            'fechaTimbrado' => '',
            'pacProveedor' => (string)($factura['PAC_PROVEEDOR'] ?? ''),
            'xml' => $preparado['xml'],
            'avisos' => $preparado['avisos'],
            'timbrado' => false,
        ]);
    }

    if ($method === 'GET' && $route === 'facturas/xml') {
        $user = usuarioAutenticadoRequerido($pdo);
        $facturaId = idDesdeFolio(trim((string)($_GET['id'] ?? '')), 'FAC-');
        if (!$facturaId) responder(422, ['error' => 'Folio de factura no válido.']);
        $factura = cfdiObtenerFactura($pdo, $facturaId);
        if (!$factura) responder(404, ['error' => 'La factura no existe.']);
        if (($user['ROL'] ?? '') !== 'ADMIN') {
            $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
            if ($clienteId <= 0 || (int)$factura['ID_CLIENTE'] !== $clienteId) {
                responder(403, ['error' => 'No puedes descargar el CFDI de esta factura.']);
            }
        }
        $xml = trim((string)($factura['XML_CFDI'] ?? ''));
        if ($xml === '') {
            $preparado = cfdiPrepararFactura($pdo, $factura, $config);
            if (!$preparado['ok']) {
                responder((int)$preparado['status'], [
                    'error' => $preparado['errores'][0] ?? 'No se pudo generar el CFDI.',
                    'errores' => $preparado['errores'],
                    'avisos' => $preparado['avisos'],
                ]);
            }
            $xml = (string)$preparado['xml'];
        }
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . folioFactura($facturaId) . '.xml"');
        echo $xml;
        exit;
    }

    if ($method === 'POST' && $route === 'facturas/timbrar') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $facturaId = idDesdeFolio(trim((string)($input['id'] ?? '')), 'FAC-');
        if (!$facturaId) responder(422, ['error' => 'Folio de factura no válido.']);
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT ID_FACTURA, ESTADO_FACTURA, ESTADO_CFDI FROM FACTURA WHERE ID_FACTURA = ? LIMIT 1 FOR UPDATE');
            $lock->execute([$facturaId]);
            $bloqueada = $lock->fetch();
            if (!$bloqueada) { $pdo->rollBack(); responder(404, ['error' => 'La factura no existe.']); }
            if (strtoupper((string)$bloqueada['ESTADO_FACTURA']) === 'CANCELADA') {
                $pdo->rollBack();
                responder(409, ['error' => 'No se puede timbrar una factura cancelada.']);
            }
            if (strtoupper((string)$bloqueada['ESTADO_CFDI']) === 'TIMBRADO') {
                $pdo->rollBack();
                responder(409, ['error' => 'La factura ya tiene un CFDI timbrado.']);
            }
            $pac = cfdiPacDesdeConfig($config);
            if (!$pac) {
                $pdo->rollBack();
                responder(503, ['error' => 'El timbrado no está habilitado. Configura facturacion.pac con el proveedor simulado en modo prueba para pruebas locales.']);
            }
            $factura = cfdiObtenerFactura($pdo, $facturaId);
            if (!$factura) { $pdo->rollBack(); responder(404, ['error' => 'La factura no existe.']); }
            $preparado = cfdiPrepararFactura($pdo, $factura, $config);
            if (!$preparado['ok']) {
                $pdo->rollBack();
                responder((int)$preparado['status'], [
                    'error' => $preparado['errores'][0] ?? 'No se pudo preparar el CFDI.',
                    'errores' => $preparado['errores'],
                    'avisos' => $preparado['avisos'],
                ]);
            }
            try {
                $resultado = $pac->timbrar((string)$preparado['xml'], ['facturaId' => $facturaId, 'folio' => folioFactura($facturaId)]);
            } catch (Throwable $e) {
                $mensajeError = function_exists('mb_substr') ? mb_substr($e->getMessage(), 0, 255, 'UTF-8') : substr($e->getMessage(), 0, 255);
                $pdo->prepare("UPDATE FACTURA SET ESTADO_CFDI = 'ERROR', MENSAJE_CFDI = ? WHERE ID_FACTURA = ?")
                    ->execute([$mensajeError, $facturaId]);
                $pdo->commit();
                responder(502, ['error' => 'El PAC rechazó el timbrado: ' . $e->getMessage()]);
            }
            $uuid = strtoupper(trim((string)($resultado['uuid'] ?? '')));
            $xmlTimbrado = (string)($resultado['xml'] ?? '');
            if (!preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $uuid) || trim($xmlTimbrado) === '') {
                $pdo->prepare("UPDATE FACTURA SET ESTADO_CFDI = 'ERROR', MENSAJE_CFDI = ? WHERE ID_FACTURA = ?")
                    ->execute(['Respuesta del PAC incompleta.', $facturaId]);
                $pdo->commit();
                responder(502, ['error' => 'El PAC devolvió una respuesta incompleta.']);
            }
            $mensaje = trim((string)($resultado['mensaje'] ?? ''));
            if ($mensaje !== '') {
                $mensaje = function_exists('mb_substr') ? mb_substr($mensaje, 0, 255, 'UTF-8') : substr($mensaje, 0, 255);
            }
            $pdo->prepare("UPDATE FACTURA SET ESTADO_CFDI = 'TIMBRADO', UUID_FISCAL = ?, FECHA_TIMBRADO = NOW(), XML_CFDI = ?, PAC_PROVEEDOR = ?, MENSAJE_CFDI = ? WHERE ID_FACTURA = ?")
                ->execute([$uuid, $xmlTimbrado, $pac->nombre(), $mensaje !== '' ? $mensaje : null, $facturaId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                responder(409, ['error' => 'Ya existe una factura con ese UUID fiscal.']);
            }
            throw $e;
        }
        responder(200, [
            'ok' => true,
            'facturaId' => folioFactura($facturaId),
            'estadoCfdi' => 'TIMBRADO',
            'uuidFiscal' => $uuid,
            'pacProveedor' => $pac->nombre(),
            'mensaje' => $mensaje,
        ]);
    }

    if ($method === 'GET' && $route === 'facturas') {
        $user = usuarioSesion($pdo);
        if (!$user) responder(401, ['error' => 'Se requiere iniciar sesión.']);
        $q = trim((string)($_GET['q'] ?? ''));
        $estado = trim((string)($_GET['estado'] ?? ''));
        $params = [];
        $where = [];
        if (($user['ROL'] ?? '') !== 'ADMIN') {
            $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
            if ($clienteId <= 0) responder(200, ['facturas' => []]);
            $where[] = 'p.ID_CLIENTE = ?';
            $params[] = $clienteId;
        }
        if ($estado !== '') { $where[] = 'f.ESTADO_FACTURA = ?'; $params[] = strtoupper($estado); }
        if ($q !== '') {
            $busqueda = [
                'df.RFC LIKE ?', 'df.RAZON_SOCIAL LIKE ?', 'f.FOLIO LIKE ?',
                'CAST(f.ID_PEDIDO AS CHAR) LIKE ?', 'CAST(f.ID_FACTURA AS CHAR) LIKE ?',
            ];
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $like);
            if (stripos($q, 'PED-') === 0) {
                $pedidoFolioId = idDesdeFolio($q, 'PED-');
                if ($pedidoFolioId !== null) { $busqueda[] = 'f.ID_PEDIDO = ?'; $params[] = $pedidoFolioId; }
            }
            if (stripos($q, 'FAC-') === 0) {
                $facturaFolioId = idDesdeFolio($q, 'FAC-');
                if ($facturaFolioId !== null) { $busqueda[] = 'f.ID_FACTURA = ?'; $params[] = $facturaFolioId; }
            }
            $where[] = '(' . implode(' OR ', $busqueda) . ')';
        }
        $sql = "SELECT f.ID_FACTURA, f.FOLIO, f.ID_PEDIDO, f.FECHA_HORA_FACTURA, f.USO_CFDI, f.FORMA_PAGO, f.METODO_PAGO, f.CORREO_ENVIO, f.ESTADO_FACTURA,
                f.ESTADO_CFDI, f.UUID_FISCAL, f.FECHA_TIMBRADO, f.PAC_PROVEEDOR, f.MENSAJE_CFDI, f.FECHA_CANCELACION,
                df.RFC, df.RAZON_SOCIAL, df.REGIMEN_FISCAL, df.CP,
                c.NOMBRE_CLIENTE, vt.SUBTOTAL, vt.IVA, vt.TOTAL
         FROM FACTURA f
         JOIN DATOS_FISCALES df ON df.ID_DATOS_FISCALES = f.ID_DATOS_FISCALES
         JOIN PEDIDOS p ON p.ID_PEDIDO = f.ID_PEDIDO
         JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
         LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = f.ID_PEDIDO";
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY f.ID_FACTURA DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $facturas = array_map('mapFactura', $stmt->fetchAll());
        responder(200, ['facturas' => agregarConceptosFacturas($pdo, $facturas)]);
    }

    if ($method === 'POST' && $route === 'facturas') {
        $user = usuarioAutenticadoRequerido($pdo);
        $input = obtenerJson();
        $pedidoFolio = textoEscalar($input['pedidoId'] ?? '');
        $pedidoId = idDesdeFolio($pedidoFolio, 'PED-');
        if (!$pedidoId) responder(422, ['error' => 'Pedido no válido para facturar.']);

        $rfc = strtoupper(textoEscalar($input['rfc'] ?? ''));
        $razon = textoEscalar($input['razon'] ?? $input['razonSocial'] ?? '');
        $regimen = normalizarCodigoSat($input['regimen'] ?? '', '/^(\d{3})(?:\s*-\s*.*)?$/u');
        $cp = textoEscalar($input['cp'] ?? '');
        $uso = normalizarCodigoSat($input['uso'] ?? $input['usoCfdi'] ?? '', '/^([A-Z0-9]{2,4})(?:\s*-\s*.*)?$/u');
        $formaPago = normalizarCodigoSat($input['formaPago'] ?? '', '/^(\d{2})(?:\s*-\s*.*)?$/u');
        $metodoPagoRaw = textoEscalar($input['metodoPago'] ?? '');
        $metodoPago = normalizarCodigoSat($metodoPagoRaw !== '' ? $metodoPagoRaw : 'PUE', '/^(PUE|PPD)(?:\s*-\s*.*)?$/i');
        $correo = strtolower(textoEscalar($input['correo'] ?? $input['correoEnvio'] ?? ''));

        if ($rfc === '' || $razon === '' || $regimen === '' || $cp === '' || $uso === '' || $formaPago === '') {
            responder(422, ['error' => 'Completa los datos fiscales requeridos.']);
        }
        if (!preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $rfc)) responder(422, ['error' => 'RFC no válido.']);
        if (longitudTexto($razon) > 150) responder(422, ['error' => 'La razón social no puede exceder 150 caracteres.']);
        if (!in_array($regimen, regimenesFiscalesValidos(), true)) responder(422, ['error' => 'El régimen fiscal no es válido.']);
        if (!preg_match('/^[0-9]{5}$/', $cp)) responder(422, ['error' => 'Código postal fiscal no válido.']);
        if (!in_array($uso, usosCfdiValidos(), true)) responder(422, ['error' => 'El uso de CFDI no es válido.']);
        if (!in_array($formaPago, formasPagoSatValidas(), true)) responder(422, ['error' => 'La forma de pago no es válida.']);
        if (!in_array($metodoPago, ['PUE', 'PPD'], true)) responder(422, ['error' => 'El método de pago debe ser PUE o PPD.']);
        if ($correo !== '' && (!filter_var($correo, FILTER_VALIDATE_EMAIL) || longitudTexto($correo) > 100)) {
            responder(422, ['error' => 'Escribe un correo de envío válido.']);
        }

        $pdo->beginTransaction();
        try {
            // Bloquea el pedido para serializar la emisión y cancelación de facturas del mismo pedido.
            $lockPedido = $pdo->prepare('SELECT ID_PEDIDO, ESTADO_PEDIDO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
            $lockPedido->execute([$pedidoId]);
            $pedidoBloqueado = $lockPedido->fetch();
            if (!$pedidoBloqueado) { $pdo->rollBack(); responder(404, ['error' => 'El pedido no existe.']); }
            $pedido = obtenerPedidoPorId($pdo, $pedidoId);
            if (!$pedido) { $pdo->rollBack(); responder(404, ['error' => 'El pedido no existe.']); }
            if (($user['ROL'] ?? '') !== 'ADMIN') {
                $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
                if ($clienteId <= 0 || (int)$pedido['ID_CLIENTE'] !== $clienteId) {
                    $pdo->rollBack(); responder(403, ['error' => 'No puedes facturar este pedido.']);
                }
            }
            $estadoPedido = strtoupper((string)($pedidoBloqueado['ESTADO_PEDIDO'] ?? ''));
            if ($estadoPedido === 'CANCELADO') {
                $pdo->rollBack(); responder(409, ['error' => 'No se puede facturar un pedido cancelado.']);
            }
            $exists = $pdo->prepare("SELECT ID_FACTURA FROM FACTURA WHERE ID_PEDIDO = ? AND ESTADO_FACTURA <> 'CANCELADA' LIMIT 1 FOR UPDATE");
            $exists->execute([$pedidoId]);
            if ($exists->fetch()) { $pdo->rollBack(); responder(409, ['error' => 'Ese pedido ya fue facturado.']); }
            if (!in_array($estadoPedido, ['CONFIRMADO', 'ENTREGADO'], true)) {
                $pdo->rollBack();
                responder(409, ['error' => 'Solo se pueden facturar pedidos confirmados o entregados. Confirma el pedido antes de facturar.']);
            }
            if ($correo === '') {
                $correo = strtolower(trim((string)($pedido['CORREO_CLIENTE'] ?? '')));
            }
            if ($correo === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL) || longitudTexto($correo) > 100) {
                $pdo->rollBack();
                responder(422, ['error' => 'Escribe un correo de envío válido.']);
            }
            if (($user['ROL'] ?? '') !== 'ADMIN') {
                $formaPagoEsperada = formaPagoDesdeMetodoPago($pedido['METODO'] ?? null);
                if ($formaPagoEsperada !== null && $formaPago !== $formaPagoEsperada) {
                    $pdo->rollBack();
                    responder(422, ['error' => 'La forma de pago debe ser ' . $formaPagoEsperada . ' según el método de pago del pedido.']);
                }
            }

            // La factura no altera inventario: el stock solo se descuenta al confirmar el pedido.
            $dfStmt = $pdo->prepare('SELECT ID_DATOS_FISCALES FROM DATOS_FISCALES WHERE RFC = ? AND RAZON_SOCIAL = ? AND REGIMEN_FISCAL = ? AND CP = ? ORDER BY ID_DATOS_FISCALES LIMIT 1');
            $dfStmt->execute([$rfc, $razon, $regimen, $cp]);
            $dfId = $dfStmt->fetchColumn();
            if (!$dfId) {
                $insDf = $pdo->prepare('INSERT INTO DATOS_FISCALES (RFC, RAZON_SOCIAL, REGIMEN_FISCAL, CP, CORREO_FISCAL) VALUES (?, ?, ?, ?, ?)');
                $insDf->execute([$rfc, $razon, $regimen, $cp, $correo]);
                $dfId = (int)$pdo->lastInsertId();
            }

            $ins = $pdo->prepare('INSERT INTO FACTURA (FOLIO, ID_PEDIDO, ID_DATOS_FISCALES, ID_USUARIO_REGISTRO, USO_CFDI, FORMA_PAGO, METODO_PAGO, CORREO_ENVIO, ESTADO_FACTURA) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            // folio provisional único basado en pedido; se actualiza tras obtener ID
            $tmpFolio = 'TMP-' . $pedidoId . '-' . bin2hex(random_bytes(3));
            $ins->execute([$tmpFolio, $pedidoId, (int)$dfId, (int)$user['ID_USUARIO'], $uso, $formaPago, $metodoPago, $correo, 'TIMBRADA']);
            $facturaId = (int)$pdo->lastInsertId();
            $finalFolio = folioFactura($facturaId);
            $pdo->prepare('UPDATE FACTURA SET FOLIO = ? WHERE ID_FACTURA = ?')->execute([$finalFolio, $facturaId]);
            $pdo->prepare("UPDATE PEDIDOS SET ESTADO_PEDIDO = CASE WHEN ESTADO_PEDIDO = 'ENTREGADO' THEN 'ENTREGADO' ELSE 'FACTURADO' END WHERE ID_PEDIDO = ?")->execute([$pedidoId]);

            $stmt = $pdo->prepare(
                "SELECT f.ID_FACTURA, f.FOLIO, f.ID_PEDIDO, f.FECHA_HORA_FACTURA, f.USO_CFDI, f.FORMA_PAGO, f.METODO_PAGO, f.CORREO_ENVIO, f.ESTADO_FACTURA,
                        f.ESTADO_CFDI, f.UUID_FISCAL, f.FECHA_TIMBRADO, f.PAC_PROVEEDOR, f.MENSAJE_CFDI, f.FECHA_CANCELACION,
                        df.RFC, df.RAZON_SOCIAL, df.REGIMEN_FISCAL, df.CP,
                        c.NOMBRE_CLIENTE, vt.SUBTOTAL, vt.IVA, vt.TOTAL
                 FROM FACTURA f
                 JOIN DATOS_FISCALES df ON df.ID_DATOS_FISCALES = f.ID_DATOS_FISCALES
                 JOIN PEDIDOS p ON p.ID_PEDIDO = f.ID_PEDIDO
                 JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
                 LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = f.ID_PEDIDO
                 WHERE f.ID_FACTURA = ? LIMIT 1"
            );
            $stmt->execute([$facturaId]);
            $factura = mapFactura($stmt->fetch());
            $factura = agregarConceptosFacturas($pdo, [$factura])[0];
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062
                && str_contains(strtolower($e->getMessage()), 'uk_factura_pedido_activa')) {
                responder(409, ['error' => 'Ese pedido ya fue facturado.']);
            }
            throw $e;
        }
        responder(201, ['factura' => $factura]);
    }

    if ($method === 'PATCH' && $route === 'facturas') {
        $admin = usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $folio = trim((string)($input['id'] ?? $_GET['id'] ?? ''));
        $facturaId = idDesdeFolio($folio, 'FAC-');
        if (!$facturaId) responder(422, ['error' => 'Folio de factura no válido.']);

        $pdo->beginTransaction();
        try {
            $buscarPedido = $pdo->prepare('SELECT ID_PEDIDO FROM FACTURA WHERE ID_FACTURA = ? LIMIT 1');
            $buscarPedido->execute([$facturaId]);
            $pedidoId = (int)$buscarPedido->fetchColumn();
            if ($pedidoId <= 0) { $pdo->rollBack(); responder(404, ['error' => 'La factura no existe.']); }
            $bloquearPedido = $pdo->prepare('SELECT ID_PEDIDO FROM PEDIDOS WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
            $bloquearPedido->execute([$pedidoId]);
            if (!$bloquearPedido->fetch()) { $pdo->rollBack(); responder(404, ['error' => 'El pedido de la factura no existe.']); }
            $stmt = $pdo->prepare('SELECT ID_FACTURA, ID_PEDIDO, ESTADO_FACTURA, ESTADO_CFDI, UUID_FISCAL FROM FACTURA WHERE ID_FACTURA = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$facturaId]);
            $factura = $stmt->fetch();
            if (!$factura) { $pdo->rollBack(); responder(404, ['error' => 'La factura no existe.']); }
            if (strtoupper((string)$factura['ESTADO_FACTURA']) !== 'CANCELADA') {
                if (strtoupper((string)($factura['ESTADO_CFDI'] ?? 'NO_TIMBRADO')) === 'TIMBRADO') {
                    $pac = cfdiPacDesdeConfig($config);
                    if (!$pac) {
                        $pdo->rollBack();
                        responder(409, ['error' => 'La factura tiene un CFDI timbrado; configura un PAC para cancelarlo.']);
                    }
                    try {
                        $resultadoCancelacion = $pac->cancelar([
                            'facturaId' => $facturaId,
                            'folio' => folioFactura($facturaId),
                            'uuid' => (string)($factura['UUID_FISCAL'] ?? ''),
                        ]);
                        if (empty($resultadoCancelacion['ok'])) {
                            throw new RuntimeException((string)($resultadoCancelacion['mensaje'] ?? 'El PAC rechazó la cancelación.'));
                        }
                    } catch (Throwable $e) {
                        $pdo->rollBack();
                        responder(502, ['error' => 'No se pudo cancelar el CFDI: ' . $e->getMessage()]);
                    }
                    $mensajeCancelacion = trim((string)($resultadoCancelacion['mensaje'] ?? ''));
                    if ($mensajeCancelacion !== '') {
                        $mensajeCancelacion = function_exists('mb_substr') ? mb_substr($mensajeCancelacion, 0, 255, 'UTF-8') : substr($mensajeCancelacion, 0, 255);
                    }
                    $pdo->prepare("UPDATE FACTURA SET ESTADO_CFDI = 'CANCELADO', MENSAJE_CFDI = ? WHERE ID_FACTURA = ?")
                        ->execute([$mensajeCancelacion !== '' ? $mensajeCancelacion : null, $facturaId]);
                }
                $pdo->prepare("UPDATE FACTURA SET ESTADO_FACTURA = 'CANCELADA', FECHA_CANCELACION = NOW(), ID_USUARIO_CANCELACION = ? WHERE ID_FACTURA = ? AND ESTADO_FACTURA <> 'CANCELADA'")
                    ->execute([(int)$admin['ID_USUARIO'], $facturaId]);
            }
            // Si ya no existe una factura activa, el pedido vuelve a quedar disponible para facturar.
            $pdo->prepare(
                "UPDATE PEDIDOS p
                 SET p.ESTADO_PEDIDO = 'CONFIRMADO'
                 WHERE p.ID_PEDIDO = ? AND p.ESTADO_PEDIDO = 'FACTURADO'
                   AND NOT EXISTS (
                       SELECT 1 FROM FACTURA f
                       WHERE f.ID_PEDIDO = p.ID_PEDIDO AND f.ESTADO_FACTURA <> 'CANCELADA'
                   )"
            )->execute([(int)$factura['ID_PEDIDO']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(200, ['ok' => true, 'id' => folioFactura($facturaId), 'estado' => 'CANCELADA']);
    }

    // ---------- ORDENES DE COMPRA ----------
    if ($method === 'GET' && $route === 'ordenes-compra') {
        usuarioAdminRequerido($pdo);
        $rows = $pdo->query(
            "SELECT oc.ID_ORDEN_COMPRA, oc.ID_PROVEEDOR, oc.FECHA_ORDEN, oc.FECHA_ENTREGA, oc.CONDICIONES_PAGO, oc.MONEDA, oc.ESTADO_ORDEN, oc.OBSERVACIONES,
                    pr.NOMBRE_PROVEEDOR, d.ID_PRODUCTO, d.CANTIDAD, d.COSTO_UNITARIO, p.NOMBRE_PRODUCTO, vt.SUBTOTAL, vt.IVA, vt.TOTAL
             FROM ORDENES_COMPRA oc
             JOIN PROVEEDOR pr ON pr.ID_PROVEEDOR = oc.ID_PROVEEDOR
             LEFT JOIN DETALLE_ORDEN_COMPRA d ON d.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
             LEFT JOIN PRODUCTO p ON p.ID_PRODUCTO = d.ID_PRODUCTO
             LEFT JOIN V_ORDENES_TOTALES vt ON vt.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
             ORDER BY oc.ID_ORDEN_COMPRA DESC, d.ID_DETALLE_ORDEN"
        )->fetchAll();
        responder(200, ['ordenes' => mapOCs($rows)]);
    }

    if ($method === 'POST' && $route === 'ordenes-compra') {
        $admin = usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $proveedorId = (int)($input['proveedorId'] ?? 0);
        $rawItems = $input['items'] ?? [[
            'productoId' => $input['productoId'] ?? '',
            'cantidad' => $input['cantidad'] ?? null,
            'costoUnitario' => $input['costoUnitario'] ?? null,
        ]];
        $fechaEntregaOC = trim((string)($input['fechaEntrega'] ?? ''));
        if ($proveedorId <= 0 || !is_array($rawItems) || count($rawItems) < 1 || count($rawItems) > 100) {
            responder(422, ['error' => 'Completa el proveedor y agrega entre 1 y 100 partidas.']);
        }
        if ($fechaEntregaOC !== '' && !fechaISOValida($fechaEntregaOC)) {
            responder(422, ['error' => 'La fecha de entrega de la orden no es válida.']);
        }
        $items = [];
        $productosIncluidos = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) responder(422, ['error' => 'Una partida de la orden no tiene un formato válido.']);
            $productoId = trim((string)($item['productoId'] ?? ''));
            $cantidad = filter_var($item['cantidad'] ?? null, FILTER_VALIDATE_INT);
            $costo = filter_var($item['costoUnitario'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($productoId === '' || strlen($productoId) > 20 || $cantidad === false || $cantidad < 1 || $cantidad > 2147483647) {
                responder(422, ['error' => 'Cada partida requiere un producto válido y una cantidad entera mayor a cero.']);
            }
            if ($costo === false || !is_finite((float)$costo) || $costo < 0 || $costo > 9999999999.99) {
                responder(422, ['error' => 'El costo unitario debe ser un importe válido no negativo.']);
            }
            if (isset($productosIncluidos[$productoId])) {
                responder(422, ['error' => 'No repitas un producto; agrupa sus cantidades en una sola partida.']);
            }
            $productosIncluidos[$productoId] = true;
            $items[] = ['productoId' => $productoId, 'cantidad' => $cantidad, 'costoUnitario' => $costo];
        }
        $pdo->beginTransaction();
        try {
            $prov = $pdo->prepare('SELECT ID_PROVEEDOR FROM PROVEEDOR WHERE ID_PROVEEDOR = ? AND ESTADO_PROVEEDOR = 1 LIMIT 1');
            $prov->execute([$proveedorId]);
            if (!$prov->fetch()) { $pdo->rollBack(); responder(422, ['error' => 'Proveedor no válido.']); }
            $marcadoresProducto = implode(',', array_fill(0, count($items), '?'));
            $prod = $pdo->prepare("SELECT ID_PRODUCTO FROM PRODUCTO WHERE ID_PRODUCTO IN ($marcadoresProducto)");
            $prod->execute(array_column($items, 'productoId'));
            if (count($prod->fetchAll(PDO::FETCH_COLUMN)) !== count($items)) {
                $pdo->rollBack();
                responder(422, ['error' => 'Uno o más productos de la orden no son válidos.']);
            }

            $ins = $pdo->prepare("INSERT INTO ORDENES_COMPRA (ID_PROVEEDOR, ID_USUARIO, FECHA_CONFIRMACION, FECHA_ENTREGA, CONDICIONES_PAGO, MONEDA, ESTADO_ORDEN, OBSERVACIONES) VALUES (?, ?, NOW(), ?, ?, ?, 'CONFIRMADA', ?)");
            $ins->execute([
                $proveedorId,
                (int)$admin['ID_USUARIO'],
                $fechaEntregaOC ?: null,
                trim((string)($input['condiciones'] ?? 'CONTADO')) ?: 'CONTADO',
                trim((string)($input['moneda'] ?? 'MXN')) ?: 'MXN',
                trim((string)($input['observaciones'] ?? '')) ?: null,
            ]);
            $ocId = (int)$pdo->lastInsertId();
            $insertarDetalle = $pdo->prepare('INSERT INTO DETALLE_ORDEN_COMPRA (ID_ORDEN_COMPRA, ID_PRODUCTO, CANTIDAD, COSTO_UNITARIO) VALUES (?, ?, ?, ?)');
            foreach ($items as $item) {
                $insertarDetalle->execute([$ocId, $item['productoId'], $item['cantidad'], $item['costoUnitario']]);
            }
            $stmt = $pdo->prepare(
                "SELECT oc.ID_ORDEN_COMPRA, oc.ID_PROVEEDOR, oc.FECHA_ORDEN, oc.FECHA_ENTREGA, oc.CONDICIONES_PAGO, oc.MONEDA, oc.ESTADO_ORDEN, oc.OBSERVACIONES,
                        pr.NOMBRE_PROVEEDOR, d.ID_PRODUCTO, d.CANTIDAD, d.COSTO_UNITARIO, p.NOMBRE_PRODUCTO, vt.SUBTOTAL, vt.IVA, vt.TOTAL
                 FROM ORDENES_COMPRA oc
                 JOIN PROVEEDOR pr ON pr.ID_PROVEEDOR = oc.ID_PROVEEDOR
                 LEFT JOIN DETALLE_ORDEN_COMPRA d ON d.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
                 LEFT JOIN PRODUCTO p ON p.ID_PRODUCTO = d.ID_PRODUCTO
                 LEFT JOIN V_ORDENES_TOTALES vt ON vt.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
                 WHERE oc.ID_ORDEN_COMPRA = ? ORDER BY d.ID_DETALLE_ORDEN"
            );
            $stmt->execute([$ocId]);
            $ordenesMapeadas = mapOCs($stmt->fetchAll());
            $orden = $ordenesMapeadas[0] ?? null;
            if (!$orden) throw new RuntimeException('No se pudo recuperar la orden de compra guardada.');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(201, ['orden' => $orden]);
    }

    if (($method === 'PUT' || $method === 'PATCH') && $route === 'ordenes-compra') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $ocId = idDesdeFolio((string)($input['id'] ?? $_GET['id'] ?? ''), 'OC-');
        $estado = strtoupper(trim((string)($input['estado'] ?? '')));
        $permitidos = ['BORRADOR','CONFIRMADA','RECIBIDA','CANCELADA'];
        $transiciones = [
            'BORRADOR' => ['CONFIRMADA','CANCELADA'],
            'CONFIRMADA' => ['RECIBIDA','CANCELADA'],
            'RECIBIDA' => [],
            'CANCELADA' => [],
        ];
        if (!$ocId || !in_array($estado, $permitidos, true)) responder(422, ['error' => 'Orden o estado no válido.']);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT oc.ID_ORDEN_COMPRA, oc.ESTADO_ORDEN, d.ID_PRODUCTO, d.CANTIDAD FROM ORDENES_COMPRA oc LEFT JOIN DETALLE_ORDEN_COMPRA d ON d.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA WHERE oc.ID_ORDEN_COMPRA = ? ORDER BY d.ID_DETALLE_ORDEN FOR UPDATE");
            $stmt->execute([$ocId]);
            $filasOC = $stmt->fetchAll();
            $oc = $filasOC[0] ?? false;
            if (!$oc) { $pdo->rollBack(); responder(404, ['error' => 'La orden no existe.']); }
            $estadoActual = strtoupper((string)$oc['ESTADO_ORDEN']);
            if ($estadoActual !== $estado) {
                if (!in_array($estado, $transiciones[$estadoActual] ?? [], true)) {
                    $pdo->rollBack();
                    responder(409, ['error' => "No se puede cambiar una orden de $estadoActual a $estado."]);
                }
                $pdo->prepare("UPDATE ORDENES_COMPRA SET ESTADO_ORDEN = ?, FECHA_CONFIRMACION = CASE WHEN ? = 'CONFIRMADA' AND FECHA_CONFIRMACION IS NULL THEN NOW() ELSE FECHA_CONFIRMACION END WHERE ID_ORDEN_COMPRA = ?")->execute([$estado, $estado, $ocId]);
                // RECIBIDA es terminal: el stock se suma una sola vez al confirmar la recepción.
                if ($estadoActual === 'CONFIRMADA' && $estado === 'RECIBIDA') {
                    $actualizarStock = $pdo->prepare('UPDATE PRODUCTO SET STOCK = STOCK + ? WHERE ID_PRODUCTO = ?');
                    foreach ($filasOC as $filaOC) {
                        if (!empty($filaOC['ID_PRODUCTO'])) {
                            $actualizarStock->execute([(int)$filaOC['CANTIDAD'], $filaOC['ID_PRODUCTO']]);
                        }
                    }
                }
            }
            $stmt2 = $pdo->prepare(
                "SELECT oc.ID_ORDEN_COMPRA, oc.ID_PROVEEDOR, oc.FECHA_ORDEN, oc.FECHA_ENTREGA, oc.CONDICIONES_PAGO, oc.MONEDA, oc.ESTADO_ORDEN, oc.OBSERVACIONES,
                        pr.NOMBRE_PROVEEDOR, d.ID_PRODUCTO, d.CANTIDAD, d.COSTO_UNITARIO, p.NOMBRE_PRODUCTO, vt.SUBTOTAL, vt.IVA, vt.TOTAL
                 FROM ORDENES_COMPRA oc
                 JOIN PROVEEDOR pr ON pr.ID_PROVEEDOR = oc.ID_PROVEEDOR
                 LEFT JOIN DETALLE_ORDEN_COMPRA d ON d.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
                 LEFT JOIN PRODUCTO p ON p.ID_PRODUCTO = d.ID_PRODUCTO
                 LEFT JOIN V_ORDENES_TOTALES vt ON vt.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
                 WHERE oc.ID_ORDEN_COMPRA = ? ORDER BY d.ID_DETALLE_ORDEN"
            );
            $stmt2->execute([$ocId]);
            $ordenesMapeadas = mapOCs($stmt2->fetchAll());
            $orden = $ordenesMapeadas[0] ?? null;
            if (!$orden) throw new RuntimeException('No se pudo recuperar la orden de compra actualizada.');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(200, ['orden' => $orden]);
    }

    responder(404, ['error' => 'Ruta de API no encontrada.']);
} catch (Throwable $e) {
    error_log('[Capri API] ' . $e->getMessage());
    responder(500, ['error' => 'Error interno de la API. Revisa el log de PHP.']);
}
