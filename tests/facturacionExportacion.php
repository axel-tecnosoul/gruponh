<?php
require_once __DIR__ . '/../FacturacionARCA.php';

function comprobarExportacion(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

function rechazarExportacion(callable $operacion): void
{
    try {
        $operacion();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('Se aceptaron datos de exportación inválidos.');
}

class ConsultaFacturaSimulada extends PDOStatement
{
    private array $filas;

    public function __construct(array $filas)
    {
        $this->filas = $filas;
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return array_values($this->filas[0] ?? [])[$column] ?? false;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->filas[0] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_column($this->filas, array_key_first($this->filas[0]));
        }
        return $this->filas;
    }
}

class ConexionFacturaSimulada extends PDO
{
    public float $tasaGuardada = 21;
    public ?float $tasaConcepto = 21;

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'COUNT(*)')) {
            return new ConsultaFacturaSimulada([['cantidad' => 1]]);
        }
        if (str_contains($query, 'FROM arca_puntos_venta p')) {
            return new ConsultaFacturaSimulada([['emision_tipo' => '']]);
        }
        if (str_contains($query, 'FROM facturas_venta_retenciones')) {
            return new ConsultaFacturaSimulada([]);
        }
        if (str_contains($query, 'FROM facturas_venta_detalle d')) {
            return new ConsultaFacturaSimulada([[
                'id' => 1, 'descripcion' => 'Servicio de ingeniería', 'ncm' => '',
                'cantidad' => 2, 'precio' => 50, 'subtotal' => 100, 'porcentaje_descuento' => 0,
                'concepto_codigo' => 'SERV', 'concepto_text' => 'Servicios', 'tasa_iva' => $this->tasaGuardada, 'tasa_concepto' => $this->tasaConcepto,
            ]]);
        }
        if (str_contains($query, 'facturas_venta_condiciones_pago')) {
            return new ConsultaFacturaSimulada([['forma_pago' => 'Transferencia']]);
        }
        throw new RuntimeException('Consulta no prevista en la simulación: ' . $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (str_contains($query, 'parametros')) {
            return new ConsultaFacturaSimulada([['valor' => '73.08.20.00']]);
        }
        throw new RuntimeException('Consulta no prevista en la simulación.');
    }
}

class ServicioExportacionSimulado
{
    public array $respuesta = [];
    public array $respuestasPorMetodo = [];
    public array $ultimaSolicitud = [];

    public function GetTokenAuthorization(): object
    {
        return (object)['token' => 'simulado', 'sign' => 'simulado'];
    }

    public function ExecuteRequest(string $metodo, array $datos): object
    {
        $this->ultimaSolicitud = $datos;
        $respuesta = $this->respuestasPorMetodo[$metodo] ?? $this->respuesta;
        return (object)[$metodo . 'Result' => json_decode(json_encode($respuesta, JSON_THROW_ON_ERROR))];
    }
}

class ClienteExportacionSimulado
{
    public ServicioExportacionSimulado $servicio;

    public function __construct()
    {
        $this->servicio = new ServicioExportacionSimulado();
    }

    public function WebService(string $nombre, array $opciones): object
    {
        comprobarExportacion($nombre === 'wsfex', 'El servicio WSAA no es wsfex.');
        comprobarExportacion(is_file($opciones['WSDL']) && is_file($opciones['WSDL_TEST']), 'Falta un WSDL local.');
        return $this->servicio;
    }
}

