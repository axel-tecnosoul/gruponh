<?php
require("config.php");
require_once("PHPMailer/class.phpmailer.php");
require_once("PHPMailer/class.smtp.php");
if (empty($_SESSION['user'])) {
  header("Location: index.php");
  die("Redirecting to index.php");
}

require 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$id = null;
$sourceId = null;
if (isset($_GET['id'])) {
  $id = filter_var($_GET['id'], FILTER_VALIDATE_INT);
} elseif (isset($_GET['desde'])) {
  $sourceId = filter_var($_GET['desde'], FILTER_VALIDATE_INT);
}
$isCreate = $id === null;
$soloLectura = !$isCreate && (($_GET['modo'] ?? '') === 'ver');

if (!$isCreate && $id < 1) {
  header("Location: listarPresupuestos.php");
  exit;
}
if ($isCreate && isset($_GET['desde']) && ($sourceId === null || $sourceId < 1)) {
  header("Location: listarPresupuestos.php");
  exit;
}

if (($isCreate && !tienePermiso(268)) || (!$isCreate && !$soloLectura && !tienePermiso(269))) {
  http_response_code(403);
  exit('No tenés permiso para realizar esta operación sobre presupuestos.');
}

$tokenCreacion = '';
if ($isCreate) {
  if (empty($_SESSION['token_nuevo_presupuesto'])) {
    $_SESSION['token_nuevo_presupuesto'] = bin2hex(random_bytes(32));
  }
  $tokenCreacion = (string) $_SESSION['token_nuevo_presupuesto'];
}

