<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/FacturacionARCA.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Metodo no permitido.');
}
$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
try {
    $idFactura = $_POST['idPosicion'] ?? null;
    FacturacionARCA::prepararEdicionFacturaVenta($pdo, $idFactura);
    $estado = $_POST['idEstado'] ?? null;
    if (!is_scalar($estado) || !in_array((string)$estado, ['1', '2'], true)) {
        throw new RuntimeException('La emision definitiva debe realizarse desde el formulario de factura.');
    }
    $consulta = $pdo->prepare('UPDATE facturas_venta SET id_estado = ? WHERE id = ?');
    $consulta->execute([(int)$estado, (int)$idFactura]);
    $consulta = $pdo->prepare("INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, ?, 'Facturas de Venta', '')");
    $consulta->execute([$_SESSION['user']['id'], 'Modificacion de estado de factura de venta #' . (int)$idFactura]);
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(403);
    exit(escaparHtml($error->getMessage()));
} finally {
    Database::disconnect();
}