$datos = ['tipo' => '2', 'pais' => '212', 'unidad' => '7', 'id_impositivo' => 'EXTRANJERO-123', 'fecha_pago' => date('Y-m-d'), 'forma_pago' => 'Transferencia'];
$normalizados = FacturacionExportacionARCA::validarDatos($datos);
rechazarExportacion(static function () {
    FacturacionARCA::validarTipoFacturaVenta(20);
});
FacturacionARCA::validarTipoFacturaVenta(19);
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['pais' => ['212']]));
});
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['id_impositivo' => '']));
});
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['fecha_pago' => '']));
});
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['tipo' => '1']));
});
$bienes = array_replace($datos, ['tipo' => '1', 'incoterm' => 'FOB', 'permiso_existente' => 'S', 'permisos' => [['numero' => '26001EC01000001A', 'pais' => '212']]]);
FacturacionExportacionARCA::validarDatos($bienes);
$permisoConLetras = $bienes;
$permisoConLetras['permisos'][0]['numero'] = '26001ecAB000001a';
$permisoNormalizado = FacturacionExportacionARCA::validarDatos($permisoConLetras);
comprobarExportacion($permisoNormalizado['permisos'][0]['numero'] === '26001ECAB000001A', 'El formato debe admitir letras en las posiciones XX y normalizar mayúsculas.');
foreach (['1234567890123456', '26001E101000001A', '26001EC01000001', '26001EC010000010', '26-001EC01000001A'] as $numeroInvalido) {
    rechazarExportacion(static function () use ($bienes, $numeroInvalido) {
        $invalido = $bienes;
        $invalido['permisos'][0]['numero'] = $numeroInvalido;
        FacturacionExportacionARCA::validarDatos($invalido);
    });
}
FacturacionExportacionARCA::validarDatos(array_replace($bienes, ['fecha_pago' => '', 'permiso_existente' => 'N', 'permisos' => []]));
FacturacionExportacionARCA::validarDatos(array_replace($datos, ['tipo' => '4']));
FacturacionExportacionARCA::validarDatos(array_replace($datos, ['id_impositivo' => '', 'cuit_pais' => '50000000016']));
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['incoterm_detalle' => 'Puerto de destino']));
});
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['forma_pago' => '']));
});
rechazarExportacion(static function () use ($datos) {
    FacturacionExportacionARCA::validarDatos(array_replace($datos, ['forma_pago' => str_repeat('a', 51)]));
});
$conFormaSugerida = FacturacionExportacionARCA::validarDatos(array_replace($datos, ['forma_pago' => '']), true, 'Transferencia');
comprobarExportacion($conFormaSugerida['forma_pago'] === 'Transferencia', 'No se precargó la condición de venta como forma de pago.');
rechazarExportacion(static function () use ($bienes) {
    FacturacionExportacionARCA::validarDatos(array_replace($bienes, ['permiso_existente' => 'N']));
});

