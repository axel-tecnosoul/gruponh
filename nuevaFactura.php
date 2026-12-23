<?php
if (!isset($vista)) {
  return;
}
require_once __DIR__ . '/alicuotasFactura.php';
$fv = function($key, $default = '') use ($facturaData, $vista) {
  if (array_key_exists($key, $_POST) && is_scalar($_POST[$key])) {
    return htmlspecialchars((string)$_POST[$key], ENT_QUOTES, 'UTF-8');
  }
  if (!empty($facturaData) && isset($facturaData[$key])) {
    return htmlspecialchars($facturaData[$key]);
  }
  return htmlspecialchars($default);
};
$formAction = 'nuevaFacturaCompra.php';
if ($vista === 'compra') {
  $parametrosCompra = [];
  if (!empty($editMode) && !empty($editId)) {
    $parametrosCompra['id'] = (int)$editId;
  } elseif (!empty($ocIds)) {
    $parametrosCompra['oc'] = implode(',', array_map('intval', $ocIds));
  }
  if ($parametrosCompra) {
    $formAction .= '?' . http_build_query($parametrosCompra);
  }
  $idFacturaFirma = 0;
  if (!empty($editMode) && !empty($facturaData['id'])) {
    $idFacturaFirma = (int)$facturaData['id'];
  }
  $firmaContextoCompra = firmaContextoFacturaCompra(array_map('intval', $ocIds), $idFacturaFirma, (int)$idEmpresa, (int)$idProveedor, (int)$idMoneda, $secretoContextoCompra);
}
$usarDisenoFacturaAlternativo = $vista === 'venta' && !empty($disenoFacturaVentaAlternativo);
if ($vista === 'venta') {
  $actionParams = [];
  $actionId = !empty($_GET['id']) ? $_GET['id'] : ($_POST['id_factura'] ?? null);
  $actionProyectoId = !empty($_POST['id_proyecto']) ? $_POST['id_proyecto'] : ($_GET['id_proyecto'] ?? null);
  if ((int)$actionId > 0) $actionParams['id'] = (int)$actionId;
  if ((int)$actionProyectoId > 0) $actionParams['id_proyecto'] = (int)$actionProyectoId;
  $actionCertificados = (array)($_POST['certificados'] ?? $_GET['certificados'] ?? ($certIds ?? []));
  $actionCertificados = array_values(array_unique(array_filter(array_map('intval', $actionCertificados), static fn($id) => $id > 0)));
  if ($actionCertificados) $actionParams['certificados'] = $actionCertificados;
  $formAction = 'nuevaFacturaVenta.php';
  if ($actionParams) {
    $formAction .= '?' . http_build_query($actionParams);
  }
}
$empresaFceId = (int)($_POST['id_empresa'] ?? $facturaData['id_empresa'] ?? $proyectoDatos['id_empresa'] ?? 0);
$tipoComprobanteFce = $vista === 'venta' ? codigoArcaDesdeTipo($_POST['id_tipo_comprobante'] ?? $facturaData['id_tipo_comprobante'] ?? 0) : 0;
$esTipoFceInicial = in_array((int)$tipoComprobanteFce, [201, 206, 211], true);
$fechaVencimientoFceDefault = $_POST['fecha_vencimiento_pago'] ?? $facturaData['fecha_vencimiento_pago'] ?? '';
if ($fechaVencimientoFceDefault === '' && $esTipoFceInicial) {
  $fechaVencimientoFceDefault = $facturaData['fce_fecha_vencimiento'] ?? date('Y-m-d');
}
$empresaFceDefaults = ['cbu_emisor' => '', 'alias_cbu' => ''];
if ($vista === 'venta' && $empresaFceId > 0) {
  $pdoEmpresaFce = Database::connect();
  $qEmpresaFce = $pdoEmpresaFce->prepare('SELECT cbu_emisor, alias_cbu FROM empresas WHERE id = ?');
  $qEmpresaFce->execute([$empresaFceId]);
  $empresaFceDefaults = $qEmpresaFce->fetch(PDO::FETCH_ASSOC) ?: $empresaFceDefaults;
  Database::disconnect();
}

$empresaActividadesId = 0;
$actividadSeleccionadaId = 0;
$actividadesDisponibles = [];
$textoActividadSinSeleccion = 'Sin actividad';
$textoActividadInicial = 'Seleccione primero la empresa...';
if ($vista === 'venta') {
  $empresaActividadesId = $empresaFceId;
  $actividadRecibida = $facturaData['actividad_arca_id'] ?? null;
  if (array_key_exists('actividad_arca_id', $_POST)) {
    $actividadRecibida = $_POST['actividad_arca_id'];
  }
  if (is_string($actividadRecibida) || is_int($actividadRecibida)) {
    $actividadValidada = filter_var($actividadRecibida, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($actividadValidada !== false) {
      $actividadSeleccionadaId = $actividadValidada;
    }
  }
  if ($empresaActividadesId > 0) {
    $textoActividadInicial = $textoActividadSinSeleccion;
    $pdoActividades = Database::connect();
    $qActividades = $pdoActividades->prepare(
      'SELECT codigo, MAX(descripcion) AS descripcion, MIN(orden) AS orden
       FROM arca_actividades_empresa WHERE id_empresa = ?
       GROUP BY codigo ORDER BY MIN(orden), codigo'
    );
    $qActividades->execute([$empresaActividadesId]);
    $actividadesDisponibles = $qActividades->fetchAll(PDO::FETCH_ASSOC);
    Database::disconnect();
  }
}

$tiposFacturaVenta = [];
$tiposFacturaCredito = [];
if ($vista === 'venta') {
  $tiposFacturaCredito = FacturacionARCA::tiposFacturaCreditoElectronica();
}
$condicionesIvaEmpresas = [];
$modalidadesFacturaAEmpresas = [];
$condicionesIvaClientes = [];
$identificacionesExtranjerasClientes = [];
$documentosClientesFactura = [];
$paisesClientesExportacion = [];
$clientesFacturaDisponibles = [];
$sugerenciasFacturaPorIva = [];
$tipoSeleccionado = codigoArcaDesdeTipo($_POST['id_tipo_comprobante'] ?? $facturaData['id_tipo_comprobante'] ?? 0);
$pdoCatalogosFactura = Database::connect();
$tiposComprobanteDisponibles = $pdoCatalogosFactura->query('SELECT codigo, descripcion FROM arca_tipos_comprobante ORDER BY codigo')->fetchAll(PDO::FETCH_ASSOC);
$regimenesDisponibles = $pdoCatalogosFactura->query('SELECT * FROM regimenes_facturacion WHERE anulado = 0 ORDER BY regimen')->fetchAll(PDO::FETCH_ASSOC);
$regimenesDisponibles = array_filter($regimenesDisponibles, static function (array $regimen) use ($vista): bool {
  if (isset($regimen['habilitado_bejerman']) && (int)$regimen['habilitado_bejerman'] !== 1) {
    return false;
  }
  $tipo = clasificarTipoRegimenFacturacion($regimen);
  if (($vista === 'venta' && $tipo === 'RETENCION') || ($vista === 'compra' && $tipo === 'PERCEPCION')) {
    return false;
  }
  return true;
});
$signoCampoRegimen = 'signo_cpr';
$datosRegimenesFormularioArca = [];
$tiposTributoRegimenFactura = [];
$claseColumnaRegimen = 'col-md-4 mb-2';
$claseColumnaBaseRegimen = 'col-md-4 mb-2';
$claseColumnaMontoRegimen = 'col-md-4 mb-2';
if ($vista === 'venta') {
  $signoCampoRegimen = 'signo_vta';
  $claseColumnaRegimen = 'col-md-6 col-xl-4 mb-2';
  $claseColumnaBaseRegimen = 'col-md-6 col-xl-3 mb-2';
  $claseColumnaMontoRegimen = 'col-md-6 col-xl-2 mb-2';
  $datosRegimenesFormularioArca = FacturacionARCA::datosFormularioRegimenes($regimenesDisponibles);
  $tiposTributoRegimenFactura = FacturacionARCA::tratamientosTributoArca();
}
if ($vista === 'venta') {
  $tiposFacturaVenta = FacturacionARCA::tiposFacturaVenta();
  $catalogoCondicionesIva = $pdoCatalogosFactura->query('SELECT id, condicion_iva FROM condiciones_iva')->fetchAll(PDO::FETCH_ASSOC);
  $nombresCondicionIva = array_column($catalogoCondicionesIva, 'condicion_iva', 'id');
  $sugerenciasFacturaPorIva = FacturacionARCA::sugerenciasFacturaPorIva($catalogoCondicionesIva);
  $tiposComprobanteDisponibles = array_filter($tiposComprobanteDisponibles, static function ($tipo) use ($tiposFacturaVenta) {
    return isset($tiposFacturaVenta[(int)$tipo['codigo']]);
  });
  $empresasIva = $pdoCatalogosFactura->query('SELECT id, id_condicion_iva, modalidad_factura_a FROM empresas')->fetchAll(PDO::FETCH_ASSOC);
  foreach ($empresasIva as $empresaIva) {
    $condicionesIvaEmpresas[(int)$empresaIva['id']] = (int)$empresaIva['id_condicion_iva'];
    $modalidadesFacturaAEmpresas[(int)$empresaIva['id']] = (string)$empresaIva['modalidad_factura_a'];
  }
  if ($preseleccionado) {
    $idClienteFactura = (int)($_POST['id_cuenta_destino'] ?? $proyectoDatos['id_cliente'] ?? 0);
    $qClienteIva = $pdoCatalogosFactura->prepare(
      'SELECT c.id, c.id_condicion_iva, c.cuit, c.tipo_documento_arca, p.iso AS pais_iso
       FROM cuentas c LEFT JOIN paises p ON p.id = c.id_pais WHERE c.id = ?'
    );
    $qClienteIva->execute([$idClienteFactura]);
    $clientesFacturaDisponibles = $qClienteIva->fetchAll(PDO::FETCH_ASSOC);
  } else {
    $clientesFacturaDisponibles = $pdoCatalogosFactura->query(
      'SELECT c.id, c.nombre, c.id_condicion_iva, c.cuit, c.tipo_documento_arca, p.iso AS pais_iso
       FROM cuentas c LEFT JOIN paises p ON p.id = c.id_pais
       WHERE (c.id IN (SELECT id_cuenta FROM cuentas_x_tipos_cuenta WHERE id_tipo_cuenta = 1))
         AND c.activo = 1 AND c.anulado = 0 ORDER BY c.nombre'
    )->fetchAll(PDO::FETCH_ASSOC);
  }
  foreach ($clientesFacturaDisponibles as $clienteFactura) {
    $idClienteCatalogo = (int)$clienteFactura['id'];
    $condicionesIvaClientes[$idClienteCatalogo] = (int)$clienteFactura['id_condicion_iva'];
    $documentosClientesFactura[$idClienteCatalogo] = [
      'condicion_iva' => FacturacionARCA::condicionIvaArca((int)$clienteFactura['id_condicion_iva'], (string)($nombresCondicionIva[$clienteFactura['id_condicion_iva']] ?? '')),
      'numero' => (string)$clienteFactura['cuit'],
      'tipo' => $clienteFactura['tipo_documento_arca'],
      'condicion_iva_texto' => (string)($nombresCondicionIva[$clienteFactura['id_condicion_iva']] ?? ''),
    ];
    $paisIso = strtoupper(trim((string)($clienteFactura['pais_iso'] ?? '')));
    if (preg_match('/^[A-Z]{2}$/D', $paisIso) && $paisIso !== 'AR') {
      $paisesClientesExportacion[$idClienteCatalogo] = $paisIso;
    }
    $identificacionFiscal = trim((string)($clienteFactura['cuit'] ?? ''));
    if ($paisIso !== '' && $paisIso !== 'AR' && $identificacionFiscal !== ''
        && !preg_match('/^0+$/D', $identificacionFiscal)) {
      $identificacionesExtranjerasClientes[$idClienteCatalogo] = $identificacionFiscal;
    }
  }
}
Database::disconnect();
$datosExportacionFormulario = [];
if ($vista === 'venta') {
  $exportacionGuardada = json_decode((string)($facturaData['datos_exportacion'] ?? '{}'), true);
  $exportacionFormulario = $_POST['exportacion'] ?? $exportacionGuardada;
  if (is_array($exportacionFormulario)) {
    foreach ($exportacionFormulario as $campo => $valor) {
      if (is_string($valor) || is_int($valor) || $campo === 'permisos' && is_array($valor)) {
        $datosExportacionFormulario[$campo] = $valor;
      }
    }
  }
} ?>
<!DOCTYPE html>
<html lang="es">

<head>
  <?php include('head_forms.php'); ?>
  <link rel="stylesheet" type="text/css" href="assets/css/select2.css">
  <style>
    .select2-container {
      width: 100% !important;
    }

    #permisosExportacion .input-group > .select2-container {
      flex: 1 1 auto;
      width: 1% !important;
    }

    .select2-container--default .select2-selection--single {
      height: calc(1.5em + .75rem + 2px) !important;
      padding: .375rem .75rem !important;
      font-size: 1rem !important;
      line-height: 1.5 !important;
      color: #495057 !important;
      background-color: #fff !important;
      border: 1px solid #ced4da !important;
      border-radius: .25rem !important;
    }

    .select2-container--default .select2-selection--single .select2-selection__arrow {
      height: calc(1.5em + .75rem + 2px) !important;
      top: 0 !important;
      right: 8px !important;
    }

    .select2-container--default .select2-selection--single .select2-selection__rendered {
      line-height: calc(1.5em + .75rem) !important;
      padding-left: 0 !important;
      color: #495057 !important;
    }

    .select2-container--disabled .select2-selection--single {
      background-color: #e9ecef !important;
      cursor: not-allowed !important;
    }
  </style>
<?php if ($vista === 'compra') { ?>
  <link rel="stylesheet" href="assets/css/detalle-factura-compra.css?v=<?=filemtime(__DIR__ . '/assets/css/detalle-factura-compra.css')?>">
<?php } ?>
</head>

