<?php
    require("config.php");
    if (empty($_SESSION['user'])) {
        header("Location: index.php");
        die("Redirecting to index.php");
    }
    
    require 'database.php';
    require_once __DIR__ . '/gestionComercial.php';

    if (!tienePermiso(274)) {
        http_response_code(403);
        exit('No tenés permiso para modificar sitios.');
    }
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        header('Location: listarSitios.php');
        exit;
    }

    $pdo = Database::connect();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $consulta = $pdo->prepare('SELECT s.*, e.empresa, p.id AS pais_valido FROM sitios s
        JOIN empresas e ON e.id = s.id_empresa LEFT JOIN paises p ON p.id = s.id_pais WHERE s.id = ?');
    $consulta->execute([$id]);
    $data = $consulta->fetch(PDO::FETCH_ASSOC);
    if (!$data) {
        header('Location: listarSitios.php');
        exit;
    }
    $empresaActual = $data['empresa'];
    $nombreOriginal = $data['nombre'];
    $requiereDireccion = trim($data['direccion']) !== '';
    if (!empty($_POST)) {
        try {
            $pdo->beginTransaction();
            $sitioActual = sitioBloqueado($pdo, $id);
            if (!in_array($_POST['activo'] ?? null, ['0', '1'], true)) {
                throw new DomainException('Seleccioná si el sitio está activo.');
            }
            $activo = (int)$_POST['activo'];
            if (trim($sitioActual['direccion']) !== '' && textoFiltroComercial($_POST, 'direccion') === '') {
                throw new DomainException('Ingresá una dirección.');
            }
            validarEstadoSitio($pdo, $sitioActual, $activo);
            $nombreSitio = textoFiltroComercial($_POST, 'nombre');
            if ($nombreSitio === '') {
                throw new DomainException('Ingresá un nombre de sitio.');
            }
            if ($nombreSitio !== trim($sitioActual['nombre'])) {
                $duplicado = $pdo->prepare('SELECT 1 FROM sitios WHERE nro_subsitio = 0 AND LOWER(TRIM(nombre)) = LOWER(TRIM(?)) AND id <> ? LIMIT 1');
                $duplicado->execute([$nombreSitio, $id]);
                if ($duplicado->fetchColumn() !== false) {
                    throw new DomainException('Ya existe un sitio con ese nombre. Revisá también los inactivos.');
                }
            }
            $duenio = textoFiltroComercial($_POST, 'id_cuenta_duenio');
            if ($duenio === '') {
                if ($sitioActual['id_cuenta_duenio'] !== null) {
                    throw new DomainException('Seleccioná el dueño del sitio.');
                }
                $duenio = null;
            }
            foreach (['id_tipo_montaje', 'id_tipo_estructura', 'altura', 'ancho_cara', 'peso_estructura', 'paso', 'beta', 'rugosidad', 'observaciones'] as $campo) {
                if (textoFiltroComercial($_POST, $campo) === '') {
                    $_POST[$campo] = null;
                }
            }
            $sql = "UPDATE `sitios` set activo = ?, `nombre` = ?, id_cuenta_duenio = ?, `direccion` = ?, `latitud` = ?, `longitud` = ?, `observaciones` = ?, `id_pais` = ?, `id_provincia` = ?, `id_localidad` = ?, `id_tipo_estructura` = ?, `altura` = ?, `ancho_cara` = ?, `peso_estructura` = ?, `id_tipo_montaje` = ?, `paso` = ?, `beta` = ?, `rugosidad` = ? where id = ?";
            $q = $pdo->prepare($sql);
            $q->execute([$activo, $nombreSitio, $duenio, $_POST['direccion'], $_POST['latitud'], $_POST['longitud'], $_POST['observaciones'], $_POST['id_pais'], $_POST['id_provincia'], $_POST['id_localidad'], $_POST['id_tipo_estructura'], $_POST['altura'], $_POST['ancho_cara'], $_POST['peso_estructura'], $_POST['id_tipo_montaje'], $_POST['paso'], $_POST['beta'], $_POST['rugosidad'], $id]);
            $detalle = 'Modificación de sitio';
            if ((int)$sitioActual['activo'] !== $activo) {
                $detalle = ['Desactivación de sitio', 'Reactivación de sitio'][$activo];
            }
            $log = $pdo->prepare("INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, ?, 'Sitios', ?)");
            $log->execute([$_SESSION['user']['id'], $detalle, 'verSitio.php?id=' . $id]);
            $pdo->commit();
            $_SESSION['aviso_sitio'] = 'Cambios guardados. Estado del sitio — ' . ['Inactivo', 'Activo'][$activo] . '.';
            header('Location: listarSitios.php?volver=1');
            exit;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorNombre = mensajeErrorComercial($error);
            $datosIngresados = array_intersect_key(array_filter($_POST, 'is_string'), $data);
            unset($datosIngresados['id'], $datosIngresados['id_empresa'], $datosIngresados['pais_valido']);
            $data = array_replace($data, $datosIngresados);
        }
    }
    Database::disconnect();
    $nombreSitioPreset = $data['nombre'];
    $activoActual = (int)$data['activo']; ?>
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
          $ubicacion="Modificar Sitio";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				  <form class="form theme-form" role="form" method="post" action="modificarSitio.php?id=<?php echo $id?>">
                    <div class="card-body">
                    <?php if (!empty($errorNombre)) { ?>
                        <div class="alert alert-danger" role="alert"><?=escaparHtml($errorNombre)?></div><?php
                    } ?>
                    <div class="row">
                        <div class="col">
                            <div class="form-group row">
                              <span class="col-sm-3 col-form-label">Empresa</span>
                              <div class="col-sm-9">
                                <p class="form-control-plaintext mb-0"><?=escaparHtml($empresaActual)?></p>
                              </div>
                            </div>
                            <div class="form-group row">
                              <span class="col-sm-3 col-form-label">Activo</span>
                              <div class="col-sm-9">
                                <div class="form-check form-check-inline">
                                  <input class="form-check-input" type="radio" name="activo" id="activo_si" value="1" required<?php
                                    if ($activoActual === 1) { ?>
                                      checked<?php
                                    } ?>>
                                  <label class="form-check-label" for="activo_si">Sí</label>
                                </div>
                                <div class="form-check form-check-inline">
                                  <input class="form-check-input" type="radio" name="activo" id="activo_no" value="0" required<?php
                                    if ($activoActual === 0) { ?>
                                      checked<?php
                                    } ?>>
                                  <label class="form-check-label" for="activo_no">No</label>
                                </div>
                                <small class="form-text text-muted">Desactivar conserva el historial y permite cerrar trámites. Bloquea nuevos proyectos y subsitios.</small>
                                <small class="form-text text-muted">Requiere subsitios inactivos y proyectos terminados o anulados. Para reactivar un subsitio, su sitio principal debe estar activo.</small>
                              </div>
                            </div>
                            <!-- <fieldset class="form-group row">
                                <legend class="col-form-label col-sm-3">Activo</legend>
                                <div class="col-sm-9">
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="radio" name="activo" id="activo_si" value="1" required<?php
                                        if ($activoActual === 1) { ?> checked<?php
                                        } ?>>
                                        <label class="form-check-label" for="activo_si">Sí</label>
                                    </div>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="radio" name="activo" id="activo_no" value="0" required<?php
                                        if ($activoActual === 0) { ?> checked<?php
                                        } ?>>
                                        <label class="form-check-label" for="activo_no">No</label>
                                    </div>
                                    <small class="form-text text-muted">Desactivar conserva el historial y permite cerrar trámites. Bloquea nuevos proyectos y subsitios.</small>
                                    <small class="form-text text-muted">Requiere subsitios inactivos y proyectos terminados o anulados. Para reactivar un subsitio, su sitio principal debe estar activo.</small>
                                </div>
                            </fieldset> -->
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Nombre Sitio(*)</label>
							<div class="col-sm-9">
							<select name="nombre" id="nombre" class="form-control texto-libre">
							<option value=""></option>
							</select>
							<div class="invalid-feedback" id="nombreFeedback" style="display:none;">Ese nombre ya existe. Revisá también los sitios inactivos.</div>
							<style>
								.select2-results__option--disabled { color: #adb5bd !important; cursor: not-allowed; }
							</style>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label" for="id_cuenta_duenio">Dueño</label>
							<div class="col-sm-9">
                            <select name="id_cuenta_duenio" id="id_cuenta_duenio" class="js-example-basic-single col-sm-12"<?php
                            if ($data['id_cuenta_duenio'] !== null) { ?> required<?php
                            } ?>>
                                <option value="">Sin cuenta asignada</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							// El dueño del sitio puede ser distinto del solicitante del proyecto.
							// Revisar si corresponde exigir que el dueño sea de tipo Cliente.
                            $sqlZon = "SELECT id, nombre FROM cuentas WHERE (id IN (SELECT id_cuenta FROM cuentas_x_tipos_cuenta WHERE id_tipo_cuenta = 1) AND activo = 1 AND anulado = 0) OR id = ?";
                            $q = $pdo->prepare($sqlZon);
                            $q->execute([$data['id_cuenta_duenio']]);
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_cuenta_duenio']) {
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
							<label class="col-sm-3 col-form-label" for="direccion">Dirección</label>
							<div class="col-sm-9"><input name="direccion" id="direccion" type="text" maxlength="99" class="form-control"<?php
                            if ($requiereDireccion) { ?> required<?php
                            } ?> value="<?=escaparHtml($data['direccion'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Latitud</label>
							<div class="col-sm-9"><input name="latitud" type="text" maxlength="99" class="form-control" value="<?=escaparHtml($data['latitud'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Longitud</label>
							<div class="col-sm-9"><input name="longitud" type="text" maxlength="99" class="form-control" value="<?=escaparHtml($data['longitud'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Observaciones</label>
							<div class="col-sm-9"><textarea name="observaciones" class="form-control"><?=escaparHtml($data['observaciones'] ?? '')?></textarea></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">País(*)</label>
							<div class="col-sm-9">
							<select name="id_pais" id="id_pais" class="js-example-basic-single col-sm-12" required="required">
                            <option value="">Seleccione...</option><?php
                            if ($data['pais_valido'] === null && !empty($data['id_pais'])) { ?>
                                <option value="<?=(int)$data['id_pais']?>" selected>País pendiente (<?=(int)$data['id_pais']?>)</option><?php
                            }
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `nombre` FROM `paises` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_pais']) {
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
							<label class="col-sm-3 col-form-label">Provincia(*)</label>
							<div class="col-sm-9">
							<select name="id_provincia" id="id_provincia" class="js-example-basic-single col-sm-12" required="required" onChange="jsListarLocalidades(this.value);">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `provincia` FROM `provincias` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_provincia']) {
                                        echo " selected ";
								}
								echo ">".$fila['provincia']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Localidad(*)</label>
							<div class="col-sm-9">
							<select name="id_localidad" id="id_localidad" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `localidad` FROM `localidades` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_localidad']) {
                                        echo " selected ";
								}
								echo ">".$fila['localidad']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Tipo Estructura</label>
							<div class="col-sm-9">
							<select name="id_tipo_estructura" id="id_tipo_estructura" class="js-example-basic-single col-sm-12" >
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `tipo` FROM `tipos_estructura` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_tipo_estructura']) {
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
							<label class="col-sm-3 col-form-label">Altura</label>
							<div class="col-sm-9"><input name="altura" type="number" step="any" class="form-control"  value="<?=escaparHtml($data['altura'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Ancho Cara</label>
							<div class="col-sm-9"><input name="ancho_cara" type="number" step="any" class="form-control"  value="<?=escaparHtml($data['ancho_cara'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Peso Estructura</label>
							<div class="col-sm-9"><input name="peso_estructura" type="number" step="any" class="form-control"  value="<?=escaparHtml($data['peso_estructura'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Tipo Montante</label>
							<div class="col-sm-9">
							<select name="id_tipo_montaje" id="id_tipo_montaje" class="js-example-basic-single col-sm-12" >
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `tipo` FROM `tipos_montaje` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($fila['id'] == $data['id_tipo_montaje']) {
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
							<label class="col-sm-3 col-form-label">Paso</label>
							<div class="col-sm-9"><input name="paso" type="number" step="any" class="form-control"  value="<?=escaparHtml($data['paso'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Beta</label>
							<div class="col-sm-9"><input name="beta" type="number" step="any" class="form-control"  value="<?=escaparHtml($data['beta'] ?? '')?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Rugosidad</label>
							<div class="col-sm-9"><input name="rugosidad" type="text" maxlength="99" class="form-control"  value="<?=escaparHtml($data['rugosidad'] ?? '')?>"></div>
							</div>		
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <button class="btn btn-primary" type="submit">Modificar</button>
						<a href="listarSitios.php?volver=1" class="btn btn-light">Volver</a>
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
		
	function jsListarLocalidades(val) { 
	$.ajax({
		type: "POST",
		url: "ajaxLocalidades.php",
		data: "id_provincia="+val,
		success: function(resp){
			$("#id_localidad").html(resp);
		}
	});
	}
	
	// ---- Select2 del campo "Nombre Sitio": texto libre + listado deshabilitado de existentes ----
	var LONGITUD_MAX = 99;
	var textoBusquedaNombre = "";
	// Se permite conservar el nombre histórico al cambiar de estado.
	var EXCLUDE_ID = <?php echo (int)$id; ?>;
	var NOMBRE_ACTUAL = <?=json_encode($nombreSitioPreset ?? '', JSON_HEX_TAG | JSON_HEX_AMP)?>;
	var FORM_SUBMITEADO = false;

	function fijarNombre(texto) {
		texto = $.trim(texto).substring(0, LONGITUD_MAX);
		if (texto === "") {
			return;
		}
		var $sel = $("#nombre");
		if (!$sel.find("option").filter(function () { return ($(this).val() === texto); }).length) {
			$sel.append(new Option(texto, texto, false, false));
		}
		$sel.val(texto).trigger("change");
	}

	function validarNombreSitio(callback) {
		var valor = $("#nombre").val();
		if ($.trim(String(valor)) === "" && $.trim(textoBusquedaNombre) !== "") {
			fijarNombre(textoBusquedaNombre);
			valor = $("#nombre").val();
		}
		valor = $.trim(String(valor));
		var $feedback = $("#nombreFeedback");
        if (valor === <?=json_encode(trim($nombreOriginal), JSON_HEX_TAG | JSON_HEX_AMP)?>) {
            $feedback.hide();
            if (callback) {
                callback(true);
            }
            return;
        }
        if (valor === "") {
			$("#nombre").closest(".select2-container").find(".select2-selection").css("border-color", "");
			$feedback.hide();
			if (callback) callback(true);
			return;
		}
		$.getJSON("ajaxNombresSitios.php", { q: valor, exact: 1, exclude_id: EXCLUDE_ID }, function (data) {
			if (data && data.length > 0) {
				$("#nombre").closest(".select2-container").find(".select2-selection").css("border-color", "#dc3545");
				$feedback.show();
				if (callback) callback(false);
			} else {
				$("#nombre").closest(".select2-container").find(".select2-selection").css("border-color", "");
				$feedback.hide();
				if (callback) callback(true);
			}
		});
	}

	$("#nombre").select2({
		width: "100%",
		placeholder: "Ingrese el Nombre de Sitio...",
		allowClear: true,
		tags: true,
		createTag: function (params) {
			var termino = $.trim(params.term || "").substring(0, LONGITUD_MAX);
			if (termino === "") {
				return null;
			}
			return { id: termino, text: termino, nuevo: true };
		},
		ajax: {
			url: "ajaxNombresSitios.php",
			dataType: "json",
			delay: 250,
			data: function (params) {
				return { q: params.term || "", exclude_id: EXCLUDE_ID };
			},
			processResults: function (data) {
				return {
					results: $.map(data, function (nombre) {
						return { id: nombre, text: nombre, disabled: true, existente: true };
					})
				};
			}
		},
		templateResult: function (opcion) {
			if (opcion.nuevo) {
				return opcion.text;
			}
			var $nodo = $("<span>").text(opcion.text);
			if (opcion.existente) {
				var valorActual = $.trim(String($("#nombre").val())).toLowerCase();
				if (valorActual === opcion.text.trim().toLowerCase()) {
					$nodo.css({ "color": "#dc3545", "font-weight": "600" });
				}
			}
			return $nodo;
		}
	});

	// Valor actual del sitio (queda como opción del select para edición)
	if ($.trim(String(NOMBRE_ACTUAL)) !== "") {
		fijarNombre(NOMBRE_ACTUAL);
	}

	// Guardar lo que se va tipeando en el buscador de select2
	$("#nombre").on("select2:open", function () {
		var $search = $(".select2-search__field:visible").last();
		if ($search.length) {
			textoBusquedaNombre = $search.val() || "";
			$search.off("input.nombre").on("input.nombre", function () {
				textoBusquedaNombre = $(this).val() || "";
			});
		}
	});

	// Al cerrar el dropdown, si se tipeó algo sin confirmar, se fija como valor
	$("#nombre").on("select2:close", function () {
		var valor = $.trim(String($(this).val()));
		var texto = $.trim(textoBusquedaNombre).substring(0, LONGITUD_MAX);
		if (texto && valor !== texto) {
			fijarNombre(texto);
		}
		setTimeout(function () { validarNombreSitio(); }, 50);
	});

	// Bloquear el submit si el nombre está vacío o ya existe
	$("form[role='form']").on("submit", function (e) {
		e.preventDefault();
		if (FORM_SUBMITEADO) {
			return;
		}
		FORM_SUBMITEADO = true;
		if ($.trim(textoBusquedaNombre) !== "" && $.trim(String($("#nombre").val())) === "") {
			fijarNombre(textoBusquedaNombre);
		}
		if ($.trim(String($("#nombre").val())) === "") {
			$("#nombre").closest(".select2-container").find(".select2-selection").css("border-color", "#dc3545");
			$("#nombreFeedback").text("Debe ingresar un Nombre de Sitio.");
			$("#nombreFeedback").show();
			FORM_SUBMITEADO = false;
			return;
		}
		validarNombreSitio(function (ok) {
			if (ok) {
				$("form[role='form']").off("submit");
				$("form[role='form']")[0].submit();
			}
			FORM_SUBMITEADO = false;
		});
	});
	
	</script>
  </body>
</html>
