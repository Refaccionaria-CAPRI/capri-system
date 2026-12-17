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

function usuarioAdminRequerido(): void
{
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'ADMIN') {
        responder(401, ['error' => 'Se requiere una sesión de administrador.']);
    }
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

    if ($method === 'GET' && $route === 'productos') {
        $images = [];
        foreach ($pdo->query('SELECT ID_PRODUCTO, RUTA_IMAGEN FROM PRODUCTO_IMAGEN ORDER BY POSICION, ID_IMAGEN')->fetchAll() as $imageRow) {
            $images[(string)$imageRow['ID_PRODUCTO']][] = $imageRow['RUTA_IMAGEN'];
        }
        $products = $pdo->query(
            "SELECT p.ID_PRODUCTO, p.NOMBRE_PRODUCTO, COALESCE(c.NOMBRE_CATEGORIA, 'Sin categoría') AS CATEGORIA,
                    p.MARCA, p.MODELO, p.DESCRIPCION_PRODUCTO, p.COSTO, p.PRECIO_VENTA, p.STOCK, p.STOCK_MINIMO,
                    (SELECT pp.ID_PROVEEDOR FROM PRODUCTO_PROVEEDOR pp WHERE pp.ID_PRODUCTO = p.ID_PRODUCTO LIMIT 1) AS ID_PROVEEDOR
             FROM PRODUCTO p LEFT JOIN CATEGORIA c ON c.ID_CATEGORIA = p.ID_CATEGORIA
             WHERE p.DISPONIBLE = 1 ORDER BY p.NOMBRE_PRODUCTO"
        )->fetchAll();
        $suppliers = $pdo->query("SELECT ID_PROVEEDOR, NOMBRE_PROVEEDOR FROM PROVEEDOR WHERE ESTADO_PROVEEDOR = 1 ORDER BY NOMBRE_PROVEEDOR")->fetchAll();
        $mappedProducts = array_map(static fn(array $p): array => [
            'id' => $p['ID_PRODUCTO'], 'nombre' => $p['NOMBRE_PRODUCTO'], 'categoria' => $p['CATEGORIA'],
            'marca' => $p['MARCA'], 'modelo' => $p['MODELO'], 'caracteristicas' => $p['DESCRIPCION_PRODUCTO'] ?? '',
            'costo' => (float)$p['COSTO'], 'precio' => (float)$p['PRECIO_VENTA'], 'stock' => (int)$p['STOCK'],
            'stockMin' => (int)$p['STOCK_MINIMO'], 'proveedorId' => $p['ID_PROVEEDOR'] === null ? '' : (string)$p['ID_PROVEEDOR'],
            'imagenes' => $images[(string)$p['ID_PRODUCTO']] ?? [],
        ], $products);
        $mappedSuppliers = array_map(static fn(array $p): array => ['id' => (string)$p['ID_PROVEEDOR'], 'nombre' => $p['NOMBRE_PROVEEDOR']], $suppliers);
        responder(200, ['productos' => $mappedProducts, 'proveedores' => $mappedSuppliers]);
    }

    if ($method === 'POST' && $route === 'productos') {
        usuarioAdminRequerido();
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
            $create->execute([$id, $categoryId, (int)$_SESSION['user_id'], $name, trim((string)($_POST['caracteristicas'] ?? '')), trim((string)($_POST['marca'] ?? '')) ?: null, trim((string)($_POST['modelo'] ?? '')) ?: null, max(0, (float)($_POST['costo'] ?? 0)), max(0, (float)($_POST['precio'] ?? 0)), max(0, (int)($_POST['stock'] ?? 0)), max(0, (int)($_POST['stockMin'] ?? 0))]);
            $providerId = (int)($_POST['proveedorId'] ?? 0);
            if ($providerId > 0) {
                $linkProvider = $pdo->prepare('INSERT INTO PRODUCTO_PROVEEDOR (ID_PRODUCTO, ID_PROVEEDOR, COSTO_ACORDADO) VALUES (?, ?, ?)');
                $linkProvider->execute([$id, $providerId, (float)($_POST['costo'] ?? 0)]);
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
        responder(201, ['producto' => ['id'=>$id, 'nombre'=>$name, 'categoria'=>$category, 'marca'=>(string)($_POST['marca'] ?? ''), 'modelo'=>(string)($_POST['modelo'] ?? ''), 'caracteristicas'=>(string)($_POST['caracteristicas'] ?? ''), 'costo'=>(float)($_POST['costo'] ?? 0), 'precio'=>(float)($_POST['precio'] ?? 0), 'stock'=>(int)($_POST['stock'] ?? 0), 'stockMin'=>(int)($_POST['stockMin'] ?? 0), 'proveedorId'=>(string)($_POST['proveedorId'] ?? ''), 'imagenes'=>array_map(static fn($file) => 'uploads/productos/' . rawurlencode($id) . '/' . basename($file), $uploaded)]]);
    }

    if ($method === 'GET' && $route === 'pedidos') {
        usuarioAdminRequerido();
        $rows = $pdo->query(
            "SELECT p.ID_PEDIDO, p.FECHA_PEDIDO, p.ESTADO_PEDIDO, p.FECHA_ENTREGA, p.DIRECCION_ENVIO,
                    p.OBSERVACIONES, c.NOMBRE_CLIENTE, c.RFC_CLIENTE, c.CORREO_CLIENTE, c.CONTACTO_CLIENTE,
                    mp.METODO, vt.SUBTOTAL, vt.IVA, vt.TOTAL
             FROM PEDIDOS p
             JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
             LEFT JOIN METODOS_PAGO mp ON mp.ID_METODO_PAGO = p.ID_METODO_PAGO
             LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = p.ID_PEDIDO
             ORDER BY p.ID_PEDIDO DESC"
        )->fetchAll();
        $orders = array_map(static fn(array $p): array => [
            'id' => 'PED-' . str_pad((string)$p['ID_PEDIDO'], 3, '0', STR_PAD_LEFT),
            'fecha' => date('Y-m-d', strtotime($p['FECHA_PEDIDO'])),
            'cliente' => $p['NOMBRE_CLIENTE'], 'rfc' => $p['RFC_CLIENTE'] ?? '',
            'correo' => $p['CORREO_CLIENTE'] ?? '', 'telefono' => $p['CONTACTO_CLIENTE'] ?? '',
            'direccion' => $p['DIRECCION_ENVIO'] ?? '', 'metodoPago' => $p['METODO'] ?? '',
            'fechaEntrega' => $p['FECHA_ENTREGA'] ?? '', 'observaciones' => $p['OBSERVACIONES'] ?? '',
            'subtotal' => (float)$p['SUBTOTAL'], 'iva' => (float)$p['IVA'], 'total' => (float)$p['TOTAL'],
            'facturado' => $p['ESTADO_PEDIDO'] === 'FACTURADO', 'estado' => $p['ESTADO_PEDIDO'],
        ], $rows);
        responder(200, ['pedidos' => $orders]);
    }

    if ($method === 'GET' && $route === 'session') {
        if (empty($_SESSION['user_id'])) responder(200, ['authenticated' => false]);
        $stmt = $pdo->prepare('SELECT U.NOMBRE_USUARIO, U.ROL, C.NOMBRE_CLIENTE FROM USUARIOS U LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE U.ID_USUARIO = ? AND U.ESTADO = 1 LIMIT 1');
        $stmt->execute([(int)$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user) {
            $_SESSION = [];
            responder(200, ['authenticated' => false]);
        }
        responder(200, ['authenticated' => true, 'usuario' => $user['NOMBRE_CLIENTE'] ?: $user['NOMBRE_USUARIO'], 'email' => $user['ROL'] === 'CLIENTE' ? $user['NOMBRE_USUARIO'] : '', 'rol' => $user['ROL']]);
    }

    if ($method === 'POST' && $route === 'login') {
        $input = obtenerJson();
        $stmt = $pdo->prepare("SELECT U.ID_USUARIO, U.NOMBRE_USUARIO, U.PASSWORD_HASH, U.ROL, C.NOMBRE_CLIENTE FROM USUARIOS U LEFT JOIN CLIENTES C ON C.ID_CLIENTE = U.ID_CLIENTE WHERE U.NOMBRE_USUARIO = ? AND U.ESTADO = 1 LIMIT 1");
        $stmt->execute([trim((string)($input['usuario'] ?? ''))]);
        $user = $stmt->fetch();
        if (!$user || !password_verify((string)($input['password'] ?? ''), $user['PASSWORD_HASH'])) {
            responder(401, ['error' => 'Usuario o contraseña incorrectos.']);
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['ID_USUARIO'];
        $_SESSION['role'] = $user['ROL'];
        $_SESSION['username'] = $user['NOMBRE_USUARIO'];
        responder(200, ['usuario' => $user['NOMBRE_CLIENTE'] ?: $user['NOMBRE_USUARIO'], 'email' => $user['ROL'] === 'CLIENTE' ? $user['NOMBRE_USUARIO'] : '', 'rol' => $user['ROL']]);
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
            $createOrder->execute([$clientId, $paymentMethodId, trim((string)($input['direccion'] ?? '')) ?: null, $input['fechaEntrega'] ?: null, trim((string)($input['observaciones'] ?? '')) ?: null]);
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
            $pdo->rollBack();
            if ($e instanceof DomainException) {
                responder(409, ['error' => $e->getMessage()]);
            }
            throw $e;
        }

        $folio = 'PED-' . str_pad((string)$orderId, 3, '0', STR_PAD_LEFT);
        responder(201, ['pedido' => [
            'id' => $folio, 'fecha' => date('Y-m-d'), 'cliente' => $name, 'rfc' => (string)($input['rfc'] ?? ''),
            'correo' => $email, 'telefono' => (string)($input['telefono'] ?? ''), 'direccion' => (string)($input['direccion'] ?? ''),
            'metodoPago' => $methodName, 'fechaEntrega' => $input['fechaEntrega'] ?: date('Y-m-d'),
            'observaciones' => (string)($input['observaciones'] ?? ''), 'subtotal' => round($subtotal, 2),
            'iva' => round($subtotal * .16, 2), 'total' => round($subtotal * 1.16, 2), 'facturado' => false,
        ]]);
    }

    responder(404, ['error' => 'Ruta de API no encontrada.']);
} catch (Throwable $e) {
    error_log('[Capri API] ' . $e->getMessage());
    responder(500, ['error' => 'Error interno de la API. Revisa el log de PHP.']);
}
