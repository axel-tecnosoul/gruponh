<?php

/** Prepara los importes conservando el redondeo de IVA por alícuota de la factura. */
function calcularItemsBejerman(array $items, bool $sinIva, $ivaFactura, $otrosFactura, $totalFactura): array {
    if (!$items) {
        throw new RuntimeException('La factura no tiene ítems para exportar.');
    }
    foreach ([$ivaFactura, $otrosFactura, $totalFactura] as $importe) {
        if (!is_numeric($importe) || !is_finite((float)$importe)) {
            throw new RuntimeException('Los importes de la factura no son válidos.');
        }
    }
    $grupos = [];
    $resultado = [];
    $baseTotal = 0;
    foreach (array_values($items) as $indice => $item) {
        if (!isset($item['subtotal']) || !is_numeric($item['subtotal']) || !is_finite((float)$item['subtotal']) || (float)$item['subtotal'] < 0) {
            throw new RuntimeException('Un ítem no tiene un subtotal válido.');
        }
        $tasa = 0.0;
        if (!$sinIva) {
            if (!isset($item['tasa_iva']) || !is_numeric($item['tasa_iva']) || !is_finite((float)$item['tasa_iva']) || (float)$item['tasa_iva'] <= 0) {
                throw new RuntimeException('Un ítem no tiene una alícuota guardada y válida para exportar.');
            }
            $tasa = (float)$item['tasa_iva'];
        }
        if (strlen(number_format($tasa, 2, '.', '')) > 8) {
            throw new RuntimeException('La alícuota no cabe en el campo de exportación.');
        }
        $base = (int)round((float)$item['subtotal'] * 100);
        $importeExacto = $base * $tasa / 100;
        $ivaEntero = (int)floor($importeExacto + 0.0000001);
        $resultado[$indice] = ['subtotal_centavos' => $base, 'tasa' => $tasa, 'iva_centavos' => $ivaEntero];
        $clave = number_format($tasa, 2, '.', '');
        if (!isset($grupos[$clave])) {
            $grupos[$clave] = ['base' => 0, 'iva' => 0, 'indices' => []];
        }
        $grupos[$clave]['base'] += $base;
        $grupos[$clave]['iva'] += $ivaEntero;
        $grupos[$clave]['indices'][] = ['indice' => $indice, 'resto' => $importeExacto - $ivaEntero];
        $baseTotal += $base;
    }
    $ivaTotal = 0;
    foreach ($grupos as $tasa => $grupo) {
        $ivaGrupo = (int)round($grupo['base'] * (float)$tasa / 100);
        $diferencia = $ivaGrupo - $grupo['iva'];
        usort($grupo['indices'], static function (array $a, array $b): int {
            $orden = $b['resto'] <=> $a['resto'];
            if ($orden === 0) {
                return $a['indice'] <=> $b['indice'];
            }
            return $orden;
        });
        if ($diferencia < 0 || $diferencia > count($grupo['indices'])) {
            throw new RuntimeException('No se pudo distribuir el redondeo de IVA.');
        }
        for ($i = 0; $i < $diferencia; $i++) {
            $resultado[$grupo['indices'][$i]['indice']]['iva_centavos']++;
        }
        $ivaTotal += $ivaGrupo;
    }
    if ($ivaTotal !== (int)round((float)$ivaFactura * 100)) {
        throw new RuntimeException('El IVA de los ítems no coincide con el de la factura.');
    }
    $totalCalculado = $baseTotal + $ivaTotal + (int)round((float)$otrosFactura * 100);
    if ($totalCalculado !== (int)round((float)$totalFactura * 100)) {
        throw new RuntimeException('El total de los ítems y tributos no coincide con el total de la factura.');
    }
    return $resultado;
}
