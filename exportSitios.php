<?php
require("config.php");
header('Content-Disposition: attachment; filename="sitios.xls"');
include 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$pdo = Database::connect();
[$desde, $parametros] = consultaSitios(filtrosSitios($_GET), true);
$sql = "SELECT s.id, e.empresa, s.nro_sitio, s.nro_subsitio, s.nombre, IF(s.activo, 'Activo', 'Inactivo'),
    cue.nombre, s.direccion, CONCAT(CHAR(39), s.latitud), CONCAT(CHAR(39), s.longitud), s.observaciones,
    COALESCE(CONVERT(p.nombre USING utf8mb4), CONCAT('País pendiente (', s.id_pais, ')')), prov.provincia, loc.localidad,
    te.tipo, s.altura, s.ancho_cara, s.peso_estructura, tm.tipo, s.paso, s.beta, s.rugosidad
    $desde ORDER BY e.empresa, s.nro_sitio, s.nro_subsitio";
$consulta = $pdo->prepare($sql);
$consulta->execute($parametros); ?>
<!doctype html>
<html lang="en">
<head>
	<?php include('head_tables.php');?>
</head>
<body>

			<div class="row">
				<div class="table-responsive">
				<a href="#" id="aExportar" onclick="$('#example2').tableExport({type:'excel',escape:'false'});"></a>
				<table id="example2" name="formularios" style="visibility:hidden;">
					<thead>
		                <tr>
							  <th>ID</th>
                              <th>Empresa</th>
                              <th>Sitio</th>
                              <th>Subsitio</th>
                              <th>Nombre</th>
                              <th>Estado</th>
							  <th>Dueño</th>
							  <th>Dirección</th>
							  <th>Latitud</th>
							  <th>Longitud</th>
							  <th>Observaciones</th>
							  <th>País</th>
							  <th>Provincia</th>
							  <th>Localidad</th>
							  <th>Tipo Estructura</th>
							  <th>Altura</th>
							  <th>Ancho Cara</th>
							  <th>Peso Estructura</th>
							  <th>Tipo Montante</th>
							  <th>Paso</th>
							  <th>Beta</th>
							  <th>Rugosidad</th>
		                </tr>
		              </thead>
		             <tbody>
                            <?php while ($fila = $consulta->fetch(PDO::FETCH_NUM)) { ?>
                                <tr><?php
                                    foreach ($fila as $valor) { ?>
                                        <td><?=escaparHtml((string)$valor)?></td><?php
                                    } ?>
                                </tr><?php
                            }
                            Database::disconnect(); ?>
				      </tbody>
					</table>
				</div>
    	</div>
		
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
		<script src="assets/js/chat-menu.js"></script>
		<script src="assets/js/tooltip-init.js"></script>
		<script src="assets/js/bootstrap/tableExport.js"></script>
		<script src="assets/js/bootstrap/jquery.base64.js"></script>
		<!-- Plugins JS Ends-->
		<!-- Plugins JS Ends-->
		<!-- Theme js-->
		<script src="assets/js/script.js"></script>
</body>
</html>
<script>document.getElementById("aExportar").click();</script>