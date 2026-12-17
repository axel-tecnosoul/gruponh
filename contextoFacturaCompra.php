<?php

function validarPuntoVentaCompra($valor): int {
    if (!is_string($valor) && !is_int($valor)) {
        throw new RuntimeException('Ingrese un punto de venta válido.');
    }
    $texto = (string)$valor;
    if (!preg_match('/^[0-9]{1,5}$/D', $texto)) {
        throw new RuntimeException('Ingrese un punto de venta válido.');
    }
    $punto = (int)$texto;
    if ($punto < 1 || $punto > 99998) {
        throw new RuntimeException('Ingrese un punto de venta válido.');
    }
    return $punto;
}

function firmaContextoFacturaCompra(array $ordenes, int $idFactura, int $empresa, int $proveedor, int $moneda, string $secreto): string {
    sort($ordenes, SORT_NUMERIC);
    $datos = [$ordenes, $idFactura, $empresa, $proveedor, $moneda];
    return hash_hmac('sha256', json_encode($datos, JSON_THROW_ON_ERROR), $secreto);
}
