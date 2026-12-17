<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/funciones.php';
require_once __DIR__ . '/FacturacionARCA.php';

if (empty($_SESSION['user']['id'])) {
    header('Location: index.php');
    exit;
}
if (empty(tienePermiso(337))) {
    http_response_code(403);
    exit('No tiene permiso para crear notas de crédito/débito.');
}

$idFacturaOrigen = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$idFacturaOrigen || $idFacturaOrigen < 1) {
    http_response_code(400);
    exit('Factura de origen inválida.');
}
$tipoNota = $_GET['tipo'] ?? '';
if (!is_string($tipoNota)) {
    $tipoNota = '';
}
if (!in_array($tipoNota, ['credito', 'debito'], true)) {
    http_response_code(400);
    exit('Tipo de nota inválido.');
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$qOrigen = $pdo->prepare(
    "SELECT fv.id, fv.id_tipo_comprobante AS tipo_factura,
            fv.id_letra_comprobante, fv.id_proyecto, fv.numero AS numero_local,
            fv.id_cuenta_destino, fv.id_empresa, fv.actividad_arca_id,
            fv.id_condicion_pago, fv.id_moneda, fv.cotizacion, fv.id_estado,
            fv.pagada, fv.exportada, ca.id AS id_comprobante_arca,
            ca.homologacion, ca.emisor_cuit, ca.punto_venta,
            ca.tipo_comprobante, ca.numero_comprobante, ca.estado AS estado_arca,
            ca.receptor_numero_documento, ca.receptor_tipo_documento,
            ca.receptor_condicion_iva, ca.concepto, ca.detalle_comprobante, ca.fecha_servicio_desde,
            ca.fecha_servicio_hasta, ca.fecha_vencimiento_pago,
            ca.moneda, ca.cotizacion AS cotizacion_arca, ca.datos_emisor, ca.datos_receptor, ca.importe_total, ca.fecha_comprobante,
            c.nombre AS cliente, c.razon_social AS razon_social_cliente,
            c.cuit AS cuit_cliente, c.direccion AS direccion_cliente
     FROM facturas_venta fv
     INNER JOIN comprobantes_arca ca ON ca.id_factura_venta = fv.id
     INNER JOIN cuentas c ON c.id = fv.id_cuenta_destino
     WHERE fv.id = ? LIMIT 1"
);
$qOrigen->execute([$idFacturaOrigen]);
$origen = $qOrigen->fetch(PDO::FETCH_ASSOC);
$letrasPorTipo = FacturacionARCA::tiposFacturaVenta();
if (!$origen || $origen['estado_arca'] !== 'autorizado'
    || (int)$origen['id_estado'] !== 3
    || !isset($letrasPorTipo[(int)$origen['tipo_comprobante']])) {
    Database::disconnect();
    http_response_code(422);
    exit('La nota requiere una factura definitiva y autorizada de un tipo implementado.');
}
$letra = $letrasPorTipo[(int)$origen['tipo_comprobante']];
$datosTipoOrigen = FacturacionARCA::datosTipoComprobante((int)$origen['tipo_comprobante']);
$esExportacion = $datosTipoOrigen['exportacion'];
$esFce = $datosTipoOrigen['fce'];
$codigoNota = $datosTipoOrigen[$tipoNota];
$codigosNota = [$letra => ['debito' => $datosTipoOrigen['debito'], 'credito' => $datosTipoOrigen['credito']]];
$snapshotOrigen = json_decode((string)$origen['detalle_comprobante'], true, 512, JSON_THROW_ON_ERROR);
$datosEmisorOrigen = json_decode((string)$origen['datos_emisor'], true, 512, JSON_THROW_ON_ERROR);
$datosReceptorOrigen = json_decode((string)$origen['datos_receptor'], true, 512, JSON_THROW_ON_ERROR);
if (!is_array($datosEmisorOrigen) || !is_array($datosReceptorOrigen)) {
    throw new RuntimeException('Los datos fiscales de la factura de origen no son válidos.');
}
$datosNotaPost = [];
if (is_array($_POST['datos_nota'] ?? null)) {
    $datosNotaPost = $_POST['datos_nota'];
}
$datosExportacionNota = $snapshotOrigen['exportacion'] ?? [];
if ($esExportacion) {
    $datosExportacionNota['fecha_pago'] = '';
    $datosExportacionNota['permiso_existente'] = '';
}
$unidadesOrigen = [];
foreach ($snapshotOrigen['items'] ?? [] as $itemOrigen) {
    $unidadOrigen = $itemOrigen['unidad_medida_exportacion'] ?? $datosExportacionNota['unidad'] ?? null;
    if ($unidadOrigen !== null) {
        $unidadesOrigen[(int)$unidadOrigen] = (int)$unidadOrigen;
    }
}
$idLetraNota = derivarIdLetraComprobante($pdo, $codigoNota);
$tiposEmitibles = FacturacionARCA::tiposComprobanteEmitibles();
$nombreNota = $tiposEmitibles[$codigoNota];
$opcionesAnulacionFce = ['N' => 'No: es un ajuste de la factura'];
if ($tipoNota === 'credito') {
    $opcionesAnulacionFce['S'] = 'Sí: corresponde anular la factura';
}

$qTipos = $pdo->prepare(
    'SELECT codigo, descripcion FROM arca_tipos_comprobante WHERE codigo IN (?, ?, ?)'
);
$qTipos->execute([$codigosNota[$letra]['debito'], $codigosNota[$letra]['credito'], (int)$origen['tipo_comprobante']]);
$tiposEncontrados = $qTipos->fetchAll(PDO::FETCH_KEY_PAIR);
if (!isset($tiposEncontrados[$codigoNota])) {
    Database::disconnect();
    http_response_code(422);
    exit('El catálogo ARCA no tiene configurado el tipo de nota correspondiente a esta letra.');
}

function cargarComprobantesAsociablesNota(PDO $pdo, array $origen, int $tipoFactura): array {
    $q = $pdo->prepare(
        "SELECT ca.id, ca.tipo_comprobante, ca.punto_venta, ca.numero_comprobante,
                ca.fecha_comprobante, ca.datos_emisor, ca.datos_receptor, fv.numero AS numero_local, c.nombre AS cliente
         FROM comprobantes_arca ca
         INNER JOIN facturas_venta fv ON fv.id = ca.id_factura_venta
         INNER JOIN cuentas c ON c.id = fv.id_cuenta_destino
         WHERE ca.estado = 'autorizado' AND ca.homologacion = ?
           AND ca.emisor_cuit = ? AND ca.receptor_numero_documento = ?
           AND ca.tipo_comprobante = ? AND ca.id <> ? AND fv.id_cuenta_destino = ?
         ORDER BY ca.fecha_comprobante DESC, ca.id DESC"
    );
    $q->execute([
        (int)$origen['homologacion'],
        $origen['emisor_cuit'],
        $origen['receptor_numero_documento'],
        $tipoFactura,
        (int)$origen['id_comprobante_arca'],
        (int)$origen['id_cuenta_destino'],
    ]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

$tipoFacturaOrigen = (int)$origen['tipo_comprobante'];

if (($_GET['ajax'] ?? '') === 'comprobantes_asociables') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        echo json_encode(cargarComprobantesAsociablesNota($pdo, $origen, (int)$tipoFacturaOrigen), JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'No se pudieron buscar los comprobantes asociados.']);
    }
    Database::disconnect();
    exit;
}

