<?php
    require("config.php");
    if (empty($_SESSION['user'])) {
        header("Location: index.php");
        die("Redirecting to index.php");
    }
    
    require 'database.php';
    require_once __DIR__ . '/gestionComercial.php';

    if (!tienePermiso(278)) {
        http_response_code(403);
        exit('No tenés permiso para modificar proyectos.');
    }

    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        header('Location: listarProyectos.php');
        exit;
    }
    
    if (!empty($_POST)) {
        
        $pdo = Database::connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		try {
			$pdo->beginTransaction();
			$projectQuery = $pdo->prepare('SELECT `nro`, `id_sitio` FROM `proyectos` WHERE `id` = ? FOR UPDATE');
			$projectQuery->execute([$id]);
			$currentProject = $projectQuery->fetch(PDO::FETCH_ASSOC);
			if (!$currentProject) {
                throw new DomainException('No se encontró el proyecto.');
            }

			$currentSiteId = (int)$currentProject['id_sitio'];
			$sitioInicial = filter_var($_POST['sitio_inicial'] ?? null, FILTER_VALIDATE_INT);
            if ($sitioInicial !== $currentSiteId) {
                throw new DomainException('El proyecto cambió de sitio mientras editabas. Revisá los datos antes de guardar.');
            }
            $targetSiteId = filter_var($_POST['id_sitio'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetSiteId || $targetSiteId < 1) {
                throw new DomainException('Seleccioná un sitio válido.');
            }
            $siteLocks = $pdo->prepare('SELECT id, activo FROM sitios WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
            $siteLocks->execute([$currentSiteId, $targetSiteId]);
            $estadosSitios = $siteLocks->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!isset($estadosSitios[$targetSiteId])) {
                throw new DomainException('Seleccioná un sitio válido.');
            }
            if (!(int)$estadosSitios[$targetSiteId]) {
                if ($currentSiteId !== $targetSiteId) {
                    throw new DomainException('No se puede trasladar el proyecto a un sitio inactivo.');
                }
                if ((int)textoFiltroComercial($_POST, 'id_estado_proyecto') !== ESTADO_PROYECTO_TERMINADO) {
                    throw new DomainException('Reactivá el sitio antes de reabrir el proyecto.');
                }
            }

			$nroProyecto = (int)$currentProject['nro'];
			if ($currentSiteId !== $targetSiteId) {
                $motivo = motivoBloqueoProyecto($pdo, $id);
                if ($motivo !== '') {
                    throw new DomainException($motivo);
                }
				$nextNumber = $pdo->prepare('SELECT COALESCE(MAX(`nro`), 0) + 1 FROM `proyectos` WHERE `id_sitio` = ?');
				$nextNumber->execute([$targetSiteId]);
				$nroProyecto = (int)$nextNumber->fetchColumn();
			}

			$sql = 'UPDATE `proyectos` SET `id_sitio` = ?, `nro` = ?, `descripcion` = ?, `id_tipo_proyecto` = ?, `observaciones` = ?, `solicitante` = ?, `fecha_pedido` = ?, `fecha_entrega` = ?, `id_estado_proyecto` = ?, `id_usuario` = ?, `informacion_entrada` = ?, `id_gerente` = ?, `id_linea_negocio` = ?, `id_cliente` = ?, `nombre` = ?, `tags` = ? WHERE `id` = ?';
			$q = $pdo->prepare($sql);
			$q->execute([$targetSiteId, $nroProyecto, $_POST['descripcion'], $_POST['id_tipo_proyecto'], $_POST['observaciones'], $_POST['solicitante'], $_POST['fecha_pedido'], $_POST['fecha_entrega'], $_POST['id_estado_proyecto'], $_SESSION['user']['id'], $_POST['informacion_entrada'], $_POST['id_gerente'], $_POST['id_linea_negocio'], $_POST['id_cliente'], $_POST['nombre'], $_POST['tags'], $id]);

			$sql = "INSERT INTO `logs` (`fecha_hora`, `id_usuario`, `detalle_accion`, `modulo`, `link`) VALUES (NOW(), ?, 'Modificación de proyecto', 'Proyectos', ?)";
			$q = $pdo->prepare($sql);
			$q->execute([$_SESSION['user']['id'], 'verProyecto.php?id=' . $id]);
			$pdo->commit();
		} catch (Throwable $exception) {
            volverConErrorComercial($pdo, $exception, 'modificarProyecto.php?id=' . $id);
		}
        
        Database::disconnect();
        
        header("Location: listarProyectos.php");
        exit;
    } else {
        $pdo = Database::connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = "SELECT `id`, `id_sitio`, `descripcion`, `id_tipo_proyecto`, `observaciones`, `solicitante`, `fecha_pedido`, `fecha_entrega`, `id_estado_proyecto`, `id_usuario`, `informacion_entrada`, `id_gerente`, `id_linea_negocio`, `anulado`, `id_cliente`, `nombre`, `tags` FROM `proyectos` WHERE id = ? ";
        $q = $pdo->prepare($sql);
        $q->execute([$id]);
        $data = $q->fetch(PDO::FETCH_ASSOC);
        if (!$data) {
            header('Location: listarProyectos.php');
            exit;
        }
        $idSeleccionado = (int)$data['id_sitio'];
        $bloqueoSitio = motivoBloqueoProyecto($pdo, $id);
        $ayudaSitio = $bloqueoSitio;
        if ($bloqueoSitio === '') {
            $ayudaSitio = 'Al cambiar de sitio, el proyecto recibe el próximo número del destino. Si era el último del origen, podrá reutilizarse.';
        }
        $sitiosDisponibles = sitiosParaProyecto($pdo, $idSeleccionado, $bloqueoSitio !== '');
        $sitioFijo = 'Sitio sin identificar';
        foreach ($sitiosDisponibles as $opcion) {
            if ((int)$opcion['id'] === $idSeleccionado) {
                $sitioFijo = descripcionSitioProyecto($opcion, false);
            }
            if ((int)$opcion['id'] === $idSeleccionado && !(int)$opcion['activo']) {
                $ayudaSitio .= ' Para reabrir el proyecto, reactivá el sitio.';
            }
        }
        Database::disconnect();
    }
    
?>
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
          $ubicacion="Modificar Proyecto";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				  <form class="form theme-form" role="form" method="post" action="modificarProyecto.php?id=<?php echo $id?>">
                    <div class="card-body">
                      <input type="hidden" name="sitio_inicial" value="<?=$idSeleccionado?>">
                      <div class="row">
                        <div class="col">
                            <?php include 'avisoComercial.php';
                            include 'selectorSitioProyecto.php'; ?>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Nombre de Proyecto(*)</label>
							<div class="col-sm-9"><input name="nombre" type="text" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['nombre'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Descripción(*)</label>
							<div class="col-sm-9"><input name="descripcion" type="text" maxlength="499" class="form-control" required="required" value="<?=escaparHtml($data['descripcion'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Cliente(*)</label>
							<div class="col-sm-9">
							<select name="id_cliente" id="id_cliente" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `nombre` FROM `cuentas` WHERE (id in (select id_cuenta from cuentas_x_tipos_cuenta where id_tipo_cuenta = 1)) and activo = 1 and anulado = 0";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_cliente']) {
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
							<label class="col-sm-3 col-form-label">Solicitante(*)</label>
							<div class="col-sm-9"><input name="solicitante" type="text" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['solicitante'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Información_de Entrada</label>
							<div class="col-sm-9"><textarea name="informacion_entrada" class="form-control"><?=escaparHtml($data['informacion_entrada'] ?? '')?></textarea></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Fecha Pedido(*)</label>
							<div class="col-sm-9"><input name="fecha_pedido" id="fecha_pedido" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['fecha_pedido'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Fecha Entrega</label>
							<div class="col-sm-9"><input name="fecha_entrega" id="fecha_entrega" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" value="<?=escaparHtml($data['fecha_entrega'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Línea de Negocio(*)</label>
							<div class="col-sm-9">
							<select name="id_linea_negocio" id="id_linea_negocio" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `linea_negocio` FROM `lineas_negocio` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_linea_negocio']) {
                                        echo " selected ";
								}
								echo ">".$fila['linea_negocio']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Tags de Búsqueda(*)</label>
							<div class="col-sm-9"><input name="tags" type="text" maxlength="299" class="form-control" required="required" value="<?=escaparHtml($data['tags'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Tipo(*)</label>
							<div class="col-sm-9">
							<select name="id_tipo_proyecto" id="id_tipo_proyecto" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `tipo` FROM `tipos_proyecto` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_tipo_proyecto']) {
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
							<label class="col-sm-3 col-form-label">Gerente(*)</label>
							<div class="col-sm-9">
							<select name="id_gerente" id="id_gerente" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `nombre` FROM `cuentas` WHERE (id in (select id_cuenta from cuentas_x_tipos_cuenta where id_tipo_cuenta = 4)) and activo = 1 and anulado = 0";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_gerente']) {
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
							<label class="col-sm-3 col-form-label">Estado(*)</label>
							<div class="col-sm-9">
							<select name="id_estado_proyecto" id="id_estado_proyecto" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `estado` FROM `estados_proyecto` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_estado_proyecto']) {
                                        echo " selected ";
								}
								echo ">".$fila['estado']."</option>";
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
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <button class="btn btn-primary" type="submit">Modificar</button>
						<a onclick="document.location.href='listarProyectos.php'" class="btn btn-light">Volver</a>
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
		$("#fecha_entrega").change(function () {
			var startDate = document.getElementById("fecha_pedido").value;
			var endDate = document.getElementById("fecha_entrega").value;

			if ((Date.parse(startDate) > Date.parse(endDate))) {
				alert("La fecha de fin debe ser mayor a la fecha de inicio");
				document.getElementById("fecha_entrega").value = "";
			}
		});
		// Precargar el cliente seleccionado en el buscador del select,
		// para poder seguir editando el texto sin tipearlo de nuevo
		$("#id_cliente").on("select2:open", function () {
			var $search = $(".select2-search__field:visible").last();
			if ($search.length && !$search.val()) {
				var $op = $(this).find("option:selected");
				var textoActual = $.trim($op.text());
				if ($op.val() && textoActual) {
					$search.val(textoActual).trigger("input");
				}
			}
		});
		</script>
  </body>
</html>
