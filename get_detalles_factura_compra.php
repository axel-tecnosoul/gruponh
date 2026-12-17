<?php
ob_start();
require 'config.php';
require 'database.php';
require 'detalleFacturaCompra.php';

header('Content-Type: application/json; charset=UTF-8');
if (empty($_SESSION['user'])) {
    ob_end_clean();
    http_response_code(401);
    echo json_encode(['error' => 'Sesión no válida.']);
    exit;
}

$idFactura = filter_input(INPUT_POST, 'id_fc', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$idFactura) {
    ob_end_clean();
    http_response_code(400);
    echo json_encode(['error' => 'Factura inválida.']);
    exit;
}

try {
    $pdo = Database::connect();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $detalles = obtenerDetallesFacturaCompra($pdo, $idFactura);
    Database::disconnect();
    ob_end_clean();
    echo json_encode($detalles, JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    error_log('Error al obtener detalles de factura de compra: ' . $error->getMessage());
    ob_end_clean();
    http_response_code(500);
    echo json_encode(['error' => 'No se pudieron cargar los detalles de la factura.']);
}
