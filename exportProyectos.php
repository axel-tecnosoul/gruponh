<?php
require("config.php");
header('Content-Disposition: attachment; filename="proyectos.xls"');
include 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$pdo = Database::connect();
[$where, $parametros] = condicionesProyectos($_GET);
$sql = "SELECT p.id, e.empresa, s.nro_sitio, s.nro_subsitio, p.nro, p.nombre, ln.linea_negocio,
    s.nombre, p.descripcion, tp.tipo, DATE_FORMAT(p.fecha_pedido, '%d/%m/%y'),
    DATE_FORMAT(p.fecha_entrega, '%d/%m/%y'), p.solicitante, p.informacion_entrada, p.id_gerente,
    p.observaciones, ep.estado FROM proyectos p INNER JOIN lineas_negocio ln ON ln.id = p.id_linea_negocio
    INNER JOIN tipos_proyecto tp ON tp.id = p.id_tipo_proyecto INNER JOIN estados_proyecto ep ON ep.id = p.id_estado_proyecto
    INNER JOIN sitios s ON s.id = p.id_sitio INNER JOIN empresas e ON e.id = s.id_empresa
    INNER JOIN cuentas c ON c.id = p.id_cliente INNER JOIN cuentas c2 ON c2.id = p.id_gerente
    WHERE $where ORDER BY e.empresa, s.nro_sitio, s.nro_subsitio, p.nro";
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
							  <th>Línea de Negocio</th>
							  <th>Sitio</th>
							  <th>Descripción</th>
							  <th>Tipo</th>
							  <th>Fecha Pedido</th>
							  <th>Fecha Entrega</th>
							  <th>Solicitante</th>
							  <th>Info Entrada</th>
							  <th>Gerente</th>
							  <th>Observaciones</th>
							  <th>Estado</th>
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