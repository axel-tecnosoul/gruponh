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
    $idRegistro = $_POST['id'] ?? null;
    $idFactura = FacturacionARCA::facturaDesdeRegistro($pdo, 'facturas_venta_detalle', $idRegistro);
    FacturacionARCA::prepararEdicionFacturaVenta($pdo, $idFactura);
    $consulta = $pdo->prepare('DELETE FROM facturas_venta_detalle_x_certificados_avance WHERE id_factura_venta_detalle = ?');
    $consulta->execute([$idRegistro]);
    $consulta = $pdo->prepare('DELETE FROM facturas_venta_detalle WHERE id = ? AND id_factura_venta = ?');
    $consulta->execute([(int)$idRegistro, $idFactura]);
    FacturacionARCA::recalcularFacturaVenta($pdo, $idFactura);
    $consulta = $pdo->prepare("INSERT INTO logs (fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, ?, 'Facturas de Venta', '')");
    $consulta->execute([$_SESSION['user']['id'], 'Eliminacion de registro de factura de venta #' . $idFactura]);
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
header('Location: nuevaFacturaVenta.php?id=' . $idFactura, true, 303);
exit;
