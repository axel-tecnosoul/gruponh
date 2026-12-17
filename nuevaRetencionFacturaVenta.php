<?php
require('config.php');
if (empty($_SESSION['user'])) {
    header('Location: index.php');
    exit;
}
require_once __DIR__ . '/FacturacionARCA.php';
$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
try {
    $idFactura = $_GET['id'] ?? null;
    $csrfToken = FacturacionARCA::prepararEdicionFacturaVenta($pdo, $idFactura);
    $idFactura = (int)$idFactura;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $valorMonto = $_POST['monto'] ?? null;
        if (!is_scalar($valorMonto) || filter_var($valorMonto, FILTER_VALIDATE_FLOAT) === false || !is_finite((float)$valorMonto) || (float)$valorMonto < 0) {
            throw new RuntimeException('El importe no es válido.');
        }
        $consultaTipo = $pdo->prepare('SELECT id_tipo_comprobante FROM facturas_venta WHERE id = ?');
        $consultaTipo->execute([$idFactura]);
        if (codigoArcaDesdeTipo($consultaTipo->fetchColumn()) === 19) {
            throw new RuntimeException('Las percepciones locales no se incorporan a esta factura de exportación.');
        }
        $regimen = FacturacionARCA::configurarRegimenDesdeFactura(
            $pdo, $_POST['id_regimen'] ?? null, $_POST['codigo_tributo_arca'] ?? null, $_POST['huella_clasificacion'] ?? null
        );
        $monto = (float)$valorMonto;
        $montoSignado = abs($monto);
        if ((int)$regimen['signo_vta'] === 2) {
            $montoSignado = -abs($monto);
        }
        $porcentaje = (float)$regimen['porcentaje'];
        $base = $monto;
        if ($porcentaje > 0) {
            $base = round($monto / ($porcentaje / 100), 2);
        }
        $consulta = $pdo->prepare('INSERT INTO facturas_venta_retenciones (id_factura_venta, regimen_text, codigo, articulo, monto, porcentaje, base_imponible) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $consulta->execute([$idFactura, $regimen['regimen'], $regimen['codigo'], $regimen['articulo'], $montoSignado, $porcentaje, $base]);
        FacturacionARCA::recalcularFacturaVenta($pdo, $idFactura);
        $pdo->commit();
        Database::disconnect();
        if (!empty($_POST['btn2'])) {
            header('Location: listarFacturasVenta.php', true, 303);
        } else {
            header('Location: nuevaRetencionFacturaVenta.php?id=' . $idFactura, true, 303);
        }
        exit;
    }
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(400);
    exit(escaparHtml($error->getMessage()));
}
$regimenesDisponibles = $pdo->query('SELECT * FROM regimenes_facturacion WHERE anulado = 0 AND (habilitado_bejerman = 1 OR habilitado_bejerman IS NULL) ORDER BY regimen')->fetchAll(PDO::FETCH_ASSOC);
$datosRegimenesFormularioArca = FacturacionARCA::datosFormularioRegimenes($regimenesDisponibles);
$tiposTributoRegimenFactura = FacturacionARCA::tratamientosTributoArca();
$consultaRetenciones = $pdo->prepare("SELECT id, COALESCE(regimen_text, codigo, articulo, '') AS regimen, monto FROM facturas_venta_retenciones WHERE id_factura_venta = ?");
$consultaRetenciones->execute([$idFactura]);
$retencionesFactura = $consultaRetenciones->fetchAll(PDO::FETCH_ASSOC);
Database::disconnect(); ?>
<!DOCTYPE html>
<html lang="en">
  <head>
    <?php include('head_forms.php');?>
    <link rel="stylesheet" type="text/css" href="assets/css/select2.css">
  <link rel="stylesheet" type="text/css" href="assets/css/datatables.css">

  </head>
  <body>
    <!-- Loader ends-->
    <!-- page-wrapper Start-->
    <div class="page-wrapper">
    <?php include('header.php');?>
    
      <!-- Page Header Start-->
      <div class="page-body-wrapper">
    <?php include('menu.php');?>
        <!-- Page Sidebar Start-->
        <!-- Right sidebar Ends-->
        <div class="page-body"><?php
          $ubicacion="Nuevo Ítem Retención de Factura Venta";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				<form class="form theme-form" role="form" method="post" action="nuevaRetencionFacturaVenta.php?id=<?=$idFactura?>">
                    <input type="hidden" name="csrf_token" value="<?=escaparHtml($csrfToken)?>">
                    <div class="card-body">
                      <div class="row">
                        <div class="col">
							<div class="form-group row">
							<div class="col-sm-12">
							<table class="display" id="dataTables-example667">
								<thead>
								  <tr>
									  <th class="d-none">ID</th>
									  <th>Retención</th>
									  <th>Monto</th>
									  <th>Eliminar</th>
								  </tr>
								</thead>
								<tbody><?php
                                    foreach ($retencionesFactura as $row) { ?>
                                      <tr>
                                        <td class="d-none"><?=(int)$row['id']?></td>
                                        <td><?=escaparHtml($row['regimen'])?></td>
                                        <td>$ <?=number_format((float)$row['monto'], 2, ',', '.')?></td>
                                        <td>
                                          <button type="submit" name="id_retencion" value="<?=(int)$row['id']?>" formaction="eliminarRetencionFacturaVenta.php" formmethod="post" formnovalidate class="btn btn-link p-0" title="Eliminar">
                                            <img src="img/icon_baja.png" width="24" height="25" alt="Eliminar">
                                          </button>
                                        </td>
                                      </tr><?php
                                    } ?>
								</tbody>
							  </table>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label" for="id_regimen">Regímenes de facturación(*)</label>
							<div class="col-sm-9">
							<select name="id_regimen" id="id_regimen" class="js-example-basic-single col-sm-12" required="required" autofocus>
							<option value="">Seleccione...</option>
                            <?php
                            foreach ($regimenesDisponibles as $regimen) { ?>
                              <option value="<?=(int)$regimen['id']?>"><?=escaparHtml($regimen['regimen'])?></option><?php
                            } ?>
							</select>
							</div>
							</div>
                            <?php include __DIR__ . '/formularioTratamientoRegimenFactura.php'; ?>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label" for="monto">Monto(*)</label>
							<div class="col-sm-9"><input id="monto" name="monto" type="number" min="0" step="0.01" class="form-control" required="required">
							</div>
							</div>
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
					    <button class="btn btn-success" value="1" name="btn1" type="submit">Crear y Agregar Nueva Retención</button>
                        <button class="btn btn-primary" value="2" name="btn2" type="submit">Crear y Volver al Listado</button>
						<a href="listarFacturasVenta.php" class="btn btn-light">Volver al Listado</a>
                      </div>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          </div>
          <!-- Container-fluid Ends-->
        </div>
        <!-- footer start-->
    <?php include("footer.php"); ?>
      </div>
    </div>
    <!-- latest jquery-->
    <!-- latest jquery-->
    <script src="assets/js/jquery-3.2.1.min.js"></script>
    <!-- Bootstrap js-->
    <script src="assets/js/bootstrap/popper.min.js"></script>
    <script src="assets/js/bootstrap/bootstrap.js"></script>
    <!-- feather icon js-->
    <script src="assets/js/icons/feather-icon/feather.min.js"></script>
    <script src="assets/js/icons/feather-icon/feather-icon.js"></script>
    <!-- Sidebar jquery-->
    <script src="assets/js/sidebar-menu.js"></script>
    <script src="assets/js/config.js"></script>
    <!-- Plugins JS start-->
    <script src="assets/js/chat-menu.js"></script>
    <script src="assets/js/tooltip-init.js"></script>
    <!-- Plugins JS Ends-->
    <script src="assets/js/datatable/datatables/jquery.dataTables.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.buttons.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/jszip.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.colVis.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/pdfmake.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/vfs_fonts.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.autoFill.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.select.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.bootstrap4.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.html5.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.print.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.bootstrap4.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.responsive.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/responsive.bootstrap4.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.keyTable.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.colReorder.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.fixedHeader.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.rowReorder.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.scroller.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/custom.js"></script>
    <!-- Plugins JS Ends-->
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
    <!-- Plugin used-->
	<script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
	
	<script>
    $(document).ready(function() {
    // Setup - add a text input to each footer cell
    $('#dataTables-example667 tfoot th').each( function () {
        var title = $(this).text();
        $(this).html( '<input type="text" size="'+title.length+'" placeholder="'+title+'" />' );
    } );
	$('#dataTables-example667').DataTable({
        stateSave: false,
        responsive: false,
		searching: false,
        language: {
         "decimal": "",
        "emptyTable": "No hay información",
        "info": "Mostrando _START_ a _END_ de _TOTAL_ Registros",
        "infoEmpty": "Mostrando 0 to 0 of 0 Registros",
        "infoFiltered": "(Filtrado de _MAX_ total registros)",
        "infoPostFix": "",
        "thousands": ",",
        "lengthMenu": "Mostrar _MENU_ Registros",
        "loadingRecords": "Cargando...",
        "processing": "Procesando...",
        "search": "Buscar:",
        "zeroRecords": "No hay resultados",
        "paginate": {
            "first": "Primero",
            "last": "Ultimo",
            "next": "Siguiente",
            "previous": "Anterior"
        }}
      });
 
    // DataTable
    var table = $('#dataTables-example667').DataTable();
 
    // Apply the search
    table.columns().every( function () {
        var that = this;
 
        $( 'input', this.footer() ).on( 'keyup change', function () {
            if ( that.search() !== this.value ) {
                that
                    .search( this.value )
                    .draw();
            }
        } );
		} );
	} );
    
    </script>
    <script src="https://cdn.datatables.net/plug-ins/1.10.15/i18n/Spanish.json"></script>
  </body>
</html>
