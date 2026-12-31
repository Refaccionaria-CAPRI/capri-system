<?php
declare(strict_types=1);

/*
 * Capri: base CFDI 4.0 sin timbrado real.
 *
 * Este archivo concentra la configuración del emisor, la generación del XML
 * CFDI 4.0 y la interfaz de integración con un PAC. En esta etapa solo existe
 * el proveedor local "simulado" para pruebas; no firma con CSD ni timbra ante
 * el SAT.
 */

const CFDI_VERSION = '4.0';
const CFDI_MONEDA = 'MXN';
const CFDI_EXPORTACION = '01';
const CFDI_OBJETO_IMP = '02';
const CFDI_IMPUESTO_IVA = '002';
const CFDI_TIPO_FACTOR_TASA = 'Tasa';
const CFDI_TASA_IVA = 0.16;
const CFDI_TASA_IVA_TEXTO = '0.160000';
const CFDI_NS = 'http://sat.gob.mx/cfd/4';
const CFDI_NS_TFD = 'http://sat.gob.mx/TimbreFiscalDigital';
const CFDI_NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';

interface ProveedorPac
{
    public function nombre(): string;
    /** @return array{uuid:string,fechaTimbrado:string,xml:string,mensaje?:string} */
    public function timbrar(string $xml, array $contexto = []): array;
    /** @return array{ok:bool,estado:string,mensaje?:string} */
    public function cancelar(array $contexto = []): array;
}

final class PacSimulado implements ProveedorPac
{
    public function nombre(): string
    {
        return 'simulado';
    }

    public function timbrar(string $xml, array $contexto = []): array
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $anterior = libxml_use_internal_errors(true);
        $cargado = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);
        if (!$cargado || !$doc->documentElement) {
            throw new RuntimeException('El XML CFDI a timbrar no es válido.');
        }
        $raiz = $doc->documentElement;
        if ($raiz->localName !== 'Comprobante' || $raiz->namespaceURI !== CFDI_NS || $raiz->getAttribute('Version') !== CFDI_VERSION) {
            throw new RuntimeException('El XML no corresponde a un CFDI 4.0.');
        }
        if ($doc->getElementsByTagNameNS(CFDI_NS_TFD, 'TimbreFiscalDigital')->length > 0) {
            throw new RuntimeException('El XML ya contiene un timbre fiscal.');
        }

        $uuid = self::uuidV4();
        $fechaTimbrado = date('Y-m-d\TH:i:s');
        $selloCfd = base64_encode(hash('sha256', $xml, true));
        $selloSat = base64_encode(hash('sha256', $uuid . $fechaTimbrado . $selloCfd, true));

        $complemento = $doc->createElementNS(CFDI_NS, 'cfdi:Complemento');
        $tfd = $doc->createElementNS(CFDI_NS_TFD, 'tfd:TimbreFiscalDigital');
        $tfd->setAttribute('Version', '1.1');
        $tfd->setAttribute('UUID', $uuid);
        $tfd->setAttribute('FechaTimbrado', $fechaTimbrado);
        $tfd->setAttribute('RfcProvCertif', 'SIM010101AB1');
        $tfd->setAttribute('SelloCFD', $selloCfd);
        $tfd->setAttribute('NoCertificadoSAT', '00000000000000000000');
        $tfd->setAttribute('SelloSAT', $selloSat);
        $tfd->setAttributeNS(
            CFDI_NS_XSI,
            'xsi:schemaLocation',
            CFDI_NS_TFD . ' http://sat.gob.mx/sitio_internet/cfd/TimbreFiscalDigital/TimbreFiscalDigitalv11.xsd'
        );
        $complemento->appendChild($tfd);
        $raiz->appendChild($complemento);

        $doc->formatOutput = true;
        $xmlTimbrado = $doc->saveXML();
        if (!is_string($xmlTimbrado)) {
            throw new RuntimeException('No se pudo generar el XML timbrado simulado.');
        }
        return [
            'uuid' => $uuid,
            'fechaTimbrado' => $fechaTimbrado,
            'xml' => $xmlTimbrado,
            'mensaje' => 'Timbrado simulado local; sin validez fiscal.',
        ];
    }

    public function cancelar(array $contexto = []): array
    {
        $uuid = trim((string)($contexto['uuid'] ?? ''));
        if ($uuid === '') {
            throw new RuntimeException('La factura no tiene UUID fiscal para cancelar.');
        }
        return [
            'ok' => true,
            'estado' => 'CANCELADO',
            'mensaje' => 'Cancelación simulada local; sin validez fiscal.',
        ];
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4)));
    }
}

