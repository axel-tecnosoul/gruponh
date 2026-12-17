<?php
require_once __DIR__ . '/facturacionExportacion.php';
require_once __DIR__ . '/../permisos.php';

$ambienteAnterior = getenv('ARCA_HOMOLOGACION');
putenv('ARCA_HOMOLOGACION=0');
$condicionProduccion = FacturacionARCA::condicionFacturaAutorizadaSQL('fv');
if (!str_contains($condicionProduccion, "ca_autorizado.estado = 'autorizado'")
    || !str_contains($condicionProduccion, 'ca_autorizado.homologacion = 0')
    || !str_contains($condicionProduccion, 'ca_autorizado.id_factura_venta = fv.id')) {
    throw new RuntimeException('El filtro de facturas autorizadas en producción no es correcto.');
}
putenv('ARCA_HOMOLOGACION=1');
if (!str_contains(FacturacionARCA::condicionFacturaAutorizadaSQL('fv'), 'ca_autorizado.homologacion = 1')) {
    throw new RuntimeException('El filtro no separa las facturas de homologación.');
}
$aliasRechazado = false;
try {
    FacturacionARCA::condicionFacturaAutorizadaSQL('fv.id');
} catch (InvalidArgumentException $error) {
    $aliasRechazado = true;
}
if (!$aliasRechazado) {
    throw new RuntimeException('Se aceptó un alias SQL inválido.');
}
if ($ambienteAnterior === false) {
    putenv('ARCA_HOMOLOGACION');
} else {
    putenv('ARCA_HOMOLOGACION=' . $ambienteAnterior);
}

class ConexionReglasFacturaSimulada extends ConexionFacturaSimulada
{
    public array $origen = [];
    public array $estado = ['id' => 1, 'id_estado' => 2, 'pagada' => 0, 'exportada' => 0, 'estado_arca' => null];
    public bool $transaccion = false;
    public bool $conRegimen = false;
    public array $regimenes = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'SELECT fv.id, fv.id_estado')) {
            return new ConsultaFacturaSimulada([$this->estado]);
        }
        if (str_contains($query, 'SELECT ca.*, fv.id_empresa') || str_contains($query, 'FROM comprobantes_arca WHERE id IN')) {
            return new ConsultaFacturaSimulada([$this->origen]);
        }
        if (str_contains($query, 'FROM comprobantes_arca_asociados')) {
            return new ConsultaFacturaSimulada([$this->origen]);
        }
        if (str_contains($query, 'FROM facturas_venta_retenciones') && $this->conRegimen) {
            return new ConsultaFacturaSimulada([['id' => 1]]);
        }
        if (str_contains($query, 'FROM facturas_venta_retenciones') && $this->regimenes) {
            return new ConsultaFacturaSimulada($this->regimenes);
        }
        return parent::prepare($query, $options);
    }

    public function inTransaction(): bool
    {
        return $this->transaccion;
    }

    public function beginTransaction(): bool
    {
        $this->transaccion = true;
        return true;
    }

    public function commit(): bool
    {
        $this->transaccion = false;
        return true;
    }
}

function registroModeloSimulado(array $modelo): array
{
    return [
        'id' => 12,
        'id_empresa' => 1,
        'id_factura_venta' => 1,
        'estado' => 'autorizado',
        'homologacion' => 0,
        'tipo_comprobante' => $modelo['tipo_comprobante'],
        'emisor_cuit' => $modelo['emisor']['cuit'],
        'punto_venta' => $modelo['punto_venta'],
        'numero_comprobante' => 1,
        'fecha_comprobante' => $modelo['fecha_comprobante'],
        'concepto' => $modelo['concepto'],
        'fecha_servicio_desde' => $modelo['fecha_servicio_desde'],
        'fecha_servicio_hasta' => $modelo['fecha_servicio_hasta'],
        'fecha_vencimiento_pago' => $modelo['fecha_vencimiento_pago'],
        'receptor_tipo_documento' => $modelo['receptor']['tipo_documento'],
        'receptor_numero_documento' => $modelo['receptor']['numero_documento'],
        'receptor_condicion_iva' => $modelo['receptor']['condicion_iva_arca'],
        'moneda' => $modelo['moneda'],
        'cotizacion' => $modelo['cotizacion'],
        'importe_total' => $modelo['total_centavos'] / 100,
        'importe_neto' => $modelo['neto_centavos'] / 100,
        'importe_no_gravado' => $modelo['no_gravado_centavos'] / 100,
        'importe_exento' => $modelo['exento_centavos'] / 100,
        'importe_iva' => $modelo['iva_centavos'] / 100,
        'importe_tributos' => $modelo['tributos_centavos'] / 100,
        'datos_emisor' => json_encode($modelo['emisor'], JSON_THROW_ON_ERROR),
        'datos_receptor' => json_encode($modelo['receptor'], JSON_THROW_ON_ERROR),
        'detalle_comprobante' => json_encode($modelo['detalle'], JSON_THROW_ON_ERROR),
    ];
}