$csrfToken = (string)($_SESSION['csrf_factura_arca'] ?? '');
if ($csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['csrf_factura_arca'] = $csrfToken;
}
$claveOperacion = (string)($_SESSION['nota_fv_clave_actual'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/D', $claveOperacion)) {
    $claveOperacion = bin2hex(random_bytes(16));
    $_SESSION['nota_fv_clave_actual'] = $claveOperacion;
}
$error = '';
$incluirOtrosComprobantes = $_SERVER['REQUEST_METHOD'] === 'POST'
    && !$esFce && !empty($_POST['incluir_otros_comprobantes']);
$asociables = [];
if ($incluirOtrosComprobantes) {
    $asociables = cargarComprobantesAsociablesNota($pdo, $origen, (int)$tipoFacturaOrigen);
}
$asociableIds = array_merge(
    [(int)$origen['id_comprobante_arca']],
    array_map(static fn(array $row): int => (int)$row['id'], $asociables)
);
$selectedAssociatedIds = [(int)$origen['id_comprobante_arca']];
if ($incluirOtrosComprobantes && is_array($_POST['comprobantes_asociados'] ?? null)) {
    $selectedAssociatedIds = array_values(array_unique(array_map('intval', $_POST['comprobantes_asociados'])));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token'])) {
            throw new RuntimeException('La sesión expiró. Vuelva a abrir la nota e intente nuevamente.');
        }
        foreach (['clave_operacion', 'id_factura_origen', 'tipo_nota', 'fecha_emitida'] as $campoNota) {
            if (!is_scalar($_POST[$campoNota] ?? null)) {
                throw new RuntimeException('Los datos de cabecera de la nota no son válidos.');
            }
        }
        $postedOperationKey = (string)$_POST['clave_operacion'];
        $operacionesProcesadas = (array)($_SESSION['nota_fv_operaciones'] ?? []);
        if (preg_match('/^[a-f0-9]{32}$/D', $postedOperationKey)
            && !empty($operacionesProcesadas[$postedOperationKey])) {
            header('Location: verFacturaVenta.php?id=' . (int)$operacionesProcesadas[$postedOperationKey], true, 303);
            exit;
        }
        if (!hash_equals($claveOperacion, $postedOperationKey)) {
            throw new RuntimeException('La clave de operación no coincide. Recargue la página antes de emitir.');
        }
        if ((int)($_POST['id_factura_origen'] ?? 0) !== $idFacturaOrigen
            || (string)($_POST['tipo_nota'] ?? '') !== $tipoNota) {
            throw new RuntimeException('La factura de origen o el tipo de nota no coinciden con el formulario.');
        }
        if (!FacturacionARCA::habilitada()) {
            throw new RuntimeException('La emisión ARCA está deshabilitada.');
        }

        $asociados = [(int)$origen['id_comprobante_arca']];
        if ($incluirOtrosComprobantes) {
            $asociados = $selectedAssociatedIds;
        }
        if (!in_array((int)$origen['id_comprobante_arca'], $asociados, true)) {
            throw new RuntimeException('La factura seleccionada debe permanecer asociada a la nota.');
        }
        foreach ($asociados as $idAsociado) {
            if (!in_array($idAsociado, $asociableIds, true)) {
                throw new RuntimeException('Solo se pueden asociar facturas autorizadas de la misma letra y CUIT receptor.');
            }
        }

        $descripciones = (array)($_POST['detalle_descripcion'] ?? []);
        $conceptos = (array)($_POST['detalle_concepto'] ?? []);
        $cantidades = (array)($_POST['detalle_cantidad'] ?? []);
        $precios = (array)($_POST['detalle_precio'] ?? []);
        $lineas = [];
        $neto = 0.0;
        $ivaTotal = 0.0;
        $basesPorTasa = [];
        $qConcepto = $pdo->prepare(
            'SELECT cc.id, cc.descripcion, ti.tasa AS tasa
             FROM conceptos_contables cc LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva
             WHERE cc.id = ?'
        );
        foreach ($descripciones as $i => $descripcion) {
            if (!is_string($descripcion) || !is_scalar($conceptos[$i] ?? '')
                || !is_scalar($cantidades[$i] ?? '') || !is_scalar($precios[$i] ?? '')) {
                throw new RuntimeException('Uno de los renglones de la nota contiene datos inválidos.');
            }
            $descripcion = trim($descripcion);
            $idConcepto = filter_var($conceptos[$i] ?? null, FILTER_VALIDATE_INT);
            $cantidad = filter_var($cantidades[$i] ?? null, FILTER_VALIDATE_FLOAT);
            $precio = filter_var($precios[$i] ?? null, FILTER_VALIDATE_FLOAT);
            if ($descripcion === '' && $idConcepto === false && $cantidad === false && $precio === false) {
                continue;
            }
            if ($descripcion === '' || !$idConcepto || $cantidad === false || $cantidad <= 0
                || $precio === false || $precio < 0 || (!$esExportacion && $precio == 0)) {
                throw new RuntimeException('Complete descripción, concepto, cantidad y precio positivo en cada renglón.');
            }
            $qConcepto->execute([(int)$idConcepto]);
            $concepto = $qConcepto->fetch(PDO::FETCH_ASSOC);
            if (!$concepto) {
                throw new RuntimeException('Uno de los conceptos contables seleccionados ya no existe.');
            }
            $subtotal = round($cantidad * $precio, 2);
            if (!in_array($letra, ['C', 'E'], true) && $concepto['tasa'] === null) {
                throw new RuntimeException('El concepto contable no tiene una alícuota de IVA asignada.');
            }
            $tasa = (float)$concepto['tasa'];
            if (!in_array($letra, ['C', 'E'], true) && $tasa <= 0) {
                throw new RuntimeException(mensajeAlicuotaCeroPendiente());
            }
            if (in_array($letra, ['C', 'E'], true)) {
                $tasa = 0;
            }
            $unidad = null;
            if ($esExportacion) {
                $unidadesRecibidas = $_POST['detalle_unidad'] ?? [];
                if (!is_array($unidadesRecibidas)) {
                    throw new RuntimeException('Las unidades de la nota no son validas.');
                }
                $unidad = FacturacionExportacionARCA::validarUnidadItem($unidadesRecibidas[$i] ?? null);
            }
            $lineas[] = [
                'descripcion' => $descripcion,
                'id_concepto' => (int)$concepto['id'],
                'cantidad' => $cantidad,
                'precio' => $precio,
                'subtotal' => $subtotal,
                'tasa' => $tasa,
                'unidad' => $unidad,
            ];
            if ($tasa > 0) {
                $key = number_format($tasa, 4, '.', '');
                $basesPorTasa[$key] = ($basesPorTasa[$key] ?? 0) + (int)round($subtotal * 100);
            }
            $neto += $subtotal;
        }
        if (!$lineas) {
            throw new RuntimeException('Agregue al menos un renglón con importe propio para la nota.');
        }
        foreach ($basesPorTasa as $tasa => $baseCentavos) {
            $ivaTotal += round($baseCentavos * (float)$tasa / 100) / 100;
        }
        $neto = round($neto, 2);
        $ivaTotal = round($ivaTotal, 2);
        $fecha = trim((string)($_POST['fecha_emitida'] ?? ''));
        $fechaObj = DateTime::createFromFormat('!Y-m-d', $fecha);
        if (!$fechaObj || $fechaObj->format('Y-m-d') !== $fecha || $fecha > date('Y-m-d')) {
            throw new RuntimeException('Ingrese una fecha válida, no futura, para la nota.');
        }

        $arcaInput = [
            'concepto_arca' => (int)$origen['concepto'],
            'fecha_servicio_desde' => $origen['fecha_servicio_desde'],
            'fecha_servicio_hasta' => $origen['fecha_servicio_hasta'],
            'fecha_vencimiento_pago' => $fecha,
            'comprobantes_asociados' => $asociados,
            'comprobante_origen' => (int)$origen['id_comprobante_arca'],
            'fce_anulacion' => $_POST['fce_anulacion'] ?? null,
            'datos_nota' => $_POST['datos_nota'] ?? [],
        ];

        $pdo->beginTransaction();
        $qInsert = $pdo->prepare(
            'INSERT INTO facturas_venta
             (id_tipo_comprobante, id_letra_comprobante, id_proyecto, numero,
              id_cuenta_destino, id_empresa, actividad_arca_id, fecha_emitida, fecha_enviada,
              id_condicion_pago, subtotal_gravado, subtotal_no_gravado, otros, iva, total,
              id_moneda, cotizacion, observaciones, leyenda_impositiva, remito_punto_venta,
              remito_numero, id_usuario, id_estado, exportada)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, 3, 0)'
        );
        $qInsert->execute([
            $codigoNota,
            $idLetraNota,
            (int)$origen['id_proyecto'],
            str_pad((string)$origen['punto_venta'], 4, '0', STR_PAD_LEFT) . '-00000000',
            (int)$origen['id_cuenta_destino'],
            (int)$origen['id_empresa'],
            $origen['actividad_arca_id'],
            $fecha,
            $fecha,
            (int)$origen['id_condicion_pago'],
            $neto,
            $ivaTotal,
            $neto + $ivaTotal,
            (int)$origen['id_moneda'],
            (float)$origen['cotizacion'],
            'Nota relacionada a comprobante ARCA ' . str_pad((string)$origen['punto_venta'], 5, '0', STR_PAD_LEFT)
                . '-' . str_pad((string)$origen['numero_comprobante'], 8, '0', STR_PAD_LEFT),
            '',
            (int)$_SESSION['user']['id'],
        ]);
        $idNota = (int)$pdo->lastInsertId();
        if ($esExportacion) {
            $guardarExportacion = $pdo->prepare('UPDATE facturas_venta SET datos_exportacion = ? WHERE id = ?');
            $guardarExportacion->execute([json_encode($datosExportacionNota, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $idNota]);
        }

        $qDetalle = $pdo->prepare(
            'INSERT INTO facturas_venta_detalle
             (id_factura_venta, id_concepto_contable, descripcion, ncm, cantidad, precio, subtotal, porcentaje_descuento)
             VALUES (?, ?, ?, NULL, ?, ?, ?, 0)'
        );
        foreach ($lineas as $linea) {
            $qDetalle->execute([
                $idNota,
                $linea['id_concepto'],
                $linea['descripcion'],
                $linea['cantidad'],
                $linea['precio'],
                $linea['subtotal'],
            ]);
            if ($esExportacion) {
                $guardarUnidad = $pdo->prepare('UPDATE facturas_venta_detalle SET unidad_medida_exportacion = ? WHERE id = ?');
                $guardarUnidad->execute([$linea['unidad'], (int)$pdo->lastInsertId()]);
            }
        }

        $qConditions = $pdo->prepare(
            'SELECT id_forma_pago FROM facturas_venta_condiciones_pago WHERE id_factura_venta = ?'
        );
        $qConditions->execute([$idFacturaOrigen]);
        $conditionIds = $qConditions->fetchAll(PDO::FETCH_COLUMN);
        if ($conditionIds) {
            $qInsertCondition = $pdo->prepare(
                'INSERT INTO facturas_venta_condiciones_pago (id_factura_venta, id_forma_pago) VALUES (?, ?)'
            );
            foreach ($conditionIds as $conditionId) {
                $qInsertCondition->execute([$idNota, (int)$conditionId]);
            }
        }

        FacturacionARCA::recalcularFacturaVenta($pdo, $idNota);
        FacturacionARCA::validarFactura($pdo, $idNota, $arcaInput);
        $qLog = $pdo->prepare(
            "INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link)
             VALUES (NOW(), ?, ?, 'Facturas de Venta', ?)"
        );
        $qLog->execute([
            (int)$_SESSION['user']['id'],
            $nombreNota . ' creada para factura ID #' . $idFacturaOrigen,
            'verFacturaVenta.php?id=' . $idNota,
        ]);
        $pdo->commit();
        $_SESSION['nota_fv_operaciones'][$claveOperacion] = $idNota;
        $_SESSION['nota_fv_clave_actual'] = bin2hex(random_bytes(16));
        Database::disconnect();

        try {
            $pdo = Database::connect();
            $resultado = FacturacionARCA::emitir($pdo, $idNota, $claveOperacion, $arcaInput);
            $tipoMensaje = 'warning';
            if ($resultado['estado'] === 'autorizado') {
                $tipoMensaje = 'success';
            }
            $_SESSION['factura_arca_mensaje'] = [
                'tipo' => $tipoMensaje,
                'texto' => $resultado['mensaje'],
            ];
        } catch (Throwable $e) {
            $_SESSION['factura_arca_mensaje'] = ['tipo' => 'danger', 'texto' => $e->getMessage()];
        } finally {
            Database::disconnect();
        }
        header('Location: verFacturaVenta.php?id=' . $idNota, true, 303);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}

