<?php
require("config.php");
header('Content-Disposition: attachment; filename="egresos.xls"');
include 'database.php';
?>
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
							  <th>Fecha/Hora</th>
							  <th>Tipo</th>
							  <th>Nro.</th>
							  <th>Retira</th>
							  <th>Destino</th>
							  <th>Proyecto/Tarea</th>
							  <th>Código</th>
							  <th>Concepto</th>
							  <th>Categoría</th>
							  <th>Unidad Medida</th>
							  <th>Cant. Total</th>
							  <th>Reservado</th>
							  <th>Efectivizado</th>
							  <th>Observaciones</th>
		                </tr>
		              </thead>
		             <tbody>
		              <?php     
						$pdo = Database::connect();
								 
						$sql = " SELECT ed.id, e.fecha_hora, te.tipo, e.nro, c.nombre, s.nombre, t.estructura, e.observaciones, m.codigo, m.concepto, cat.categoria, um.unidad_medida, ed.cantidad, ed.cantidad_reservada, ed.cantidad_efectivizada, p.nombre, te.id FROM egresos_detalle ed inner join unidades_medida um on um.id = ed.id_unidad_medida inner join egresos e on e.id = ed.id_egreso inner join tipos_egreso te on te.id = e.id_tipo_egreso inner join cuentas c on c.id = e.id_cuenta_retira inner join materiales m on m.id = ed.id_material inner join categorias cat on cat.id = m.id_categoria inner join sitios s on s.id = e.id_sitio_destino left join tareas t on t.id = e.id_tarea left join proyectos p on p.id = e.id_proyecto WHERE 1 ";
                        foreach ($pdo->query($sql) as $row) {
							echo '<tr>';
								echo '<td>'. $row[0] . '</td>';
								echo '<td>'. $row[1] . '</td>';
								echo '<td>'. $row[2] . '</td>';
                echo '<td>'. $row[3] . '</td>';
                echo '<td>'. $row[4] . '</td>';
								echo '<td>'. $row[5] . '</td>';
								if ($row[16] == 1) {
								echo '<td>'. $row[15] . '</td>';    
							} else if ($row[16] == 2) {
								echo '<td>'. $row[6] . '</td>';
							} else {
								echo '<td></td>';
							}
							
							echo '<td>'. $row[8] . '</td>';
							echo '<td>'. $row[9] . '</td>';
							echo '<td>'. $row[10] . '</td>';
							echo '<td>'. $row[11] . '</td>';
							echo '<td>'. $row[12] . '</td>';
							echo '<td>'. $row[13] . '</td>';
							echo '<td>'. $row[14] . '</td>';				
							echo '<td>'. $row[7] . '</td>';
							echo '</tr>';
					   }
					   Database::disconnect();
					  ?>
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