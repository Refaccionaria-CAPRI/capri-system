<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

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

function usuarioSesion(PDO $pdo): ?array
{
    if (empty($_SESSION['user_id'])) return null;
    $stmt = $pdo->prepare('SELECT U.ID_USUARIO, U.NOMBRE_USUARIO, U.ROL, U.ID_CLIENTE, C.NOMBRE_CLIENTE, C.CORREO_CLIENTE FROM USUARIOS U LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE U.ID_USUARIO = ? AND U.ESTADO = 1 LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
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

function mapPedido(array $p): array
{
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
        'facturado' => ($p['ESTADO_PEDIDO'] ?? '') === 'FACTURADO' || !empty($p['FACTURADO']),
        'estado' => $p['ESTADO_PEDIDO'] ?? 'PENDIENTE',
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
        'cliente' => $f['NOMBRE_CLIENTE'] ?? '',
    ];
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

function mapOC(array $o): array
{
    return [
        'id' => folioOC($o['ID_ORDEN_COMPRA']),
        'idInterno' => (int)$o['ID_ORDEN_COMPRA'],
        'fechaEmision' => date('Y-m-d', strtotime((string)$o['FECHA_ORDEN'])),
        'fechaEntrega' => $o['FECHA_ENTREGA'] ?? '',
        'proveedorId' => (string)$o['ID_PROVEEDOR'],
        'proveedor' => $o['NOMBRE_PROVEEDOR'] ?? '',
        'productoId' => $o['ID_PRODUCTO'] ?? '',
        'producto' => $o['NOMBRE_PRODUCTO'] ?? '',
        'cantidad' => (int)($o['CANTIDAD'] ?? 0),
        'costoUnitario' => (float)($o['COSTO_UNITARIO'] ?? 0),
        'moneda' => $o['MONEDA'] ?? 'MXN',
        'condiciones' => $o['CONDICIONES_PAGO'] ?? '',
        'observaciones' => $o['OBSERVACIONES'] ?? '',
        'subtotal' => (float)($o['SUBTOTAL'] ?? 0),
        'iva' => (float)($o['IVA'] ?? 0),
        'total' => (float)($o['TOTAL'] ?? 0),
        'estado' => $o['ESTADO_ORDEN'] ?? 'BORRADOR',
    ];
}

function obtenerPedidoPorId(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        "SELECT p.ID_PEDIDO, p.FECHA_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_ENTREGA, p.DIRECCION_ENVIO,
                p.OBSERVACIONES, p.ID_CLIENTE, c.NOMBRE_CLIENTE, c.RFC_CLIENTE, c.CORREO_CLIENTE, c.CONTACTO_CLIENTE,
                mp.METODO, vt.SUBTOTAL, vt.IVA, vt.TOTAL,
                EXISTS(SELECT 1 FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO) AS FACTURADO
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
ini_set('session.gc_maxlifetime', (string)(365 * 24 * 60 * 60));
session_set_cookie_params([
    'lifetime' => 365 * 24 * 60 * 60,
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

    // ---------- SESIÓN / AUTH ----------
    if ($method === 'GET' && $route === 'session') {
        $user = usuarioSesion($pdo);
        if (!$user) responder(200, ['authenticated' => false]);
        responder(200, ['authenticated' => true, 'usuario' => $user['NOMBRE_CLIENTE'] ?: $user['NOMBRE_USUARIO'], 'email' => $user['ROL'] === 'CLIENTE' ? ($user['CORREO_CLIENTE'] ?: $user['NOMBRE_USUARIO']) : '', 'rol' => $user['ROL']]);
    }

    if ($method === 'POST' && $route === 'login') {
        $input = obtenerJson();
        $stmt = $pdo->prepare("SELECT U.ID_USUARIO, U.NOMBRE_USUARIO, U.PASSWORD_HASH, U.ROL, C.NOMBRE_CLIENTE, C.CORREO_CLIENTE FROM USUARIOS U LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE U.NOMBRE_USUARIO = ? AND U.ESTADO = 1 LIMIT 1");
        $stmt->execute([trim((string)($input['usuario'] ?? ''))]);
        $user = $stmt->fetch();
        if (!$user || !password_verify((string)($input['password'] ?? ''), $user['PASSWORD_HASH'])) {
            responder(401, ['error' => 'Usuario o contraseña incorrectos.']);
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['ID_USUARIO'];
        $_SESSION['role'] = $user['ROL'];
        $_SESSION['username'] = $user['NOMBRE_USUARIO'];
        responder(200, ['usuario' => $user['NOMBRE_CLIENTE'] ?: $user['NOMBRE_USUARIO'], 'email' => $user['ROL'] === 'CLIENTE' ? ($user['CORREO_CLIENTE'] ?: $user['NOMBRE_USUARIO']) : '', 'rol' => $user['ROL']]);
    }

    if ($method === 'POST' && $route === 'logout') {
        $_SESSION = [];
        session_destroy();
        responder(200, ['ok' => true]);
    }

    if ($method === 'POST' && $route === 'clientes') {
        $input = obtenerJson();
        $name = trim((string)($input['nombre'] ?? ''));
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $password = (string)($input['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            responder(422, ['error' => 'Completa los datos y usa una contraseña de al menos 8 caracteres.']);
        }
        $pdo->beginTransaction();
        try {
            $createClient = $pdo->prepare('INSERT INTO CLIENTES (NOMBRE_CLIENTE, CORREO_CLIENTE) VALUES (?, ?)');
            $createClient->execute([$name, $email]);
            $clientId = (int)$pdo->lastInsertId();
            $createUser = $pdo->prepare("INSERT INTO USUARIOS (ID_CLIENTE, NOMBRE_USUARIO, PASSWORD_HASH, ROL) VALUES (?, ?, ?, 'CLIENTE')");
            $createUser->execute([$clientId, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            if ($e instanceof PDOException && str_contains($e->getMessage(), '1062')) {
                responder(409, ['error' => 'Ya existe una cuenta con ese correo.']);
            }
            throw $e;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['role'] = 'CLIENTE';
        $_SESSION['username'] = $email;
        responder(201, ['id' => $clientId, 'nombre' => $name, 'email' => $email]);
    }

    // ---------- CATÁLOGOS ----------
    if ($method === 'GET' && $route === 'catalogos') {
        $categories = $pdo->query("SELECT NOMBRE_CATEGORIA FROM CATEGORIA ORDER BY NOMBRE_CATEGORIA")->fetchAll(PDO::FETCH_COLUMN);
        $paymentMethods = $pdo->query("SELECT METODO FROM METODOS_PAGO ORDER BY METODO")->fetchAll(PDO::FETCH_COLUMN);
        $suppliers = $pdo->query("SELECT ID_PROVEEDOR, NOMBRE_PROVEEDOR FROM PROVEEDOR WHERE ESTADO_PROVEEDOR = 1 ORDER BY NOMBRE_PROVEEDOR")->fetchAll();
        responder(200, [
            'categorias' => array_values($categories),
            'metodosPago' => array_values($paymentMethods),
            'proveedores' => array_map(static fn(array $p): array => ['id' => (string)$p['ID_PROVEEDOR'], 'nombre' => $p['NOMBRE_PROVEEDOR']], $suppliers),
        ]);
    }
    // ---------- PRODUCTOS ----------
    if ($method === 'GET' && $route === 'productos') {
        $images = [];
        foreach ($pdo->query('SELECT ID_PRODUCTO, RUTA_IMAGEN FROM PRODUCTO_IMAGEN ORDER BY POSICION, ID_IMAGEN')->fetchAll() as $imageRow) {
            $images[(string)$imageRow['ID_PRODUCTO']][] = $imageRow['RUTA_IMAGEN'];
        }
        $includeDisabled = ($_GET['todos'] ?? '') === '1' && !empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'ADMIN';
        $sql = "SELECT p.ID_PRODUCTO, p.NOMBRE_PRODUCTO, COALESCE(c.NOMBRE_CATEGORIA, 'Sin categoría') AS CATEGORIA,
                    p.MARCA, p.MODELO, p.DESCRIPCION_PRODUCTO, p.COSTO, p.PRECIO_VENTA, p.STOCK, p.STOCK_MINIMO, p.DISPONIBLE,
                    (SELECT pp.ID_PROVEEDOR FROM PRODUCTO_PROVEEDOR pp WHERE pp.ID_PRODUCTO = p.ID_PRODUCTO LIMIT 1) AS ID_PROVEEDOR
             FROM PRODUCTO p LEFT JOIN CATEGORIA c ON c.ID_CATEGORIA = p.ID_CATEGORIA";
        if (!$includeDisabled) $sql .= " WHERE p.DISPONIBLE = 1";
        $sql .= " ORDER BY p.NOMBRE_PRODUCTO";
        $products = $pdo->query($sql)->fetchAll();
        $suppliers = $pdo->query("SELECT ID_PROVEEDOR, NOMBRE_PROVEEDOR FROM PROVEEDOR WHERE ESTADO_PROVEEDOR = 1 ORDER BY NOMBRE_PROVEEDOR")->fetchAll();
        responder(200, ['productos' => array_map(static fn(array $p): array => [
            'id' => $p['ID_PRODUCTO'], 'nombre' => $p['NOMBRE_PRODUCTO'], 'categoria' => $p['CATEGORIA'],
            'marca' => $p['MARCA'] ?? '', 'modelo' => $p['MODELO'] ?? '', 'caracteristicas' => $p['DESCRIPCION_PRODUCTO'] ?? '',
            'costo' => (float)$p['COSTO'], 'precio' => (float)$p['PRECIO_VENTA'], 'stock' => (int)$p['STOCK'],
            'stockMin' => (int)$p['STOCK_MINIMO'], 'proveedorId' => $p['ID_PROVEEDOR'] === null ? '' : (string)$p['ID_PROVEEDOR'],
            'disponible' => (int)$p['DISPONIBLE'] === 1,
            'imagenes' => $images[(string)$p['ID_PRODUCTO']] ?? [],
        ], $products), 'proveedores' => array_map(static fn(array $p): array => ['id' => (string)$p['ID_PROVEEDOR'], 'nombre' => $p['NOMBRE_PROVEEDOR']], $suppliers)]);
    }

    if ($method === 'POST' && $route === 'productos') {
        usuarioAdminRequerido($pdo);
        $id = trim((string)($_POST['id'] ?? ''));
        $name = trim((string)($_POST['nombre'] ?? ''));
        $category = trim((string)($_POST['categoria'] ?? ''));
        $images = $_FILES['imagenes'] ?? null;
        $fileCount = is_array($images['name'] ?? null) ? count($images['name']) : 0;
        if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $id) || $name === '' || strlen($name) > 80 || $category === '' || $fileCount > 8) {
            responder(422, ['error' => 'Revisa el SKU, el nombre, la categoría y el máximo de 8 fotos.']);
        }
        $categoryQuery = $pdo->prepare('SELECT ID_CATEGORIA FROM CATEGORIA WHERE NOMBRE_CATEGORIA = ? LIMIT 1');
        $categoryQuery->execute([$category]);
        $categoryId = $categoryQuery->fetchColumn();
        if (!$categoryId) responder(422, ['error' => 'La categoría seleccionada no existe en la base de datos.']);
        $uploaded = [];
        try {
            $pdo->beginTransaction();
            $create = $pdo->prepare('INSERT INTO PRODUCTO (ID_PRODUCTO, ID_CATEGORIA, ID_USUARIO_ALTA, NOMBRE_PRODUCTO, DESCRIPCION_PRODUCTO, MARCA, MODELO, COSTO, PRECIO_VENTA, STOCK, STOCK_MINIMO) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $create->execute([$id, $categoryId, (int)($_SESSION['user_id'] ?? 0) ?: null, $name, trim((string)($_POST['caracteristicas'] ?? '')), trim((string)($_POST['marca'] ?? '')) ?: null, trim((string)($_POST['modelo'] ?? '')) ?: null, max(0, (float)($_POST['costo'] ?? 0)), max(0, (float)($_POST['precio'] ?? 0)), max(0, (int)($_POST['stock'] ?? 0)), max(0, (int)($_POST['stockMin'] ?? 0))]);
            $providerId = (int)($_POST['proveedorId'] ?? 0);
            if ($providerId > 0) {
                $pdo->prepare('INSERT INTO PRODUCTO_PROVEEDOR (ID_PRODUCTO, ID_PROVEEDOR, COSTO_ACORDADO) VALUES (?, ?, ?)')->execute([$id, $providerId, (float)($_POST['costo'] ?? 0)]);
            }
            if ($fileCount) {
                $uploadRoot = dirname(__DIR__) . '/uploads/productos/' . rawurlencode($id);
                if (!is_dir($uploadRoot) && !mkdir($uploadRoot, 0755, true) && !is_dir($uploadRoot)) throw new RuntimeException('No se pudo crear la carpeta para las fotos.');
                $mimeExtensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp'];
                $insertImage = $pdo->prepare('INSERT INTO PRODUCTO_IMAGEN (ID_PRODUCTO, RUTA_IMAGEN, POSICION) VALUES (?, ?, ?)');
                for ($i = 0; $i < $fileCount; $i++) {
                    if (($images['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int)$images['size'][$i] > 5 * 1024 * 1024) throw new DomainException('Cada foto debe pesar máximo 5 MB.');
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($images['tmp_name'][$i]);
                    if (!isset($mimeExtensions[$mime]) || @getimagesize($images['tmp_name'][$i]) === false) throw new DomainException('Solo se aceptan fotos JPG, PNG o WebP válidas.');
                    $filename = bin2hex(random_bytes(16)) . '.' . $mimeExtensions[$mime];
                    if (!move_uploaded_file($images['tmp_name'][$i], $uploadRoot . '/' . $filename)) throw new RuntimeException('No se pudo guardar una de las fotos.');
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
        responder(201, ['producto' => ['id'=>$id, 'nombre'=>$name, 'categoria'=>$category, 'marca'=>(string)($_POST['marca'] ?? ''), 'modelo'=>(string)($_POST['modelo'] ?? ''), 'caracteristicas'=>(string)($_POST['caracteristicas'] ?? ''), 'costo'=>(float)($_POST['costo'] ?? 0), 'precio'=>(float)($_POST['precio'] ?? 0), 'stock'=>(int)($_POST['stock'] ?? 0), 'stockMin'=>(int)($_POST['stockMin'] ?? 0), 'proveedorId'=>(string)($_POST['proveedorId'] ?? ''), 'disponible'=>true, 'imagenes'=>array_map(static fn($file) => 'uploads/productos/' . rawurlencode($id) . '/' . basename($file), $uploaded)]]);
    }

    if (($method === 'PUT' || $method === 'PATCH') && $route === 'productos') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $id = trim((string)($input['id'] ?? $_GET['id'] ?? ''));
        if ($id === '') responder(422, ['error' => 'Falta el SKU del producto.']);
        $stmt = $pdo->prepare('SELECT * FROM PRODUCTO WHERE ID_PRODUCTO = ? LIMIT 1');
        $stmt->execute([$id]);
        $current = $stmt->fetch();
        if (!$current) responder(404, ['error' => 'El producto no existe.']);
        $name = trim((string)($input['nombre'] ?? $current['NOMBRE_PRODUCTO']));
        $category = trim((string)($input['categoria'] ?? ''));
        $categoryId = $current['ID_CATEGORIA'];
        if ($category !== '') {
            $categoryQuery = $pdo->prepare('SELECT ID_CATEGORIA FROM CATEGORIA WHERE NOMBRE_CATEGORIA = ? LIMIT 1');
            $categoryQuery->execute([$category]);
            $categoryId = $categoryQuery->fetchColumn() ?: null;
            if (!$categoryId) responder(422, ['error' => 'La categoría seleccionada no existe en la base de datos.']);
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE PRODUCTO SET ID_CATEGORIA = ?, NOMBRE_PRODUCTO = ?, DESCRIPCION_PRODUCTO = ?, MARCA = ?, MODELO = ?, COSTO = ?, PRECIO_VENTA = ?, STOCK = ?, STOCK_MINIMO = ?, DISPONIBLE = ? WHERE ID_PRODUCTO = ?')->execute([
                $categoryId,
                $name !== '' ? $name : $current['NOMBRE_PRODUCTO'],
                array_key_exists('caracteristicas', $input) ? trim((string)$input['caracteristicas']) : $current['DESCRIPCION_PRODUCTO'],
                array_key_exists('marca', $input) ? (trim((string)$input['marca']) ?: null) : $current['MARCA'],
                array_key_exists('modelo', $input) ? (trim((string)$input['modelo']) ?: null) : $current['MODELO'],
                max(0, (float)($input['costo'] ?? $current['COSTO'])),
                max(0, (float)($input['precio'] ?? $current['PRECIO_VENTA'])),
                max(0, (int)($input['stock'] ?? $current['STOCK'])),
                max(0, (int)($input['stockMin'] ?? $current['STOCK_MINIMO'])),
                array_key_exists('disponible', $input) ? ((int)!empty($input['disponible'])) : (int)$current['DISPONIBLE'],
                $id,
            ]);
            if (array_key_exists('proveedorId', $input)) {
                $pdo->prepare('DELETE FROM PRODUCTO_PROVEEDOR WHERE ID_PRODUCTO = ?')->execute([$id]);
                $providerId = (int)$input['proveedorId'];
                if ($providerId > 0) $pdo->prepare('INSERT INTO PRODUCTO_PROVEEDOR (ID_PRODUCTO, ID_PROVEEDOR, COSTO_ACORDADO) VALUES (?, ?, ?)')->execute([$id, $providerId, max(0, (float)($input['costo'] ?? $current['COSTO']))]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $stmt = $pdo->prepare("SELECT p.ID_PRODUCTO, p.NOMBRE_PRODUCTO, COALESCE(c.NOMBRE_CATEGORIA, 'Sin categoría') AS CATEGORIA, p.MARCA, p.MODELO, p.DESCRIPCION_PRODUCTO, p.COSTO, p.PRECIO_VENTA, p.STOCK, p.STOCK_MINIMO, p.DISPONIBLE, (SELECT pp.ID_PROVEEDOR FROM PRODUCTO_PROVEEDOR pp WHERE pp.ID_PRODUCTO = p.ID_PRODUCTO LIMIT 1) AS ID_PROVEEDOR FROM PRODUCTO p LEFT JOIN CATEGORIA c ON c.ID_CATEGORIA = p.ID_CATEGORIA WHERE p.ID_PRODUCTO = ? LIMIT 1");
        $stmt->execute([$id]); $p = $stmt->fetch();
        $imgs = $pdo->prepare('SELECT RUTA_IMAGEN FROM PRODUCTO_IMAGEN WHERE ID_PRODUCTO = ? ORDER BY POSICION, ID_IMAGEN'); $imgs->execute([$id]);
        responder(200, ['producto' => ['id'=>$p['ID_PRODUCTO'],'nombre'=>$p['NOMBRE_PRODUCTO'],'categoria'=>$p['CATEGORIA'],'marca'=>$p['MARCA'] ?? '','modelo'=>$p['MODELO'] ?? '','caracteristicas'=>$p['DESCRIPCION_PRODUCTO'] ?? '','costo'=>(float)$p['COSTO'],'precio'=>(float)$p['PRECIO_VENTA'],'stock'=>(int)$p['STOCK'],'stockMin'=>(int)$p['STOCK_MINIMO'],'proveedorId'=>$p['ID_PROVEEDOR']===null?'':(string)$p['ID_PROVEEDOR'],'disponible'=>(int)$p['DISPONIBLE']===1,'imagenes'=>$imgs->fetchAll(PDO::FETCH_COLUMN)]]);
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
                    EXISTS(SELECT 1 FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO) AS FACTURADO
             FROM PEDIDOS p
             JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
             LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
             LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
             ORDER BY p.ID_PEDIDO DESC"
        )->fetchAll();
        responder(200, ['pedidos' => array_map('mapPedido', $rows)]);
    }

    if ($method === 'GET' && $route === 'mis-pedidos') {
        $user = usuarioAutenticadoRequerido($pdo);
        $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
        if ($clienteId <= 0) responder(200, ['pedidos' => []]);
        $stmt = $pdo->prepare(
            "SELECT p.ID_PEDIDO, p.FECHA_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_ENTREGA, p.DIRECCION_ENVIO,
                    p.OBSERVACIONES, c.NOMBRE_CLIENTE, c.RFC_CLIENTE, c.CORREO_CLIENTE, c.CONTACTO_CLIENTE,
                    mp.METODO, vt.SUBTOTAL, vt.IVA, vt.TOTAL,
                    EXISTS(SELECT 1 FROM FACTURA f WHERE f.ID_PEDIDO = p.ID_PEDIDO) AS FACTURADO
             FROM PEDIDOS p
             JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
             LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
             LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
             WHERE p.ID_CLIENTE = ?
             ORDER BY p.ID_PEDIDO DESC"
        );
        $stmt->execute([$clienteId]);
        responder(200, ['pedidos' => array_map('mapPedido', $stmt->fetchAll())]);
    }

    if ($method === 'POST' && $route === 'pedidos') {
        $input = obtenerJson();
        $name = trim((string)($input['cliente'] ?? ''));
        $email = strtolower(trim((string)($input['correo'] ?? '')));
        $items = $input['items'] ?? [];
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !is_array($items) || count($items) === 0) {
            responder(422, ['error' => 'Faltan los datos del cliente o los productos.']);
        }

        $pdo->beginTransaction();
        try {
            $findClient = $pdo->prepare('SELECT ID_CLIENTE FROM CLIENTES WHERE CORREO_CLIENTE = ? LIMIT 1 FOR UPDATE');
            $findClient->execute([$email]);
            $client = $findClient->fetch();
            if ($client) {
                $clientId = (int)$client['ID_CLIENTE'];
                $updateClient = $pdo->prepare('UPDATE CLIENTES SET NOMBRE_CLIENTE = ?, RFC_CLIENTE = ?, CONTACTO_CLIENTE = ?, DIRECCION_CLIENTE = ? WHERE ID_CLIENTE = ?');
                $updateClient->execute([$name, trim((string)($input['rfc'] ?? '')) ?: null, trim((string)($input['telefono'] ?? '')) ?: null, trim((string)($input['direccion'] ?? '')) ?: null, $clientId]);
            } else {
                $createClient = $pdo->prepare('INSERT INTO CLIENTES (NOMBRE_CLIENTE, CORREO_CLIENTE, RFC_CLIENTE, CONTACTO_CLIENTE, DIRECCION_CLIENTE) VALUES (?, ?, ?, ?, ?)');
                $createClient->execute([$name, $email, trim((string)($input['rfc'] ?? '')) ?: null, trim((string)($input['telefono'] ?? '')) ?: null, trim((string)($input['direccion'] ?? '')) ?: null]);
                $clientId = (int)$pdo->lastInsertId();
            }

            $methodName = trim((string)($input['metodoPago'] ?? ''));
            $findMethod = $pdo->prepare('SELECT ID_METODO_PAGO FROM METODOS_PAGO WHERE METODO = ? LIMIT 1');
            $findMethod->execute([$methodName]);
            $paymentMethodId = $findMethod->fetchColumn() ?: null;
            $createOrder = $pdo->prepare("INSERT INTO PEDIDOS (ID_CLIENTE, ID_METODO_PAGO, ESTADO_PEDIDO, DIRECCION_ENVIO, FECHA_ENTREGA, OBSERVACIONES) VALUES (?, ?, 'PENDIENTE', ?, ?, ?)");
            $createOrder->execute([$clientId, $paymentMethodId, trim((string)($input['direccion'] ?? '')) ?: null, ($input['fechaEntrega'] ?? '') ?: null, trim((string)($input['observaciones'] ?? '')) ?: null]);
            $orderId = (int)$pdo->lastInsertId();
            $getProduct = $pdo->prepare('SELECT PRECIO_VENTA, STOCK FROM PRODUCTO WHERE ID_PRODUCTO = ? AND DISPONIBLE = 1 FOR UPDATE');
            $createDetail = $pdo->prepare('INSERT INTO DETALLE_PEDIDO (ID_PEDIDO, ID_PRODUCTO, CANTIDAD, PRECIO_UNITARIO) VALUES (?, ?, ?, ?)');
            $updateStock = $pdo->prepare('UPDATE PRODUCTO SET STOCK = STOCK - ? WHERE ID_PRODUCTO = ?');
            $subtotal = 0.0;
            foreach ($items as $item) {
                $productId = (string)($item['id'] ?? '');
                $quantity = filter_var($item['cant'] ?? null, FILTER_VALIDATE_INT);
                if ($productId === '' || !$quantity || $quantity < 1) {
                    throw new DomainException('Hay una cantidad de producto no válida.');
                }
                $getProduct->execute([$productId]);
                $product = $getProduct->fetch();
                if (!$product || (int)$product['STOCK'] < $quantity) {
                    throw new DomainException('Stock insuficiente para el producto ' . $productId . '.');
                }
                $price = (float)$product['PRECIO_VENTA'];
                $createDetail->execute([$orderId, $productId, $quantity, $price]);
                $updateStock->execute([$quantity, $productId]);
                $subtotal += $price * $quantity;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof DomainException) {
                responder(409, ['error' => $e->getMessage()]);
            }
            throw $e;
        }

        responder(201, ['pedido' => [
            'id' => folioPedido($orderId), 'idInterno' => $orderId, 'fecha' => date('Y-m-d'), 'cliente' => $name, 'rfc' => (string)($input['rfc'] ?? ''),
            'correo' => $email, 'telefono' => (string)($input['telefono'] ?? ''), 'direccion' => (string)($input['direccion'] ?? ''),
            'metodoPago' => $methodName, 'fechaEntrega' => ($input['fechaEntrega'] ?? '') ?: date('Y-m-d'),
            'observaciones' => (string)($input['observaciones'] ?? ''), 'subtotal' => round($subtotal, 2),
            'iva' => round($subtotal * .16, 2), 'total' => round($subtotal * 1.16, 2), 'facturado' => false, 'estado' => 'PENDIENTE',
        ]]);
    }
    // ---------- FACTURAS ----------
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
        $pedidoFolio = trim((string)($input['pedidoId'] ?? ''));
        $pedidoId = idDesdeFolio($pedidoFolio, 'PED-');
        if (!$pedidoId) responder(422, ['error' => 'Pedido no válido para facturar.']);
        $rfc = strtoupper(trim((string)($input['rfc'] ?? '')));
        $razon = trim((string)($input['razon'] ?? $input['razonSocial'] ?? ''));
        $regimen = trim((string)($input['regimen'] ?? ''));
        $cp = trim((string)($input['cp'] ?? ''));
        $uso = trim((string)($input['uso'] ?? $input['usoCfdi'] ?? ''));
        $formaPago = trim((string)($input['formaPago'] ?? ''));
        $metodoPago = trim((string)($input['metodoPago'] ?? 'PUE'));
        $correo = trim((string)($input['correo'] ?? $input['correoEnvio'] ?? ''));
        // normalizar valores tipo "601 - ..." / "03 - ..." / "PUE - ..."
        if (preg_match('/^(\d{3})/', $regimen, $m)) $regimen = $m[1];
        if (preg_match('/^([A-Z0-9]{2,3})\s*-/', $formaPago, $m)) $formaPago = $m[1];
        if (preg_match('/^(PUE|PPD)/i', $metodoPago, $m)) $metodoPago = strtoupper($m[1]);
        if (preg_match('/^([A-Z0-9]{3,4})\s*-/', $uso, $m)) $uso = $m[1];
        if ($rfc === '' || $razon === '' || $regimen === '' || $cp === '' || $uso === '' || $formaPago === '') {
            responder(422, ['error' => 'Completa los datos fiscales requeridos.']);
        }
        if (!preg_match('/^[A-ZÑ&0-9]{12,13}$/', $rfc)) responder(422, ['error' => 'RFC no válido.']);
        if (!preg_match('/^\d{5}$/', $cp)) responder(422, ['error' => 'Código postal fiscal no válido.']);

        $pdo->beginTransaction();
        try {
            $pedido = obtenerPedidoPorId($pdo, $pedidoId);
            if (!$pedido) { $pdo->rollBack(); responder(404, ['error' => 'El pedido no existe.']); }
            if (($user['ROL'] ?? '') !== 'ADMIN') {
                $clienteId = (int)($user['ID_CLIENTE'] ?? 0);
                if ($clienteId <= 0 || (int)$pedido['ID_CLIENTE'] !== $clienteId) {
                    $pdo->rollBack(); responder(403, ['error' => 'No puedes facturar este pedido.']);
                }
            }
            $exists = $pdo->prepare('SELECT ID_FACTURA FROM FACTURA WHERE ID_PEDIDO = ? LIMIT 1 FOR UPDATE');
            $exists->execute([$pedidoId]);
            if ($exists->fetch()) { $pdo->rollBack(); responder(409, ['error' => 'Ese pedido ya fue facturado.']); }

            $dfStmt = $pdo->prepare('SELECT ID_DATOS_FISCALES FROM DATOS_FISCALES WHERE RFC = ? AND RAZON_SOCIAL = ? AND REGIMEN_FISCAL = ? AND CP = ? LIMIT 1');
            $dfStmt->execute([$rfc, $razon, $regimen, $cp]);
            $dfId = $dfStmt->fetchColumn();
            if (!$dfId) {
                $insDf = $pdo->prepare('INSERT INTO DATOS_FISCALES (RFC, RAZON_SOCIAL, REGIMEN_FISCAL, CP, CORREO_FISCAL) VALUES (?, ?, ?, ?, ?)');
                $insDf->execute([$rfc, $razon, $regimen, $cp, $correo ?: null]);
                $dfId = (int)$pdo->lastInsertId();
            } else {
                $pdo->prepare('UPDATE DATOS_FISCALES SET CORREO_FISCAL = COALESCE(?, CORREO_FISCAL) WHERE ID_DATOS_FISCALES = ?')->execute([$correo ?: null, $dfId]);
            }

            $ins = $pdo->prepare('INSERT INTO FACTURA (FOLIO, ID_PEDIDO, ID_DATOS_FISCALES, USO_CFDI, FORMA_PAGO, METODO_PAGO, CORREO_ENVIO, ESTADO_FACTURA) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            // folio provisional único basado en pedido; se actualiza tras obtener ID
            $tmpFolio = 'TMP-' . $pedidoId . '-' . bin2hex(random_bytes(3));
            $ins->execute([$tmpFolio, $pedidoId, (int)$dfId, $uso, $formaPago, in_array($metodoPago, ['PUE','PPD'], true) ? $metodoPago : 'PUE', $correo ?: null, 'TIMBRADA']);
            $facturaId = (int)$pdo->lastInsertId();
            $finalFolio = folioFactura($facturaId);
            $pdo->prepare('UPDATE FACTURA SET FOLIO = ? WHERE ID_FACTURA = ?')->execute([$finalFolio, $facturaId]);
            $pdo->prepare("UPDATE PEDIDOS SET ESTADO_PEDIDO = 'FACTURADO' WHERE ID_PEDIDO = ?")->execute([$pedidoId]);

            $stmt = $pdo->prepare(
                "SELECT f.ID_FACTURA, f.FOLIO, f.ID_PEDIDO, f.FECHA_HORA_FACTURA, f.USO_CFDI, f.FORMA_PAGO, f.METODO_PAGO, f.CORREO_ENVIO, f.ESTADO_FACTURA,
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
            if ($e instanceof PDOException && str_contains($e->getMessage(), '1062')) {
                responder(409, ['error' => 'Ese pedido ya fue facturado.']);
            }
            throw $e;
        }
        responder(201, ['factura' => $factura]);
    }

    if ($method === 'PATCH' && $route === 'facturas') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $folio = trim((string)($input['id'] ?? $_GET['id'] ?? ''));
        $facturaId = idDesdeFolio($folio, 'FAC-');
        if (!$facturaId) responder(422, ['error' => 'Folio de factura no válido.']);

        $update = $pdo->prepare("UPDATE FACTURA SET ESTADO_FACTURA = 'CANCELADA' WHERE ID_FACTURA = ? AND ESTADO_FACTURA <> 'CANCELADA'");
        $update->execute([$facturaId]);
        if ($update->rowCount() < 1) {
            $exists = $pdo->prepare('SELECT 1 FROM FACTURA WHERE ID_FACTURA = ? LIMIT 1');
            $exists->execute([$facturaId]);
            if (!$exists->fetch()) responder(404, ['error' => 'La factura no existe.']);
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
             ORDER BY oc.ID_ORDEN_COMPRA DESC"
        )->fetchAll();
        responder(200, ['ordenes' => array_map('mapOC', $rows)]);
    }

    if ($method === 'POST' && $route === 'ordenes-compra') {
        $admin = usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $proveedorId = (int)($input['proveedorId'] ?? 0);
        $productoId = trim((string)($input['productoId'] ?? ''));
        $cantidad = filter_var($input['cantidad'] ?? null, FILTER_VALIDATE_INT);
        $costo = max(0, (float)($input['costoUnitario'] ?? 0));
        if ($proveedorId <= 0 || $productoId === '' || !$cantidad || $cantidad < 1) {
            responder(422, ['error' => 'Completa proveedor, producto y cantidad de la orden.']);
        }
        $pdo->beginTransaction();
        try {
            $prov = $pdo->prepare('SELECT ID_PROVEEDOR FROM PROVEEDOR WHERE ID_PROVEEDOR = ? AND ESTADO_PROVEEDOR = 1 LIMIT 1');
            $prov->execute([$proveedorId]);
            if (!$prov->fetch()) { $pdo->rollBack(); responder(422, ['error' => 'Proveedor no válido.']); }
            $prod = $pdo->prepare('SELECT ID_PRODUCTO FROM PRODUCTO WHERE ID_PRODUCTO = ? LIMIT 1');
            $prod->execute([$productoId]);
            if (!$prod->fetch()) { $pdo->rollBack(); responder(422, ['error' => 'Producto no válido.']); }

            $ins = $pdo->prepare("INSERT INTO ORDENES_COMPRA (ID_PROVEEDOR, ID_USUARIO, FECHA_CONFIRMACION, FECHA_ENTREGA, CONDICIONES_PAGO, MONEDA, ESTADO_ORDEN, OBSERVACIONES) VALUES (?, ?, NOW(), ?, ?, ?, 'CONFIRMADA', ?)");
            $ins->execute([
                $proveedorId,
                (int)$admin['ID_USUARIO'],
                ($input['fechaEntrega'] ?? '') ?: null,
                trim((string)($input['condiciones'] ?? 'CONTADO')) ?: 'CONTADO',
                trim((string)($input['moneda'] ?? 'MXN')) ?: 'MXN',
                trim((string)($input['observaciones'] ?? '')) ?: null,
            ]);
            $ocId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO DETALLE_ORDEN_COMPRA (ID_ORDEN_COMPRA, ID_PRODUCTO, CANTIDAD, COSTO_UNITARIO) VALUES (?, ?, ?, ?)')->execute([$ocId, $productoId, $cantidad, $costo]);
            $stmt = $pdo->prepare(
                "SELECT oc.ID_ORDEN_COMPRA, oc.ID_PROVEEDOR, oc.FECHA_ORDEN, oc.FECHA_ENTREGA, oc.CONDICIONES_PAGO, oc.MONEDA, oc.ESTADO_ORDEN, oc.OBSERVACIONES,
                        pr.NOMBRE_PROVEEDOR, d.ID_PRODUCTO, d.CANTIDAD, d.COSTO_UNITARIO, p.NOMBRE_PRODUCTO, vt.SUBTOTAL, vt.IVA, vt.TOTAL
                 FROM ORDENES_COMPRA oc
                 JOIN PROVEEDOR pr ON pr.ID_PROVEEDOR = oc.ID_PROVEEDOR
                 LEFT JOIN DETALLE_ORDEN_COMPRA d ON d.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
                 LEFT JOIN PRODUCTO p ON p.ID_PRODUCTO = d.ID_PRODUCTO
                 LEFT JOIN V_ORDENES_TOTALES vt ON vt.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA
                 WHERE oc.ID_ORDEN_COMPRA = ? LIMIT 1"
            );
            $stmt->execute([$ocId]);
            $oc = $stmt->fetch();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(201, ['orden' => mapOC($oc)]);
    }

    if (($method === 'PUT' || $method === 'PATCH') && $route === 'ordenes-compra') {
        usuarioAdminRequerido($pdo);
        $input = obtenerJson();
        $ocId = idDesdeFolio((string)($input['id'] ?? $_GET['id'] ?? ''), 'OC-');
        $estado = strtoupper(trim((string)($input['estado'] ?? '')));
        $permitidos = ['BORRADOR','CONFIRMADA','RECIBIDA','CANCELADA'];
        if (!$ocId || !in_array($estado, $permitidos, true)) responder(422, ['error' => 'Orden o estado no válido.']);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT oc.ID_ORDEN_COMPRA, oc.ESTADO_ORDEN, d.ID_PRODUCTO, d.CANTIDAD FROM ORDENES_COMPRA oc LEFT JOIN DETALLE_ORDEN_COMPRA d ON d.ID_ORDEN_COMPRA = oc.ID_ORDEN_COMPRA WHERE oc.ID_ORDEN_COMPRA = ? LIMIT 1 FOR UPDATE");
            $stmt->execute([$ocId]);
            $oc = $stmt->fetch();
            if (!$oc) { $pdo->rollBack(); responder(404, ['error' => 'La orden no existe.']); }
            $estadoActual = $oc['ESTADO_ORDEN'];
            if ($estadoActual !== $estado) {
                $pdo->prepare("UPDATE ORDENES_COMPRA SET ESTADO_ORDEN = ?, FECHA_CONFIRMACION = CASE WHEN ? = 'CONFIRMADA' AND FECHA_CONFIRMACION IS NULL THEN NOW() ELSE FECHA_CONFIRMACION END WHERE ID_ORDEN_COMPRA = ?")->execute([$estado, $estado, $ocId]);
                // Al recibir, sumar stock una sola vez.
                if ($estado === 'RECIBIDA' && $estadoActual !== 'RECIBIDA' && !empty($oc['ID_PRODUCTO'])) {
                    $pdo->prepare('UPDATE PRODUCTO SET STOCK = STOCK + ? WHERE ID_PRODUCTO = ?')->execute([(int)$oc['CANTIDAD'], $oc['ID_PRODUCTO']]);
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
                 WHERE oc.ID_ORDEN_COMPRA = ? LIMIT 1"
            );
            $stmt2->execute([$ocId]);
            $row = $stmt2->fetch();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        responder(200, ['orden' => mapOC($row)]);
    }

    responder(404, ['error' => 'Ruta de API no encontrada.']);
} catch (Throwable $e) {
    error_log('[Capri API] ' . $e->getMessage());
    responder(500, ['error' => 'Error interno de la API. Revisa el log de PHP.']);
}
