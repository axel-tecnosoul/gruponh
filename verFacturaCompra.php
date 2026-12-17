<?php
require("config.php");
if (empty($_SESSION['user'])) {
  header("Location: index.php");
  die("Redirecting to index.php");
}
require 'database.php';
require 'detalleFacturaCompra.php';

$id = !empty($_GET['id']) ? (int)$_GET['id'] : null;
if (!$id) {
  header("Location: listarFacturasCompra.php");
  exit;
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sql = "SELECT fc.*, tc.descripcion AS tipo_comprobante, m.moneda AS moneda_text,
               cu.razon_social, e.empresa
        FROM facturas_compra fc
        INNER JOIN arca_tipos_comprobante tc ON tc.codigo = IF(fc.id_tipo_comprobante >= 1001, fc.id_tipo_comprobante - 1000, fc.id_tipo_comprobante)
        INNER JOIN monedas m ON m.id = fc.id_moneda
        INNER JOIN cuentas cu ON cu.id = fc.id_cuenta_origen
        INNER JOIN empresas e ON e.id = fc.id_empresa
        WHERE fc.id = ?";
$q = $pdo->prepare($sql);
$q->execute([$id]);
$data = $q->fetch(PDO::FETCH_ASSOC);

if (!$data) {
  Database::disconnect();
  header("Location: listarFacturasCompra.php");
  exit;
}

$estadoTexto = ($data['id_estado'] == 3) ? 'Definitivo' : 'Temporal';
// La letra se deriva del tipo (la tabla letras_comprobante fue eliminada).
$letraFactura = letraComprobanteDesdeTipo($data['tipo_comprobante'] ?? '');

$qOC = $pdo->prepare("SELECT fcxc.id_compra, c.nro_oc
    FROM facturas_compra_x_compras fcxc
    INNER JOIN compras c ON c.id = fcxc.id_compra
    WHERE fcxc.id_factura_compra = ?");
$qOC->execute([$id]);
$ocs = $qOC->fetchAll(PDO::FETCH_ASSOC);

$detallesConImputaciones = obtenerDetallesFacturaCompra($pdo, $id);
$sumaSubtotal = 0;
foreach ($detallesConImputaciones as $detalle) {
  $sumaSubtotal += (float)$detalle['subtotal'];
}

$qRet = $pdo->prepare("SELECT r.*, COALESCE(r.regimen_text, r.codigo, r.articulo, '') AS regimen_text
    FROM facturas_compra_retenciones r
    WHERE r.id_factura_compra = ?");
$qRet->execute([$id]);
$retenciones = $qRet->fetchAll(PDO::FETCH_ASSOC);

Database::disconnect();

function fmt($val) {
  return number_format((float)$val, 2, ',', '.');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <?php include('head_forms.php'); ?>
  <link rel="stylesheet" href="assets/css/detalle-factura-compra.css?v=<?=filemtime(__DIR__ . '/assets/css/detalle-factura-compra.css')?>">
  <style>
    .ver-factura .form-control-plaintext { padding-top: 0; padding-bottom: 0; }
  </style>
</head>
<body>
  <div class="page-wrapper">
    <?php include('header.php'); ?>
    <div class="page-body-wrapper">
      <?php include('menu.php'); ?>
      <div class="page-body">
        <?php $ubicacion = "Ver Factura de Compra";
        include_once("head_page.php"); ?>
        <div class="container-fluid">
          <div class="row">
            <div class="col-sm-12">
              <div class="card ver-factura">
                <div class="card-header">
                  <h5>
                    <?= $ubicacion ?> N° <?= htmlspecialchars($data['numero']) ?>
                    - <?= htmlspecialchars($data['tipo_comprobante']) ?>
                  </h5>
                </div>
                <div class="card-body">

                  <!-- DATOS DE LA FACTURA -->
                  <h6 class="mb-3 font-weight-bold">Datos de la Factura</h6>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Empresa</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['empresa']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Proveedor</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['razon_social']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Tipo Comprobante</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['tipo_comprobante']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Letra</label>
                    <div class="col-sm-4"><?= htmlspecialchars($letraFactura) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Número</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['numero']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Fecha Emitida</label>
                    <div class="col-sm-4"><?= date('d/m/Y', strtotime($data['fecha_emitida'])) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Fecha Recibida</label>
                    <div class="col-sm-4"><?= date('d/m/Y', strtotime($data['fecha_recibida'])) ?></div>
                    <label class="col-sm-2 font-weight-bold">Moneda</label>
                    <div class="col-sm-4"><?= htmlspecialchars($data['moneda_text']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Cotización</label>
                    <div class="col-sm-4"><?= fmt($data['cotizacion']) ?></div>
                    <label class="col-sm-2 font-weight-bold">Estado</label>
                    <div class="col-sm-4"><?= $estadoTexto ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Exportada</label>
                    <div class="col-sm-4"><?= $data['exportada'] ? 'Sí' : 'No' ?></div>
                  </div>

                  <?php if (!empty($ocs)): ?>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Órdenes de Compra</label>
                    <div class="col-sm-10">
                      <?php foreach ($ocs as $i => $oc): ?>
                        <a href="verCompra.php?id=<?= (int)$oc['id_compra'] ?>" target="_blank">
                          OC #<?= htmlspecialchars($oc['nro_oc']) ?>
                        </a><?= $i < count($ocs) - 1 ? ', ' : '' ?>
                      <?php endforeach; ?>
                    </div>
                  </div>
                  <?php endif; ?>

                  <?php if (!empty($data['observaciones'])): ?>
                  <div class="form-group row mt-1">
                    <label class="col-sm-2 font-weight-bold">Datos pie de factura</label>
                    <div class="col-sm-10"><?= nl2br(htmlspecialchars($data['observaciones'])) ?></div>
                  </div>
                  <?php endif; ?>

                  <hr class="mt-4 mb-4">

                  <!-- DETALLE -->
                  <h6 class="mb-3 font-weight-bold">Detalle de Factura</h6>
                  <?php if (!empty($detallesConImputaciones)) { ?>
                    <div class="table-responsive">
                      <table class="table table-bordered w-100 detalle-factura-compra" id="detalleFacturaCompra">
                        <thead>
                          <tr>
                            <th>#</th>
                            <th>Concepto</th>
                            <th>Descripción</th>
                            <th>Imputación</th>
                            <th class="text-right">Precio</th>
                            <th class="text-right">Descuento</th>
                            <th class="text-right">Subtotal</th>
                          </tr>
                        </thead>
                        <tbody></tbody>
                      </table>
                    </div><?php
                  } else { ?>
                    <p class="text-muted">Sin ítems de detalle.</p><?php
                  } ?>

                  <hr class="mt-4 mb-4">

                  <!-- RETENCIONES -->
                  <h6 class="mb-3 font-weight-bold">Retenciones</h6>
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
                          <?php $totalRet = 0; ?>
                          <?php foreach ($retenciones as $i => $ret): ?>
                            <?php
                              $porc = (float)$ret['porcentaje'];
                              $base = $porc > 0 ? round((float)$ret['monto'] / ($porc / 100), 2) : (float)$ret['monto'];
                              $totalRet += (float)$ret['monto'];
                            ?>
                            <tr>
                              <td><?= $i + 1 ?></td>
                              <td><?= htmlspecialchars($ret['regimen_text']) ?></td>
                              <td class="text-right"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmt($base) ?></td>
                              <td class="text-right"><?= fmt($porc) ?>%</td>
                              <td class="text-right"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmt($ret['monto']) ?></td>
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
                    <div class="col-sm-3"><?=escaparHtml($data['moneda_text'])?> <?=fmt($sumaSubtotal)?></div>
                    <label class="col-sm-3 font-weight-bold">Retenciones</label>
                    <div class="col-sm-3"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmt($data['otros']) ?></div>
                  </div>
                  <div class="form-group row mt-1">
                    <label class="col-sm-3 font-weight-bold">IVA</label>
                    <div class="col-sm-3"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmt($data['iva']) ?></div>
                    <label class="col-sm-3 font-weight-bold text-success">TOTAL</label>
                    <div class="col-sm-3 text-success font-weight-bold"><?= htmlspecialchars($data['moneda_text']) ?> <?= fmt($data['total']) ?></div>
                  </div>

                </div>
                <div class="card-footer">
                  <div class="col-sm-12 text-center">
                    <?php if ($data['id_estado'] != 3 && $data['exportada'] != 1): ?>
                      <a href="nuevaFacturaCompra.php?id=<?= $id ?>" class="btn btn-primary">Modificar</a>
                    <?php endif; ?>
                    <a href="listarFacturasCompra.php" class="btn btn-light">Volver</a>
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

  <script src="assets/js/jquery-3.2.1.min.js"></script>
  <script src="assets/js/bootstrap/popper.min.js"></script>
  <script src="assets/js/bootstrap/bootstrap.js"></script>
  <script src="assets/js/icons/feather-icon/feather.min.js"></script>
  <script src="assets/js/icons/feather-icon/feather-icon.js"></script>
  <script src="assets/js/sidebar-menu.js"></script>
  <script src="assets/js/config.js"></script>
  <script src="assets/js/script.js"></script>
<?php include 'plantillaDetalleFacturaCompra.php'; ?>
  <script src="assets/js/detalle-factura-compra.js"></script>
  <script>
    var detallesCompra = <?=json_encode($detallesConImputaciones, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)?>;
    var monedaCompra = <?=json_encode($data['moneda_text'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)?>;
    var cuerpoDetalleCompra = document.querySelector('#detalleFacturaCompra > tbody');
    if (cuerpoDetalleCompra) {
      detallesCompra.forEach(function(detalle, indice) {
        cuerpoDetalleCompra.appendChild(DetalleFacturaCompra.crearFila(detalle, indice, { moneda: monedaCompra }));
      });
    }
  </script>
</body>
</html>