function cfdiMayusculas(string $texto): string
{
    return function_exists('mb_strtoupper') ? mb_strtoupper($texto, 'UTF-8') : strtoupper($texto);
}

function cfdiLongitud(string $texto): int
{
    return function_exists('mb_strlen') ? mb_strlen($texto, 'UTF-8') : strlen($texto);
}

function cfdiRegimenesValidos(): array
{
    return ['601','603','605','606','607','608','610','611','612','614','615','616','617','618','619','620','621','622','623','624','625','626','628','629','630'];
}

function cfdiUsosValidos(): array
{
    return ['G01','G02','G03','I01','I02','I03','I04','I05','I06','I07','I08','D01','D02','D03','D04','D05','D06','D07','D08','D09','D10','C01','S01','CP01','CN01'];
}

function cfdiFormasPagoValidas(): array
{
    return ['01','02','03','04','05','06','08','12','13','14','15','17','23','24','25','26','27','28','29','30','31','99'];
}

/**
 * Normaliza y valida los datos fiscales del emisor configurados en config.local.php.
 *
 * @return array{emisor:array{rfc:string,nombre:string,regimen_fiscal:string,lugar_expedicion:string,serie:string},erroresEmisor:string[],emisorConfigurado:bool,pac:array{habilitado:bool,proveedor:string,modo:string,soportado:bool,simulado:bool}}
 */
function cfdiConfiguracion(array $config): array
{
    $facturacion = is_array($config['facturacion'] ?? null) ? $config['facturacion'] : [];
    $emisorRaw = is_array($facturacion['emisor'] ?? null) ? $facturacion['emisor'] : [];
    $emisor = [
        'rfc' => cfdiMayusculas(trim((string)($emisorRaw['rfc'] ?? ''))),
        'nombre' => trim((string)($emisorRaw['nombre'] ?? '')),
        'regimen_fiscal' => cfdiMayusculas(trim((string)($emisorRaw['regimen_fiscal'] ?? ''))),
        'lugar_expedicion' => trim((string)($emisorRaw['lugar_expedicion'] ?? '')),
        'serie' => trim((string)($emisorRaw['serie'] ?? '')),
    ];
    $errores = [];
    if (!preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $emisor['rfc'])) {
        $errores[] = 'Configura un RFC válido del emisor en facturacion.emisor.rfc.';
    }
    if ($emisor['nombre'] === '' || cfdiLongitud($emisor['nombre']) > 300) {
        $errores[] = 'Configura la razón social del emisor (máximo 300 caracteres) en facturacion.emisor.nombre.';
    }
    if (!in_array($emisor['regimen_fiscal'], cfdiRegimenesValidos(), true)) {
        $errores[] = 'Configura un régimen fiscal válido del emisor en facturacion.emisor.regimen_fiscal.';
    }
    if (!preg_match('/^[0-9]{5}$/', $emisor['lugar_expedicion'])) {
        $errores[] = 'Configura un código postal de expedición de 5 dígitos en facturacion.emisor.lugar_expedicion.';
    }
    if ($emisor['serie'] !== '' && (cfdiLongitud($emisor['serie']) > 25 || !preg_match('/^[A-Za-z0-9_-]+$/u', $emisor['serie']))) {
        $errores[] = 'La serie del emisor admite máximo 25 caracteres alfanuméricos.';
    }

    $pacRaw = is_array($facturacion['pac'] ?? null) ? $facturacion['pac'] : [];
    $habilitadoRaw = $pacRaw['habilitado'] ?? false;
    $habilitado = is_bool($habilitadoRaw) ? $habilitadoRaw : filter_var($habilitadoRaw, FILTER_VALIDATE_BOOLEAN);
    $proveedor = strtolower(trim((string)($pacRaw['proveedor'] ?? '')));
    $modo = strtolower(trim((string)($pacRaw['modo'] ?? 'prueba')));
    if (!in_array($modo, ['prueba', 'produccion'], true)) $modo = 'prueba';
    $soportado = $habilitado && $proveedor === 'simulado' && $modo === 'prueba';

    return [
        'emisor' => $emisor,
        'erroresEmisor' => $errores,
        'emisorConfigurado' => count($errores) === 0,
        'pac' => [
            'habilitado' => $habilitado,
            'proveedor' => $proveedor,
            'modo' => $modo,
            'soportado' => $soportado,
            'simulado' => $soportado,
        ],
    ];
}

