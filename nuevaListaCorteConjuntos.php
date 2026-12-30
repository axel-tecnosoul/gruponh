<?php
require("config.php");
if (empty($_SESSION['user'])) {
  header("Location: index.php");
  die("Redirecting to index.php");
}
require 'database.php';
$prod = isset($_REQUEST['prod']) ? (int)$_REQUEST['prod'] : null;
$prodQuery = $prod ? '?prod=' . $prod : '';
$prodParam = $prod ? '&prod=' . $prod : '';

if(isset($_GET["id_lista_corte"])){
  $id_lista_corte = filter_input(INPUT_GET, 'id_lista_corte', FILTER_VALIDATE_INT);
} else {
  $id_lista_corte = false;
}
if (!$id_lista_corte) {
  header("Location: listarListasCorte.php$prodQuery");
  die("Redirecting to listarListasCorte.php");
}

if (!empty($_POST)) {
    
  // insert data
  $pdo = Database::connect();
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

  /*var_dump($_POST);
  var_dump($_GET);
  die();*/

  $detalleAuditoria = null;
  if (isset($_POST['btn2']) or isset($_POST['btn3'])) {

    if(isset($_POST['btn2'])){
      $id_lista_corte_conjunto = filter_input(INPUT_POST,'btn2',FILTER_VALIDATE_INT);
      $redirect="nuevaListaCorteConjuntos.php?id_lista_corte=".$id_lista_corte.$prodParam;
    }
    if(isset($_POST['btn3'])){
      $id_lista_corte_conjunto = filter_input(INPUT_POST,'btn3',FILTER_VALIDATE_INT);
      $redirect="nuevaListaCortePosiciones.php?id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam;
    }
	
    if (!$id_lista_corte_conjunto || $id_lista_corte_conjunto < 1) {
      http_response_code(400);
      exit;
    }

    $sql = "SELECT count(*) cant FROM `listas_corte_conjuntos` WHERE nombre = ? and id_lista_corte = ? and id <> ? ";
    $q = $pdo->prepare($sql);
    $q->execute([$_POST['nombre'],$id_lista_corte,$id_lista_corte_conjunto]);
    $data = $q->fetch(PDO::FETCH_ASSOC);
	
    if ($data['cant'] == 0) {
      $sql = "UPDATE listas_corte_conjuntos SET nombre = ?, cantidad = ? WHERE id = ?";
      $q = $pdo->prepare($sql);
      $cantidad = filter_input(INPUT_POST,'cantidad',FILTER_VALIDATE_FLOAT);
      $q->execute([$_POST['nombre'],$cantidad,$id_lista_corte_conjunto]);

      // La cantidad de conjuntos multiplica el peso total del conjunto.
      recalcularPesoConjunto($pdo, $id_lista_corte_conjunto);
      $detalleAuditoria = "Modificación de Conjunto ID #$id_lista_corte_conjunto de Lista de Corte";
    } else {
      $redirect="nuevaListaCorteConjuntos.php?error=1&id_lista_corte=".$id_lista_corte.$prodParam;
    }
    

  }else{
    $peso=0;
    $id_estado_lista_corte_conjuntos=1;
	
    $sql = "SELECT count(*) cant FROM `listas_corte_conjuntos` WHERE nombre = ? and id_lista_corte = ?";
    $q = $pdo->prepare($sql);
    $q->execute([$_POST['nombre'],$id_lista_corte]);
    $data = $q->fetch(PDO::FETCH_ASSOC);
	
    if ($data['cant'] == 0) {
      $sql = "INSERT INTO listas_corte_conjuntos (id_lista_corte, nombre, cantidad, peso, id_estado_lista_corte_conjuntos) VALUES (?,?,?,?,?)";
      $q = $pdo->prepare($sql);
      $cantidad = filter_input(INPUT_POST,'cantidad',FILTER_VALIDATE_FLOAT);
      $q->execute([$id_lista_corte,$_POST['nombre'],$cantidad,$peso,$id_estado_lista_corte_conjuntos]);
      $id_lista_corte_conjunto = $pdo->lastInsertId();
      
      $detalleAuditoria = "Nuevo Conjunto ID #$id_lista_corte_conjunto de Lista de Corte";

      $redirect="nuevaListaCortePosiciones.php?id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam;
    } else {
      $redirect="nuevaListaCorteConjuntos.php?error=1&id_lista_corte=".$id_lista_corte.$prodParam;
    }
  }

  if ($detalleAuditoria !== null) {
    $enlace = 'verConjuntoListaCorte.php?id=' . $id_lista_corte_conjunto . $prodParam;
    $q = $pdo->prepare("INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link)
      VALUES (NOW(), ?, ?, 'Listas de Corte', ?)");
    $q->execute([$_SESSION['user']['id'], $detalleAuditoria, $enlace]);
  }

  Database::disconnect();
  header("Location: ".$redirect);

}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sql = "SELECT nombre, numero, nro_revision, id_proyecto FROM listas_corte WHERE id = ? ";
$q = $pdo->prepare($sql);
$q->execute([$id_lista_corte]);
$data = $q->fetch(PDO::FETCH_ASSOC);

$descripcionProyecto = getDescripcionProyecto($pdo, $data["id_proyecto"]);

$sql = "SELECT COUNT(*) FROM listas_corte_conjuntos WHERE id_lista_corte = ?";
$q = $pdo->prepare($sql);
$q->execute([$id_lista_corte]);
$cantidadConjuntos = (int)$q->fetchColumn();

Database::disconnect();?>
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
          $ubicacion="Nuevo Conjunto";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <?php if (!empty($_SESSION['flash_message'])) {
              $flashMessage = $_SESSION['flash_message'];
              unset($_SESSION['flash_message']);
              $flashType = in_array($flashMessage['type'] ?? '', ['success', 'warning', 'danger', 'info'], true)
                ? $flashMessage['type']
                : 'info'; ?>
              <div class="alert alert-<?=$flashType?>" role="alert">
                <?=htmlspecialchars($flashMessage['message'] ?? '', ENT_QUOTES, 'UTF-8')?>
              </div>
            <?php } ?>
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5>Conjuntos de la Lista de Corte Nº <?=$data['numero']?> - Rev <?=$data['nro_revision']?> - <?=$data['nombre'].$descripcionProyecto?>
                      &nbsp;&nbsp;<?php
                      if (!empty(tienePermiso(329))) {?>
                        <img src="img/icon_modificar.png" id="link_modificar_conjunto" style="cursor: pointer;" width="24" height="25" border="0" alt="Modificar" title="Modificar">&nbsp;&nbsp;<?php
                      }
                      if (!empty(tienePermiso(330))) {?>
                        <a href="#" id="link_eliminar_conjunto"><img src="img/icon_baja.png" width="24" height="25" border="0" alt="Eliminar" title="Eliminar"></a>&nbsp;&nbsp;<?php
                      }
                      /*if (!empty(tienePermiso(331))) {?>
                        <a href="#" id="link_nueva_posicion"><img src="img/edit3.png" width="24" height="25" border="0" alt="Nueva Posición" title="Nueva Posición"></a>&nbsp;&nbsp;<?php
                      }*/?>
                      <a href="#" id="link_ver_posicion"><img src="img/eye.png" width="24" height="15" border="0" alt="Ver Posiciones" title="Ver Posiciones"></a>&nbsp;&nbsp;
                    </h5>
                  </div>
                  <form class="form theme-form" role="form" method="post" action="nuevaListaCorteConjuntos.php?id_lista_corte=<?=$id_lista_corte?><?= $prodParam ?>">
                    <input type="hidden" name="prod" value="<?= $_REQUEST['prod'] ?? '' ?>">
                    <div class="card-body">
                      <div class="row">
                        <div class="col">
                          <div class="form-group row">
                            <div class="col-12">
                              <table class="display" id="dataTables-example667">
                                <thead>
                                  <tr>
                                    <th>ID</th>
                                    <th>Nombre</th>
                                    <th>Cantidad</th>
                                    <th>Peso total kg</th>
                                    <th>Estado</th>
                                  </tr>
                                </thead>
                                <tfoot>
                                  <tr>
                                    <th>ID</th>
                                    <th>Nombre</th>
                                    <th>Cantidad</th>
                                    <th>Peso total kg</th>
                                    <th>Estado</th>
                                  </tr>
                                </tfoot>
                                <tbody><?php
                                  $pdo = Database::connect();
                                  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                                  
                                  $sql = " SELECT c.id, c.nombre, c.cantidad, c.peso, e.estado FROM listas_corte_conjuntos c inner join estados_lista_corte_conjuntos e on e.id = c.id_estado_lista_corte_conjuntos WHERE c.id_lista_corte = ?";
                                  $q = $pdo->prepare($sql);
                                  $q->execute([$id_lista_corte]);
                                  while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                                    $pesoConjunto = calcularPesoConjunto($pdo, (int)$row["id"]);?>
                                    <tr>
                                      <td><?=$row["id"]?></td>
                                      <td><?=$row["nombre"]?></td>
                                      <td><?=$row["cantidad"]?></td>
                                      <td><?=number_format($pesoConjunto,2,',','.')?></td>
                                      <td><?=$row["estado"]?></td>
                                    </tr><?php
                                  }
                                  Database::disconnect();?>
                                </tbody>
                              </table>
                            </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Nombre del Conjunto(*)</label>
                            <div class="col-sm-9">
                              <input name="nombre" type="text" maxlength="99" autofocus class="form-control" required="required"><?php
                              if (!empty($_GET['error'])) {
                                echo "*El nombre del conjunto ya existe";
                              }?>
							              </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Cantidad(*)</label>
                            <div class="col-sm-9">
                              <input name="cantidad" data-original="" type="number" step="0.01" class="form-control" required="required">
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-12">
                        <!-- <button class="btn btn-primary" type="submit">Crear</button>
						            <a href="listarListasCorte.php" class="btn btn-light">Volver</a> -->

                        <button type="submit" value="1" name="btn1" id="addConjunto" class="btn btn-success">Crear y Agregar Posiciones</button>
                        <button type="submit" value="2" name="btn2" id="editConjunto" class="btn btn-success d-none">Modificar</button>
                        <button type="submit" value="3" name="btn3" id="editConjuntoGoPosiciones" class="btn btn-primary d-none">Modificar e ir a Posiciones</button>
                        <button type="button" id="cancelEditConjunto" class="btn btn-light d-none">Cancelar Modificar</button>
                        <?php if ($cantidadConjuntos > 0) { ?>
                        <button class="btn btn-primary" type="button" id="btnEnviarAprobacion">Enviar a aprobación</button>
                        <?php } ?>
                        <a href='listarListasCorte.php<?= $prodQuery ?>' id="volverListaCorte" class="btn btn-danger">Guardar y volver al listado</a>
                      </div>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          </div>
          <!-- Container-fluid Ends-->
        </div>

        <div class="modal fade" id="modalEnviarAprobacion" tabindex="-1" role="dialog">
          <div class="modal-dialog" role="document">
            <div class="modal-content">
              <form id="formEnviarAprobacion" method="post" action="enviarAprobacionListaCorte.php?id_lista_corte=<?=$id_lista_corte?><?= $prodParam ?>">
                <input type="hidden" name="prod" value="<?= $_REQUEST['prod'] ?? '' ?>">
                <div class="modal-header">
                  <h5 class="modal-title">Confirmar envío a aprobación</h5>
                  <button type="button" class="close" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                  <p>¿Estás seguro de que quieres enviar esta revisión a aprobación?</p>
                </div>
                <div class="modal-footer">
                  <button type="button" class="btn btn-light" data-dismiss="modal">Cancelar</button>
                  <button type="submit" class="btn btn-primary">Confirmar</button>
                </div>
              </form>
            </div>
          </div>
        </div>

        <!-- Modal para eliminas conjuntos -->
        <div class="modal fade" id="eliminarConjunto" tabindex="-1" role="dialog" aria-labelledby="exampleModalConjuntoLabel" aria-hidden="true">
          <div class="modal-dialog" role="document">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title" id="exampleModalConjuntoLabel">Confirmación</h5>
                <button class="close" type="button" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">×</span></button>
              </div>
              <div class="modal-body">¿Está seguro que desea eliminar el conjunto?</div>
              <div class="modal-footer">
                <a href="#" class="btn btn-primary">Eliminar</a>
                <button class="btn btn-light" type="button" data-dismiss="modal" aria-label="Close">Volver</button>
              </div>
            </div>
          </div>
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
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
    <!-- Plugin used-->
    <script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
    <script>
        $(document).ready(function () {
          $('#btnEnviarAprobacion').on('click', function(){
            let nombre = $("input[name='nombre']").val();
            let cantidad = $("input[name='cantidad']").val();
            if(nombre !== "" || cantidad !== ""){
              alert("No se puede enviar a aprobación si hay datos sin guardar.");
              return false;
            }
            $('#modalEnviarAprobacion').modal('show');
          });

        // Setup - add a text input to each footer cell
        $('#dataTables-example667 tfoot th').each( function () {
          var title = $(this).text();
          $(this).html( '<input type="text" size="'+title.length+'" size="'+title.length+'" placeholder="'+title+'" />' );
        } );

	      var table = $('#dataTables-example667').DataTable({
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
        //var table = $('#dataTables-example667').DataTable();
        // Apply the search
        table.columns().every( function () {
          var that = this;
          $( 'input', this.footer() ).on( 'keyup change', function () {
            if ( that.search() !== this.value ) {
              that.search( this.value ).draw();
            }
          });
        } );

        //$('#dataTables-example667').find("tbody tr td").not(":last-child").on( 'click', function () {
        $(document).on("click","#dataTables-example667 tbody tr td", function(){
          var t=$(this).parent();
          //t.parent().find("tr").removeClass("selected");

          let id_conjunto=t.find("td:first-child").html();
          if(t.hasClass('selected')){
            deselectRow(t);
            $("#link_ver_conjunto_lc").attr("href","#");
            $("#link_modificar_conjunto").attr("href","#");
            //$("#link_eliminar_conjunto").attr("href","#");
            $("#link_ver_posicion").attr("href","#");
            $("#link_eliminar_conjunto").data("id","");
            $("#link_nueva_posicion").attr("href","#");
          }else{
            table.rows().nodes().each( function (rowNode, index) {
              $(rowNode).removeClass("selected");
            });
            selectRow(t);
            $("#link_ver_conjunto_lc").attr("href","verConjuntoListaCorte.php?id="+id_conjunto+"<?= $prodParam ?>");
            //$("#link_modificar_conjunto").attr("href","modificarListaCorteConjunto.php?id="+id_conjunto);
            $("#link_modificar_conjunto").on("click",function(){
              let nombre = t.find("td:nth-child(2)").html();
              let cantidad = t.find("td:nth-child(3)").html();
              $("input[name='nombre']").val(nombre).focus()
              $("input[name='cantidad']").val(cantidad).attr("data-original",cantidad)
              $("#editConjunto").val(id_conjunto)
              $("#editConjuntoGoPosiciones").val(id_conjunto)

              if($("#editConjunto").hasClass("d-none")){
                $("#addConjunto").toggleClass("d-none")
                $("#editConjunto").toggleClass("d-none")
                $("#editConjuntoGoPosiciones").toggleClass("d-none")
                $("#cancelEditConjunto").toggleClass("d-none")
                $("#volverListaCorte").toggleClass("d-none")
              }
            })
            $("#link_ver_posicion").attr("href","nuevaListaCortePosiciones.php?modo=update&id_lista_corte_conjunto="+id_conjunto+"<?= $prodParam ?>");
            //$("#link_eliminar_conjunto").attr("href","eliminarConjuntoListaCorte.php?id="+id_conjunto);
            $("#link_eliminar_conjunto").data("id",id_conjunto);
            $("#link_nueva_posicion").attr("href","nuevaListaCortePosiciones.php?id_lista_corte_conjunto="+id_conjunto+"<?= $prodParam ?>");
          }
        });
    
      });

      $("#link_eliminar_conjunto").on("click",function(){
        let id_conjunto=$(this).data("id")
        if(id_conjunto!="" && id_conjunto>0){
          let modal=$("#eliminarConjunto")
          modal.modal("show")
          modal.find(".modal-footer a").attr("href","eliminarConjuntoListaCorte.php?id="+id_conjunto+"<?= $prodParam ?>")
        }
      });

      $("#cancelEditConjunto").on("click",function(){
        $("input[name='nombre']").val("")
        $("input[name='cantidad']").val("")
        $("#addConjunto").toggleClass("d-none")
        $("#editConjunto").toggleClass("d-none")
        $("#editConjuntoGoPosiciones").toggleClass("d-none")
        $("#editConjunto").val("")
        $("#editConjuntoGoPosiciones").val("")
        $("#cancelEditConjunto").toggleClass("d-none")
        $("#volverListaCorte").toggleClass("d-none")
      })

      $("#volverListaCorte").on("click", function(e){
        let nombre = $("input[name='nombre']").val();
        let cantidad = $("input[name='cantidad']").val();
        if(nombre !== "" || cantidad !== ""){
          alert("No se puede guardar y volver si hay datos sin crear.");
          e.preventDefault();
        }
      });

      function selectRow(t){
        t.addClass('selected');
      }
      function deselectRow(t){
        t.removeClass('selected');
      }
    </script>
  </body>
</html>
