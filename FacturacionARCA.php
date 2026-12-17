<?php

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/funciones.php';
require_once __DIR__ . '/alicuotasFactura.php';
require_once __DIR__ . '/FacturacionExportacionARCA.php';
require_once __DIR__ . '/datosNotaVenta.php';

require_once __DIR__ . '/recuperacionFacturaARCA.php';

final class FacturacionARCA
{
    use RecuperacionFacturaARCA;

    private const SDK_DIR = __DIR__ . '/vendor/afip';
    private const CONDICIONES_IVA_LOCALES = [1 => 1, 3 => 5, 5 => 4, 6 => 6, 7 => 7];
    private const FAMILIAS_COMPROBANTE = [
        1 => ['letra' => 'A', 'debito' => 2, 'credito' => 3, 'nombre' => 'A'],
        6 => ['letra' => 'B', 'debito' => 7, 'credito' => 8, 'nombre' => 'B'],
        11 => ['letra' => 'C', 'debito' => 12, 'credito' => 13, 'nombre' => 'C'],
        19 => ['letra' => 'E', 'debito' => 20, 'credito' => 21, 'nombre' => 'E'],
        51 => ['letra' => 'A', 'debito' => 52, 'credito' => 53, 'nombre' => 'A con leyenda Operación sujeta a retención'],
        201 => ['letra' => 'A', 'debito' => 202, 'credito' => 203, 'nombre' => 'de Crédito Electrónica MiPyME A'],
        206 => ['letra' => 'B', 'debito' => 207, 'credito' => 208, 'nombre' => 'de Crédito Electrónica MiPyME B'],
        211 => ['letra' => 'C', 'debito' => 212, 'credito' => 213, 'nombre' => 'de Crédito Electrónica MiPyME C'],
    ];
    private const ALIQUOT_CODES = [
        [0.0, 3],
        [2.5, 9],
        [5.0, 8],
        [10.5, 4],
        [21.0, 5],
        [27.0, 6],
    ];

    public static function habilitada(): bool
    {
        return obtenerVariableEntorno('FACTURACION_ARCA_HABILITADA') === '1';
    }