$conexionReglas = new ConexionReglasFacturaSimulada();
$facturaExento = array_replace($facturaLocal, [
    'id_tipo_comprobante' => 6,
    'letra' => 'B',
    'tipo_comprobante' => 'FACTURA B',
    'receptor_condicion_iva_id' => 5,
    'receptor_condicion_iva' => 'Exento',
]);
$modeloExento = $preparar->invoke(null, $conexionReglas, $facturaExento, ['concepto_arca' => 1]);
comprobarExportacion($modeloExento['iva_centavos'] === 2100 && $modeloExento['total_centavos'] === 12100, 'Se quitó IVA por la condición del comprador exento.');
$facturaMono = array_replace($facturaLocal, ['receptor_condicion_iva_id' => 6, 'receptor_condicion_iva' => 'Responsable Monotributo']);
$modeloMono = $preparar->invoke(null, $conexionReglas, $facturaMono, ['concepto_arca' => 1]);
comprobarExportacion($modeloMono['receptor']['condicion_iva_arca'] === 6 && $modeloMono['detalle']['leyenda_monotributo'] !== '', 'Se rechazó A a monotributista o se omitió su leyenda.');
$facturaEmisorExento = array_replace($facturaLocal, ['id_tipo_comprobante' => 11, 'letra' => 'C', 'tipo_comprobante' => 'FACTURA C', 'emisor_condicion_iva_id' => 5, 'emisor_condicion_iva' => 'Exento']);
$modeloEmisorExento = $preparar->invoke(null, $conexionReglas, $facturaEmisorExento, ['concepto_arca' => 1]);
comprobarExportacion($modeloEmisorExento['iva_centavos'] === 0 && $modeloEmisorExento['total_centavos'] === 10000, 'El emisor exento no pudo emitir C.');

$conexionReglas->conRegimen = true;
rechazarExportacion(static function () use ($preparar, $conexionReglas, $facturaLocal) {
    $preparar->invoke(null, $conexionReglas, $facturaLocal, ['concepto_arca' => 1]);
});
$conexionReglas->conRegimen = false;
rechazarExportacion(static function () use ($preparar, $conexionReglas, $facturaLocal) {
    $preparar->invoke(null, $conexionReglas, array_replace($facturaLocal, ['total' => 131]), ['concepto_arca' => 1]);
});

$entradaNota = ['concepto_arca' => 1, 'comprobantes_asociados' => [12], 'comprobante_origen' => 12, 'fce_anulacion' => 'N'];
$conexionReglas->origen = registroModeloSimulado($modeloLocal);
$notaLocal = array_replace($facturaLocal, ['id_tipo_comprobante' => 3, 'tipo_comprobante' => 'NOTA DE CREDITO A']);
$modeloNotaLocal = $preparar->invoke(null, $conexionReglas, $notaLocal, $entradaNota);
comprobarExportacion($modeloNotaLocal['es_nota'] && $modeloNotaLocal['total_centavos'] === 12100, 'La nota A no conserva el cálculo fiscal.');