$qConceptos = $pdo->query('SELECT id, codigo, descripcion FROM conceptos_contables ORDER BY descripcion');
$conceptosContables = $qConceptos->fetchAll(PDO::FETCH_ASSOC);
$conceptosPorCodigo = [];
foreach ($conceptosContables as $conceptoContable) {
    $conceptosPorCodigo[(string)$conceptoContable['codigo']] = (int)$conceptoContable['id'];
}
$lineasIniciales = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ((array)($_POST['detalle_descripcion'] ?? []) as $indice => $descripcion) {
        if (!is_scalar($descripcion)) {
            $descripcion = '';
        }
        $lineasIniciales[] = [
            'descripcion' => (string)$descripcion,
            'concepto' => $_POST['detalle_concepto'][$indice] ?? '',
            'cantidad' => $_POST['detalle_cantidad'][$indice] ?? '',
            'precio' => $_POST['detalle_precio'][$indice] ?? '',
            'unidad' => $_POST['detalle_unidad'][$indice] ?? '',
        ];
    }
} else {
    foreach ($snapshotOrigen['items'] ?? [] as $itemOrigen) {
        $cantidadOrigen = (float)($itemOrigen['cantidad'] ?? 0);
        $precioOrigen = 0;
        if ($cantidadOrigen > 0) {
            $precioOrigen = round((float)$itemOrigen['total_item'] / $cantidadOrigen, 6);
        }
        $lineasIniciales[] = [
            'descripcion' => (string)($itemOrigen['descripcion'] ?? ''),
            'concepto' => $conceptosPorCodigo[(string)($itemOrigen['codigo'] ?? '')] ?? '',
            'cantidad' => $cantidadOrigen,
            'precio' => $precioOrigen,
            'unidad' => $itemOrigen['unidad_medida_exportacion'] ?? $datosExportacionNota['unidad'] ?? '',
        ];
    }
}

