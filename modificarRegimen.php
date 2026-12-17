<?php
require('config.php');
require_once __DIR__ . '/FacturacionARCA.php';
if (!tienePermiso(388)) {
    http_response_code(403);
    exit('No tiene permiso para modificar regímenes.');
}
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(400);
    exit('El régimen seleccionado no es válido.');
}
$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$consulta = $pdo->prepare('SELECT * FROM regimenes_facturacion WHERE id = ?');
$consulta->execute([$id]);
$data = $consulta->fetch(PDO::FETCH_ASSOC);
if (!$data) {
    http_response_code(404);
    exit('El régimen ya no existe.');
}
if (empty($_SESSION['csrf_regimen'])) {
    $_SESSION['csrf_regimen'] = bin2hex(random_bytes(32));
}
$tratamientosArca = FacturacionARCA::tratamientosTributoArca();
$tratamientoGuardado = $data['codigo_tributo_arca'] ?? null;
$tratamientoSugerido = FacturacionARCA::sugerirTratamientoTributoArca($data);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['csrf_regimen'], $token)) {
        http_response_code(403);
        exit('La sesión del formulario expiró.');
    }
    $codigoTributo = $_POST['codigo_tributo_arca'] ?? '';
    if (!is_string($codigoTributo) || ($codigoTributo !== ''
        && (!ctype_digit($codigoTributo) || !isset($tratamientosArca[(int)$codigoTributo])))) {
        http_response_code(400);
        exit('Seleccione un tratamiento ARCA válido.');
    }
    if ($codigoTributo === '') {
        $codigoTributo = null;
    } else {
        $codigoTributo = (int)$codigoTributo;
    }
    $pdo->beginTransaction();
    try {
        // Los datos maestros se actualizan exclusivamente desde el Excel de Bejerman.
        $consulta = $pdo->prepare('UPDATE regimenes_facturacion SET codigo_tributo_arca = ? WHERE id = ?');
        $consulta->execute([$codigoTributo, $id]);
        $consulta = $pdo->prepare("INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, 'Configuración del tratamiento ARCA de un régimen', 'Regimenes', '')");
        $consulta->execute([$_SESSION['user']['id']]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    Database::disconnect();
    header('Location: listarRegimenes.php', true, 303);
    exit;
}
$datosImportados = FacturacionARCA::datosBejermanRegimen($data);
Database::disconnect(); ?>
<!DOCTYPE html>
<html lang="en">
  <head>
    <?php include('head_forms.php');?>
	<link rel="stylesheet" type="text/css" href="assets/css/select2.css">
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
          $ubicacion="Configurar tratamiento ARCA del régimen";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				  <form class="form theme-form" role="form" method="post" action="modificarRegimen.php?id=<?=$id?>">
                    <div class="card-body">
                      <input type="hidden" name="csrf_token" value="<?=escaparHtml($_SESSION['csrf_regimen'])?>">
                      <div class="row">
                        <div class="col-md-6">
                          <div class="form-group row">
                            <span class="col-sm-4 col-form-label">Código / artículo</span>
                            <div class="col-sm-8">
                              <p class="form-control-plaintext"><?=escaparHtml((string)$data['codigo'])?> / <?=escaparHtml((string)$data['articulo'])?></p>
                            </div>
                          </div>
                          <div class="form-group row">
                            <span class="col-sm-4 col-form-label">Régimen</span>
                            <div class="col-sm-8">
                              <p class="form-control-plaintext"><?=escaparHtml($data['regimen'])?></p>
                            </div>
                          </div>
                          <div class="form-group row">
                            <span class="col-sm-4 col-form-label">Porcentaje</span>
                            <div class="col-sm-8">
                              <p class="form-control-plaintext"><?=number_format((float)$data['porcentaje'], 2, ',', '.')?>%</p>
                            </div>
                          </div>
                          <div class="form-group row">
                            <span class="col-sm-4 col-form-label">Monto</span>
                            <div class="col-sm-8">
                              <p class="form-control-plaintext"><?=number_format((float)$data['monto'], 2, ',', '.')?></p>
                            </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-4 col-form-label" for="codigo_tributo_arca">Tratamiento en ARCA</label>
                            <div class="col-sm-8">
                              <select id="codigo_tributo_arca" name="codigo_tributo_arca" class="form-control">
                                <option value="">Pendiente de definir</option><?php
                                foreach ($tratamientosArca as $codigoTratamiento => $nombreTratamiento) { ?>
                                  <option value="<?=$codigoTratamiento?>"<?php
                                    if ($tratamientoGuardado !== null && (int)$tratamientoGuardado === $codigoTratamiento) { ?> selected<?php
                                    } ?>><?=escaparHtml($nombreTratamiento)?></option><?php
                                } ?>
                              </select>
                              <small class="form-text text-muted">Guardar confirma el tratamiento para las próximas facturas.</small><?php
                              if ($tratamientoGuardado === null && $tratamientoSugerido !== null) { ?>
                                <small class="form-text text-muted">Sugerido por los datos de Bejerman: <?=escaparHtml($tratamientosArca[$tratamientoSugerido])?>.</small>
                                <button type="button" id="aplicarTratamientoSugerido" class="btn btn-link btn-sm p-0" data-tratamiento="<?=$tratamientoSugerido?>" title="Aplicar el tratamiento sugerido" aria-label="Aplicar el tratamiento sugerido">
                                  <i class="fa fa-check" aria-hidden="true"></i>
                                </button><?php
                              } ?>
                            </div>
                          </div>
                        </div>
                        <div class="col-md-6">
                          <h6>Datos importados de Bejerman</h6><?php
                          foreach ($datosImportados as $etiqueta => $descripcion) { ?>
                            <div class="form-group row">
                              <span class="col-sm-5 col-form-label"><?=escaparHtml($etiqueta)?></span>
                              <div class="col-sm-7">
                                <p class="form-control-plaintext"><?=escaparHtml($descripcion)?></p>
                              </div>
                            </div><?php
                          } ?>
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <button class="btn btn-primary" type="submit">Guardar</button>
						<a onclick="document.location.href='listarRegimenes.php'" class="btn btn-light">Volver</a>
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
    <script src="assets/js/typeahead/handlebars.js"></script>
    <script src="assets/js/typeahead/typeahead.bundle.js"></script>
    <script src="assets/js/typeahead/typeahead.custom.js"></script>
    <script src="assets/js/chat-menu.js"></script>
    <script src="assets/js/tooltip-init.js"></script>
    <script src="assets/js/typeahead-search/handlebars.js"></script>
    <script src="assets/js/typeahead-search/typeahead-custom.js"></script>
    <!-- Plugins JS Ends-->
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
    <!-- Plugin used-->
	<script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
    <script>
      var aplicarSugerencia = document.getElementById('aplicarTratamientoSugerido');
      if (aplicarSugerencia) {
        aplicarSugerencia.addEventListener('click', function() {
          document.getElementById('codigo_tributo_arca').value = aplicarSugerencia.dataset.tratamiento;
        });
      }
    </script>
  </body>
</html>