$datosNotaE = $normalizados;
$datosNotaE['fecha_pago'] = '';
$datosNotaE['permiso_existente'] = '';
$conexionReglas->origen = registroModeloSimulado($modelo);
$notaE = array_replace($factura, ['id_tipo_comprobante' => 21, 'tipo_comprobante' => 'NOTA DE CREDITO E', 'datos_exportacion' => json_encode($datosNotaE, JSON_THROW_ON_ERROR)]);
$modeloNotaE = $preparar->invoke(null, $conexionReglas, $notaE, $entradaNota);
$registroNotaE = registroModeloSimulado($modeloNotaE);
$solicitudNotaE = FacturacionExportacionARCA::payload($registroNotaE, 2, 200);
$cuitAsociado = $modeloNotaE['emisor']['cuit'];
comprobarExportacion((string)$solicitudNotaE['Cmps_asoc']['Cmp_asoc'][0]['Cbte_cuit'] === (string)$cuitAsociado, 'Falta el CUIT del comprobante asociado.');
$pedidoAnterior = $solicitudNotaE;
unset($pedidoAnterior['Cmps_asoc']['Cmp_asoc'][0]['Cbte_cuit']);
$intentoAnterior = array_replace($registroNotaE, ['numero_comprobante' => 2, 'solicitud_arca' => json_encode($pedidoAnterior), 'emisor_cuit' => $cuitAsociado]);
$pedidoRecuperado = (new ReflectionMethod(FacturacionARCA::class, 'solicitudDelIntento'))->invoke(null, $intentoAnterior);
comprobarExportacion($pedidoRecuperado == $solicitudNotaE, 'El reintento no recuperó el CUIT del asociado.');
comprobarExportacion($solicitudNotaE['Cbte_Tipo'] === 21 && $solicitudNotaE['Cmps_asoc']['Cmp_asoc'][0]['Cbte_tipo'] === 19, 'La nota E no se asocia a la factura E.');
comprobarExportacion(!isset($solicitudNotaE['Fecha_pago']) && $solicitudNotaE['Permiso_existente'] === '', 'La nota E informa campos exclusivos de factura.');

$modeloOrigenFce = $modeloLocal;
$modeloOrigenFce['tipo_comprobante'] = 201;
$conexionReglas->origen = registroModeloSimulado($modeloOrigenFce);
$notaFce = array_replace($facturaLocal, ['id_tipo_comprobante' => 203, 'tipo_comprobante' => 'NOTA DE CREDITO ELECTRONICA MIPYME A']);
$modeloNotaFce = $preparar->invoke(null, $conexionReglas, $notaFce, $entradaNota);
$registroNotaFce = registroModeloSimulado($modeloNotaFce);
$construirSolicitud = new ReflectionMethod(FacturacionARCA::class, 'payload');
$solicitudNotaFce = $construirSolicitud->invoke(null, $conexionReglas, $registroNotaFce, 2);
comprobarExportacion($solicitudNotaFce['Opcionales'] === [['Id' => 22, 'Valor' => 'N']], 'La nota FCE no informa exclusivamente su código de anulación.');
comprobarExportacion(!isset($solicitudNotaFce['FchVtoPago']), 'La nota FCE de ajuste informa un vencimiento no permitido.');

comprobarExportacion(FacturacionARCA::condicionIvaArca(100, 'Monotributista Social') === 13, 'El mapeo depende de que el ID local coincida con ARCA.');
comprobarExportacion(FacturacionARCA::condicionIvaArca(4, 'No responsable') === null, 'Se inventó un mapeo para una condición histórica ambigua.');
FacturacionARCA::validarIdentificacionConsumidor(5, 99, 9999999.99, 1);
rechazarExportacion(static function () {
    FacturacionARCA::validarIdentificacionConsumidor(5, 99, 10000000, 1);
});
rechazarExportacion(static function () {
    FacturacionARCA::validarIdentificacionConsumidor(5, 99, 10000, 1000);
});
FacturacionARCA::validarIdentificacionConsumidor(5, 96, 10000000, 1);

$datosBorrador = FacturacionARCA::datosServicioFactura(['concepto_arca' => '2', 'fecha_servicio_desde' => '2026-11-01']);
comprobarExportacion($datosBorrador['fecha_servicio_desde'] === '2026-11-01' && $datosBorrador['fecha_servicio_hasta'] === null, 'El borrador exige completar un período para conservarlo.');
rechazarExportacion(static function () {
    FacturacionARCA::datosServicioFactura(['fecha_servicio_desde' => ['2026-11-01']]);
});
rechazarExportacion(static function () {
    FacturacionARCA::validarTipoServicioPunto(1, 'WSFEX');
});
rechazarExportacion(static function () {
    FacturacionARCA::validarTipoServicioPunto(1, 'CAEA');
});

