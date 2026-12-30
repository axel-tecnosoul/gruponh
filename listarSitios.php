<?php
require("config.php");
include 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$entrada = $_POST;
if (isset($_GET['volver']) && empty($entrada)) {
    $entrada = $_SESSION['filtros_sitios'] ?? [];
}
$filtros = filtrosSitios($entrada);
$_SESSION['filtros_sitios'] = [
    'nro' => $filtros['nro'],
    'nombre' => $filtros['nombre'],
    'cliente' => $filtros['cliente'],
    'id_empresa' => (string)$filtros['id_empresa'],
    'activo' => $filtros['activo']
];
$empresaSeleccionada = $filtros['id_empresa'];
$empresasFiltro = obtenerEmpresasFiltro(Database::connect());
Database::disconnect();
$estados = ['1' => 'Activos', '0' => 'Inactivos', 'todos' => 'Todos'];
$_SESSION['token_eliminar_sitio'] ??= bin2hex(random_bytes(32));
$aviso = $_SESSION['aviso_sitio'] ?? '';
$error = $_SESSION['error_sitio'] ?? '';
unset($_SESSION['aviso_sitio'], $_SESSION['error_sitio']); ?>
<!DOCTYPE html>
<html lang="en">
  <head>
  <?php include('head_tables.php');?>
  <style>
	.truncate {
	  max-width:50px;
	  white-space: nowrap;
	  overflow: hidden;
	  text-overflow: ellipsis;
	}
  </style>
  </head>
  <body>
    <!-- page-wrapper Start-->
    <div class="page-wrapper">
      <!-- Page Header Start-->
      <?php include('header.php');?>
     
      <!-- Page Header Ends                              -->
      <!-- Page Body Start-->
      <div class="page-body-wrapper">
        <!-- Page Sidebar Start-->
        <?php include('menu.php');?>
        <!-- Page Sidebar Ends-->
        <!-- Right sidebar Start-->
        <!-- Right sidebar Ends-->
        <div class="page-body"><?php
          $ubicacion="Sitios ";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
		    <div class="row">
			<div class="col-md-12">
				<div class="card">
				  <div class="card-body">
                    <?php if ($error !== '') { ?>
                        <div class="alert alert-danger" role="alert"><?=escaparHtml($error)?></div><?php
                    }
                    if ($aviso !== '') { ?>
                        <div class="alert alert-success" role="status"><?=escaparHtml($aviso)?></div><?php
                    } ?>
                    <form class="form-inline theme-form mt-3" name="form1" method="post" action="listarSitios.php"><?php
                        include 'filtroEmpresaListado.php'; ?>
                        <div class="form-group mb-0">
                            <label for="activo" class="mr-2">Estado</label>
                            <select class="form-control" name="activo" id="activo"><?php
                                foreach ($estados as $valor => $etiqueta) { ?>
                                    <option value="<?=escaparHtml((string)$valor)?>"<?php
                                    if ($filtros['activo'] === (string)$valor) { ?> selected<?php
                                    } ?>><?=escaparHtml($etiqueta)?></option><?php
                                } ?>
                            </select>
                        </div>
                        <div class="form-group mb-0">
                            <label for="nro" class="mr-2">Nro. sitio</label>
                            <input class="form-control" size="5" type="text" value="<?=escaparHtml($filtros['nro'])?>" name="nro" id="nro">
                        </div>
                        <div class="form-group mb-0">
                            <label for="nombre" class="mr-2">Nombre</label>
                            <select class="form-control" style="width:200px;" name="nombre" id="nombre">
                                <option value="">Todos</option><?php
                                if ($filtros['nombre'] !== '') { ?>
                                    <option selected><?=escaparHtml($filtros['nombre'])?></option><?php
                                } ?>
                            </select>
                        </div>
                        <div class="form-group mb-0">
                            <label for="cliente" class="mr-2">Dueño</label>
                            <input class="form-control" size="16" type="text" value="<?=escaparHtml($filtros['cliente'])?>" name="cliente" id="cliente">
                        </div>
					  <div class="form-group mb-0">
						<button class="btn btn-primary" onclick="document.form1.target='_self';document.form1.action='listarSitios.php'">Buscar</button>
					  </div>
					</form>
				</div>
			  </div>
			</div>
			</div>
            <div class="row">
              <!-- Zero Configuration  Starts-->
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?php echo $ubicacion; if (!empty(tienePermiso(273))) { ?><a href="nuevoSitio.php"><img src="img/icon_alta.png" width="24" height="25" border="0" alt="Nuevo" title="Nuevo"></a><?php } ?>&nbsp;<a href="#" onclick="jsExportar();"><img src="img/xls.png" width="24" height="25" border="0" alt="Exportar" title="Exportar"></a>&nbsp;<a href="#" onclick="jsMapa();"><img src="img/copa.png" width="24" height="25" border="0" alt="Mapa Sitios" title="Mapa Sitios"></a>
					&nbsp;&nbsp;
					<?php 
					echo '<a href="#" id="link_ver_sitio"><img src="img/eye.png" width="24" height="15" border="0" alt="Ver" title="Ver"></a>';
					echo '&nbsp;&nbsp;';
					if (!empty(tienePermiso(274))) {
						echo '<a href="#" id="link_modificar_sitio"><img src="img/icon_modificar.png" width="24" height="25" border="0" alt="Modificar" title="Modificar"></a>';
						echo '&nbsp;&nbsp;';
						echo '<a href="#" id="link_adjuntar_sitio"><img src="img/import.png" width="24" height="25" border="0" alt="Adjuntar" title="Adjuntar"></a>';
						echo '&nbsp;&nbsp;';
					}
					if (!empty(tienePermiso(277))) {
						echo '<a href="#" id="link_nuevo_proyecto"><img src="img/icon_alta.png" width="24" height="25" border="0" alt="Nuevo Proyecto" title="Nuevo Proyecto"></a>';
						echo '&nbsp;&nbsp;';
					}
					if (!empty(tienePermiso(273))) {
						echo '<a href="#" id="link_nuevo_sitio"><img src="img/edit3.png" width="24" height="25" border="0" alt="Nuevo Subsitio" title="Nuevo Subsitio"></a>';
						echo '&nbsp;&nbsp;';
					}
					if (!empty(tienePermiso(275))) {
						echo '<a href="#" id="link_eliminar_sitio"><img src="img/icon_baja.png" width="24" height="25" border="0" alt="Eliminar" title="Eliminar"></a>';
						echo '&nbsp;&nbsp;';
					}
					?>
					</h5>
                  </div>
                  <div class="card-body">
                    <div class="dt-ext table-responsive">
                      <table class="display truncate" id="dataTables-example666">
                        <thead>
                          <tr>
							  <th class="d-none">ID</th>
                              <th>Empresa</th>
                              <th>Sitio</th>
							  <th>Subsitio</th>
							  <th>Nombre</th>
                              <th>Estado</th>
                              <th>Dueño</th>
							  <th>País</th>
							  <th>Provincia</th>
							  <th>Localidad</th>
							  <th>Dirección</th>
                          </tr>
                        </thead>
                        <tbody>
                        </tbody>
						
                      </table>
                    </div>
                  </div>
                </div>
              </div>
              <!-- Zero Configuration  Ends-->
              <!-- Feature Unable /Disable Order Starts-->
            </div>
          </div>
          <!-- Container-fluid Ends-->
        </div>
        <!-- footer start-->
        <?php include("footer.php"); ?>
      </div>
    </div>
    <div class="modal fade modal-confirmacion-tabla" id="modalEliminar" data-ruta-confirmacion="eliminarSitio.php" data-metodo-confirmacion="post" data-csrf-token="<?=escaparHtml($_SESSION['token_eliminar_sitio'])?>" tabindex="-1" role="dialog" aria-labelledby="modalEliminarLabel" aria-hidden="true">
      <div class="modal-dialog" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="modalEliminarLabel">Confirmación</h5>
            <button class="close" type="button" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">×</span></button>
          </div>
          <div class="modal-body">¿Eliminar definitivamente el sitio? Esta acción solo está disponible si no tiene subsitios ni registros asociados. Para conservar el historial, desactivalo en Modificar.</div>
          <div class="modal-footer">
            <a class="btn btn-primary confirmar-accion">Eliminar</a>
            <button class="btn btn-light" type="button" data-dismiss="modal">Volver</button>
          </div>
        </div>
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
    <script src="assets/js/confirmaciones-tablas.js"></script>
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
    <!-- Plugins JS Ends-->
    <!-- Plugins JS Ends-->
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
    <link rel="stylesheet" type="text/css" href="assets/css/select2.css">
    <script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
  <script>
    $(document).ready(function() {
    // Setup - add a text input to each footer cell
    
	$('#dataTables-example666').DataTable({
        stateSave: false,
        ajax: {
            url: 'listarSitiosAjax.php',
            data: <?=json_encode($filtros, JSON_HEX_TAG | JSON_HEX_AMP)?>
        },
        order: [[1, 'asc'], [2, 'asc'], [3, 'asc']],
        columnDefs: [{
            targets: 5,
            render: function(activo, tipo) {
                if (tipo !== 'display') {
                    return ['Inactivo', 'Activo'][activo];
                }
                if (activo === 1) {
                    return '<span class="badge badge-success">Activo</span>';
                }
                return '<span class="badge badge-secondary">Inactivo</span>';
            }
        }],
		
        responsive: false,
		serverSide: true,
		searching: false,
		
        processing: true,
		rowCallback: function(row, data, index) {
			$('td:eq(0)', row).addClass('d-none');
		},
		dom: 'Bfrtp<"bottom"l>',
        buttons: [
            'excel'
        ],
		lengthMenu: [
        [10, 25, 50, 100, 500, 1000], // Cantidades de registros disponibles
        [10, 25, 50, 100, 500, 1000]  // Texto mostrado en el menú desplegable
		],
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
    var table = $('#dataTables-example666').DataTable();
    table.on('draw', function() {
        $('#link_ver_sitio, #link_modificar_sitio, #link_adjuntar_sitio, #link_nuevo_proyecto, #link_nuevo_sitio').attr('href', '#');
    });
 
	$("#link_ver_sitio").on("click",function(){
        let l=document.location.href;
        if(this.href==l || this.href==l+"#"){
          alert("Por favor seleccione un sitio para ver detalle")
        }
      })
	  $("#link_modificar_sitio").on("click",function(){
        let l=document.location.href;
        if(this.href==l || this.href==l+"#"){
          alert("Por favor seleccione un sitio para modificar")
        }
      })
	  $("#link_adjuntar_sitio").on("click",function(){
        let l=document.location.href;
        if(this.href==l || this.href==l+"#"){
          alert("Por favor seleccione un sitio para adjuntar documentación")
        }
      })
	  $("#link_nuevo_proyecto").on("click",function(){
        let l=document.location.href;
        if(this.href==l || this.href==l+"#"){
          alert("Seleccioná un sitio activo para añadir un proyecto.")
        }
      })
		$("#link_nuevo_sitio").on("click",function(){
        let l=document.location.href;
        if(this.href==l || this.href==l+"#"){
          alert("Seleccioná un sitio activo para crear un subsitio.")
        }
      })
	  $("#link_eliminar_sitio").on("click",function(){
        /*let l=document.location.href;
        if(this.href==l || this.href==l+"#"){*/
        let target=this.dataset.target;
        if(target==undefined || target=="#"){
          alert("Por favor seleccione un sitio para eliminar")
        }
      })	  
	//$('#dataTables-example666').find("tbody tr td").not(":last-child").on( 'click', function () {
    $(document).on("click","#dataTables-example666 tbody tr td", function(){
        var t=$(this).parent();
        //t.parent().find("tr").removeClass("selected");

        const datos = table.row(t).data();
        if (!datos) {
            return;
        }
        const id_sitio = datos[0];
        const activo = datos[5] === 1;
        if(t.hasClass('selected')){
          deselectRow(t);
          $("#link_ver_sitio").attr("href","#");
          $("#link_modificar_sitio").attr("href","#");
          $("#link_adjuntar_sitio").attr("href","#");
          $("#link_nuevo_proyecto").attr("href","#");
          $("#link_nuevo_sitio").attr("href","#");
          $("#link_eliminar_sitio").attr("data-target", "#");
        }else{
          table.rows().nodes().each( function (rowNode, index) {
            $(rowNode).removeClass("selected");
          });
          selectRow(t);
          $("#link_ver_sitio").attr("href","verSitio.php?id="+id_sitio);
          $("#link_modificar_sitio").attr("href","modificarSitio.php?id="+id_sitio);
          $("#link_adjuntar_sitio").attr("href","adjuntarSitio.php?id="+id_sitio);
          $("#link_nuevo_proyecto, #link_nuevo_sitio").attr("href", "#");
          if (activo) {
              $("#link_nuevo_proyecto").attr("href", "nuevoProyecto.php?idSitio=" + id_sitio);
              $("#link_nuevo_sitio").attr("href", "nuevoSitio.php?id=" + id_sitio);
          }
          prepararConfirmacion("#link_eliminar_sitio", "#modalEliminar", "eliminarSitio.php?id=" + id_sitio, t, {
              mensaje: "¿Eliminar definitivamente " + t.find('td').eq(1).text() + " " + datos[2] + "-" + datos[3] + "? Solo se permite sin proyectos, subsitios, adjuntos ni egresos. Si es el último número, podrá reutilizarse. Para conservarlo, desactivá el sitio en Modificar."
          });
        }
      });
    
	} );
	
	function selectRow(t){
      t.addClass('selected');
    }
    function deselectRow(t){
      t.removeClass('selected');
    }
	
	function jsExportar() {
        document.location.href = "exportSitios.php?" + $(document.forms.form1).serialize();
	}
	function jsMapa() {
        document.location.href = "mapaSitios.php?" + $(document.forms.form1).serialize();
	}
    
    </script>
    <script src="https://cdn.datatables.net/plug-ins/1.10.15/i18n/Spanish.json"></script>
    <script>
    // Filtro "Nombre Sitio": select2 con búsqueda sobre los sitios existentes
    $("#nombre").select2({
        width: '200px',
        placeholder: "Todos",
        allowClear: true,
        minimumResultsForSearch: 0,
        ajax: {
            url: "ajaxNombresSitios.php",
            dataType: "json",
            delay: 250,
            data: function (params) {
                return { q: params.term || "", listado: 1, activo: $('#activo').val(), id_empresa: $('#id_empresa').val() };
            },
            processResults: function (data) {
                return {
                    results: [{ id: "", text: "Todos" }].concat($.map(data, function (nombre) {
                        return { id: nombre, text: nombre };
                    }))
                };
            }
        }
    });
    $('#activo, #id_empresa').on('change', function() {
        $('#nombre').val('').trigger('change');
    });
    </script>
    <!-- Plugin used-->
  </body>
</html>