$pdo = new ConexionFacturaSimulada();
$factura = [
    'id' => 1, 'id_empresa' => 1, 'id_tipo_comprobante' => 19, 'letra' => 'E', 'tipo_comprobante' => 'FACTURA DE EXPORTACION',
    'emisor_condicion_iva_id' => 1, 'emisor_cuit' => '30680640919', 'emisor_razon_social' => 'Emisor de prueba',
    'emisor_direccion' => 'Domicilio de prueba', 'emisor_iibb' => '123', 'emisor_fecha_inicio_actividades' => '2000-01-01',
    'receptor_razon_social' => 'Comprador extranjero', 'receptor_direccion' => 'Domicilio extranjero', 'receptor_cuit' => '',
    'receptor_condicion_iva_id' => 0, 'emisor_condicion_iva' => 'Responsable Inscripto', 'receptor_condicion_iva' => '',
    'numero' => '0002-00000000', 'fecha_emitida' => date('Y-m-d'), 'moneda' => 'USD', 'cotizacion' => 1000,
    'datos_exportacion' => json_encode($normalizados, JSON_THROW_ON_ERROR),
];
$preparar = new ReflectionMethod(FacturacionARCA::class, 'prepare');
$modelo = $preparar->invoke(null, $pdo, $factura, []);
comprobarExportacion($modelo['iva_centavos'] === 0 && $modelo['total_centavos'] === 10000, 'La factura E calculó un total o IVA incorrecto.');
comprobarExportacion($modelo['iva_por_codigo'] === [], 'La factura E generó alícuotas WSFE.');
comprobarExportacion($modelo['receptor']['id_impositivo'] === 'EXTRANJERO-123', 'Se perdió el ID tributario extranjero.');
$registro = [
    'detalle_comprobante' => json_encode($modelo['detalle'], JSON_THROW_ON_ERROR),
    'datos_receptor' => json_encode($modelo['receptor'], JSON_THROW_ON_ERROR),
    'fecha_comprobante' => date('Y-m-d'), 'punto_venta' => 2, 'moneda' => 'DOL', 'cotizacion' => 1000, 'importe_total' => 100,
];
$solicitud = FacturacionExportacionARCA::payload($registro, 8, 123);
comprobarExportacion($solicitud['Cbte_Tipo'] === 19 && $solicitud['Items']['Item'][0]['Pro_total_item'] === 100.0, 'Solicitud WSFEX incorrecta.');
comprobarExportacion($solicitud['Forma_pago'] === 'Transferencia', 'Se omitió la forma de pago obligatoria de WSFEX.');
comprobarExportacion(FacturacionExportacionARCA::validarUnidadItem('0') === 0, 'La unidad 0 no debe interpretarse como ausencia.');
rechazarExportacion(static function () {
    FacturacionExportacionARCA::validarUnidadItem(null);
});
rechazarExportacion(static function () {
    FacturacionExportacionARCA::validarUnidadItem(['7']);
});
$detalleConUnidades = $modelo['detalle'];
$detalleConUnidades['exportacion']['unidad'] = null;
$detalleConUnidades['items'][0]['unidad_medida_exportacion'] = 7;
$detalleConUnidades['items'][] = array_replace($detalleConUnidades['items'][0], ['unidad_medida_exportacion' => 1]);
$registroDosItems = array_replace($registro, [
    'detalle_comprobante' => json_encode($detalleConUnidades, JSON_THROW_ON_ERROR),
    'importe_total' => 200,
]);
$solicitudDosItems = FacturacionExportacionARCA::payload($registroDosItems, 8, 124);
comprobarExportacion(array_column($solicitudDosItems['Items']['Item'], 'Pro_umed') === [7, 1], 'No se conservaron las unidades diferentes de cada ítem.');
$detalleConUnidades['items'][1]['unidad_medida_exportacion'] = null;
$registroSinUnidad = array_replace($registroDosItems, ['detalle_comprobante' => json_encode($detalleConUnidades, JSON_THROW_ON_ERROR)]);
rechazarExportacion(static function () use ($registroSinUnidad) {
    FacturacionExportacionARCA::payload($registroSinUnidad, 8, 124);
});
$consulta = json_decode(json_encode($solicitud, JSON_THROW_ON_ERROR));
$consulta->Cbte_tipo = 19;
$consulta->Resultado = 'A';
comprobarExportacion(FacturacionExportacionARCA::coincide($consulta, $solicitud), 'Falló la conciliación de datos iguales.');
$consulta->Items->Item[0]->Pro_total_item = 99;
comprobarExportacion(!FacturacionExportacionARCA::coincide($consulta, $solicitud), 'Se concilió un ítem de importe diferente.');
$modelo['detalle']['items'][0]['unidad_medida_exportacion'] = 0;
$registro['detalle_comprobante'] = json_encode($modelo['detalle'], JSON_THROW_ON_ERROR);
$sinUnidad = FacturacionExportacionARCA::payload($registro, 8, 123);
comprobarExportacion($sinUnidad['Items']['Item'][0]['Pro_qty'] === 0, 'La unidad 0 debe omitir la cantidad comercial.');