FacturacionARCA::exigirFacturaEditable($conexionReglas, 1);
$conexionReglas->estado['estado_arca'] = 'autorizado';
rechazarExportacion(static function () use ($conexionReglas) {
    FacturacionARCA::exigirFacturaEditable($conexionReglas, 1);
});
$conexionReglas->estado['estado_arca'] = 'rechazado';
rechazarExportacion(static function () use ($conexionReglas) {
    FacturacionARCA::exigirFacturaEditable($conexionReglas, 1);
});
$conexionReglas->estado['estado_arca'] = null;
$_SESSION['user']['permisos'] = [339];
$_SESSION['csrf_factura_arca'] = str_repeat('a', 64);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['csrf_token'] = str_repeat('a', 64);
FacturacionARCA::prepararEdicionFacturaVenta($conexionReglas, 1);
comprobarExportacion($conexionReglas->inTransaction(), 'La edición no bloquea la factura dentro de una transacción.');
$conexionReglas->commit();
$_POST['csrf_token'] = 'incorrecto';
rechazarExportacion(static function () use ($conexionReglas) {
    FacturacionARCA::prepararEdicionFacturaVenta($conexionReglas, 1);
});
comprobarExportacion(!$conexionReglas->inTransaction(), 'Se inició una edición con un token inválido.');

$facturaRetencion = array_replace($facturaLocal, ['id_tipo_comprobante' => 51, 'modalidad_factura_a' => 'retencion']);
$modeloRetencion = $preparar->invoke(null, $conexionReglas, $facturaRetencion, ['concepto_arca' => 1]);
comprobarExportacion($modeloRetencion['letra'] === 'A' && $modeloRetencion['detalle']['leyenda_factura_a'] !== '', 'El código 51 no se interpreta como A con leyenda.');
rechazarExportacion(static function () use ($preparar, $conexionReglas, $facturaLocal) {
    $preparar->invoke(null, $conexionReglas, array_replace($facturaLocal, ['modalidad_factura_a' => 'retencion']), ['concepto_arca' => 1]);
});
$facturaCbu = array_replace($facturaLocal, ['modalidad_factura_a' => 'cbu', 'emisor_cbu' => str_repeat('1', 22)]);
$modeloCbu = $preparar->invoke(null, $conexionReglas, $facturaCbu, ['concepto_arca' => 1]);
comprobarExportacion($modeloCbu['emisor']['cbu'] === $facturaCbu['emisor_cbu'], 'La modalidad A no reutiliza el CBU del emisor.');

$conexionReglas->origen = registroModeloSimulado($modeloLocal);
$notaConMaestrosModificados = array_replace($notaLocal, [
    'receptor_razon_social' => 'Nombre nuevo del cliente',
    'receptor_cuit' => '00000000000',
    'receptor_condicion_iva' => 'Exento',
    'emisor_condicion_iva' => 'Exento',
    'moneda' => 'Pesos',
    'cotizacion' => 1,
]);
$modeloNotaCongelada = $preparar->invoke(null, $conexionReglas, $notaConMaestrosModificados, $entradaNota);
foreach (['razon_social', 'numero_documento', 'tipo_documento', 'domicilio', 'condicion_iva_arca'] as $campoOriginal) {
    comprobarExportacion($modeloNotaCongelada['receptor'][$campoOriginal] === $modeloLocal['receptor'][$campoOriginal], 'La nota toma los datos actuales del cliente en vez de los datos fiscales originales.');
}
comprobarExportacion($modeloNotaCongelada['moneda'] === $modeloLocal['moneda'] && $modeloNotaCongelada['cotizacion'] === $modeloLocal['cotizacion'], 'La nota cambia la moneda o la cotización del original.');

$conexionReglas->origen = registroModeloSimulado($modeloOrigenFce);
$modeloAnulacionFce = $preparar->invoke(null, $conexionReglas, $notaFce, array_replace($entradaNota, ['fce_anulacion' => 'S']));
comprobarExportacion($modeloAnulacionFce['detalle']['fce']['anulacion'] === 'S', 'No se admite anular una FCE rechazada por el comprador con nota de crédito.');
rechazarExportacion(static function () use ($preparar, $conexionReglas, $notaFce, $entradaNota) {
    $preparar->invoke(null, $conexionReglas, array_replace($notaFce, ['id_tipo_comprobante' => 202]), array_replace($entradaNota, ['fce_anulacion' => 'S']));
});

