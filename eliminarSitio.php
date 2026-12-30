<?php
require 'config.php';
require 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$token = $_SESSION['token_eliminar_sitio'] ?? '';
if (empty($_SESSION['user']['id']) || !tienePermiso(275) || !$id || $id < 1 ||
    $token === '' || !is_string($_POST['csrf_token'] ?? null) || !hash_equals($token, $_POST['csrf_token'])) {
    http_response_code(403);
    exit('Volvé al listado y confirmá la eliminación de un sitio autorizado.');
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
try {
    $pdo->beginTransaction();
    $sitio = sitioBloqueado($pdo, $id);
    validarEliminacionSitio($pdo, $sitio);
    $baja = $pdo->prepare('DELETE FROM sitios WHERE id = ?');
    $baja->execute([$id]);
    $detalle = sprintf('Eliminación de sitio %d-%d, empresa %d, ID %d', $sitio['nro_sitio'], $sitio['nro_subsitio'], $sitio['id_empresa'], $id);
    $log = $pdo->prepare("INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, ?, 'Sitios', 'listarSitios.php')");
    $log->execute([$_SESSION['user']['id'], $detalle]);
    $pdo->commit();
    $_SESSION['aviso_sitio'] = 'Sitio eliminado.';
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error_sitio'] = mensajeErrorComercial($error);
    if ($error instanceof PDOException && (int)($error->errorInfo[1] ?? 0) === 1451) {
        $_SESSION['error_sitio'] = 'No se eliminó el sitio porque hay registros vinculados.';
    }
}
Database::disconnect();
header('Location: listarSitios.php?volver=1');
exit;
