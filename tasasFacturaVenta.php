<?php
require_once __DIR__ . '/alicuotasFactura.php';

function resolverTasasFacturaVenta(PDO $pdo, array $detalles, int $idFactura = 0, bool $sinIva = false): array {
    $consultarConcepto = $pdo->prepare('SELECT cc.id_alicuota_iva, ti.tasa FROM conceptos_contables cc LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva WHERE cc.id = ? FOR UPDATE');
    $consultarDetalle = $pdo->prepare('SELECT id_concepto_contable, tasa_iva FROM facturas_venta_detalle WHERE id = ? AND id_factura_venta = ?');
    $consultarAlicuota = $pdo->prepare('SELECT tasa FROM tipos_iva WHERE id = ?');
    $tasas = [];
    $asignaciones = [];
    foreach ($detalles as $detalle) {
        if (!is_array($detalle) || !is_scalar($detalle['id_concepto'] ?? null)) {
            throw new RuntimeException('Seleccione un concepto contable válido.');
        }
        $idConcepto = filter_var($detalle['id_concepto'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($idConcepto === false) {
            throw new RuntimeException('Seleccione un concepto contable válido.');
        }
        $consultarConcepto->execute([$idConcepto]);
        $concepto = $consultarConcepto->fetch(PDO::FETCH_ASSOC);
        if (!$concepto) {
            throw new RuntimeException('El concepto contable no existe.');
        }
        $tasaActual = null;
        if ($concepto['tasa'] !== null) {
            $tasaActual = (float)$concepto['tasa'];
        }
        $idAlicuota = $detalle['id_alicuota_pendiente'] ?? null;
        if ($idAlicuota !== null && $idAlicuota !== '') {
            $idAlicuota = filter_var($idAlicuota, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($idAlicuota === false) {
                throw new RuntimeException('Seleccione una alícuota válida.');
            }
            if ($tasaActual !== null && (int)$concepto['id_alicuota_iva'] !== $idAlicuota) {
                throw new RuntimeException('La alícuota del concepto cambió. Actualice la factura antes de continuar.');
            }
            $consultarAlicuota->execute([$idAlicuota]);
            $tasaPendiente = $consultarAlicuota->fetchColumn();
            if ($tasaPendiente === false || $tasaPendiente === null || (float)$tasaPendiente <= 0) {
                throw new RuntimeException(mensajeAlicuotaCeroPendiente());
            }
            if (isset($asignaciones[$idConcepto]) && $asignaciones[$idConcepto] !== $idAlicuota) {
                throw new RuntimeException('El concepto tiene alícuotas pendientes diferentes.');
            }
            $asignaciones[$idConcepto] = $idAlicuota;
            $tasaActual = (float)$tasaPendiente;
        }
        $tasa = $tasaActual;
        $idDetalle = $detalle['id'] ?? null;
        if ($idFactura > 0 && is_scalar($idDetalle) && filter_var($idDetalle, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            $consultarDetalle->execute([(int)$idDetalle, $idFactura]);
            $anterior = $consultarDetalle->fetch(PDO::FETCH_ASSOC);
            if (!$anterior || (int)$anterior['id_concepto_contable'] !== $idConcepto) {
                throw new RuntimeException('El ítem guardado no coincide con el concepto de la factura.');
            }
            if ($anterior['tasa_iva'] !== null) {
                $tasa = (float)$anterior['tasa_iva'];
            }
        }
        if (($detalle['usar_tasa_actual'] ?? false) === true) {
            $tasaElegida = $detalle['tasa_actual_elegida'] ?? null;
            if ($tasaActual === null || !is_numeric($tasaElegida) || (float)$tasaElegida !== $tasaActual) {
                throw new RuntimeException('La alícuota del concepto cambió. Actualice la factura antes de continuar.');
            }
            $tasa = $tasaActual;
        }
        if (!$sinIva && ($tasaActual === null || $tasa === null)) {
            throw new RuntimeException('El concepto contable no tiene una alícuota de IVA asignada.');
        }
        if (!$sinIva && $tasa <= 0) {
            throw new RuntimeException(mensajeAlicuotaCeroPendiente());
        }
        $tasas[] = $tasa;
    }
    return ['tasas' => $tasas, 'asignaciones' => $asignaciones];
}
