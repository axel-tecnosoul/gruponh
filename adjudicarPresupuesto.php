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

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$token = $_SESSION['token_adjudicar_presupuesto'] ?? '';
if (!tienePermiso(269) || !$id || $id < 1 || $token === '' ||
    !is_string($_POST['csrf_token'] ?? null) || !hash_equals($token, $_POST['csrf_token']) ||
    !in_array($_POST['adjudicado'] ?? null, ['0', '1'], true)) {
    http_response_code(403);
    exit('Volvé al listado y confirmá la operación sobre el presupuesto.');
}

$adjudicar = (int)$_POST['adjudicado'];
$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
try {
    $pdo->beginTransaction();
    $consulta = $pdo->prepare('SELECT id_cuenta, adjudicado FROM presupuestos WHERE id = ? AND anulado = 0 FOR UPDATE');
    $consulta->execute([$id]);
    $presupuesto = $consulta->fetch(PDO::FETCH_ASSOC);
    if (!$presupuesto) {
        throw new DomainException('El presupuesto ya no está disponible.');
    }
    if ((int)$presupuesto['adjudicado'] === $adjudicar) {
        throw new DomainException('La adjudicación ya cambió. Revisá el estado actual del presupuesto.');
    }

    $detalle = 'Desadjudicación de presupuesto';
    if ($adjudicar === 1) {
        validarCuentaPresupuesto($pdo, (int)$presupuesto['id_cuenta']);
        $detalle = 'Adjudicación de presupuesto';
    }
    $actualizar = $pdo->prepare('UPDATE presupuestos SET adjudicado = ? WHERE id = ?');
    $actualizar->execute([$adjudicar, $id]);
    $log = $pdo->prepare("INSERT INTO logs(fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, ?, 'Presupuestos', ?)");
    $log->execute([$_SESSION['user']['id'], $detalle, 'verPresupuesto.php?id=' . $id]);
    $pdo->commit();
} catch (Throwable $error) {
    volverConErrorComercial($pdo, $error, 'listarPresupuestos.php');
}

if ($adjudicar === 1) {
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

    $sql = "INSERT INTO `anuncios_dashboard`(`fecha`, `titulo`, `resumen`, `descripcion`, `id_relevancia`, `muestra_calendario`) VALUES (now(),'Módulo Comercial - Adjudicación de Presupuesto Nro $id de NHNET','','',1,1)";
    $q = $pdo->prepare($sql);
    $q->execute();
    $idAnuncio = $pdo->lastInsertId();

    $sql = " select t.id_usuario,u.email from usuarios_tipos_notificacion t inner join usuarios u on u.id = t.id_usuario where t.id_tipo_notificacion=1";
    foreach ($pdo->query($sql) as $row) {

        $sql = "SELECT id FROM `cuentas` WHERE id_usuario = ? ";
        $q = $pdo->prepare($sql);
        $q->execute([$row[0]]);
        $data = $q->fetch(PDO::FETCH_ASSOC);
        if (!empty($data)) {
            $idCuenta = $data['id'];
            $sql = "INSERT INTO `anuncios_dashboard_cuentas`(`id_cuenta_destino`,`id_anuncio`) VALUES (?,?)";
            $q = $pdo->prepare($sql);
            $q->execute([$idCuenta,$idAnuncio]);
        }

        $sql = "INSERT INTO `notificaciones`(`id_tipo_notificacion`, `id_usuario`, `fecha_hora`, `leida`,detalle,id_entidad) VALUES (1,?,now(),0,?,?)";
        $q = $pdo->prepare($sql);
        $q->execute([$row[0],'ID Presupuesto: #'.$id,$id]);

        $address = $row[1];

        $titulo = "ERP Notificaciones - Módulo Comercial - Adjudicación de Presupuesto Nro $id de NHNET";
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

Database::disconnect();
header('Location: listarPresupuestos.php');
exit;
