<?php
require_once __DIR__ . '/alicuotasFactura.php';

function calcularFacturaCompra(PDO $pdo, array $detalles, array $retenciones, int $idFactura = 0, bool $bloquearConceptos = false): array {
    $sqlConcepto = 'SELECT cc.id_alicuota_iva, ti.tasa FROM conceptos_contables cc LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva WHERE cc.id = ?';
    if ($bloquearConceptos) {
        $sqlConcepto .= ' FOR UPDATE';
    }
    $consultaConcepto = $pdo->prepare($sqlConcepto);
    $consultaAlicuota = $pdo->prepare('SELECT tasa FROM tipos_iva WHERE id = ?');
    $consultaDetalle = $pdo->prepare('SELECT id_concepto_contable, tasa_iva FROM facturas_compra_detalle WHERE id = ? AND id_factura_compra = ?');
    $base = 0;
    $iva = 0;
    $tasas = [];
    $tasasDetalle = [];
    $importesDetalle = [];
    $asignaciones = [];

    foreach ($detalles as $detalle) {
        if (!is_array($detalle) || !isset($detalle['id_concepto']) || !is_scalar($detalle['id_concepto'])) {
            throw new RuntimeException('Seleccione un concepto contable válido.');
        }
        $idConcepto = filter_var($detalle['id_concepto'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($idConcepto === false) {
            throw new RuntimeException('Seleccione un concepto contable válido.');
        }
        $consultaConcepto->execute([$idConcepto]);
        $concepto = $consultaConcepto->fetch(PDO::FETCH_ASSOC);
        if (!$concepto) {
            throw new RuntimeException('El concepto contable no existe.');
        }
        $tasaActual = null;
        if ($concepto['tasa'] !== null) {
            $tasaActual = (float)$concepto['tasa'];
        }
        $idAlicuotaPendiente = $detalle['id_alicuota_pendiente'] ?? null;
        if ($idAlicuotaPendiente !== null && $idAlicuotaPendiente !== '') {
            $idAlicuotaPendiente = filter_var($idAlicuotaPendiente, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($idAlicuotaPendiente === false) {
                throw new RuntimeException('Seleccione una alícuota válida.');
            }
            if ($tasaActual !== null && (int)$concepto['id_alicuota_iva'] !== $idAlicuotaPendiente) {
                throw new RuntimeException('La alícuota del concepto cambió. Actualice la factura antes de continuar.');
            }
            $consultaAlicuota->execute([$idAlicuotaPendiente]);
            $tasaPendiente = $consultaAlicuota->fetchColumn();
            if ($tasaPendiente === false || $tasaPendiente === null || (float)$tasaPendiente <= 0) {
                throw new RuntimeException('No se admite IVA 0% hasta definir su clasificación fiscal.');
            }
            if (isset($asignaciones[$idConcepto]) && $asignaciones[$idConcepto] !== $idAlicuotaPendiente) {
                throw new RuntimeException('El concepto tiene alícuotas pendientes diferentes.');
            }
            $asignaciones[$idConcepto] = $idAlicuotaPendiente;
            $tasaActual = (float)$tasaPendiente;
        }
        $tasa = null;
        $idDetalle = $detalle['id'] ?? null;
        if ($idFactura > 0 && is_scalar($idDetalle) && filter_var($idDetalle, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            $consultaDetalle->execute([(int)$idDetalle, $idFactura]);
            $anterior = $consultaDetalle->fetch(PDO::FETCH_ASSOC);
            if (!$anterior || (int)$anterior['id_concepto_contable'] !== $idConcepto) {
                throw new RuntimeException('El ítem guardado no coincide con el concepto de la factura.');
            }
            if ($anterior['tasa_iva'] !== null) {
                $tasa = (float)$anterior['tasa_iva'];
            }
        }
        $usarTasaActual = ($detalle['usar_tasa_actual'] ?? false) === true;
        if ($usarTasaActual) {
            $tasaElegida = $detalle['tasa_actual_elegida'] ?? null;
            if ($tasaActual === null || !is_numeric($tasaElegida) || (float)$tasaElegida !== $tasaActual) {
                throw new RuntimeException('La alícuota del concepto cambió. Actualice la factura antes de continuar.');
            }
            $tasa = $tasaActual;
        } elseif ($tasa === null) {
            $tasa = $tasaActual;
        }
        if ($tasa === null) {
            throw new RuntimeException('El concepto contable no tiene una alícuota de IVA asignada.');
        }
        if ($tasa <= 0) {
            throw new RuntimeException('No se puede cargar IVA 0% hasta definir si el concepto es gravado al 0%, exento o no gravado.');
        }
        $tasasDetalle[] = $tasa;
        $descuento = $detalle['porcentaje_descuento'] ?? 0;
        if (!is_numeric($descuento) || !is_finite((float)$descuento) || (float)$descuento < 0 || (float)$descuento > 100) {
            throw new RuntimeException('Ingrese un descuento válido.');
        }
        $imputaciones = $detalle['imputaciones_data'] ?? [];
        if (!is_array($imputaciones)) {
            throw new RuntimeException('Las imputaciones no son válidas.');
        }
        if (!$imputaciones) {
            $imputaciones = [$detalle];
        }
        $importe = 0;
        $cantidad = 0;
        foreach ($imputaciones as $imputacion) {
            if (!is_array($imputacion) || !isset($imputacion['cantidad'], $imputacion['precio']) || !is_numeric($imputacion['cantidad']) || !is_numeric($imputacion['precio']) || !is_finite((float)$imputacion['cantidad']) || !is_finite((float)$imputacion['precio']) || (float)$imputacion['cantidad'] < 0 || (float)$imputacion['precio'] < 0) {
                throw new RuntimeException('Ingrese cantidades y precios válidos.');
            }
            $importe += (float)$imputacion['cantidad'] * (float)$imputacion['precio'];
            $cantidad += (float)$imputacion['cantidad'];
        }
        $importe = round($importe * (1 - (float)$descuento / 100), 2);
        $importesDetalle[] = ['cantidad' => $cantidad, 'subtotal' => $importe];
        $base += $importe;
        $claveTasa = (string)$tasa;
        $tasas[$claveTasa] = ($tasas[$claveTasa] ?? 0) + $importe;
    }
    foreach ($tasas as $tasa => $baseTasa) {
        $iva += round($baseTasa * (float)$tasa / 100, 2);
    }
    $otros = 0;
    $consultaRegimen = $pdo->prepare('SELECT signo_cpr FROM regimenes_facturacion WHERE id = ?');
    foreach ($retenciones as $retencion) {
        if (!is_array($retencion) || !isset($retencion['monto'], $retencion['id_regimen']) || !is_numeric($retencion['monto']) || !is_finite((float)$retencion['monto']) || !is_scalar($retencion['id_regimen'])) {
            throw new RuntimeException('El importe de la retención no es válido.');
        }
        $consultaRegimen->execute([(int)$retencion['id_regimen']]);
        $signo = $consultaRegimen->fetchColumn();
        if ($signo === false) {
            throw new RuntimeException('Seleccione un régimen válido.');
        }
        $monto = abs((float)$retencion['monto']);
        if ((int)$signo === 2) {
            $monto = -$monto;
        }
        $otros += $monto;
    }
    $otros = round($otros, 2);
    return ['subtotal_gravado' => round($base, 2), 'subtotal_no_gravado' => 0, 'iva' => round($iva, 2), 'otros' => $otros, 'total' => round($base + $iva + $otros, 2), 'tasas' => $tasasDetalle, 'detalles' => $importesDetalle, 'asignaciones' => $asignaciones];
}