$cliente = new ClienteExportacionSimulado();
$servicio = new FacturacionExportacionARCA($cliente, '30680640919');
$cliente->servicio->respuestasPorMetodo = [
    'FEXGetPARAM_DST_pais' => ['FEXResultGet' => ['ClsFEXResponse_DST_pais' => [null, ['DST_Codigo' => '212', 'DST_Ds' => 'País de prueba'], null]]],
    'FEXGetPARAM_UMed' => ['FEXResultGet' => ['ClsFEXResponse_UMed' => ['Umed_Id' => 0, 'Umed_Ds' => 'Sin unidad']]],
    'FEXGetPARAM_Incoterms' => ['FEXResultGet' => ['ClsFEXResponse_Inc' => [null, ['Inc_Id' => 'FOB', 'Inc_Ds' => 'FOB'], null, ['Inc_Id' => 'FCA', 'Inc_Ds' => 'FCA'], null]]],
    'FEXGetPARAM_DST_CUIT' => ['FEXResultGet' => ['ClsFEXResponse_DST_cuit' => [['DST_CUIT' => '50000000016', 'DST_Ds' => 'País de prueba']]]],
];
set_error_handler(static function (int $tipo, string $mensaje, string $archivo, int $linea): bool {
    throw new ErrorException($mensaje, 0, $tipo, $archivo, $linea);
});
try {
    $catalogos = $servicio->catalogos();
    comprobarExportacion(array_column($catalogos['incoterms'], 'codigo') === ['FOB', 'FCA'], 'No se omitieron los Incoterms nulos del WSDL.');
    comprobarExportacion($catalogos['unidades'][0]['codigo'] === '0', 'Se perdió el código 0 de la unidad.');
    comprobarExportacion(count($catalogos['paises']) === 1, 'Se incluyeron países nulos.');
    $jsonCatalogos = json_encode(['ok' => true] + $catalogos, JSON_THROW_ON_ERROR);
    comprobarExportacion(json_decode($jsonCatalogos, true, 512, JSON_THROW_ON_ERROR)['ok'] === true, 'Los catálogos no se pueden serializar como JSON.');
    $cliente->servicio->respuestasPorMetodo['FEXGetPARAM_Incoterms'] = ['FEXResultGet' => ['ClsFEXResponse_Inc' => [null, ['Inc_Id' => 'FOB']]]];
    $catalogosSinDescripcion = $servicio->catalogos();
    comprobarExportacion($catalogosSinDescripcion['incoterms'][0]['descripcion'] === 'Código FOB', 'Se rechazó una descripción opcional ausente.');
    $cliente->servicio->respuestasPorMetodo['FEXGetPARAM_UMed'] = ['FEXResultGet' => ['ClsFEXResponse_UMed' => [
        null,
        ['Umed_Id' => 0, 'Umed_Ds' => ''],
        ['Umed_Id' => 1, 'Umed_Ds' => null],
        ['Umed_Id' => 7],
        ['Umed_Id' => 8, 'Umed_Ds' => '  '],
        ['Umed_Id' => 9, 'Umed_Ds' => ' Kilogramos '],
        ['Umed_Id' => '', 'Umed_Ds' => ''],
        ['Umed_Ds' => 'Sin código'],
    ]]];
    $catalogosUnidades = $servicio->catalogos();
    comprobarExportacion(array_column($catalogosUnidades['unidades'], 'codigo') === ['0', '1', '7', '8', '9'], 'Se perdió una unidad con código válido o se incluyó una fila sin código.');
    comprobarExportacion(array_column($catalogosUnidades['unidades'], 'descripcion') === ['Código 0', 'Código 1', 'Código 7', 'Código 8', 'Kilogramos'], 'No se respetó la descripción opcional de las unidades.');
    $cliente->servicio->respuestasPorMetodo['FEXGetPARAM_Incoterms'] = ['FEXResultGet' => ['ClsFEXResponse_Inc' => [['Inc_Id' => 'FOB', 'Inc_Ds' => ['invalida']]]]];
    rechazarExportacion(static function () use ($servicio) {
        $servicio->catalogos();
    });
    $cliente->servicio->respuestasPorMetodo['FEXGetPARAM_Incoterms'] = ['FEXResultGet' => ['ClsFEXResponse_Inc' => [null, null]]];
    rechazarExportacion(static function () use ($servicio) {
        $servicio->catalogos();
    });
} finally {
    restore_error_handler();
}
$cliente->servicio->respuestasPorMetodo = [];
$cliente->servicio->respuesta = ['FEXResult_LastCMP' => ['Cbte_nro' => 7], 'FEXErr' => ['ErrCode' => 0]];
comprobarExportacion($servicio->GetLastVoucher(2, 19) === 7, 'Falló la consulta de numeración.');
comprobarExportacion($cliente->servicio->ultimaSolicitud['Auth']['Pto_venta'] === 2, 'La numeración no consultó el punto indicado.');
$cliente->servicio->respuesta = ['FEXErr' => ['ErrCode' => 1020, 'ErrMsg' => 'Comprobante inexistente']];
comprobarExportacion($servicio->GetVoucherInfo(8, 2, 19) === null, 'No se reconoció un comprobante inexistente.');
$cliente->servicio->respuesta = ['FEXErr' => ['ErrCode' => 500, 'ErrMsg' => 'Error interno']];
try {
    $servicio->CreateVoucher($solicitud);
    throw new LogicException('Se aceptó un error de infraestructura.');
} catch (RuntimeException $error) {
    comprobarExportacion($error->getCode() === 0, 'Un error de infraestructura se clasificó como rechazo definitivo.');
}
$cliente->servicio->respuesta = ['FEXResultAuth' => ['Id' => 123, 'Cuit' => '30680640919', 'Cbte_tipo' => 19, 'Punto_vta' => 2, 'Cbte_nro' => 8, 'Cae' => '12345678901234', 'Resultado' => 'A', 'Fch_venc_Cae' => '20261210']];
$autorizacion = $servicio->CreateVoucher($solicitud);
comprobarExportacion($autorizacion->FeDetResp->FECAEDetResponse->CAE === '12345678901234', 'No se recuperó el CAE de WSFEX.');
$cliente->servicio->respuesta['FEXResultAuth']['Punto_vta'] = 1;
rechazarExportacion(static function () use ($servicio, $solicitud) {
    $servicio->CreateVoucher($solicitud);
});

