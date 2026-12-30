<?php
    require("config.php");
    if (empty($_SESSION['user'])) {
        header("Location: index.php");
        die("Redirecting to index.php");
    }
    
    require 'database.php';
    require_once __DIR__ . '/gestionComercial.php';

    $destinos = [
        'tareas' => 'listarTareas.php?volver_tarea=1',
        'tareas2' => 'listarTareas2.php',
        'proyectos' => 'listarProyectos.php?volver_tarea=1',
        'proyectos_basico' => 'listarProyectosBasico.php?volver_tarea=1',
        'dashboard' => 'dashboard.php'
    ];
    $origen = textoFiltroComercial($_GET, 'origen');
    $volver = $destinos[$origen] ?? 'listarTareas.php';
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        header('Location: ' . $volver);
        exit;
    }
    $pdo = Database::connect();
    $consulta = $pdo->prepare('SELECT t.*, e.empresa, s.nro_sitio, s.nro_subsitio, p.nro, p.nombre, eo.empresa AS empresa_origen
        FROM tareas t JOIN proyectos p ON p.id = t.id_proyecto JOIN sitios s ON s.id = p.id_sitio
        JOIN empresas e ON e.id = s.id_empresa LEFT JOIN empresas eo ON eo.id = t.id_empresa_origen WHERE t.id = ?');
    $consulta->execute([$id]);
    $data = $consulta->fetch(PDO::FETCH_ASSOC);
    Database::disconnect();
    if (!$data) {
        header('Location: ' . $volver);
        exit;
    }
    $proyecto = $data['empresa'] . ' · ' . $data['nro_sitio'] . '-' . $data['nro_subsitio'] . '-' . $data['nro'] . ' · ' . $data['nombre']; ?>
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
          $ubicacion="Ver Tarea";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				  <form class="form theme-form" role="form" method="post" action="#">
                    <div class="card-body">
                      <div class="row">
                        <div class="col">
                            <div class="form-group row">
                                <span class="col-sm-3 col-form-label">Proyecto</span>
                                <div class="col-sm-9">
                                    <p class="form-control-plaintext mb-0"><?=escaparHtml($proyecto)?></p>
                                </div>
                            </div><?php
                            if ($data['id_tarea_origen'] !== null) { ?>
                                <div class="form-group row">
                                    <span class="col-sm-3 col-form-label">Tarea de origen</span>
                                    <div class="col-sm-9">
                                        <p class="form-control-plaintext mb-0"><?=escaparHtml($data['empresa_origen'])?> · ID <?=(int)$data['id_tarea_origen']?></p>
                                    </div>
                                </div><?php
                            } ?>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Estructura</label>
							<div class="col-sm-9"><input name="estructura" type="text" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['estructura'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Sector</label>
							<div class="col-sm-9">
							<select name="id_sector" id="id_sector" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `sector` FROM `sectores` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_sector']) {
                                        echo " selected ";
								}
								echo ">".$fila['sector']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Tipo</label>
							<div class="col-sm-9">
							<select name="id_tipo_tarea" id="id_tipo_tarea" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `tipo` FROM `tipos_tarea` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_tipo_tarea']) {
                                        echo " selected ";
								}
								echo ">".$fila['tipo']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Recurso</label>
							<div class="col-sm-9">
							<select name="id_recurso" id="id_recurso" class="js-example-basic-single col-sm-12">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `nombre` FROM `cuentas` WHERE (id in (select id_cuenta from cuentas_x_tipos_cuenta where id_tipo_cuenta in (2,4))) and activo = 1 and anulado = 0";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_recurso']) {
                                        echo " selected ";
								}
								echo ">".$fila['nombre']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Observaciones</label>
							<div class="col-sm-9"><textarea name="observaciones" class="form-control"><?=escaparHtml($data['observaciones'] ?? '')?></textarea></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Coordinador</label>
							<div class="col-sm-9">
							<select name="id_coordinador" id="id_coordinador" class="js-example-basic-single col-sm-12">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `nombre` FROM `cuentas` WHERE (id in (select id_cuenta from cuentas_x_tipos_cuenta where id_tipo_cuenta = 4)) and activo = 1 and anulado = 0";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_coordinador']) {
                                        echo " selected ";
								}
								echo ">".$fila['nombre']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Fecha Inicio Estimada</label>
							<div class="col-sm-9"><input name="fecha_inicio_estimada" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" value="<?=escaparHtml($data['fecha_inicio_estimada'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Fecha Fin Estimada</label>
							<div class="col-sm-9"><input name="fecha_fin_estimada" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" value="<?=escaparHtml($data['fecha_fin_estimada'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Fecha Inicio Real</label>
							<div class="col-sm-9"><input name="fecha_inicio_real" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" value="<?=escaparHtml($data['fecha_inicio_real'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Fecha Fin Real</label>
							<div class="col-sm-9"><input name="fecha_fin_real" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" value="<?=escaparHtml($data['fecha_fin_real'] ?? '')?>"></div>
							</div>
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
						<?php
						$sql2 = "SELECT `id` from computos where id_tarea = ? and id_estado <> 6 ";
						$q2 = $pdo->prepare($sql2);
						$q2->execute([$id]);
						$data2 = $q2->fetch(PDO::FETCH_ASSOC);
						$idComputo = 0;
						if (!empty($data2)) {
							?>
							<a onclick="document.location.href='verComputo.php?id=<?php echo $data2['id']; ?>'" class="btn btn-warning">Ver Cómputo</a>&nbsp;&nbsp;
							<?php
						}
						?>
                        <a href="<?=escaparHtml($volver)?>" class="btn btn-light">Volver</a>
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
  </body>
</html>