$clienteCatalogo = new ClienteExportacionSimulado();
$adaptadorCatalogo = new FacturacionExportacionARCA($clienteCatalogo, '20351290340');
$clienteCatalogo->servicio->respuestasPorMetodo['FEXGetPARAM_PtoVenta'] = [
    'FEXResultGet' => ['ClsFEXResponse_PtoVenta' => [null, ['Pve_Nro' => 2, 'Pve_Bloqueado' => 'N', 'Pve_FchBaja' => '0000-00-00']]],
];
$puntosWsfex = $adaptadorCatalogo->puntosVenta();
comprobarExportacion(count($puntosWsfex) === 1 && $puntosWsfex[0]['emision_tipo'] === 'WSFEX' && $puntosWsfex[0]['fecha_baja'] === '', 'No se normalizan los puntos del servicio de exportación.');
$clienteCatalogo->servicio->respuestasPorMetodo['FEXCheck_Permiso'] = ['FEXResultGet' => ['Status' => 'OK']];
$permisosPrueba = [['numero' => '26001EC01000001A', 'pais' => 212]];
$adaptadorCatalogo->comprobarPermisos($permisosPrueba);
comprobarExportacion($clienteCatalogo->servicio->ultimaSolicitud['ID_Permiso'] === $permisosPrueba[0]['numero'], 'La comprobación del permiso no envía el número indicado.');
$clienteCatalogo->servicio->respuestasPorMetodo['FEXCheck_Permiso'] = ['FEXResultGet' => ['Status' => 'NO']];
rechazarExportacion(static function () use ($adaptadorCatalogo, $permisosPrueba) {
    $adaptadorCatalogo->comprobarPermisos($permisosPrueba);
});

$_SESSION['user']['permisos'] = [];
$_POST['csrf_token'] = str_repeat('a', 64);
rechazarExportacion(static function () use ($conexionReglas) {
    FacturacionARCA::prepararEdicionFacturaVenta($conexionReglas, 1);
});

$percepcionPrueba = [
    'id' => 1, 'id_regimen' => 20, 'codigo' => 'ARBA', 'articulo' => '2',
    'regimen_text' => 'Percepción IIBB Buenos Aires', 'anulado' => 0, 'signo_vta' => 1,
    'habilitado_bejerman' => 1, 'tipo_regimen_bejerman' => 2, 'computo_venta_bejerman' => 2,
    'codigo_tributo_arca' => 2, 'monto' => 3, 'base_imponible' => 100, 'porcentaje' => 3,
];
comprobarExportacion(clasificarTipoRegimenFacturacion(['regimen' => 'Texto anterior de retención', 'tipo_regimen_bejerman' => 2]) === 'PERCEPCION', 'La clasificación por texto reemplaza el tipo importado de Bejerman.');
comprobarExportacion(clasificarTipoRegimenFacturacion(['regimen' => 'Percepción por nombre', 'tipo_regimen_bejerman' => 3]) === 'OTRO', 'Se interpretó un tipo Bejerman no reconocido por el texto del régimen.');
$regimenImportado = array_replace($percepcionPrueba, ['clase_impuesto_bejerman' => 3, 'codigo_tributo_arca' => null]);
comprobarExportacion(FacturacionExportacionARCA::identificacionFiscalDesdeCuenta(['cuit' => '  TAX-12345  ']) === 'TAX-12345', 'La identificación extranjera no proviene de la cuenta o fue modificada.');
foreach ([null, '', '0000', [], str_repeat('A', 51)] as $identificacionInvalida) {
    rechazarExportacion(static function () use ($identificacionInvalida) {
        FacturacionExportacionARCA::identificacionFiscalDesdeCuenta(['cuit' => $identificacionInvalida]);
    });
}
comprobarExportacion(FacturacionARCA::sugerirTratamientoTributoArca($regimenImportado) === 2
    && $regimenImportado['codigo_tributo_arca'] === null, 'La sugerencia provincial se confundió con una confirmación guardada.');
