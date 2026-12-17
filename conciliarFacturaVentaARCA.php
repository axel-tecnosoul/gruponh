<?php
require_once __DIR__ . '/config.php';

if (empty($_SESSION['user']['id'])) {
    header('Location: index.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Método no permitido.');
}
if (!tienePermiso(337) && !tienePermiso(339)) {
    http_response_code(403);
    exit('No tiene permiso para conciliar facturas de venta.');
}
if (empty($_SESSION['csrf_factura_arca'])
    || !is_string($_POST['csrf_token'] ?? null)
    || !hash_equals($_SESSION['csrf_factura_arca'], $_POST['csrf_token'])) {
    http_response_code(403);
    exit('La sesión de conciliación expiró. Vuelva a abrir la factura e intente nuevamente.');
}

require_once __DIR__ . '/FacturacionARCA.php';

$idFactura = filter_input(INPUT_POST, 'id_factura', FILTER_VALIDATE_INT);
if (!$idFactura || $idFactura < 1) {
    http_response_code(400);
    exit('Factura inválida.');
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
unset($_SESSION['recuperacion_arca'][$idFactura]);
try {
    $reenviar = defined('REINTENTAR_FACTURA_ARCA') && REINTENTAR_FACTURA_ARCA;
    $decision = [];
    if ($reenviar && (isset($_POST['acciones']) || isset($_POST['huella']))) {
        $decision = ['huella' => $_POST['huella'] ?? null, 'acciones' => $_POST['acciones'] ?? null];
    }
    $result = FacturacionARCA::conciliar($pdo, $idFactura, (int)$_SESSION['user']['id'], $reenviar, $decision);
    $_SESSION['recuperacion_arca'][$idFactura] = [
        'accion' => $result['accion'] ?? '',
        'revision' => $result['revision'] ?? null,
    ];
    $tipoMensaje = 'warning';
    if ($result['estado'] === 'autorizado') {
        $tipoMensaje = 'success';
    }
    $_SESSION['factura_arca_mensaje'] = [
        'tipo' => $tipoMensaje,
        'texto' => $result['mensaje'],
    ];
} catch (Throwable $e) {
    $_SESSION['factura_arca_mensaje'] = ['tipo' => 'danger', 'texto' => $e->getMessage()];
} finally {
    Database::disconnect();
}

if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
    $aviso = $_SESSION['factura_arca_mensaje'];
    $estado = $result['estado'] ?? '';
    $recargar = in_array($estado, ['autorizado', 'descartado', 'rechazado'], true);
    if (!$recargar) {
        unset($_SESSION['factura_arca_mensaje']);
    }
    $revision = $result['revision'] ?? null;
    $html = '';
    if ($revision) {
        $id = $idFactura;
        $puedeRecuperar = true;
        ob_start();
        include __DIR__ . '/compararIntentosFacturaVenta.php';
        $html = ob_get_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['mensaje' => $aviso['texto'], 'tipo' => $aviso['tipo'], 'recargar' => $recargar,
        'accion' => $result['accion'] ?? '', 'comparacion' => $html], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
header('Location: verFacturaVenta.php?id=' . $idFactura, true, 303);
exit;
