<?php
require("config.php");
header('Content-Disposition: attachment; filename="tareas.xls"');
include 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$pdo = Database::connect();
[$where, $parametros] = condicionesTareas($_GET);
$orden = textoFiltroComercial($_GET, 'orden');
if (!in_array($orden, ['t.id asc', 't.id desc', 'tt.tipo asc', 'tt.tipo desc'], true)) {
    $orden = 't.id asc';
}
$sql = "SELECT t.id, e.empresa, s.nro_sitio, s.nro_subsitio, p.nro, p.nombre, s.nombre, t.estructura,
    sec.sector, tt.tipo, c.nombre, DATE_FORMAT(t.fecha_inicio_estimada,'%d/%m/%y'),
    DATE_FORMAT(t.fecha_fin_estimada,'%d/%m/%y'), DATE_FORMAT(t.fecha_inicio_real,'%d/%m/%y'),
    DATE_FORMAT(t.fecha_fin_real,'%d/%m/%y'), IF(t.fecha_fin_real IS NULL OR t.fecha_fin_real = '0000-00-00', 'No', 'Si'),
    IF(EXISTS(SELECT 1 FROM computos co WHERE co.id_tarea = t.id AND co.id_estado <> 6), 'Si', 'No')
    FROM tareas t INNER JOIN proyectos p ON p.id = t.id_proyecto INNER JOIN sitios s ON s.id = p.id_sitio
    INNER JOIN empresas e ON e.id = s.id_empresa INNER JOIN sectores sec ON sec.id = t.id_sector
    INNER JOIN tipos_tarea tt ON tt.id = t.id_tipo_tarea LEFT JOIN cuentas c ON c.id = t.id_coordinador
    WHERE $where ORDER BY $orden";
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
                              <th>Nro. sitio</th>
                              <th>Subsitio</th>
                              <th>Nro. proyecto</th>
							  <th>Proyecto</th>
							  <th>Sitio</th>
							  <th>Estructura</th>
							  <th>Sector</th>
							  <th>Tipo</th>
							  <th>Coordinador</th>
							  <th>Fecha Est Inicio</th>
							  <th>Fecha Est Fin</th>
							  <th>Fecha Real Inicio</th>
							  <th>Fecha Real Fin</th>
							  <th>Completada</th>
							  <th>Cómputo</th>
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