function cfdiEstadoConfiguracion(array $config): array
{
    $cfg = cfdiConfiguracion($config);
    return [
        'versionCfdi' => CFDI_VERSION,
        'emisor' => $cfg['emisor'],
        'emisorConfigurado' => $cfg['emisorConfigurado'],
        'erroresEmisor' => $cfg['erroresEmisor'],
        'pac' => $cfg['pac'],
    ];
}

/**
 * Devuelve el PAC configurado. En esta etapa solo se permite el proveedor
 * simulado en modo prueba; cualquier otro proveedor queda deshabilitado.
 */
function cfdiPacDesdeConfig(array $config): ?ProveedorPac
{
    $cfg = cfdiConfiguracion($config);
    if (!$cfg['pac']['habilitado']) return null;
    if ($cfg['pac']['soportado']) return new PacSimulado();
    error_log('[Capri API] PAC no soportado en esta etapa; usa proveedor "simulado" en modo "prueba".');
    return null;
}

function cfdiObtenerFactura(PDO $pdo, int $facturaId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT f.ID_FACTURA, f.FOLIO, f.ID_PEDIDO, f.FECHA_HORA_FACTURA, f.USO_CFDI, f.FORMA_PAGO, f.METODO_PAGO,
                f.CORREO_ENVIO, f.ESTADO_FACTURA, f.ESTADO_CFDI, f.UUID_FISCAL, f.FECHA_TIMBRADO, f.XML_CFDI,
                f.PAC_PROVEEDOR, f.MENSAJE_CFDI, f.FECHA_CANCELACION,
                df.RFC, df.RAZON_SOCIAL, df.REGIMEN_FISCAL, df.CP,
                p.ID_CLIENTE, c.NOMBRE_CLIENTE, vt.SUBTOTAL, vt.IVA, vt.TOTAL
         FROM FACTURA f
         JOIN DATOS_FISCALES df ON df.ID_DATOS_FISCALES = f.ID_DATOS_FISCALES
         JOIN PEDIDOS p ON p.ID_PEDIDO = f.ID_PEDIDO
         JOIN CLIENTES c ON c.ID_CLIENTE = p.ID_CLIENTE
         LEFT JOIN V_PEDIDOS_TOTALES vt ON vt.ID_PEDIDO = f.ID_PEDIDO
         WHERE f.ID_FACTURA = ? LIMIT 1"
    );
    $stmt->execute([$facturaId]);
    return $stmt->fetch() ?: null;
}

/**
 * Prepara los datos y el XML CFDI 4.0 (borrador sin timbrar) de una factura.
 *
 * @return array{ok:bool,status:int,errores:string[],avisos:string[],datos?:array,xml?:string}
 */
