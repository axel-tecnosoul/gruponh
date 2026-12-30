<?php
    require("config.php");
    if (empty($_SESSION['user'])) {
        header("Location: index.php");
        die("Redirecting to index.php");
    }
    
    require 'database.php';
    require_once __DIR__ . '/gestionComercial.php';

    if (!tienePermiso(273)) {
        http_response_code(403);
        exit('No tenés permiso para crear sitios.');
    }
    
    $idSuperior = filter_var($_GET['id'] ?? $_POST['idSitioSuperior'] ?? 0, FILTER_VALIDATE_INT);
    if (!$idSuperior || $idSuperior < 1) {
        $idSuperior = 0;
    }
    if (!empty($_POST)) {
        
        // insert data
        $pdo = Database::connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		$esSubsitio = $idSuperior > 0;
		$nombreSitio = textoFiltroComercial($_POST, 'nombre');
		$idEmpresa = (int)textoFiltroComercial($_POST, 'id_empresa');
        foreach (['altura', 'ancho_cara', 'peso_estructura', 'paso', 'beta'] as $campo) {
            if (textoFiltroComercial($_POST, $campo) === '') {
                $_POST[$campo] = null;
            }
        }

		if ($nombreSitio === '') {
			$errorNombre = 'Debe ingresar un Nombre de Sitio.';
		}

		if (empty($errorNombre)) {
			try {
				$pdo->beginTransaction();

				if ($esSubsitio) {
                    $selected = sitioBloqueado($pdo, $idSuperior);
                    if (!(int)$selected['activo']) {
                        throw new DomainException('Reactivá el sitio antes de agregar un subsitio.');
                    }
					$idEmpresa = (int)$selected['id_empresa'];
					$nroSitio = (int)$selected['nro_sitio'];
                    $parentQuery = $pdo->prepare('SELECT id FROM sitios WHERE id_empresa = ? AND nro_sitio = ? AND nro_subsitio = 0 AND activo = 1 FOR UPDATE');
					$parentQuery->execute([$idEmpresa, $nroSitio]);
					$parentIds = $parentQuery->fetchAll(PDO::FETCH_COLUMN);
					if (count($parentIds) !== 1) {
						throw new DomainException('No se pudo identificar un único sitio principal para crear el subsitio.');
					}
					$idSitioPadre = (int)$parentIds[0];

					$maxSubsite = $pdo->prepare('SELECT COALESCE(MAX(`nro_subsitio`), 0) FROM `sitios` WHERE `id_empresa` = ? AND `nro_sitio` = ?');
					$maxSubsite->execute([$idEmpresa, $nroSitio]);
					$nroSubsitio = (int)$maxSubsite->fetchColumn() + 1;
					$_POST['id_empresa'] = $idEmpresa;
				} else {
					$companyLock = $pdo->prepare('SELECT `id` FROM `empresas` WHERE `id` = ? FOR UPDATE');
					$companyLock->execute([$idEmpresa]);
					if ($companyLock->fetchColumn() === false) {
						throw new DomainException('Seleccione una empresa válida.');
					}

					$idSitioPadre = null;
					$nroSubsitio = 0;
					$maxSite = $pdo->prepare('SELECT COALESCE(MAX(`nro_sitio`), 0) FROM `sitios` WHERE `id_empresa` = ? AND `nro_subsitio` = 0');
					$maxSite->execute([$idEmpresa]);
					$nroSitio = (int)$maxSite->fetchColumn() + 1;

					$duplicate = $pdo->prepare('SELECT COUNT(*) FROM `sitios` WHERE `nro_subsitio` = 0 AND LOWER(TRIM(`nombre`)) = LOWER(TRIM(?))');
					$duplicate->execute([$nombreSitio]);
					if ((int)$duplicate->fetchColumn() > 0) {
						throw new DomainException('Ya existe un sitio principal con ese nombre. Revisá también los inactivos.');
					}
				}

				if (empty($_POST['id_tipo_montaje'])) {
					$_POST['id_tipo_montaje'] = null;
				}
				if (empty($_POST['id_tipo_estructura'])) {
					$_POST['id_tipo_estructura'] = null;
				}

				$sql = 'INSERT INTO `sitios` (`id_sitio_superior`, `nombre`, `direccion`, `latitud`, `longitud`, `observaciones`, `id_pais`, `id_provincia`, `id_localidad`, `id_tipo_estructura`, `altura`, `ancho_cara`, `peso_estructura`, `id_tipo_montaje`, `paso`, `beta`, `rugosidad`, `id_cuenta_duenio`, `nro_subsitio`, `nro_sitio`, `id_empresa`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
				$insert = $pdo->prepare($sql);
				$insert->execute([$idSitioPadre, $_POST['nombre'], $_POST['direccion'], $_POST['latitud'], $_POST['longitud'], $_POST['observaciones'], $_POST['id_pais'], $_POST['id_provincia'], $_POST['id_localidad'], $_POST['id_tipo_estructura'], $_POST['altura'], $_POST['ancho_cara'], $_POST['peso_estructura'], $_POST['id_tipo_montaje'], $_POST['paso'], $_POST['beta'], $_POST['rugosidad'], $_POST['id_cuenta_duenio'], $nroSubsitio, $nroSitio, $idEmpresa]);

				$idNew = (int)$pdo->lastInsertId();
				$logInsert = $pdo->prepare("INSERT INTO `logs` (`fecha_hora`, `id_usuario`, `detalle_accion`, `modulo`, `link`) VALUES (NOW(), ?, 'Nuevo Sitio', 'Sitios', ?)");
				$logInsert->execute([$_SESSION['user']['id'], 'verSitio.php?id=' . $idNew]);
				$pdo->commit();
				Database::disconnect();
				header('Location: listarSitios.php');
				exit;
			} catch (Throwable $exception) {
				if ($pdo->inTransaction()) {
					$pdo->rollBack();
				}
				$errorNombre = mensajeErrorComercial($exception);
				$data = $_POST;
				if ($idEmpresa > 0) {
					$data['id_empresa'] = $idEmpresa;
				}
				Database::disconnect();
			}
		}

		if (!empty($errorNombre)) {
			$data = $data ?? $_POST;
			Database::disconnect();
		}
    } else {
		if ($idSuperior > 0) {
			$pdo = Database::connect();
			$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			$sql = "SELECT activo, `id`, `id_sitio_superior`, `nombre`, `direccion`, `latitud`, `longitud`, `observaciones`, `id_pais`, `id_provincia`, `id_localidad`, `id_tipo_estructura`, `altura`, `ancho_cara`, `peso_estructura`, `id_tipo_montaje`, `paso`, `beta`, `rugosidad`, `id_cuenta_duenio`, `nro_subsitio`, `nro_sitio`, `id_empresa` FROM `sitios` WHERE id = ? ";
			$q = $pdo->prepare($sql);
			$q->execute([$idSuperior]);
			$data = $q->fetch(PDO::FETCH_ASSOC);
            if (!$data || !(int)$data['activo']) {
                $_SESSION['error_sitio'] = 'Seleccioná un sitio activo para crear un subsitio.';
                header('Location: listarSitios.php?volver=1');
                exit;
            }
			Database::disconnect();
		}
	}
    
    $companies = obtenerEmpresasFiltro(Database::connect());
    Database::disconnect();
    $selectedCompanyId = (int)($data['id_empresa'] ?? 0);
    $selectedCompanyName = array_column($companies, 'empresa', 'id')[$selectedCompanyId] ?? '';
    $placeholderNombre = 'Ingrese el nombre del sitio';
    if ($idSuperior > 0) {
        $placeholderNombre = 'Ingrese el nombre del subsitio';
    } ?>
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
          $ubicacion="Nuevo Sitio / Subsitio";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				<form class="form theme-form" role="form" method="post" action="nuevoSitio.php">
                    <div class="card-body">
					<?php if (!empty($errorNombre)) { ?>
                      <div class="alert alert-danger" role="alert"><?=escaparHtml($errorNombre)?></div>
					<?php } ?>
                      <div class="row">
                        <div class="col">
                        <div class="form-group row"><?php
                            if ($idSuperior > 0) { ?>
                                <span class="col-sm-3 col-form-label">Empresa</span>
                                <div class="col-sm-9">
                                    <input type="hidden" name="id_empresa" value="<?=$selectedCompanyId?>">
                                    <p class="form-control-plaintext mb-0"><?=escaparHtml($selectedCompanyName)?> <span class="text-muted">(heredada del sitio principal)</span></p>
                                </div><?php
                            } else { ?>
                                <label for="id_empresa" class="col-sm-3 col-form-label">Empresa(*)</label>
                                <div class="col-sm-9">
                                    <select name="id_empresa" id="id_empresa" class="js-example-basic-single col-sm-12" required>
                                        <option value="">Seleccione...</option><?php
                                        foreach ($companies as $companyRow) { ?>
                                            <option value="<?=(int)$companyRow['id']?>"<?php
                                            if ($selectedCompanyId === (int)$companyRow['id']) { ?> selected<?php
                                            } ?>><?=escaparHtml($companyRow['empresa'])?></option><?php
                                        } ?>
                                    </select>
                                    <small class="form-text text-muted">El número se asigna por empresa. La empresa queda fija al guardar.</small>
                                </div><?php
                            } ?>
                        </div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Nombre Sitio(*)</label>
							<div class="col-sm-9">
						<?php
						// Valor inicial del campo Nombre Sitio: subsitio (GET id) o re-render con error (POST)
						if (!empty($errorNombre)) {
							$nombreSitioPreset = isset($_POST['nombre']) ? $_POST['nombre'] : "";
						} else if (!empty($data) && !empty($data['nombre'])) {
							$nombreSitioPreset = $data['nombre'];
						} else {
							$nombreSitioPreset = "";
						}
						?>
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
							<label class="col-sm-3 col-form-label">Dueño(*)</label>
							<div class="col-sm-9">
							<select name="id_cuenta_duenio" id="id_cuenta_duenio" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							// El dueño del sitio puede ser distinto del solicitante del proyecto.
							// Revisar si corresponde exigir que el dueño sea de tipo Cliente.
							$sqlZon = "SELECT `id`, `nombre` FROM `cuentas` WHERE (id in (select id_cuenta from cuentas_x_tipos_cuenta where id_tipo_cuenta = 1)) and activo = 1 and anulado = 0";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								echo ">".$fila['nombre']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Dirección(*)</label>
							<div class="col-sm-9"><input name="direccion" type="text" maxlength="99" class="form-control" required="required" value="<?php if (!empty($data)) echo $data['direccion']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Latitud</label>
							<div class="col-sm-9"><input name="latitud" type="text" maxlength="99" class="form-control" value="<?php if (!empty($data)) echo $data['latitud']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Longitud</label>
							<div class="col-sm-9"><input name="longitud" type="text" maxlength="99" class="form-control" value="<?php if (!empty($data)) echo $data['longitud']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Observaciones</label>
							<div class="col-sm-9"><textarea name="observaciones" class="form-control"><?php if (!empty($data)) echo $data['observaciones']; ?></textarea></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">País(*)</label>
							<div class="col-sm-9">
							<select name="id_pais" id="id_pais" class="js-example-basic-single col-sm-12" required="required">
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `nombre` FROM `paises` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if (!empty($data)) {
									if ($fila['id'] == $data['id_pais']) {
										echo " selected ";
									}
								} else {
									if ($fila['id']==13) {
										echo " selected ";
									}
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
								if (!empty($data)) {
									if ($fila['id'] == $data['id_provincia']) {
											echo " selected ";
									}	
								}
								echo ">".$fila['provincia']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<?php
							if (!empty($data)) {
							?>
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
							<?php							
							} else {
							?>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Localidad(*)</label>
							<div class="col-sm-9">
							<select name="id_localidad" id="id_localidad" class="js-example-basic-single col-sm-12" required="required">
							</select>
							</div>
							</div>
							<?php							
							}
							?>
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
								if (!empty($data)) {
									if ($fila['id'] == $data['id_tipo_estructura']) {
											echo " selected ";
									}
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
							<div class="col-sm-9"><input name="altura" type="number" step="0.01" class="form-control" value="<?php if (!empty($data)) echo $data['altura']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Ancho Cara</label>
							<div class="col-sm-9"><input name="ancho_cara" type="number" step="0.01" class="form-control" value="<?php if (!empty($data)) echo $data['ancho_cara']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Peso Estructura</label>
							<div class="col-sm-9"><input name="peso_estructura" type="number" step="0.01" class="form-control" value="<?php if (!empty($data)) echo $data['peso_estructura']; ?>"></div>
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
								if (!empty($data)) {
									if ($fila['id'] == $data['id_tipo_montaje']) {
											echo " selected ";
									}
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
							<div class="col-sm-9"><input name="paso" type="number" step="0.01" class="form-control" value="<?php if (!empty($data)) echo $data['paso']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Beta</label>
							<div class="col-sm-9"><input name="beta" type="number" step="0.01" class="form-control" value="<?php if (!empty($data)) echo $data['beta']; ?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Rugosidad</label>
							<div class="col-sm-9"><input name="rugosidad" type="text" maxlength="99" class="form-control" value="<?php if (!empty($data)) echo $data['rugosidad']; ?>"></div>
							</div>
							<input type="hidden" name="idSitioSuperior" value="<?=$idSuperior?>">
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <button class="btn btn-primary" type="submit">Crear</button>
						<a href="listarSitios.php" class="btn btn-light">Volver</a>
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
	// En subsitios (nuevoSitio.php?id=X) no se valida nombre duplicado contra sitios principales
	var EXCLUIR_VALIDACION = <?=json_encode($idSuperior > 0)?>;
	var NOMBRE_ACTUAL = <?=json_encode($nombreSitioPreset ?? '', JSON_HEX_TAG | JSON_HEX_AMP)?>;
	var ES_SUBSITIO = <?=json_encode($idSuperior > 0)?>;
	var EMPRESA_HEREDADA = <?php echo json_encode($selectedCompanyName ?? '', JSON_UNESCAPED_UNICODE); ?>;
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
		if (valor === "" || EXCLUIR_VALIDACION) {
			$("#nombre").closest(".select2-container").find(".select2-selection").css("border-color", "");
			$feedback.hide();
			if (callback) callback(true);
			return;
		}
		$.getJSON("ajaxNombresSitios.php", { q: valor, exact: 1 }, function (data) {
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
		placeholder: <?=json_encode($placeholderNombre)?>,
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
				return { q: params.term || "" };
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

	// Valor inicial (prefijo de subsitio o re-render con error)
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

	// Bloquear el submit si el nombre está vacío o ya existe (solo sitios principales)
	$("form[role='form']").on("submit", function (e) {
		e.preventDefault();
		if (FORM_SUBMITEADO) {
			return;
		}
		FORM_SUBMITEADO = true;
		if ($.trim(textoBusquedaNombre) !== "" && $.trim(String($("#nombre").val())) === "") {
			fijarNombre(textoBusquedaNombre);
		}
		validarNombreSitio(function (ok) {
			if (ok) {
				var empresaSitio = ES_SUBSITIO ? EMPRESA_HEREDADA : $.trim(String($("#id_empresa option:selected").text()));
				var avisoEmpresa = "La empresa " + (empresaSitio || "seleccionada") + " quedará fija y no se podrá cambiar luego. ¿Desea continuar?";
				if (!window.confirm(avisoEmpresa)) {
					FORM_SUBMITEADO = false;
					return;
				}
				$("form[role='form']").off("submit");
				$("form[role='form']")[0].submit();
			}
			FORM_SUBMITEADO = false;
		});
	});
	
	</script>
  </body>
</html>
