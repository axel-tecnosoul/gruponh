<?php
    require("config.php");
    if (empty($_SESSION['user'])) {
        header("Location: index.php");
        die("Redirecting to index.php");
    }
    
    require 'database.php';
    require_once __DIR__ . '/FacturacionARCA.php';
    $pdo = Database::connect();
    try {
        $idFactura = FacturacionARCA::facturaDesdeRegistro($pdo, 'facturas_venta_detalle', $_GET['id'] ?? null);
        $csrfToken = FacturacionARCA::prepararEdicionFacturaVenta($pdo, $idFactura);
        $idFactura = (int)$idFactura;
        $_GET['id'] = (int)$_GET['id'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            foreach (['cantidad', 'precio'] as $campoImporte) {
                $valorImporte = $_POST[$campoImporte] ?? null;
                if (!is_scalar($valorImporte) || filter_var($valorImporte, FILTER_VALIDATE_FLOAT) === false
                    || (float)$valorImporte < 0 || ($campoImporte === 'cantidad' && (float)$valorImporte == 0)) {
                    throw new RuntimeException('La cantidad y el precio del detalle no son validos.');
                }
            }
            if (!is_array($_POST['imputaciones'] ?? [])) {
                throw new RuntimeException('Las imputaciones no son validas.');
            }
            $_POST['imputaciones'] = $_POST['imputaciones'] ?? [];
            $_POST['fv'] = $idFactura;
            $_POST['fc'] = $idFactura;
        }
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(403);
        exit(escaparHtml($error->getMessage()));
    }

    
    if (!empty($_POST)) {
        
        // insert data
        $pdo = Database::connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	
		$consultaDescuento = $pdo->prepare('SELECT porcentaje_descuento FROM facturas_venta_detalle WHERE id = ?');
		$consultaDescuento->execute([$_GET['id']]);
		$descuento = (float)$consultaDescuento->fetchColumn();
		$subtotal = round((float)$_POST['precio'] * (float)$_POST['cantidad'] * (1 - $descuento / 100), 2);
		
		$sql = "UPDATE facturas_venta_detalle SET tasa_iva = CASE WHEN id_concepto_contable = ? THEN tasa_iva ELSE (SELECT ti.tasa FROM conceptos_contables cc LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva WHERE cc.id = ?) END, id_concepto_contable = ?, cantidad = ?, precio = ?, subtotal = ? WHERE id = ?";
		$q = $pdo->prepare($sql);		   
		$q->execute([$_POST['id_concepto_contable'],$_POST['id_concepto_contable'],$_POST['id_concepto_contable'],$_POST['cantidad'],$_POST['precio'],$subtotal,$_GET['id']]);
        
		FacturacionARCA::recalcularFacturaVenta($pdo, $idFactura);
		$id = $idFactura;

		$sql = "delete from facturas_venta_detalle_x_certificados_avance where id_factura_venta_detalle = ? ";
        $q = $pdo->prepare($sql);
        $q->execute([$_GET['id']]);
		
		foreach ($_POST['imputaciones'] as $item) {
            try {
              $colLeg = $pdo->query("SHOW COLUMNS FROM facturas_venta_detalle_x_certificados_avance LIKE 'cantidad'")->fetch();
              if ($colLeg) {
                $nImp = max(1, count($_POST['imputaciones']));
                $sql = "INSERT INTO `facturas_venta_detalle_x_certificados_avance`(`id_factura_venta_detalle`, `id_certificado_avance`, `cantidad`, `precio`) VALUES (?,?,?,?)";
                $q = $pdo->prepare($sql);
                $q->execute([$_GET['id'],$item, 1, round($subtotal / $nImp, 2)]);
              } else {
                $sql = "INSERT INTO `facturas_venta_detalle_x_certificados_avance`(`id_factura_venta_detalle`, `id_certificado_avance`) VALUES (?,?)";
                $q = $pdo->prepare($sql);
                $q->execute([$_GET['id'],$item]);
              }
            } catch (Exception $e) {
              $sql = "INSERT INTO `facturas_venta_detalle_x_certificados_avance`(`id_factura_venta_detalle`, `id_certificado_avance`) VALUES (?,?)";
              $q = $pdo->prepare($sql);
              $q->execute([$_GET['id'],$item]);
            }
        }
        
		
		$sql = "INSERT INTO logs(`fecha_hora`, `id_usuario`, `detalle_accion`,`modulo`,link) VALUES (now(),?,'Modificación Ítem Detalle de Factura de Venta','Facturas de Venta','')";
		$q = $pdo->prepare($sql);
		$q->execute(array($_SESSION['user']['id']));
		
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
        Database::disconnect();
        header("Location: listarFacturasVenta.php");
		
    } else {
        $pdo = Database::connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $sql = "SELECT `id`, `id_factura_venta`, id_concepto_contable, `cantidad`, `precio`, `subtotal` FROM `facturas_venta_detalle` WHERE id = ? ";
        $q = $pdo->prepare($sql);
        $q->execute([$_GET['id']]);
        $data = $q->fetch(PDO::FETCH_ASSOC);
		
		$sql2 = "select id_cuenta_destino FROM `facturas_venta` where id = ?";
        $q2 = $pdo->prepare($sql2);
        $q2->execute([$data['id_factura_venta']]);
        $data2 = $q2->fetch(PDO::FETCH_ASSOC);
        $idCuentaCliente = $data2['id_cuenta_destino'];
		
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
          $ubicacion="Modificar Ítem Detalle de Factura Venta";
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
				<form class="form theme-form" role="form" method="post" action="modificarDetalleFacturaVenta.php?id=<?php echo $_GET['id'];?>">
                    <input type="hidden" name="csrf_token" value="<?=escaparHtml($csrfToken)?>">
                    <div class="card-body">
                      <div class="row">
                        <div class="col">
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Concepto Contable(*)</label>
							<div class="col-sm-9">
							<select name="id_concepto_contable" id="id_concepto_contable" class="js-example-basic-single col-sm-12" required="required" autofocus>
							<option value="">Seleccione...</option>
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sqlZon = "SELECT `id`, `codigo`, `descripcion` FROM `conceptos_contables` WHERE 1";
							$q = $pdo->prepare($sqlZon);
							$q->execute();
							while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
								echo "<option value='".$fila['id']."'";
								if ($data['id_concepto_contable']==$fila['id']){
									echo " selected ";
								}
								echo ">".$fila['descripcion']."</option>";
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Imputaciones(*)</label>
							<div class="col-sm-9">
							<select class="js-example-basic-multiple col-sm-12" name="imputaciones[]" id="imputaciones[]" multiple="multiple" required="required">
							<?php
							$pdo = Database::connect();
							$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
							$sql = "SELECT cac.id,cm.id AS numero_cm,date_format(cac.fecha_emision,'%d/%m/%y') AS fecha_emision,date_format(cac.fecha_inicio,'%d/%m/%y') AS fecha_inicio,date_format(cac.fecha_fin,'%d/%m/%y') AS fecha_fin,m.moneda,cac.monto_total FROM certificados_avances_cabecera cac INNER JOIN certificados_maestros cm ON cac.id_certificado_maestro=cm.id INNER JOIN monedas m ON cm.id_moneda=m.id inner join occ occ on occ.id = cm.id_occ WHERE cac.aprobado_cliente = 1 and occ.id_cuenta_cliente = ".$idCuentaCliente;
							$count = 1;
							foreach ($pdo->query($sql) as $row) {
								echo "<option value='".$row['id']."'";
								
								$sql2 = " SELECT id from facturas_venta_detalle_x_certificados_avance where id_factura_venta_detalle = ? and id_certificado_avance = ? ";
								$q2 = $pdo->prepare($sql2);
								$q2->execute([$_GET['id'], $row['id']]);
								$data2 = $q2->fetch(PDO::FETCH_ASSOC);
								if (!empty($data2)) {
									echo " selected ";
								}
								
								echo ">".$count." - CM: ".$row['numero_cm']." Emitido: ".$row['fecha_emision']." / (".$row['fecha_inicio']."-".$row['fecha_fin'].") ".$row['moneda'].number_format($row['monto_total'],2)."</option>";
								$count++;
							}
							Database::disconnect();
							?>
							</select>
							</div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Cantidad(*)</label>
							<div class="col-sm-9"><input name="cantidad" type="number" step="0.01" class="form-control" required="required" value="<?php echo $data['cantidad'];?>"></div>
							</div>
							<div class="form-group row">
							<label class="col-sm-3 col-form-label">Precio(*)</label>
							<div class="col-sm-9"><input name="precio" type="number" step="0.01" class="form-control" required="required" value="<?php echo $data['precio'];?>"></div>
							</div>
											
							<input type="hidden" name="fv" value="<?php echo $data['id_factura_venta'];?>">
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <button class="btn btn-primary" type="submit">Modificar</button>
						<a href="listarFacturasVenta.php" class="btn btn-light">Volver</a>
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
