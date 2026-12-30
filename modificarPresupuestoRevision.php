<?php
require("config.php");
if (empty($_SESSION['user'])) {
  header("Location: index.php");
  die("Redirecting to index.php");
}

require 'database.php';
require_once __DIR__ . '/gestionComercial.php';

if (!tienePermiso(269)) {
    http_response_code(403);
    exit('No tenés permiso para revisar presupuestos.');
}

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1 || !empty($_POST)) {
    header('Location: listarPresupuestos.php');
    exit;
}

$pdo = Database::connect();
$consulta = $pdo->prepare('SELECT p.*, e.empresa FROM presupuestos p INNER JOIN empresas e ON e.id = p.id_empresa WHERE p.id = ?');
$consulta->execute([$id]);
$data = $consulta->fetch(PDO::FETCH_ASSOC);
if (!$data) {
    header('Location: listarPresupuestos.php');
    exit;
}
$puedeRevisar = !(int)$data['anulado'] && (int)$data['nro_revision'] === ultimaRevisionPresupuesto($pdo, $data);
$clienteEditable = $puedeRevisar;
$clientes = clientesPresupuesto($pdo);
$conservarAdjudicacion = false;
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
          $ubicacion="Modificar Presupuesto";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				          <form class="form theme-form" role="form" method="post" action="modificarPresupuesto.php?id=<?=$id?>">
                    <div class="card-body">
                        <?php include 'avisoComercial.php'; ?>
                        <div class="row">
                            <div class="col">
                                <div class="form-group row">
                                    <input type="hidden" name="id_empresa" value="<?=(int)$data['id_empresa']?>">
                                    <span class="col-sm-3 col-form-label">Empresa</span>
                                    <div class="col-sm-9">
                                        <p class="form-control-plaintext mb-0"><?=escaparHtml($data['empresa'])?></p><?php
                                        if ($puedeRevisar) { ?>
                                            <small class="form-text text-muted">La nueva revisión conserva la empresa y el número <?=(int)$data['nro']?>. La revisión anterior seguirá disponible.</small><?php
                                        } else { ?>
                                            <small class="form-text text-muted">Solo se puede revisar la última versión vigente.</small><?php
                                        } ?>
                                    </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Fecha(*)</label>
                            <div class="col-sm-9"><input name="fecha" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['fecha'] ?? '')?>"></div>
                          </div><?php
                          include 'clientePresupuesto.php'; ?>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Línea de Negocio(*)</label>
                            <div class="col-sm-9">
                              <select name="id_linea_negocio" id="id_linea_negocio" class="js-example-basic-single col-sm-12" required="required">
                                <option value="">Seleccione...</option><?php
                                $pdo = Database::connect();
                                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                                $sqlZon = "SELECT id, linea_negocio FROM lineas_negocio WHERE 1";
                                $q = $pdo->prepare($sqlZon);
                                $q->execute();
                                while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
                                  echo "<option value='".$fila['id']."'";
                                  if ($fila['id'] == $data['id_linea_negocio']) {
                                    echo " selected ";
                                  }
                                  echo ">".$fila['linea_negocio']."</option>";
                                }
                                Database::disconnect();?>
                              </select>
                            </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Solicitante(*)</label>
                            <div class="col-sm-9"><input name="solicitante" type="text" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['solicitante'] ?? '')?>"></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Referencia(*)</label>
                            <div class="col-sm-9"><input name="referencia" type="text" maxlength="199" class="form-control" required="required" value="<?=escaparHtml($data['referencia'] ?? '')?>"></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Es Marco?(*)</label>
                            <div class="col-sm-9">
                              <select name="es_marco" id="es_marco" class="js-example-basic-single col-sm-12" required="required">
                                <option value="">Seleccione...</option>
                                <option value="1" <?php if ($data['es_marco']==1) {
                                  echo " selected ";
                                }?>>Si</option>
                                <option value="0" <?php if ($data['es_marco']==0) {
                                  echo " selected ";
                                }?>>No</option>
                              </select>
                            </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Descripción(*)</label>
                            <div class="col-sm-9"><textarea name="descripcion" class="form-control" required="required"><?=escaparHtml($data['descripcion'] ?? '')?></textarea></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Moneda(*)</label>
                            <div class="col-sm-9">
                              <select name="id_moneda" id="id_moneda" class="js-example-basic-single col-sm-12" required="required">
                                <option value="">Seleccione...</option><?php
                                $pdo = Database::connect();
                                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                                $sqlZon = "SELECT id, moneda FROM monedas WHERE 1";
                                $q = $pdo->prepare($sqlZon);
                                $q->execute();
                                while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
                                  echo "<option value='".$fila['id']."'";
                                  if ($fila['id'] == $data['id_moneda']) {
                                    echo " selected ";
                                  }
                                  echo ">".$fila['moneda']."</option>";
                                }
                                Database::disconnect();?>
                              </select>
                            </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Monto(*)</label>
                            <div class="col-sm-9"><input name="monto" type="number" step="0.01" class="form-control" required="required" value="<?=escaparHtml($data['monto'] ?? '')?>"></div>
                          </div>
						  <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Adjudicado?(*)</label>
                            <div class="col-sm-9">
                              <select name="adjudicado" id="adjudicado" class="js-example-basic-single col-sm-12" required="required">
                                <option value="">Seleccione...</option>
                                <option value="1" <?php if ($data['adjudicado']==1) {
                                  echo " selected ";
                                }?>>Si</option>
                                <option value="0" <?php if ($data['adjudicado']==0) {
                                  echo " selected ";
                                }?>>No</option>
                              </select>
                            </div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Observaciones</label>
                            <div class="col-sm-9"><textarea name="observaciones" class="form-control"><?=escaparHtml($data['observaciones'] ?? '')?></textarea></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Certificación</label>
                            <div class="col-sm-9"><input name="certificacion" type="text" maxlength="199" class="form-control" value="<?= htmlspecialchars((string) ($data['certificacion'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Forma de pago</label>
                            <div class="col-sm-9"><input name="forma_pago" type="text" maxlength="199" class="form-control" value="<?= htmlspecialchars((string) ($data['forma_pago'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Plazo de entrega (días)</label>
                            <div class="col-sm-9"><input name="plazo_entrega_dias" type="number" min="0" step="1" class="form-control" placeholder="Días" value="<?= htmlspecialchars((string) ($data['plazo_entrega_dias'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Validez de la oferta (días)</label>
                            <div class="col-sm-9"><input name="validez_oferta_dias" type="number" min="0" step="1" class="form-control" placeholder="Días" value="<?= htmlspecialchars((string) ($data['validez_oferta_dias'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"></div>
                          </div>
						  <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Comentarios Revisión(*)</label>
                            <div class="col-sm-9"><textarea name="comentarios_revision" class="form-control" required="required"></textarea></div>
                          </div>
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <?php if ($puedeRevisar) { ?>
                            <button type="submit" value="2" name="btn2" class="btn btn-success">Revisión</button><?php
                        } ?>
						<a href='listarPresupuestos.php' class="btn btn-light">Volver</a>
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
    <script src="assets/js/chat-menu.js"></script>
    <script src="assets/js/tooltip-init.js"></script>
    <!-- Plugins JS Ends-->
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
    <!-- Plugin used-->
	  <script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
    <script src="assets/js/cliente-presupuesto.js"></script>
  </body>
</html>