    public static function condicionFacturaAutorizadaSQL(string $alias): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias)) {
            throw new InvalidArgumentException('El alias de factura no es válido.');
        }
        $ambiente = self::homologacion();
        return "EXISTS (SELECT 1 FROM comprobantes_arca ca_autorizado
            WHERE ca_autorizado.id_factura_venta = $alias.id
              AND ca_autorizado.estado = 'autorizado'
              AND ca_autorizado.homologacion = $ambiente)";
    }

    public static function mensajeErrorAccesoArca(Throwable $error): string
    {
        $detalle = $error->getMessage();
        if (stripos($detalle, 'alreadyAuthenticated') !== false || stripos($detalle, 'ya posee un TA') !== false) {
            $espera = 'unos minutos';
            if (self::homologacion() === 1) {
                $espera = 'aproximadamente 10 minutos';
            } else {
                $espera = 'aproximadamente 2 minutos';
            }
            return 'ARCA informa que el certificado ya tiene una autorización vigente, pero no se pudo reutilizar para verificar el acceso. '
                . 'Puede guardar la factura temporalmente; la emisión permanece bloqueada. Espere ' . $espera
                . ' y pulse «Volver a verificar». Si el problema persiste, contacte al soporte.';
        }
        return $detalle . ' Puede guardar la factura temporalmente. Revise el dato o la autorización indicados y vuelva a verificar el acceso. '
            . 'Si el problema persiste, informe este mensaje al soporte.';
    }

    public static function tratamientosTributoArca(): array
    {
        return [
            0 => 'No integra los tributos de la factura',
            1 => 'Impuesto nacional',
            2 => 'Impuesto provincial',
            3 => 'Impuesto municipal',
            4 => 'Impuesto interno',
            13 => 'Percepción de IVA a sujeto no categorizado',
            99 => 'Otro tributo',
        ];
    }

    public static function datosBejermanRegimen(array $regimen): array
    {
        $campos = [
            'clase_impuesto_bejerman' => ['Clase de impuesto', [1 => 'IVA', 2 => 'Ganancias', 3 => 'Ingresos Brutos', 4 => 'Municipales', 5 => 'Otros']],
            'tipo_regimen_bejerman' => ['Tipo de régimen', [1 => 'Retención', 2 => 'Percepción']],
            'computo_venta_bejerman' => ['Cómputo en ventas', [1 => 'A favor del contribuyente', 2 => 'A favor del fisco']],
            'habilitado_bejerman' => ['Habilitado en Bejerman', [0 => 'No', 1 => 'Sí']],
            'signo_cpr' => ['Signo en compras', [1 => 'Suma', 2 => 'Resta']],
            'signo_vta' => ['Signo en ventas', [1 => 'Suma', 2 => 'Resta']],
        ];
        $datos = [];
        foreach ($campos as $campo => [$etiqueta, $opciones]) {
            $descripcion = 'Sin importar';
            if (isset($regimen[$campo])) {
                $codigo = (int)$regimen[$campo];
                $descripcion = $opciones[$codigo] ?? 'Sin interpretar';
            }
            $datos[$etiqueta] = $descripcion;
        }
        return $datos;
    }

    public static function sugerirTratamientoTributoArca(array $regimen): ?int
    {
        // La equivalencia orienta la revisión; solo el usuario confirma el tratamiento.
        if (!isset($regimen['tipo_regimen_bejerman'])) {
            return null;
        }
        $tipo = (int)$regimen['tipo_regimen_bejerman'];
        if ($tipo === 1) {
            return 0;
        }
        if ($tipo !== 2 || !isset($regimen['computo_venta_bejerman'])) {
            return null;
        }
        $computo = (int)$regimen['computo_venta_bejerman'];
        if ($computo === 1) {
            return 0;
        }
        if ($computo !== 2) {
            return null;
        }
        $equivalencias = [1 => 1, 2 => 1, 3 => 2, 4 => 3];
        return $equivalencias[(int)($regimen['clase_impuesto_bejerman'] ?? 0)] ?? null;
    }

    public static function huellaClasificacionRegimen(array $regimen): string
    {
        $clasificacion = [];
        foreach (['clase_impuesto_bejerman', 'tipo_regimen_bejerman', 'computo_venta_bejerman'] as $campo) {
            $clasificacion[$campo] = null;
            if (isset($regimen[$campo])) {
                $clasificacion[$campo] = (int)$regimen[$campo];
            }
        }
        return hash('sha256', json_encode($clasificacion, JSON_THROW_ON_ERROR));
    }

    public static function tratamientoRegimenTrasImportacion(array $anterior, array $importado): ?int
    {
        if (self::huellaClasificacionRegimen($anterior) !== self::huellaClasificacionRegimen($importado)) {
            return null;
        }
        if (!isset($anterior['codigo_tributo_arca'])) {
            return null;
        }
        return (int)$anterior['codigo_tributo_arca'];
    }

    public static function datosFormularioRegimenes(array $regimenes): array
    {
        $datos = [];
        foreach ($regimenes as $regimen) {
            $datos[(int)$regimen['id']] = [
                'codigo' => $regimen['codigo_tributo_arca'] ?? null,
                'sugerido' => self::sugerirTratamientoTributoArca($regimen),
                'huella' => self::huellaClasificacionRegimen($regimen),
            ];
        }
        return $datos;
    }

    public static function configurarRegimenDesdeFactura(PDO $pdo, $idRegimen, $codigo, $huella): array
    {
        if ((!is_string($idRegimen) && !is_int($idRegimen)) || !filter_var($idRegimen, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            throw new RuntimeException('Seleccione un régimen válido.');
        }
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('La configuración del régimen debe guardarse junto con la factura.');
        }
        $consulta = $pdo->prepare('SELECT * FROM regimenes_facturacion WHERE id = ? FOR UPDATE');
        $consulta->execute([(int)$idRegimen]);
        $regimen = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$regimen || !empty($regimen['anulado'])
            || (isset($regimen['habilitado_bejerman']) && (int)$regimen['habilitado_bejerman'] !== 1)) {
            throw new RuntimeException('El régimen seleccionado ya no está disponible.');
        }
        if (($codigo !== null && !is_string($codigo) && !is_int($codigo)) || ($huella !== null && !is_string($huella))) {
            throw new RuntimeException('El tipo de tributo ARCA no tiene un formato válido.');
        }
        if ($codigo !== null && $codigo !== ''
            && (!ctype_digit((string)$codigo) || (int)$codigo === 0 || !isset(self::tratamientosTributoArca()[(int)$codigo]))) {
            throw new RuntimeException('Seleccione un tipo de tributo ARCA válido para la percepción.');
        }
        if (isset($regimen['codigo_tributo_arca'])) {
            if ($codigo !== null && $codigo !== '' && (int)$codigo !== (int)$regimen['codigo_tributo_arca']) {
                throw new RuntimeException('El tipo de tributo del régimen cambió. Actualice la factura antes de guardar.');
            }
            return $regimen;
        }
        if ($codigo === null || $codigo === '') {
            throw new RuntimeException('Complete el tipo de tributo ARCA del régimen ' . $regimen['regimen'] . '.');
        }
        if (!is_string($huella) || !hash_equals(self::huellaClasificacionRegimen($regimen), $huella)) {
            throw new RuntimeException('Cambió la clasificación importada del régimen. Actualice la factura y revise su tipo de tributo ARCA.');
        }
        $consulta = $pdo->prepare('UPDATE regimenes_facturacion SET codigo_tributo_arca = ? WHERE id = ?');
        $consulta->execute([(int)$codigo, (int)$idRegimen]);
        $regimen['codigo_tributo_arca'] = (int)$codigo;
        return $regimen;
    }

    public static function prepararTributosFactura(array $regimenes, bool $esExportacion): array
    {
        if ($esExportacion && $regimenes) {
            throw new RuntimeException('Las percepciones locales no corresponden a una factura E.');
        }
        $tributos = [];
        $identificadores = [];
        foreach ($regimenes as $regimen) {
            $id = (int)$regimen['id'];
            if (isset($identificadores[$id])) {
                throw new RuntimeException('Hay regímenes duplicados con el mismo código y artículo. Revise su importación.');
            }
            $identificadores[$id] = true;
            $nombre = trim((string)($regimen['regimen_text'] ?? ''));
            if (empty($regimen['id_regimen']) || !empty($regimen['anulado'])
                || (isset($regimen['habilitado_bejerman']) && (int)$regimen['habilitado_bejerman'] !== 1)) {
                throw new RuntimeException('El régimen ' . $nombre . ' no existe o no está habilitado.');
            }
            $codigo = $regimen['codigo_tributo_arca'] ?? null;
            if ($codigo === null || !isset(self::tratamientosTributoArca()[(int)$codigo])) {
                throw new RuntimeException('Defina el tratamiento ARCA del régimen ' . $nombre . ' desde Regímenes antes de emitir.');
            }
            if ((int)$codigo === 0 || (isset($regimen['tipo_regimen_bejerman']) && clasificarTipoRegimenFacturacion($regimen) !== 'PERCEPCION')
                || (isset($regimen['computo_venta_bejerman']) && (int)$regimen['computo_venta_bejerman'] !== 2)) {
                throw new RuntimeException('El régimen ' . $nombre . ' no es una percepción de venta a ingresar por el emisor. Las retenciones del cobro y ajustes comerciales requieren su tratamiento propio.');
            }
            $importe = (float)$regimen['monto'];
            $base = (float)$regimen['base_imponible'];
            $alicuota = (float)$regimen['porcentaje'];
            if (!is_finite($importe) || !is_finite($base) || !is_finite($alicuota)
                || $importe < 0 || $base < 0 || $alicuota < 0 || $alicuota > 100
                || abs($alicuota - round($alicuota, 2)) > 0.000001
                || (int)($regimen['signo_vta'] ?? 1) === 2) {
                throw new RuntimeException('La base, alícuota o importe del régimen ' . $nombre . ' no es válido para un tributo de factura.');
            }
            if ($alicuota > 0 && abs(round($base * $alicuota / 100, 2) - round($importe, 2)) > 0.010001) {
                throw new RuntimeException('El importe del régimen ' . $nombre . ' no coincide con su base y alícuota.');
            }
            if (round($importe, 2) === 0.0) {
                continue;
            }
            if ($nombre === '') {
                throw new RuntimeException('Complete la descripción del régimen antes de emitir.');
            }
            $tributos[] = [
                'codigo_arca' => (int)$codigo,
                'descripcion' => mb_substr($nombre, 0, 80),
                'base_imponible' => round($base, 2),
                'alicuota' => round($alicuota, 2),
                'importe' => round($importe, 2),
                'referencia_regimen' => trim((string)$regimen['codigo'] . ' ' . (string)$regimen['articulo']),
            ];
        }
        return $tributos;
    }

    public static function exigirFacturaEditable(PDO $pdo, int $idFactura): array
    {
        $sql = 'SELECT fv.id, fv.id_estado, fv.pagada, fv.exportada, ca.estado AS estado_arca
                FROM facturas_venta fv
                LEFT JOIN comprobantes_arca ca ON ca.id_factura_venta = fv.id
                WHERE fv.id = ?';
        if ($pdo->inTransaction()) {
            $sql .= ' FOR UPDATE';
        }
        $consulta = $pdo->prepare($sql);
        $consulta->execute([$idFactura]);
        $factura = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$factura) {
            throw new RuntimeException('La factura no existe.');
        }
        if (!in_array((int)$factura['id_estado'], [1, 2], true) || (int)$factura['pagada'] === 1
            || (int)$factura['exportada'] === 1 || !empty($factura['estado_arca'])) {
            throw new RuntimeException('Solo se puede modificar una factura pendiente o editable sin intentos de emisión ARCA.');
        }
        return $factura;
    }

    public static function prepararEdicionFacturaVenta(PDO $pdo, $idFactura, int $permiso = 339): string
    {
        if (!tienePermiso($permiso)) {
            throw new RuntimeException('No tiene permiso para modificar facturas de venta.');
        }
        if (!is_scalar($idFactura) || filter_var($idFactura, FILTER_VALIDATE_INT) === false || (int)$idFactura < 1) {
            throw new RuntimeException('La factura seleccionada no es válida.');
        }
        if (empty($_SESSION['csrf_factura_arca'])) {
            $_SESSION['csrf_factura_arca'] = bin2hex(random_bytes(32));
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $token = $_POST['csrf_token'] ?? null;
            if (!is_string($token) || !hash_equals($_SESSION['csrf_factura_arca'], $token)) {
                throw new RuntimeException('La sesión del formulario expiró. Vuelva a abrir la factura.');
            }
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
        }
        self::exigirFacturaEditable($pdo, (int)$idFactura);
        return $_SESSION['csrf_factura_arca'];
    }

    public static function facturaDesdeRegistro(PDO $pdo, string $tabla, $idRegistro): int
    {
        if (!in_array($tabla, ['facturas_venta_detalle', 'facturas_venta_retenciones'], true)
            || !is_scalar($idRegistro) || filter_var($idRegistro, FILTER_VALIDATE_INT) === false || (int)$idRegistro < 1) {
            throw new RuntimeException('El registro seleccionado no es válido.');
        }
        $consulta = $pdo->prepare('SELECT id_factura_venta FROM ' . $tabla . ' WHERE id = ?');
        $consulta->execute([(int)$idRegistro]);
        $idFactura = $consulta->fetchColumn();
        if (!$idFactura) {
            throw new RuntimeException('El registro seleccionado ya no existe.');
        }
        return (int)$idFactura;
    }

    public static function recalcularFacturaVenta(PDO $pdo, int $idFactura): void
    {
        $consulta = $pdo->prepare(
            'SELECT d.subtotal, COALESCE(d.tasa_iva, ti.tasa) AS tasa, fv.id_tipo_comprobante
             FROM facturas_venta_detalle d
             INNER JOIN facturas_venta fv ON fv.id = d.id_factura_venta
             INNER JOIN conceptos_contables cc ON cc.id = d.id_concepto_contable
             LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva
             WHERE fv.id = ?'
        );
        $consulta->execute([$idFactura]);
        $gravado = 0;
        $noGravado = 0;
        $bases = [];
        foreach ($consulta->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $importe = (int)round((float)$fila['subtotal'] * 100);
            $tipo = codigoArcaDesdeTipo($fila['id_tipo_comprobante']);
            $sinIva = in_array($tipo, [11, 12, 13, 19, 20, 21, 211, 212, 213], true);
            if (!$sinIva && $fila['tasa'] === null) {
                throw new RuntimeException('El concepto contable no tiene una alícuota de IVA asignada.');
            }
            $tasa = (float)$fila['tasa'];
            if (!$sinIva && $tasa <= 0) {
                throw new RuntimeException(mensajeAlicuotaCeroPendiente());
            }
            if ($sinIva) {
                $tasa = 0;
            }
            if ($tasa > 0) {
                $gravado += $importe;
                $clave = number_format($tasa, 4, '.', '');
                $bases[$clave] = ($bases[$clave] ?? 0) + $importe;
            } else {
                $noGravado += $importe;
            }
        }
        $iva = 0;
        foreach ($bases as $tasa => $base) {
            $iva += (int)round($base * (float)$tasa / 100);
        }
        $consulta = $pdo->prepare('SELECT COALESCE(SUM(monto), 0) FROM facturas_venta_retenciones WHERE id_factura_venta = ?');
        $consulta->execute([$idFactura]);
        $otros = (int)round((float)$consulta->fetchColumn() * 100);
        $actualizar = $pdo->prepare('UPDATE facturas_venta SET subtotal_gravado = ?, subtotal_no_gravado = ?, iva = ?, otros = ?, total = ? WHERE id = ?');
        $actualizar->execute([$gravado / 100, $noGravado / 100, $iva / 100, $otros / 100, ($gravado + $noGravado + $iva + $otros) / 100, $idFactura]);
    }

    public static function tiposFacturaVenta(): array
    {
        $tipos = [];
        foreach (self::FAMILIAS_COMPROBANTE as $codigo => $familia) {
            $tipos[$codigo] = $familia['letra'];
        }
        return $tipos;
    }

    public static function tiposFacturaCreditoElectronica(): array
    {
        $tipos = [];
        foreach (self::tiposFacturaVenta() as $codigo => $letra) {
            if (self::datosTipoComprobante($codigo)['fce']) {
                $tipos[$codigo] = $letra;
            }
        }
        return $tipos;
    }

    public static function datosTipoComprobante(int $codigo): array
    {
        foreach (self::FAMILIAS_COMPROBANTE as $factura => $familia) {
            $clase = '';
            if ($familia['debito'] === $codigo) {
                $clase = 'debito';
            } elseif ($familia['credito'] === $codigo) {
                $clase = 'credito';
            } elseif ($factura !== $codigo) {
                continue;
            }
            return $familia + ['factura' => $factura, 'clase_nota' => $clase, 'exportacion' => $factura === 19, 'fce' => $factura >= 200];
        }
        throw new RuntimeException('El tipo de comprobante no está implementado para emisión.');
    }

    public static function tiposComprobanteEmitibles(): array
    {
        $tipos = [];
        foreach (self::FAMILIAS_COMPROBANTE as $codigo => $familia) {
            $tipos[$codigo] = 'Factura ' . $familia['nombre'];
            $nombreNota = $familia['nombre'];
            if ($codigo >= 200) {
                $nombreNota = 'Electrónica MiPyME ' . $familia['letra'];
            }
            $tipos[$familia['debito']] = 'Nota de Débito ' . $nombreNota;
            $tipos[$familia['credito']] = 'Nota de Crédito ' . $nombreNota;
        }
        return $tipos;
    }

    public static function modalidadesFacturaA(): array
    {
        return ['comun' => 'A común', 'cbu' => 'A con leyenda Pago en CBU informada', 'retencion' => 'A con leyenda Operación sujeta a retención'];
    }

    public static function validarTipoServicioPunto(int $tipo, string $modalidad): void
    {
        $datosTipo = self::datosTipoComprobante($tipo);
        $modalidad = strtoupper(trim($modalidad));
        if ($modalidad === 'CAEA') {
            throw new RuntimeException('Este circuito emite con CAE; el punto de contingencia CAEA requiere su proceso específico.');
        }
        if (($modalidad === 'WSFEX' && !$datosTipo['exportacion']) || ($modalidad === 'WSFE' && $datosTipo['exportacion'])) {
            throw new RuntimeException('El tipo de comprobante no corresponde al servicio del punto de venta.');
        }
    }

    public static function validarTipoFacturaVenta(int $codigo): void
    {
        if (!isset(self::tiposFacturaVenta()[$codigo])) {
            throw new RuntimeException('En esta pantalla solo se pueden registrar facturas A, B, C, E o de Crédito Electrónica MiPyME.');
        }
    }

    public static function sugerenciasFacturaPorIva(array $catalogo = []): array
    {
        $condiciones = self::CONDICIONES_IVA_LOCALES;
        foreach ($catalogo as $fila) {
            $condiciones[(int)$fila['id']] = self::condicionIvaArca((int)$fila['id'], (string)$fila['condicion_iva']);
        }
        $sugerencias = [];
        foreach ($condiciones as $idEmisor => $emisorArca) {
            foreach ($condiciones as $idReceptor => $receptorArca) {
                $sugerencias[$idEmisor][$idReceptor] = self::tipoFacturaSugerido((int)$emisorArca, (int)$receptorArca);
            }
        }
        return $sugerencias;
    }

    public static function condicionesIvaReceptorArca(): array
    {
        return [
            1 => ['descripcion' => 'IVA Responsable Inscripto', 'letras' => ['A', 'C'], 'alias' => ['inscripto', 'responsable inscripto']],
            4 => ['descripcion' => 'IVA Sujeto Exento', 'letras' => ['B', 'C'], 'alias' => ['exento', 'iva exento', 'sujeto exento']],
            5 => ['descripcion' => 'Consumidor Final', 'letras' => ['B', 'C'], 'alias' => []],
            6 => ['descripcion' => 'Responsable Monotributo', 'letras' => ['A', 'C'], 'alias' => ['monotributista', 'monotributo']],
            7 => ['descripcion' => 'Sujeto No Categorizado', 'letras' => ['B', 'C'], 'alias' => []],
            8 => ['descripcion' => 'Proveedor del Exterior', 'letras' => ['B', 'C'], 'alias' => []],
            9 => ['descripcion' => 'Cliente del Exterior', 'letras' => ['B', 'C'], 'alias' => []],
            10 => ['descripcion' => 'IVA Liberado - Ley N° 19.640', 'letras' => ['B', 'C'], 'alias' => ['iva liberado', 'iva liberado ley 19640']],
            13 => ['descripcion' => 'Monotributista Social', 'letras' => ['A', 'C'], 'alias' => []],
            15 => ['descripcion' => 'IVA No Alcanzado', 'letras' => ['B', 'C'], 'alias' => ['no alcanzado']],
            16 => ['descripcion' => 'Monotributo Trabajador Independiente Promovido', 'letras' => ['A', 'C'], 'alias' => []],
        ];
    }

    public static function condicionIvaArca(int $idLocal, string $descripcion = ''): ?int
    {
        $nombre = self::normalize($descripcion);
        if ($nombre !== '') {
            foreach (self::condicionesIvaReceptorArca() as $codigo => $condicion) {
                $nombres = array_merge([$condicion['descripcion']], $condicion['alias']);
                foreach ($nombres as $alias) {
                    if (self::normalize($alias) === $nombre) {
                        return $codigo;
                    }
                }
            }
            return null;
        }
        // Correspondencias históricas del catálogo local, distintas de los códigos ARCA.
        return self::CONDICIONES_IVA_LOCALES[$idLocal] ?? null;
    }

    public static function tipoFacturaSugerido(int $emisorArca, int $receptorArca): int
    {
        if (in_array($emisorArca, [4, 6, 13, 16], true)) {
            return 11;
        }
        $condicion = self::condicionesIvaReceptorArca()[$receptorArca] ?? null;
        if ($emisorArca === 1 && $condicion !== null) {
            if (in_array('A', $condicion['letras'], true)) {
                return 1;
            }
            return 6;
        }
        return 0;
    }

    public static function documentosReceptorArca(): array
    {
        return [80 => 'CUIT', 86 => 'CUIL', 87 => 'CDI', 96 => 'DNI', 94 => 'Pasaporte', 91 => 'Cédula de identidad extranjera'];
    }

    public static function validarTipoDocumento($valor): ?int
    {
        if ($valor === '' || $valor === null) {
            return null;
        }
        if (!is_scalar($valor) || !isset(self::documentosReceptorArca()[(int)$valor])
            || !ctype_digit((string)$valor)) {
            throw new RuntimeException('El tipo de documento del cliente no es válido.');
        }
        return (int)$valor;
    }

    public static function validarIdentificacionConsumidor(int $condicionIva, int $tipoDocumento, float $total, float $cotizacion): void
    {
        if ($condicionIva === 5 && $tipoDocumento === 99 && round($total * $cotizacion, 2) >= 10000000) {
            throw new RuntimeException('Para un consumidor final, desde $10.000.000 debe registrar su DNI, CUIL, CDI o documento admitido en la ficha del cliente.');
        }
    }

    public static function datosServicioFactura(array $datos): array
    {
        $resultado = ['concepto_arca' => null];
        $concepto = $datos['concepto_arca'] ?? '';
        if ($concepto !== '' && $concepto !== null) {
            if (!is_scalar($concepto) || !in_array((string)$concepto, ['1', '2', '3'], true)) {
                throw new RuntimeException('Seleccione un concepto de factura válido.');
            }
            $resultado['concepto_arca'] = (int)$concepto;
        }
        foreach (['fecha_servicio_desde', 'fecha_servicio_hasta', 'fecha_vencimiento_pago'] as $campo) {
            $valor = $datos[$campo] ?? '';
            if (!is_string($valor) && $valor !== null) {
                throw new RuntimeException('La fecha informada no es válida.');
            }
            $resultado[$campo] = null;
            if ($valor !== '' && $valor !== null) {
                $resultado[$campo] = self::validDate($valor, str_replace('_', ' ', $campo));
            }
        }
        if ($resultado['fecha_servicio_desde'] !== null && $resultado['fecha_servicio_hasta'] !== null
            && $resultado['fecha_servicio_desde'] > $resultado['fecha_servicio_hasta']) {
            throw new RuntimeException('El inicio del período de servicio no puede ser posterior al fin.');
        }
        return $resultado;
    }

    private static function credencialesArca(int $homologacion): array
    {
        $modo = 'PRODUCCION';
        if ($homologacion === 1) {
            $modo = 'HOMOLOGACION';
        }
        $certificado = obtenerVariableEntorno('ARCA_CERT_' . $modo);
        $clave = obtenerVariableEntorno('ARCA_KEY_' . $modo);
        if (!$certificado || !$clave || !is_readable($certificado) || !is_readable($clave)) {
            throw new RuntimeException('Falta configurar el certificado y la clave privada de ARCA para ' . strtolower($modo) . '.');
        }
        if (realpath(dirname($certificado)) !== realpath(dirname($clave))) {
            throw new RuntimeException('El certificado y la clave deben estar en el mismo directorio de recursos.');
        }
        if (!extension_loaded('openssl')) {
            throw new RuntimeException('El servidor necesita la extensión OpenSSL.');
        }
        set_error_handler(static function (int $tipo, string $mensaje): bool {
            throw new RuntimeException('No se pudo leer el certificado ARCA configurado.');
        });
        try {
            $contenidoCertificado = file_get_contents($certificado);
            $datosCertificado = openssl_x509_parse($contenidoCertificado);
            $contenidoClave = file_get_contents($clave);
            if (!openssl_x509_check_private_key($contenidoCertificado, $contenidoClave)) {
                throw new RuntimeException('La clave privada configurada no corresponde al certificado ARCA.');
            }
        } finally {
            restore_error_handler();
        }
        if ($datosCertificado === false || empty($datosCertificado['validTo_time_t'])
            || (int)$datosCertificado['validTo_time_t'] < time()) {
            throw new RuntimeException('El certificado ARCA no es válido o está vencido.');
        }
        if ((int)($datosCertificado['validFrom_time_t'] ?? 0) > time()) {
            throw new RuntimeException('El certificado ARCA todavía no está vigente.');
        }
        return ['certificado' => $certificado, 'clave' => $clave];
    }

    public static function diagnosticoEmpresa(PDO $pdo, int $idEmpresa): array
    {
        $consulta = $pdo->prepare(
            'SELECT e.empresa, e.cuit, e.direccion, e.iibb, e.fecha_inicio_actividades,
                    e.id_condicion_iva, ci.condicion_iva
             FROM empresas e LEFT JOIN condiciones_iva ci ON ci.id = e.id_condicion_iva WHERE e.id = ?'
        );
        $consulta->execute([$idEmpresa]);
        $empresa = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$empresa) {
            throw new RuntimeException('La empresa seleccionada ya no existe.');
        }
        $faltantes = [];
        foreach (['empresa' => 'razón social', 'direccion' => 'domicilio', 'iibb' => 'Ingresos Brutos', 'fecha_inicio_actividades' => 'inicio de actividades'] as $campo => $nombre) {
            if (trim((string)($empresa[$campo] ?? '')) === '') {
                $faltantes[] = 'Complete ' . $nombre . ' en la configuración de la empresa.';
            }
        }
        if (!empty($empresa['fecha_inicio_actividades'])) {
            try {
                self::validDate((string)$empresa['fecha_inicio_actividades'], 'inicio de actividades');
            } catch (RuntimeException $error) {
                $faltantes[] = $error->getMessage();
            }
        }
        if (!self::validCuit(self::digits((string)$empresa['cuit']))) {
            $faltantes[] = 'Complete un CUIT válido en la empresa.';
        }
        if (!in_array(self::condicionIvaArca((int)$empresa['id_condicion_iva'], (string)$empresa['condicion_iva']), [1, 4, 6, 13, 16], true)) {
            $faltantes[] = 'La condición IVA del emisor no está habilitada para este circuito.';
        }
        if (self::habilitada()) {
            try {
                self::credencialesArca(self::homologacion());
                if (!class_exists('SoapClient')) {
                    throw new RuntimeException('El servidor necesita la extensión SOAP.');
                }
            } catch (RuntimeException $error) {
                $faltantes[] = $error->getMessage();
            }
        }
        $ambiente = 'Producción';
        if (self::homologacion() === 1) {
            $ambiente = 'Homologación';
        }
        return ['faltantes' => $faltantes, 'ambiente' => $ambiente, 'habilitada' => self::habilitada()];
    }

    public static function verificarPuntoVenta(PDO $pdo, int $idEmpresa, int $punto, int $tipo): array
    {
        self::datosTipoComprobante($tipo);
        $consulta = $pdo->prepare(
            'SELECT e.cuit, p.emision_tipo FROM empresas e
             INNER JOIN arca_puntos_venta p ON p.id_empresa = e.id
             INNER JOIN arca_punto_venta_tipos t ON t.id_punto_venta = p.id
             WHERE e.id = ? AND p.numero = ? AND p.bloqueado = 0 AND p.fecha_baja IS NULL
               AND t.codigo_tipo_comprobante = ?'
        );
        $consulta->execute([$idEmpresa, $punto, $tipo]);
        $puntoConfigurado = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$puntoConfigurado) {
            throw new RuntimeException('El punto y el tipo de comprobante no están configurados para esta empresa.');
        }
        self::validarTipoServicioPunto($tipo, (string)$puntoConfigurado['emision_tipo']);
        $cliente = self::billing([
            'id_empresa' => $idEmpresa,
            'homologacion' => self::homologacion(),
            'tipo_comprobante' => $tipo,
            'datos_emisor' => self::encode(['cuit' => self::cuitDesarrolloForzado() ?? self::digits((string)$puntoConfigurado['cuit'])]),
        ]);
        $ultimo = $cliente->GetLastVoucher($punto, $tipo);
        return ['ultimo_numero' => (int)$ultimo];
    }

    public static function consultarCatalogosExportacion(PDO $pdo, int $idEmpresa): array
    {
        if (!self::habilitada()) {
            throw new RuntimeException('La comunicación con ARCA está deshabilitada.');
        }
        $consulta = $pdo->prepare('SELECT cuit FROM empresas WHERE id = ?');
        $consulta->execute([$idEmpresa]);
        $cuit = self::digits((string)$consulta->fetchColumn());
        if (!self::validCuit($cuit)) {
            throw new RuntimeException('La empresa debe tener un CUIT válido.');
        }
        $cliente = self::afipClient(['id_empresa' => $idEmpresa, 'homologacion' => self::homologacion(), 'datos_emisor' => self::encode(['cuit' => $cuit])]);
        return (new FacturacionExportacionARCA($cliente, $cuit))->catalogos();
    }

    public static function asegurarCatalogoTiposComprobante(PDO $pdo): void
    {
        $types = [
            [1, 'Factura A'], [2, 'Nota de Débito A'], [3, 'Nota de Crédito A'],
            [4, 'Recibo A'], [5, 'Nota de Venta al Contado A'],
            [6, 'Factura B'], [7, 'Nota de Débito B'], [8, 'Nota de Crédito B'],
            [9, 'Recibo B'], [10, 'Nota de Venta al Contado B'],
            [11, 'Factura C'], [12, 'Nota de Débito C'], [13, 'Nota de Crédito C'],
            [15, 'Recibo C'], [19, 'Factura E'], [20, 'Nota de Débito E'],
            [21, 'Nota de Crédito E'],
            [201, 'Factura de Crédito Electrónica MiPyME A'],
            [202, 'Nota de Débito Electrónica MiPyME A'],
            [203, 'Nota de Crédito Electrónica MiPyME A'],
            [206, 'Factura de Crédito Electrónica MiPyME B'],
            [207, 'Nota de Débito Electrónica MiPyME B'],
            [208, 'Nota de Crédito Electrónica MiPyME B'],
            [211, 'Factura de Crédito Electrónica MiPyME C'],
            [212, 'Nota de Débito Electrónica MiPyME C'],
            [213, 'Nota de Crédito Electrónica MiPyME C'],
        ];
        $insert = $pdo->prepare(
            "INSERT IGNORE INTO arca_tipos_comprobante (codigo, descripcion, fecha_desde, fecha_hasta)
             VALUES (?, ?, '', '')"
        );
        foreach ($types as [$code, $description]) {
            $insert->execute([$code, $description]);
        }
        foreach ([51, 52, 53] as $code) {
            $insert->execute([$code, self::tiposComprobanteEmitibles()[$code]]);
        }
    }

    public static function consultarReceptorFce(PDO $pdo, int $idEmpresa, int $idCliente, string $fecha, int $punto): array
    {
        if (!self::habilitada()) {
            throw new RuntimeException('Las consultas ARCA están deshabilitadas.');
        }
        self::validDate($fecha, 'fecha de emisión');
        $tipos = array_keys(self::tiposFacturaCreditoElectronica());
        $marcadores = implode(',', array_fill(0, count($tipos), '?'));
        $puntoHabilitado = $pdo->prepare(
            "SELECT 1 FROM arca_puntos_venta p
             INNER JOIN arca_punto_venta_tipos t ON t.id_punto_venta = p.id
             WHERE p.id_empresa = ? AND p.numero = ? AND p.bloqueado = 0 AND p.fecha_baja IS NULL
               AND t.codigo_tipo_comprobante IN ($marcadores) LIMIT 1"
        );
        $puntoHabilitado->execute(array_merge([$idEmpresa, $punto], $tipos));
        if (!$puntoHabilitado->fetchColumn()) {
            throw new RuntimeException('El punto de venta no tiene habilitado un tipo de factura de crédito MiPyME.');
        }
        $empresa = $pdo->prepare('SELECT cuit FROM empresas WHERE id = ?');
        $empresa->execute([$idEmpresa]);
        $cuitEmpresa = self::digits((string)$empresa->fetchColumn());
        $cliente = $pdo->prepare('SELECT cuit FROM cuentas WHERE id = ? AND activo = 1 AND anulado = 0');
        $cliente->execute([$idCliente]);
        $cuitReceptor = self::digits((string)$cliente->fetchColumn());
        if (!self::validCuit($cuitEmpresa) || !self::validCuit($cuitReceptor)) {
            throw new RuntimeException('La empresa y el cliente deben tener CUIT válidos para consultar WSFECRED.');
        }
        $cuitRepresentado = self::cuitDesarrolloForzado();
        if ($cuitRepresentado === null) {
            $cuitRepresentado = $cuitEmpresa;
        }
        $ambiente = self::homologacion();
        $conexion = self::afipClient([
            'id_empresa' => $idEmpresa,
            'homologacion' => $ambiente,
            'datos_emisor' => self::encode(['cuit' => $cuitRepresentado]),
        ]);
        require_once __DIR__ . '/FacturaCreditoARCA.php';
        $resultado = FacturaCreditoARCA::consultar($conexion, $cuitRepresentado, $cuitReceptor, $fecha, $ambiente === 1);
        $resultado['cuit_receptor'] = $cuitReceptor;
        $resultado['fecha_emision'] = $fecha;
        $resultado['consultado_en'] = date('Y-m-d H:i:s');
        $resultado['ambiente'] = 'producción';
        if ($ambiente === 1) {
            $resultado['ambiente'] = 'homologación';
        }
        return $resultado;
    }

    public static function consultarCatalogosEmpresa(PDO $pdo, int $companyId): array
    {
        if (!self::habilitada()) {
            throw new RuntimeException('La consulta de catálogos ARCA está deshabilitada. Active FACTURACION_ARCA_HABILITADA=1 para habilitarla.');
        }

        $query = $pdo->prepare('SELECT cuit FROM empresas WHERE id = ?');
        $query->execute([$companyId]);
        $cuit = self::digits((string)$query->fetchColumn());
        if (!self::validCuit($cuit)) {
            throw new RuntimeException('La empresa debe tener un CUIT válido para consultar sus catálogos en ARCA.');
        }

        $cliente = self::afipClient([
            'id_empresa' => $companyId,
            'homologacion' => self::homologacion(),
            'datos_emisor' => self::encode(['cuit' => $cuit]),
        ]);
        $billing = $cliente->ElectronicBilling;
        $salesPoints = [];
        $voucherTypes = [];
        $avisos = [];
        try {
            foreach (self::listResponse($billing->GetSalesPoints()) as $point) {
                $number = (int)self::field($point, 'Nro', 0);
                if ($number < 1 || $number > 99998) {
                    continue;
                }
                $blocked = in_array(
                    strtoupper(trim((string)self::field($point, 'Bloqueado', ''))),
                    ['S', 'SI', '1', 'TRUE'],
                    true
                );
                $endDate = trim((string)self::field($point, 'FchBaja', ''));
                if (in_array(strtoupper($endDate), ['NULL', '0000-00-00'], true)) {
                    $endDate = '';
                }
                $salesPoints[] = [
                    'numero' => $number,
                    'emision_tipo' => (string)self::field($point, 'EmisionTipo', ''),
                    'bloqueado' => $blocked,
                    'fecha_baja' => $endDate,
                ];
            }

        } catch (Throwable $error) {
            $avisos[] = 'Puntos WSFE: ' . $error->getMessage();
        }
        try {
            foreach (self::listResponse($billing->GetVoucherTypes()) as $type) {
                $code = (int)self::field($type, 'Id', 0);
                $description = trim((string)self::field($type, 'Desc', ''));
                if ($code > 0 && $description !== '') {
                    $voucherTypes[] = [
                        'codigo' => $code,
                        'descripcion' => $description,
                        'fecha_desde' => (string)self::field($type, 'FchDesde', ''),
                        'fecha_hasta' => (string)self::field($type, 'FchHasta', ''),
                    ];
                }
            }

        } catch (Throwable $error) {
            $avisos[] = 'Catalogo WSFE: ' . $error->getMessage();
        }
        try {
            $exportacion = new FacturacionExportacionARCA($cliente, $cuit);
            $puntosExportacion = $exportacion->puntosVenta();
            $porNumero = [];
            foreach ($salesPoints as $punto) {
                $porNumero[$punto['numero']] = $punto;
            }
            foreach ($puntosExportacion as $punto) {
                $porNumero[$punto['numero']] = $punto;
            }
            ksort($porNumero, SORT_NUMERIC);
            $salesPoints = array_values($porNumero);
            foreach ([19 => 'Factura E', 20 => 'Nota de Debito E', 21 => 'Nota de Credito E'] as $codigo => $descripcion) {
                $voucherTypes[] = ['codigo' => $codigo, 'descripcion' => $descripcion, 'fecha_desde' => '', 'fecha_hasta' => ''];
            }
        } catch (Throwable $error) {
            $avisos[] = 'WSFEX: ' . $error->getMessage();
        }
        if (!$salesPoints && !$voucherTypes) {
            throw new RuntimeException(implode(' ', $avisos));
        }
        return ['puntos_venta' => $salesPoints, 'tipos_comprobante' => $voucherTypes, 'avisos' => $avisos];
    }

    public static function consultarActividadesEmpresa(PDO $pdo, int $companyId): array
    {
        if (!self::habilitada()) {
            throw new RuntimeException('La consulta de catálogos ARCA está deshabilitada. Active FACTURACION_ARCA_HABILITADA=1 para habilitarla.');
        }

        $query = $pdo->prepare('SELECT cuit FROM empresas WHERE id = ?');
        $query->execute([$companyId]);
        $cuit = self::digits((string)$query->fetchColumn());
        if (!self::validCuit($cuit)) {
            throw new RuntimeException('La empresa debe tener un CUIT válido para consultar sus actividades en ARCA.');
        }

        $taxpayer = self::consultarDatosRegistralesCuit($cuit);

        $activities = [];
        $groups = [
            [
                'regimen' => 'regimen_general',
                'items' => self::listResponse(self::field(
                    self::field($taxpayer, 'datosRegimenGeneral'),
                    'actividad'
                )),
            ],
            [
                'regimen' => 'monotributo',
                'items' => self::listResponse(self::field(
                    self::field($taxpayer, 'datosMonotributo'),
                    'actividad'
                )),
            ],
            [
                'regimen' => 'actividad_monotributista',
                'items' => self::listResponse(self::field(
                    self::field($taxpayer, 'datosMonotributo'),
                    'actividadMonotributista'
                )),
            ],
        ];

        $seen = [];
        foreach ($groups as $group) {
            foreach ($group['items'] as $activity) {
                $code = (int)self::field($activity, 'idActividad', 0);
                if ($code < 1) {
                    continue;
                }
                $nomenclador = (int)self::field($activity, 'nomenclador', 0);
                $key = $group['regimen'] . '|' . $nomenclador . '|' . $code;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $description = trim((string)self::field($activity, 'descripcionActividad', ''));
                $activities[] = [
                    'regimen' => $group['regimen'],
                    'codigo' => $code,
                    'descripcion' => mb_substr($description, 0, 255),
                    'nomenclador' => $nomenclador,
                    'orden' => (int)self::field($activity, 'orden', 0),
                    'periodo' => (int)self::field($activity, 'periodo', 0) ?: null,
                ];
            }
        }

        usort($activities, static function (array $a, array $b): int {
            return [$a['regimen'], $a['orden'], $a['codigo']] <=> [$b['regimen'], $b['orden'], $b['codigo']];
        });

        // Una respuesta registral fallida no debe borrar el catálogo sincronizado previamente.
        if ($activities === []) {
            $errores = [];
            foreach (['errorConstancia', 'errorRegimenGeneral', 'errorMonotributo'] as $campoError) {
                $erroresCampo = self::field(self::field($taxpayer, $campoError), 'error', []);
                if (is_string($erroresCampo)) {
                    $erroresCampo = [$erroresCampo];
                }
                if (is_array($erroresCampo)) {
                    foreach ($erroresCampo as $error) {
                        if (is_string($error) && trim($error) !== '') {
                            $errores[] = trim($error);
                        }
                    }
                }
            }
            if ($errores !== []) {
                throw new RuntimeException('ARCA no pudo informar las actividades: ' . implode(' | ', $errores));
            }
        }

        return $activities;
    }

    public static function consultarDatosRegistralesCuit(string $cuitConsulta): object
    {
        if (!self::habilitada()) {
            throw new RuntimeException('Las consultas ARCA están deshabilitadas.');
        }
        $cuitConsulta = str_replace(['-', ' '], '', trim($cuitConsulta));
        if (!self::validCuit($cuitConsulta)) {
            throw new RuntimeException('El CUIT que desea consultar no es válido.');
        }
        $cuitRepresentado = str_replace(['-', ' '], '', trim(obtenerVariableEntorno('ARCA_CUIT_REPRESENTADO_PADRON')));
        if (!self::validCuit($cuitRepresentado)) {
            throw new RuntimeException('Configure ARCA_CUIT_REPRESENTADO_PADRON con el CUIT autorizado a consultar Constancia de Inscripción.');
        }

        $afip = self::afipClient([
            'id_empresa' => 0,
            'homologacion' => self::homologacion(),
            'datos_emisor' => self::encode(['cuit' => $cuitRepresentado]),
        ]);
        $servicio = $afip->WebService('ws_sr_constancia_inscripcion', [
            'WSDL' => __DIR__ . '/wsdl/ws_sr_constancia_inscripcion-production.wsdl',
            'URL' => 'https://aws.arca.gob.ar/sr-padron/webservices/personaServiceA5',
            'WSDL_TEST' => __DIR__ . '/wsdl/ws_sr_constancia_inscripcion.wsdl',
            'URL_TEST' => 'https://awshomo.arca.gob.ar/sr-padron/webservices/personaServiceA5',
            'soap_version' => SOAP_1_1,
        ]);
        $ta = $servicio->GetTokenAuthorization();
        $respuesta = $servicio->ExecuteRequest('getPersona_v2', [
            'token' => $ta->token,
            'sign' => $ta->sign,
            'cuitRepresentada' => $cuitRepresentado,
            'idPersona' => $cuitConsulta,
        ]);
        if (!isset($respuesta->personaReturn) || !is_object($respuesta->personaReturn)) {
            throw new RuntimeException('ARCA no devolvió la respuesta esperada de Constancia de Inscripción.');
        }
        $taxpayer = $respuesta->personaReturn;
        if (!is_object(self::field($taxpayer, 'datosGenerales'))) {
            throw new RuntimeException('ARCA no devolvió los datos generales del CUIT consultado.');
        }
        if ((string)self::field($taxpayer->datosGenerales, 'idPersona', '') !== $cuitConsulta) {
            throw new RuntimeException('El CUIT devuelto por ARCA no coincide con el consultado.');
        }

        return $taxpayer;
    }

    public static function validarActividadEmpresa(PDO $pdo, int $companyId, $actividad, bool $paraEmision = false): ?int
    {
        if ($companyId < 1) {
            throw new RuntimeException('Seleccione una empresa emisora válida.');
        }
        if ($actividad === null || $actividad === '' || $actividad === 0 || $actividad === '0') {
            return null;
        }
        if (!is_string($actividad) && !is_int($actividad)) {
            throw new RuntimeException('La actividad ARCA recibida no es válida.');
        }
        $activityId = filter_var($actividad, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($activityId === false) {
            throw new RuntimeException('La actividad ARCA recibida no es válida.');
        }
        $query = $pdo->prepare(
            "SELECT regimen FROM arca_actividades_empresa WHERE id_empresa = ? AND codigo = ?
             ORDER BY CASE WHEN regimen = 'prueba' THEN 1 ELSE 0 END, orden LIMIT 1"
        );
        $query->execute([$companyId, $activityId]);
        $regimen = $query->fetchColumn();
        if ($regimen === false) {
            throw new RuntimeException('La actividad seleccionada no está configurada para la empresa emisora. Sincronice las actividades desde Administración de Empresas.');
        }
        if ($paraEmision && $regimen === 'prueba') {
            throw new RuntimeException('La actividad seleccionada es solo de prueba y no puede enviarse a ARCA. Sincronice las actividades registrales de la empresa.');
        }

        return $activityId;
    }

    public static function validarFactura(PDO $pdo, int $idFactura, array $input): void
    {
        $invoice = self::loadInvoice($pdo, $idFactura);
        if (!$invoice) {
            throw new RuntimeException('No se encontró la factura de venta.');
        }
        self::prepare($pdo, $invoice, $input);
    }

    public static function compararDatosEmision(array $guardados, array $actuales): array
    {
        $campos = [
            'emisor' => [
                'razon_social' => 'Emisor: razón social',
                'cuit' => 'Emisor: CUIT',
                'domicilio' => 'Emisor: domicilio',
                'email' => 'Emisor: correo electrónico',
                'ingresos_brutos' => 'Emisor: ingresos brutos',
                'fecha_inicio_actividades' => 'Emisor: inicio de actividades',
                'condicion_iva' => 'Emisor: condición de IVA',
                'condicion_iva_arca' => 'Emisor: condición de IVA ARCA',
                'modalidad_factura_a' => 'Emisor: modalidad de factura A',
                'cbu' => 'Emisor: CBU',
            ],
            'receptor' => [
                'razon_social' => 'Cliente: razón social',
                'cuit' => 'Cliente: CUIT',
                'domicilio' => 'Cliente: domicilio',
                'email' => 'Cliente: correo electrónico',
                'condicion_iva' => 'Cliente: condición de IVA',
                'condicion_iva_arca' => 'Cliente: condición de IVA ARCA',
                'tipo_documento' => 'Cliente: tipo de documento',
                'numero_documento' => 'Cliente: número de documento',
                'id_impositivo' => 'Cliente: identificación impositiva',
            ],
        ];
        $cambios = [];
        foreach ($campos as $parte => $definiciones) {
            if (!isset($guardados[$parte], $actuales[$parte])
                || !is_array($guardados[$parte]) || !is_array($actuales[$parte])) {
                throw new RuntimeException('No se pudieron comparar los datos del emisor o del cliente.');
            }
            foreach ($definiciones as $campo => $etiqueta) {
                $anterior = $guardados[$parte][$campo] ?? '';
                $actual = $actuales[$parte][$campo] ?? '';
                if ((!is_scalar($anterior) && $anterior !== null) || (!is_scalar($actual) && $actual !== null)) {
                    throw new RuntimeException('Los datos de comparación tienen un formato inválido.');
                }
                $anterior = (string)$anterior;
                $actual = (string)$actual;
                if ($anterior !== $actual) {
                    $cambios[] = [
                        'campo' => $etiqueta,
                        'anterior' => self::formatearDatoComparacion($campo, $anterior),
                        'actual' => self::formatearDatoComparacion($campo, $actual),
                    ];
                }
            }
        }
        return $cambios;
    }

    private static function formatearDatoComparacion(string $campo, string $valor): string
    {
        if ($valor === '') {
            return '—';
        }
        if ($campo === 'cuit' && preg_match('/^\d{11}$/D', $valor)) {
            return substr($valor, 0, 2) . '-' . substr($valor, 2, 8) . '-' . substr($valor, 10, 1);
        }
        if ($campo === 'fecha_inicio_actividades') {
            $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
            if ($fecha && $fecha->format('Y-m-d') === $valor) {
                return $fecha->format('d/m/Y');
            }
        }
        return $valor;
    }

    public static function comparacionPendiente(PDO $pdo, int $idFactura): array
    {
        $record = self::loadByInvoice($pdo, $idFactura);
        $invoice = self::loadInvoice($pdo, $idFactura);
        $conflictoLocal = $record && $record['estado'] === 'rechazado'
            && strpos((string)$record['ultimo_error'], 'Conflicto de numeración local para el comprobante propuesto ') === 0;
        if (!$record || !$invoice || (int)$invoice['id_estado'] !== 3
            || (int)$record['homologacion'] !== self::homologacion()
            || ($record['estado'] !== 'pendiente' && !$conflictoLocal) || $record['numero_comprobante'] !== null) {
            throw new RuntimeException('Solo se pueden comparar datos de un intento pendiente que no fue enviado en este ambiente.');
        }
        $tipo = self::datosTipoComprobante((int)$record['tipo_comprobante']);
        $datosPreparacion = [];
        if ($tipo['clase_nota'] !== '') {
            $detalleNota = json_decode((string)$record['detalle_comprobante'], true, 512, JSON_THROW_ON_ERROR);
            $revisionNota = $detalleNota['revision_nota'] ?? null;
            if (!is_array($revisionNota) || empty($revisionNota['comprobante_origen'])
                || !isset($revisionNota['datos_nota']) || !is_array($revisionNota['datos_nota'])) {
                throw new RuntimeException('Esta nota anterior no conserva los datos necesarios para reconstruir su origen.');
            }
            $qAsociados = $pdo->prepare('SELECT id_comprobante_asociado FROM comprobantes_arca_asociados WHERE id_comprobante_arca = ? ORDER BY id');
            $qAsociados->execute([(int)$record['id']]);
            $datosPreparacion = [
                'concepto_arca' => (int)$record['concepto'],
                'fecha_servicio_desde' => $record['fecha_servicio_desde'],
                'fecha_servicio_hasta' => $record['fecha_servicio_hasta'],
                'fecha_vencimiento_pago' => $record['fecha_vencimiento_pago'],
                'comprobante_origen' => $revisionNota['comprobante_origen'],
                'comprobantes_asociados' => $qAsociados->fetchAll(PDO::FETCH_COLUMN),
                'datos_nota' => $revisionNota['datos_nota'],
                'fce_anulacion' => $revisionNota['fce_anulacion'] ?? null,
            ];
        }
        $guardados = [
            'emisor' => json_decode((string)$record['datos_emisor'], true, 512, JSON_THROW_ON_ERROR),
            'receptor' => json_decode((string)$record['datos_receptor'], true, 512, JSON_THROW_ON_ERROR),
        ];
        self::compararDatosEmision($guardados, $guardados);
        if (!isset($guardados['emisor']['cuit'], $guardados['receptor']['tipo_documento'],
            $guardados['receptor']['numero_documento'], $guardados['receptor']['condicion_iva_arca'])
            || (string)$guardados['emisor']['cuit'] !== (string)$record['emisor_cuit']
            || (int)$guardados['receptor']['tipo_documento'] !== (int)$record['receptor_tipo_documento']
            || (string)$guardados['receptor']['numero_documento'] !== (string)$record['receptor_numero_documento']
            || (int)$guardados['receptor']['condicion_iva_arca'] !== (int)$record['receptor_condicion_iva']) {
            throw new RuntimeException('Los datos fiscales guardados no coinciden con el intento de emisión.');
        }
        $model = null;
        $actuales = null;
        $cambios = [];
        $errorActual = '';
        try {
            $model = self::prepare($pdo, $invoice, $datosPreparacion);
            $actuales = ['emisor' => $model['emisor'], 'receptor' => $model['receptor']];
            $cambios = self::compararDatosEmision($guardados, $actuales);
        } catch (PDOException $error) {
            throw $error;
        } catch (RuntimeException $error) {
            $errorActual = $error->getMessage();
        }
        $huella = hash('sha256', self::encode([
            'id' => (int)$record['id'],
            'estado' => $record['estado'],
            'numero' => $record['numero_comprobante'],
            'guardados' => $guardados,
            'actuales' => $actuales,
            'modelo' => $model,
            'factura_actual' => $invoice,
            'error_actual' => $errorActual,
        ]));
        return ['cambios' => $cambios, 'huella' => $huella, 'modelo' => $model, 'error_actual' => $errorActual];
    }

    public static function aplicarComparacionPendiente(PDO $pdo, int $idFactura, string $eleccion, string $huella): array
    {
        if (!in_array($eleccion, ['guardados', 'actuales'], true) || !preg_match('/^[a-f0-9]{64}$/D', $huella)) {
            throw new RuntimeException('Seleccione cómo continuar con los datos de la factura.');
        }
        $record = self::loadByInvoice($pdo, $idFactura);
        if (!$record) {
            throw new RuntimeException('No se encontró el intento de emisión.');
        }
        $bloqueo = self::lock($pdo, $record);
        $bloqueoNuevo = null;
        try {
            $pdo->beginTransaction();
            try {
                $q = $pdo->prepare('SELECT ca.id FROM comprobantes_arca ca INNER JOIN facturas_venta fv ON fv.id = ca.id_factura_venta INNER JOIN empresas e ON e.id = fv.id_empresa INNER JOIN cuentas c ON c.id = fv.id_cuenta_destino WHERE ca.id_factura_venta = ? FOR UPDATE');
                $q->execute([$idFactura]);
                if (!$q->fetchColumn()) {
                    throw new RuntimeException('No se encontró el intento de emisión.');
                }
                $comparacion = self::comparacionPendiente($pdo, $idFactura);
                if (!hash_equals($comparacion['huella'], $huella)) {
                    throw new RuntimeException('Los datos cambiaron mientras se revisaban. Vuelva a abrir la factura.');
                }
                if ($eleccion === 'actuales' && $comparacion['error_actual'] !== '') {
                    throw new RuntimeException('Los datos actuales no son válidos. Corríjalos antes de utilizarlos.');
                }
                $record = self::loadByInvoice($pdo, $idFactura);
                if ($record['estado'] === 'rechazado') {
                    $q = $pdo->prepare("UPDATE comprobantes_arca SET estado = 'pendiente' WHERE id = ? AND estado = 'rechazado' AND numero_comprobante IS NULL");
                    $q->execute([(int)$record['id']]);
                    if ($q->rowCount() !== 1) {
                        throw new RuntimeException('El intento cambió de estado. Vuelva a abrir la factura.');
                    }
                }
                if ($eleccion === 'actuales' && $comparacion['cambios']) {
                    $record = self::loadByInvoice($pdo, $idFactura);
                    $model = $comparacion['modelo'];
                    if ((int)$record['punto_venta'] !== $model['punto_venta']
                        || (int)$record['tipo_comprobante'] !== $model['tipo_comprobante']
                        || (string)$record['fecha_comprobante'] !== $model['fecha_comprobante']
                        || (string)$record['moneda'] !== $model['moneda']
                        || (float)$record['cotizacion'] !== (float)$model['cotizacion']
                        || (int)$record['concepto'] !== $model['concepto']
                        || (string)($record['fecha_servicio_desde'] ?? '') !== (string)($model['fecha_servicio_desde'] ?? '')
                        || (string)($record['fecha_servicio_hasta'] ?? '') !== (string)($model['fecha_servicio_hasta'] ?? '')
                        || (string)($record['fecha_vencimiento_pago'] ?? '') !== (string)($model['fecha_vencimiento_pago'] ?? '')
                        || (int)round((float)$record['importe_total'] * 100) !== $model['total_centavos']
                        || (int)round((float)$record['importe_neto'] * 100) !== $model['neto_centavos']
                        || (int)round((float)$record['importe_no_gravado'] * 100) !== $model['no_gravado_centavos']
                        || (int)round((float)$record['importe_exento'] * 100) !== $model['exento_centavos']
                        || (int)round((float)$record['importe_iva'] * 100) !== $model['iva_centavos']
                        || (int)round((float)$record['importe_tributos'] * 100) !== $model['tributos_centavos']) {
                        throw new RuntimeException('La factura cambió en otros datos fiscales. Revísela antes de continuar.');
                    }
                    $detalleGuardado = json_decode((string)$record['detalle_comprobante'], true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($detalleGuardado)) {
                        throw new RuntimeException('El detalle fiscal guardado no tiene un formato válido.');
                    }
                    $detalleActual = $model['detalle'];
                    foreach (['leyenda_monotributo', 'leyenda_factura_a', 'transparencia_fiscal'] as $campoDerivado) {
                        unset($detalleGuardado[$campoDerivado], $detalleActual[$campoDerivado]);
                    }
                    if (self::encode($detalleGuardado) !== self::encode($detalleActual)) {
                        throw new RuntimeException('El detalle u otros datos fiscales de la factura cambiaron. Revísela antes de continuar.');
                    }
                    if ((string)$record['emisor_cuit'] !== (string)$model['emisor']['cuit']) {
                        $registroNuevo = $record;
                        $registroNuevo['emisor_cuit'] = $model['emisor']['cuit'];
                        $bloqueoNuevo = self::lock($pdo, $registroNuevo);
                    }
                    $q = $pdo->prepare("UPDATE comprobantes_arca SET emisor_cuit = ?, receptor_tipo_documento = ?, receptor_numero_documento = ?, receptor_condicion_iva = ?, datos_emisor = ?, datos_receptor = ?, detalle_comprobante = ?, solicitud_arca = NULL WHERE id = ? AND estado = 'pendiente' AND numero_comprobante IS NULL");
                    $q->execute([
                        $model['emisor']['cuit'], $model['receptor']['tipo_documento'],
                        $model['receptor']['numero_documento'], $model['receptor']['condicion_iva_arca'],
                        self::encode($model['emisor']), self::encode($model['receptor']),
                        self::encode($model['detalle']), (int)$record['id'],
                    ]);
                    if ($q->rowCount() !== 1) {
                        throw new RuntimeException('El intento cambió de estado. Vuelva a abrir la factura.');
                    }
                }
                $pdo->commit();
                $record = self::loadByInvoice($pdo, $idFactura);
                return self::conAvisoDesarrollo(self::procesarBloqueado($pdo, $record));
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $error;
            }
        } finally {
            if ($bloqueoNuevo !== null) {
                self::unlock($pdo, $bloqueoNuevo);
            }
            self::unlock($pdo, $bloqueo);
        }
    }

    public static function emitir(PDO $pdo, int $idFactura, string $claveOperacion, array $input): array
    {
        if (!self::habilitada()) {
            throw new RuntimeException('La emisión ARCA está deshabilitada. Active FACTURACION_ARCA_HABILITADA=1 para habilitarla.');
        }
        if (!preg_match('/^[a-f0-9]{32}$/D', $claveOperacion)) {
            throw new RuntimeException('La clave de operación ARCA no es válida. Actualice la página e intente nuevamente.');
        }

        $invoice = self::loadInvoice($pdo, $idFactura);
        if (!$invoice) {
            throw new RuntimeException('No se encontró la factura de venta.');
        }
        if ((int)$invoice['id_estado'] !== 3) {
            throw new RuntimeException('La factura debe guardarse como definitiva antes de emitirla en ARCA.');
        }

        $existing = self::loadByInvoice($pdo, $idFactura);
        if ($existing) {
            if (!hash_equals((string)$existing['clave_operacion'], $claveOperacion)) {
                throw new RuntimeException('Esta factura ya tiene un intento ARCA. Consulte su estado antes de continuar.');
            }
            $esConflictoLocal = $existing['estado'] === 'rechazado'
                && strpos((string)$existing['ultimo_error'], 'Conflicto de numeración local para el comprobante propuesto ') === 0;
            if (($existing['estado'] === 'pendiente' || $esConflictoLocal) && $existing['numero_comprobante'] === null) {
                $eleccion = $input['eleccion_datos'] ?? null;
                $huella = $input['huella_datos'] ?? null;
                if (!is_string($eleccion) || !is_string($huella)) {
                    throw new RuntimeException('Vuelva al detalle de la factura para revisar sus datos antes de continuar.');
                }
                return self::aplicarComparacionPendiente($pdo, $idFactura, $eleccion, $huella);
            }
            return self::conAvisoDesarrollo(self::procesar($pdo, $existing));
        }

        $model = self::prepare($pdo, $invoice, $input);
        $homologacion = self::homologacion();

        $byKey = $pdo->prepare(
            'SELECT id_factura_venta FROM comprobantes_arca
             WHERE homologacion = ? AND emisor_cuit = ? AND clave_operacion = ?'
        );
        $byKey->execute([$homologacion, $model['emisor']['cuit'], $claveOperacion]);
        $otherInvoice = $byKey->fetchColumn();
        if ($otherInvoice !== false && (int)$otherInvoice !== $idFactura) {
            throw new RuntimeException('La clave de operación ya está asociada a otra factura. No se iniciará un segundo envío.');
        }

        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare(
                "INSERT INTO comprobantes_arca
                 (id_factura_venta, clave_operacion, homologacion, emisor_cuit, punto_venta,
                  tipo_comprobante, estado, fecha_comprobante, concepto, receptor_tipo_documento,
                  receptor_numero_documento, receptor_condicion_iva, fecha_servicio_desde,
                  fecha_servicio_hasta, fecha_vencimiento_pago, moneda, cotizacion, importe_total,
                  importe_neto, importe_no_gravado, importe_exento, importe_iva, importe_tributos,
                  datos_emisor, datos_receptor, detalle_comprobante, version_datos)
                 VALUES (?,?,?,?,?,?,'pendiente',
                         ?,?,?,?,?,?, ?,?,?,?,?,?, ?,?,?,?,?,?,?, 1)"
            );
            $insert->execute([
                $idFactura,
                $claveOperacion,
                $homologacion,
                $model['emisor']['cuit'],
                $model['punto_venta'],
                $model['tipo_comprobante'],
                $model['fecha_comprobante'],
                $model['concepto'],
                $model['receptor']['tipo_documento'],
                $model['receptor']['numero_documento'],
                $model['receptor']['condicion_iva_arca'],
                $model['fecha_servicio_desde'],
                $model['fecha_servicio_hasta'],
                $model['fecha_vencimiento_pago'],
                $model['moneda'],
                $model['cotizacion'],
                self::money($model['total_centavos']),
                self::money($model['neto_centavos']),
                self::money($model['no_gravado_centavos']),
                self::money($model['exento_centavos']),
                self::money($model['iva_centavos']),
                self::money($model['tributos_centavos']),
                self::encode($model['emisor']),
                self::encode($model['receptor']),
                self::encode($model['detalle']),
            ]);
            $idComprobante = (int)$pdo->lastInsertId();

            $insertIva = $pdo->prepare(
                'INSERT INTO comprobantes_arca_iva
                 (id_comprobante_arca, codigo_arca, base_imponible, importe) VALUES (?,?,?,?)'
            );
            foreach ($model['iva_por_codigo'] as $codigo => $montos) {
                $insertIva->execute([
                    $idComprobante,
                    $codigo,
                    self::money($montos['base']),
                    self::money($montos['importe']),
                ]);
            }
            $insertTributo = $pdo->prepare(
                'INSERT INTO comprobantes_arca_tributos
                 (id_comprobante_arca, codigo_arca, descripcion, base_imponible, alicuota, importe, referencia_regimen)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($model['detalle']['tributos'] as $tributo) {
                $insertTributo->execute([
                    $idComprobante, $tributo['codigo_arca'], $tributo['descripcion'],
                    $tributo['base_imponible'], $tributo['alicuota'], $tributo['importe'], $tributo['referencia_regimen'],
                ]);
            }
            if (!empty($model['comprobantes_asociados'])) {
                $insertAsociado = $pdo->prepare(
                    'INSERT INTO comprobantes_arca_asociados
                     (id_comprobante_arca, id_comprobante_asociado) VALUES (?, ?)'
                );
                foreach ($model['comprobantes_asociados'] as $idAsociado) {
                    $insertAsociado->execute([$idComprobante, $idAsociado]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                $existing = self::loadByInvoice($pdo, $idFactura);
                if ($existing && hash_equals((string)$existing['clave_operacion'], $claveOperacion)) {
                    throw new RuntimeException('La factura ya tiene un intento de emisión. Abra su detalle y revise el estado antes de continuar.');
                }
                throw new RuntimeException(
                    $existing
                        ? 'Esta factura ya tiene un intento ARCA asociado. Actualice la página y consulte su estado.'
                        : 'La clave de operación ya está asociada a otro comprobante. Actualice la página antes de continuar.',
                    0,
                    $e
                );
            }
            throw $e;
        }

        return self::conAvisoDesarrollo(self::procesar($pdo, self::loadById($pdo, $idComprobante)));
    }

    private static function procesar(PDO $pdo, array $record): array
    {
        if (!$record) {
            throw new RuntimeException('No se pudo cargar el intento ARCA guardado.');
        }
        $lock = self::lock($pdo, $record);
        try {
            $record = self::loadById($pdo, (int)$record['id']);
            if (!$record) {
                throw new RuntimeException('No se encontró el intento ARCA después de obtener el bloqueo.');
            }
            return self::procesarBloqueado($pdo, $record);
        } finally {
            self::unlock($pdo, $lock);
        }
    }

    private static function procesarBloqueado(PDO $pdo, array $record, $billing = null): array
    {
        if ($record['estado'] === 'autorizado') {
            return ['estado' => 'autorizado', 'mensaje' => 'La factura ya está autorizada en ARCA.', 'id' => (int)$record['id']];
        }
        if (in_array($record['estado'], ['enviando', 'incierto'], true)) {
            if (!self::permiteRecuperar($record)) {
                throw new RuntimeException('El intento pertenece a otro ambiente o la emisión está deshabilitada.');
            }
            return self::recuperarBloqueado($pdo, $record, $billing ?? self::billing($record));
        }
        if ($record['estado'] === 'descartado') {
            throw new RuntimeException('Este intento fue descartado.');
        }
        if ($record['estado'] === 'rechazado') {
            $localNumberConflict = $record['numero_comprobante'] === null
                && strpos((string)$record['ultimo_error'], 'Conflicto de numeración local para el comprobante propuesto ') === 0;
            if (!$localNumberConflict) {
                return ['estado' => 'rechazado', 'mensaje' => 'ARCA rechazó el comprobante. No se reenviará con los mismos datos.', 'id' => (int)$record['id']];
            }
            $q = $pdo->prepare(
                "UPDATE comprobantes_arca
                 SET estado = 'pendiente', ultimo_error = NULL
                 WHERE id = ? AND estado = 'rechazado' AND numero_comprobante IS NULL"
            );
            $q->execute([(int)$record['id']]);
            if ($q->rowCount() !== 1) {
                throw new RuntimeException('No se pudo reabrir el intento que nunca se envió a ARCA.');
            }
            $record = self::loadById($pdo, (int)$record['id']);
        }

        try {
            $billing = $billing ?? self::billing($record);
            $detalle = json_decode((string)$record['detalle_comprobante'], true, 512, JSON_THROW_ON_ERROR);
            if ($billing instanceof FacturacionExportacionARCA) {
                $billing->comprobarPermisos($detalle['exportacion']['permisos'] ?? []);
            } elseif (!empty($detalle['tributos'])) {
                $codigosVigentes = [];
                foreach (self::listResponse($billing->GetTaxTypes()) as $tipoTributo) {
                    $desde = (string)self::field($tipoTributo, 'FchDesde', '');
                    $hasta = (string)self::field($tipoTributo, 'FchHasta', '');
                    $fechaFiscal = str_replace('-', '', (string)$record['fecha_comprobante']);
                    if (($desde === '' || $desde <= $fechaFiscal)
                        && ($hasta === '' || strtoupper($hasta) === 'NULL' || $hasta >= $fechaFiscal)) {
                        $codigosVigentes[(int)self::field($tipoTributo, 'Id', 0)] = true;
                    }
                }
                foreach ($detalle['tributos'] as $tributo) {
                    if (!isset($codigosVigentes[(int)$tributo['codigo_arca']])) {
                        throw new RuntimeException('El código de tributo configurado no está vigente en el catálogo de ARCA.');
                    }
                }
            }
            $lastVoucher = self::ultimoNumero($billing, $record);
        } catch (Throwable $e) {
            self::saveError($pdo, (int)$record['id'], $e->getMessage());
            return [
                'estado' => 'pendiente',
                'mensaje' => 'No se pudo preparar el envío ARCA: ' . $e->getMessage(),
                'id' => (int)$record['id'],
            ];
        }

        if ($lastVoucher < 0 || $lastVoucher >= 99999999) {
            $message = 'El punto de venta ya alcanzó el máximo de numeración admitido para este tipo de comprobante.';
            self::saveError($pdo, (int)$record['id'], $message);
            return ['estado' => 'pendiente', 'mensaje' => $message, 'id' => (int)$record['id']];
        }

        $number = $lastVoucher + 1;
        $idSolicitudExportacion = self::nuevoIdExportacion($pdo, $record, $billing);
        $payload = self::payload($pdo, $record, $number, $idSolicitudExportacion);
        $propuesto = $record;
        $propuesto['numero_comprobante'] = $number;
        foreach (self::pendientesDelNumero($pdo, $propuesto) as $otro) {
            if ($otro['estado'] === 'autorizado') {
                $mensaje = 'Conflicto de numeración local para el comprobante propuesto ' . (int)$record['punto_venta'] . '-' . $number . '.';
                $consulta = $pdo->prepare("UPDATE comprobantes_arca SET solicitud_arca = ?, ultimo_error = ?
                    WHERE id = ? AND estado = 'pendiente' AND numero_comprobante IS NULL");
                $consulta->execute([self::encode($payload), $mensaje, $record['id']]);
                return ['estado' => 'pendiente', 'mensaje' => $mensaje, 'id' => (int)$record['id']];
            }
        }
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare(
                "UPDATE comprobantes_arca
                 SET numero_comprobante = ?, solicitud_arca = ?, estado = 'enviando',
                     ultimo_error = NULL, fecha_ultimo_envio = NOW()
                 WHERE id = ? AND estado = 'pendiente' AND numero_comprobante IS NULL"
            );
            $q->execute([$number, self::encode($payload), $record['id']]);
            if ($q->rowCount() !== 1) {
                throw new RuntimeException('El intento ARCA cambió de estado antes de reservar su número.');
            }
            $q = $pdo->prepare('UPDATE facturas_venta SET numero = ? WHERE id = ?');
            $q->execute([
                str_pad((string)$record['punto_venta'], 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)$number, 8, '0', STR_PAD_LEFT),
                $record['id_factura_venta'],
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                $message = 'Conflicto de numeración local para el comprobante propuesto '
                    . (int)$record['punto_venta'] . '-' . $number . '. No se envió a ARCA; requiere revisión.';
                $q = $pdo->prepare(
                    "UPDATE comprobantes_arca
                     SET estado = 'pendiente', solicitud_arca = ?, ultimo_error = ?
                     WHERE id = ? AND estado = 'pendiente' AND numero_comprobante IS NULL"
                );
                $q->execute([self::encode($payload), $message, $record['id']]);
                return [
                    'estado' => 'pendiente',
                    'mensaje' => $message,
                    'id' => (int)$record['id'],
                ];
            }
            throw $e;
        }

        $record['numero_comprobante'] = $number;
        return self::enviarSolicitudGuardada($pdo, $record, $billing, $payload);
    }

    private static function nuevoIdExportacion(PDO $pdo, array $record, $billing): int
    {
        $idSolicitudExportacion = 0;
        if ($billing instanceof FacturacionExportacionARCA) {
            $qUltimoId = $pdo->prepare(
                'SELECT COALESCE(MAX(CAST(JSON_UNQUOTE(JSON_EXTRACT(solicitud_arca, "$.Id")) AS UNSIGNED)), 0)
                 FROM comprobantes_arca WHERE homologacion = ? AND emisor_cuit = ?
                   AND tipo_comprobante IN (19, 20, 21) AND solicitud_arca IS NOT NULL'
            );
            $qUltimoId->execute([(int)$record['homologacion'], $record['emisor_cuit']]);
            $idSolicitudExportacion = max((int)$qUltimoId->fetchColumn(), $billing->ultimoIdSolicitud()) + 1;
        }
        return $idSolicitudExportacion;
    }

    private static function handleVoucherResponse(PDO $pdo, array $record, $response): array
    {
        $detail = self::field(self::field($response, 'FeDetResp', null), 'FECAEDetResponse', null);
        $cae = (string)self::field($detail, 'CAE', '');
        $observations = self::field($detail, 'Observaciones', null);
        $errors = self::field($response, 'Errors', null);
        $summary = [
            'resultado' => self::field($detail, 'Resultado', ''),
            'observaciones' => $observations,
            'errores' => $errors,
        ];
        if (isset($response->WSFEX)) {
            $summary['wsfex'] = $response->WSFEX;
        } else {
            $cabecera = self::field($response, 'FeCabResp');
            if ((int)self::field($cabecera, 'CbteTipo') !== (int)$record['tipo_comprobante']
                || (int)self::field($cabecera, 'PtoVta') !== (int)$record['punto_venta']
                || (string)self::field($cabecera, 'Cuit') !== (string)$record['emisor_cuit']
                || (int)self::field($detail, 'CbteDesde') !== (int)$record['numero_comprobante']
                || (int)self::field($detail, 'CbteHasta') !== (int)$record['numero_comprobante']) {
                $mensaje = 'ARCA no confirmó el resultado para el número enviado. ' . self::responseMessage($summary);
                self::setState($pdo, (int)$record['id'], 'incierto', $mensaje, $summary);
                return ['estado' => 'incierto', 'mensaje' => $mensaje, 'id' => (int)$record['id']];
            }
        }

        if ($cae !== '' && $summary['resultado'] === 'A') {
            $reproceso = self::field(self::field($response, 'FeCabResp'), 'Reproceso');
            if (isset($response->WSFEX)) {
                $reproceso = self::field(self::field($response->WSFEX, 'FEXResultAuth'), 'Reproceso');
            }
            if ($reproceso !== 'N') {
                // Un CAE devuelto al reprocesar puede pertenecer a un intento anterior del mismo número.
                foreach (self::pendientesDelNumero($pdo, $record) as $intento) {
                    if ((int)$intento['id'] !== (int)$record['id']) {
                        $mensaje = 'ARCA informó un CAE para un número con varios intentos. Consulte para identificar la factura.';
                        self::setState($pdo, (int)$record['id'], 'incierto', $mensaje, $summary);
                        return ['estado' => 'incierto', 'mensaje' => $mensaje, 'id' => (int)$record['id']];
                    }
                }
            }
            self::authorize(
                $pdo,
                $record,
                $cae,
                self::dateValue(self::field($detail, 'CAEFchVto', '')),
                $summary
            );
            return ['estado' => 'autorizado', 'mensaje' => 'El comprobante fue autorizado por ARCA.', 'id' => (int)$record['id']];
        }

        $message = self::responseMessage($summary);
        $state = 'incierto';
        if ($cae === '' && $summary['resultado'] === 'R' && !self::errorNumeracion($message)) {
            $state = 'rechazado';
        }
        self::setState($pdo, (int)$record['id'], $state, $message, $summary);
        $mensajeUsuario = 'ARCA no confirmó la autorización. El intento queda pendiente de confirmación.';
        if ($state === 'rechazado') {
            $mensajeUsuario = 'ARCA rechazó el comprobante: ' . $message;
        }
        return ['estado' => $state, 'mensaje' => $mensajeUsuario, 'id' => (int)$record['id']];
    }

    private static function prepare(PDO $pdo, array $invoice, array $input): array
    {
        $letter = strtoupper(trim((string)$invoice['letra']));
        $typeName = self::normalize((string)$invoice['tipo_comprobante']);
        $voucherTypeCode = (int)$invoice['id_tipo_comprobante'];
        if ($voucherTypeCode >= 1001) {
            $voucherTypeCode -= 1000;
        }
        $datosTipo = self::datosTipoComprobante($voucherTypeCode);
        if ($letter !== $datosTipo['letra']) {
            throw new RuntimeException('La clase del comprobante no coincide con su codigo ARCA.');
        }
        $isExport = $datosTipo['exportacion'];
        $isFce = $datosTipo['fce'];
        $isNote = $datosTipo['clase_nota'] !== '';
        $isFceInvoice = $isFce && !$isNote;
        $datosNotaElegidos = [];
        if ($isNote) {
            $idOrigen = filter_var($input['comprobante_origen'] ?? null, FILTER_VALIDATE_INT);
            if ($idOrigen === false || $idOrigen < 1) {
                throw new RuntimeException('Seleccione una factura de origen válida para la nota.');
            }
            $origenFiscal = self::loadById($pdo, (int)$idOrigen);
            if (!$origenFiscal || $origenFiscal['estado'] !== 'autorizado'
                || (int)$origenFiscal['tipo_comprobante'] !== $datosTipo['factura']
                || (int)$origenFiscal['id_empresa'] !== (int)$invoice['id_empresa']) {
                throw new RuntimeException('La nota requiere una factura autorizada de la misma empresa y familia de comprobantes.');
            }
            $emisorOrigen = json_decode((string)$origenFiscal['datos_emisor'], true, 512, JSON_THROW_ON_ERROR);
            $receptorOrigen = json_decode((string)$origenFiscal['datos_receptor'], true, 512, JSON_THROW_ON_ERROR);
            $detalleOrigen = json_decode((string)$origenFiscal['detalle_comprobante'], true, 512, JSON_THROW_ON_ERROR);
            if (!empty($detalleOrigen['tributos'])) {
                throw new RuntimeException('La factura original tiene percepciones. Falta definir el tratamiento de esos regímenes en sus notas antes de emitir el ajuste.');
            }
            foreach (['razon_social', 'domicilio', 'condicion_iva', 'cuit', 'email'] as $campoOrigen) {
                $campoFactura = $campoOrigen;
                if ($campoOrigen === 'domicilio') {
                    $campoFactura = 'direccion';
                }
                $invoice['emisor_' . $campoFactura] = $emisorOrigen[$campoOrigen] ?? '';
                $invoice['receptor_' . $campoFactura] = $receptorOrigen[$campoOrigen] ?? '';
            }
            $invoice['emisor_iibb'] = $emisorOrigen['ingresos_brutos'] ?? '';
            $invoice['emisor_fecha_inicio_actividades'] = $emisorOrigen['fecha_inicio_actividades'] ?? '';
            $invoice['modalidad_factura_a'] = $emisorOrigen['modalidad_factura_a'] ?? 'comun';
            $invoice['emisor_cbu'] = $emisorOrigen['cbu'] ?? '';
            $invoice['receptor_cuit'] = (string)$origenFiscal['receptor_numero_documento'];
            $condicionOrigen = self::condicionesIvaReceptorArca()[(int)$origenFiscal['receptor_condicion_iva']] ?? null;
            if ($condicionOrigen !== null) {
                $invoice['receptor_condicion_iva'] = $condicionOrigen['descripcion'];
            }
            if ($datosTipo['factura'] === 51) {
                $invoice['modalidad_factura_a'] = 'retencion';
            }
            $invoice['receptor_tipo_documento_configurado'] = null;
            if ((int)$origenFiscal['receptor_tipo_documento'] !== 99) {
                $invoice['receptor_tipo_documento_configurado'] = (int)$origenFiscal['receptor_tipo_documento'];
            }
            $invoice['moneda'] = (string)$origenFiscal['moneda'];
            $invoice['cotizacion'] = (float)$origenFiscal['cotizacion'];
            $datosNotaRecibidos = $input['datos_nota'] ?? [];
            if (!is_array($datosNotaRecibidos)) {
                throw new RuntimeException('Los datos elegidos para la nota no son válidos.');
            }
            $idsAsociados = $input['comprobantes_asociados'] ?? null;
            if (!is_array($idsAsociados)) {
                throw new RuntimeException('La selección de facturas asociadas no es válida.');
            }
            $datosAsociados = [];
            $idsVerificados = [];
            foreach ($idsAsociados as $idAsociado) {
                if ((!is_string($idAsociado) && !is_int($idAsociado))
                    || !filter_var($idAsociado, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                    throw new RuntimeException('La selección de facturas asociadas no es válida.');
                }
                $idsVerificados[(int)$idAsociado] = (int)$idAsociado;
            }
            foreach ($idsVerificados as $idAsociado) {
                $asociado = self::loadById($pdo, $idAsociado);
                if (!$asociado || $asociado['estado'] !== 'autorizado') {
                    throw new RuntimeException('Una factura asociada ya no está autorizada.');
                }
                $datosAsociados[] = [
                    'emisor' => json_decode((string)$asociado['datos_emisor'], true, 512, JSON_THROW_ON_ERROR),
                    'receptor' => json_decode((string)$asociado['datos_receptor'], true, 512, JSON_THROW_ON_ERROR),
                ];
            }
            $datosNotaElegidos = resolverDatosNotaVenta($datosAsociados, $datosNotaRecibidos);
            foreach ($datosNotaElegidos as $parte => $camposElegidos) {
                foreach ($camposElegidos as $campo => $valor) {
                    $campoFactura = $campo;
                    if ($campo === 'domicilio') {
                        $campoFactura = 'direccion';
                    } elseif ($campo === 'ingresos_brutos') {
                        $campoFactura = 'iibb';
                    }
                    if ($parte === 'emisor' && $campo === 'modalidad_factura_a') {
                        $invoice['modalidad_factura_a'] = $valor;
                    } else {
                        $invoice[$parte . '_' . $campoFactura] = $valor;
                    }
                }
            }
        }
        $exportData = null;
        if ($isExport) {
            $exportData = FacturacionExportacionARCA::validarDatos(
                json_decode((string)($invoice['datos_exportacion'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR),
                true,
                (string)($invoice['condicion_venta'] ?? ''),
                $voucherTypeCode
            );
        }

        $issuerConditionId = self::condicionIvaArca((int)$invoice['emisor_condicion_iva_id'], (string)($invoice['emisor_condicion_iva'] ?? ''));
        $modalidadA = (string)($invoice['modalidad_factura_a'] ?? 'comun');
        $leyendaFacturaA = '';
        if (!$isExport && !$isFce && $letter === 'A') {
            if (!isset(self::modalidadesFacturaA()[$modalidadA])) {
                throw new RuntimeException('Revise la modalidad de factura A configurada para la empresa.');
            }
            if (($modalidadA === 'retencion') !== ($datosTipo['factura'] === 51)) {
                throw new RuntimeException('El tipo de factura A no corresponde a la modalidad configurada para la empresa.');
            }
            if ($modalidadA === 'cbu') {
                if (!preg_match('/^[0-9]{22}$/D', (string)($invoice['emisor_cbu'] ?? ''))) {
                    throw new RuntimeException('La factura A con CBU informada requiere configurar el CBU del emisor.');
                }
                $leyendaFacturaA = 'Pago en CBU informada';
            } elseif ($modalidadA === 'retencion') {
                $leyendaFacturaA = 'Operación sujeta a retención';
            }
        }
        if (!$isExport && (($issuerConditionId === 1 && $letter === 'C') || (in_array($issuerConditionId, [4, 6, 13, 16], true) && $letter !== 'C'))) {
            throw new RuntimeException('La letra del comprobante no coincide con la condición fiscal de la empresa emisora.');
        }
        if (!in_array($issuerConditionId, [1, 4, 6, 13, 16], true)) {
            throw new RuntimeException('La condición fiscal de la empresa emisora no está configurada para emitir por ARCA.');
        }

        $cuitEmisor = self::digits((string)$invoice['emisor_cuit']);
        if (!self::validCuit($cuitEmisor)) {
            throw new RuntimeException('Complete un CUIT válido en la ficha de la empresa emisora antes de emitir.');
        }
        // Modo desarrollador: informa el comprobante con el CUIT de testing del
        // certificado homologación, sin importar qué empresa lo emita.
        $cuitArca = self::cuitDesarrolloForzado() ?? $cuitEmisor;
        if (trim((string)$invoice['emisor_razon_social']) === ''
            || trim((string)$invoice['emisor_direccion']) === ''
            || trim((string)($invoice['emisor_iibb'] ?? '')) === ''
            || empty($invoice['emisor_fecha_inicio_actividades'])) {
            throw new RuntimeException('Complete razón social, domicilio, Ingresos Brutos y fecha de inicio de actividades de la empresa emisora.');
        }
        self::validDate((string)$invoice['emisor_fecha_inicio_actividades'], 'fecha de inicio de actividades del emisor');
        $pointOfSale = self::parsePointOfSale((string)$invoice['numero']);
        if ($pointOfSale < 1 || $pointOfSale > 99998) {
            throw new RuntimeException('El punto de venta de la factura debe estar entre 1 y 99998.');
        }
        $configuredType = $pdo->prepare(
            'SELECT p.emision_tipo
             FROM arca_puntos_venta p
             INNER JOIN arca_punto_venta_tipos t ON t.id_punto_venta = p.id
             WHERE p.id_empresa = ? AND p.numero = ? AND p.bloqueado = 0
               AND p.fecha_baja IS NULL AND t.codigo_tipo_comprobante = ?'
        );
        $configuredType->execute([(int)$invoice['id_empresa'], $pointOfSale, $voucherTypeCode]);
        $modalidadPunto = $configuredType->fetchColumn();
        if ($modalidadPunto === false) {
            throw new RuntimeException('El punto de venta y el tipo de comprobante deben estar configurados para esta empresa antes de emitir por ARCA.');
        }
        self::validarTipoServicioPunto($voucherTypeCode, (string)$modalidadPunto);

        $date = self::validDate((string)$invoice['fecha_emitida'], 'fecha de emisión');
        if (strtotime($date) > strtotime(date('Y-m-d'))) {
            throw new RuntimeException('La fecha de emisión no puede ser futura.');
        }

        $concept = filter_var($input['concepto_arca'] ?? $invoice['concepto_arca'] ?? null, FILTER_VALIDATE_INT);
        if ($isExport) {
            $concept = 1;
            if ($exportData['tipo'] === 2) {
                $concept = 2;
            }
        }
        if (!in_array($concept, [1, 2, 3], true)) {
            throw new RuntimeException('Seleccione si la factura corresponde a productos, servicios o ambos.');
        }
        $serviceFrom = $serviceTo = $paymentDue = null;
        if (!$isExport && $concept !== 1) {
            $serviceFrom = self::validDate((string)($input['fecha_servicio_desde'] ?? $invoice['fecha_servicio_desde'] ?? ''), 'inicio del período de servicio');
            $serviceTo = self::validDate((string)($input['fecha_servicio_hasta'] ?? $invoice['fecha_servicio_hasta'] ?? ''), 'fin del período de servicio');
            if ($serviceFrom > $serviceTo) {
                throw new RuntimeException('El inicio del período de servicio no puede ser posterior al fin.');
            }
        }
        if (!$isExport && ($isFceInvoice || $concept !== 1) && !($isFce && $isNote)) {
            $paymentDueRaw = $isFceInvoice
                ? (string)($invoice['fce_fecha_vencimiento'] ?? $input['fecha_vencimiento_pago'] ?? '')
                : (string)($input['fecha_vencimiento_pago'] ?? $invoice['fecha_vencimiento_pago'] ?? '');
            $paymentDue = self::validDate($paymentDueRaw, 'vencimiento de pago');
            if ($paymentDue < $date) {
                throw new RuntimeException('El vencimiento de pago no puede ser anterior a la fecha de emisión.');
            }
        }

        if ($isExport) {
            $paymentDue = $exportData['fecha_pago'];
            if ($paymentDue === '') {
                $paymentDue = null;
            } elseif ($paymentDue < $date) {
                throw new RuntimeException('La fecha de pago de exportación no puede ser anterior a la emisión.');
            }
        }

        $fceData = null;
        if ($isFce && $isNote) {
            $anulacion = $input['fce_anulacion'] ?? null;
            if (!is_string($anulacion) || !in_array($anulacion, ['S', 'N'], true)) {
                throw new RuntimeException('Indique si la factura FCE fue rechazada por el comprador.');
            }
            if ($anulacion === 'S' && $datosTipo['clase_nota'] !== 'credito') {
                throw new RuntimeException('Para anular una factura FCE rechazada por el comprador debe emitir una nota de crédito.');
            }
            $fceData = ['anulacion' => $anulacion];
        }
        if ($isFceInvoice) {
            $fceCbu = preg_replace('/\D+/', '', (string)($invoice['fce_cbu'] ?? ''));
            $fceAlias = trim((string)($invoice['fce_alias_cbu'] ?? ''));
            $fceTransfer = strtoupper(trim((string)($invoice['fce_transferencia'] ?? '')));
            if (($fceCbu !== '' && !preg_match('/^\d{22}$/D', $fceCbu))
                || ($fceAlias !== '' && !preg_match('/^[A-Za-z0-9.-]{6,20}$/D', $fceAlias))
                || ($fceCbu === '' && $fceAlias === '')) {
                throw new RuntimeException('Configure un CBU de 22 dígitos y/o un alias CBU válido para la empresa emisora.');
            }
            if ($fceTransfer !== 'SCA' && $fceTransfer !== 'ADC') {
                throw new RuntimeException('Seleccione Sistema de Circulación Abierta o Agente de Depósito Colectivo.');
            }
            $leyendaTransferencia = $fceTransfer === 'SCA'
                ? 'Luego de su aceptación tácita o expresa, esta Factura de Crédito Electrónica MiPyMEs será transmitida al Sistema de Circulación Abierta para Facturas de Crédito Electrónicas MiPyMEs, para su circulación y negociación, incluso en los Mercados de Valores, en este caso, a través de un Agente de Depósito Colectivo o agentes que cumplan similares funciones.'
                : ($fceTransfer === 'ADC'
                    ? 'Luego de su aceptación tácita o expresa, esta Factura de Crédito Electrónica MiPyMEs será transmitida a un Agente de Depósito Colectivo o agentes que cumplan similares funciones, en los términos del artículo 16 de la Ley N° 27.440.'
                    : '');
            $fceData = [
                'cbu' => $fceCbu,
                'alias_cbu' => $fceAlias,
                'transferencia' => $fceTransfer,
                'leyenda_transferencia' => $leyendaTransferencia,
            ];
        }

        $conditionId = (int)$invoice['receptor_condicion_iva_id'];
        $receiverVat = self::condicionIvaArca($conditionId, (string)($invoice['receptor_condicion_iva'] ?? ''));
        if (!$isExport && $receiverVat === null) {
            throw new RuntimeException('La condición IVA del cliente no tiene una correspondencia ARCA confirmada. Actualice su ficha antes de emitir.');
        }
        if (($isExport || $receiverVat !== 5) && (trim((string)$invoice['receptor_razon_social']) === ''
            || trim((string)($invoice['receptor_direccion'] ?? '')) === '')) {
            throw new RuntimeException('Complete razón social y domicilio del cliente antes de emitir.');
        }
        $receiverDocument = self::digits((string)$invoice['receptor_cuit']);
        if ($receiverDocument !== '' && preg_match('/^0+$/D', $receiverDocument)) {
            $receiverDocument = '';
        }
        if ($isExport) {
            $receiverVat = 0;
            $receiverDocumentType = 99;
            $receiverDocument = '0';
            if ($exportData['cuit_pais'] !== '') {
                $receiverDocumentType = 80;
                $receiverDocument = $exportData['cuit_pais'];
            }
        } elseif (self::validarTipoDocumento($invoice['receptor_tipo_documento_configurado'] ?? null) !== null) {
            $receiverDocumentType = self::validarTipoDocumento($invoice['receptor_tipo_documento_configurado']);
            $documentoOriginal = trim((string)$invoice['receptor_cuit']);
            if (preg_match('/[^0-9 .-]/D', $documentoOriginal)) {
                throw new RuntimeException('WSFE requiere un número de documento numérico. Para este cliente registre un CUIT, CUIL, CDI u otra identificación numérica admitida.');
            }
            if ($receiverDocument === '' || strlen($receiverDocument) > 11
                || (in_array($receiverDocumentType, [80, 86, 87], true) && !self::validCuit($receiverDocument))
                || ($receiverDocumentType === 96 && strlen($receiverDocument) > 8)) {
                throw new RuntimeException('La identificación del cliente no corresponde al tipo de documento configurado.');
            }
        } elseif (strlen($receiverDocument) === 11 && self::validCuit($receiverDocument)) {
            $receiverDocumentType = 80;
        } elseif (strlen($receiverDocument) >= 1 && strlen($receiverDocument) <= 8 && $receiverVat === 5) {
            $receiverDocumentType = 96;
        } elseif ($receiverDocument === '' && $receiverVat === 5) {
            $receiverDocument = '0';
            $receiverDocumentType = 99;
        } else {
/*             $receiverDocumentType = 99;
            $receiverDocument = '0'; */
            throw new RuntimeException('El documento del cliente debe ser un CUIT válido o, para consumidor final, un DNI válido.');        
            }
        if ($letter === 'A' && (!in_array($receiverVat, [1, 6, 13, 16], true) || $receiverDocumentType !== 80)) {
            throw new RuntimeException('Una factura A requiere un receptor inscripto o monotributista con CUIT válido.');
        }
        if (!$isExport && $receiverVat !== 5 && $receiverDocumentType !== 80) {
            throw new RuntimeException('Para la condición IVA seleccionada, el receptor debe identificarse con CUIT.');
        }
        if (!$isExport && !in_array($letter, self::condicionesIvaReceptorArca()[$receiverVat]['letras'] ?? [], true)) {
            throw new RuntimeException('La condición IVA del receptor no corresponde a la clase de comprobante seleccionada.');
        }

        $associatedIds = [];
        $associatedDetails = [];
        if ($isNote) {
            foreach ((array)($input['comprobantes_asociados'] ?? []) as $rawId) {
                $associatedId = filter_var($rawId, FILTER_VALIDATE_INT);
                if ($associatedId === false || $associatedId < 1) {
                    throw new RuntimeException('La selección de comprobantes asociados no es válida.');
                }
                $associatedIds[] = (int)$associatedId;
            }
            $associatedIds = array_values(array_unique($associatedIds));
            if (!$associatedIds) {
                throw new RuntimeException('Seleccione al menos una factura autorizada para asociar a la nota.');
            }
            if ($isFce && count($associatedIds) !== 1) {
                throw new RuntimeException('La nota FCE debe asociarse a una única factura de crédito electrónica.');
            }
            $marks = implode(',', array_fill(0, count($associatedIds), '?'));
            $qAssociated = $pdo->prepare(
                "SELECT id, tipo_comprobante, estado, homologacion, emisor_cuit,
                        receptor_numero_documento, datos_receptor, punto_venta, numero_comprobante, fecha_comprobante
                 FROM comprobantes_arca WHERE id IN ($marks)"
            );
            $qAssociated->execute($associatedIds);
            $associatedRows = $qAssociated->fetchAll(PDO::FETCH_ASSOC);
            if (count($associatedRows) !== count($associatedIds)) {
                throw new RuntimeException('Una factura asociada ya no está disponible.');
            }
            foreach ($associatedRows as $associatedRow) {
                $associatedType = (int)$associatedRow['tipo_comprobante'];
                if ($associatedRow['estado'] !== 'autorizado'
                    || (int)$associatedRow['homologacion'] !== self::homologacion()
                    || (string)$associatedRow['emisor_cuit'] !== $cuitArca
                    || self::digits((string)$associatedRow['receptor_numero_documento']) !== $receiverDocument
                    || $associatedType !== $datosTipo['factura']
                    || empty($associatedRow['numero_comprobante'])) {
                    throw new RuntimeException('Las facturas asociadas deben estar autorizadas y tener la misma letra y CUIT receptor que la nota.');
                }
                if ($isExport) {
                    $receptorAsociado = json_decode((string)$associatedRow['datos_receptor'], true, 512, JSON_THROW_ON_ERROR);
                    if ((string)($receptorAsociado['id_impositivo'] ?? '') !== $exportData['id_impositivo']
                        || (string)($receptorAsociado['razon_social'] ?? '') !== (string)$invoice['receptor_razon_social']) {
                        throw new RuntimeException('La nota E debe conservar la identificación del comprador de la factura asociada.');
                    }
                }
                if ((string)$associatedRow['fecha_comprobante'] > $date) {
                    throw new RuntimeException('La fecha de la nota no puede ser anterior a la factura asociada.');
                }
                $associatedDetails[] = [
                    'id' => (int)$associatedRow['id'],
                    'tipo' => $associatedType,
                    'cuit' => (string)$associatedRow['emisor_cuit'],
                    'punto_venta' => (int)$associatedRow['punto_venta'],
                    'numero' => (int)$associatedRow['numero_comprobante'],
                    'fecha' => (string)$associatedRow['fecha_comprobante'],
                ];
            }
            $sourceId = filter_var($input['comprobante_origen'] ?? null, FILTER_VALIDATE_INT);
            $sourceMatch = null;
            foreach ($associatedDetails as $associatedDetail) {
                if ($sourceId !== false && $sourceId !== null && $associatedDetail['id'] === (int)$sourceId) {
                    $sourceMatch = $associatedDetail;
                    break;
                }
            }
            if (!$sourceMatch || (int)$sourceMatch['tipo'] !== $datosTipo['factura']
                || $sourceMatch['punto_venta'] !== $pointOfSale) {
                throw new RuntimeException('La factura de origen debe estar asociada y la nota debe conservar su punto de venta.');
            }
        } elseif (!empty($input['comprobantes_asociados'])) {
            throw new RuntimeException('Solo las notas de crédito/débito pueden asociar otras facturas.');
        }

        $activityId = self::validarActividadEmpresa(
            $pdo,
            (int)$invoice['id_empresa'],
            $invoice['actividad_arca_id'] ?? null,
            true
        );

        $currency = self::currency((string)$invoice['moneda']);
        $exchangeRate = (float)$invoice['cotizacion'];
        if ($currency === 'PES') {
            $exchangeRate = 1;
        } elseif ($exchangeRate <= 0) {
            throw new RuntimeException('La cotización de la moneda debe ser mayor que cero.');
        }

        $columnaUnidadExportacion = '';
        if ($isExport) {
            $columnaUnidadExportacion = ', d.unidad_medida_exportacion';
        }
        $q = $pdo->prepare(
            "SELECT d.id, d.descripcion, d.ncm, d.cantidad, d.precio, d.subtotal,
                    d.porcentaje_descuento $columnaUnidadExportacion, cc.codigo AS concepto_codigo,
                    cc.descripcion AS concepto_text, COALESCE(d.tasa_iva, ti.tasa) AS tasa_iva,
                    ti.tasa AS tasa_concepto
             FROM facturas_venta_detalle d
             INNER JOIN conceptos_contables cc ON cc.id = d.id_concepto_contable
             LEFT JOIN tipos_iva ti ON ti.id = cc.id_alicuota_iva
             WHERE d.id_factura_venta = ? ORDER BY d.id"
        );
        $q->execute([(int)$invoice['id']]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            throw new RuntimeException('Agregue al menos un renglón antes de emitir la factura.');
        }

        $defaultNcm = '73.08.20.00';
        try {
            $qNcm = $pdo->query("SELECT valor FROM parametros WHERE id = 13");
            if ($qNcm && ($valNcm = $qNcm->fetchColumn()) !== false && trim((string)$valNcm) !== '') {
                $defaultNcm = trim((string)$valNcm);
            }
        } catch (Exception $e) {
            $defaultNcm = '73.08.20.00';
        }

        $ivaByCode = [];
        $items = [];
        $exemptCents = 0;
        $exportCents = 0;
        foreach ($rows as $row) {
            $unidadExportacion = null;
            if ($isExport) {
                $unidadExportacion = FacturacionExportacionARCA::validarUnidadItem($row['unidad_medida_exportacion'] ?? $exportData['unidad']);
            }
            $quantity = (float)$row['cantidad'];
            $discount = (float)($row['porcentaje_descuento'] ?? 0);
            // Los subtotales guardados ya son bases netas, también para los CA imputados.
            $netBaseCents = (int)round((float)$row['subtotal'] * 100);
            if ($quantity <= 0 || $netBaseCents < 0 || $discount < 0 || $discount > 100) {
                throw new RuntimeException('Hay un renglón con cantidad, importe o descuento inválido.');
            }
            $rate = 0.0;
            if (!$isExport && $letter !== 'C') {
                if ($row['tasa_concepto'] === null) {
                    throw new RuntimeException('Configure la alícuota de IVA del concepto contable antes de emitir.');
                }
                if ($row['tasa_iva'] === null) {
                    throw new RuntimeException('Configure la alícuota de IVA del concepto contable antes de emitir.');
                }
                $rate = (float)$row['tasa_iva'];
            }
            if (!$isExport && $letter !== 'C' && abs($rate) < 0.0001) {
                throw new RuntimeException(mensajeAlicuotaCeroPendiente());
            }
            if ($isExport) {
                $code = 0;
                $exportCents += $netBaseCents;
                $netPrice = (float)$row['precio'];
                if ($netPrice <= 0 && $discount < 100) {
                    $netPrice = round($netBaseCents / 100 / $quantity / (1 - $discount / 100), 6);
                }
                $itemBaseCents = $netBaseCents;
            } else {
                $code = self::aliquotCode($rate);
                if (!isset($ivaByCode[$code])) {
                    $ivaByCode[$code] = ['base' => 0, 'importe' => 0, 'tasa' => $rate];
                }
                $ivaByCode[$code]['base'] += $netBaseCents;
                $netPrice = ((float)$row['precio'] > 0) ? round((float)$row['precio'], 2) : 0;
                $itemBaseCents = $netBaseCents;
            }

            $projectCode = (string)($invoice['proyecto_codigo'] ?? '');
            $itemNcm = !empty($row['ncm']) && trim((string)$row['ncm']) !== '' ? trim((string)$row['ncm']) : $defaultNcm;
            $items[] = [
                'codigo' => (string)$row['concepto_codigo'],
                'ncm' => $itemNcm,
                'proyecto' => $projectCode,
                'concepto' => (string)$row['concepto_text'],
                'descripcion' => (string)($row['descripcion'] ?: $row['concepto_text']),
                'cantidad' => $quantity,
                'precio_unitario' => $netPrice,
                'descuento_porcentaje' => $discount,
                'base_imponible' => $itemBaseCents / 100,
                'total_item' => $netBaseCents / 100,
                'unidad_medida_exportacion' => $unidadExportacion,
                'codigo_iva_arca' => $code,
                'alicuota_iva' => $rate,
            ];
        }

        $ivaCents = 0;
        $netCents = 0;
        foreach ($ivaByCode as $code => &$amounts) {
            $t = (float)$amounts['tasa'];
            $netBaseCents = (int)$amounts['base'];
            $ivaPartCents = ($t > 0) ? (int)round($netBaseCents * $t / 100) : 0;
            $amounts['importe'] = $ivaPartCents;
            $ivaCents += $ivaPartCents;
            $netCents += $netBaseCents;
        }
        unset($amounts);

        $number = $receiverDocument;
        $companyCond = (string)$invoice['emisor_condicion_iva'];
        $receiverCond = (string)$invoice['receptor_condicion_iva'];
        $razonSocialReceptor = trim((string)$invoice['receptor_razon_social']);
        if ($razonSocialReceptor === '' && $receiverVat === 5) {
            $razonSocialReceptor = 'Consumidor final';
        }
        $relatedRemito = null;
        $remitoText = '';
        $remitoPoint = trim((string)($invoice['remito_punto_venta'] ?? ''));
        $remitoNumber = trim((string)($invoice['remito_numero'] ?? ''));
        if (($remitoPoint === '') !== ($remitoNumber === '')) {
            throw new RuntimeException('El Remito R relacionado debe incluir punto de venta y número.');
        }
        if ($remitoPoint !== '') {
            if ($isExport) {
                throw new RuntimeException('La asociación de Remito R a exportación requiere el circuito de remitos de exportación. Deje esos campos vacíos.');
            }
            $remitoPoint = filter_var($remitoPoint, FILTER_VALIDATE_INT);
            $remitoNumber = filter_var($remitoNumber, FILTER_VALIDATE_INT);
            if ($remitoPoint === false || $remitoPoint < 1 || $remitoPoint > 99998
                || $remitoNumber === false || $remitoNumber < 1 || $remitoNumber > 99999999) {
                throw new RuntimeException('El punto de venta o el número del Remito R relacionado no son válidos.');
            }
            $relatedRemito = [
                'tipo' => 91, // Remito R
                'punto_venta' => (int)$remitoPoint,
                'numero' => (int)$remitoNumber,
            ];
            $remitoText = str_pad((string)$remitoPoint, 4, '0', STR_PAD_LEFT)
                . '-' . str_pad((string)$remitoNumber, 8, '0', STR_PAD_LEFT);
        }

        $qPaymentConditions = $pdo->prepare(
            'SELECT fp.forma_pago
             FROM facturas_venta_condiciones_pago fvp
             INNER JOIN formas_pago fp ON fp.id = fvp.id_forma_pago
             WHERE fvp.id_factura_venta = ? ORDER BY fp.forma_pago'
        );
        $qPaymentConditions->execute([(int)$invoice['id']]);
        $paymentConditions = $qPaymentConditions->fetchAll(PDO::FETCH_COLUMN);
        if (!$paymentConditions && !empty($invoice['condicion_venta'])) {
            $paymentConditions = [(string)$invoice['condicion_venta']];
        }
        $consultaRegimenes = $pdo->prepare(
            "SELECT r.*, rf.id AS id_regimen, rf.anulado, rf.signo_vta,
                    rf.tipo_regimen_bejerman, rf.computo_venta_bejerman, rf.habilitado_bejerman, rf.codigo_tributo_arca
             FROM facturas_venta_retenciones r
             LEFT JOIN regimenes_facturacion rf ON rf.codigo = r.codigo
               AND COALESCE(rf.articulo, '') = COALESCE(r.articulo, '')
             WHERE r.id_factura_venta = ? ORDER BY r.id"
        );
        $consultaRegimenes->execute([(int)$invoice['id']]);
        $tributos = self::prepararTributosFactura($consultaRegimenes->fetchAll(PDO::FETCH_ASSOC), $isExport);
        $tributosCentavos = 0;
        foreach ($tributos as $tributo) {
            if ($tributo['codigo_arca'] === 13 && ($receiverVat !== 7 || $letter !== 'B')) {
                throw new RuntimeException('La percepción de IVA de sujeto no categorizado requiere el receptor y la clase B correspondientes.');
            }
            $tributosCentavos += (int)round($tributo['importe'] * 100);
        }

        $model = [
            'emisor' => [
                'razon_social' => (string)$invoice['emisor_razon_social'],
                'cuit' => $cuitArca,
                'domicilio' => (string)$invoice['emisor_direccion'],
                'email' => (string)($invoice['emisor_email'] ?? ''),
                'telefono' => '',
                'ingresos_brutos' => (string)($invoice['emisor_iibb'] ?? ''),
                'fecha_inicio_actividades' => (string)($invoice['emisor_fecha_inicio_actividades'] ?? ''),
                'condicion_iva' => $companyCond,
                'condicion_iva_arca' => $issuerConditionId,
                'modalidad_factura_a' => $modalidadA,
                'cbu' => (string)($invoice['emisor_cbu'] ?? ''),
            ],
            'receptor' => [
                'razon_social' => $razonSocialReceptor,
                'cuit' => $receiverDocumentType === 80 ? $number : '',
                'domicilio' => (string)($invoice['receptor_direccion'] ?? ''),
                'email' => (string)($invoice['receptor_email'] ?? ''),
                'condicion_iva' => $receiverCond,
                'condicion_iva_arca' => $receiverVat,
                'tipo_documento' => $receiverDocumentType,
                'numero_documento' => $number,
                'id_impositivo' => $exportData['id_impositivo'] ?? '',
            ],
            'punto_venta' => $pointOfSale,
            'tipo_comprobante' => $voucherTypeCode,
            'es_nota' => $isNote,
            'comprobantes_asociados' => $associatedIds,
            'letra' => $letter,
            'fecha_comprobante' => $date,
            'concepto' => $concept,
            'fecha_servicio_desde' => $serviceFrom,
            'fecha_servicio_hasta' => $serviceTo,
            'fecha_vencimiento_pago' => $paymentDue,
            'es_fce' => $isFce,
            'fce' => $fceData,
            'moneda' => $currency,
            'moneda_texto' => (string)$invoice['moneda'],
            'cotizacion' => $exchangeRate,
            'total_centavos' => $netCents + $ivaCents + $exemptCents + $exportCents + $tributosCentavos,
            'neto_centavos' => $netCents,
            'iva_centavos' => $ivaCents,
            'no_gravado_centavos' => $exportCents,
            'exento_centavos' => $exemptCents,
            'tributos_centavos' => $tributosCentavos,
            'iva_por_codigo' => $ivaByCode,
            'detalle' => [
                'version' => 1,
                'tributos' => $tributos,
                'letra' => $letter,
                'tipo_comprobante_nombre' => (string)$invoice['tipo_comprobante'],
                'ncm' => $defaultNcm,
                'proyecto' => (string)($invoice['proyecto_codigo'] ?? ''),
                'observaciones' => (string)($invoice['observaciones'] ?? ''),
                'leyenda_impositiva' => (string)($invoice['leyenda_impositiva'] ?? ''),
                'leyenda_factura_a' => $leyendaFacturaA,
                'leyenda_monotributo' => '',
                'transparencia_fiscal' => $issuerConditionId === 1 && $receiverVat === 5 && $letter === 'B',
                'comprobante_asociado' => $relatedRemito,
                'comprobantes_asociados' => $associatedDetails,
                'remito' => $remitoText,
                'moneda_texto' => (string)$invoice['moneda'],
                'condicion_venta' => (string)($invoice['condicion_venta'] ?? ''),
                'condiciones_venta' => array_values($paymentConditions),
                'actividad_arca_id' => $activityId,
                'fce' => $fceData,
                'exportacion' => $exportData,
                'items' => $items,
            ],
        ];
        if (!$isExport) {
            self::validarIdentificacionConsumidor((int)$receiverVat, $receiverDocumentType, $model['total_centavos'] / 100, $exchangeRate);
        }
        if (isset($invoice['total']) && (int)round((float)$invoice['total'] * 100) !== $model['total_centavos']) {
            throw new RuntimeException('El total local no coincide con el total fiscal calculado. Revise los conceptos e impuestos antes de emitir.');
        }
        if ($letter === 'A' && in_array($receiverVat, [6, 13, 16], true)) {
            $model['detalle']['leyenda_monotributo'] = 'El crédito fiscal discriminado en el presente comprobante solo podrá ser computado a efectos del Procedimiento permanente de transición al Régimen General.';
        }
        if ($isNote) {
            $model['detalle']['revision_nota'] = [
                'comprobante_origen' => (int)$idOrigen,
                'datos_nota' => $datosNotaElegidos,
                'fce_anulacion' => $fceData['anulacion'] ?? null,
            ];
        }
        if ($isExport) {
            // Valida la solicitud completa antes de guardar un definitivo, sin consultar ARCA.
            FacturacionExportacionARCA::payload([
                'detalle_comprobante' => self::encode($model['detalle']),
                'datos_receptor' => self::encode($model['receptor']),
                'fecha_comprobante' => $date,
                'punto_venta' => $pointOfSale,
                'moneda' => $currency,
                'cotizacion' => $exchangeRate,
                'importe_total' => $model['total_centavos'] / 100,
                'tipo_comprobante' => $voucherTypeCode,
            ], 1, 1);
        }
        return $model;
    }

    private static function payload(PDO $pdo, array $record, int $number, int $idSolicitudExportacion = 0): array
    {
        if (in_array((int)$record['tipo_comprobante'], [19, 20, 21], true)) {
            return FacturacionExportacionARCA::payload($record, $number, $idSolicitudExportacion);
        }
        $issuer = json_decode((string)$record['datos_emisor'], true);
        $receiver = json_decode((string)$record['datos_receptor'], true);
        $detail = json_decode((string)$record['detalle_comprobante'], true);
        $request = [
            'CantReg' => 1,
            'PtoVta' => (int)$record['punto_venta'],
            'CbteTipo' => (int)$record['tipo_comprobante'],
            'Concepto' => (int)$record['concepto'],
            'DocTipo' => (int)$record['receptor_tipo_documento'],
            'DocNro' => (string)$record['receptor_numero_documento'],
            'CbteDesde' => $number,
            'CbteHasta' => $number,
            'CbteFch' => date('Ymd', strtotime((string)$record['fecha_comprobante'])),
            'ImpTotal' => (float)$record['importe_total'],
            'ImpTotConc' => (float)$record['importe_no_gravado'],
            'ImpNeto' => (float)$record['importe_neto'],
            'ImpOpEx' => (float)$record['importe_exento'],
            'ImpIVA' => (float)$record['importe_iva'],
            'ImpTrib' => (float)$record['importe_tributos'],
            'MonId' => (string)$record['moneda'],
            'MonCotiz' => (float)$record['cotizacion'],
            'CondicionIVAReceptorId' => (int)$record['receptor_condicion_iva'],
        ];
        if ((int)$record['concepto'] !== 1) {
            $request['FchServDesde'] = date('Ymd', strtotime((string)$record['fecha_servicio_desde']));
            $request['FchServHasta'] = date('Ymd', strtotime((string)$record['fecha_servicio_hasta']));
        }
        $tipoSolicitud = self::datosTipoComprobante((int)$record['tipo_comprobante']);
        if (((int)$record['concepto'] !== 1 || !empty($detail['fce']))
            && !($tipoSolicitud['fce'] && $tipoSolicitud['clase_nota'] !== '')) {
            $request['FchVtoPago'] = date('Ymd', strtotime((string)$record['fecha_vencimiento_pago']));
        }

        $activityId = (int)($detail['actividad_arca_id'] ?? 0);
        if ($activityId > 0) {
            $request['Actividades'] = [
                'Actividad' => [['Id' => $activityId]],
            ];
        }

        $qAssociated = $pdo->prepare(
            'SELECT original.tipo_comprobante, original.punto_venta, original.numero_comprobante,
                    original.emisor_cuit, original.fecha_comprobante
             FROM comprobantes_arca_asociados rel
             INNER JOIN comprobantes_arca original ON original.id = rel.id_comprobante_asociado
             WHERE rel.id_comprobante_arca = ? ORDER BY original.id'
        );
        $qAssociated->execute([(int)$record['id']]);
        $associatedVouchers = $qAssociated->fetchAll(PDO::FETCH_ASSOC);
        if ($associatedVouchers) {
            $request['CbtesAsoc'] = ['CbteAsoc' => array_map(static function (array $associated): array {
                return [
                    'Tipo' => (int)$associated['tipo_comprobante'],
                    'PtoVta' => (int)$associated['punto_venta'],
                    'Nro' => (int)$associated['numero_comprobante'],
                    'Cuit' => (string)$associated['emisor_cuit'],
                    'CbteFch' => date('Ymd', strtotime((string)$associated['fecha_comprobante'])),
                ];
            }, $associatedVouchers)];
        }

        $relatedVoucher = $detail['comprobante_asociado'] ?? null;
        if (is_array($relatedVoucher)
            && (int)($relatedVoucher['tipo'] ?? 0) === 91
            && (int)($relatedVoucher['punto_venta'] ?? 0) > 0
            && (int)($relatedVoucher['numero'] ?? 0) > 0) {
            $request['CbtesAsoc'] = [
                'CbteAsoc' => [[
                    'Tipo' => 91,
                    'PtoVta' => (int)$relatedVoucher['punto_venta'],
                    'Nro' => (int)$relatedVoucher['numero'],
                ]],
            ];
        }

        $fce = $detail['fce'] ?? null;
        if (is_array($fce)) {
            $optionalFields = [];
            if (isset($fce['anulacion'])) {
                $optionalFields[] = ['Id' => 22, 'Valor' => $fce['anulacion']];
            }
            if (!empty($fce['cbu'])) {
                $optionalFields[] = ['Id' => 2101, 'Valor' => (string)$fce['cbu']];
            }
            if (!empty($fce['alias_cbu'])) {
                $optionalFields[] = ['Id' => 2102, 'Valor' => (string)$fce['alias_cbu']];
            }
            if (!empty($fce['transferencia'])) {
                $optionalFields[] = ['Id' => 27, 'Valor' => (string)$fce['transferencia']];
            }
            if ($optionalFields) {
                $request['Opcionales'] = $optionalFields;
            }
        }

        $ivaRows = self::ivaRowsFromSnapshot($detail);
        if ($ivaRows && !in_array((int)$record['tipo_comprobante'], [11, 12, 13, 211, 212, 213], true)) {
            $request['Iva'] = $ivaRows;
        }
        if (!empty($detail['tributos'])) {
            $request['Tributos'] = [];
            foreach ($detail['tributos'] as $tributo) {
                $request['Tributos'][] = [
                    'Id' => (int)$tributo['codigo_arca'],
                    'Desc' => $tributo['descripcion'],
                    'BaseImp' => $tributo['base_imponible'],
                    'Alic' => $tributo['alicuota'],
                    'Importe' => $tributo['importe'],
                ];
            }
        }
        if (isset($issuer['cuit'], $receiver['numero_documento'])) {
            return $request;
        }
        throw new RuntimeException('El comprobante guardado no contiene sus datos fiscales históricos.');
    }

    private static function ivaRowsFromSnapshot(array $detail): array
    {
        $groups = [];
        foreach (($detail['items'] ?? []) as $item) {
            $code = (int)$item['codigo_iva_arca'];
            if ($code < 1) {
                continue;
            }
            if (!isset($groups[$code])) {
                $groups[$code] = ['base' => 0, 'rate' => (float)$item['alicuota_iva']];
            }
            $groups[$code]['base'] += (int)round((float)$item['base_imponible'] * 100);
        }
        $rows = [];
        foreach ($groups as $code => $group) {
            $rows[] = [
                'Id' => (int)$code,
                'BaseImp' => self::money($group['base']),
                'Importe' => self::money((int)round($group['base'] * $group['rate'] / 100)),
            ];
        }
        return $rows;
    }

    private static function billing(array $record)
    {
        if (isset($record['emisor_cuit'])) {
            $emisor = json_decode((string)$record['datos_emisor'], true, 512, JSON_THROW_ON_ERROR);
            if ((string)($emisor['cuit'] ?? '') !== (string)$record['emisor_cuit']) {
                throw new RuntimeException('El CUIT de la solicitud guardada difiere del emisor del intento.');
            }
        }
        if (in_array((int)($record['tipo_comprobante'] ?? 0), [19, 20, 21], true)) {
            $issuer = json_decode((string)$record['datos_emisor'], true, 512, JSON_THROW_ON_ERROR);
            return new FacturacionExportacionARCA(self::afipClient($record), (string)$issuer['cuit']);
        }
        $cliente = self::afipClient($record);
        require_once __DIR__ . '/ServicioFacturaNacionalARCA.php';
        return new ServicioFacturaNacionalARCA($cliente);
    }

    private static function afipClient(array $record)
    {
        if (!class_exists('SoapClient')) {
            throw new RuntimeException('El módulo PHP SOAP no está habilitado en el servidor.');
        }
        $issuer = json_decode((string)$record['datos_emisor'], true);
        $companyId = (int)$record['id_empresa'];
        $mode = (int)$record['homologacion'] === 1 ? 'HOMOLOGACION' : 'PRODUCCION';
        $credenciales = self::credencialesArca((int)$record['homologacion']);
        $cert = $credenciales['certificado'];
        $key = $credenciales['clave'];
        if (!is_file(self::SDK_DIR . '/Afip.php')) {
            throw new RuntimeException('No se encontró el SDK ARCA indicado en la documentación del proyecto.');
        }

        $resourceDir = rtrim(dirname($cert), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach (['wsaa.wsdl', 'wsfe.wsdl', 'wsfe-production.wsdl'] as $wsdl) {
            $destination = $resourceDir . $wsdl;
            $source = self::SDK_DIR . '/Afip_res/' . $wsdl;
            if (!is_file($destination) && !copy($source, $destination)) {
                throw new RuntimeException('No se pudo preparar el WSDL ARCA requerido: ' . $wsdl);
            }
        }

        $identidadCertificado = openssl_x509_fingerprint(file_get_contents($cert), 'sha256');
        if ($identidadCertificado === false) {
            throw new RuntimeException('No se pudo identificar el certificado para reutilizar las autorizaciones ARCA.');
        }
        $taDirectory = $resourceDir . 'tickets' . DIRECTORY_SEPARATOR . $mode
            . DIRECTORY_SEPARATOR . $identidadCertificado . DIRECTORY_SEPARATOR;
        if (!is_dir($taDirectory) && !mkdir($taDirectory, 0700, true) && !is_dir($taDirectory)) {
            throw new RuntimeException('No se pudo crear la carpeta privada de tickets ARCA junto al certificado. Solicite revisar sus permisos de escritura.');
        }

        require_once __DIR__ . '/ClienteAutenticacionARCA.php';
        $options = [
            'CUIT' => $issuer['cuit'],
            'production' => $mode === 'PRODUCCION',
            'exceptions' => true,
            'res_folder' => $resourceDir,
            'ta_folder' => $taDirectory,
            'cache_id' => $identidadCertificado,
            'cert' => basename($cert),
            'key' => basename($key),
        ];
        $afip = new ClienteAutenticacionARCA($options);
        return $afip;
    }

    private static function loadInvoice(PDO $pdo, int $id): ?array
    {
        $q = $pdo->prepare(
            "SELECT fv.*, tc.descripcion AS tipo_comprobante, m.moneda,
                    CASE WHEN p.id IS NULL THEN '' ELSE CONCAT(
                        COALESCE(s.nro_sitio, ''), '_',
                        COALESCE(s.nro_subsitio, ''), '_',
                        COALESCE(p.nro, '')
                    ) END AS proyecto_codigo,
                    e.id AS id_empresa, e.empresa AS emisor_razon_social, e.cuit AS emisor_cuit,
                    e.direccion AS emisor_direccion, e.email AS emisor_email, e.iibb AS emisor_iibb,
                    e.fecha_inicio_actividades AS emisor_fecha_inicio_actividades,
                    e.id_condicion_iva AS emisor_condicion_iva_id, ec.condicion_iva AS emisor_condicion_iva,
                    e.modalidad_factura_a, e.cbu_emisor AS emisor_cbu,
                    COALESCE(
                        (SELECT GROUP_CONCAT(fp2.forma_pago ORDER BY fp2.forma_pago SEPARATOR ', ')
                         FROM facturas_venta_condiciones_pago fvp
                         INNER JOIN formas_pago fp2 ON fp2.id = fvp.id_forma_pago
                         WHERE fvp.id_factura_venta = fv.id),
                        fp.forma_pago
                    ) AS condicion_venta,
                    c.razon_social AS receptor_razon_social, c.cuit AS receptor_cuit,
                    c.tipo_documento_arca AS receptor_tipo_documento_configurado,
                    c.direccion AS receptor_direccion, c.email AS receptor_email,
                    c.id_condicion_iva AS receptor_condicion_iva_id, rc.condicion_iva AS receptor_condicion_iva
             FROM facturas_venta fv
             INNER JOIN arca_tipos_comprobante tc ON tc.codigo = IF(fv.id_tipo_comprobante >= 1001, fv.id_tipo_comprobante - 1000, fv.id_tipo_comprobante)
             INNER JOIN monedas m ON m.id = fv.id_moneda
             INNER JOIN empresas e ON e.id = fv.id_empresa
             LEFT JOIN proyectos p ON p.id = fv.id_proyecto
             LEFT JOIN sitios s ON s.id = p.id_sitio
             LEFT JOIN condiciones_iva ec ON ec.id = e.id_condicion_iva
             LEFT JOIN formas_pago fp ON fp.id = fv.id_condicion_pago
             INNER JOIN cuentas c ON c.id = fv.id_cuenta_destino
             LEFT JOIN condiciones_iva rc ON rc.id = c.id_condicion_iva
             WHERE fv.id = ?"
        );
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            // La letra se deriva del descriptor del tipo (la tabla letras_comprobante fue eliminada).
            // Ej: FACTURAS A => A, ...EXPORTACION => E, resto => X.
            $row['letra'] = letraComprobanteDesdeTipo((string)$row['tipo_comprobante'], codigoArcaDesdeTipo($row['id_tipo_comprobante']));
        }
        return $row ?: null;
    }

    private static function loadByInvoice(PDO $pdo, int $idFactura): ?array
    {
        $q = $pdo->prepare(
            'SELECT ca.*, fv.id_empresa FROM comprobantes_arca ca
             INNER JOIN facturas_venta fv ON fv.id = ca.id_factura_venta
             WHERE ca.id_factura_venta = ? ORDER BY ca.id DESC LIMIT 1'
        );
        $q->execute([$idFactura]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function loadById(PDO $pdo, int $id): ?array
    {
        $q = $pdo->prepare(
            'SELECT ca.*, fv.id_empresa FROM comprobantes_arca ca
             INNER JOIN facturas_venta fv ON fv.id = ca.id_factura_venta WHERE ca.id = ?'
        );
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function authorize(PDO $pdo, array $record, string $cae, string $expires, array $summary, ?int $idUsuario = null): void
    {
        if (!preg_match('/^\d{14}$/D', $cae)) {
            throw new RuntimeException('ARCA devolvió un CAE con formato inválido; el comprobante requiere conciliación.');
        }
        $expiry = self::validDate($expires, 'vencimiento del CAE');
        $previousResponse = json_decode((string)($record['respuesta_arca'] ?? ''), true);
        if (is_array($previousResponse)) {
            $summary = array_merge($previousResponse, $summary);
        }
        $transaccionPropia = !$pdo->inTransaction();
        if ($transaccionPropia) {
            $pdo->beginTransaction();
        }
        try {
            $q = $pdo->prepare(
                "UPDATE comprobantes_arca
                 SET estado = 'autorizado', cae = ?, fecha_vencimiento_cae = ?,
                     respuesta_arca = ?, ultimo_error = NULL, fecha_autorizacion = NOW(),
                     fecha_conciliacion = IF(? IS NULL, fecha_conciliacion, NOW()),
                     usuario_conciliacion = IF(? IS NULL, usuario_conciliacion, ?)
                 WHERE id = ? AND estado IN ('enviando', 'incierto')"
            );
            $q->execute([
                $cae,
                $expiry,
                self::encode($summary),
                $idUsuario,
                $idUsuario,
                $idUsuario,
                $record['id'],
            ]);
            if ($q->rowCount() !== 1 && $record['estado'] !== 'autorizado') {
                throw new RuntimeException('El CAE recibido no pudo persistirse en la base local. Concilie el número reservado antes de continuar.');
            }
            if ($transaccionPropia) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($transaccionPropia && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function setState(PDO $pdo, int $id, string $state, string $message, ?array $summary = null): void
    {
        $q = $pdo->prepare(
            'UPDATE comprobantes_arca SET estado = ?, ultimo_error = ?, respuesta_arca = COALESCE(?, respuesta_arca)
             WHERE id = ?'
        );
        $q->execute([$state, mb_substr($message, 0, 4000), $summary ? self::encode($summary) : null, $id]);
    }

    private static function saveError(PDO $pdo, int $id, string $message): void
    {
        $q = $pdo->prepare('UPDATE comprobantes_arca SET ultimo_error = ? WHERE id = ?');
        $q->execute([mb_substr($message, 0, 4000), $id]);
    }

    private static function coincide($voucher, array $request): bool
    {
        if (in_array((int)($request['Cbte_Tipo'] ?? 0), [19, 20, 21], true)) {
            return FacturacionExportacionARCA::coincide($voucher, $request);
        }
        foreach ([
            'CbteTipo' => 'CbteTipo',
            'PtoVta' => 'PtoVta',
            'CbteDesde' => 'CbteDesde',
            'CbteHasta' => 'CbteHasta',
            'Concepto' => 'Concepto',
            'DocTipo' => 'DocTipo',
            'DocNro' => 'DocNro',
            'CbteFch' => 'CbteFch',
            'MonId' => 'MonId',
            'CondicionIVAReceptorId' => 'CondicionIVAReceptorId',
        ] as $requestKey => $voucherKey) {
            if (!array_key_exists($requestKey, $request)
                || (string)self::field($voucher, $voucherKey, '') !== (string)$request[$requestKey]) {
                return false;
            }
        }
        foreach (['FchServDesde', 'FchServHasta', 'FchVtoPago'] as $key) {
            if (isset($request[$key]) && (string)self::field($voucher, $key, '') !== (string)$request[$key]) {
                return false;
            }
        }
        foreach (['ImpTotal', 'ImpTotConc', 'ImpNeto', 'ImpOpEx', 'ImpIVA', 'ImpTrib', 'MonCotiz'] as $key) {
            $decimales = 2;
            if ($key === 'MonCotiz') {
                $decimales = 6;
            }
            $valor = self::field($voucher, $key);
            if (!is_numeric($valor) || !isset($request[$key]) || round((float)$valor, $decimales) !== round((float)$request[$key], $decimales)) {
                return false;
            }
        }
        if (!self::coincidenFilas(self::field(self::field($voucher, 'CbtesAsoc', null), 'CbteAsoc', []), $request['CbtesAsoc']['CbteAsoc'] ?? [], ['Tipo', 'PtoVta', 'Nro', 'Cuit', 'CbteFch'])) {
            return false;
        }
        if (!self::coincidenFilas(self::field(self::field($voucher, 'Opcionales', null), 'Opcional', []), $request['Opcionales'] ?? [], ['Id', 'Valor'])) {
            return false;
        }
        if (!self::coincidenFilas(self::field(self::field($voucher, 'Tributos', null), 'Tributo', []), $request['Tributos'] ?? [], ['Id', 'Desc', 'BaseImp', 'Alic', 'Importe'])) {
            return false;
        }
        if (!self::coincidenFilas(self::field(self::field($voucher, 'Actividades'), 'Actividad', []), $request['Actividades']['Actividad'] ?? [], ['Id'])) {
            return false;
        }
        return self::ivaCoincide(self::field($voucher, 'Iva', null), $request['Iva'] ?? []);
    }

    private static function coincidenFilas($actuales, array $esperadas, array $campos): bool
    {
        $normalizar = static function (array $filas) use ($campos): array {
            $resultado = [];
            foreach ($filas as $fila) {
                $datos = [];
                foreach ($campos as $campo) {
                    $valor = self::field($fila, $campo, '');
                    if (in_array($campo, ['BaseImp', 'Alic', 'Importe'], true) && is_numeric($valor)) {
                        $valor = number_format((float)$valor, 2, '.', '');
                    }
                    $datos[$campo] = (string)$valor;
                }
                $resultado[] = self::encode($datos);
            }
            sort($resultado);
            return $resultado;
        };
        return $normalizar(self::listResponse($actuales)) === $normalizar($esperadas);
    }

    private static function ivaCoincide($voucherIva, array $requestIva): bool
    {
        $voucherRows = self::field($voucherIva, 'AlicIva', []);
        if (!is_array($voucherRows)) {
            $voucherRows = $voucherRows ? [$voucherRows] : [];
        }
        $normalize = static function (array $rows): array {
            $normalized = [];
            foreach ($rows as $row) {
                $code = (int)self::field($row, 'Id', -1);
                $normalized[$code] = [
                    (float)self::field($row, 'BaseImp', -1),
                    (float)self::field($row, 'Importe', -1),
                ];
            }
            ksort($normalized);
            return $normalized;
        };
        $expected = $normalize($requestIva);
        $actual = $normalize($voucherRows);
        if (array_keys($expected) !== array_keys($actual)) {
            return false;
        }
        foreach ($expected as $code => $amounts) {
            if (round($amounts[0], 2) !== round($actual[$code][0], 2) || round($amounts[1], 2) !== round($actual[$code][1], 2)) {
                return false;
            }
        }
        return true;
    }

    private static function responseMessage(array $summary): string
    {
        $messages = [];
        foreach ([$summary['errores'], $summary['observaciones']] as $group) {
            $entries = self::field($group, 'Err', self::field($group, 'Obs', $group));
            foreach (is_array($entries) ? $entries : [$entries] as $entry) {
                $message = self::field($entry, 'Msg', '');
                if ($message !== '') {
                    $codigo = self::field($entry, 'Code');
                    if ($codigo !== null) {
                        $message = '(' . $codigo . ') ' . $message;
                    }
                    $messages[] = (string)$message;
                }
            }
        }
        return $messages ? implode(' | ', $messages) : 'ARCA no devolvió CAE ni detalle de rechazo.';
    }

    private static function field($value, string $key, $default = null)
    {
        if (is_array($value)) {
            return $value[$key] ?? $default;
        }
        if (is_object($value)) {
            return $value->{$key} ?? $default;
        }
        return $default;
    }

    private static function listResponse($value): array
    {
        if (is_array($value)) {
            if (array_key_exists('Nro', $value) || array_key_exists('Id', $value)) {
                return [$value];
            }
            return array_values($value);
        }
        return is_object($value) ? [$value] : [];
    }

    private static function aliquotCode(float $rate): int
    {
        foreach (self::ALIQUOT_CODES as [$allowedRate, $code]) {
            if (abs($rate - $allowedRate) < 0.0001) {
                return $code;
            }
        }
        throw new RuntimeException('La alícuota IVA de un concepto no tiene código ARCA soportado: ' . $rate . '%.');
    }

    private static function currency(string $currency): string
    {
        $normalized = self::normalize($currency);
        if (in_array($normalized, ['$', 'peso', 'pesos', 'peso argentino', 'pesos argentinos', 'ars', 'pes'], true)) {
            return 'PES';
        }
        if (in_array($normalized, ['dolar', 'dolares', 'dolar estadounidense', 'dolares estadounidenses', 'usd', 'dol', 'u$s', 'u$d'], true)) {
            return 'DOL';
        }
        throw new RuntimeException('La moneda seleccionada todavía no está habilitada para emisión ARCA.');
    }

    private static function parsePointOfSale(string $number): int
    {
        if (!preg_match('/^\s*(\d{1,5})\s*-\s*\d+\s*$/D', $number, $matches)) {
            throw new RuntimeException('La factura debe tener un punto de venta numérico válido.');
        }
        return (int)$matches[1];
    }

    private static function validCuit(string $cuit): bool
    {
        if (!preg_match('/^\d{11}$/D', $cuit)) {
            return false;
        }
        $weights = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        foreach ($weights as $index => $weight) {
            $sum += (int)$cuit[$index] * $weight;
        }
        $digit = 11 - ($sum % 11);
        if ($digit === 11) {
            $digit = 0;
        } elseif ($digit === 10) {
            $digit = 9;
        }
        return $digit === (int)$cuit[10];
    }

    private static function validDate(string $date, string $label): string
    {
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new RuntimeException('Indique una ' . $label . ' válida.');
        }
        return $date;
    }

    private static function dateValue($value): string
    {
        $value = (string)$value;
        if (preg_match('/^\d{8}$/D', $value)) {
            $date = DateTime::createFromFormat('!Ymd', $value);
            if (!$date || $date->format('Ymd') !== $value) {
                return '';
            }
            return $date->format('Y-m-d');
        }
        return $value;
    }

    private static function lock(PDO $pdo, array $record): string
    {
        if (in_array((int)$record['tipo_comprobante'], [19, 20, 21], true)) {
            // WSFEX comparte el Id de solicitud entre todos los puntos del CUIT.
            $record['punto_venta'] = 0;
            $record['tipo_comprobante'] = 19;
        }
        $resource = 'arca_' . substr(hash(
            'sha256',
            (int)$record['homologacion'] . '|' . $record['emisor_cuit'] . '|'
            . (int)$record['punto_venta'] . '|' . (int)$record['tipo_comprobante']
        ), 0, 48);
        $q = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $q->execute([$resource]);
        if ((int)$q->fetchColumn() !== 1) {
            throw new RuntimeException('Otra operación está utilizando esta numeración ARCA. Consulte e intente nuevamente.');
        }
        return $resource;
    }

    private static function unlock(PDO $pdo, string $resource): void
    {
        $q = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$resource]);
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        return $ascii === false ? $value : $ascii;
    }

    private static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value);
    }

    private static function money(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }

    private static function encode($value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function homologacion(): int
    {
        if (obtenerVariableEntorno('ARCA_HOMOLOGACION') === '0') {
            return 0;
        }
        return 1;
    }

    /**
     * Modo desarrollador: CUIT que obligatoriamente se informa a ARCA.
     * El certificado de homologación pertenece a un CUIT de testing; si el comprobante
     * se emitiese con el CUIT real de la empresa, WSFE rechaza con error
     * "(600) ValidacionDeToken: No aparecio CUIT en lista de relaciones".
     * Devuelve null fuera de APP_ENV=development o si la variable no es un CUIT válido.
     */
    private static function cuitDesarrolloForzado(): ?string
    {
        if (obtenerVariableEntorno('APP_ENV') !== 'development' || self::homologacion() !== 1) {
            return null;
        }
        $cuit = self::digits(obtenerVariableEntorno('ARCA_CUIT_HOMOLOGACION'));
        return $cuit !== '' && self::validCuit($cuit) ? $cuit : null;
    }

    /**
     * Añade al mensaje de resultado el aviso de que, por modo desarrollador,
     * el comprobante se informa a ARCA con el CUIT de testing (no el de la empresa).
     */
    private static function conAvisoDesarrollo(array $resultado): array
    {
        $cuit = self::cuitDesarrolloForzado();
        if ($cuit !== null) {
            $resultado['mensaje'] .= ' (Modo desarrollador: emisor informado con CUIT ' . $cuit . ')';
        }
        return $resultado;
    }
}