Database::disconnect();
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <?php include('head_forms.php'); ?>
  <style>
    .nota-lineas input, .nota-lineas select {
      min-width: 90px;
    }
    .nota-lineas .descripcion {
      min-width: 220px;
    }
  </style>
</head>
<body>
<div class="page-wrapper">
  <?php include('header.php'); ?>
  <div class="page-body-wrapper">
    <?php include('menu.php'); ?>
    <div class="page-body">
      <?php $ubicacion = $nombreNota . ' — ' . $origen['numero_local']; include_once('head_page.php'); ?>
      <div class="container-fluid">
        <?php if ($error !== ''): ?><div class="alert alert-danger"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
        <form method="post" class="card" id="formNotaVenta">
            <div class="card-header">
              <h5>Crear <?=escaparHtml($nombreNota)?></h5>
            </div>
          <div class="card-body">
            <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8')?>">
            <input type="hidden" name="clave_operacion" value="<?=htmlspecialchars($claveOperacion, ENT_QUOTES, 'UTF-8')?>">
            <input type="hidden" name="id_factura_origen" value="<?=$idFacturaOrigen?>">
            <input type="hidden" name="tipo_nota" value="<?=htmlspecialchars($tipoNota, ENT_QUOTES, 'UTF-8')?>">
            <div class="alert alert-info">
              Se conservarán la letra <?=$letra?> y el punto de venta <?=str_pad((string)$origen['punto_venta'], 5, '0', STR_PAD_LEFT)?> de la factura seleccionada. La nota tendrá sus propios importes.
            </div>
            <div class="form-row">
              <div class="form-group col-md-6">
                <span class="col-form-label">Factura de origen</span>
                <p class="form-control-plaintext"><?=escaparHtml((string)$origen['numero_local'])?></p>
              </div>
              <div class="form-group col-md-6">
                <span class="col-form-label">Receptor</span>
                <p class="form-control-plaintext"><?=escaparHtml((string)$origen['razon_social_cliente'])?></p>
              </div>
              <div class="form-group col-md-6">
                <label for="fechaNota">Fecha de emisión(*)</label>
                <input id="fechaNota" class="form-control" type="date" name="fecha_emitida" required value="<?=escaparHtml((string)($_POST['fecha_emitida'] ?? date('Y-m-d')))?>" min="<?=escaparHtml((string)$origen['fecha_comprobante'])?>" max="<?=date('Y-m-d')?>">
              </div><?php
              if ($esFce) { ?>
                <div class="form-group col-md-6">
                  <label for="fceAnulacion">¿La factura fue rechazada por el comprador?(*)</label>
                  <select id="fceAnulacion" name="fce_anulacion" class="form-control" required>
                    <option value="">Seleccione...</option><?php
                    foreach ($opcionesAnulacionFce as $valorAnulacion => $textoAnulacion) { ?>
                      <option value="<?=$valorAnulacion?>"<?php
                        if (($_POST['fce_anulacion'] ?? '') === $valorAnulacion) { ?> selected<?php
                        } ?>><?=escaparHtml($textoAnulacion)?></option><?php
                    } ?>
                  </select>
                </div><?php
              } ?>
            </div>

            <h6>Comprobantes asociados</h6>
            <p class="text-muted mb-2">La factura de origen se asociará siempre.<?php
              if (!$esFce) { ?> La búsqueda de otras facturas es opcional.<?php
              } ?></p>
            <div class="alert alert-light py-2">
              Factura de origen: <strong><?=escaparHtml((string)$origen['numero_local'])?></strong>
              — <?=escaparHtml($nombreNota)?>
            </div>
            <div class="custom-control custom-checkbox mb-3"<?php
              if ($esFce) { ?> hidden<?php
              } ?>>
              <input class="custom-control-input" type="checkbox" id="incluirOtrosComprobantes" name="incluir_otros_comprobantes" value="1"<?php
                if ($incluirOtrosComprobantes) { ?> checked<?php
                } ?>>
              <label class="custom-control-label" for="incluirOtrosComprobantes">Agregar otros comprobantes autorizados asociados</label>
            </div>
            <div id="comprobantesAsociablesContainer" class="table-responsive mb-4<?php
              if (!$incluirOtrosComprobantes) { ?> d-none<?php
              } ?>" data-loaded="<?=(int)$incluirOtrosComprobantes?>">
              <div id="comprobantesAsociablesEstado" class="text-muted mb-2" role="status"></div>
              <table class="table table-sm table-bordered">
                <thead><tr><th>Asociar</th><th>Factura</th><th>Tipo</th><th>Punto de venta / N.º ARCA</th><th>Fecha</th></tr></thead>
                <tbody id="comprobantesAsociablesBody"><?php
                  foreach ($asociables as $asociable) { ?>
                    <tr>
                      <td class="text-center">
                        <label class="sr-only" for="asociar_<?=(int)$asociable['id']?>">Asociar factura <?=escaparHtml((string)$asociable['numero_local'])?></label>
                        <input id="asociar_<?=(int)$asociable['id']?>" type="checkbox" name="comprobantes_asociados[]" value="<?=(int)$asociable['id']?>"<?php
                          if (in_array((int)$asociable['id'], $selectedAssociatedIds, true)) { ?> checked<?php
                          } ?>>
                      </td>
                      <td><?=escaparHtml((string)$asociable['numero_local'])?></td>
                      <td><?=escaparHtml($tiposEmitibles[(int)$asociable['tipo_comprobante']] ?? 'Factura')?></td>
                      <td><?=str_pad((string)(int)$asociable['punto_venta'], 5, '0', STR_PAD_LEFT)?> / <?=str_pad((string)(int)$asociable['numero_comprobante'], 8, '0', STR_PAD_LEFT)?></td>
                      <td><?php
                        if (!empty($asociable['fecha_comprobante'])) { ?>
                          <?=date('d/m/Y', strtotime($asociable['fecha_comprobante']))?><?php
                        } else { ?>
                          —<?php
                        } ?>
                      </td>
                    </tr><?php
                  }
                  if ($incluirOtrosComprobantes && !$asociables) { ?>
                    <tr class="js-sin-comprobantes">
                      <td colspan="5" class="text-muted">No se encontraron otras facturas autorizadas de la misma letra y CUIT receptor.</td>
                    </tr><?php
                  } ?>
                </tbody>
              </table>
            </div>
            <?php // La factura de origen se envía siempre, aunque no se busquen comprobantes adicionales. ?>
            <input type="hidden" name="comprobantes_asociados[]" value="<?=(int)$origen['id_comprobante_arca']?>">

            <div id="datosDiferentesNota" class="d-none mb-4">
              <h6>Datos de las facturas asociadas</h6>
              <div class="form-row" id="camposDiferentesNota"></div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-2">
              <h6 class="mb-0">Renglones de la nota</h6>
              <button type="button" class="btn btn-sm btn-outline-primary" id="agregarLinea">Agregar renglón</button>
            </div><?php
            if ($esExportacion) { ?>
              <p id="estadoUnidadesNota" class="text-muted" role="status"></p><?php
            } ?>
            <div class="table-responsive">
              <table class="table table-sm table-bordered nota-lineas" id="tablaLineas">
                <thead>
                  <tr>
                    <th>Descripción</th>
                    <th>Concepto</th>
                    <th>Cantidad</th>
                    <th>Precio unitario</th><?php
                    if ($esExportacion) { ?>
                      <th>Unidad para facturar</th><?php
                    } ?>
                    <th></th>
                  </tr>
                </thead>
                <tbody></tbody>
              </table>
            </div>
          </div>
          <div class="card-footer">
            <button type="submit" class="btn btn-primary">Guardar y emitir en ARCA</button>
            <a href="listarFacturasVenta.php" class="btn btn-light">Cancelar</a>
          </div>
        </form>
      </div>
    </div>
    <?php include('footer.php'); ?>
  </div>