putenv('APP_ENV=development');
putenv('ARCA_HOMOLOGACION=0');
putenv('ARCA_CUIT_HOMOLOGACION=20351290340');
$cuitForzado = new ReflectionMethod(FacturacionARCA::class, 'cuitDesarrolloForzado');
comprobarExportacion($cuitForzado->invoke(null) === null, 'Producción está sustituyendo el CUIT del emisor.');
putenv('APP_ENV=production');
$facturaLocal = array_replace($factura, ['id_tipo_comprobante' => 1, 'letra' => 'A', 'tipo_comprobante' => 'FACTURA A', 'receptor_condicion_iva_id' => 1, 'receptor_cuit' => '20351290340']);
$modeloLocal = $preparar->invoke(null, $pdo, $facturaLocal, ['concepto_arca' => 1]);
comprobarExportacion($modeloLocal['iva_centavos'] === 2100 && $modeloLocal['total_centavos'] === 12100, 'Se alteró el cálculo de la factura A.');
$pdo->tasaGuardada = 10.5;
$modeloLocal = $preparar->invoke(null, $pdo, $facturaLocal, ['concepto_arca' => 1]);
comprobarExportacion($modeloLocal['iva_centavos'] === 1050 && $modeloLocal['total_centavos'] === 11050, 'La preparación fiscal no respetó la tasa guardada.');
$pdo->tasaConcepto = null;
rechazarExportacion(static function () use ($preparar, $pdo, $facturaLocal) {
    $preparar->invoke(null, $pdo, $facturaLocal, ['concepto_arca' => 1]);
});
$pdo->tasaGuardada = 21;
$pdo->tasaConcepto = 21;

echo "OK: validación, facturas A/E, importes, catálogos con entradas nulas, numeración, autorización y conciliación simuladas. Sin conexiones a bases de datos ni a ARCA.\n";
