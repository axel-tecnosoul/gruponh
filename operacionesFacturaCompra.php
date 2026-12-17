<?php
require 'config.php';
require 'database.php';
require_once 'calculoFacturaCompra.php';

header('Content-Type: application/json; charset=utf-8');

try {
    if (empty($_SESSION['user']['id']) || (!tienePermiso(336) && !tienePermiso(338))) {
        throw new RuntimeException('No tiene permiso para operar con facturas de compra.');
    }
    $datos = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($datos) || !is_string($datos['token'] ?? null) || !isset($_SESSION['csrf_factura_compra']) || !hash_equals($_SESSION['csrf_factura_compra'], $datos['token'])) {
        throw new RuntimeException('La sesión del formulario venció.');
    }
    $pdo = Database::connect();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (($datos['accion'] ?? '') === 'calcular') {
        if (!is_array($datos['detalles'] ?? null) || !is_array($datos['retenciones'] ?? null)) {
            throw new RuntimeException('Los datos de la factura no son válidos.');
        }
        $idFactura = filter_var($datos['id_factura'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($idFactura === false) {
            throw new RuntimeException('La factura no es válida.');
        }
        echo json_encode(calcularFacturaCompra($pdo, $datos['detalles'], $datos['retenciones'], $idFactura));
    } else {
        throw new RuntimeException('Operación desconocida.');
    }
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
}