</div>
<template id="plantillaLinea">
  <tr>
    <td>
      <label class="sr-only" data-etiqueta="descripcion">Descripción</label>
      <input class="form-control descripcion" name="detalle_descripcion[]" maxlength="255" data-campo="descripcion" required>
    </td>
    <td>
      <label class="sr-only" data-etiqueta="concepto">Concepto</label>
      <select class="form-control" name="detalle_concepto[]" data-campo="concepto" required>
        <option value="">Seleccione...</option><?php
        foreach ($conceptosContables as $concepto) { ?>
          <option value="<?=(int)$concepto['id']?>"><?=escaparHtml($concepto['codigo'] . ' — ' . $concepto['descripcion'])?></option><?php
        } ?>
      </select>
    </td>
    <td>
      <label class="sr-only" data-etiqueta="cantidad">Cantidad</label>
      <input class="form-control" type="number" name="detalle_cantidad[]" min="0.000001" step="0.000001" data-campo="cantidad" required>
    </td>
    <td>
      <label class="sr-only" data-etiqueta="precio">Precio unitario</label>
      <input class="form-control" type="number" name="detalle_precio[]" min="0" step="0.000001" data-campo="precio" required>
    </td><?php
    if ($esExportacion) { ?>
      <td>
        <label class="sr-only" data-etiqueta="unidad">Unidad para facturar</label>
        <select class="form-control" name="detalle_unidad[]" data-campo="unidad" required>
          <option value="">Seleccione...</option><?php
          foreach ($unidadesOrigen as $unidadOrigen) { ?>
            <option value="<?=$unidadOrigen?>">Código <?=$unidadOrigen?></option><?php
          } ?>
        </select>
      </td><?php
    } ?>
    <td>
      <button type="button" class="btn btn-sm btn-outline-danger quitar-linea" title="Quitar renglón" aria-label="Quitar renglón">
        <i class="fa fa-trash" aria-hidden="true"></i>
      </button>
    </td>
  </tr>
