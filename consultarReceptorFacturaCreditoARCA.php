<?php
require_once __DIR__ . '/config.php';
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'La sesión expiró.']);
    exit;
}
require_once __DIR__ . '/permisos.php';
require_once __DIR__ . '/FacturacionARCA.php';

try {
    $token = $_POST['csrf_token'] ?? null;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token)
        || empty($_SESSION['csrf_factura_arca']) || !hash_equals($_SESSION['csrf_factura_arca'], $token)) {
        http_response_code(403);
        throw new RuntimeException('La sesión del formulario venció. Actualice la página.');
    }
    if (!tienePermiso(337) && !tienePermiso(339)) {
        http_response_code(403);
        throw new RuntimeException('No tiene permiso para consultar facturas de venta.');
    }
    $idEmpresa = filter_input(INPUT_POST, 'id_empresa', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $idCliente = filter_input(INPUT_POST, 'id_cliente', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $punto = filter_input(INPUT_POST, 'punto_venta', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99998]]);
    $fecha = $_POST['fecha_emision'] ?? null;
    if (!$idEmpresa || !$idCliente || !$punto || !is_string($fecha)) {
        http_response_code(400);
        throw new RuntimeException('Seleccione empresa, cliente y fecha de emisión.');
    }
    session_write_close();
    $pdo = Database::connect();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $resultado = FacturacionARCA::consultarReceptorFce($pdo, $idEmpresa, $idCliente, $fecha, $punto);
    echo json_encode(['ok' => true, 'resultado' => $resultado], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('Consulta WSFECRED: ' . $error->getMessage());
    if (http_response_code() < 400) {
        http_response_code(500);
    }
    echo json_encode(['ok' => false, 'error' => 'No se pudo consultar WSFECRED. Revise los CUIT, la conexión y la habilitación del servicio; puede continuar y volver a intentarlo.'], JSON_UNESCAPED_UNICODE);
} finally {
    if (isset($pdo)) {
        Database::disconnect();
    }
}
