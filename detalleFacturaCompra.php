<?php
function obtenerDetallesFacturaCompra(PDO $pdo, int $idFactura): array {
    $consulta = $pdo->prepare("SELECT d.*, cc.descripcion AS concepto_text, m.moneda AS moneda_text
        FROM facturas_compra_detalle d
        INNER JOIN conceptos_contables cc ON cc.id = d.id_concepto_contable
        INNER JOIN facturas_compra fc ON fc.id = d.id_factura_compra
        INNER JOIN monedas m ON m.id = fc.id_moneda
        WHERE d.id_factura_compra = ? ORDER BY d.id");
    $consulta->execute([$idFactura]);
    $detalles = $consulta->fetchAll(PDO::FETCH_ASSOC);

    $consultaImputaciones = $pdo->prepare("SELECT fcdx.id_factura_compra_detalle, fcdx.cantidad, fcdx.precio,
        m.concepto AS concepto_text, c.nro_oc
        FROM facturas_compra_detalle_x_compras_detalle fcdx
        INNER JOIN facturas_compra_detalle d ON d.id = fcdx.id_factura_compra_detalle
        INNER JOIN compras_detalle cd ON cd.id = fcdx.id_compra_detalle
        INNER JOIN materiales m ON m.id = cd.id_material
        INNER JOIN compras c ON c.id = cd.id_compra
        WHERE d.id_factura_compra = ? ORDER BY fcdx.id_factura_compra_detalle, cd.id");
    $consultaImputaciones->execute([$idFactura]);
    $imputaciones = [];
    foreach ($consultaImputaciones->fetchAll(PDO::FETCH_ASSOC) as $imputacion) {
        $imputaciones[(int)$imputacion['id_factura_compra_detalle']][] = $imputacion;
    }
    foreach ($detalles as &$detalle) {
        $detalle['imputaciones_data'] = $imputaciones[(int)$detalle['id']] ?? [];
    }
    unset($detalle);

    return $detalles;
}