<body>
  <div class="page-wrapper">
    <?php include('header.php'); ?>
    <div class="page-body-wrapper">
      <?php include('menu.php'); ?>
      <div class="page-body">
        <?php $ubicacion = ($vista === 'venta') ? "Nueva Factura de Venta" : "Nueva Factura Compra";
        include_once("head_page.php"); ?>
        <div class="container-fluid">

          <?php if (!empty($errorMsg)): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($errorMsg) ?></div>
          <?php endif; ?>

          <form id="formFactura" class="form theme-form" role="form" method="post"
            action="<?= htmlspecialchars($formAction, ENT_QUOTES, 'UTF-8') ?>">
            <?php if (!empty($certIds)): ?>
            <?php foreach ($certIds as $cid): ?>
              <input type="hidden" name="certificados[]" value="<?= $cid ?>">
            <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!empty($editMode) && !empty($facturaData['id'])): ?>
            <input type="hidden" name="id_factura" value="<?= (int)$facturaData['id'] ?>">
            <?php endif; ?>
            <input type="hidden" name="detalles_json" id="detalles_json" value="[]">
            <input type="hidden" name="retenciones_json" id="retenciones_json" value="[]">
            <?php if ($vista === 'compra') { ?>
              <input type="hidden" name="csrf_compra" id="csrf_compra" value="<?=escaparHtml($csrfCompra)?>">
              <input type="hidden" name="firma_contexto_compra" value="<?=escaparHtml($firmaContextoCompra)?>"><?php
            } ?>
            <?php if ($vista === 'venta'): ?>
              <input type="hidden" name="clave_operacion" value="<?= htmlspecialchars($claveOperacion ?? bin2hex(random_bytes(16)), ENT_QUOTES, 'UTF-8') ?>">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>

            <div class="row">
              <div class="col-sm-12">

                <!-- CARD 1 - DATOS DE LA FACTURA -->
                <div class="card" id="datosFacturaCard">
                  <div class="card-header">
                    <h5>Datos de la Factura</h5>
                  </div>
                  <div class="card-body">
                    <div class="row">

                      <!-- COLUMNA IZQUIERDA -->
                      <div class="col-md-6" id="datosFacturaColumnaIzquierda">

                        <?php if ($vista === 'compra'): ?>
                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Órdenes de Compra(*)</label>
                          <div class="col-sm-8">
                            <?php if ($ocPreseleccionada && !empty($ocLabels)): ?>
                              <p class="form-control-plaintext">
                                <?php foreach ($ocLabels as $ol): ?>
                                  <a href="verCompra.php?id=<?= (int)$ol['id'] ?>" target="_blank">
                                    OC #<?= htmlspecialchars($ol['nro_oc']) ?>
                                  </a>
                                  <input type="hidden" name="id_orden_compra[]" value="<?= (int)$ol['id'] ?>">
                                  <?php if (next($ocLabels)) echo ', '; ?>
                                <?php endforeach; ?>
                              </p>
                              <?php if (!empty($ocTotalFormatted)): ?>
                                <small class="text-muted">Total OC: <?= htmlspecialchars($ocTotalFormatted) ?></small>
                              <?php endif; ?>
                            <?php else: ?>
                            <select name="id_orden_compra" id="id_orden_compra" class="js-example-basic-single col-sm-12" required onchange="jsRecargar();">
                              <option value="">Seleccione...</option>
                              <?php
                              $pdo = Database::connect();
                              $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                              $q = $pdo->prepare("SELECT id, nro_oc FROM compras WHERE id_estado_compra NOT IN (1, 2, 4)");
                              $q->execute();
                              while ($f = $q->fetch(PDO::FETCH_ASSOC)) {
                                echo "<option value='{$f['id']}'>" . htmlspecialchars($f['nro_oc']) . "</option>";
                              }
                              Database::disconnect();
                              ?>
                            </select>
                            <?php endif; ?>
                          </div>
                        </div>
                        <?php endif; ?>

                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Empresa(*)</label>
                          <div class="col-sm-8">
                            <?php if (($vista === 'venta' && $preseleccionado) || ($vista === 'compra' && $ocPreseleccionada)): ?>
                              <p class="form-control-plaintext"><?= htmlspecialchars($empresaLabel) ?></p>
                              <?php if ($vista === 'venta'): ?>
                                <input type="hidden" name="id_empresa" id="id_empresa" value="<?= (int)($_POST['id_empresa'] ?? $proyectoDatos['id_empresa'] ?? 0) ?>">
                              <?php else: ?>
                                <input type="hidden" name="id_empresa" id="id_empresa" value="<?= (int)$idEmpresa ?>">
                              <?php endif; ?>
                            <?php else: ?>
                            <select name="id_empresa" id="id_empresa" class="js-example-basic-single col-sm-12" required>
                              <option value="">Seleccione...</option>
                              <?php
                              $pdo = Database::connect();
                              $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                              $q = $pdo->prepare("SELECT id, empresa, cbu_emisor, alias_cbu FROM empresas ORDER BY empresa");
                              $q->execute();
                              while ($f = $q->fetch(PDO::FETCH_ASSOC)) {
                                if ($vista === 'venta') {
                                  $empresaSeleccionadaId = (int)($_POST['id_empresa'] ?? $proyectoDatos['id_empresa'] ?? $facturaData['id_empresa'] ?? 0);
                                  $sel = $empresaSeleccionadaId === (int)$f['id'] ? ' selected' : '';
                                } else {
                                  $sel = ($idEmpresa != 0 && $f['id'] == $idEmpresa) ? ' selected' : '';
                                }
                                $cbuAttr = htmlspecialchars((string)($f['cbu_emisor'] ?? ''), ENT_QUOTES, 'UTF-8');
                                $aliasAttr = htmlspecialchars((string)($f['alias_cbu'] ?? ''), ENT_QUOTES, 'UTF-8');
                                echo "<option value='{$f['id']}' data-cbu='{$cbuAttr}' data-alias-cbu='{$aliasAttr}'$sel>" . htmlspecialchars($f['empresa']) . "</option>";
                              }
                              Database::disconnect();
                              ?>
                            </select>
                            <?php endif; ?>
                          </div>
                        </div>

                        <?php if ($vista === 'venta') {
                          $claseContenedorCliente = 'flex-grow-1';
                          if ($preseleccionado) {
                            $claseContenedorCliente = '';
                          } ?>
                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label" for="id_cuenta_destino">Cliente(*)</label>
                          <div class="col-sm-8">
                            <div class="d-flex align-items-center">
                              <div class="<?=escaparHtml($claseContenedorCliente)?>" style="min-width:0;"><?php
                                if ($preseleccionado) { ?>
                                  <p class="form-control-plaintext mb-0"><?=escaparHtml($clienteLabel)?></p>
                                  <input type="hidden" name="id_cuenta_destino" id="id_cuenta_destino" value="<?=$idClienteFactura?>"><?php
                                } else { ?>
                                  <select name="id_cuenta_destino" id="id_cuenta_destino" class="js-example-basic-single col-sm-12" required>
                                    <option value="">Seleccione...</option><?php
                                    foreach ($clientesFacturaDisponibles as $f) { ?>
                                      <option value="<?=(int)$f['id']?>"<?php
                                        if ((int)($_POST['id_cuenta_destino'] ?? $facturaData['id_cuenta_destino'] ?? 0) === (int)$f['id']) { ?> selected<?php
                                        } ?>><?=escaparHtml($f['nombre'])?></option><?php
                                    } ?>
                                  </select><?php
                                } ?>
                              </div>
                              <span id="indicadorClienteFce" class="badge ml-2 d-none" tabindex="0" role="note"></span>
                            </div>
                            <small id="estadoIdentificacionCliente" class="form-text text-muted" role="status"></small>
                          </div>
                        </div>

                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Proyecto(*)</label>
                          <div class="col-sm-8">
                            <?php $idProyectoGet = !empty($_GET['id_proyecto']) ? intval($_GET['id_proyecto']) : 0; ?>
                            <?php if ($preseleccionado): ?>
                              <p class="form-control-plaintext"><?= htmlspecialchars($proyectoLabel) ?></p>
                              <input type="hidden" name="id_proyecto" value="<?= (int)($_POST['id_proyecto'] ?? $idProyectoGet) ?>">
                            <?php else: ?>
                            <select name="id_proyecto" id="id_proyecto" class="js-example-basic-single col-sm-12" required>
                              <option value="">Seleccione...</option>
                              <?php
                              $pdo = Database::connect();
                              $q = $pdo->prepare("SELECT p.id, e.empresa, s.nro_sitio, s.nro_subsitio, p.nro, p.nombre
                                                FROM proyectos p
                                                INNER JOIN sitios s ON s.id = p.id_sitio
                                                INNER JOIN empresas e ON e.id = s.id_empresa
                                                WHERE p.anulado = 0 ORDER BY p.nro DESC");
                              $q->execute();
                              while ($f = $q->fetch(PDO::FETCH_ASSOC)) {
                                $label = htmlspecialchars($f['empresa'] . ' | ' . $f['nro_sitio'] . '-' . $f['nro_subsitio'] . '-' . $f['nro'] . ': ' . $f['nombre'], ENT_QUOTES, 'UTF-8');
                                $proyectoSeleccionado = (int)($_POST['id_proyecto'] ?? $facturaData['id_proyecto'] ?? 0) === (int)$f['id'] ? ' selected' : '';
                                echo "<option value='{$f['id']}'$proyectoSeleccionado>$label</option>";
                              }
                              Database::disconnect();
                              ?>
                            </select>
                            <?php endif; ?>
                          </div>
                        </div>
                        <?php } else { ?>
                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Proveedor(*)</label>
                          <div class="col-sm-8">
                            <?php if ($ocPreseleccionada): ?>
                              <p class="form-control-plaintext"><?= htmlspecialchars($proveedorLabel) ?></p>
                              <input type="hidden" name="id_cuenta_origen" value="<?= (int)$idProveedor ?>">
                            <?php else: ?>
                            <select name="id_cuenta_origen" id="id_cuenta_origen" class="js-example-basic-single col-sm-12" required>
                              <option value="">Seleccione...</option>
                              <?php
                              $pdo = Database::connect();
                              $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                              $q = $pdo->prepare("SELECT p.id, p.razon_social, p.cuit, c.condicion_iva
                                                FROM cuentas p
                                                LEFT JOIN condiciones_iva c ON c.id = p.id_condicion_iva
                                                WHERE (p.id in (select id_cuenta from cuentas_x_tipos_cuenta where id_tipo_cuenta in (5))) AND p.activo = 1 AND p.anulado = 0");
                              $q->execute();
                              while ($f = $q->fetch(PDO::FETCH_ASSOC)) {
                                echo "<option value='{$f['id']}'>" . htmlspecialchars($f['razon_social']) . " (" . htmlspecialchars($f['cuit']) . ") - Iva: " . htmlspecialchars($f['condicion_iva']) . "</option>";
                              }
                              Database::disconnect();
                              ?>
                            </select>
                            <?php endif; ?>
                          </div>
                        </div>
                        <?php } ?>

                        <?php
                        // Punto de venta actual (alta: vacío; edición: prefijo de numero PPPP-NNNNNNNN).
                        $pvActual = '';
                        $ncActual = '';
                        $numeroCompletoPv = $fv('numero');
                        if (!empty($numeroCompletoPv) && str_contains($numeroCompletoPv, '-')) {
                          $partesPv = explode('-', $numeroCompletoPv, 2);
                          $pvActual = ltrim($partesPv[0], '0');
                          $ncActual = ltrim($partesPv[1], '0');
                        }
                        if ($vista === 'venta' && !empty($_POST['punto_venta'])) {
                          $pvActual = (string)(int)$_POST['punto_venta'];
                        }
                        if ($vista === 'compra' && is_scalar($_POST['punto_venta'] ?? null)) {
                          $pvActual = (string)$_POST['punto_venta'];
                        }
                        if ($vista === 'compra' && is_scalar($_POST['nro_comprobante'] ?? null)) {
                          $ncActual = (string)$_POST['nro_comprobante'];
                        }
                        ?>
                        <div class="form-group row">
                          <span class="col-sm-4 col-form-label" id="etiquetaPuntosVenta">Punto de venta(*)</span>
                          <div class="col-sm-8"><?php
                            if ($vista === 'venta') { ?>
                              <input type="hidden" id="punto_venta" value="">
                              <div id="opcionesPuntosVenta" class="d-flex flex-column align-items-start text-left" role="radiogroup" aria-labelledby="etiquetaPuntosVenta"></div>
                              <small id="estadoPuntosVenta" class="form-text text-muted" role="status">Seleccione la empresa primero...</small>
                              <template id="plantillaPuntoVenta">
                                <div class="custom-control custom-radio mb-2">
                                  <input type="radio" name="punto_venta" class="custom-control-input">
                                  <label class="custom-control-label"></label>
                                </div>
                              </template><?php
                            } else { ?>
                              <div class="input-group">
                                <input name="punto_venta" type="text" maxlength="5"
                                  class="form-control" required pattern="(?!(?:0+|99999)$)[0-9]{1,5}"
                                  title="Ingrese un punto de venta entre 1 y 99998."
                                  style="width:80px;flex:none;" value="<?=escaparHtml($pvActual)?>"
                                  id="punto_venta" aria-labelledby="etiquetaPuntosVenta" oninput="this.value=this.value.replace(/\D/g,'')">
                                <div class="input-group-append">
                                  <span class="input-group-text border-0">-</span>
                                </div>
                                <input name="nro_comprobante" type="text" maxlength="8"
                                  class="form-control" required
                                  value="<?=escaparHtml($ncActual)?>"
                                  id="nro_comprobante" oninput="this.value=this.value.replace(/\D/g,'')">
                              </div><?php
                            } ?>
                          </div>
                        </div>

                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label" for="id_tipo_comprobante">Tipo Comprobante(*)</label>
                          <div class="col-sm-8">
                            <select name="id_tipo_comprobante" id="id_tipo_comprobante" class="js-example-basic-single col-sm-12" required>
                              <option value="">Seleccione...</option><?php
                              foreach ($tiposComprobanteDisponibles as $f) {
                                $codigoAfip = (int)$f['codigo'];
                                $letraOpt = letraComprobanteDesdeTipo($f['descripcion'], $codigoAfip); ?>
                                <option value="<?=$codigoAfip?>" data-codigo="<?=$codigoAfip?>" data-letra="<?=escaparHtml($letraOpt)?>"<?php
                                  if ($tipoSeleccionado === $codigoAfip) { ?> selected<?php
                                  } ?>><?=str_pad($codigoAfip, 3, '0', STR_PAD_LEFT)?> - <?=escaparHtml($f['descripcion'])?></option><?php
                              } ?>
                            </select>
                            <input type="hidden" name="id_letra_comprobante" id="id_letra_comprobante" value="">
                            <small id="tipoHabilitadosHint" class="text-danger d-none"></small>
                            <?php if ($vista === 'venta') { ?>
                              <div id="consultaFce" class="mt-2" aria-live="polite" data-tipos-fce="<?=escaparHtml(json_encode($tiposFacturaCredito, JSON_FORCE_OBJECT))?>" data-edicion="<?=(int)!empty($editMode)?>">
                                <div id="estadoConsultaFce" class="d-none"></div>
                                <div id="avisoImporteFce" class="alert alert-warning p-2 mt-1 mb-0 d-none" role="status"></div>
                                <button type="button" id="reintentarConsultaFce" class="btn btn-outline-secondary btn-sm mt-1 d-none">Volver a consultar</button>
                              </div><?php
                            } ?>
                          </div>
                        </div><?php
                        if ($vista === 'venta') { ?>
                          <div class="form-group row">
                            <label class="col-sm-4 col-form-label" for="actividad_arca_id">Actividad ARCA</label>
                            <div class="col-sm-8">
                              <select name="actividad_arca_id" id="actividad_arca_id" class="js-example-basic-single col-sm-12" data-sin-actividad="<?=escaparHtml($textoActividadSinSeleccion)?>">
                                <option value=""><?=escaparHtml($textoActividadInicial)?></option><?php
                                foreach ($actividadesDisponibles as $actividad) { ?>
                                  <option value="<?=(int)$actividad['codigo']?>"<?php
                                    if ((int)$actividad['codigo'] === $actividadSeleccionadaId) { ?> selected<?php
                                    } ?>><?=(int)$actividad['codigo']?> — <?=escaparHtml($actividad['descripcion'])?></option><?php
                                } ?>
                              </select>
                              <small id="estadoActividadesFactura" class="form-text text-muted"><?php
                                if ($empresaActividadesId > 0 && !$actividadesDisponibles) { ?>
                                  No hay actividades sincronizadas para esta empresa. Sincronícelas desde Administración → Empresas.<?php
                                } ?>
                              </small>
                            </div>
                          </div>

                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label" for="condiciones_venta">Condiciones de venta(*)</label>
                          <div class="col-sm-8">
                            <select name="condiciones_venta[]" id="condiciones_venta" class="js-example-basic-multiple col-sm-12" multiple required>
                              <?php
                                $pdo = Database::connect();
                                $formasPagoVenta = $pdo->query('SELECT id, forma_pago, dias_vencimiento FROM formas_pago ORDER BY forma_pago')->fetchAll(PDO::FETCH_ASSOC);
                                Database::disconnect();
                                foreach ($formasPagoVenta as $formaPagoVenta) {
                                  $idFormaPagoVenta = (int)$formaPagoVenta['id'];
                                  $seleccionada = in_array($idFormaPagoVenta, $condicionesVentaSeleccionadas, true) ? 'selected' : '';
                                  $diasPlazo = $formaPagoVenta['dias_vencimiento'] !== null ? (int)$formaPagoVenta['dias_vencimiento'] : '';
                                  echo '<option value="'.$idFormaPagoVenta.'" data-dias-vencimiento="'.$diasPlazo.'" '.$seleccionada.'>'.htmlspecialchars($formaPagoVenta['forma_pago']).'</option>';
                                }
                              ?>
                            </select>
                            <!-- <small class="form-text text-muted">Seleccione una o más. Se guardan en la factura; WSFE no envía una condición de venta estructurada.</small> -->
                             <small class="form-text text-muted">Seleccione una o más para guardar en la factura</small>
                            <a href="configurarPlazosPago.php" target="_blank" class="small">Configurar días de vencimiento</a>
                          </div>
                        </div><?php
                        } ?>

                      </div>

                      <!-- COLUMNA DERECHA -->
                      <div class="col-md-6" id="datosFacturaColumnaDerecha">

                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Fecha Emitida(*)</label>
                          <div class="col-sm-8">
                            <input name="fecha_emitida" id="fecha_emitida" type="date"
                              onfocus="this.showPicker()" class="form-control"
                              value="<?= $fv('fecha_emitida', date('Y-m-d')) ?>"
                              required>
                          </div>
                        </div>

                        <?php if ($vista === 'compra'): ?>
                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Fecha Recibida(*)</label>
                          <div class="col-sm-8">
                            <input name="fecha_recibida" id="fecha_recibida" type="date"
                              onfocus="this.showPicker()" class="form-control"
                              value="<?= $fv('fecha_recibida', date('Y-m-d')) ?>" required>
                          </div>
                        </div>
                        <?php endif; ?>

                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label">Moneda(*)</label>
                          <div class="col-sm-8">
                            <?php $monedaBloqueada = ($vista === 'compra' && $ocPreseleccionada) || ($vista === 'venta' && !empty($certIds) && !empty($idMoneda)); ?>
                            <?php if ($monedaBloqueada): ?>
                              <p class="form-control-plaintext"><?= htmlspecialchars($monedaLabel) ?></p>
                              <input type="hidden" name="id_moneda" id="id_moneda" value="<?= (int)$idMoneda ?>" data-moneda="<?=escaparHtml($monedaLabel)?>">
                            <?php else: ?>
                            <select name="id_moneda" id="id_moneda"
                              class="js-example-basic-single col-sm-12" required>
                              <option value="">Seleccione...</option>
                              <?php
                              $pdo = Database::connect();
                              $q = $pdo->prepare("SELECT id, moneda FROM monedas WHERE 1");
                              $q->execute();
                              while ($f = $q->fetch(PDO::FETCH_ASSOC)) {
                                $esDolar = esMonedaDolar($f['moneda']) ? 'true' : 'false';
                                $monedaSeleccionadaId = (int)($_POST['id_moneda'] ?? $idMoneda);
                                $sel = ($monedaSeleccionadaId > 0 && (int)$f['id'] === $monedaSeleccionadaId) ? ' selected' : '';
                                echo "<option value='{$f['id']}' data-esusd='$esDolar'$sel>" . htmlspecialchars($f['moneda']) . "</option>";
                              }
                              Database::disconnect();
                              ?>
                            </select>
                            <?php endif; ?>
                          </div>
                        </div>

                        <?php if ($vista === 'venta'): ?>
                        <div class="form-group row" id="cotizacionRow" style="display:none;">
                          <label class="col-sm-4 col-form-label" id="labelCotizacion">Cotización</label>
                          <div class="col-sm-8">
                            <select id="tipo_dolar" class="form-control mb-2" style="display:none;"></select>
                            <div class="input-group">
                              <input name="cotizacion" id="cotizacion" type="number" step="0.01"
                                class="form-control" placeholder="Seleccione una moneda..." value="<?= $fv('cotizacion') ?>">
                              <div class="input-group-append">
                                <span class="input-group-text" id="estadoDolar" style="min-width:160px;font-size:.85rem;">
                                  Esperando moneda...
                                </span>
                              </div>
                            </div>
                            <small id="infoCotizacion" class="text-muted"></small>
                          </div>
                        </div>
                        <?php else: ?>
                        <div class="form-group row">
                          <label class="col-sm-4 col-form-label" id="labelCotizacion">Cotización</label>
                          <div class="col-sm-8">
                            <select id="tipo_dolar" class="form-control mb-2" style="display:none;"></select>
                            <div class="input-group">
                              <input name="cotizacion" id="cotizacion" type="number" step="0.01"
                                class="form-control" placeholder="Seleccione una moneda..." value="<?= $fv('cotizacion') ?>">
                              <div class="input-group-append">
                                <span class="input-group-text" id="estadoDolar" style="min-width:160px;font-size:.85rem;">
                                  Esperando moneda...
                                </span>
                              </div>
                            </div>
                            <small id="infoCotizacion" class="text-muted"></small>
                          </div>
                        </div>

                        <?php endif; ?>

                      </div>
                    </div>

                    <?php if ($vista === 'venta' && !empty($certIds)):
                      $pdo = Database::connect();
                      $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                      $placeholders = implode(',', array_fill(0, count($certIds), '?'));
                      $qCert = $pdo->prepare(
                        "SELECT ca.id, ca.nro_certificado, ca.nro_revision,
                                  DATE_FORMAT(ca.fecha_emision,'%d/%m/%Y') AS fecha_emision,
                                  ca.monto_total, ca.aprobado_cliente, m.moneda
                           FROM certificados_avances_cabecera ca
                           INNER JOIN certificados_maestros cm ON cm.id = ca.id_certificado_maestro
                           LEFT JOIN monedas m ON m.id = cm.id_moneda
                           WHERE ca.id IN ($placeholders)"
                      );
                      $qCert->execute($certIds);
                      $certRows = $qCert->fetchAll(PDO::FETCH_ASSOC);
                      Database::disconnect();
                    ?>
                      <div class="row mt-2" id="certificadosVinculadosFactura">
                        <div class="col-sm-12">
                          <div class="form-group row">
                            <label class="col-sm-2 col-form-label">Certificados vinculados</label>
                            <div class="col-sm-10">
                              <div class="list-group">
                                <?php foreach ($certRows as $cr): ?>
                                  <div class="list-group-item py-2">
                                    <div class="d-flex align-items-center justify-content-between">
                                      <div>
                                        <strong><?= htmlspecialchars(fmtCertificadoAvance($cr['nro_certificado'], $cr['nro_revision'])) ?></strong>
                                        <span class="badge <?= $cr['aprobado_cliente'] ? 'badge-success' : 'badge-secondary' ?> ml-1">
                                          <?= $cr['aprobado_cliente'] ? 'Aprobado' : 'Pendiente' ?>
                                        </span>
                                        <br>
                                        <small class="text-muted">Emitido: <?= htmlspecialchars($cr['fecha_emision']) ?></small>
                                      </div>
                                      <span class="font-weight-bold"><?= htmlspecialchars($cr['moneda'] ?? '') ?> <?= number_format($cr['monto_total'], 2, ',', '.') ?></span>
                                    </div>
                                  </div>
                                <?php endforeach; ?>
                              </div>
                              <small class="text-muted">Estos certificados quedarán vinculados a la factura al crearla.</small>
                            </div>
                          </div>
                        </div>
                      </div>
                    <?php endif; ?>

                    <?php if ($vista === 'venta'): ?>
                    <hr>
                    <div class="form-group row mb-0" id="remitoRelacionadoFactura">
                      <label class="col-sm-2 col-form-label">Remito R relacionado (opcional)</label>
                      <div class="col-sm-10">
                        <div class="form-row">
                          <div class="col-md-4 mb-2 mb-md-0">
                            <input type="number" name="remito_punto_venta" class="form-control" min="1" max="99998" placeholder="Punto de venta" value="<?= htmlspecialchars((string)($_POST['remito_punto_venta'] ?? ($facturaData['remito_punto_venta'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
                          </div>
                          <div class="col-md-8">
                            <input type="number" name="remito_numero" class="form-control" min="1" max="99999999" placeholder="Número de comprobante" value="<?= htmlspecialchars((string)($_POST['remito_numero'] ?? ($facturaData['remito_numero'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
                          </div>
                        </div>
                        <small class="form-text text-muted">Complete ambos datos para informar el remito como comprobante asociado a ARCA.</small>
                      </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($vista === 'venta'): ?>
                    <div id="datosFce" class="border rounded p-3 mt-3" style="display:none;">
                      <h6>Datos de Factura de Crédito Electrónica MiPyME</h6>
                      <div class="form-group row">
                        <label class="col-sm-3 col-form-label" for="fce_cbu">CBU del emisor</label>
                        <div class="col-sm-9"><input type="text" class="form-control" id="fce_cbu" name="fce_cbu" inputmode="numeric" maxlength="22" readonly value="<?= htmlspecialchars((string)($_POST['fce_cbu'] ?? ($facturaData['fce_cbu'] ?? $empresaFceDefaults['cbu_emisor'])), ENT_QUOTES, 'UTF-8') ?>"></div>
                      </div>
                      <div class="form-group row">
                        <label class="col-sm-3 col-form-label" for="fce_alias_cbu">Alias CBU</label>
                        <div class="col-sm-9"><input type="text" class="form-control" id="fce_alias_cbu" name="fce_alias_cbu" maxlength="20" readonly value="<?= htmlspecialchars((string)($_POST['fce_alias_cbu'] ?? ($facturaData['fce_alias_cbu'] ?? $empresaFceDefaults['alias_cbu'])), ENT_QUOTES, 'UTF-8') ?>"></div>
                      </div>
                      <div class="form-group row mb-0">
                        <label class="col-sm-3 col-form-label" for="fce_transferencia">Transferencia(*)</label>
                        <div class="col-sm-9">
                          <?php $transferenciaFce = (string)($_POST['fce_transferencia'] ?? ($facturaData['fce_transferencia'] ?? '')); ?>
                          <select class="form-control" id="fce_transferencia" name="fce_transferencia">
                            <option value="">Seleccione...</option>
                            <option value="ADC" <?= $transferenciaFce === 'ADC' ? 'selected' : '' ?>>Agente de Depósito Colectivo</option>
                            <option value="SCA" <?= $transferenciaFce === 'SCA' ? 'selected' : '' ?>>Sistema de Circulación Abierta</option>
                          </select>
                          <small class="form-text text-muted">CBU y alias se completan desde la configuración de la empresa.</small>
                        </div>
                      </div>
                    </div>
                    <?php endif; ?>

                  </div>
                </div>

                <?php if ($vista === 'venta'): ?>
                <div class="card" id="datosArcaCard">
                  <div class="card-header">
                    <h5>Datos para ARCA</h5>
                  </div>
                  <div class="card-body">
                    <p id="estadoConfiguracionArca" class="text-muted" role="status"></p>
                    <div class="form-group row mb-4" id="conceptoLocalArca">
                      <label class="col-sm-3 col-form-label" for="concepto_arca">Concepto(*)</label>
                      <div class="col-sm-9">
                        <?php
                        $conceptoArca = (int)($_POST['concepto_arca'] ?? $facturaData['concepto_arca'] ?? 2); ?>
                        <select class="form-control" id="concepto_arca" name="concepto_arca" required>
                          <option value="1" <?= $conceptoArca === 1 ? 'selected' : '' ?>>Productos</option>
                          <option value="2" <?= $conceptoArca === 2 ? 'selected' : '' ?>>Servicios</option>
                          <option value="3" <?= $conceptoArca === 3 ? 'selected' : '' ?>>Productos y servicios</option>
                        </select>
                      </div>
                    </div>
                    <?php include __DIR__ . '/formularioExportacionFactura.php'; ?>
                    <div id="arcaPeriodoServicio">
                      <div class="form-group row" id="arcaFechasServicio">
                        <label class="col-sm-3 col-form-label" for="fecha_servicio_desde">Período del servicio(*)</label>
                        <div class="col-sm-4 col-md-3">
                          <input type="date" class="form-control" id="fecha_servicio_desde" name="fecha_servicio_desde"
                            value="<?=$fv('fecha_servicio_desde')?>">
                          <small class="form-text text-muted mb-2">Desde</small>
                        </div>
                        <div class="col-sm-4 col-md-3 offset-md-1">
                          <input type="date" class="form-control" id="fecha_servicio_hasta" name="fecha_servicio_hasta"
                            value="<?=$fv('fecha_servicio_hasta')?>">
                          <small class="form-text text-muted mb-2">Hasta</small>
                        </div>
                      </div>
                      <div class="form-group row" id="fceVencimientoRow">
                        <label class="col-sm-3 col-form-label" for="fecha_vencimiento_pago">Vencimiento de pago(*)</label>
                        <div class="col-sm-9 col-md-3">
                          <input type="date" class="form-control" id="fecha_vencimiento_pago" name="fecha_vencimiento_pago"
                            value="<?= htmlspecialchars((string)$fechaVencimientoFceDefault, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
                <?php endif; ?>

                <!-- CARD 2 - DETALLE -->
                <div class="card">
                  <div class="card-header">
                    <h5><?= $vista === 'venta' ? 'Detalle de Factura de Venta' : 'Detalle de Factura Compra' ?> <span id="countDetalles"></span></h5>
                  </div>
                  <div class="card-body">

                    <div id="contenedorTablaDetalles" class="table-responsive" style="display:none; background:#fff;">
                      <table class="table table-bordered<?php if ($vista === 'compra') { ?> detalle-factura-compra<?php } ?>" id="tablaDetalles">
                        <thead>
                          <tr>
                            <th>#</th><?php
                            if ($vista === 'venta'): ?>
                              <th>N.C.M.</th><?php
                            endif; ?>
                            <th>Concepto</th>
                            <th>Descripción</th>
                            <th>Imputación</th>
                            <th>Precio</th>
                            <th>Descuento</th>
                            <th>Subtotal</th>
                            <th>Acciones</th>
                          </tr>
                        </thead>
                        <tbody></tbody>
                        <tfoot>
                          <tr>
                            <th colspan="<?= $vista === 'venta' ? '7' : '6' ?>" class="text-right">Total:</th>
                            <th id="totalDetalle" data-raw="0"<?php
                              if ($vista === 'venta') { ?> class="text-right"<?php
                              } ?>>$ 0,00</th>
                            <th colspan="1"></th>
                          </tr>
                        </tfoot>
                      </table>
                    </div>

                    <div id="topeMaximo" style="color:red; text-align:right; padding:4px 0; font-weight:bold;"></div>

                    <div class="form-group row"><?php
                      if ($vista === 'venta') { ?>
                        <div class="col-md-2 mb-2">
                          <label class="col-form-label" for="det_ncm">N.C.M.</label>
                          <input id="det_ncm" type="text" maxlength="20" class="form-control" value="<?=escaparHtml($ncmDefault ?? '73.08.20.00')?>" placeholder="73.08.20.00">
                          <div class="mt-2 d-none" id="campoUnidadExportacionItem">
                            <label class="col-form-label" for="det_unidad_exportacion">Unidad para facturar(*)</label>
                            <select id="det_unidad_exportacion" class="form-control" data-catalogo-exportacion="unidades">
                              <option value="">Seleccione...</option>
                            </select>
                          </div>
                        </div><?php
                      } ?>
                      <div class="<?= $vista === 'venta' ? 'col-md-2' : 'col-md-3' ?> mb-2">
                        <label class="col-form-label">Concepto Contable(*)</label>
                          <select id="det_concepto" class="js-example-basic-single col-sm-12">
                            <option value="">Seleccione...</option>
                            <?php
                            $pdo = Database::connect();
                            $q = $pdo->prepare("SELECT cc.id, cc.descripcion, ti.tasa as tasa
                                                     FROM conceptos_contables cc 
                                                     LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva 
                                                     ORDER BY cc.descripcion");
                            $q->execute();
                            while ($f = $q->fetch(PDO::FETCH_ASSOC)) {
                              $tasaOpcion = '';
                              if ($f['tasa'] !== null) {
                                $tasaOpcion = (string)$f['tasa'];
                              } ?>
                              <option value="<?=(int)$f['id']?>" data-tasa="<?=escaparHtml($tasaOpcion)?>"><?=escaparHtml($f['descripcion'])?></option><?php
                            }
                            $tasasCompra = $pdo->query('SELECT id, tasa FROM tipos_iva ORDER BY tasa')->fetchAll(PDO::FETCH_ASSOC);
                            Database::disconnect();
                            ?>
                          </select>
                          <small id="iva-info" class="text-info"></small>
                            <div id="asignar_iva_compra" class="d-none mt-1">
                              <div class="input-group input-group-sm">
                                <div class="input-group-prepend">
                                  <label for="alicuota_compra" class="input-group-text border-0">IVA</label>
                                </div>
                                <select id="alicuota_compra" class="form-control">
                                  <option value="">Elegir</option><?php
                                  foreach ($tasasCompra as $tasaCompra) { ?>
                                    <option value="<?=(int)$tasaCompra['id']?>" data-tasa="<?=escaparHtml((string)$tasaCompra['tasa'])?>"><?=escaparHtml((string)$tasaCompra['tasa'])?>%</option><?php
                                  } ?>
                                </select>
                                <div class="input-group-append">
                                  <button type="button" class="btn btn-primary btn-sm" id="guardar_iva_compra">Aplicar</button>
                                </div>
                              </div>
                            </div>
                      </div>
                      <div class="<?= $vista === 'venta' ? 'col-md-3' : 'col-md-3' ?> mb-2">
                        <label class="col-form-label">Descripción</label>
                        <textarea id="det_descripcion" class="form-control" rows="3" placeholder="Texto a mostrar impreso en la factura"></textarea>
                      </div>
<?php if ($vista === 'venta' || ($vista === 'compra' && !empty($imputacionesOC))): ?>
                      <?php
                        $imputacionesOC = $imputacionesOC ?? [];
                        $ocMap = [];
                        if (!empty($ocVinculadas)) {
                          foreach ($ocVinculadas as $ov) $ocMap[$ov['id_compra']] = $ov['nro_oc'];
                        }
                        if ($vista === 'compra'):
                          $ocIdsUnicos = array_unique(array_column($imputacionesOC, 'id_compra'));
                          $ocIdsFaltantes = array_diff($ocIdsUnicos, array_keys($ocMap));
                          if (!empty($ocIdsFaltantes)) {
                            $pdoMap = Database::connect();
                            $placeholders = implode(',', array_fill(0, count($ocIdsFaltantes), '?'));
                            $qMap = $pdoMap->prepare("SELECT id, nro_oc FROM compras WHERE id IN ($placeholders)");
                            $qMap->execute(array_values($ocIdsFaltantes));
                            while ($r = $qMap->fetch(PDO::FETCH_ASSOC)) $ocMap[$r['id']] = $r['nro_oc'];
                            Database::disconnect();
                          }
                        endif;
                      ?>
                      <div class="<?= $vista === 'venta' ? 'col-md-3' : 'col-md-3' ?> mb-2">
                        <label class="col-form-label">Imputaciones</label>
                        <?php
                          $dataOptions = [];
                          if ($vista === 'compra') {
                            $dataOptions = array_map(function($imp) use ($ocMap) {
                              $nro = $ocMap[$imp['id_compra']] ?? $imp['id_compra'];
                              $rest = (float)($imp['restante'] ?? $imp['oc_cantidad']);
                              $concepto = (string)($imp['concepto'] ?? '');
                              return [
                                'value' => $imp['id'],
                                'text' => "OC #{$nro} - {$concepto} (queda " . number_format($rest, 2) . " de " . number_format($imp['oc_cantidad'], 2) . ")",
                                // Se viaja explícito para no depender del texto visible
                                'concepto_text' => $concepto,
                                'restante' => $rest,
                                'oc_precio' => (float)$imp['oc_precio'],
                                'nro_oc' => $nro,
                                'done' => $rest <= 0
                              ];
                            }, $imputacionesOC);
                          }
                        ?>
                        <select id="det_imputaciones" class="js-example-basic-multiple col-sm-12" multiple="multiple" data-all-options='<?= htmlspecialchars(json_encode($dataOptions, JSON_UNESCAPED_UNICODE)) ?>'>
                        </select>
                      </div>
                      <?php endif; ?>
                      <div class="<?= $vista === 'venta' ? 'col-md-2' : 'col-md-3' ?> mb-2">
                        <label class="col-form-label">Descuento (%)</label>
                        <div class="input-group" style="max-width:150px;">
                          <input id="det_descuento" type="number" min="0" max="100" step="0.01" class="form-control" value="0">
                          <div class="input-group-append"><span class="input-group-text">%</span></div>
                        </div>
                      </div>
                    </div>

                    <div id="imp-sub-lines" style="padding:8px 0;"></div>

                    <input type="hidden" id="ocTotalData" value="<?= (float)($ocTotal ?? 0) ?>">

                    <div class="form-group row">
                      <div class="col-sm-9 offset-sm-3">
                        <button type="button" class="btn btn-success" id="btnAgregarDetalle">Agregar Ítem</button>
                        <button type="button" class="btn btn-light ml-2" id="btnCancelarDetalle" style="display:none;">Cancelar</button>
                      </div>
                    </div>

                  </div>
                </div>

                <!-- CARD 3 - RETENCIONES / PERCEPCIONES -->
                <div class="card" id="seccionRetencionesFactura">
                  <div class="card-header">
                    <h5><?= $vista === 'venta' ? 'Percepciones de Factura de Venta' : 'Retenciones de Factura de Compra' ?> <span id="countRetenciones"></span></h5>
                  </div>
                  <div class="card-body">

                    <div id="contenedorTablaRetenciones" class="table-responsive" style="display:none; background:#fff;">
                      <table class="table table-bordered table-sm" id="tablaRetenciones">
                        <thead>
                          <tr>
                            <th>#</th>
                            <th>Régimen</th>
                            <th>Base imponible</th>
                            <th>%</th>
                            <th><?= $vista === 'venta' ? 'Percepción' : 'Retención' ?></th>
                            <th>Acciones</th>
                          </tr>
                        </thead>
                        <tbody></tbody>
                        <tfoot>
                          <tr>
                            <th colspan="4" class="text-right">Total:</th>
                            <th id="totalRetenciones">$ 0.00</th>
                            <th></th>
                          </tr>
                        </tfoot>
                      </table>
                    </div>

                    <div class="form-group row align-items-end">
                      <div class="<?=escaparHtml($claseColumnaRegimen)?>">
                        <label class="col-form-label" for="ret_regimen">Régimen de Facturación(*)</label>
                        <select id="ret_regimen" class="js-example-basic-single col-sm-12">
                          <option value="">Seleccione...</option><?php
                          foreach ($regimenesDisponibles as $f) { ?>
                            <option value="<?=(int)$f['id']?>" data-porcentaje="<?=(float)$f['porcentaje']?>" data-signo="<?=(int)$f[$signoCampoRegimen]?>"><?=escaparHtml($f['regimen'])?> (<?=number_format((float)$f['porcentaje'], 2, ',', '.')?>%)</option><?php
                          } ?>
                        </select>
                      </div>
                      <div class="<?=escaparHtml($claseColumnaBaseRegimen)?>">
                        <label class="col-form-label" for="ret_base">Base imponible(*)</label>
                        <div class="input-group">
                          <input id="ret_base" type="number" step="0.01" min="0" class="form-control" placeholder="Base imponible">
                          <div class="input-group-append">
                            <input id="ret_porcentaje" type="number" step="0.01" min="0" class="form-control" placeholder="%" aria-label="Porcentaje del régimen" style="max-width:70px;">
                          </div>
                        </div>
                      </div>
                      <div class="<?=escaparHtml($claseColumnaMontoRegimen)?>">
                        <label class="col-form-label" for="ret_monto"><?php
                          if ($vista === 'venta') { ?>Percepción(*)<?php
                          } else { ?>Retención(*)<?php
                          } ?></label>
                        <div class="input-group">
                          <div class="input-group-prepend">
                            <span class="input-group-text">$</span>
                          </div>
                          <input id="ret_monto" type="number" step="0.01" class="form-control" placeholder="Monto <?= $vista === 'venta' ? 'percepción' : 'retención' ?>">
                        </div>
                      </div><?php
                      if ($vista === 'venta') {
                        $tratamientoRegimenEnFila = true;
                        include __DIR__ . '/formularioTratamientoRegimenFactura.php';
                      } ?>
                    </div>

                    <div class="form-group row">
                      <div class="col-sm-9 offset-sm-3">
                        <button type="button" class="btn btn-success" id="btnAgregarRetencion"><?= $vista === 'venta' ? 'Agregar Percepción' : 'Agregar Retención' ?></button>
                        <button type="button" class="btn btn-light ml-2" id="btnCancelarRetencion" style="display:none;">Cancelar</button>
                      </div>
                    </div>

                  </div>
                </div>

                <!-- CARD OBSERVACIONES -->
                <div class="card">
                  <div class="card-header">
                    <h5>Datos pie de factura</h5>
                  </div>
                  <div class="card-body">
                    <div class="form-group row mb-0">
                      <div class="col-sm-12">
                        <textarea name="observaciones" class="form-control" rows="3" placeholder="Texto o notas para el pie de factura"><?= $fv('observaciones') ?></textarea>
                      </div>
                    </div>
                  </div>
                </div>

                <?php if ($vista === 'venta'): ?>
                <div class="card">
                  <div class="card-header"><h5>Leyenda impositiva</h5></div>
                  <div class="card-body">
                    <div class="form-group">
                      <!-- <label for="leyenda_impositiva">Leyenda impositiva</label> -->
                      <?php $leyendaValue = $_POST['leyenda_impositiva'] ?? ($facturaData['leyenda_impositiva'] ?? ''); ?>
                      <textarea name="leyenda_impositiva" id="leyenda_impositiva" class="form-control" rows="2" maxlength="1000"><?= htmlspecialchars((string)$leyendaValue, ENT_QUOTES, 'UTF-8') ?></textarea>
                      <small class="form-text text-muted">Se completa automáticamente con los importes de la factura. Puede editarla o regenerarla.</small>
                      <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="regenerarLeyenda">Regenerar leyenda</button>
                    </div>
                  </div>
                </div>
                <?php endif; ?>

                <!-- CARD 4 - RESUMEN Y GUARDAR -->
                <div class="card">
                  <div class="card-header">
                    <h5>Resumen</h5>
                  </div>
                  <div class="card-body">
                    <div class="row">
                      <div class="col-md-5 ml-auto">
                        <table class="table table-sm table-borderless mb-0">
                          <tr><td class="text-right">Subtotal:</td><td class="text-right" id="granSubtotal">$ 0.00</td></tr>
                          <?php if ($vista === 'venta' || $vista === 'compra'): ?>
                            <tr><td class="text-right">IVA:</td><td class="text-right" id="granIva">$ 0.00</td></tr>
                          <?php endif; ?>
                          <tr id="resumenRetencionesFactura">
                            <td class="text-right"><?php
                              if ($vista === 'venta') { ?>Percepciones:<?php
                              } else { ?>Retenciones:<?php
                              } ?></td>
                            <td class="text-right" id="granRetenciones">$ 0.00</td>
                          </tr>
                          <tr class="font-weight-bold" style="border-top: 2px solid #000;"><td class="text-right">Total:</td><td class="text-right" id="granTotal">$ 0.00</td></tr>
                        </table>
                      </div>
                    </div>
                  </div>
                  <div class="card-footer">
                    <div class="col-sm-9 offset-sm-3">
                        <?php if ($vista === 'venta'): ?>
                        <button type="button" class="btn btn-outline-primary d-none" id="btnVistaPreviaFacturaVenta" hidden>
                          Descargar vista previa PDF
                        </button>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary" name="btn_definitivo" value="1">
                          <?php
                          if ($vista === 'venta' && FacturacionARCA::habilitada()) { ?>Emitir y guardar definitivo<?php
                          } elseif ($vista === 'venta') { ?>Guardar definitivo sin emisión ARCA<?php
                          } else { ?>Guardar Definitivo<?php
                          } ?>
                        </button>
                        <button type="submit" class="btn btn-secondary" name="btn_temporal" value="1"<?php
                          if ($vista === 'venta') { ?> formnovalidate<?php
                          } ?>>
                          Guardar Temporal
                        </button>
                      <a href="<?= $vista === 'venta' ? 'listarFacturasVenta.php' : 'listarFacturasCompra.php' ?>"
                        class="btn btn-light">
                        <?= $vista === 'venta' ? 'Volver al Listado' : 'Volver' ?>
                      </a>
                    </div>
                  </div>
                </div>

              </div>
            </div>
          </form>

        </div>
      </div>
      <?php include("footer.php"); ?>
    </div>
  </div>

  <div class="modal fade" id="modalAvisoFactura" tabindex="-1" role="dialog" aria-labelledby="tituloAvisoFactura" aria-hidden="true">
    <div class="modal-dialog" role="document">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="tituloAvisoFactura">Aviso</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
        <div class="modal-body">
          <div id="mensajeAvisoFactura" style="white-space: pre-line;"></div>
          <div id="importesAvisoFactura" class="d-none mt-3">
            <div class="d-flex justify-content-between">
              <span>Subtotal de ítems con descuentos</span>
              <span id="importeAvisoSubtotal" class="text-right text-nowrap ml-3"></span>
            </div>
            <div class="d-flex justify-content-between">
              <span>IVA</span>
              <span id="importeAvisoIva" class="text-right text-nowrap ml-3"></span>
            </div>
            <div class="d-flex justify-content-between">
              <span>Percepciones y otros conceptos</span>
              <span id="importeAvisoOtros" class="text-right text-nowrap ml-3"></span>
            </div>
            <div class="d-flex justify-content-between font-weight-bold">
              <span>Total previsto de la factura</span>
              <span id="importeAvisoTotal" class="text-right text-nowrap ml-3"></span>
            </div>
            <div id="cierreAvisoFactura" class="mt-3"></div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" id="cancelarAvisoFactura" class="btn btn-light d-none" data-dismiss="modal">Cancelar</button>
          <button type="button" id="aceptarAvisoFactura" class="btn btn-primary" data-dismiss="modal">Aceptar</button>
        </div>
      </div>
    </div>
  </div>

  <script src="assets/js/jquery-3.2.1.min.js"></script>
  <script src="assets/js/bootstrap/popper.min.js"></script>
  <script src="assets/js/bootstrap/bootstrap.js"></script>
  <script src="assets/js/avisos-factura.js?v=<?=filemtime(__DIR__ . '/assets/js/avisos-factura.js')?>"></script>
  <script src="assets/js/icons/feather-icon/feather.min.js"></script>
  <script src="assets/js/icons/feather-icon/feather-icon.js"></script>
  <script src="assets/js/sidebar-menu.js"></script>
  <script src="assets/js/config.js"></script>
  <script src="assets/js/chat-menu.js"></script>
  <script src="assets/js/tooltip-init.js"></script>
  <script src="assets/js/script.js"></script>
    <script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
    <script src="assets/js/cotizacion-dolar.js?v=<?=filemtime(__DIR__ . '/assets/js/cotizacion-dolar.js')?>"></script>

  <?php if ($vista === 'compra'): ?>
  <script src="assets/js/typeahead/handlebars.js"></script>
  <script src="assets/js/typeahead/typeahead.bundle.js"></script>
  <script src="assets/js/typeahead/typeahead.custom.js"></script>
  <script src="assets/js/typeahead-search/handlebars.js"></script>
  <script src="assets/js/typeahead-search/typeahead-custom.js"></script>
  <?php endif; ?>

  <?php if ($vista === 'compra') {
    include 'plantillaDetalleFacturaCompra.php'; ?>
    <script src="assets/js/detalle-factura-compra.js"></script><?php
  } ?>
  <script>
    var mensajeAlicuotaCeroPendiente = <?=json_encode(mensajeAlicuotaCeroPendiente(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    function htmlEsc(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    var detalles = [];
    var retenciones = [];
    var documentosClientesFactura = <?=json_encode($documentosClientesFactura, JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;

    function informarIdentificacionCliente(totalFactura) {
      var estado = $('#estadoIdentificacionCliente');
      var cliente = documentosClientesFactura[$('#id_cuenta_destino').val()];
      estado.text('').data('bloquea-emision', false).removeClass('text-danger').addClass('text-muted');
      if (!cliente || cliente.condicion_iva !== 5 || $('#id_tipo_comprobante').val() === '19') {
        return;
      }
      var numero = String(cliente.numero || '').replace(/[ .-]/g, '');
      var sinIdentificacion = !numero || /^0+$/.test(numero);
      var cotizacion = parseFloat($('#cotizacion').val()) || 1;
      if (sinIdentificacion && Math.round(totalFactura * cotizacion * 100) >= 1000000000) {
        estado.text('Desde $10.000.000 debe identificar al consumidor final en la ficha del cliente.')
          .data('bloquea-emision', true).removeClass('text-muted').addClass('text-danger');
      } else if (sinIdentificacion) {
        estado.text('Identificación opcional para este importe. Si solicita deducción en Ganancias, registre su CUIT en la cuenta.');
      }
    }
    var editIndex = -1;
    var editRetencionIndex = -1;
    var calculoIvaIncompletoVenta = false;
    var leyendaManual = $('#leyenda_impositiva').length > 0 && $('#leyenda_impositiva').val().trim() !== '';
    var monedaSimbolo = "<?= !empty($monedaLabel) ? htmlspecialchars($monedaLabel) : '$' ?>";
    var PROYECTO_DETALLE = "<?= !empty($proyectoLabel) ? htmlspecialchars(preg_replace('/:\s*.*$/', '', $proyectoLabel)) : '' ?>";

    function actualizarProyectoDetalle() {
      if (PROYECTO_DETALLE) return;
      var opt = $('#id_proyecto option:selected');
      var txt = opt.text() || '';
      var idx = txt.indexOf(':');
      PROYECTO_DETALLE = idx > 0 ? txt.substring(0, idx).trim() : '';
    }

    <?php if ($vista === 'compra'): ?>
    function jsRecargar() {
      document.location.href = "nuevaFacturaCompra.php?oc=" + document.getElementById('id_orden_compra').value;
    }
    <?php endif; ?>

    function formatNumber(value) {
      return value.toLocaleString('es-AR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    }

    function formatearImporteFactura(importe, moneda) {
      return moneda + ' ' + formatNumber(importe);
    }

    function totalDetalleValue() {
      return parseFloat($('#totalDetalle').attr('data-raw')) || 0;
    }

    function seleccionarUnidadExportacionItem(valor) {
      var select = document.getElementById('det_unidad_exportacion');
      if (!select) {
        return;
      }
      if (valor === null || valor === undefined) {
        valor = '';
      }
      valor = String(valor);
      if (valor !== '' && !Array.from(select.options).some(function(opcion) {
        return opcion.value === valor;
      })) {
        select.add(new Option(valor, valor));
      }
      select.value = valor;
    }

    function cambiarIvaFactura(indice, usarActual) {
      var item = detalles[indice];
      if (!item) {
        return;
      }
      if (usarActual) {
        var tasa = parseFloat($('#det_concepto option[value="' + item.id_concepto + '"]').data('tasa'));
        if (!Number.isFinite(tasa) || tasa < 0) {
          mostrarAvisoFactura('No se puede utilizar esta alícuota.');
          return;
        }
        if (tasa === 0) {
          mostrarAvisoFactura(mensajeAlicuotaCeroPendiente);
          return;
        }
        item.usar_tasa_actual = true;
        item.tasa_actual_elegida = tasa;
      } else {
        delete item.usar_tasa_actual;
        delete item.tasa_actual_elegida;
      }
      renderDetalles();
    }
    function renderDetalles() {
      actualizarProyectoDetalle();
      var tbody = $('#tablaDetalles > tbody');
      tbody.empty();
      var total = 0;

      if (detalles.length === 0) {
        $('#contenedorTablaDetalles').hide();
        $('#countDetalles').text('');
      } else {
        $('#contenedorTablaDetalles').show();
        detalles.forEach(function(item, i) {
          var impsData = item.imputaciones_data || [];
          var totalCant = 0, totalSubImp = 0;
          impsData.forEach(function(imp) {
            totalCant += parseFloat(imp.cantidad || 0);
            totalSubImp += parseFloat(imp.cantidad || 0) * parseFloat(imp.precio || 0);
          });
          var porcDesc = parseFloat(item.porcentaje_descuento || 0);
          var sub = 0;
          <?php if ($vista === 'venta') { ?>
          sub = calcularTotalesVenta([item]).subtotal;
          <?php } ?>
          total += sub;

          var imputacionesHtml = '';
          <?php if ($vista === 'venta') { ?>
          if (impsData.length > 0) {
            imputacionesHtml = '<table class="table table-sm table-borderless mb-0" style="font-size:12px;background:none;"><thead><th style="padding: 0 2px;">Concepto</th><th style="text-align:right; padding: 0 2px;">Cant.</th><th style="text-align:right; padding: 0 2px;">Precio</th><th style="text-align:right; padding: 0 2px;">Subtotal</th></thead>';
            impsData.forEach(function(imp) {
              var subImp = parseFloat(imp.cantidad||0) * parseFloat(imp.precio||0);
              // El prefijo "OC #" solo aplica a facturas de compra; en venta nro_oc viene vacío
              var prefijoOC = imp.nro_oc ? 'OC #' + imp.nro_oc + ' - ' : '';
              imputacionesHtml += '<tr>';
              imputacionesHtml += '<td style="padding:2px 4px;">' + prefijoOC + htmlEsc(imp.concepto_text) + '</td>';
              imputacionesHtml += '<td style="padding:2px 4px;text-align:right;">' + parseFloat(imp.cantidad||0).toFixed(2) + '</td>';
              imputacionesHtml += '<td style="padding:2px 4px;text-align:right;">' + monedaSimbolo + ' ' + formatNumber(parseFloat(imp.precio||0)) + '</td>';
              imputacionesHtml += '<td style="padding:2px 4px;text-align:right;">' + monedaSimbolo + ' ' + formatNumber(subImp) + '</td>';
              imputacionesHtml += '</tr>';
            });
            imputacionesHtml += '</table>';
          } else if (item.imputaciones_text && item.imputaciones_text.length) {
            imputacionesHtml = item.imputaciones_text.join('<br>');
          }
          <?php } ?>

          var ncmTd = '';
          var unidadHtml = '';
          var avisoIva = '';
          if (item.id && item.tasa_iva !== null && item.tasa_iva !== undefined) {
            var tasaGuardada = parseFloat(item.tasa_iva);
            var tasaVigente = parseFloat($('#det_concepto option[value="' + item.id_concepto + '"]').data('tasa'));
            if (Number.isFinite(tasaGuardada) && Number.isFinite(tasaVigente) && tasaGuardada !== tasaVigente) {
              var tasaAplicada = tasaGuardada;
              if (item.usar_tasa_actual) {
                tasaAplicada = tasaVigente;
              }
              avisoIva = '<div class="alert alert-warning p-2 mt-1 mb-0">IVA guardado: ' + tasaGuardada.toFixed(2) + '%. IVA actual: ' + tasaVigente.toFixed(2) + '%. Aplicado: ' + tasaAplicada.toFixed(2) + '%.</div>';
              var permiteTasaVigente = tasaVigente > 0;
              if (permiteTasaVigente && !item.usar_tasa_actual) {
                avisoIva += '<button type="button" class="btn btn-outline-primary btn-sm mt-1" onclick="cambiarIvaFactura(' + i + ', true)">Usar ' + tasaVigente.toFixed(2) + '%</button>';
              } else if (item.usar_tasa_actual) {
                avisoIva += '<button type="button" class="btn btn-outline-secondary btn-sm mt-1" onclick="cambiarIvaFactura(' + i + ', false)">Volver a ' + tasaGuardada.toFixed(2) + '%</button>';
              } else {
                avisoIva += '<div class="alert alert-warning p-2 mt-1 mb-0">' + htmlEsc(mensajeAlicuotaCeroPendiente) + '</div>';
              }
            }
          }
          <?php if ($vista === 'venta'): ?>
          ncmTd = '<td>' + htmlEsc(item.ncm || <?= json_encode($ncmDefault ?? '73.08.20.00') ?>) + '</td>';
          if ($('#id_tipo_comprobante').val() === '19' && item.unidad_medida_exportacion !== null && item.unidad_medida_exportacion !== undefined) {
            var unidadTexto = String(item.unidad_medida_exportacion);
            var opcionUnidad = $('#det_unidad_exportacion option').filter(function() {
              return this.value === String(item.unidad_medida_exportacion);
            });
            if (opcionUnidad.length) {
              unidadTexto = opcionUnidad.first().text();
            }
            unidadHtml = '<div class="small text-muted">Unidad para facturar: ' + htmlEsc(unidadTexto) + '</div>';
          }
          <?php endif; ?>

          <?php if ($vista === 'compra') { ?>
          var filaCompra = DetalleFacturaCompra.crearFila(item, i, {
            moneda: monedaSimbolo,
            editar: editarDetalle,
            quitar: quitarDetalle
          });
          filaCompra.querySelector('.detalle-concepto').insertAdjacentHTML('beforeend', avisoIva);
          tbody.append(filaCompra);
          <?php } else { ?>
          tbody.append(
            '<tr>' +
            '<td>' + (i + 1) + '</td>' +
            ncmTd +
            '<td>' + htmlEsc(item.concepto_text) + avisoIva + '</td>' +
            '<td>' + (PROYECTO_DETALLE ? htmlEsc(PROYECTO_DETALLE) + ' ' : '') + (item.descripcion ? htmlEsc(item.descripcion) : '') + unidadHtml + '</td>' +
            '<td>' + imputacionesHtml + '</td>' +
            '<td class="text-right">' + monedaSimbolo + ' ' + formatNumber(totalSubImp) + '</td>' +
            '<td class="text-right">' + porcDesc.toFixed(2) + '%</td>' +
            '<td class="text-right subtotal-detalle">' + monedaSimbolo + ' ' + formatNumber(sub) + '</td>' +
            '<td><img src="img/icon_modificar.png" onclick="editarDetalle(' + i + ')" style="cursor:pointer" width="24" height="25" border="0" alt="Modificar/Anular" title="Modificar/Anular">&nbsp;<a href="javascript:void(0)" onclick="quitarDetalle(' + i + ')"><img src="img/icon_baja.png" width="24" height="25" border="0" alt="Eliminar" title="Eliminar"></a></td>' +
            '</tr>'//<a href="javascript:void(0)" onclick="editarDetalle(' + i + ')"><i data-feather="edit" style="color:#000;"></i></a>
          );
          <?php } ?>
        });
        $('#countDetalles').text('(' + detalles.length + ')');
        if (typeof feather !== 'undefined') { feather.replace(); }
      }

      $('#totalDetalle').text(monedaSimbolo + ' ' + formatNumber(total)).attr('data-raw', total);

      var ocTotal = parseFloat($('#ocTotalData').val()) || 0;
      if (ocTotal > 0) {
        $('#topeMaximo').text('(*)Tope Maximo Recomendado: ' + monedaSimbolo + ' ' + formatNumber(ocTotal - total));
      } else {
        $('#topeMaximo').text('');
      }

      $('#detalles_json').val(JSON.stringify(detalles));

      actualizarGranTotal();
    }

    function retencionesFacturaActual() {
      // Conserva lo cargado para recuperarlo si se vuelve a una factura local.
      if (document.getElementById('datosExportacion') && $('#id_tipo_comprobante').val() === '19') {
        return [];
      }
      return retenciones;
    }

    function renderRetenciones() {
      var tbody = $('#tablaRetenciones tbody');
      tbody.empty();
      var total = 0;
      var retencionesAplicables = retencionesFacturaActual();

      if (retencionesAplicables.length === 0) {
        $('#contenedorTablaRetenciones').hide();
        $('#countRetenciones').text('');
      } else {
        $('#contenedorTablaRetenciones').show();
        retencionesAplicables.forEach(function(item, i) {
          total += item.monto;
          var base = item.base || (item.porcentaje > 0 ? item.monto / (item.porcentaje / 100) : item.monto);
          tbody.append(
            '<tr>' +
            '<td>' + (i + 1) + '</td>' +
            '<td>' + htmlEsc(item.regimen_text) + '</td>' +
            '<td>' + monedaSimbolo + ' ' + formatNumber(parseFloat(base)) + '</td>' +
            '<td>' + parseFloat(item.porcentaje || 0).toFixed(2) + '%</td>' +
            '<td>' + monedaSimbolo + ' ' + formatNumber(parseFloat(item.monto)) + '</td>' +
            '<td><img src="img/icon_modificar.png" onclick="editarRetencion(' + i + ')" style="cursor:pointer" width="24" height="25" border="0" alt="Modificar/Anular" title="Modificar/Anular">&nbsp;<a href="javascript:void(0)" onclick="quitarRetencion(' + i + ')"><img src="img/icon_baja.png" width="24" height="25" border="0" alt="Eliminar" title="Eliminar"></a></td>' +
            '</tr>'
          );
        });
        $('#countRetenciones').text('(' + retencionesAplicables.length + ')');
      }

      $('#totalRetenciones').text(monedaSimbolo + ' ' + formatNumber(total));
      $('#retenciones_json').val(JSON.stringify(retencionesAplicables));

      actualizarGranTotal();
      if (typeof feather !== 'undefined') { feather.replace(); }
    }

    function quitarDetalle(index) {
      var item = detalles[index];
      // Add back imputaciones to select2 (only if not already present)
      agregarOpcionesImputaciones(idsImputacionDeDetalle(item));
      // Reset editing state if the removed item was being edited
      if (editIndex === index) {
        editIndex = -1;
        $('#btnAgregarDetalle').text('Agregar Ítem');
        $('#btnCancelarDetalle').hide();
        $('#det_concepto').val('').trigger('change');
        $('#det_descripcion').val('');
        $('#det_descuento').val(0);
        $('#imp-sub-lines').empty();
      }
      detalles.splice(index, 1);
      renderDetalles();
    }

    // Vuelca a #det_imputaciones las opciones de una lista de ids (o de objetos con id_cd),
    // tomándolas de data-all-options con fallback a imputaciones_data guardada. No duplica.
    // Las de distinta moneda que la factura quedan deshabilitadas (visibles, no elegibles),
    // salvo forzarHabilitadas (edición de un ítem que ya es parte de la factura).
    function agregarOpcionesImputaciones(ids, forzarHabilitadas) {
      var select = $('#det_imputaciones');
      if (!ids || ids.length === 0) return;
      var opts = JSON.parse(select.attr('data-all-options') || '[]');
      ids.forEach(function (idv) {
        var idCd = (typeof idv === 'object' && idv !== null) ? (idv.id_cd || idv) : idv;
        if (idCd == null || idCd === '') return;
        var $exist = select.find('option[value="' + idCd + '"]');
        var found = opts.find(function (o) { return o.value == idCd; });
        if ($exist.length > 0) {
          if (forzarHabilitadas) {
            $exist.prop('disabled', false);
          } else if (found) {
            $exist.prop('disabled', !imputacionHabilitadaPorMoneda(found.id_moneda));
          }
          return;
        }
        var texto, valor, deshab;
        if (found) {
          texto = found.full_text || found.text;
          valor = found.value;
          deshab = !forzarHabilitadas && !imputacionHabilitadaPorMoneda(found.id_moneda);
        } else {
          // Fallback: la opción aún no llegó por ajax (edit rápido) — usar el dato guardado.
          // Ya es parte de la factura, se agrega habilitada.
          var fb = null;
          (detalles || []).forEach(function (d) {
            (d.imputaciones_data || []).forEach(function (imp) {
              if (imp.id_cd == idCd) { fb = imp; }
            });
          });
          if (!fb) return;
          texto = fb.concepto_text || ('CA #' + idCd);
          valor = idCd;
          deshab = false;
          opts.push({ value: idCd, text: texto, concepto_text: fb.concepto_text || texto, restante: fb.restante != null ? fb.restante : 1, oc_precio: fb.oc_precio != null ? fb.oc_precio : (fb.precio || 0), id_moneda: '', moneda: '' });
          select.attr('data-all-options', JSON.stringify(opts));
        }
        var optEl = new Option(texto, valor, false, false);
        optEl.disabled = !!deshab;
        select.append(optEl);
      });
      try { select.trigger('change.select2'); } catch (e) {}
    }

    // Moneda de la factura (hidden bloqueado o select editable). '' si aún no elegida.
    function monedaFacturaActual() {
      var v = $('#id_moneda').val();
      return (v === undefined || v === null) ? '' : String(v);
    }

    // ¿El CA puede imputarse en esta factura? Compara por id_moneda.
    function imputacionHabilitadaPorMoneda(idMonedaCA) {
      var monedaFv = monedaFacturaActual();
      if (!monedaFv) return true;
      if (idMonedaCA === undefined || idMonedaCA === null || idMonedaCA === '') return true;
      return String(idMonedaCA) === monedaFv;
    }

    // Re-aplica disabled por moneda a las opciones actuales; saca de la selección
    // las que queden deshabilitadas (conservando lo tipeado en las restantes).
    function refrescarDisabledImputaciones() {
      var select = $('#det_imputaciones');
      if (!select.length) return;
      var opts = JSON.parse(select.attr('data-all-options') || '[]');
      var optMap = {};
      opts.forEach(function (o) { optMap[o.value] = o; });
      var seleccion = select.val() || [];
      var nuevaSel = [];
      seleccion.forEach(function (val) {
        var o = optMap[val];
        if (o ? imputacionHabilitadaPorMoneda(o.id_moneda) : true) {
          nuevaSel.push(val);
        }
      });
      select.find('option').each(function () {
        var val = $(this).attr('value');
        var o = optMap[val];
        $(this).prop('disabled', o ? !imputacionHabilitadaPorMoneda(o.id_moneda) : false);
      });
      try { select.trigger('change.select2'); } catch (e) {}
      if (nuevaSel.length !== seleccion.length) {
        var guardados = [];
        $('#imp-sub-lines .imp-sub-row').each(function () {
          guardados.push({
            id_cd: parseInt($(this).data('cd-id')),
            concepto_text: $(this).find('.imp-sub-label').text().trim(),
            cantidad: parseFloat($(this).find('.imp-sub-cant').val()) || 0,
            precio: parseFloat($(this).find('.imp-sub-prec').val()) || 0
          });
        });
        select.val(nuevaSel);
        var items2 = [];
        nuevaSel.forEach(function (id) {
          var o = optMap[id];
          if (o) {
            items2.push({
              id_cd: o.value,
              concepto_text: o.concepto_text || o.text,
              nro_oc: o.nro_oc || '',
              restante: (o.restante != null) ? o.restante : 0,
              oc_precio: o.oc_precio || 0
            });
          }
        });
        buildSubLines(items2, guardados);
      }
    }

    // Extrae los ids de imputación de un detalle, tolerate que vengan como ids sueltos
    // o como objetos {id_cd}.
    function idsImputacionDeDetalle(item) {
      if (!item) return [];
      var fuente = item.imputaciones_data || item.imputaciones || [];
      return fuente.map(function (idv) {
        return (typeof idv === 'object' && idv !== null) ? (idv.id_cd || idv) : idv;
      });
    }

    function buildSubLines(items, storedData) {
      var container = $('#imp-sub-lines');
      container.empty();
      if (!items || items.length === 0) return;

      var storedMap = {};
      if (storedData) {
        storedData.forEach(function(s) { storedMap[s.id_cd] = s; });
      }

      items.forEach(function(item) {
        var st = storedMap[item.id_cd] || {};
        var cant = st.cantidad || item.restante || 0;
        var prec = st.precio || item.oc_precio || 0;
        var sub = cant * prec;
        var label = ('') + htmlEsc(item.concepto_text);
        container.append(
          '<div class="row imp-sub-row align-items-center" data-cd-id="' + item.id_cd + '" data-nro-oc="' + (item.nro_oc || '') + '" data-monto="' + (item.oc_precio || 0) + '" style="margin:0 0 6px 0; padding:6px 0; border-bottom:1px solid #eee;">' +
          '<div class="col-md-5"><span class="imp-sub-label" style="font-size:13px;">' + label + '</span></div>' +
          '<div class="col-md-2"><span style="font-size:13px; color:#333; margin-right:6px;">Cant:</span><input type="number" step="0.01" min="0" class="form-control imp-sub-cant" style="display:inline-block; width:60%;" value="' + cant + '" data-restante="' + (item.restante || 0) + '"></div>' +
          '<div class="col-md-2"><span style="font-size:13px; color:#333; margin-right:6px;">Precio:</span><input type="number" step="0.01" min="0" class="form-control imp-sub-prec" style="display:inline-block; width:60%;" value="' + prec + '"></div>' +
          '<div class="col-md-3 text-right"><span class="imp-sub-subtotal" style="font-size:13px; font-weight:bold;">' + monedaSimbolo + ' ' + formatNumber(sub) + '</span></div>' +
          '</div>'
        );
      });
      container.append(
        '<div class="row" id="imp-sub-total-row" style="margin:0; padding:8px 0; border-top:2px solid #333;">' +
        '<div class="col-md-9 text-right font-weight-bold">Total Imputación:</div>' +
        '<div class="col-md-3 text-right"><span id="imp-sub-total-value" style="font-weight:bold;">' + monedaSimbolo + ' ' + formatNumber(0) + '</span></div>' +
        '</div>'
      );
      actualizarSubTotalesImputacion();
    }

    function actualizarSubTotalesImputacion() {
      var total = 0;
      $('#imp-sub-lines .imp-sub-row').each(function() {
        var cant = parseFloat($(this).find('.imp-sub-cant').val()) || 0;
        var prec = parseFloat($(this).find('.imp-sub-prec').val()) || 0;
        var sub = cant * prec;
        $(this).find('.imp-sub-subtotal').text(monedaSimbolo + ' ' + formatNumber(sub));
        total += sub;
      });
      $('#imp-sub-total-value').text(monedaSimbolo + ' ' + formatNumber(total));
    }

    function quitarRetencion(index) {
      if (editRetencionIndex === index) {
        editRetencionIndex = -1;
        $('#btnAgregarRetencion').text('Agregar Retención');
        $('#btnCancelarRetencion').hide();
        $('#ret_regimen').val('').trigger('change');
        $('#ret_base').val('');
        $('#ret_monto').val('');
        $('#ret_porcentaje').val('');

      }
      retenciones.splice(index, 1);
      renderRetenciones();
    }

    function editarRetencion(index) {
      if (editRetencionIndex >= 0 && editRetencionIndex !== index) {
        editRetencionIndex = -1;
        $('#btnAgregarRetencion').text('Agregar Retención');
        $('#btnCancelarRetencion').hide();
      }
      editRetencionIndex = index;
      var item = retenciones[index];
      var opt = $('#ret_regimen option[value="' + item.id_regimen + '"]');
      if (opt.length === 0) {
        var newOpt = new Option(item.regimen_text + ' (' + (parseFloat(item.porcentaje || 0).toFixed(2)) + '%)', item.id_regimen, false, false);
        $(newOpt).data('porcentaje', item.porcentaje || 0);
        $(newOpt).data('signo', item.signo || (item.monto < 0 ? 2 : 1));
        $('#ret_regimen').append(newOpt);
      }
      $('#ret_regimen').val(item.id_regimen).trigger('change');
      if (item.codigo_tributo_arca !== undefined) {
        $('#tipoTributoRegimen').val(String(item.codigo_tributo_arca));
      }
      $('#ret_base').val(item.base);
      $('#ret_monto').val(item.monto);
      $('#ret_porcentaje').val(item.porcentaje || 0);
      $('#btnAgregarRetencion').text('Modificar Retención');
      $('#btnCancelarRetencion').show();
    }

    <?php if ($vista === 'compra') { ?>
    var versionCalculoCompra = 0;
    function operacionCompra(datos) {
      datos.token = $('#csrf_compra').val();
      return $.ajax({
        url: 'operacionesFacturaCompra.php',
        method: 'POST',
        contentType: 'application/json',
        dataType: 'json',
        data: JSON.stringify(datos)
      });
    }
    <?php } ?>
    <?php if ($vista === 'venta') { ?>
    function calcularTotalesVenta(detallesCalculo) {
      var subTotal = 0;
      var ivaTotal = 0;
      var retTotal = retencionesFacturaActual().reduce(function(total, item) {
        return total + (parseFloat(item.monto) || 0);
      }, 0);
      var basesPorAlicuota = {};
      var letraFactura = ($('#id_tipo_comprobante option:selected').data('letra') || '').toString().toUpperCase();
      var esFacturaSinIva = ['C', 'E'].indexOf(letraFactura) !== -1;
      var ivaIncompleto = false;
      detallesCalculo.forEach(function(item) {
        var tasa = parseFloat($('#det_concepto option[value="' + item.id_concepto + '"]').data('tasa'));
        var tasaConceptoActual = tasa;
        if (item.id && item.tasa_iva !== null && item.tasa_iva !== undefined && !item.usar_tasa_actual) {
          tasa = parseFloat(item.tasa_iva);
        }
        if (item.usar_tasa_actual) {
          tasa = parseFloat(item.tasa_actual_elegida);
        }
        if (esFacturaSinIva) {
          tasa = 0;
        }
        if (!esFacturaSinIva && (!Number.isFinite(tasaConceptoActual) || !Number.isFinite(tasa) || tasa <= 0)) {
          ivaIncompleto = true;
        }
        var sub = 0;
        var impsData = item.imputaciones_data || [];
        if (impsData.length) {
          impsData.forEach(function(imp) {
            var importeImputacion = (parseFloat(imp.cantidad) || 0) * (parseFloat(imp.precio) || 0);
            sub += Math.round((importeImputacion + Number.EPSILON) * 100) / 100;
          });
        } else {
          sub = (parseFloat(item.cantidad) || 0) * (parseFloat(item.precio) || 0);
        }
        sub = Math.round((sub * (1 - (parseFloat(item.porcentaje_descuento) || 0) / 100) + Number.EPSILON) * 100) / 100;
        subTotal += sub;
        if (Number.isFinite(tasa)) {
          var clave = tasa.toFixed(4);
          basesPorAlicuota[clave] = (basesPorAlicuota[clave] || 0) + Math.round(sub * 100);
        }
      });
      Object.keys(basesPorAlicuota).forEach(function(tasa) {
        var t = parseFloat(tasa);
        if (t > 0) {
          ivaTotal += Math.round(basesPorAlicuota[tasa] * t / 100) / 100;
        }
      });
      ivaTotal = Math.round(ivaTotal * 100) / 100;
      return {
        subtotal: subTotal,
        iva: ivaTotal,
        otros: retTotal,
        total: subTotal + ivaTotal + retTotal,
        completo: !ivaIncompleto
      };
    }

    function obtenerPrevisionTotalFacturaVenta() {
      var detallesCalculo = detalles.slice();
      var concepto = $('#det_concepto').val();
      var descuento = parseFloat($('#det_descuento').val());
      var imputaciones = [];
      var importesValidos = true;
      $('#imp-sub-lines .imp-sub-row').each(function() {
        var cantidad = parseFloat($(this).find('.imp-sub-cant').val());
        var precio = parseFloat($(this).find('.imp-sub-prec').val());
        if (!Number.isFinite(cantidad) || !Number.isFinite(precio) || cantidad < 0 || precio < 0) {
          importesValidos = false;
          return;
        }
        if (cantidad > 0) {
          imputaciones.push({ cantidad: cantidad, precio: precio });
        }
      });
      if (!concepto || !imputaciones.length || !importesValidos || !Number.isFinite(descuento) || descuento < 0 || descuento > 100) {
        return calcularTotalesVenta(detallesCalculo);
      }
      var candidato = {
        id_concepto: concepto,
        porcentaje_descuento: descuento,
        imputaciones_data: imputaciones
      };
      if (editIndex >= 0 && detalles[editIndex] && String(detalles[editIndex].id_concepto) === String(concepto)) {
        candidato.id = detalles[editIndex].id;
        candidato.tasa_iva = detalles[editIndex].tasa_iva;
        candidato.usar_tasa_actual = detalles[editIndex].usar_tasa_actual;
        candidato.tasa_actual_elegida = detalles[editIndex].tasa_actual_elegida;
      }
      if (editIndex >= 0) {
        detallesCalculo[editIndex] = candidato;
      } else {
        detallesCalculo.push(candidato);
      }
      var prevision = calcularTotalesVenta(detallesCalculo);
      prevision.incluyePendiente = true;
      return prevision;
    }
    <?php } ?>

    function actualizarGranTotal() {
      var subTotal = 0;
      var retTotal = retencionesFacturaActual().reduce(function(total, item) {
        return total + (parseFloat(item.monto) || 0);
      }, 0);
      var ivaTotal = 0;
      <?php if ($vista === 'venta') { ?>
      var calculoVenta = calcularTotalesVenta(detalles);
      subTotal = calculoVenta.subtotal;
      retTotal = calculoVenta.otros;
      ivaTotal = calculoVenta.iva;
      calculoIvaIncompletoVenta = !calculoVenta.completo;
      $('#granIva').text(monedaSimbolo + ' ' + formatNumber(ivaTotal));
      $('#granSubtotal').text(monedaSimbolo + ' ' + formatNumber(subTotal));
      $('#granRetenciones').text(monedaSimbolo + ' ' + formatNumber(retTotal));
      var totalVenta = subTotal + ivaTotal + retTotal;
      $('#granTotal').text(monedaSimbolo + ' ' + formatNumber(totalVenta))
        .attr('data-raw', totalVenta).attr('data-completo', String(Number(!calculoIvaIncompletoVenta)));
      if (calculoIvaIncompletoVenta) {
        $('#granIva, #granTotal').text('-');
      }
      document.dispatchEvent(new Event('total-factura-venta-actualizado'));
      informarIdentificacionCliente(subTotal + ivaTotal + retTotal);
      <?php } else { ?>
      var version = ++versionCalculoCompra;
      operacionCompra({
        accion: 'calcular',
        detalles: detalles,
        retenciones: retencionesFacturaActual(),
        id_factura: parseInt($('#formFactura input[name="id_factura"]').val(), 10) || 0
      }).done(function(resultado) {
        if (version !== versionCalculoCompra) {
          return;
        }
        $('#granSubtotal').text(monedaSimbolo + ' ' + formatNumber(resultado.subtotal_gravado + resultado.subtotal_no_gravado));
        resultado.detalles.forEach(function(detalle, indice) {
          $('#tablaDetalles > tbody > tr').eq(indice).find('> .subtotal-detalle').text(monedaSimbolo + ' ' + formatNumber(detalle.subtotal));
        });
        $('#totalDetalle').text(monedaSimbolo + ' ' + formatNumber(resultado.subtotal_gravado)).attr('data-raw', resultado.subtotal_gravado);
        var ocTotal = parseFloat($('#ocTotalData').val()) || 0;
        if (ocTotal > 0) {
          $('#topeMaximo').text('(*)Tope Maximo Recomendado: ' + monedaSimbolo + ' ' + formatNumber(ocTotal - resultado.subtotal_gravado));
        }
        $('#granIva').text(monedaSimbolo + ' ' + formatNumber(resultado.iva));
        $('#granRetenciones').text(monedaSimbolo + ' ' + formatNumber(resultado.otros));
        $('#granTotal').text(monedaSimbolo + ' ' + formatNumber(resultado.total));
      }).fail(function(respuesta) {
        if (version !== versionCalculoCompra) {
          return;
        }
        $('#granSubtotal, #granIva, #granRetenciones, #granTotal').text('-');
        var mensaje = 'No se pudo calcular la factura.';
        if (respuesta.responseJSON && respuesta.responseJSON.error) {
          mensaje = respuesta.responseJSON.error;
        }
        $('#iva-info').text(mensaje);
      });
      <?php } ?>
      <?php if ($vista === 'venta'): ?>
      if (!leyendaManual) {
        var cotizacion = parseFloat($('#cotizacion').val()) || 1;
        var esDolar = $('#id_moneda option:selected').data('esusd') === true || $('#id_moneda option:selected').data('esusd') === 'true'
          || <?= esMonedaDolar((string)$monedaLabel) ? 'true' : 'false' ?>;
        var factor = esDolar ? cotizacion : 1;
        var totalFiscal = subTotal + ivaTotal;
        $('#leyenda_impositiva').val('A los fines impositivos Importe Neto $ ' + formatNumber(subTotal * factor)
          + ', IVA $ ' + formatNumber(ivaTotal * factor) + ' y el Total $ ' + formatNumber(totalFiscal * factor) + '.');
      }
      <?php endif; ?>
    }

    <?php if ($vista === 'venta'): ?>
    $('#leyenda_impositiva').on('input', function() { leyendaManual = true; });
    $('#regenerarLeyenda').on('click', function() {
      leyendaManual = false;
      actualizarGranTotal();
    });
    $('#cotizacion, #id_moneda').on('input change', function() { actualizarGranTotal(); });
    <?php endif; ?>

    // Letra derivada del tipo de comprobante (el alta ya no pide letra).
    // Convención de ids igual a la eliminada tabla letras_comprobante.
    var mapaLetras = { A: 1, B: 2, C: 3, E: 4, X: 5 };
    function actualizarLetraDesdeTipo() {
      var letra = ($('#id_tipo_comprobante option:selected').data('letra') || '').toString().toUpperCase();
      if (mapaLetras[letra] !== undefined) {
        $('#id_letra_comprobante').val(mapaLetras[letra]);
      } else {
        $('#id_letra_comprobante').val('');
      }
      actualizarGranTotal();
    }

    function calcularRetencion() {
      var base = parseFloat($('#ret_base').val()) || 0;
      var porc = parseFloat($('#ret_porcentaje').val()) || 0;
      var signo = parseInt($('#ret_regimen option:selected').data('signo')) || 1;
      var monto = base * porc / 100;
      if (signo === 2) { monto = -monto; }
      $('#ret_monto').val(monto.toFixed(2));
    }

    function calcularBaseDesdeMonto() {
      var monto = parseFloat($('#ret_monto').val()) || 0;
      var porc = parseFloat($('#ret_porcentaje').val()) || 0;
      if (porc > 0) {
        var base = Math.abs(monto) / (porc / 100);
        $('#ret_base').val(base.toFixed(2));
      }
    }

    function editarDetalle(index) {
      if (editIndex >= 0 && editIndex !== index) {
        idsImputacionDeDetalle(detalles[editIndex]).forEach(function(id) {
          $('#det_imputaciones option[value="' + id + '"]').remove();
        });
      }
      editIndex = index;
      var item = detalles[index];

      // Limpiar select2 para evitar duplicados al editar varias veces
      $('#det_imputaciones').val(null).trigger('change');

      // Eliminar opciones previamente agregadas para este ítem antes de re-agregarlas
      var idsToAdd = idsImputacionDeDetalle(item);
      idsToAdd.forEach(function(id) {
        $('#det_imputaciones option[value="' + id + '"]').remove();
      });

      // Add back current item's options to select2 (ya son parte de la factura: habilitadas)
      agregarOpcionesImputaciones(idsToAdd, true);

      $('#det_concepto').val(item.id_concepto).trigger('change');
      $('#det_descripcion').val(item.descripcion || '');
      $('#det_ncm').val(item.ncm || <?= json_encode($ncmDefault ?? '73.08.20.00') ?>);
      seleccionarUnidadExportacionItem(item.unidad_medida_exportacion);
      $('#det_descuento').val(item.porcentaje_descuento || 0);

      // Select imputaciones in select2 y reconstruir sub-líneas con montos guardados
      $('#det_imputaciones').val(idsToAdd).trigger('change');

      if (item.imputaciones_data && item.imputaciones_data.length > 0) {
        // Reconstruir directo desde lo guardado para no perder cantidad/precio
        // aunque data-all-options aún no tenga el CA (ajax en curso).
        var itemsGuardados = item.imputaciones_data.map(function (imp) {
          return {
            id_cd: imp.id_cd,
            concepto_text: imp.concepto_text,
            nro_oc: imp.nro_oc || '',
            restante: (imp.restante != null) ? imp.restante : 1,
            oc_precio: (imp.oc_precio != null) ? imp.oc_precio : (imp.precio || 0)
          };
        });
        buildSubLines(itemsGuardados, item.imputaciones_data);
      }

      $('#btnAgregarDetalle').text('Modificar Ítem');
      $('#btnCancelarDetalle').show();
    }

    $(document).ready(function() {

      $('#btnVistaPreviaFacturaVenta').on('click', async function() {
        var form = document.getElementById('formFactura');
        if (!form || !form.reportValidity()) return;
        var button = this;
        var buttonText = button.textContent;
        button.disabled = true;
        button.textContent = 'Generando PDF...';

        try {
          var response = await fetch('previsualizarFacturaVentaPDF.php', {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin'
          });
          var contentType = (response.headers.get('Content-Type') || '').toLowerCase();
          if (!response.ok || contentType.indexOf('application/pdf') === -1) {
            var responseText = await response.text();
            var parsedResponse = new DOMParser().parseFromString(responseText, 'text/html');
            var responseBody = parsedResponse.querySelector('body');
            var responseMessages = [];
            if (responseBody) {
              var responseHeading = responseBody.querySelector('h1, h2, h3, h4, h5, h6');
              if (responseHeading && responseHeading.textContent.trim()) {
                responseMessages.push(responseHeading.textContent.trim());
              }
              responseBody.querySelectorAll('p').forEach(function(paragraph) {
                if (paragraph.textContent.trim()) responseMessages.push(paragraph.textContent.trim());
              });
            }
            var serverMessage = responseMessages
              .map(function(message) { return message.replace(/\s+/g, ' ').trim().replace(/[.!?]+$/, ''); })
              .filter(Boolean)
              .join('. ');
            if (serverMessage) {
              serverMessage += '.';
            } else {
              serverMessage = (responseBody ? responseBody.innerText : responseText).replace(/\s+/g, ' ').trim();
            }
            throw new Error(serverMessage || 'No se pudo generar la vista previa.');
          }

          var pdfBlob = await response.blob();
          if (!pdfBlob.size) throw new Error('El servidor devolvió un PDF vacío.');
          var pdfUrl = URL.createObjectURL(pdfBlob);
          var downloadLink = document.createElement('a');
          downloadLink.href = pdfUrl;
          downloadLink.download = 'Vista-Previa-Factura-Venta.pdf';
          document.body.appendChild(downloadLink);
          downloadLink.click();
          downloadLink.remove();
          window.setTimeout(function() { URL.revokeObjectURL(pdfUrl); }, 1000);
        } catch (error) {
          mostrarAvisoFactura(error.message || 'No se pudo generar la vista previa.');
        } finally {
          button.disabled = false;
          button.textContent = buttonText;
        }
      });

      <?php if ($vista === 'venta'): ?>
      function esFacturaCreditoElectronica() {
        return [201, 206, 211].indexOf(parseInt($('#id_tipo_comprobante').val(), 10)) !== -1;
      }
      var fceFechaFijada = <?= ($esTipoFceInicial && (!empty($facturaData['fce_fecha_vencimiento']) || !empty($_POST['fecha_vencimiento_pago']))) ? 'true' : 'false' ?>;
      function actualizarCamposServicioARCA() {
        var requierePeriodo = $('#concepto_arca').val() !== '1';
        var esFce = esFacturaCreditoElectronica();
        var esExportacion = $('#id_tipo_comprobante').val() === '19';
        $('#seccionRetencionesFactura, #resumenRetencionesFactura').toggle(!esExportacion);
        $('#seccionRetencionesFactura').find('input, select, button').prop('disabled', esExportacion);
        renderRetenciones();
        $('#datosExportacion').toggle(esExportacion);
        document.getElementById('datosExportacion').dispatchEvent(new Event('actualizar-exportacion'));
        $('#conceptoLocalArca').toggle(!esExportacion);
        $('#arcaPeriodoServicio').toggle(!esExportacion && (requierePeriodo || esFce));
        $('#arcaFechasServicio').toggle(requierePeriodo);
        $('#fceVencimientoRow').toggle(requierePeriodo || esFce);
        $('#datosFce').toggle(esFce);
        $('#fce_transferencia').prop('required', esFce);
      }
      $('#concepto_arca').on('change', actualizarCamposServicioARCA);
      actualizarCamposServicioARCA();
      $('#id_tipo_comprobante').on('change', function() {
        actualizarLetraDesdeTipo();
        actualizarCamposServicioARCA();
        actualizarVencimientoFce();
        renderDetalles();
      });
      document.addEventListener('catalogos-exportacion-actualizados', renderDetalles);
      function actualizarVencimientoFce() {
        if (!esFacturaCreditoElectronica() || fceFechaFijada) return;
        var selected = $('#condiciones_venta option:selected');
        var dias = selected.length === 1 ? parseInt(selected.first().attr('data-dias-vencimiento'), 10) : NaN;
        var baseText = $('#fecha_emitida').val() || new Date().toISOString().slice(0, 10);
        var base = new Date(baseText + 'T12:00:00');
        if (!Number.isFinite(dias) || dias < 0) dias = 0;
        base.setDate(base.getDate() + dias);
        var yyyy = base.getFullYear();
        var mm = String(base.getMonth() + 1).padStart(2, '0');
        var dd = String(base.getDate()).padStart(2, '0');
        $('#fecha_vencimiento_pago').val(yyyy + '-' + mm + '-' + dd);
      }
      $('#condiciones_venta, #fecha_emitida').on('change', function() {
        fceFechaFijada = false;
        actualizarVencimientoFce();
        document.getElementById('datosExportacion').dispatchEvent(new Event('sugerir-forma-pago-exportacion'));
      });
      $('#fecha_vencimiento_pago').on('input', function() { fceFechaFijada = true; });
      $('#formFactura').on('submit', function(e) {
        var submitter = e.originalEvent ? e.originalEvent.submitter : null;
        if (!submitter || submitter.name !== 'btn_definitivo') {
          return;
        }
        if (esFacturaCreditoElectronica() && (!$('#fecha_vencimiento_pago').val() || !$('#fce_transferencia').val() || (!$('#fce_cbu').val() && !$('#fce_alias_cbu').val()))) {
          e.preventDefault();
          mostrarAvisoFactura('Complete el vencimiento, una cuenta CBU/alias y la opción de transferencia para la Factura de Crédito Electrónica.');
          return;
        }
        if ($('#id_tipo_comprobante').val() === '19' || $('#concepto_arca').val() === '1') {
          return;
        }
        var fechas = [
          $('#fecha_servicio_desde').val(),
          $('#fecha_servicio_hasta').val(),
          $('#fecha_vencimiento_pago').val()
        ];
        if (fechas.some(function(fecha) { return !fecha; })) {
          e.preventDefault();
          mostrarAvisoFactura('Complete el período del servicio y el vencimiento de pago para emitir esta factura.');
        }
      });
      $('#id_empresa').on('change', function() {
        var option = $('#id_empresa option:selected');
        $('#fce_cbu').val(option.attr('data-cbu') || '');
        $('#fce_alias_cbu').val(option.attr('data-alias-cbu') || '');
      });

      var certVinculados = <?= json_encode(array_values(array_map('intval', (array)($certIds ?? [])))) ?>;
      var facturaEnEdicion = <?= !empty($editMode) ? 'true' : 'false' ?>;
      var certificadosCondicionesPrecargadas = new Set(certVinculados.map(String));
      function precargarCondicionesCertificados(ids, opciones) {
        var select = $('#condiciones_venta');
        var condiciones = new Set((select.val() || []).map(String));
        ids.forEach(function(id) {
          if (certificadosCondicionesPrecargadas.has(String(id))) {
            return;
          }
          var certificado = opciones.find(function(opcion) {
            return String(opcion.value) === String(id);
          });
          if (certificado && certificado.id_forma_pago) {
            condiciones.add(String(certificado.id_forma_pago));
            certificadosCondicionesPrecargadas.add(String(id));
          }
        });
        select.val(Array.from(condiciones)).trigger('change');
      }
      function cargarImputacionesVenta() {
        var idCliente = $('#id_cuenta_destino').val();
        var select = $('#det_imputaciones');
        if (!select.length) return;
        select.empty();
        if (!idCliente) return;
        $.getJSON('ajax_imputaciones.php?id_cliente=' + encodeURIComponent(idCliente) + (certVinculados.length ? '&incluir=' + certVinculados.join(',') : ''))
          .done(function(data) {
            var allOpts = [];
            var monedaFv = monedaFacturaActual();
            // Si hay CAs vinculados (preseleccionados), mostrar únicamente esos CAs
            var solo = certVinculados.length
              ? (data || []).filter(function(r) { return certVinculados.indexOf(parseInt(r.id, 10)) !== -1; })
              : (data || []);
            var preseleccionados = [];
            $.each(solo, function(i, row) {
              var concepto = row.cert_label;
              var texto = (i + 1) + ' - ' + concepto + ' - CM: ' + row.numero_cm +
                ' Emitido: ' + row.fecha_emision + ' ' +
                (row.moneda || '') + ' ' + parseFloat(row.monto_total).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
              var idMonedaCA = (row.id_moneda === undefined || row.id_moneda === null) ? '' : row.id_moneda;
              var otraMoneda = monedaFv && idMonedaCA !== '' && String(idMonedaCA) !== monedaFv;
              if (otraMoneda) { texto += ' (otra moneda)'; }
              // En edición, las imputaciones ya aparecen en sus detalles guardados;
              // solo se preseleccionan automáticamente al crear desde certificados.
              var seleccionado = !facturaEnEdicion && certVinculados.indexOf(parseInt(row.id, 10)) !== -1;
              var optEl = new Option(texto, row.id, seleccionado, seleccionado);
              optEl.disabled = !!otraMoneda;
              select.append(optEl);
              if (seleccionado) { preseleccionados.push(String(row.id)); }
              allOpts.push({ value: row.id, text: concepto, full_text: texto, concepto_text: concepto, restante: 1, oc_precio: parseFloat(row.monto_total) || 0, id_moneda: idMonedaCA, moneda: row.moneda || '', id_forma_pago: row.id_forma_pago });
            });
            select.attr('data-all-options', JSON.stringify(allOpts));
            if (preseleccionados.length) {
              // Preseleccionar los CAs vinculados; 'change' dispara el handler que arma las sub-líneas
              select.val(preseleccionados).trigger('change');
            } else {
              try { select.trigger('change.select2'); } catch (e) {}
            }
          })
          .fail(function() {
            if (window.console && console.error) { console.error('No se pudieron cargar las imputaciones (ajax_imputaciones).'); }
          });
      }
      $('#id_cuenta_destino').on('change', cargarImputacionesVenta);
      $('#id_cuenta_destino').on('change', actualizarGranTotal);
      <?php endif; ?>

      // Cotización del dólar: selector de tipo + valor del día anterior (ver assets/js/cotizacion-dolar.js)
      var cotDolar;
      try {
        cotDolar = CotizacionDolar.montar({
          input: '#cotizacion',
          badge: '#estadoDolar',
          info: '#infoCotizacion',
          selectTipo: '#tipo_dolar'
        });
      } catch (e) {
        if (window.console && console.error) { console.error('CotizacionDolar no disponible, sigo sin cotización automática.'); }
        cotDolar = { cargar: function () {}, mostrar: function () {} };
      }

      function aplicarMoneda(texto, esDolar) {
        monedaSimbolo = texto || '$';
        var input = $('#cotizacion');
        var badge = $('#estadoDolar');
        var info = $('#infoCotizacion');

        if (esDolar) {
          $('#cotizacionRow').show();
          cotDolar.mostrar(true);
          input.prop('required', true).prop('readonly', false);
          $('#labelCotizacion').text('Cotización(*)');
          cotDolar.cargar();
        } else if (texto === '') {
          $('#cotizacionRow').hide();
          cotDolar.mostrar(false);
          input.val('').prop('required', false).prop('readonly', false);
          $('#labelCotizacion').text('Cotización');
          badge.text('Esperando moneda...').removeClass('text-danger text-success').addClass('text-secondary');
          info.html('');
        } else {
          $('#cotizacionRow').hide();
          cotDolar.mostrar(false);
          input.val(1).prop('required', false).prop('readonly', true);
          $('#labelCotizacion').text('Cotización');
          badge.text('No aplica (moneda local)').removeClass('text-danger text-success').addClass('text-secondary');
          info.html('<span class="text-muted">Se informa cotización 1.</span>');
        }
      }

      $('#id_moneda').on('change', function() {
        var opcion = $(this).find('option:selected');
        if (!opcion.length) return;
        aplicarMoneda(opcion.text(), (opcion.data('esusd') === true || opcion.data('esusd') === 'true'));
        refrescarDisabledImputaciones();
      });
      <?php if ($vista === 'venta' && !empty($certIds) && !empty($idMoneda)): ?>
      // Moneda bloqueada por certificado: aplicar efecto sin select.
      aplicarMoneda(<?= json_encode($monedaLabel) ?>, <?= esMonedaDolar($monedaLabel) ? 'true' : 'false' ?>);
      <?php endif; ?>

      <?php if (is_array($detallesPost ?? null)): ?>
      detalles = <?= json_encode($detallesPost, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
      $('#detalles_json').val(JSON.stringify(detalles));
      <?php elseif (!empty($editMode) && !empty($detallesExistentes)): ?>
      detalles = <?=json_encode($detallesExistentes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)?>;
      $('#detalles_json').val(JSON.stringify(detalles));
      <?php endif; ?>
      detalles.forEach(function(detalle) {
        if (!detalle.id_alicuota_pendiente) {
          return;
        }
        var opcionConcepto = $('#det_concepto option[value="' + detalle.id_concepto + '"]');
        var opcionAlicuota = $('#alicuota_compra option[value="' + detalle.id_alicuota_pendiente + '"]');
        var tasa = parseFloat(opcionAlicuota.data('tasa'));
        if (opcionConcepto.length && Number.isFinite(tasa)) {
          opcionConcepto.attr('data-tasa', tasa).data('tasa', tasa).data('alicuotaPendiente', detalle.id_alicuota_pendiente);
        }
      });
      <?php if (is_array($retencionesPost ?? null)): ?>
      retenciones = <?= json_encode($retencionesPost, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
      $('#retenciones_json').val(JSON.stringify(retenciones));
      <?php elseif (!empty($editMode) && !empty($retencionesExistentes)): ?>
      retenciones = <?=json_encode($retencionesExistentes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)?>;
      $('#retenciones_json').val(JSON.stringify(retenciones));
      <?php endif; ?>
      if (detalles.length > 0) renderDetalles();
      if (retenciones.length > 0) renderRetenciones();
      <?php if (!empty($editMode)): ?>
      // Pre-fill select fields
       <?php if (!empty($facturaData)): ?>
       $('#id_tipo_comprobante').val('<?= $fv('id_tipo_comprobante') ?>').trigger('change');
       $('#id_moneda').val('<?= $fv('id_moneda') ?>').trigger('change');
      $('#id_empresa').val('<?= $fv('id_empresa') ?>').trigger('change');
      <?php if ($vista === 'compra'): ?>
      $('#id_cuenta_origen').val('<?= $fv('id_cuenta_origen') ?>').trigger('change');
      <?php else: ?>
      $('#id_cuenta_destino').val('<?= $fv('id_cuenta_destino') ?>').trigger('change');
      <?php endif; ?>
      <?php endif; ?>
      <?php endif; ?>

      // Load all options into select2 if empty (compra)
      <?php if ($vista === 'compra'): ?>
      (function() {
        var select = $('#det_imputaciones');
        if (select.find('option').length === 0) {
          var opts = JSON.parse(select.attr('data-all-options') || '[]');
          opts.forEach(function(o) {
            if (!o.done) {
              var opt = new Option(o.text, o.value, false, false);
              select.append(opt);
            }
          });
        }
      })();
      <?php endif; ?>

      <?php if ($vista === 'compra'): ?>
      // Remove options already used by existing detalles
      if (detalles.length > 0) {
        detalles.forEach(function(d) {
          var imps = d.imputaciones_data || [];
          imps.forEach(function(imp) {
            $('#det_imputaciones option[value="' + imp.id_cd + '"]').remove();
          });
        });
      }
      <?php endif; ?>

      // Auto-fill descripcion and show IVA from concepto contable
      $('#det_concepto').on('change', function() {
        var opt = $(this).find(':selected');
        if (document.getElementById('det_unidad_exportacion') && !$('#det_unidad_exportacion').val()) {
          var conceptoSeleccionado = String($(this).val());
          var unidadesPrevias = new Set();
          detalles.forEach(function(detalle) {
            if (String(detalle.id_concepto) === conceptoSeleccionado
                && detalle.unidad_medida_exportacion !== null && detalle.unidad_medida_exportacion !== undefined
                && String(detalle.unidad_medida_exportacion) !== '') {
              unidadesPrevias.add(String(detalle.unidad_medida_exportacion));
            }
          });
          if (unidadesPrevias.size === 1) {
            seleccionarUnidadExportacionItem(Array.from(unidadesPrevias)[0]);
          }
        }
        <?php if ($vista === 'compra'): ?>
        var texto = opt.text();
        if (texto && $(this).val()) {
          $('#det_descripcion').val(texto);
        }
        <?php endif; ?>
        var tasa = opt.data('tasa');
        var sinTasa = $(this).val() && (tasa === '' || tasa === undefined || tasa === null);
        if (editIndex >= 0 && detalles[editIndex] && String(detalles[editIndex].id_concepto) === String($(this).val()) && detalles[editIndex].tasa_iva !== null && detalles[editIndex].tasa_iva !== undefined) {
          tasa = detalles[editIndex].tasa_iva;
          if (detalles[editIndex].usar_tasa_actual) {
            tasa = detalles[editIndex].tasa_actual_elegida;
          }
          $('#asignar_iva_compra').toggleClass('d-none', !sinTasa);
          $('#iva-info').text('IVA aplicado: ' + parseFloat(tasa).toFixed(2) + '%');
          return;
        }
        $('#asignar_iva_compra').toggleClass('d-none', !sinTasa);
        if (sinTasa) {
          $('#iva-info').text('');
          return;
        }
        if (parseFloat(tasa) === 0) {
          $('#iva-info').text(mensajeAlicuotaCeroPendiente);
          return;
        }
        if (tasa || tasa === 0) {
          $('#iva-info').text('IVA: ' + parseFloat(tasa).toFixed(2) + '%');
        } else {
          $('#iva-info').text('');
        }
      });

      $('#guardar_iva_compra').on('click', function() {
        var opcion = $('#det_concepto option:selected');
        var alicuota = $('#alicuota_compra option:selected');
        var tasa = parseFloat(alicuota.data('tasa'));
        if (!alicuota.val() || !Number.isFinite(tasa)) {
          mostrarAvisoFactura('Seleccione una alícuota válida.');
          return;
        }
        if (tasa <= 0) {
          mostrarAvisoFactura(mensajeAlicuotaCeroPendiente);
          return;
        }
        opcion.attr('data-tasa', tasa).data('tasa', tasa).data('alicuotaPendiente', alicuota.val());
        $('#det_concepto').trigger('change');
      });

      // Select2 change → rebuild sub-lines
      // Shape único para ambas vistas. Ojo: 'restante' no significa lo mismo en las dos —
      // en venta vale 1 (un certificado) y en compra es la cantidad restante de la línea de OC.
      // Igual 'oc_precio': monto_total del CA en venta, precio de la línea en compra.
      $('#det_imputaciones').on('change', function() {
        var selectedIds = $(this).val() || [];
        var opts = JSON.parse($(this).attr('data-all-options') || '[]');
        // Build array of selected items data
        var items = [];
        selectedIds.forEach(function(id) {
          var found = opts.find(function(o) { return o.value == id; });
          if (found) {
            items.push({
              id_cd: found.value,
              concepto_text: found.concepto_text || found.text,
              nro_oc: found.nro_oc || '',
              restante: (found.restante != null) ? found.restante : 0,
              oc_precio: found.oc_precio || 0
            });
          }
        });<?php
        if ($vista === 'venta') { ?>
        precargarCondicionesCertificados(selectedIds, opts);<?php
        } ?>
        buildSubLines(items, false);
      });

      $('#btnAgregarDetalle').on('click', function() {
        var idConcepto = $('#det_concepto').val();
        var conceptoText = $('#det_concepto option:selected').text();
        var descripcion = $('#det_descripcion').val() || '';
        var ncm = $('#det_ncm').length ? ($('#det_ncm').val() || '') : '';
        var porcDescuento = parseFloat($('#det_descuento').val()) || 0;
        var unidadExportacion = null;
        if (document.getElementById('det_unidad_exportacion') && $('#id_tipo_comprobante').val() === '19') {
          var unidadElegida = $('#det_unidad_exportacion').val();
          if (unidadElegida === null || unidadElegida === '') {
            mostrarAvisoFactura('Seleccione la unidad para facturar este ítem.');
            return;
          }
          unidadExportacion = parseInt(unidadElegida, 10);
        }

        if (!idConcepto) {
          mostrarAvisoFactura('Seleccione un concepto contable.');
          return;
        }
        var tasaSeleccionada = $('#det_concepto option:selected').data('tasa');
        var detalleAnterior = null;
        if (editIndex >= 0) {
          detalleAnterior = detalles[editIndex];
        }
        var conservaTasa = detalleAnterior && String(detalleAnterior.id_concepto) === String(idConcepto) && detalleAnterior.tasa_iva !== null && detalleAnterior.tasa_iva !== undefined && parseFloat(detalleAnterior.tasa_iva) > 0;
        var requiereIva = true;
        <?php if ($vista === 'venta') { ?>
        var letraVenta = ($('#id_tipo_comprobante option:selected').data('letra') || '').toString().toUpperCase();
        requiereIva = ['C', 'E'].indexOf(letraVenta) === -1;
        <?php } ?>
        if (requiereIva && (tasaSeleccionada === '' || tasaSeleccionada === undefined || tasaSeleccionada === null)) {
          mostrarAvisoFactura('Asigne una alícuota de IVA al concepto antes de continuar.');
          return;
        }
        if (requiereIva && !conservaTasa && parseFloat(tasaSeleccionada) <= 0) {
          mostrarAvisoFactura(mensajeAlicuotaCeroPendiente);
          return;
        }

        // Collect from sub-lines
        var impsData = [];
        var allImpIds = [];
        var aborted = false;
        var advertenciasDetalle = [];

        $('#imp-sub-lines .imp-sub-row').each(function() {
          var cdId = parseInt($(this).data('cd-id'));
          var cant = parseFloat($(this).find('.imp-sub-cant').val()) || 0;
          var prec = parseFloat($(this).find('.imp-sub-prec').val()) || 0;
          var restante = parseFloat($(this).find('.imp-sub-cant').data('restante')) || 0;
          var conceptoText = $(this).find('.imp-sub-label').text().trim();
          var nroOc = $(this).data('nro-oc') || '';

          if (cant <= 0) return;

          var dup = detalles.some(function(d, idx) {
            if (idx === editIndex) return false;
            var ids = (d.imputaciones_data || []).map(function(x) { return x.id_cd; });
            return ids.indexOf(cdId) >= 0;
          });
          if (dup) {
            mostrarAvisoFactura('La imputacion "' + conceptoText + '" ya fue usada en otro detalle.');
            aborted = true;
            return false;
          }

          <?php if ($vista !== 'venta'): ?>
          if (cant > restante && restante > 0) {
            advertenciasDetalle.push('La cantidad ingresada (' + formatNumber(cant) + ') supera la pendiente (' + formatNumber(restante) + '). ¿Desea continuar?');
          }

          <?php else: ?>
          var montoCa = parseFloat($(this).data('monto')) || 0;
          if (montoCa > 0 && (cant * prec) > montoCa) {
            advertenciasDetalle.push('El importe ingresado (' + formatearImporteFactura(cant * prec, monedaSimbolo) + ') supera el total del certificado (' + formatearImporteFactura(montoCa, monedaSimbolo) + '). ¿Desea continuar?');
          }
          <?php endif; ?>

          impsData.push({ id_cd: cdId, nro_oc: nroOc, concepto_text: conceptoText, cantidad: cant, precio: prec, restante: restante });
          allImpIds.push(cdId);
        });

        if (aborted) return;

        var imputacionesText = [];
        impsData.forEach(function(imp) {
          imputacionesText.push(imp.concepto_text + ' (' + parseFloat(imp.cantidad).toFixed(2) + ' x $' + parseFloat(imp.precio).toFixed(2) + ')');
        });

        var item = {
          id_concepto: idConcepto, concepto_text: conceptoText,
          descripcion: descripcion, ncm: ncm, porcentaje_descuento: porcDescuento,
          unidad_medida_exportacion: unidadExportacion,
          cantidad: impsData.reduce(function(s, x) { return s + x.cantidad; }, 0), precio: 0,
          imputaciones: allImpIds, imputaciones_data: impsData, imputaciones_text: imputacionesText
        };
        if (editIndex >= 0 && detalles[editIndex] && String(detalles[editIndex].id_concepto) === String(idConcepto)) {
          item.id = detalles[editIndex].id;
          item.tasa_iva = detalles[editIndex].tasa_iva;
          if (detalles[editIndex].usar_tasa_actual) {
            item.usar_tasa_actual = true;
            item.tasa_actual_elegida = detalles[editIndex].tasa_actual_elegida;
          }
        }
        var alicuotaPendiente = $('#det_concepto option:selected').data('alicuotaPendiente');
        if (alicuotaPendiente) {
          item.id_alicuota_pendiente = alicuotaPendiente;
        }

        function guardarDetalle() {
          if (editIndex >= 0) {
            detalles[editIndex] = item;
            editIndex = -1;
            $('#btnAgregarDetalle').text('Agregar Ítem');
            $('#btnCancelarDetalle').hide();
          } else {
            detalles.push(item);
          }

          allImpIds.forEach(function(cdId) {
            $('#det_imputaciones option[value="' + cdId + '"]').remove();
          });
          $('#det_imputaciones').val(null).trigger('change');
          $('#det_concepto').val('').trigger('change');
          $('#det_descripcion').val('');
          $('#det_ncm').val(<?= json_encode($ncmDefault ?? '73.08.20.00') ?>);
          $('#det_descuento').val(0);
          $('#imp-sub-lines').empty();
          renderDetalles();
        }

        function confirmarAdvertencia(indice) {
          if (indice < advertenciasDetalle.length) {
            confirmarAvisoFactura(advertenciasDetalle[indice], function(aceptado) {
              if (aceptado) {
                confirmarAdvertencia(indice + 1);
              }
            });
            return;
          }
          <?php if ($vista === 'venta') { ?>
          if (window.facturaCreditoConsulta) {
            window.facturaCreditoConsulta.alAgregarDetalle(guardarDetalle);
            return;
          }
          <?php } ?>
          guardarDetalle();
        }
        confirmarAdvertencia(0);
      });

      $('#btnCancelarDetalle').on('click', function() {
        var canceledItem = editIndex >= 0 ? detalles[editIndex] : null;
        editIndex = -1;
        $('#btnAgregarDetalle').text('Agregar Ítem');
        $('#btnCancelarDetalle').hide();
        $('#det_concepto').val('').trigger('change');
        $('#det_descripcion').val('');
        $('#det_ncm').val(<?= json_encode($ncmDefault ?? '73.08.20.00') ?>);
        $('#det_descuento').val(0);
        $('#det_imputaciones').val(null).trigger('change');
        $('#imp-sub-lines').empty();
        if (canceledItem) {
          // Liberar de nuevo las imputaciones del ítem que se estaba editando.
          agregarOpcionesImputaciones(idsImputacionDeDetalle(canceledItem));
        }
      });

      $('#btnAgregarRetencion').on('click', function() {
        var idRegimen = $('#ret_regimen').val();
        var regimenText = $('#ret_regimen option:selected').text();
        var porc = parseFloat($('#ret_porcentaje').val()) || 0;
        var base = parseFloat($('#ret_base').val());

        if (!idRegimen) {
          mostrarAvisoFactura('Seleccione un régimen.');
          return;
        }
        var tratamiento = {};
        <?php
        if ($vista === 'venta') { ?>
        try {
          tratamiento = tratamientoRegimenFactura.leer(idRegimen);
        } catch (error) {
          mostrarAvisoFactura(error.message);
          return;
        }
        <?php
        } ?>
        if (isNaN(base) || base <= 0) {
          mostrarAvisoFactura('Ingrese una base imponible válida.');
          return;
        }

      var monto = parseFloat($('#ret_monto').val()) || (base * porc / 100);
      var signo = parseInt($('#ret_regimen option:selected').data('signo')) || 1;
      if (signo === 2) { monto = -Math.abs(monto); }

      if (editRetencionIndex >= 0) {
        retenciones[editRetencionIndex] = {
          id_regimen: idRegimen,
          regimen_text: regimenText,
          monto: monto,
          base: base,
          porcentaje: porc,
          codigo_tributo_arca: tratamiento.codigo_tributo_arca,
          huella_clasificacion: tratamiento.huella_clasificacion,
          signo: signo
        };
        editRetencionIndex = -1;
        $('#btnAgregarRetencion').text('Agregar Retención');
        $('#btnCancelarRetencion').hide();
      } else {
        retenciones.push({
          id_regimen: idRegimen,
          regimen_text: regimenText,
          monto: monto,
          base: base,
          porcentaje: porc,
          codigo_tributo_arca: tratamiento.codigo_tributo_arca,
          huella_clasificacion: tratamiento.huella_clasificacion,
          signo: signo
        });
      }

        // Actualiza el % en la opción para que la próxima selección ya traiga el último valor
        var $opt = $('#ret_regimen option[value="' + idRegimen + '"]');
        if ($opt.length) {
          $opt.data('porcentaje', porc);
          $opt.attr('data-porcentaje', porc);
        }

        $('#ret_regimen').val('').trigger('change');
        $('#ret_base').val('');
        $('#ret_monto').val('');
        $('#ret_porcentaje').val('');

        renderRetenciones();
      });

      $('#btnCancelarRetencion').on('click', function() {
        editRetencionIndex = -1;
        $('#btnAgregarRetencion').text('Agregar Retención');
        $('#btnCancelarRetencion').hide();
        $('#ret_regimen').val('').trigger('change');
        $('#ret_base').val('');
        $('#ret_monto').val('');
        $('#ret_porcentaje').val('');

      });

      $('#ret_regimen').on('change', function() {
        var porc = parseFloat($(this).find('option:selected').data('porcentaje')) || 0;
        $('#ret_porcentaje').val(porc > 0 ? porc : '');
        if (!$('#ret_base').val()) {
          var neto = totalDetalleValue();
          if (neto > 0) $('#ret_base').val(neto.toFixed(2));
        }
        calcularRetencion();
      });

      $('#ret_porcentaje').on('input', function() {
        calcularRetencion();
      });

      $('#ret_base').on('input', function() {
        calcularRetencion();
      });

      $('#ret_monto').on('input', function() {
        calcularBaseDesdeMonto();
      });

      <?php if ($vista === 'venta' || $vista === 'compra'): ?>
      $('#formFactura').on('submit', function(e) {
        if (e.isDefaultPrevented()) {
          return false;
        }
        if (detalles.length === 0) {
          e.preventDefault();
          mostrarAvisoFactura('Debe agregar al menos un ítem de detalle.');
          return false;
        }
        <?php if ($vista === 'venta') { ?>
        if (calculoIvaIncompletoVenta) {
          e.preventDefault();
          mostrarAvisoFactura('Revise los conceptos sin alícuota o con IVA 0%. ' + mensajeAlicuotaCeroPendiente);
          return false;
        }
        <?php } ?>
        if (document.getElementById('opcionesPuntosVenta') && !$('#punto_venta').val()) {
          e.preventDefault();
          mostrarAvisoFactura('Seleccione un punto de venta.');
          return false;
        }
        var botonEnvio = e.originalEvent && e.originalEvent.submitter;
        if (botonEnvio && botonEnvio.name === 'btn_definitivo' && $('#estadoIdentificacionCliente').data('bloquea-emision')) {
          e.preventDefault();
          mostrarAvisoFactura($('#estadoIdentificacionCliente').text());
          return false;
        }
        if (botonEnvio && botonEnvio.name === 'btn_definitivo' && $('#estadoConfiguracionArca').data('bloquea-emision')) {
          e.preventDefault();
          mostrarAvisoFactura($('#estadoConfiguracionArca').text());
          return false;
        }
      });
      <?php endif; ?>

      <?php if ($vista === 'venta'): ?>
      var clienteInicial = $('#id_cuenta_destino').val();
      if (clienteInicial && typeof cargarImputacionesVenta === 'function') {
        <?php if (empty($editMode)): ?>
        cargarImputacionesVenta();
        <?php endif; ?>
      } else if (clienteInicial) {
        $('#id_cuenta_destino').trigger('change');
      }

      var puntoInicial = <?= json_encode((string)($_POST['punto_venta'] ?? $pvActual)) ?>;
      var tipoInicial = <?= (int)codigoArcaDesdeTipo($_POST['id_tipo_comprobante'] ?? ($facturaData['id_tipo_comprobante'] ?? 0)) ?>;
      var puntosPorNumero = {};
      var condicionesIvaEmpresas = <?=json_encode($condicionesIvaEmpresas, JSON_FORCE_OBJECT)?>;
      var modalidadesFacturaAEmpresas = <?=json_encode($modalidadesFacturaAEmpresas, JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
      var condicionesIvaClientes = <?=json_encode($condicionesIvaClientes, JSON_FORCE_OBJECT)?>;
      var sugerenciasFacturaPorIva = <?=json_encode($sugerenciasFacturaPorIva, JSON_FORCE_OBJECT)?>;
      var tiposFacturaVenta = <?=json_encode($tiposFacturaVenta, JSON_FORCE_OBJECT)?>;
      var puntosVentaPreferidos = <?=json_encode($_SESSION['facturacion_puntos_preferidos'] ?? [], JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
      var conservarTipoInicial = <?=json_encode($editMode || $_SERVER['REQUEST_METHOD'] === 'POST')?>;
      var tiposCache = null;
      var diagnosticoEmpresaArca = null;
      var claveVerificacionArca = '';
      var claveAccesoVerificadoArca = '';
      var botonReverificarArca = $('<button>', {
        type: 'button',
        'class': 'btn btn-primary btn-sm py-0 px-2 mb-3',
        title: 'Volver a verificar acceso a ARCA',
        'aria-label': 'Volver a verificar acceso a ARCA'
      }).append($('<i>', {'class': 'fa fa-refresh mr-1', 'aria-hidden': 'true'}))
        .append(document.createTextNode('Volver a verificar'))
        .insertAfter($('#estadoConfiguracionArca')).hide();
      botonReverificarArca.on('click', function() {
        claveVerificacionArca = '';
        verificarConfiguracionPunto();
      });

      function verificarConfiguracionPunto() {
        var empresa = $('#id_empresa').val();
        var punto = $('#punto_venta').val();
        var tipo = $('#id_tipo_comprobante').val();
        var clave = [empresa, punto, tipo].join(':');
        var estado = $('#estadoConfiguracionArca');
        var boton = $('#formFactura button[name="btn_definitivo"]');
        estado.data('bloquea-emision', true);
        boton.prop('disabled', true);
        botonReverificarArca.hide();
        if (!diagnosticoEmpresaArca) {
          boton.prop('disabled', true);
          return;
        }
        if (!diagnosticoEmpresaArca.habilitada) {
          estado.text('Guardado local: la comunicación con ARCA está deshabilitada.').attr('class', 'alert alert-warning p-2 mt-1 mb-0');
          boton.prop('disabled', false);
          estado.data('bloquea-emision', false);
          return;
        }
        if (diagnosticoEmpresaArca.faltantes.length) {
          estado.text(diagnosticoEmpresaArca.faltantes.join(' ') + ' Guarde temporalmente, complete estos datos desde la configuración de la empresa y vuelva a abrir la factura para verificar el acceso.').attr('class', 'text-danger');
          boton.prop('disabled', true);
          return;
        }
        if (!empresa || !punto || !tipo) {
          estado.text(diagnosticoEmpresaArca.ambiente + ': seleccione el punto de venta y la factura.').attr('class', 'text-muted');
          boton.prop('disabled', true);
          claveVerificacionArca = '';
          return;
        }
        if (claveVerificacionArca === clave) {
          var accesoVerificado = claveAccesoVerificadoArca === clave;
          boton.prop('disabled', !accesoVerificado);
          estado.data('bloquea-emision', !accesoVerificado);
          return;
        }
        claveVerificacionArca = clave;
        claveAccesoVerificadoArca = '';
        estado.text('Verificando acceso al servicio de ARCA…').attr('class', 'text-info');
        boton.prop('disabled', true);
        var parametros = new URLSearchParams({id_empresa: empresa, punto: punto, tipo: tipo, verificar: '1'});
        fetch('obtenerPuntosVentaEmpresa.php?' + parametros, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
          .then(function(respuesta) {
            return respuesta.json().then(function(datos) {
              if (!respuesta.ok || !datos.ok) {
                throw new Error(datos.error || 'No se pudo verificar el acceso a ARCA.');
              }
              return datos;
            });
          })
          .then(function() {
            if (claveVerificacionArca !== clave) {
              return;
            }
            estado.text(diagnosticoEmpresaArca.ambiente + ': acceso al servicio verificado.').attr('class', 'text-success');
            claveAccesoVerificadoArca = clave;
            boton.prop('disabled', false);
            estado.data('bloquea-emision', false);
          })
          .catch(function(error) {
            if (claveVerificacionArca !== clave) {
              return;
            }
            estado.text(error.message + ' Guardar Temporal sigue disponible; use el botón de volver a verificar cuando haya resuelto el inconveniente.').attr('class', 'text-danger');
            boton.prop('disabled', true);
            estado.data('bloquea-emision', true);
            botonReverificarArca.show();
            claveVerificacionArca = '';
          });
      }
      $('#id_tipo_comprobante').on('change', verificarConfiguracionPunto);

      function tipoFacturaSugerido() {
        var emisor = condicionesIvaEmpresas[$('#id_empresa').val()];
        var receptor = condicionesIvaClientes[$('#id_cuenta_destino').val()];
        if (sugerenciasFacturaPorIva[emisor]) {
          var sugerido = sugerenciasFacturaPorIva[emisor][receptor] || 0;
          if (sugerido === 1 && modalidadesFacturaAEmpresas[$('#id_empresa').val()] === 'retencion') {
            return 51;
          }
          return sugerido;
        }
        return 0;
      }

      function filtrarTiposPorPunto(sugerirPorCambioFiscal) {
        var $tc = $('#id_tipo_comprobante');
        var puntoVal = $('#punto_venta').val();
        var tipos = [];
        if (puntoVal && puntosPorNumero[puntoVal]) {
          tipos = puntosPorNumero[puntoVal].tipos || [];
        }
        var tiposStr = tipos.map(String);

        if (!tiposCache) {
          tiposCache = [];
          $tc.find('option').each(function () {
            var codigo = $(this).data('codigo');
            if (codigo && tiposFacturaVenta[codigo]) {
              tiposCache.push($(this).clone());
            }
          });
        }

        var nodos = [];
        var tipoSugerido = tipoFacturaSugerido();
        var letraSugerida = tiposFacturaVenta[tipoSugerido];
        if (puntoVal && tiposStr.length) {
          tiposCache.forEach(function ($op) {
            var codigoTipo = String($op.data('codigo'));
            var letraTipo = tiposFacturaVenta[codigoTipo];
            var compatibleFiscalmente = !letraSugerida || letraTipo === letraSugerida || letraTipo === 'E';
            if (codigoTipo === '1' || codigoTipo === '51') {
              var tipoA = '1';
              if (modalidadesFacturaAEmpresas[$('#id_empresa').val()] === 'retencion') {
                tipoA = '51';
              }
              compatibleFiscalmente = compatibleFiscalmente && codigoTipo === tipoA;
            }
            if (tiposStr.indexOf(codigoTipo) !== -1 && compatibleFiscalmente) {
              nodos.push($op.clone());
            }
          });
        }

        var valorPrevio = $tc.val();
        if (tipoInicial) {
          valorPrevio = String(tipoInicial);
        }
        $tc.empty();
        $tc.append(new Option('Seleccione...', ''));
        nodos.forEach(function ($op) {
          $tc.append($op);
        });
        var sigueHabilitado = nodos.some(function ($op) {
          return String($op.val()) === String(valorPrevio);
        });
        $tc.val('');
        if (sigueHabilitado && sugerirPorCambioFiscal !== true) {
          $tc.val(valorPrevio);
        }
        var sugerido = tipoFacturaSugerido();
        var sugeridoHabilitado = nodos.some(function ($op) {
          return String($op.val()) === String(sugerido);
        });
        if ((!$tc.val() && !conservarTipoInicial) || sugerirPorCambioFiscal === true) {
          if (sugeridoHabilitado) {
            $tc.val(String(sugerido));
          } else if (nodos.length === 1 && [1, 6, 11, 19, 51].indexOf(parseInt(nodos[0].val(), 10)) !== -1) {
            $tc.val(String(nodos[0].val()));
          }
        }

        var $hint = $('#tipoHabilitadosHint');
        $hint.addClass('d-none');
        if (puntoVal && !nodos.length) {
          $hint.text('El punto de venta elegido no tiene tipos de factura configurados.').removeClass('d-none');
        } else if (puntoVal && sugerido && !sugeridoHabilitado && $tc.val() !== '19') {
          $hint.text('La factura común sugerida por la condición IVA no está configurada para este punto de venta.').removeClass('d-none');
        }

        $('#punto_venta').data('tipos-factura', tiposStr);
        document.dispatchEvent(new CustomEvent('punto-venta-factura-actualizado', {
          detail: { punto: puntoVal || '', tipos: tiposStr }
        }));
        $tc.trigger('change');
        actualizarLetraDesdeTipo();
      }

      function actualizarPuntoVentaSeleccionado() {
        var controles = Array.from(document.querySelectorAll('#opcionesPuntosVenta input[name="punto_venta"]'));
        var seleccionado = controles.find(function(control) {
          return control.checked;
        });
        document.getElementById('punto_venta').value = '';
        controles.forEach(function(control) {
          control.required = false;
          control.setCustomValidity('');
        });
        if (seleccionado) {
          document.getElementById('punto_venta').value = seleccionado.value;
        } else if (controles.length) {
          controles[0].required = true;
          controles[0].setCustomValidity('Seleccione un punto de venta.');
        }
      }

      function cargarPuntosVentaEmpresa() {
        var idEmpresa = $('#id_empresa').val();
        var contenedor = document.getElementById('opcionesPuntosVenta');
        var estado = document.getElementById('estadoPuntosVenta');
        if (!contenedor) {
          return;
        }
        puntosPorNumero = {};
        diagnosticoEmpresaArca = null;
        claveVerificacionArca = '';
        contenedor.replaceChildren();
        document.getElementById('punto_venta').value = '';
        estado.className = 'form-text text-muted';
        estado.textContent = 'Seleccione la empresa primero...';
        $('#id_tipo_comprobante').val('').trigger('change');
        filtrarTiposPorPunto();
        if (!idEmpresa) {
          return;
        }
        estado.textContent = 'Cargando puntos de venta...';
        fetch('obtenerPuntosVentaEmpresa.php?id_empresa=' + encodeURIComponent(idEmpresa))
          .then(function(response) {
            return response.json().then(function(data) {
              if (!response.ok || !data.ok) {
                throw new Error(data.error || 'No se pudieron cargar los puntos de venta.');
              }
              return data;
            });
          })
          .then(function(data) {
            if (String($('#id_empresa').val()) !== String(idEmpresa)) {
              return;
            }
            diagnosticoEmpresaArca = data.diagnostico;
            estado.textContent = '';
            if (!data.puntos_venta.length) {
              estado.textContent = 'La empresa no tiene puntos de venta activos configurados.';
            }
            data.puntos_venta.forEach(function(point) {
              var numero = String(point.numero);
              puntosPorNumero[numero] = point;
              var fila = document.getElementById('plantillaPuntoVenta').content.cloneNode(true);
              var control = fila.querySelector('input');
              var etiqueta = fila.querySelector('label');
              control.id = 'punto_venta_opcion_' + numero;
              control.value = numero;
              var puntoPreferido = puntoInicial;
              if (!puntoPreferido && !conservarTipoInicial) {
                puntoPreferido = String(puntosVentaPreferidos[idEmpresa] || '');
              }
              control.checked = numero === puntoPreferido;
              if (!puntoPreferido && data.puntos_venta.length === 1 && !conservarTipoInicial) {
                control.checked = true;
              }
              etiqueta.htmlFor = control.id;
              etiqueta.textContent = numero.padStart(4, '0');
              if (point.emision_tipo) {
                etiqueta.textContent += ' — ' + point.emision_tipo;
              }
              contenedor.appendChild(fila);
            });
            actualizarPuntoVentaSeleccionado();
            filtrarTiposPorPunto();
            puntoInicial = '';
            tipoInicial = 0;
            conservarTipoInicial = false;
          })
          .catch(function(error) {
            if (String($('#id_empresa').val()) !== String(idEmpresa)) {
              return;
            }
            estado.className = 'form-text text-danger';
            estado.textContent = error.message;
            filtrarTiposPorPunto();
          });
      }
      var actividadArcaInicial = <?=$actividadSeleccionadaId?>;
      function cargarActividadesEmpresa(preservarSeleccion) {
        var idEmpresa = $('#id_empresa').val();
        var select = document.getElementById('actividad_arca_id');
        var status = document.getElementById('estadoActividadesFactura');
        if (!select) {
          return;
        }

        var seleccionPrevia = '';
        if (preservarSeleccion) {
          seleccionPrevia = select.value || String(actividadArcaInicial || '');
        }
        select.replaceChildren(new Option('Seleccione primero la empresa...', ''));
        if (status) {
          status.className = 'form-text text-muted';
          status.textContent = '';
        }
        if (!idEmpresa) {
          return;
        }
        select.replaceChildren(new Option('Cargando actividades...', ''));

        fetch('obtenerActividadesEmpresaARCA.php?id_empresa=' + encodeURIComponent(idEmpresa))
          .then(function(response) {
            return response.json().then(function(data) {
              if (!response.ok || !data.ok) {
                throw new Error(data.error || 'No se pudieron cargar las actividades ARCA.');
              }
              return data;
            });
          })
          .then(function(data) {
            select.replaceChildren(new Option(select.dataset.sinActividad, ''));
            data.actividades.sort(function(a, b) {
              return a.descripcion.localeCompare(b.descripcion, 'es', {sensitivity: 'base', numeric: true});
            }).forEach(function(actividad) {
              var label = String(actividad.codigo) + ' — ' + actividad.descripcion;
              var option = new Option(label, String(actividad.codigo));
              if (seleccionPrevia && String(actividad.codigo) === String(seleccionPrevia)) {
                option.selected = true;
              }
              select.appendChild(option);
            });
            if (status && data.actividades.length === 0) {
              status.textContent = 'No hay actividades sincronizadas para esta empresa.';
            }
            $(select).trigger('change');
          })
          .catch(function(error) {
            select.replaceChildren(new Option('No se pudieron cargar las actividades', ''));
            if (status) {
              status.className = 'form-text text-danger';
              status.textContent = error.message;
            }
          });
      }
      $('#id_empresa').on('change', function() {
        puntoInicial = '';
        tipoInicial = 0;
        conservarTipoInicial = false;
        cargarPuntosVentaEmpresa();
      });
      $('#id_empresa').on('change', function() { cargarActividadesEmpresa(false); });
      document.getElementById('opcionesPuntosVenta').addEventListener('change', function(evento) {
        var seleccionado = evento.target;
        if (!seleccionado.matches('input[name="punto_venta"]')) {
          return;
        }
        actualizarPuntoVentaSeleccionado();
        $('#punto_venta').trigger('change');
      });
      $('#punto_venta').on('change', function() {
        conservarTipoInicial = false;
        filtrarTiposPorPunto();
      });
      $('#id_cuenta_destino').on('change', function() {
        tipoInicial = 0;
        conservarTipoInicial = false;
        filtrarTiposPorPunto(true);
      });
      cargarPuntosVentaEmpresa();
      cargarActividadesEmpresa(true);

      // Moneda precargada desde el certificado: dispara los efectos de símbolo, tipo de dólar y cotización
      <?php if ($vista === 'venta' && empty($editMode) && !empty($idMoneda)): ?>
      $('#id_moneda').val(<?= (int)$idMoneda ?>).trigger('change');
      <?php endif; ?>
      <?php endif; ?>

      <?php if ($vista === 'compra'): ?>
      var ocTotal = parseFloat($('#ocTotalData').val()) || 0;
      if (detalles.length === 0 && ocTotal > 0) {
        $('#topeMaximo').text('(*)Tope Máximo Recomendado: ' + monedaSimbolo + ' ' + formatNumber(ocTotal));
      }

      $("#fecha_recibida").change(function() {
        var startDate = document.getElementById("fecha_emitida").value;
        var endDate = document.getElementById("fecha_recibida").value;
        if ((Date.parse(startDate) > Date.parse(endDate))) {
          mostrarAvisoFactura("La fecha de fin debe ser mayor a la fecha de inicio");
          document.getElementById("fecha_recibida").value = "";
        }
      });

      <?php if ($ocPreseleccionada): ?>
      <?php if ($monedaEsDolar): ?>
      // La OC viene con la moneda fijada: se muestra el selector de tipo y se carga el día anterior
      $('#cotizacion').prop('required', true);
      $('#labelCotizacion').text('Cotización(*)');
      cotDolar.mostrar(true);
      cotDolar.cargar();
      <?php else: ?>
      $('#cotizacion').val(1).prop('required', false).prop('readonly', true);
      $('#labelCotizacion').text('Cotización');
      $('#estadoDolar').text('No aplica (moneda local)').removeClass('text-danger text-success').addClass('text-secondary');
      $('#infoCotizacion').html('<span class="text-muted">Se informa cotización 1.</span>');
      <?php endif; ?>
      <?php endif; ?>
      <?php endif; ?>

      $('#imp-sub-lines').on('input', '.imp-sub-cant, .imp-sub-prec', function() {
        actualizarSubTotalesImputacion();
      });

      <?php if ($vista === 'compra'): ?>
      $('#id_tipo_comprobante').on('change', function() { actualizarLetraDesdeTipo(); });
      actualizarLetraDesdeTipo();
      // Relleno de ceros al salir de punto/número (como al inicio).
      $('#punto_venta').on('blur', function() {
        var v = $(this).val().replace(/\D/g, '');
        if (v !== '') { $(this).val(v.padStart(4, '0')); }
      });
      $('#nro_comprobante').on('blur', function() {
        var v = $(this).val().replace(/\D/g, '');
        if (v !== '') { $(this).val(v.padStart(8, '0')); }
      });
      <?php endif; ?>

      <?php if ($vista === 'venta'): ?>
      actualizarGranTotal();
      <?php endif; ?>

    });
  </script>

  <?php if ($vista === 'compra'): ?>
  <script src="https://cdn.jsdelivr.net/npm/autonumeric@4.5.4"></script>
  <?php endif; ?>

  <?php if ($vista === 'venta') { ?>
    <script src="assets/js/consulta-factura-credito.js?v=<?=filemtime(__DIR__ . '/assets/js/consulta-factura-credito.js')?>"></script><?php
  } ?>

<?php
  if ($usarDisenoFacturaAlternativo) {
    include __DIR__ . '/formularioFacturaVentaAlternativo.php';
  } ?>
</body>
</html>
