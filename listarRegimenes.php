<?php
require("config.php");
require_once __DIR__ . '/FacturacionARCA.php';
$pdo = Database::connect();
$regimenes = $pdo->query('SELECT codigo, articulo, regimen, porcentaje, monto, signo_cpr, signo_vta, clase_impuesto_bejerman, tipo_regimen_bejerman, computo_venta_bejerman, habilitado_bejerman FROM regimenes_facturacion WHERE anulado = 0')->fetchAll(PDO::FETCH_ASSOC);
foreach ($regimenes as &$regimen) {
    $regimen['datos_bejerman'] = FacturacionARCA::datosBejermanRegimen($regimen);
}
unset($regimen);
Database::disconnect(); ?>
<!DOCTYPE html>
<html lang="en">
  <head>
    <?php include('head_tables.php');?>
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
          $ubicacion="Regimenes ";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <!-- Zero Configuration  Starts-->
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5>
                      <?=escaparHtml($ubicacion)?>
                      <a href="importRegimenes.php" title="Importar Excel"><img src="img/xls.png" width="24" height="25" border="0" alt="Importar Excel" title="Importar Excel"></a>
                    </h5>
                  </div>
                  <div class="card-body">
                    <div class="dt-ext table-responsive">
                      <table class="display" id="dataTables-example666">
                        <thead>
                          <tr>
                            <th>Código</th>
                            <th>Artículo</th>
                            <th>Regimen</th>
                            <th>Porcentaje</th>
                            <th>Monto</th>
                            <th>Clase de impuesto</th>
                            <th>Tipo de régimen</th>
                            <th>Cómputo en ventas</th>
                            <th>Habilitado en Bejerman</th>
                            <th>Signo en compras</th>
                            <th>Signo en ventas</th>
                          </tr>
                        </thead>
                        <tbody><?php
                          foreach ($regimenes as $row) { ?>
                            <tr>
                              <td><?=escaparHtml((string)$row['codigo'])?></td>
                              <td><?=escaparHtml((string)$row['articulo'])?></td>
                              <td><?=escaparHtml($row['regimen'])?></td>
                              <td><?=number_format((float)$row['porcentaje'], 2, ',', '.')?>%</td>
                              <td><?=number_format((float)$row['monto'], 2, ',', '.')?></td>
                              <td><?=escaparHtml($row['datos_bejerman']['Clase de impuesto'])?></td>
                              <td><?=escaparHtml($row['datos_bejerman']['Tipo de régimen'])?></td>
                              <td><?=escaparHtml($row['datos_bejerman']['Cómputo en ventas'])?></td>
                              <td><?=escaparHtml($row['datos_bejerman']['Habilitado en Bejerman'])?></td>
                              <td><?=escaparHtml($row['datos_bejerman']['Signo en compras'])?></td>
                              <td><?=escaparHtml($row['datos_bejerman']['Signo en ventas'])?></td>
                            </tr><?php
                          } ?>
                        </tbody>
						            <tfoot>
                          <tr>
                            <th>Código</th>
                            <th>Artículo</th>
                            <th>Regimen</th>
                            <th>Porcentaje</th>
                            <th>Monto</th>
                            <th>Clase de impuesto</th>
                            <th>Tipo de régimen</th>
                            <th>Cómputo en ventas</th>
                            <th>Habilitado en Bejerman</th>
                            <th>Signo en compras</th>
                            <th>Signo en ventas</th>
                          </tr>
                        </tfoot>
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
    <!-- Plugins JS Ends-->
    <!-- Plugins JS Ends-->
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
  <script>
    $(document).ready(function() {
      // Setup - add a text input to each footer cell
      $('#dataTables-example666 tfoot th').each( function () {
        var title = $(this).text();
        $(this).html( '<input type="text" size="'+title.length+'" placeholder="'+title+'" />' );
      } );

	    $('#dataTables-example666').DataTable({
        stateSave: false,
        responsive: false,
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
          }
        }
      });
 
      // DataTable
      var table = $('#dataTables-example666').DataTable();
 
      // Apply the search
      table.columns().every( function () {
        var that = this;
 
        $( 'input', this.footer() ).on( 'keyup change', function () {
          if ( that.search() !== this.value ) {
            that.search( this.value ).draw();
          }
        });
		  });
		
    });
    </script>
    <script src="https://cdn.datatables.net/plug-ins/1.10.15/i18n/Spanish.json"></script>
    <!-- Plugin used-->
  </body>
</html>
