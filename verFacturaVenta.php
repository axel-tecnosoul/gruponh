<?php
require("config.php");
if (empty($_SESSION['user'])) {
  header("Location: index.php");
  die("Redirecting to index.php");
}
require 'database.php';
require_once __DIR__ . '/FacturacionARCA.php';

$id = !empty($_GET['id']) ? (int)$_GET['id'] : null;
if (!$id) {
  header("Location: listarFacturasVenta.php");
  exit;
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sql = "SELECT fv.*, tc.descripcion AS tipo_comprobante, m.moneda AS moneda_text,
               cu.nombre AS cliente, e.empresa,
               CONCAT(s.nro_sitio, '-', s.nro_subsitio, '-', p.nro, ': ', p.nombre) AS proyecto
        FROM facturas_venta fv
        INNER JOIN arca_tipos_comprobante tc ON tc.codigo = IF(fv.id_tipo_comprobante >= 1001, fv.id_tipo_comprobante - 1000, fv.id_tipo_comprobante)
        INNER JOIN monedas m ON m.id = fv.id_moneda
        LEFT JOIN proyectos p ON p.id = fv.id_proyecto
        LEFT JOIN sitios s ON s.id = p.id_sitio
        LEFT JOIN cuentas cu ON cu.id = fv.id_cuenta_destino
        LEFT JOIN empresas e ON e.id = fv.id_empresa
        WHERE fv.id = ?";
$q = $pdo->prepare($sql);
$q->execute([$id]);
$data = $q->fetch(PDO::FETCH_ASSOC);

if (!$data) {
  Database::disconnect();
  header("Location: listarFacturasVenta.php");
  exit;
}

$estadoTexto = ($data['id_estado'] == 3) ? 'Definitivo' : 'Temporal';

$proyectoPrefijo = '';
if (!empty($data['proyecto']) && strpos($data['proyecto'], ':') !== false) {
  $proyectoPrefijo = substr($data['proyecto'], 0, strpos($data['proyecto'], ':'));
}

$qDet = $pdo->prepare("SELECT d.*, cc.descripcion AS concepto_text
    FROM facturas_venta_detalle d
    INNER JOIN conceptos_contables cc ON cc.id = d.id_concepto_contable
    WHERE d.id_factura_venta = ?");
$qDet->execute([$id]);
$detalles = $qDet->fetchAll(PDO::FETCH_ASSOC);

$detallesConImputaciones = [];
$hasMontoColsVer = false;
try {
  $colVer = $pdo->query("SHOW COLUMNS FROM facturas_venta_detalle_x_certificados_avance LIKE 'cantidad'")->fetch();
  $hasMontoColsVer = (bool)$colVer;
} catch (Exception $e) {
  $hasMontoColsVer = false;
}
foreach ($detalles as $det) {
  if ($hasMontoColsVer) {
    $qImp = $pdo->prepare("SELECT ca.id, ca.nro_certificado, ca.nro_revision, ca.monto_total, ca.fecha_emision,
            ca.aprobado_cliente, cm.revision, fvdxca.cantidad AS cant_imp, fvdxca.precio AS precio_imp
        FROM facturas_venta_detalle_x_certificados_avance fvdxca
        INNER JOIN certificados_avances_cabecera ca ON ca.id = fvdxca.id_certificado_avance
        INNER JOIN certificados_maestros cm ON cm.id = ca.id_certificado_maestro
        WHERE fvdxca.id_factura_venta_detalle = ?");
  } else {
    $qImp = $pdo->prepare("SELECT ca.id, ca.nro_certificado, ca.nro_revision, ca.monto_total, ca.fecha_emision,
            ca.aprobado_cliente, cm.revision
        FROM facturas_venta_detalle_x_certificados_avance fvdxca
        INNER JOIN certificados_avances_cabecera ca ON ca.id = fvdxca.id_certificado_avance
        INNER JOIN certificados_maestros cm ON cm.id = ca.id_certificado_maestro
        WHERE fvdxca.id_factura_venta_detalle = ?");
  }
  $qImp->execute([$det['id']]);
  $det['imputaciones'] = $qImp->fetchAll(PDO::FETCH_ASSOC);
  $detallesConImputaciones[] = $det;
}

$qRet = $pdo->prepare("SELECT r.*, COALESCE(r.regimen_text, r.codigo, r.articulo, '') AS regimen_text
    FROM facturas_venta_retenciones r
    WHERE r.id_factura_venta = ?");
$qRet->execute([$id]);
$retenciones = $qRet->fetchAll(PDO::FETCH_ASSOC);

$comprobanteARCA = null;
$facturaConflicto = null;
$conflictoLocal = false;
$comparacionDatos = null;
$errorComparacion = '';
if (FacturacionARCA::habilitada()) {
  $qArca = $pdo->prepare(
    "SELECT * FROM comprobantes_arca
     WHERE id_factura_venta = ? ORDER BY id DESC LIMIT 1"
  );
  $qArca->execute([$id]);
  $comprobanteARCA = $qArca->fetch(PDO::FETCH_ASSOC) ?: null;
  if ($comprobanteARCA && in_array($comprobanteARCA['estado'], ['pendiente', 'rechazado'], true)
      && empty($comprobanteARCA['numero_comprobante'])
      && strpos((string)$comprobanteARCA['ultimo_error'], 'Conflicto de numeración local para el comprobante propuesto ') === 0) {
    $solicitudConflicto = json_decode((string)$comprobanteARCA['solicitud_arca'], true);
    $numeroConflicto = 0;
    if (is_array($solicitudConflicto)) {
      $numeroConflicto = (int)($solicitudConflicto['CbteDesde'] ?? $solicitudConflicto['Cbte_nro'] ?? 0);
    }
    if ($numeroConflicto > 0) {
      $qConflicto = $pdo->prepare("SELECT id_factura_venta, estado FROM comprobantes_arca
        WHERE homologacion = ? AND emisor_cuit = ? AND punto_venta = ? AND tipo_comprobante = ?
          AND numero_comprobante = ? AND estado <> 'rechazado' AND id <> ? LIMIT 1");
      $qConflicto->execute([
        (int)$comprobanteARCA['homologacion'],
        $comprobanteARCA['emisor_cuit'],
        (int)$comprobanteARCA['punto_venta'],
        (int)$comprobanteARCA['tipo_comprobante'],
        $numeroConflicto,
        (int)$comprobanteARCA['id']
      ]);
      $facturaConflicto = $qConflicto->fetch(PDO::FETCH_ASSOC) ?: null;
    }
  }
  $conflictoLocal = $comprobanteARCA && $comprobanteARCA['estado'] === 'rechazado'
    && strpos((string)$comprobanteARCA['ultimo_error'], 'Conflicto de numeración local para el comprobante propuesto ') === 0;
  if ($comprobanteARCA && ($comprobanteARCA['estado'] === 'pendiente' || $conflictoLocal)
      && $comprobanteARCA['numero_comprobante'] === null && (int)$data['id_estado'] === 3) {
    try {
      $comparacionDatos = FacturacionARCA::comparacionPendiente($pdo, $id);
    } catch (Throwable $error) {
      $errorComparacion = $error->getMessage();
    }
  }
}

$numeroCabecera = 'Sin número asignado';
if ($comprobanteARCA && (int)$comprobanteARCA['numero_comprobante'] > 0) {
  $numeroCabecera = sprintf('%05d-%08d', $comprobanteARCA['punto_venta'], $comprobanteARCA['numero_comprobante']);
} elseif (!$comprobanteARCA && preg_match('/^(\d{1,5})-(\d{1,8})$/D', (string)$data['numero'], $partes) && (int)$partes[2] > 0) {
  $numeroCabecera = sprintf('%05d-%08d', $partes[1], $partes[2]);
}
$relacionados = [];
if ($comprobanteARCA) {
  $consulta = $pdo->prepare("SELECT ca.id_factura_venta, tc.descripcion, ca.punto_venta, ca.numero_comprobante,
      ca.fecha_comprobante, m.moneda, ca.importe_total
    FROM (
      SELECT id_comprobante_asociado AS relacionado FROM comprobantes_arca_asociados WHERE id_comprobante_arca = ?
      UNION
      SELECT id_comprobante_arca FROM comprobantes_arca_asociados WHERE id_comprobante_asociado = ?
    ) vinculos
    JOIN comprobantes_arca ca ON ca.id = vinculos.relacionado
    JOIN facturas_venta fv ON fv.id = ca.id_factura_venta
    JOIN monedas m ON m.id = fv.id_moneda
    JOIN arca_tipos_comprobante tc ON tc.codigo = ca.tipo_comprobante
    ORDER BY ca.fecha_comprobante, ca.id");
  $consulta->execute([$comprobanteARCA['id'], $comprobanteARCA['id']]);
  $relacionados = $consulta->fetchAll(PDO::FETCH_ASSOC);
}
Database::disconnect();

$puedeRecuperar = $comprobanteARCA && FacturacionARCA::permiteRecuperar($comprobanteARCA) && (tienePermiso(337) || tienePermiso(339));
$recuperacion = $_SESSION['recuperacion_arca'][$id] ?? [];
$revision = null;
if ($puedeRecuperar) {
  $revision = $recuperacion['revision'] ?? null;
}
$requiereComparacion = $comparacionDatos && ($comparacionDatos['cambios'] || $comparacionDatos['error_actual'] !== '');
$estadoFiscalTexto = '';
if ($comprobanteARCA) {
  $estadoFiscalTexto = ucfirst($comprobanteARCA['estado']);
  if (in_array($comprobanteARCA['estado'], ['incierto', 'enviando'], true)) {
    $estadoFiscalTexto = 'Pendiente de confirmación';
  } elseif ($facturaConflicto || ($comprobanteARCA['estado'] === 'pendiente' && !empty($comprobanteARCA['ultimo_error']))) {
    $estadoFiscalTexto = 'Error';
  }
}

function fmtV($val) {
  return number_format((float)$val, 2, ',', '.');
}
$mensajeARCA = $_SESSION['factura_arca_mensaje'] ?? null;
unset($_SESSION['factura_arca_mensaje']);
if (empty($_SESSION['csrf_factura_arca'])) {
  $_SESSION['csrf_factura_arca'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <?php include('head_forms.php');
  if ($puedeRecuperar || $relacionados) { ?>
    <link rel="stylesheet" href="assets/css/datatables.css"><?php
  } ?>
  <style>
    .accion-recuperacion:not([hidden]) {
      display: inline-block;
    }
  </style>
</head>
<body>
  <div class="page-wrapper">
    <?php include('header.php'); ?>
    <div class="page-body-wrapper">
      <?php include('menu.php'); ?>
      <div class="page-body">
        <?php $ubicacion = "Ver Factura de Venta";
        include_once("head_page.php"); ?>
        <div class="container-fluid">
          <div class="row">
            <div class="col-sm-12">
              <div class="card">
                <div class="card-header">
                  <h5>
                    <?=escaparHtml($data['tipo_comprobante'])?> · <?=escaparHtml($numeroCabecera)?><?php
                    if ($comprobanteARCA && $comprobanteARCA['estado'] === 'autorizado') { ?>
                      <a href="imprimirFacturaVentaARCA.php?id=<?=(int)$id?>" target="_blank" rel="noopener" title="Imprimir comprobante">
                        <img src="img/print.png" width="20" height="20" alt="Imprimir comprobante">
                      </a><?php
                    } ?>
                  </h5>
                </div>
                <div class="card-body">
                  <?php if ($mensajeARCA): ?>
                    <div class="alert alert-<?= htmlspecialchars($mensajeARCA['tipo'] ?? 'info') ?>">
                      <?= htmlspecialchars($mensajeARCA['texto'] ?? '') ?>
                    </div>
                  <?php endif; ?>
                  <?php if ($errorComparacion !== '') { ?>
                    <div class="alert alert-warning"><?=escaparHtml($errorComparacion)?></div><?php
                  } ?>

                  <h6 class="mb-3 font-weight-bold">Estado ARCA</h6>
                  <?php if ($comprobanteARCA): ?>
                    <div class="form-group row mt-1">
                      <label class="col-sm-2 font-weight-bold">Estado fiscal</label>
                      <div class="col-sm-4"><?=escaparHtml($estadoFiscalTexto)?>
                        (<?= !empty($comprobanteARCA['homologacion']) ? 'Homologación' : 'Producción' ?>)
                      </div>
                      <label class="col-sm-2 font-weight-bold">CAE</label>
                      <div class="col-sm-4"><?= htmlspecialchars($comprobanteARCA['cae'] ?: 'Sin CAE') ?></div>
                    </div>
                    <?php if (!empty($comprobanteARCA['fecha_vencimiento_cae'])): ?>
                      <div class="form-group row mt-1">
                        <label class="col-sm-2 font-weight-bold">Vencimiento CAE</label>
                        <div class="col-sm-4"><?= date('d/m/Y', strtotime($comprobanteARCA['fecha_vencimiento_cae'])) ?></div>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($comprobanteARCA['ultimo_error'])): ?>
                      <div class="alert alert-warning"><?= nl2br(htmlspecialchars($comprobanteARCA['ultimo_error'])) ?></div>
                    <?php endif; ?>
                  <?php else: ?>
                    <?php if (FacturacionARCA::habilitada()): ?>
                      <p class="text-muted">Todavía no hay un intento de emisión ARCA asociado a esta factura.</p>
                    <?php else: ?>
                      <p class="text-muted">La factura está guardada localmente. La comunicación con ARCA está deshabilitada.</p>
                    <?php endif; ?>
                  <?php endif; ?>

                  <h6 class="mb-3 font-weight-bold">Datos de la Factura</h6>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Empresa</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['empresa']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Cliente</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['cliente']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Proyecto</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['proyecto']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Tipo Comprobante</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['tipo_comprobante']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Número</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['numero']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Fecha Emitida</label>
                    <div class="col-sm-4"><?= date('d/m/Y', strtotime($data['fecha_emitida'])) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Moneda</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['moneda_text']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Cotización</label>
                    <div class="col-sm-4"><?= fmtV($data['cotizacion']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Estado</label>
                    <div class="col-sm-4"><?= $estadoTexto ?></div>
                    <label class="col-sm-2 font-weight-bold">Pagada</label>
                    <div class="col-sm-4"><?= $data['pagada'] ? 'Sí' : 'No' ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Exportada</label>
                    <div class="col-sm-4"><?= $data['exportada'] ? 'Sí' : 'No' ?></div>
                  </div>

                  <?php if (!empty($data['observaciones'])): ?>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Datos pie de factura</label>
                    <div class="col-sm-10"><?= nl2br(htmlspecialchars($data['observaciones'])) ?></div>
                  </div>
                  <?php endif; ?>
                  <?php if (!empty($data['leyenda_impositiva'])): ?>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Leyenda impositiva</label>
                    <div class="col-sm-10"><?= nl2br(htmlspecialchars($data['leyenda_impositiva'])) ?></div>
                  </div>
                  <?php endif; ?>
                  <?php if (!empty($data['remito_punto_venta']) && !empty($data['remito_numero'])): ?>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Remito R relacionado</label>
                    <div class="col-sm-10"><?= str_pad((string)$data['remito_punto_venta'], 4, '0', STR_PAD_LEFT) ?>-<?= str_pad((string)$data['remito_numero'], 8, '0', STR_PAD_LEFT) ?></div>
                  </div>
                  <?php endif; ?>
                  <?php if (in_array(codigoArcaDesdeTipo($data['id_tipo_comprobante']), [201, 206, 211], true)): ?>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Vencimiento FCE</label>
                    <div class="col-sm-4"><?= !empty($data['fce_fecha_vencimiento']) ? date('d/m/Y', strtotime($data['fce_fecha_vencimiento'])) : '—' ?></div>
                    <label class="col-sm-2 font-weight-bold">Transferencia</label>
                    <div class="col-sm-4"><?= ($data['fce_transferencia'] ?? '') === 'SCA' ? 'Sistema de Circulación Abierta' : (($data['fce_transferencia'] ?? '') === 'ADC' ? 'Agente de Depósito Colectivo' : '—') ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">CBU emisor</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['fce_cbu'] ?: '—') ?></div>
                    <label class="col-sm-2 font-weight-bold">Alias CBU</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['fce_alias_cbu'] ?: '—') ?></div>
                  </div>
                  <?php endif; ?>

                  <hr class="mt-4 mb-4">

                  <!-- DETALLE -->
                  <h6 class="mb-3 font-weight-bold">Detalle de Factura</h6>
                  <?php if (!empty($detallesConImputaciones)): ?>
                    <?php $sumaSubtotal = 0; ?>
                    <div class="table-responsive">
                      <table class="table table-sm table-bordered w-100" style="font-size:13px;background:#fff;">
                        <thead class="thead-light">
                          <tr>
                            <th>N.C.M.</th>
                            <th>#</th>
                            <th>Concepto</th>
                            <th>Descripción</th>
                            <th>Imputaciones</th>
                            <th class="text-right">Subtotal</th>
                          </tr>
                        </thead>
                        <tbody>
                          <?php foreach ($detallesConImputaciones as $i => $det): ?>
                            <?php
                              $subtotalDet = (float)$det['subtotal'];
                              $sumaSubtotal += $subtotalDet;
                              $impsHtml = '';
                              if (!empty($det['imputaciones'])) {
                                $impsHtml = '<table class="table table-sm table-borderless mb-0" style="font-size:12px;background:#fff;">';
                                $impsHtml .= '<thead><tr>';
                                $impsHtml .= '<th style="padding:0 2px;">Concepto</th>';
                                $impsHtml .= '<th style="text-align:right;padding:0 2px;">Cant.</th>';
                                $impsHtml .= '<th style="text-align:right;padding:0 2px;">Precio</th>';
                                $impsHtml .= '<th style="text-align:right;padding:0 2px;">Subtotal</th>';
                                $impsHtml .= '</tr></thead><tbody>';
                                foreach ($det['imputaciones'] as $imp) {
                                  $cantImp = isset($imp['cant_imp']) ? (float)$imp['cant_imp'] : 1;
                                  $precImp = isset($imp['precio_imp']) && (float)$imp['precio_imp'] > 0 ? (float)$imp['precio_imp'] : (float)$imp['monto_total'];
                                  if ($cantImp <= 0) { $cantImp = 1; }
                                  $subImp = round($cantImp * $precImp, 2);
                                  $impsHtml .= '<tr>';
                                  $impsHtml .= '<td style="padding:2px 4px;">' . htmlspecialchars(fmtCertificadoAvance($imp['nro_certificado'], $imp['nro_revision'])) . '</td>';
                                  $impsHtml .= '<td style="padding:2px 4px;text-align:right;">' . fmtV($cantImp) . '</td>';
                                  $impsHtml .= '<td style="padding:2px 4px;text-align:right;">' . htmlspecialchars($data['moneda_text']) . ' ' . fmtV($precImp) . '</td>';
                                  $impsHtml .= '<td style="padding:2px 4px;text-align:right;">' . htmlspecialchars($data['moneda_text']) . ' ' . fmtV($subImp) . '</td>';
                                  $impsHtml .= '</tr>';
                                }
                                $impsHtml .= '</tbody></table>';
                              }
                            ?>
                            <tr>
                              <td><?= htmlspecialchars($det['ncm'] ?? '') ?></td>
                              <td><?= $i + 1 ?></td>
                              <td><?= htmlspecialchars($det['concepto_text']) ?></td>
                              <td><?= $proyectoPrefijo ? htmlspecialchars($proyectoPrefijo) . ' ' : '' ?><?= htmlspecialchars($det['descripcion'] ?? '') ?></td>
                              <td><?= $impsHtml ?></td>
                              <td class="text-right"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($subtotalDet) ?></td>
                            </tr>
                          <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  <?php else: ?>
                    <p class="text-muted">Sin ítems de detalle.</p>
                  <?php endif; ?>

                  <?php if ($relacionados) { ?>
                    <h6 class="mb-3 font-weight-bold">Comprobantes relacionados</h6>
                    <div class="table-responsive">
                      <table id="tablaRelacionados" class="table table-sm table-bordered w-100" style="font-size:13px;background:#fff;">
                        <thead class="thead-light">
                          <tr>
                            <th>Fecha</th>
                            <th>Tipo de comprobante</th>
                            <th>Número</th>
                            <th class="text-right">Total</th>
                            <th class="text-center">Ver</th>
                          </tr>
                        </thead>
                        <tbody><?php
                          foreach ($relacionados as $relacionado) { ?>
                            <tr>
                              <td><?=date('d/m/Y', strtotime($relacionado['fecha_comprobante']))?></td>
                              <td><?=escaparHtml($relacionado['descripcion'])?></td>
                              <td><?php
                                if ((int)$relacionado['numero_comprobante'] > 0) { ?>
                                  <?=sprintf('%05d-%08d', $relacionado['punto_venta'], $relacionado['numero_comprobante'])?><?php
                                } else { ?>
                                  Sin número asignado<?php
                                } ?>
                              </td>
                              <td class="text-right"><?=escaparHtml($relacionado['moneda'])?> <?=fmtV($relacionado['importe_total'])?></td>
                              <td class="text-center">
                                <a href="verFacturaVenta.php?id=<?=(int)$relacionado['id_factura_venta']?>" title="Ver comprobante">
                                  <img src="img/eye.png" width="24" height="15" alt="Ver comprobante">
                                </a>
                              </td>
                            </tr><?php
                          } ?>
                        </tbody>
                      </table>
                    </div><?php
                  } ?>

                  <hr class="mt-4 mb-4">

                  <!-- PERCEPCIONES -->
                  <h6 class="mb-3 font-weight-bold">Percepciones</h6>
                  <?php if (!empty($retenciones)): ?>
                    <div class="table-responsive">
                          <table class="table table-sm table-bordered mb-0 w-100" style="font-size:13px;background:#fff;">
                        <thead class="thead-light">
                          <tr>
                            <th>#</th>
                            <th>Régimen</th>
                            <th class="text-right">Base imponible</th>
                            <th class="text-right">%</th>
                            <th class="text-right">Monto</th>
                          </tr>
                        </thead>
                        <tbody>
                          <?php foreach ($retenciones as $i => $ret): ?>
                            <?php
                              $porc = (float)$ret['porcentaje'];
                              $base = $porc > 0 ? round((float)$ret['monto'] / ($porc / 100), 2) : (float)$ret['monto'];
                            ?>
                            <tr>
                              <td><?= $i + 1 ?></td>
                              <td><?= htmlspecialchars($ret['regimen_text']) ?></td>
                              <td class="text-right"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($base) ?></td>
                              <td class="text-right"><?= fmtV($porc) ?>%</td>
                              <td class="text-right"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($ret['monto']) ?></td>
                            </tr>
                          <?php endforeach; ?>
                        </tbody>
                      </table>
                    </div>
                  <?php else: ?>
                    <p class="text-muted">Sin retenciones.</p>
                  <?php endif; ?>

                  <hr class="mt-4 mb-4">

                  <!-- RESUMEN FINANCIERO -->
                  <h6 class="mb-3 font-weight-bold">Resumen Financiero</h6>
                  <div class="form-group row mt-1">
                    <label class="col-sm-3 font-weight-bold">Subtotal</label>
                    <div class="col-sm-3"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($data['subtotal_no_gravado']) ?></div>
                    <label class="col-sm-3 font-weight-bold">Percepciones</label>
                    <div class="col-sm-3"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($data['otros']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-3 font-weight-bold">IVA</label>
                    <div class="col-sm-3"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($data['iva']) ?></div>
                    <label class="col-sm-3 font-weight-bold text-success">TOTAL</label>
                    <div class="col-sm-3 text-success font-weight-bold"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmtV($data['total']) ?></div>
                  </div>

                </div>
                <div class="card-footer">
                  <div class="col-sm-12 text-center">
                    <?php if ($puedeRecuperar) { ?>
                      <form method="post" action="conciliarFacturaVentaARCA.php" class="accion-recuperacion" id="consultaSegura" <?php if (($recuperacion['accion'] ?? '') === 'reintentar') { ?>hidden<?php } ?>>
                        <input type="hidden" name="id_factura" value="<?=$id?>">
                        <input type="hidden" name="csrf_token" value="<?=escaparHtml($_SESSION['csrf_factura_arca'])?>">
                        <button type="submit" class="btn btn-warning" title="Consultar el número y emitir con el siguiente si pertenece a otra operación">Consultar y recuperar</button>
                      </form>
                        <form method="post" action="reintentarFacturaVentaARCA.php" class="accion-recuperacion" id="reintentoSeguro" <?php if (($recuperacion['accion'] ?? '') !== 'reintentar') { ?>hidden<?php } ?>>
                          <input type="hidden" name="id_factura" value="<?=$id?>">
                          <input type="hidden" name="csrf_token" value="<?=escaparHtml($_SESSION['csrf_factura_arca'])?>">
                          <button type="submit" class="btn btn-primary">Reintentar con el mismo número</button>
                        </form>
                        <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#modalResolverCAE" id="compararRecuperacion" <?php if (!$revision) { ?>hidden<?php } ?>>Comparar facturas</button><?php
                    } elseif ($comprobanteARCA && ($comprobanteARCA['estado'] === 'pendiente' || $conflictoLocal) && (int)$data['id_estado'] === 3) { ?>
                      <?php if ($facturaConflicto) { ?>
                        <a href="verFacturaVenta.php?id=<?=(int)$facturaConflicto['id_factura_venta']?>" class="btn btn-warning">Ver factura con número reservado</a><?php
                      } ?>
                      <?php if ($requiereComparacion) { ?>
                        <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#modalCompararDatos">Revisar datos y continuar</button><?php
                      } elseif ($comparacionDatos) { ?>
                        <form method="post" action="emitirFacturaVentaARCA.php" class="d-inline">
                          <input type="hidden" name="id_factura" value="<?=$id?>">
                          <input type="hidden" name="clave_operacion" value="<?=escaparHtml($comprobanteARCA['clave_operacion'])?>">
                          <input type="hidden" name="csrf_token" value="<?=escaparHtml($_SESSION['csrf_factura_arca'])?>">
                          <input type="hidden" name="eleccion_datos" value="guardados">
                          <input type="hidden" name="huella_datos" value="<?=escaparHtml($comparacionDatos['huella'])?>">
                          <button type="submit" class="btn btn-primary">Continuar emisión ARCA</button>
                        </form><?php
                      }
                    } elseif ((int)$data['id_estado'] === 3 && (!$comprobanteARCA || $comprobanteARCA['estado'] !== 'autorizado')) { ?>
                      <p class="text-muted mb-0">El PDF estará disponible cuando ARCA autorice el comprobante.</p>
                    <?php } ?>
                    <?php if ($data['id_estado'] != 3 && $data['pagada'] != 1 && $data['exportada'] != 1): ?>
                      <a href="nuevaFacturaVenta.php?id=<?= $id ?>" class="btn btn-primary">Modificar</a>
                    <?php endif; ?>
                    <a href="listarFacturasVenta.php" class="btn btn-light">Volver</a>
                  </div>
                </div>

              </div>
            </div>
          </div>
        </div>
      </div>
      <?php include("footer.php"); ?>
    </div>
  </div>

  <?php if ($requiereComparacion) { ?>
    <div class="modal fade" id="modalCompararDatos" tabindex="-1" role="dialog" aria-labelledby="tituloCompararDatos" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="tituloCompararDatos">Cambios en los datos de la factura</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span aria-hidden="true">×</span></button>
          </div>
          <form method="post" action="emitirFacturaVentaARCA.php">
            <div class="modal-body">
              <?php if ($comparacionDatos['error_actual'] !== '') { ?>
                <div class="alert alert-warning">No se pudieron validar los datos actuales: <?=escaparHtml($comparacionDatos['error_actual'])?></div><?php
              }
              if ($comparacionDatos['cambios']) { ?>
              <div class="table-responsive">
                <table class="table">
                  <thead>
                    <tr>
                      <th>Dato</th>
                      <th>Valor anterior</th>
                      <th>Valor actual</th>
                    </tr>
                  </thead>
                  <tbody><?php
                    foreach ($comparacionDatos['cambios'] as $cambio) { ?>
                      <tr>
                        <td><?=escaparHtml($cambio['campo'])?></td>
                        <td><?=escaparHtml($cambio['anterior'])?></td>
                        <td><?=escaparHtml($cambio['actual'])?></td>
                      </tr><?php
                    } ?>
                  </tbody>
                </table>
              </div><?php
              } ?>
              <input type="hidden" name="id_factura" value="<?=$id?>">
              <input type="hidden" name="clave_operacion" value="<?=escaparHtml($comprobanteARCA['clave_operacion'])?>">
              <input type="hidden" name="csrf_token" value="<?=escaparHtml($_SESSION['csrf_factura_arca'])?>">
              <input type="hidden" name="huella_datos" value="<?=escaparHtml($comparacionDatos['huella'])?>">
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-light" data-dismiss="modal">Cancelar</button>
              <button type="submit" name="eleccion_datos" value="guardados" class="btn btn-secondary">Continuar con anteriores</button>
              <?php if ($comparacionDatos['error_actual'] === '') { ?>
                <button type="submit" name="eleccion_datos" value="actuales" class="btn btn-primary">Continuar con actuales</button><?php
              } ?>
            </div>
          </form>
        </div>
      </div>
    </div><?php
  } ?>
  <?php if ($puedeRecuperar) { ?>
    <div id="confirmarRecuperacion" data-backdrop="static" data-keyboard="false" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="tituloConfirmarRecuperacion">
      <div class="modal-dialog"><div class="modal-content">
        <div class="modal-header"><h5 id="tituloConfirmarRecuperacion">Confirmar operación</h5></div>
        <div class="modal-body"></div>
        <div class="modal-footer">
          <button class="btn btn-light" data-dismiss="modal">Cancelar</button>
          <button class="btn btn-primary" id="aceptarRecuperacion">Continuar</button>
        </div>
      </div></div>
    </div><?php
  }
  if ($revision) {
    include __DIR__ . '/compararIntentosFacturaVenta.php';
  } ?>
  <script src="assets/js/jquery-3.2.1.min.js"></script>
  <script src="assets/js/bootstrap/popper.min.js"></script>
  <script src="assets/js/bootstrap/bootstrap.js"></script><?php
  if ($puedeRecuperar) { ?>
    <script src="assets/js/recuperacion-factura.js"></script>
  <?php }
  if ($puedeRecuperar || $relacionados) { ?>
    <script src="assets/js/datatable/datatables/jquery.dataTables.min.js"></script>
    <script>
      $('#tablaRelacionados').DataTable({paging: false, searching: false, ordering: false, info: false});
    </script>
    <script>
      $(document).on('shown.bs.modal', '#modalResolverCAE', function () {
        if ($.fn.dataTable.isDataTable('#tablaCompararIntentos')) {
          return;
        }
        $('#tablaCompararIntentos').DataTable({
          paging: false,
          searching: false,
          ordering: false,
          info: false
        });
      });
    </script><?php
  } ?>
  <script src="assets/js/icons/feather-icon/feather.min.js"></script>
  <script src="assets/js/icons/feather-icon/feather-icon.js"></script>
  <script src="assets/js/sidebar-menu.js"></script>
  <script src="assets/js/config.js"></script>
  <script src="assets/js/script.js"></script>
</body>
</html>
