<?php

function camposEditablesNotaVenta(): array
{
    return [
        'emisor' => [
            'razon_social' => 'Emisor: razón social',
            'domicilio' => 'Emisor: domicilio',
            'email' => 'Emisor: correo electrónico',
            'ingresos_brutos' => 'Emisor: ingresos brutos',
            'fecha_inicio_actividades' => 'Emisor: inicio de actividades',
            'condicion_iva' => 'Emisor: condición de IVA',
            'modalidad_factura_a' => 'Emisor: modalidad de factura A',
            'cbu' => 'Emisor: CBU',
        ],
        'receptor' => [
            'razon_social' => 'Cliente: razón social',
            'domicilio' => 'Cliente: domicilio',
            'email' => 'Cliente: correo electrónico',
            'condicion_iva' => 'Cliente: condición de IVA',
        ],
    ];
}

function variantesDatosNotaVenta(array $comprobantes): array
{
    $variantes = [];
    foreach (camposEditablesNotaVenta() as $parte => $campos) {
        foreach ($campos as $campo => $etiqueta) {
            $valores = [];
            foreach ($comprobantes as $comprobante) {
                if (!is_array($comprobante) || !isset($comprobante[$parte]) || !is_array($comprobante[$parte])) {
                    throw new RuntimeException('Los datos fiscales de una factura asociada no son válidos.');
                }
                $valor = $comprobante[$parte][$campo] ?? '';
                if (!is_scalar($valor) && $valor !== null) {
                    throw new RuntimeException('Los datos fiscales de una factura asociada no son válidos.');
                }
                $valor = (string)$valor;
                if (!in_array($valor, $valores, true)) {
                    $valores[] = $valor;
                }
            }
            if (count($valores) > 1) {
                $variantes[$parte][$campo] = $valores;
            }
        }
    }
    return $variantes;
}

function resolverDatosNotaVenta(array $comprobantes, $datos): array
{
    if (!is_array($datos)) {
        throw new RuntimeException('Los datos elegidos para la nota no son válidos.');
    }
    $variantes = variantesDatosNotaVenta($comprobantes);
    $camposPermitidos = camposEditablesNotaVenta();
    $elegidos = [];
    foreach ($datos as $parte => $campos) {
        if (!is_string($parte) || !is_array($campos) || !isset($camposPermitidos[$parte])) {
            throw new RuntimeException('Los datos elegidos para la nota no son válidos.');
        }
        foreach ($campos as $campo => $valor) {
            if (!is_string($campo) || !is_string($valor) || !isset($variantes[$parte][$campo])) {
                throw new RuntimeException('Solo se pueden modificar datos que difieren entre las facturas seleccionadas.');
            }
            $elegidos[$parte][$campo] = trim($valor);
        }
    }
    return $elegidos;
}