foreach ([['tipo_regimen_bejerman' => 1, 'codigo_esperado' => 0], ['computo_venta_bejerman' => 1, 'codigo_esperado' => 0],
    ['clase_impuesto_bejerman' => 5, 'codigo_esperado' => null], ['tipo_regimen_bejerman' => 3, 'codigo_esperado' => null],
    ['computo_venta_bejerman' => 3, 'codigo_esperado' => null]] as $casoSugerencia) {
    comprobarExportacion(FacturacionARCA::sugerirTratamientoTributoArca(array_replace($regimenImportado, $casoSugerencia)) === $casoSugerencia['codigo_esperado'], 'Se sugirió un tratamiento incompatible con los datos importados.');
}
$datosBejerman = FacturacionARCA::datosBejermanRegimen(array_replace($regimenImportado, ['habilitado_bejerman' => 0, 'signo_cpr' => 2]));
comprobarExportacion($datosBejerman['Clase de impuesto'] === 'Ingresos Brutos'
    && $datosBejerman['Habilitado en Bejerman'] === 'No' && $datosBejerman['Signo en compras'] === 'Resta', 'La descripción compartida omitió datos importados o incluyó sus códigos.');
comprobarExportacion(FacturacionARCA::datosBejermanRegimen([])['Habilitado en Bejerman'] === 'Sin importar'
    && FacturacionARCA::datosBejermanRegimen(['tipo_regimen_bejerman' => 3])['Tipo de régimen'] === 'Sin interpretar', 'Se interpretaron datos ausentes o códigos desconocidos de Bejerman.');
$conexionReglas->regimenes = [$percepcionPrueba];
$modeloConTributo = $preparar->invoke(null, $conexionReglas, array_replace($facturaLocal, ['total' => 124]), ['concepto_arca' => 1]);
comprobarExportacion($modeloConTributo['tributos_centavos'] === 300 && $modeloConTributo['total_centavos'] === 12400, 'Se omitió la percepción del total fiscal.');
$solicitudConTributo = $construirSolicitud->invoke(null, $conexionReglas, registroModeloSimulado($modeloConTributo), 2);
comprobarExportacion($solicitudConTributo['ImpTrib'] === 3.0 && $solicitudConTributo['Tributos'][0]['Id'] === 2
    && (float)$solicitudConTributo['Tributos'][0]['BaseImp'] === 100.0, 'La solicitud no conserva el tributo, su base y su importe.');
$compararFilas = new ReflectionMethod(FacturacionARCA::class, 'coincidenFilas');
$tributoConsultado = (object)$solicitudConTributo['Tributos'][0];
$tributoConsultado->BaseImp = '100.00';
$tributoConsultado->Importe = '3.00';
$camposTributo = ['Id', 'Desc', 'BaseImp', 'Alic', 'Importe'];
comprobarExportacion($compararFilas->invoke(null, [$tributoConsultado], $solicitudConTributo['Tributos'], $camposTributo), 'La conciliación no reconoce los mismos importes con distinto formato decimal.');
$tributoConsultado->Alic = 4;
comprobarExportacion(!$compararFilas->invoke(null, [$tributoConsultado], $solicitudConTributo['Tributos'], $camposTributo), 'La conciliación aceptó una percepción con otra alícuota.');
foreach ([['codigo_tributo_arca' => null], ['codigo_tributo_arca' => 0], ['habilitado_bejerman' => 0],
    ['tipo_regimen_bejerman' => 1], ['computo_venta_bejerman' => 1], ['monto' => -3],
    ['porcentaje' => 4], ['porcentaje' => 3.001]] as $cambioInvalido) {
    rechazarExportacion(static function () use ($percepcionPrueba, $cambioInvalido) {
        FacturacionARCA::prepararTributosFactura([array_replace($percepcionPrueba, $cambioInvalido)], false);
    });
}
rechazarExportacion(static function () use ($percepcionPrueba) {
    FacturacionARCA::prepararTributosFactura([$percepcionPrueba], true);
});
$conexionReglas->regimenes = [];
$conexionReglas->origen = registroModeloSimulado($modeloConTributo);
rechazarExportacion(static function () use ($preparar, $conexionReglas, $notaLocal, $entradaNota) {
    $preparar->invoke(null, $conexionReglas, $notaLocal, $entradaNota);
});

echo "OK: IVA, clases fiscales, notas A/E/FCE, documentos, borradores, tributos, coherencia de totales y bloqueo de edición. Sin SQL real ni emisiones.\n";