function cfdiPrepararFactura(PDO $pdo, array $factura, array $config): array
{
    $cfg = cfdiConfiguracion($config);
    $errores = [];
    $avisos = [];
    $status = 422;

    if ((string)($factura['ESTADO_FACTURA'] ?? '') === 'CANCELADA') {
        $errores[] = 'No se puede generar el XML de una factura cancelada.';
        $status = 409;
    }
    if (!$cfg['emisorConfigurado']) {
        foreach ($cfg['erroresEmisor'] as $error) $errores[] = $error;
        if ($status === 422) $status = 503;
    }

    $rfcReceptor = cfdiMayusculas(trim((string)($factura['RFC'] ?? '')));
    $razonReceptor = trim((string)($factura['RAZON_SOCIAL'] ?? ''));
    $regimenReceptor = cfdiMayusculas(trim((string)($factura['REGIMEN_FISCAL'] ?? '')));
    $cpReceptor = trim((string)($factura['CP'] ?? ''));
    $usoCfdi = cfdiMayusculas(trim((string)($factura['USO_CFDI'] ?? '')));
    $formaPago = trim((string)($factura['FORMA_PAGO'] ?? ''));
    $metodoPago = cfdiMayusculas(trim((string)($factura['METODO_PAGO'] ?? '')));

    if (!preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $rfcReceptor)) $errores[] = 'El RFC del receptor no es válido.';
    if ($razonReceptor === '' || cfdiLongitud($razonReceptor) > 300) $errores[] = 'La razón social del receptor no es válida.';
    if (!in_array($regimenReceptor, cfdiRegimenesValidos(), true)) $errores[] = 'El régimen fiscal del receptor no es válido.';
    if (!preg_match('/^[0-9]{5}$/', $cpReceptor)) $errores[] = 'El código postal del receptor no es válido.';
    if (!in_array($usoCfdi, cfdiUsosValidos(), true)) $errores[] = 'El uso de CFDI del receptor no es válido.';
    if (!in_array($formaPago, cfdiFormasPagoValidas(), true)) $errores[] = 'La forma de pago no es válida.';
    if (!in_array($metodoPago, ['PUE', 'PPD'], true)) $errores[] = 'El método de pago debe ser PUE o PPD.';
    if ($metodoPago === 'PPD' && $formaPago !== '99') {
        $errores[] = 'Cuando el método de pago es PPD, la forma de pago debe ser 99 (Por definir).';
    }

    $stmtConceptos = $pdo->prepare(
        "SELECT dp.ID_PRODUCTO, p.NOMBRE_PRODUCTO, p.UNIDAD_MEDIDA, p.CLAVE_PROD_SERV, p.CLAVE_UNIDAD,
                dp.CANTIDAD, dp.PRECIO_UNITARIO, dp.DESCUENTO
         FROM DETALLE_PEDIDO dp
         JOIN PRODUCTO p ON p.ID_PRODUCTO = dp.ID_PRODUCTO
         WHERE dp.ID_PEDIDO = ?
         ORDER BY dp.ID_DETALLE_PEDIDO"
    );
    $stmtConceptos->execute([(int)($factura['ID_PEDIDO'] ?? 0)]);
    $filasConceptos = $stmtConceptos->fetchAll();
    if (!$filasConceptos) {
        $errores[] = 'El pedido no tiene conceptos para facturar.';
    }

    $conceptos = [];
    $subtotalCalculado = 0.0;
    $descuentoTotal = 0.0;
    foreach ($filasConceptos as $fila) {
        $productoId = (string)($fila['ID_PRODUCTO'] ?? '');
        $descripcion = trim((string)($fila['NOMBRE_PRODUCTO'] ?? ''));
        $claveProdServ = trim((string)($fila['CLAVE_PROD_SERV'] ?? ''));
        if ($claveProdServ === '') {
            $claveProdServ = '01010101';
            $avisos[] = 'El producto ' . $productoId . ' no tiene clave SAT de producto; se usó 01010101.';
        }
        $claveUnidad = cfdiMayusculas(trim((string)($fila['CLAVE_UNIDAD'] ?? '')));
        if ($claveUnidad === '') {
            $claveUnidad = 'H87';
            $avisos[] = 'El producto ' . $productoId . ' no tiene clave SAT de unidad; se usó H87.';
        }
        $unidad = trim((string)($fila['UNIDAD_MEDIDA'] ?? ''));
        if ($unidad === '') $unidad = 'Pieza';
        if (!preg_match('/^[0-9]{8}$/', $claveProdServ)) {
            $errores[] = 'El producto ' . $productoId . ' tiene una clave SAT de producto inválida (deben ser 8 dígitos).';
        }
        if (!preg_match('/^[A-Z0-9]{1,20}$/', $claveUnidad)) {
            $errores[] = 'El producto ' . $productoId . ' tiene una clave SAT de unidad inválida.';
        }
        $cantidad = (int)($fila['CANTIDAD'] ?? 0);
        $valorUnitario = round((float)($fila['PRECIO_UNITARIO'] ?? 0), 2);
        $descuento = round((float)($fila['DESCUENTO'] ?? 0), 2);
        // En CFDI, Importe = Cantidad * ValorUnitario (sin descuento) y el
        // descuento se informa por separado. La base gravable es Importe - Descuento.
        $importe = round($cantidad * $valorUnitario, 2);
        $base = round($importe - $descuento, 2);
        if ($descripcion === '') $errores[] = 'El producto ' . $productoId . ' no tiene descripción para el CFDI.';
        if ($cantidad < 1) $errores[] = 'El producto ' . $productoId . ' debe tener cantidad mayor a cero.';
        if ($valorUnitario < 0 || $descuento < 0) $errores[] = 'El producto ' . $productoId . ' tiene precio o descuento negativo.';
        if ($descuento > $importe) $errores[] = 'El descuento del producto ' . $productoId . ' excede su importe.';
        if ($base <= 0) $errores[] = 'El producto ' . $productoId . ' debe tener importe mayor a cero para el CFDI.';
        // El subtotal almacenado del pedido ya viene neto de descuentos.
        $subtotalCalculado = round($subtotalCalculado + $base, 2);
        $descuentoTotal = round($descuentoTotal + $descuento, 2);
        $conceptos[] = [
            'codigo' => $productoId,
            'claveProdServ' => $claveProdServ,
            'claveUnidad' => $claveUnidad,
            'unidad' => $unidad,
            'descripcion' => $descripcion,
            'cantidad' => $cantidad,
            'valorUnitario' => $valorUnitario,
            'descuento' => $descuento,
            'importe' => $importe,
            'base' => $base,
            'objetoImp' => CFDI_OBJETO_IMP,
            'impuesto' => 0.0,
        ];
    }

    $subtotalPedido = round((float)($factura['SUBTOTAL'] ?? 0), 2);
    $ivaPedido = round((float)($factura['IVA'] ?? 0), 2);
    $totalPedido = round((float)($factura['TOTAL'] ?? 0), 2);
    if ($subtotalPedido <= 0 || abs($subtotalPedido - $subtotalCalculado) > 0.005) {
        $errores[] = 'El subtotal del pedido no coincide con sus conceptos.';
    }
    $ivaEsperado = round($subtotalCalculado * CFDI_TASA_IVA, 2);
    if (abs($ivaPedido - $ivaEsperado) > 0.005) {
        $errores[] = 'El IVA del pedido no coincide con la tasa del 16% aplicada a los conceptos.';
    }
    if (abs($totalPedido - round($subtotalCalculado + $ivaPedido, 2)) > 0.005) {
        $errores[] = 'El total del pedido no coincide con el subtotal más el IVA.';
    }

    // Reparte el IVA total (redondeado a centavos) entre los conceptos cuidando
    // que la suma de los traslados coincida exactamente con el IVA de la factura.
    if ($conceptos) {
        $centavosObjetivo = (int)round($ivaPedido * 100);
        $baseCentavos = 0;
        $detalleCentavos = [];
        foreach ($conceptos as $indice => $concepto) {
            $exacto = $concepto['base'] * CFDI_TASA_IVA;
            $piso = (int)floor(round($exacto * 100, 6));
            $detalleCentavos[$indice] = [
                'piso' => $piso,
                'residuo' => round($exacto * 100 - $piso, 6),
            ];
            $baseCentavos += $piso;
        }
        $faltan = max(0, min(count($conceptos), $centavosObjetivo - $baseCentavos));
        $indices = array_keys($detalleCentavos);
        usort($indices, static function (int $a, int $b) use ($detalleCentavos): int {
            return $detalleCentavos[$b]['residuo'] <=> $detalleCentavos[$a]['residuo'];
        });
        $bonificados = array_fill_keys(array_slice($indices, 0, $faltan), true);
        foreach ($conceptos as $indice => &$concepto) {
            $centavos = $detalleCentavos[$indice]['piso'] + (isset($bonificados[$indice]) ? 1 : 0);
            $concepto['impuesto'] = round($centavos / 100, 2);
        }
        unset($concepto);
    }

    $datos = [
        'comprobante' => [
            'version' => CFDI_VERSION,
            'serie' => $cfg['emisor']['serie'],
            'folio' => (string)((int)($factura['ID_FACTURA'] ?? 0)),
            'fecha' => cfdiFechaHora((string)($factura['FECHA_HORA_FACTURA'] ?? '')),
            'formaPago' => $formaPago,
            'metodoPago' => $metodoPago,
            'moneda' => CFDI_MONEDA,
            'exportacion' => CFDI_EXPORTACION,
            'lugarExpedicion' => $cfg['emisor']['lugar_expedicion'],
        ],
        'emisor' => [
            'rfc' => $cfg['emisor']['rfc'],
            'nombre' => $cfg['emisor']['nombre'],
            'regimenFiscal' => $cfg['emisor']['regimen_fiscal'],
        ],
        'receptor' => [
            'rfc' => $rfcReceptor,
            'nombre' => $razonReceptor,
            'cp' => $cpReceptor,
            'regimenFiscal' => $regimenReceptor,
            'usoCfdi' => $usoCfdi,
        ],
        'conceptos' => $conceptos,
        'totales' => [
            'subtotal' => round($subtotalCalculado + $descuentoTotal, 2),
            'descuento' => $descuentoTotal,
            'base' => $subtotalCalculado,
            'iva' => $ivaPedido,
            'total' => round($subtotalCalculado + $ivaPedido, 2),
        ],
    ];

    if ($errores) {
        return ['ok' => false, 'status' => $status, 'errores' => $errores, 'avisos' => $avisos, 'datos' => $datos];
    }
    try {
        $xml = cfdiGenerarXml($datos);
    } catch (Throwable $e) {
        return ['ok' => false, 'status' => 500, 'errores' => ['No se pudo generar el XML CFDI: ' . $e->getMessage()], 'avisos' => $avisos, 'datos' => $datos];
    }
    return ['ok' => true, 'status' => 200, 'errores' => [], 'avisos' => $avisos, 'datos' => $datos, 'xml' => $xml];
}