if (!empty($_POST)) {

  if (!$isCreate && !isset($_POST['btn1']) && !isset($_POST['btn2'])) {
    header('Location: listarPresupuestos.php');
    exit;
  }
  if ($soloLectura) {
    header("Location: modificarPresupuesto.php?id=" . (int) $id . "&modo=ver");
    exit;
  }

  // insert data
  $pdo = Database::connect();
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

  if ($isCreate) {
    $tokenSesion = (string) ($_SESSION['token_nuevo_presupuesto'] ?? '');
    $tokenFormulario = (string) ($_POST['token_creacion'] ?? '');
    if ($tokenSesion === '' || $tokenFormulario === '' || !hash_equals($tokenSesion, $tokenFormulario)) {
      Database::disconnect();
      header("Location: listarPresupuestos.php");
      exit;
    }
  }

  $modoDebug=0;

  $certificacion = trim((string) ($_POST['certificacion'] ?? ''));
  $formaPago = trim((string) ($_POST['forma_pago'] ?? ''));
  $plazoEntregaDias = (isset($_POST['plazo_entrega_dias']) && $_POST['plazo_entrega_dias'] !== '') ? (int) $_POST['plazo_entrega_dias'] : null;
  $validezOfertaDias = (isset($_POST['validez_oferta_dias']) && $_POST['validez_oferta_dias'] !== '') ? (int) $_POST['validez_oferta_dias'] : null;

  if($modoDebug==1){
    $pdo->beginTransaction();
    var_dump($_POST);
    var_dump($_GET);
  }

  if ($isCreate) {
    try {
      $pdo->beginTransaction();

      $origen = [];
      if ($sourceId !== null) {
        $consultaOrigen = $pdo->prepare('SELECT id_cuenta, cliente_origen FROM presupuestos WHERE id = ? FOR UPDATE');
        $consultaOrigen->execute([$sourceId]);
        $origen = $consultaOrigen->fetch(PDO::FETCH_ASSOC);
        if (!$origen) {
          throw new DomainException('No se encontró el presupuesto para clonar.');
        }
      }
      [$idCuentaCliente, $clienteOrigen] = resolverClientePresupuesto($pdo, $_POST, $origen);

      $idEmpresaPresupuesto = (int)textoFiltroComercial($_POST, 'id_empresa');
      $empresaLock = $pdo->prepare('SELECT `id` FROM `empresas` WHERE `id` = ? FOR UPDATE');
      $empresaLock->execute([$idEmpresaPresupuesto]);
      if ($empresaLock->fetchColumn() === false) {
        throw new DomainException('Seleccioná una empresa válida para el presupuesto.');
      }
      $nextBudgetNumber = $pdo->prepare('SELECT COALESCE(MAX(`nro`), 0) + 1 FROM `presupuestos` WHERE `id_empresa` = ?');
      $nextBudgetNumber->execute([$idEmpresaPresupuesto]);
      $nroPresupuesto = (int)$nextBudgetNumber->fetchColumn();

      $sql = "INSERT INTO presupuestos (`nro`, `id_empresa`, `nro_revision`, `fecha`, `id_cuenta`, `solicitante`, `referencia`, `descripcion`, `id_moneda`, `monto`, `adjudicado`, `observaciones`, `certificacion`, `forma_pago`, `plazo_entrega_dias`, `validez_oferta_dias`, `id_usuario`, `anulado`, `es_marco`, `id_linea_negocio`, `fecha_hora_alta`, `cliente_origen`) VALUES (?,?,0,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,now(),?)";
      $q = $pdo->prepare($sql);
      $q->execute([$nroPresupuesto,$idEmpresaPresupuesto,$_POST['fecha'],$idCuentaCliente,$_POST['solicitante'],$_POST['referencia'],$_POST['descripcion'],$_POST['id_moneda'],$_POST['monto'],$_POST['adjudicado'],$_POST['observaciones'],$certificacion,$formaPago,$plazoEntregaDias,$validezOfertaDias,$_SESSION['user']['id'],$_POST['es_marco'],$_POST['id_linea_negocio'],$clienteOrigen]);

      $id = (int) $pdo->lastInsertId();

      if ($sourceId !== null) {
        $sql = "INSERT INTO presupuestos_detalle (id_presupuesto, detalle, cantidad, id_unidad_medida, costo, precio) SELECT ?, detalle, cantidad, id_unidad_medida, costo, precio FROM presupuestos_detalle WHERE id_presupuesto = ?";
        $pdo->prepare($sql)->execute([$id, $sourceId]);
      }

      $detalleLog = 'Nuevo Presupuesto';
      if ($sourceId !== null) {
        $detalleLog = 'Se ha clonado un presupuesto';
      }
      $sql = "INSERT INTO logs(fecha_hora, id_usuario, detalle_accion,modulo,link) VALUES (now(),?,?, 'Presupuestos',?)";
      $pdo->prepare($sql)->execute([$_SESSION['user']['id'], $detalleLog, 'verPresupuesto.php?id='.$id]);

      $adjudicado = 0;
      $pdo->commit();
      unset($_SESSION['token_nuevo_presupuesto']);
    } catch (Throwable $exception) {
      $ruta = 'modificarPresupuesto.php';
      if ($sourceId !== null) {
        $ruta .= '?desde=' . $sourceId;
      }
      volverConErrorComercial($pdo, $exception, $ruta);
    }
  } elseif(isset($_POST["btn1"])){
    //modificamos el presupuesto
	$pdo->beginTransaction();
	try {
		$sql = 'SELECT id, nro_revision, anulado, cliente_origen, id_cuenta, `nro`, `id_empresa`, `adjudicado`, `fecha_hora_alta` FROM `presupuestos` WHERE `id` = ? FOR UPDATE';
		$q = $pdo->prepare($sql);
		$q->execute([$id]);
		$dataC = $q->fetch(PDO::FETCH_ASSOC);
		if (!$dataC) {
            throw new DomainException('No se encontró el presupuesto.');
        }

		$idEmpresaAnterior = (int)$dataC['id_empresa'];
		$idEmpresaNueva = (int)textoFiltroComercial($_POST, 'id_empresa');
		$nro = (int)$dataC['nro'];
		$adjudicado = $dataC['adjudicado'];
		$fecha_hora_alta = $dataC['fecha_hora_alta'];

		$companyLocks = $pdo->prepare('SELECT `id` FROM `empresas` WHERE `id` IN (?, ?) ORDER BY `id` FOR UPDATE');
		$companyLocks->execute([$idEmpresaAnterior, $idEmpresaNueva]);
		$lockedCompanies = array_map('intval', $companyLocks->fetchAll(PDO::FETCH_COLUMN));
		if (!in_array($idEmpresaNueva, $lockedCompanies, true)) {
            throw new DomainException('Seleccioná una empresa válida.');
        }
        validarPresupuestoActual($pdo, $dataC);
        [$idCuentaCliente, $clienteOrigen] = resolverClientePresupuesto($pdo, $_POST, $dataC, true);
        if ((int)textoFiltroComercial($_POST, 'empresa_inicial') !== $idEmpresaAnterior) {
            throw new DomainException('La empresa cambió mientras editabas. Revisá el presupuesto actual.');
        }
        if ($idEmpresaNueva !== $idEmpresaAnterior) {
            $motivo = motivoBloqueoEmpresa($pdo, $dataC);
            if ($motivo !== '') {
                throw new DomainException($motivo . ' Para otra empresa, cloná el presupuesto.');
            }
            $nextNumber = $pdo->prepare('SELECT COALESCE(MAX(`nro`), 0) + 1 FROM `presupuestos` WHERE `id_empresa` = ?');
			$nextNumber->execute([$idEmpresaNueva]);
			$nro = (int)$nextNumber->fetchColumn();


		}

		$sql = 'UPDATE `presupuestos` SET `nro` = ?, `id_empresa` = ?, `fecha` = ?, `id_cuenta` = ?, `cliente_origen` = ?, `solicitante` = ?, `referencia` = ?, `descripcion` = ?, `id_moneda` = ?, `monto` = ?, `adjudicado` = ?, `observaciones` = ?, `certificacion` = ?, `forma_pago` = ?, `plazo_entrega_dias` = ?, `validez_oferta_dias` = ?, `id_usuario` = ?, `es_marco` = ?, `id_linea_negocio` = ? WHERE `id` = ?';
		$q = $pdo->prepare($sql);
		$q->execute([$nro,$idEmpresaNueva,$_POST['fecha'],$idCuentaCliente,$clienteOrigen,$_POST['solicitante'],$_POST['referencia'],$_POST['descripcion'],$_POST['id_moneda'],$_POST['monto'],$_POST['adjudicado'],$_POST['observaciones'],$certificacion,$formaPago,$plazoEntregaDias,$validezOfertaDias,$_SESSION['user']['id'],$_POST['es_marco'],$_POST['id_linea_negocio'],$id]);

		$sql = "INSERT INTO `logs` (`fecha_hora`, `id_usuario`, `detalle_accion`, `modulo`, `link`) VALUES (NOW(), ?, 'Modificacion de presupuesto', 'Presupuestos', ?)";
		$q = $pdo->prepare($sql);
		$q->execute([$_SESSION['user']['id'], 'verPresupuesto.php?id=' . $id]);
		$pdo->commit();
	} catch (Throwable $exception) {
        volverConErrorComercial($pdo, $exception, 'modificarPresupuesto.php?id=' . $id);
	}

  }else{
    //creamos una revision
	$pdo->beginTransaction();
	try {
		$sql = 'SELECT id, nro_revision, anulado, id_cuenta, `nro`, `id_empresa`, `adjudicado`, `fecha_hora_alta`, `certificacion`, `forma_pago`, `plazo_entrega_dias`, `validez_oferta_dias`, `cliente_origen` FROM `presupuestos` WHERE `id` = ? FOR UPDATE';
		$q = $pdo->prepare($sql);
		$q->execute([$id]);
		$dataC = $q->fetch(PDO::FETCH_ASSOC);
		if (!$dataC) {
            throw new DomainException('No se encontró el presupuesto para generar la revisión.');
        }

		$nro = (int)$dataC['nro'];
		$idEmpresaPresupuesto = (int)$dataC['id_empresa'];
		$adjudicado = $dataC['adjudicado'];
		$fecha_hora_alta = $dataC['fecha_hora_alta'];
		$empresaLock = $pdo->prepare('SELECT `id` FROM `empresas` WHERE `id` = ? FOR UPDATE');
		$empresaLock->execute([$idEmpresaPresupuesto]);
		if ($empresaLock->fetchColumn() === false) {
            throw new DomainException('No se encontró la empresa del presupuesto.');
        }
        validarPresupuestoActual($pdo, $dataC);
        if ((int)textoFiltroComercial($_POST, 'id_empresa') !== $idEmpresaPresupuesto) {
            throw new DomainException('La empresa cambió mientras editabas. Volvé a revisar el presupuesto.');
        }
        $nuevo_nro_revision = (int)$dataC['nro_revision'] + 1;

	if (!array_key_exists('certificacion', $_POST)) {
		$certificacion = (string) ($dataC['certificacion'] ?? '');
	}
	if (!array_key_exists('forma_pago', $_POST)) {
		$formaPago = (string) ($dataC['forma_pago'] ?? '');
	}
	if (!array_key_exists('plazo_entrega_dias', $_POST)) {
		$plazoEntregaDias = ($dataC['plazo_entrega_dias'] === null) ? null : (int) $dataC['plazo_entrega_dias'];
	}
	if (!array_key_exists('validez_oferta_dias', $_POST)) {
		$validezOfertaDias = ($dataC['validez_oferta_dias'] === null) ? null : (int) $dataC['validez_oferta_dias'];
	}

		[$idCuentaCliente, $clienteOrigen] = resolverClientePresupuesto($pdo, $_POST, $dataC);

		$sql = "INSERT INTO `presupuestos` (`nro`, `id_empresa`, `nro_revision`, `fecha`, `id_cuenta`, `solicitante`, `referencia`, `descripcion`, `id_moneda`, `monto`, `adjudicado`, `observaciones`, `certificacion`, `forma_pago`, `plazo_entrega_dias`, `validez_oferta_dias`, `id_usuario`, `anulado`, `es_marco`, `id_linea_negocio`, `fecha_hora_alta`, `comentarios_revision`, `fecha_hora_revision`, `cliente_origen`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,NOW(),?)";
		$q = $pdo->prepare($sql);
		$q->execute([$nro,$idEmpresaPresupuesto,$nuevo_nro_revision,$_POST['fecha'],$idCuentaCliente,$_POST['solicitante'],$_POST['referencia'],$_POST['descripcion'],$_POST['id_moneda'],$_POST['monto'],$_POST['adjudicado'],$_POST['observaciones'],$certificacion,$formaPago,$plazoEntregaDias,$validezOfertaDias,$_SESSION['user']['id'],$_POST['es_marco'],$_POST['id_linea_negocio'],$fecha_hora_alta,$_POST['comentarios_revision'],$clienteOrigen]);
	
	$idNuevoPresupuesto = $pdo->lastInsertId();
	
    $qDetalle = $pdo->prepare('SELECT detalle, cantidad, id_unidad_medida, costo, precio FROM presupuestos_detalle WHERE id_presupuesto = ?');
    $qDetalle->execute([$id]);
    foreach ($qDetalle as $row) {
      $sql = "INSERT INTO presupuestos_detalle (id_presupuesto, detalle, cantidad, id_unidad_medida, costo, precio) VALUES (?,?,?,?,?,?)";
      $q = $pdo->prepare($sql);
      $q->execute([$idNuevoPresupuesto,$row["detalle"],$row["cantidad"],$row["id_unidad_medida"],$row["costo"],$row["precio"]]);
    }


		$sql = "INSERT INTO `logs` (`fecha_hora`, `id_usuario`, `detalle_accion`, `modulo`, `link`) VALUES (NOW(), ?, 'Revisión de presupuesto', 'Presupuestos', ?)";
		$q = $pdo->prepare($sql);
		$q->execute([$_SESSION['user']['id'], 'verPresupuesto.php?id=' . $idNuevoPresupuesto]);

		$id = $idNuevoPresupuesto;
		$pdo->commit();
	} catch (Throwable $exception) {
        volverConErrorComercial($pdo, $exception, 'modificarPresupuestoRevision.php?id=' . $id);
	}
  }

  if ($adjudicado == 0 && $_POST['adjudicado'] == 1) {
		$sql = "SELECT valor FROM `parametros` WHERE id = 1 ";
		$q = $pdo->prepare($sql);
		$q->execute();
		$data = $q->fetch(PDO::FETCH_ASSOC);
		$smtpHost = $data['valor'];  

		$sql = "SELECT valor FROM `parametros` WHERE id = 2 ";
		$q = $pdo->prepare($sql);
		$q->execute();
		$data = $q->fetch(PDO::FETCH_ASSOC);
		$smtpUsuario = $data['valor'];  

		$sql = "SELECT valor FROM `parametros` WHERE id = 3 ";
		$q = $pdo->prepare($sql);
		$q->execute();
		$data = $q->fetch(PDO::FETCH_ASSOC);
		$smtpClave = $data['valor'];  

		$sql = "SELECT valor FROM `parametros` WHERE id = 4 ";
		$q = $pdo->prepare($sql);
		$q->execute();
		$data = $q->fetch(PDO::FETCH_ASSOC);
		$smtpFrom = $data['valor'];  

		$sql = "SELECT valor FROM `parametros` WHERE id = 5 ";
		$q = $pdo->prepare($sql);
		$q->execute();
		$data = $q->fetch(PDO::FETCH_ASSOC);
		$smtpFromName = $data['valor'];  

		$sql = " select t.id_usuario,u.email from usuarios_tipos_notificacion t inner join usuarios u on u.id = t.id_usuario where t.id_tipo_notificacion = 1 ";
		foreach ($pdo->query($sql) as $row) {
			
			$sql = "INSERT INTO `notificaciones`(`id_tipo_notificacion`, `id_usuario`, `fecha_hora`, `leida`,detalle,id_entidad) VALUES (1,?,now(),0,?,?)";
			$q = $pdo->prepare($sql);
			$q->execute([$row[0],'ID Presupuesto: #'.$id,$id]);
			
			$address = $row[1];
			
			$titulo = "ERP Notificaciones - Módulo Comercial - Adjudicación de Presupuesto";
			$mensaje="El presupuesto #".$id." ha sido adjudicado en el sistema y se requiere alta de proyecto";

			$mail = new PHPMailer();
			$mail->IsSMTP();
			$mail->SMTPAuth = true;
			$mail->Port = 25; 
			$mail->SMTPSecure = 'ssl';
			$mail->SMTPAutoTLS = false;
			$mail->SMTPSecure = false;
			$mail->IsHTML(true); 
			$mail->CharSet = "utf-8";
			$mail->From = $smtpFrom;
			$mail->FromName = $_SESSION['user']['usuario'];
			$mail->Host = $smtpHost; 
			$mail->Username = $smtpUsuario; 
			$mail->Password = $smtpClave;
			$mail->AddAddress($address);
			$mail->Subject = $titulo; 
			$mensajeHtml = nl2br($mensaje);
			$mail->Body = "{$mensajeHtml} <br /><br />"; 
			$mail->AltBody = "{$mensaje} \n\n"; 
			$mail->Send();
		
		}

		

	}

  if ($modoDebug==1) {
    $pdo->rollBack();
    Database::disconnect();
    die();
  } else {
    Database::disconnect();
    header("Location: itemsPresupuesto.php?id=".$id);
    exit;
  }

} else {

  $pdo = Database::connect();
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $data = [
    'id_empresa' => '', 'nro' => '', 'nro_revision' => 0, 'fecha' => date('Y-m-d'),
    'id_cuenta' => '', 'solicitante' => '', 'referencia' => '', 'descripcion' => '',
    'id_moneda' => '', 'monto' => '', 'adjudicado' => 0, 'observaciones' => '',
    'certificacion' => '', 'forma_pago' => '', 'plazo_entrega_dias' => '', 'validez_oferta_dias' => '',
    'id_usuario' => '', 'anulado' => 0, 'es_marco' => 0, 'id_linea_negocio' => ''
  ];

  if ($id !== null) {
    $sql = "SELECT id, nro, id_empresa, nro_revision, fecha, cliente_origen, id_cuenta, solicitante, referencia, descripcion, id_moneda, monto, adjudicado, observaciones, certificacion, forma_pago, plazo_entrega_dias, validez_oferta_dias, id_usuario, anulado, es_marco, id_linea_negocio FROM presupuestos WHERE id = ?";
    $q = $pdo->prepare($sql);
    $q->execute([$id]);
    $data = $q->fetch(PDO::FETCH_ASSOC);
    if (!$data) {
      Database::disconnect();
      header("Location: listarPresupuestos.php");
      exit;
    }
  } elseif ($sourceId !== null) {
    $sql = "SELECT id, nro, id_empresa, nro_revision, fecha, cliente_origen, id_cuenta, solicitante, referencia, descripcion, id_moneda, monto, adjudicado, observaciones, certificacion, forma_pago, plazo_entrega_dias, validez_oferta_dias, id_usuario, anulado, es_marco, id_linea_negocio FROM presupuestos WHERE id = ?";
    $q = $pdo->prepare($sql);
    $q->execute([$sourceId]);
    $dataOrigen = $q->fetch(PDO::FETCH_ASSOC);
    if (!$dataOrigen) {
      Database::disconnect();
      header("Location: listarPresupuestos.php");
      exit;
    }
    $data = $dataOrigen;
    $data['fecha'] = date('Y-m-d');
    $data['adjudicado'] = 0;
  }

    $empresas = obtenerEmpresasFiltro($pdo);
    $motivoEmpresa = '';
    $puedeEditar = true;
    $ayudaEmpresa = 'Se asignará el próximo número de la empresa elegida, con revisión 0.';
    if ($sourceId !== null) {
        $ayudaEmpresa = 'La copia tendrá un número nuevo en la empresa elegida y comenzará en revisión 0. El original se conserva.';
    }
    if (!$isCreate) {
        $puedeEditar = !(int)$data['anulado'] && (int)$data['nro_revision'] === ultimaRevisionPresupuesto($pdo, $data);
        $motivoEmpresa = motivoBloqueoEmpresa($pdo, $data);
        $ayudaEmpresa = 'Al cambiar de empresa, se conservan los ítems y se asigna el próximo número del destino. Si era el último del origen, podrá reutilizarse.';
        if ($motivoEmpresa !== '') {
            $ayudaEmpresa = $motivoEmpresa . ' Para otra empresa, usá Clonar.';
        }
        if (!$puedeEditar) {
            $ayudaEmpresa = 'Solo se puede modificar la última revisión vigente.';
        }
        if ($soloLectura) {
            $ayudaEmpresa = '';
        }
    }
    $empresaActual = (int)$data['id_empresa'];
    $clienteEditable = !$soloLectura && $puedeEditar;
    $clientes = clientesPresupuesto($pdo);
    $conservarAdjudicacion = !$isCreate && (int)$data['adjudicado'] === 1 && $data['id_cuenta'] === null;
    $empresasPorId = array_column($empresas, 'empresa', 'id');
    $empresaFija = $motivoEmpresa !== '' || !$puedeEditar || $soloLectura;
    Database::disconnect();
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
          $ubicacion = $isCreate
            ? ($sourceId !== null ? "Nuevo Presupuesto desde #" . $sourceId : "Nuevo Presupuesto")
            : ($soloLectura ? "Ver Presupuesto" : "Modificar Presupuesto");
          include_once("head_page.php")?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5><?=$ubicacion?></h5>
                  </div>
					          <form class="form theme-form" role="form" method="post" <?= $soloLectura ? 'onsubmit="return false;"' : '' ?> action="<?= $isCreate ? 'modificarPresupuesto.php' . ($sourceId !== null ? '?desde=' . rawurlencode((string) $sourceId) : '') : 'modificarPresupuesto.php?id=' . rawurlencode((string) $id) ?>">
                    <div class="card-body">
                <?php include 'avisoComercial.php'; ?>
                <div class="row">
                    <div class="col">
                        <div class="form-group row"><?php
                            if ($isCreate) { ?>
                                <input type="hidden" name="token_creacion" value="<?=escaparHtml($tokenCreacion)?>"><?php
                            } else { ?>
                                <input type="hidden" name="empresa_inicial" value="<?=$empresaActual?>"><?php
                            }
                            if ($empresaFija) { ?>
                                <span class="col-sm-3 col-form-label">Empresa</span><?php
                            } else { ?>
                                <label class="col-sm-3 col-form-label" for="id_empresa">Empresa(*)</label><?php
                            } ?>
                            <div class="col-sm-9"><?php
                                if ($empresaFija) { ?>
                                    <input type="hidden" name="id_empresa" value="<?=$empresaActual?>">
                                    <p class="form-control-plaintext mb-0"><?=escaparHtml($empresasPorId[$empresaActual] ?? '')?></p><?php
                                } else { ?>
                                    <select name="id_empresa" id="id_empresa" class="js-example-basic-single col-sm-12" autofocus required>
                                        <option value="">Seleccione...</option><?php
                                        foreach ($empresas as $empresa) { ?>
                                            <option value="<?=(int)$empresa['id']?>"<?php
                                            if ((int)$empresa['id'] === $empresaActual) { ?> selected<?php
                                            } ?>><?=escaparHtml($empresa['empresa'])?></option><?php
                                        } ?>
                                    </select><?php
                                }
                                if ($ayudaEmpresa !== '') { ?>
                                    <small class="form-text text-muted"><?=escaparHtml($ayudaEmpresa)?></small><?php
                                } ?>
                            </div>
                        </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Fecha(*)</label>
                            <div class="col-sm-9"><input name="fecha" type="date" onfocus="this.showPicker()" maxlength="99" class="form-control" required="required" value="<?=escaparHtml($data['fecha'] ?? '')?>"></div>
                          </div>
                          <hr><?php
                          include 'clientePresupuesto.php'; ?>
                          <hr>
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
                            <div class="col-sm-9"><input name="solicitante" type="text" maxlength="99" class="form-control" required="required" value="<?= htmlspecialchars((string) $data['solicitante'], ENT_QUOTES, 'UTF-8') ?>"></div>
                          </div>
                          <div class="form-group row">
                            <label class="col-sm-3 col-form-label">Referencia(*)</label>
                            <div class="col-sm-9"><input name="referencia" type="text" maxlength="199" class="form-control" required="required" value="<?= htmlspecialchars((string) $data['referencia'], ENT_QUOTES, 'UTF-8') ?>"></div>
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
                            <div class="col-sm-9"><textarea name="descripcion" class="form-control" required="required"><?= htmlspecialchars((string) $data['descripcion'], ENT_QUOTES, 'UTF-8') ?></textarea></div>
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
                            <div class="col-sm-9"><input name="monto" type="number" step="0.01" class="form-control" required="required" value="<?= htmlspecialchars((string) $data['monto'], ENT_QUOTES, 'UTF-8') ?>"></div>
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
                            <div class="col-sm-9"><textarea name="observaciones" class="form-control"><?= htmlspecialchars((string) $data['observaciones'], ENT_QUOTES, 'UTF-8') ?></textarea></div>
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
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-sm-9 offset-sm-3">
                        <?php if ($isCreate) { ?>
                            <button type="submit" class="btn btn-primary">Crear</button><?php
                        } else {
                            if (!$soloLectura && $puedeEditar) { ?>
                                <button type="submit" value="1" name="btn1" class="btn btn-primary">Modificar</button><?php
                            } ?>
                            <a class="btn btn-primary" target="_blank" href="imprimirPresupuesto.php?id=<?=(int)$id?>">Imprimir</a><?php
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