</template>
<template id="plantillaDatoNota">
  <div class="form-group col-md-6">
    <label></label>
    <input type="text" class="form-control">
    <div class="variantes-campo mt-2">
      <small>Valores encontrados</small>
      <ul class="mb-0"></ul>
    </div>
  </div>
</template>
<script src="assets/js/jquery-3.2.1.min.js"></script>
<script src="assets/js/bootstrap/popper.min.js"></script>
<script src="assets/js/bootstrap/bootstrap.js"></script>
<script src="assets/js/icons/feather-icon/feather.min.js"></script>
<script src="assets/js/icons/feather-icon/feather-icon.js"></script>
<script src="assets/js/sidebar-menu.js"></script>
<script src="assets/js/config.js"></script>
<script src="assets/js/chat-menu.js"></script>
<script src="assets/js/tooltip-init.js"></script>
<script src="assets/js/script.js"></script>
<script>
  $(function() {
    const $incluirOtros = $('#incluirOtrosComprobantes');
    const $comprobantesContainer = $('#comprobantesAsociablesContainer');
    const $comprobantesBody = $('#comprobantesAsociablesBody');
    const $comprobantesEstado = $('#comprobantesAsociablesEstado');
    const tiposFactura = <?=json_encode(FacturacionARCA::tiposComprobanteEmitibles(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    const camposDatosNota = <?=json_encode(camposEditablesNotaVenta(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    const datosOrigenNota = <?=json_encode(['emisor' => $datosEmisorOrigen, 'receptor' => $datosReceptorOrigen], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)?>;
    let comprobantesDatosNota = <?=json_encode($asociables, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)?>;
    const valoresNota = <?=json_encode($datosNotaPost, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_FORCE_OBJECT | JSON_INVALID_UTF8_SUBSTITUTE)?>;

    function actualizarDatosNota() {
      $('#camposDiferentesNota input').each(function() {
        const parte = $(this).data('parte');
        const campo = $(this).data('campo');
        if (!valoresNota[parte] || typeof valoresNota[parte] !== 'object') {
          valoresNota[parte] = {};
        }
        valoresNota[parte][campo] = this.value;
      });
      const seleccionados = new Set($comprobantesBody.find('input[name="comprobantes_asociados[]"]:checked').map(function() {
        return String(this.value);
      }).get());
      const comprobantes = [datosOrigenNota];
      comprobantesDatosNota.forEach(function(comprobante) {
        if (!seleccionados.has(String(comprobante.id))) {
          return;
        }
        try {
          comprobantes.push({ emisor: JSON.parse(comprobante.datos_emisor), receptor: JSON.parse(comprobante.datos_receptor) });
        } catch (error) {
          $comprobantesEstado.text('No se pudieron leer los datos fiscales de una factura asociada.');
        }
      });
      const $contenedor = $('#camposDiferentesNota').empty();
      Object.keys(camposDatosNota).forEach(function(parte) {
        Object.keys(camposDatosNota[parte]).forEach(function(campo) {
          const valores = Array.from(new Set(comprobantes.map(function(comprobante) {
            return String((comprobante[parte] || {})[campo] || '');
          })));
          if (valores.length < 2) {
            return;
          }
          const $bloque = $($('#plantillaDatoNota')[0].content.cloneNode(true));
          const id = 'dato_nota_' + parte + '_' + campo;
          const $input = $bloque.find('input');
          $bloque.find('label').attr('for', id).text(camposDatosNota[parte][campo]);
          $input.attr({ id: id, name: 'datos_nota[' + parte + '][' + campo + ']' }).data({ parte: parte, campo: campo });
          if (campo === 'fecha_inicio_actividades') {
            $input.attr('type', 'date');
          }
          let valorInicial = valores[0];
          if (valoresNota[parte] && typeof valoresNota[parte][campo] === 'string') {
            valorInicial = valoresNota[parte][campo];
          }
          $input.val(valorInicial);
          valores.forEach(function(valor) {
            let etiquetaValor = valor || 'Sin dato';
            if (campo === 'fecha_inicio_actividades' && /^\d{4}-\d{2}-\d{2}$/.test(valor)) {
              const fecha = valor.split('-');
              etiquetaValor = fecha[2] + '/' + fecha[1] + '/' + fecha[0];
            }
            const $boton = $('<button>', { type: 'button', class: 'btn btn-link btn-sm p-0 text-left', text: etiquetaValor });
            $boton.on('click', function() { $input.val(valor).trigger('change'); });
            $('<li>').append($boton).appendTo($bloque.find('ul'));
          });
          $contenedor.append($bloque);
        });
      });
      $('#datosDiferentesNota').toggleClass('d-none', !$contenedor.children().length);
    }

    function renderComprobantesAsociables(comprobantes) {
      comprobantesDatosNota = comprobantes;
      $comprobantesBody.empty();
      if (!comprobantes.length) {
        $('<tr>').append($('<td>', {
          colspan: 5,
          class: 'text-muted',
          text: 'No se encontraron otras facturas autorizadas de la misma letra y CUIT receptor.'
        })).appendTo($comprobantesBody);
        actualizarDatosNota();
        return;
      }

      comprobantes.forEach(function(comprobante) {
        const fechaRaw = String(comprobante.fecha_comprobante || '').substring(0, 10);
        const fechaPartes = fechaRaw.split('-');
        var fecha = '—';
        if (fechaPartes.length === 3) {
          fecha = fechaPartes[2] + '/' + fechaPartes[1] + '/' + fechaPartes[0];
        }
        const tipo = tiposFactura[Number(comprobante.tipo_comprobante)] || 'Factura';
        const puntoVenta = String(comprobante.punto_venta || '').padStart(5, '0');
        const numero = String(comprobante.numero_comprobante || '').padStart(8, '0');
        const $checkbox = $('<input>', {
          type: 'checkbox',
          id: 'asociar_' + Number(comprobante.id),
          name: 'comprobantes_asociados[]',
          value: Number(comprobante.id)
        });
        const $row = $('<tr>');
        const $etiqueta = $('<label>', {class: 'sr-only', for: $checkbox.attr('id'), text: 'Asociar factura ' + comprobante.numero_local});
        $('<td>', {class: 'text-center'}).append($etiqueta, $checkbox).appendTo($row);
        $('<td>').text(comprobante.numero_local || '').appendTo($row);
        $('<td>').text(tipo).appendTo($row);
        $('<td>').text(puntoVenta + ' / ' + numero).appendTo($row);
        $('<td>').text(fecha).appendTo($row);
        $row.appendTo($comprobantesBody);
      });
      actualizarDatosNota();
    }

    $comprobantesBody.on('change', 'input[name="comprobantes_asociados[]"]', actualizarDatosNota);
    actualizarDatosNota();

    $incluirOtros.on('change', function() {
      if (!this.checked) {
        $comprobantesContainer.addClass('d-none').attr('data-loaded', '0');
        $comprobantesBody.empty();
        $comprobantesEstado.text('');
        actualizarDatosNota();
        return;
      }

      $comprobantesContainer.removeClass('d-none');
      if ($comprobantesContainer.attr('data-loaded') === '1') {
        return;
      }

      $comprobantesEstado.text('Buscando comprobantes autorizados…');
      $.ajax({
        url: 'nuevaNotaFacturaVenta.php',
        method: 'GET',
        data: {
          id: <?=(int)$idFacturaOrigen?>,
          tipo: <?=json_encode($tipoNota)?>,
          ajax: 'comprobantes_asociables'
        },
        dataType: 'json'
      }).done(function(data) {
        if (!Array.isArray(data)) {
          $comprobantesEstado.text((data && data.error) || 'No se pudieron cargar los comprobantes.');
          return;
        }
        $comprobantesEstado.text('');
        renderComprobantesAsociables(data);
        $comprobantesContainer.attr('data-loaded', '1');
      }).fail(function(xhr) {
        const respuesta = xhr.responseJSON;
        $comprobantesEstado.text((respuesta && respuesta.error) || 'No se pudieron cargar los comprobantes. Intente nuevamente.');
      });
    });

    var indiceLinea = 0;
    function agregarLinea(datos) {
      var fila = document.importNode(document.getElementById('plantillaLinea').content, true);
      fila.querySelectorAll('[data-campo]').forEach(function(campo) {
        var nombre = campo.dataset.campo;
        campo.id = 'nota_linea_' + indiceLinea + '_' + nombre;
        fila.querySelector('[data-etiqueta="' + nombre + '"]').htmlFor = campo.id;
        if (datos && datos[nombre] !== undefined && datos[nombre] !== null) {
          campo.value = datos[nombre];
        }
      });
      document.querySelector('#tablaLineas tbody').appendChild(fila);
      indiceLinea++;
    }
    $('#agregarLinea').on('click', function() {
      agregarLinea({});
    });
    $(document).on('click', '.quitar-linea', function() {
      if ($('#tablaLineas tbody tr').length > 1) {
        $(this).closest('tr').remove();
      } else {
        $(this).closest('tr').find('input, select').val('');
      }
    });
    $('#formNotaVenta').on('submit', function() {
      $(this).find('button[type="submit"]').prop('disabled', true).text('Procesando…');
    });
    var lineasIniciales = <?=json_encode($lineasIniciales, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    lineasIniciales.forEach(agregarLinea);
    if (!lineasIniciales.length) {
      agregarLinea({});
    }
    if (document.getElementById('estadoUnidadesNota')) {
      var estadoUnidades = $('#estadoUnidadesNota');
      estadoUnidades.text('Cargando unidades para facturar…');
      $.ajax({
        url: 'consultarCatalogosExportacionARCA.php',
        method: 'POST',
        dataType: 'json',
        data: {
          id_empresa: <?=(int)$origen['id_empresa']?>,
          csrf_token: <?=json_encode($csrfToken)?>,
          actualizar: '0'
        }
      }).done(function(datos) {
        if (!datos.ok || !Array.isArray(datos.unidades)) {
          estadoUnidades.text(datos.error || 'No se pudieron cargar las unidades.');
          return;
        }
        var controlesUnidad = Array.from(document.querySelectorAll('#tablaLineas [data-campo="unidad"]'));
        controlesUnidad.push(document.getElementById('plantillaLinea').content.querySelector('[data-campo="unidad"]'));
        controlesUnidad.forEach(function(control) {
          var seleccion = control.value;
          control.replaceChildren(new Option('Seleccione...', ''));
          datos.unidades.forEach(function(unidad) {
            control.appendChild(new Option(unidad.descripcion, unidad.codigo));
          });
          control.value = seleccion;
        });
        estadoUnidades.text('');
      }).fail(function(xhr) {
        var mensaje = 'No se pudieron cargar las unidades. Se conservan las de la factura original.';
        if (xhr.responseJSON && xhr.responseJSON.error) {
          mensaje = xhr.responseJSON.error;
        }
        estadoUnidades.text(mensaje).removeClass('text-muted').addClass('text-warning');
      });
    }
  });
</script>
</body>
</html>
