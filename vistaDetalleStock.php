<?php
if (!isset($ubicacion, $id, $cabecera, $tituloDetalle, $columnas, $filas, $volver)) {
  http_response_code(404);
  exit;
} ?>
<!DOCTYPE html>
<html lang="es">
  <head><?php
    include 'head_tables.php'; ?>
  </head>
  <body>
    <div class="page-wrapper"><?php
      include 'header.php'; ?>
      <div class="page-body-wrapper"><?php
        include 'menu.php'; ?>
        <div class="page-body"><?php
          include_once 'head_page.php'; ?>
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=escaparHtml($ubicacion)?> #<?=(int)$id?></h5>
                  </div>
                  <div class="card-body">
                    <div class="row"><?php
                      foreach ($cabecera as $etiqueta => $valor) { ?>
                        <div class="col-md-6">
                          <div class="form-group row">
                            <span class="col-sm-5 col-form-label"><?=escaparHtml($etiqueta)?></span>
                            <div class="col-sm-7">
                              <p class="form-control-plaintext mb-0 text-break"><?=escaparHtml($valor ?? '—')?></p>
                            </div>
                          </div>
                        </div><?php
                      } ?>
                    </div>
                  </div>
                </div>
                <div class="card">
                  <div class="card-header">
                    <h5><?=escaparHtml($tituloDetalle)?></h5>
                  </div>
                  <div class="card-body">
                    <div class="dt-ext table-responsive">
                      <table class="display" id="tablaDetalleStock">
                        <thead>
                          <tr><?php
                            foreach ($columnas as $titulo) { ?>
                              <th><?=escaparHtml($titulo)?></th><?php
                            } ?>
                          </tr>
                        </thead>
                        <tbody><?php
                          foreach ($filas as $fila) { ?>
                            <tr><?php
                              foreach ($columnas as $campo => $titulo) { ?>
                                <td><?=escaparHtml($fila[$campo] ?? '—')?></td><?php
                              } ?>
                            </tr><?php
                          } ?>
                        </tbody>
                        <tfoot>
                          <tr><?php
                            foreach ($columnas as $titulo) { ?>
                              <th><?=escaparHtml($titulo)?></th><?php
                            } ?>
                          </tr>
                        </tfoot>
                      </table>
                    </div>
                  </div>
                  <div class="card-footer">
                    <a href="<?=escaparHtml($volver)?>" class="btn btn-light">Volver</a>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div><?php
        include 'footer.php'; ?>
      </div>
    </div>
    <script src="assets/js/jquery-3.2.1.min.js"></script>
    <script src="assets/js/bootstrap/popper.min.js"></script>
    <script src="assets/js/bootstrap/bootstrap.js"></script>
    <script src="assets/js/icons/feather-icon/feather.min.js"></script>
    <script src="assets/js/icons/feather-icon/feather-icon.js"></script>
    <script src="assets/js/sidebar-menu.js"></script>
    <script src="assets/js/config.js"></script>
    <script src="assets/js/datatable/datatables/jquery.dataTables.min.js"></script>
    <script src="assets/js/chat-menu.js"></script>
    <script src="assets/js/tooltip-init.js"></script>
    <script src="assets/js/script.js"></script>
    <script>
      $(function () {
        const tabla = $('#tablaDetalleStock').DataTable({
          stateSave: false,
          responsive: false,
          language: {
            emptyTable: 'No hay información',
            info: 'Mostrando _START_ a _END_ de _TOTAL_ registros',
            infoEmpty: 'Mostrando 0 a 0 de 0 registros',
            infoFiltered: '(filtrado de _MAX_ registros)',
            thousands: '.',
            lengthMenu: 'Mostrar _MENU_ registros',
            search: 'Buscar:',
            zeroRecords: 'No hay resultados',
            paginate: {
              first: 'Primero',
              last: 'Último',
              next: 'Siguiente',
              previous: 'Anterior'
            }
          }
        });
        tabla.columns().every(function () {
          const columna = this;
          const titulo = columna.header().textContent;
          const filtro = $('<input>', {
            type: 'text',
            size: titulo.length,
            placeholder: titulo,
            'aria-label': titulo
          });
          $(columna.footer()).empty().append(filtro);
          filtro.on('input', function () {
            if (columna.search() !== this.value) {
              columna.search(this.value).draw();
            }
          });
        });
      });
    </script>
  </body>
</html>
