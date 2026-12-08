<?php
require_once __DIR__ . '/facturacionExportacion.php';

class ConexionRegimenSimulada extends PDO
{
    public array $regimen;
    public array $respaldo;
    public bool $transaccion = false;
    public int $actualizaciones = 0;

    public function __construct(array $regimen)
    {
        $this->regimen = $regimen;
    }

    public function inTransaction(): bool
    {
        return $this->transaccion;
    }

    public function beginTransaction(): bool
    {
        $this->respaldo = $this->regimen;
        $this->transaccion = true;
        return true;
    }

    public function rollBack(): bool
    {
        $this->regimen = $this->respaldo;
        $this->transaccion = false;
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'SELECT * FROM regimenes_facturacion')) {
            return new ConsultaFacturaSimulada([$this->regimen]);
        }
        if (str_contains($query, 'UPDATE regimenes_facturacion SET codigo_tributo_arca')) {
            return new class($this) extends PDOStatement {
                public function __construct(private ConexionRegimenSimulada $conexion)
                {
                }

                public function execute(?array $params = null): bool
                {
                    $this->conexion->regimen['codigo_tributo_arca'] = $params[0];
                    $this->conexion->actualizaciones++;
                    return true;
                }
            };
        }
        throw new RuntimeException('Consulta no prevista en la prueba de regímenes.');
    }
}

$regimen = [
    'id' => 10, 'regimen' => 'Percepción de prueba', 'codigo' => 'PERC', 'articulo' => '1',
    'clase_impuesto_bejerman' => 3, 'tipo_regimen_bejerman' => 2, 'computo_venta_bejerman' => 2,
    'habilitado_bejerman' => 1, 'anulado' => 0, 'codigo_tributo_arca' => null,
    'porcentaje' => 3, 'monto' => 0,
];
$conexion = new ConexionRegimenSimulada($regimen);
$huella = FacturacionARCA::huellaClasificacionRegimen($regimen);
rechazarExportacion(static function () use ($conexion, $huella) {
    FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, 2, $huella);
});
$conexion->beginTransaction();
foreach ([null, '', 0, 500, [], '2x'] as $codigoInvalido) {
    rechazarExportacion(static function () use ($conexion, $codigoInvalido, $huella) {
        FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, $codigoInvalido, $huella);
    });
}
rechazarExportacion(static function () use ($conexion) {
    FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, 2, 'clasificacion-anterior');
});
comprobarExportacion($conexion->actualizaciones === 0, 'Se guardó una equivalencia inválida.');
$resultado = FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, 2, $huella);
comprobarExportacion($resultado['codigo_tributo_arca'] === 2 && $conexion->regimen['porcentaje'] === 3, 'La equivalencia no se guardó o modificó datos importados.');
FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, null, null);
comprobarExportacion($conexion->actualizaciones === 1, 'Una equivalencia conocida volvió a pedirse o guardarse.');
rechazarExportacion(static function () use ($conexion, $huella) {
    FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, 99, $huella);
});
$conexion->rollBack();
comprobarExportacion($conexion->regimen['codigo_tributo_arca'] === null, 'Un fallo de factura dejó persistida su equivalencia.');
$confirmado = array_replace($regimen, ['codigo_tributo_arca' => 2]);
foreach ([[], ['porcentaje' => 5], ['monto' => 100], ['regimen' => 'Descripción actualizada'], ['habilitado_bejerman' => 0], ['anulado' => 1]] as $cambio) {
    comprobarExportacion(FacturacionARCA::tratamientoRegimenTrasImportacion($confirmado, array_replace($regimen, $cambio)) === 2, 'La importación perdió una equivalencia sin cambiar la clasificación.');
}
foreach (['clase_impuesto_bejerman', 'tipo_regimen_bejerman', 'computo_venta_bejerman'] as $campo) {
    comprobarExportacion(FacturacionARCA::tratamientoRegimenTrasImportacion($confirmado, array_replace($regimen, [$campo => 4])) === null, 'Un cambio de clasificación no exigió revisión.');
}
$conexion->regimen['habilitado_bejerman'] = 0;
$conexion->beginTransaction();
rechazarExportacion(static function () use ($conexion, $huella) {
    FacturacionARCA::configurarRegimenDesdeFactura($conexion, 10, 2, $huella);
});
$conexion->rollBack();
comprobarExportacion(FacturacionARCA::datosFormularioRegimenes([$regimen])[10]['codigo'] === null, 'La sugerencia de formulario se presentó como una equivalencia confirmada.');
echo "OK: equivalencia al usar el régimen, reutilización, importaciones, formularios antiguos y rollback. Sin SQL real ni ARCA.\n";