function cfdiFechaHora(string $fechaDb): string
{
    $fechaDb = trim($fechaDb);
    // Las columnas DATETIME de MariaDB ya están en la hora local del sistema;
    // se formatean sin reinterpretarlas para no desplazar la fecha fiscal.
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $fechaDb)) {
        return str_replace(' ', 'T', substr($fechaDb, 0, 19));
    }
    $timestamp = strtotime($fechaDb);
    if ($timestamp === false) return date('Y-m-d\TH:i:s');
    return date('Y-m-d\TH:i:s', $timestamp);
}

function cfdiMonto(float $monto): string
{
    return number_format($monto, 2, '.', '');
}

function cfdiGenerarXml(array $datos): string
{
    $comprobante = $datos['comprobante'] ?? [];
    $emisor = $datos['emisor'] ?? [];
    $receptor = $datos['receptor'] ?? [];
    $conceptos = $datos['conceptos'] ?? [];
    $totales = $datos['totales'] ?? [];
    if (!is_array($conceptos) || count($conceptos) < 1) {
        throw new InvalidArgumentException('El CFDI requiere al menos un concepto.');
    }

    $doc = new DOMDocument('1.0', 'UTF-8');
    $doc->formatOutput = true;
    $raiz = $doc->createElementNS(CFDI_NS, 'cfdi:Comprobante');
    $raiz->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', CFDI_NS_XSI);
    $raiz->setAttributeNS(CFDI_NS_XSI, 'xsi:schemaLocation', CFDI_NS . ' http://sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd');
    $doc->appendChild($raiz);

    $raiz->setAttribute('Version', (string)($comprobante['version'] ?? CFDI_VERSION));
    if ((string)($comprobante['serie'] ?? '') !== '') {
        $raiz->setAttribute('Serie', (string)$comprobante['serie']);
    }
    if ((string)($comprobante['folio'] ?? '') !== '') {
        $raiz->setAttribute('Folio', (string)$comprobante['folio']);
    }
    $raiz->setAttribute('Fecha', (string)($comprobante['fecha'] ?? date('Y-m-d\TH:i:s')));
    // Sin CSD todavía el borrador no incluye sello ni certificado. Cuando se
    // configure el CSD, estos atributos se agregarán al firmar para el timbrado.
    foreach (['Sello' => 'sello', 'NoCertificado' => 'noCertificado', 'Certificado' => 'certificado'] as $atributo => $clave) {
        if ((string)($comprobante[$clave] ?? '') !== '') {
            $raiz->setAttribute($atributo, (string)$comprobante[$clave]);
        }
    }
    if ((string)($comprobante['formaPago'] ?? '') !== '') {
        $raiz->setAttribute('FormaPago', (string)$comprobante['formaPago']);
    }
    $raiz->setAttribute('SubTotal', cfdiMonto((float)($totales['subtotal'] ?? 0)));
    if ((float)($totales['descuento'] ?? 0) > 0) {
        $raiz->setAttribute('Descuento', cfdiMonto((float)$totales['descuento']));
    }
    $raiz->setAttribute('Moneda', (string)($comprobante['moneda'] ?? CFDI_MONEDA));
    $raiz->setAttribute('Total', cfdiMonto((float)($totales['total'] ?? 0)));
    $raiz->setAttribute('TipoDeComprobante', 'I');
    $raiz->setAttribute('Exportacion', (string)($comprobante['exportacion'] ?? CFDI_EXPORTACION));
    if ((string)($comprobante['metodoPago'] ?? '') !== '') {
        $raiz->setAttribute('MetodoPago', (string)$comprobante['metodoPago']);
    }
    $raiz->setAttribute('LugarExpedicion', (string)($comprobante['lugarExpedicion'] ?? ''));

    $nodoEmisor = $doc->createElementNS(CFDI_NS, 'cfdi:Emisor');
    $nodoEmisor->setAttribute('Rfc', (string)($emisor['rfc'] ?? ''));
    $nodoEmisor->setAttribute('Nombre', (string)($emisor['nombre'] ?? ''));
    $nodoEmisor->setAttribute('RegimenFiscal', (string)($emisor['regimenFiscal'] ?? ''));
    $raiz->appendChild($nodoEmisor);

    $nodoReceptor = $doc->createElementNS(CFDI_NS, 'cfdi:Receptor');
    $nodoReceptor->setAttribute('Rfc', (string)($receptor['rfc'] ?? ''));
    $nodoReceptor->setAttribute('Nombre', (string)($receptor['nombre'] ?? ''));
    $nodoReceptor->setAttribute('DomicilioFiscalReceptor', (string)($receptor['cp'] ?? ''));
    $nodoReceptor->setAttribute('RegimenFiscalReceptor', (string)($receptor['regimenFiscal'] ?? ''));
    $nodoReceptor->setAttribute('UsoCFDI', (string)($receptor['usoCfdi'] ?? ''));
    $raiz->appendChild($nodoReceptor);

    $nodoConceptos = $doc->createElementNS(CFDI_NS, 'cfdi:Conceptos');
    foreach ($conceptos as $concepto) {
        $nodoConcepto = $doc->createElementNS(CFDI_NS, 'cfdi:Concepto');
        $nodoConcepto->setAttribute('ClaveProdServ', (string)($concepto['claveProdServ'] ?? '01010101'));
        if ((string)($concepto['codigo'] ?? '') !== '') {
            $nodoConcepto->setAttribute('NoIdentificacion', (string)$concepto['codigo']);
        }
        $nodoConcepto->setAttribute('Cantidad', (string)((int)($concepto['cantidad'] ?? 1)));
        $nodoConcepto->setAttribute('ClaveUnidad', (string)($concepto['claveUnidad'] ?? 'H87'));
        if ((string)($concepto['unidad'] ?? '') !== '') {
            $nodoConcepto->setAttribute('Unidad', (string)$concepto['unidad']);
        }
        $nodoConcepto->setAttribute('Descripcion', (string)($concepto['descripcion'] ?? ''));
        $nodoConcepto->setAttribute('ValorUnitario', cfdiMonto((float)($concepto['valorUnitario'] ?? 0)));
        $nodoConcepto->setAttribute('Importe', cfdiMonto((float)($concepto['importe'] ?? 0)));
        if ((float)($concepto['descuento'] ?? 0) > 0) {
            $nodoConcepto->setAttribute('Descuento', cfdiMonto((float)$concepto['descuento']));
        }
        $nodoConcepto->setAttribute('ObjetoImp', (string)($concepto['objetoImp'] ?? CFDI_OBJETO_IMP));

        if ((string)($concepto['objetoImp'] ?? CFDI_OBJETO_IMP) === CFDI_OBJETO_IMP) {
            $nodoImpuestos = $doc->createElementNS(CFDI_NS, 'cfdi:Impuestos');
            $nodoTraslados = $doc->createElementNS(CFDI_NS, 'cfdi:Traslados');
            $nodoTraslado = $doc->createElementNS(CFDI_NS, 'cfdi:Traslado');
            $baseConcepto = $concepto['base'] ?? ((float)($concepto['importe'] ?? 0) - (float)($concepto['descuento'] ?? 0));
            $nodoTraslado->setAttribute('Base', cfdiMonto((float)$baseConcepto));
            $nodoTraslado->setAttribute('Impuesto', CFDI_IMPUESTO_IVA);
            $nodoTraslado->setAttribute('TipoFactor', CFDI_TIPO_FACTOR_TASA);
            $nodoTraslado->setAttribute('TasaOCuota', CFDI_TASA_IVA_TEXTO);
            $nodoTraslado->setAttribute('Importe', cfdiMonto((float)($concepto['impuesto'] ?? 0)));
            $nodoTraslados->appendChild($nodoTraslado);
            $nodoImpuestos->appendChild($nodoTraslados);
            $nodoConcepto->appendChild($nodoImpuestos);
        }
        $nodoConceptos->appendChild($nodoConcepto);
    }
    $raiz->appendChild($nodoConceptos);

    $nodoImpuestosTotal = $doc->createElementNS(CFDI_NS, 'cfdi:Impuestos');
    $nodoImpuestosTotal->setAttribute('TotalImpuestosTrasladados', cfdiMonto((float)($totales['iva'] ?? 0)));
    $nodoTrasladosTotal = $doc->createElementNS(CFDI_NS, 'cfdi:Traslados');
    $nodoTrasladoTotal = $doc->createElementNS(CFDI_NS, 'cfdi:Traslado');
    $baseTotal = $totales['base'] ?? ((float)($totales['subtotal'] ?? 0) - (float)($totales['descuento'] ?? 0));
    $nodoTrasladoTotal->setAttribute('Base', cfdiMonto((float)$baseTotal));
    $nodoTrasladoTotal->setAttribute('Impuesto', CFDI_IMPUESTO_IVA);
    $nodoTrasladoTotal->setAttribute('TipoFactor', CFDI_TIPO_FACTOR_TASA);
    $nodoTrasladoTotal->setAttribute('TasaOCuota', CFDI_TASA_IVA_TEXTO);
    $nodoTrasladoTotal->setAttribute('Importe', cfdiMonto((float)($totales['iva'] ?? 0)));
    $nodoTrasladosTotal->appendChild($nodoTrasladoTotal);
    $nodoImpuestosTotal->appendChild($nodoTrasladosTotal);
    $raiz->appendChild($nodoImpuestosTotal);

    $xml = $doc->saveXML();
    if (!is_string($xml)) {
        throw new RuntimeException('No se pudo serializar el XML CFDI.');
    }
    return $xml;
}
