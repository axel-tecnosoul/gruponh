<?php

function mensajeAlicuotaCeroPendiente(): string {
    return 'No se puede generar la factura con una alícuota de IVA del 0%. Falta definir si el concepto es gravado al 0%, exento o no gravado/no alcanzado. Hasta confirmar ese tratamiento, su uso permanece bloqueado.';
}

function guardarAlicuotasPendientes(PDO $pdo, array $asignaciones, int $idUsuario): void {
    $actualizar = $pdo->prepare('UPDATE conceptos_contables SET id_alicuota_iva = ? WHERE id = ? AND (id_alicuota_iva IS NULL OR NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tipos_iva.id = conceptos_contables.id_alicuota_iva))');
    $consultar = $pdo->prepare('SELECT id_alicuota_iva FROM conceptos_contables WHERE id = ?');
    $log = $pdo->prepare('INSERT INTO logs(fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (NOW(), ?, ?, ?, ?)');
    foreach ($asignaciones as $idConcepto => $idAlicuota) {
        $actualizar->execute([$idAlicuota, $idConcepto]);
        if ($actualizar->rowCount() === 1) {
            $log->execute([$idUsuario, 'Asignación de IVA al concepto contable #' . $idConcepto, 'Conceptos Contables', '']);
        } else {
            $consultar->execute([$idConcepto]);
            if ((int)$consultar->fetchColumn() !== $idAlicuota) {
                throw new RuntimeException('La alícuota del concepto cambió. Actualice la factura antes de continuar.');
            }
        }
    }
}
