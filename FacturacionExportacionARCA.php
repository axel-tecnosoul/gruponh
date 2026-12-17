<?php

final class FacturacionExportacionARCA
{
    private object $servicio;
    private string $cuit;

    public function __construct(object $cliente, string $cuit)
    {
        $this->cuit = $cuit;
        $this->servicio = $cliente->WebService('wsfex', [
            'WSDL' => __DIR__ . '/wsdl/wsfexv1-production.wsdl',
            'WSDL_TEST' => __DIR__ . '/wsdl/wsfexv1.wsdl',
            'URL' => 'https://servicios1.afip.gov.ar/wsfexv1/service.asmx',
            'URL_TEST' => 'https://wswhomo.afip.gov.ar/wsfexv1/service.asmx',
            'soap_version' => SOAP_1_1,
        ]);
    }

    private function consultar(string $metodo, array $datos = [], array $authExtra = []): object
    {
        $ta = $this->servicio->GetTokenAuthorization();
        $datos['Auth'] = array_merge(['Token' => $ta->token, 'Sign' => $ta->sign, 'Cuit' => $this->cuit], $authExtra);
        $respuesta = $this->servicio->ExecuteRequest($metodo, $datos);
        $clave = $metodo . 'Result';
        $resultado = $respuesta->{$clave} ?? null;
        if (!is_object($resultado)) {
            throw new RuntimeException('WSFEX no devolvió una respuesta válida para ' . $metodo . '.');
        }
        $codigo = (int)($resultado->FEXErr->ErrCode ?? 0);
        if ($codigo !== 0) {
            $mensaje = (string)($resultado->FEXErr->ErrMsg ?? 'Error de WSFEX.');
            if (in_array($codigo, [500, 501, 502, 505], true)) {
                throw new RuntimeException('WSFEX no pudo confirmar la operación: ' . $mensaje);
            }
            if ($metodo === 'FEXAuthorize' && ($resultado->FEXResultAuth->Resultado ?? '') === 'R') {
                return $resultado;
            }
            throw new RuntimeException('(' . $codigo . ') ' . $mensaje, $codigo);
        }
        return $resultado;
    }

    public function GetLastVoucher(int $punto, int $tipo): int
    {
        $resultado = $this->consultar('FEXGetLast_CMP', [], ['Pto_venta' => $punto, 'Cbte_Tipo' => $tipo]);
        if (!isset($resultado->FEXResult_LastCMP->Cbte_nro)) {
            throw new RuntimeException('WSFEX no informó el último número autorizado.');
        }
        return (int)$resultado->FEXResult_LastCMP->Cbte_nro;
    }

    public function ultimoIdSolicitud(): int
    {
        $resultado = $this->consultar('FEXGetLast_ID');
        if (!isset($resultado->FEXResultGet->Id)) {
            throw new RuntimeException('WSFEX no informó el último identificador de solicitud.');
        }
        return (int)$resultado->FEXResultGet->Id;
    }

    public function puntosVenta(): array
    {
        $resultado = $this->consultar('FEXGetPARAM_PtoVenta');
        $filas = $resultado->FEXResultGet->ClsFEXResponse_PtoVenta ?? [];
        if (is_object($filas)) {
            $filas = [$filas];
        }
        if (!is_array($filas)) {
            throw new RuntimeException('WSFEX no devolvió una lista válida de puntos de venta.');
        }
        $puntos = [];
        foreach ($filas as $fila) {
            if (!is_object($fila) || empty($fila->Pve_Nro)) {
                continue;
            }
            $fechaBaja = trim((string)($fila->Pve_FchBaja ?? ''));
            if (in_array(strtoupper($fechaBaja), ['NULL', '0000-00-00'], true)) {
                $fechaBaja = '';
            }
            $puntos[] = [
                'numero' => (int)$fila->Pve_Nro,
                'emision_tipo' => 'WSFEX',
                'bloqueado' => in_array(strtoupper(trim((string)($fila->Pve_Bloqueado ?? ''))), ['S', 'SI', '1'], true),
                'fecha_baja' => $fechaBaja,
            ];
        }
        return $puntos;
    }

    public function comprobarPermisos(array $permisos): void
    {
        foreach ($permisos as $permiso) {
            $resultado = $this->consultar('FEXCheck_Permiso', ['ID_Permiso' => $permiso['numero'], 'Dst_merc' => (int)$permiso['pais']]);
            if (($resultado->FEXResultGet->Status ?? '') !== 'OK') {
                throw new RuntimeException('ARCA no confirmó el permiso de embarque ' . $permiso['numero'] . ' para el destino indicado.');
            }
        }
    }

    public function GetVoucherInfo(int $numero, int $punto, int $tipo): ?object
    {
        try {
            $resultado = $this->consultar('FEXGetCMP', ['Cmp' => ['Cbte_tipo' => $tipo, 'Punto_vta' => $punto, 'Cbte_nro' => $numero]]);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 1020) {
                return null;
            }
            throw $error;
        }
        $comprobante = $resultado->FEXResultGet ?? null;
        if (!is_object($comprobante)) {
            throw new RuntimeException('WSFEX no devolvió los datos del comprobante consultado.');
        }
        $comprobante->CAE = $comprobante->Cae ?? '';
        $comprobante->CAEFchVto = $comprobante->Fch_venc_Cae ?? '';
        return $comprobante;
    }

    public function CreateVoucher(array $solicitud, bool $respuestaCompleta = true): object
    {
        $resultado = $this->consultar('FEXAuthorize', ['Cmp' => $solicitud]);
        $autorizacion = $resultado->FEXResultAuth ?? null;
        if (!is_object($autorizacion)) {
            throw new RuntimeException('WSFEX no confirmó el resultado de la autorización.');
        }
        foreach (['Id' => 'Id', 'Cbte_Tipo' => 'Cbte_tipo', 'Punto_vta' => 'Punto_vta', 'Cbte_nro' => 'Cbte_nro'] as $entrada => $salida) {
            if ((string)($autorizacion->{$salida} ?? '') !== (string)$solicitud[$entrada]) {
                throw new RuntimeException('La autorización WSFEX no coincide con la solicitud enviada.');
            }
        }
        if ((string)($autorizacion->Cuit ?? '') !== $this->cuit) {
            throw new RuntimeException('La autorización WSFEX pertenece a otro CUIT.');
        }
        if (!empty($autorizacion->Cae) && ($autorizacion->Resultado ?? '') !== 'A') {
            throw new RuntimeException('WSFEX informó un CAE con un resultado inconsistente. Debe conciliar el comprobante.');
        }
        return (object)[
            'FeDetResp' => (object)['FECAEDetResponse' => (object)[
                'CAE' => (string)($autorizacion->Cae ?? ''),
                'CAEFchVto' => (string)($autorizacion->Fch_venc_Cae ?? ''),
                'Resultado' => (string)($autorizacion->Resultado ?? ''),
                'Observaciones' => (object)['Obs' => [(object)['Msg' => (string)($autorizacion->Motivos_Obs ?? '')]]],
            ]],
            'Errors' => (object)['Err' => (object)[
                'Code' => $resultado->FEXErr->ErrCode ?? 0,
                'Msg' => $resultado->FEXErr->ErrMsg ?? '',
            ]],
            'WSFEX' => $resultado,
        ];
    }

    public function catalogos(): array
    {
        $definiciones = [
            'paises' => ['FEXGetPARAM_DST_pais', 'ClsFEXResponse_DST_pais', 'DST_Codigo', 'DST_Ds'],
            'unidades' => ['FEXGetPARAM_UMed', 'ClsFEXResponse_UMed', 'Umed_Id', 'Umed_Ds'],
            'incoterms' => ['FEXGetPARAM_Incoterms', 'ClsFEXResponse_Inc', 'Inc_Id', 'Inc_Ds'],
            'cuits_paises' => ['FEXGetPARAM_DST_CUIT', 'ClsFEXResponse_DST_cuit', 'DST_CUIT', 'DST_Ds'],
        ];
        $catalogos = [];
        foreach ($definiciones as $nombre => [$metodo, $coleccion, $codigo, $descripcion]) {
            $resultado = $this->consultar($metodo);
            $filas = $resultado->FEXResultGet->{$coleccion} ?? [];
            if (is_object($filas)) {
                $filas = [$filas];
            }
            if (!is_array($filas)) {
                throw new RuntimeException('WSFEX devolvió un formato inválido para el catálogo de ' . $nombre . '.');
            }
            $catalogos[$nombre] = [];
            foreach ($filas as $fila) {
                // Los elementos de los catálogos son nillable en el WSDL de WSFEX.
                if ($fila === null) {
                    continue;
                }
                if (!is_object($fila)) {
                    throw new RuntimeException('WSFEX devolvió un registro inválido en el catálogo de ' . $nombre . '.');
                }
                if (!isset($fila->{$codigo})) {
                    continue;
                }
                if (!is_scalar($fila->{$codigo})) {
                    throw new RuntimeException('WSFEX devolvió un código inválido en el catálogo de ' . $nombre . '.');
                }
                $valorCodigo = trim((string)$fila->{$codigo});
                if ($valorCodigo === '') {
                    continue;
                }
                if ($nombre === 'unidades' && $valorCodigo === '99') {
                    continue;
                }
                $valorDescripcion = '';
                if (isset($fila->{$descripcion})) {
                    if (!is_scalar($fila->{$descripcion})) {
                        throw new RuntimeException('WSFEX devolvió una descripción inválida en el catálogo de ' . $nombre . '.');
                    }
                    $valorDescripcion = trim((string)$fila->{$descripcion});
                }
                // La descripción es opcional en los tres catálogos del WSDL.
                if ($valorDescripcion === '') {
                    $valorDescripcion = 'Código ' . $valorCodigo;
                }
                $catalogos[$nombre][] = ['codigo' => $valorCodigo, 'descripcion' => $valorDescripcion];
            }
            if (!$catalogos[$nombre]) {
                throw new RuntimeException('WSFEX no devolvió registros válidos para el catálogo de ' . $nombre . '.');
            }
        }
        return $catalogos;
    }

    public static function guardarPaises(PDO $pdo, array $paises): void
    {
        $consulta = $pdo->prepare(
            'INSERT INTO arca_paises_exportacion (codigo, descripcion) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion)'
        );
        foreach ($paises as $pais) {
            $consulta->execute([$pais['codigo'], $pais['descripcion']]);
        }
    }

    public static function obtenerPaises(PDO $pdo): array
    {
        $consulta = $pdo->query('SELECT codigo, descripcion FROM arca_paises_exportacion');
        return $consulta->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function tiposExportacion(): array
    {
        return [1 => 'Exportación definitiva de bienes', 2 => 'Servicios', 4 => 'Otros'];
    }

    public static function identificacionFiscalDesdeCuenta(array $cuenta): string
    {
        $identificacion = $cuenta['cuit'] ?? null;
        if (!is_string($identificacion) && !is_int($identificacion)) {
            throw new RuntimeException('Complete la identificación tributaria del cliente en la configuración de su cuenta antes de crear la factura de exportación.');
        }
        $identificacion = trim((string)$identificacion);
        if ($identificacion === '' || preg_match('/^0+$/D', $identificacion) || mb_strlen($identificacion) > 50) {
            throw new RuntimeException('Complete una identificación tributaria válida del cliente en la configuración de su cuenta antes de crear la factura de exportación.');
        }
        return $identificacion;
    }

    public static function opcionesPermisoEmbarque(): array
    {
        return ['S' => 'Sí', 'N' => 'No'];
    }

    public static function formatoPermisoEmbarque(): array
    {
        return [
            'longitud' => 16,
            'patron' => '[0-9]{5}[A-Za-z]{2}[A-Za-z0-9]{2}[0-9]{6}[A-Za-z]',
            'ejemplo' => '26001EC01000001A',
            'ayuda' => '16 caracteres, sin espacios ni guiones: 5 números, 2 letras, 2 letras o números, 6 números y 1 letra.',
        ];
    }

    public static function reglasFormulario(): array
    {
        return [
            'comunes' => ['tipo', 'pais', 'forma_pago'],
            'tipos' => [
                1 => ['permisos' => true, 'incoterm_obligatorio' => true, 'fecha_pago_obligatoria' => false],
                2 => ['permisos' => false, 'incoterm_obligatorio' => false, 'fecha_pago_obligatoria' => true],
                4 => ['permisos' => false, 'incoterm_obligatorio' => false, 'fecha_pago_obligatoria' => true],
            ],
        ];
    }

    public static function validarDatos(array $datos, bool $completos = true, string $condicionesVenta = '', int $tipoComprobante = 19): array
    {
        if (!in_array($tipoComprobante, [19, 20, 21], true)) {
            throw new RuntimeException('El tipo de comprobante de exportación no es válido.');
        }
        $esFactura = $tipoComprobante === 19;
        $limpios = [];
        foreach (['tipo' => 4, 'pais' => 999, 'unidad' => 999] as $campo => $maximo) {
            $valor = $datos[$campo] ?? '';
            if (!is_string($valor) && !is_int($valor)) {
                throw new RuntimeException('El campo de exportación ' . $campo . ' no es válido.');
            }
            $limpios[$campo] = null;
            if ($valor !== '') {
                $minimo = 1;
                if ($campo === 'unidad') {
                    $minimo = 0;
                }
                $entero = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo, 'max_range' => $maximo]]);
                if ($entero === false) {
                    throw new RuntimeException('El campo de exportación ' . $campo . ' no es válido.');
                }
                $limpios[$campo] = $entero;
            }
        }
        foreach (['id_impositivo' => 50, 'cuit_pais' => 11, 'incoterm' => 3, 'incoterm_detalle' => 20, 'permiso_existente' => 1, 'fecha_pago' => 10, 'forma_pago' => 50] as $campo => $longitud) {
            $valor = $datos[$campo] ?? '';
            if (!is_string($valor) || mb_strlen(trim($valor)) > $longitud) {
                throw new RuntimeException('El campo de exportación ' . $campo . ' no es válido.');
            }
            $limpios[$campo] = trim($valor);
        }
        if ($limpios['forma_pago'] === '' && mb_strlen($condicionesVenta) <= 50) {
            $limpios['forma_pago'] = trim($condicionesVenta);
        }
        $limpios['incoterm'] = strtoupper($limpios['incoterm']);
        if ($limpios['incoterm'] !== '' && !preg_match('/^[A-Z]{3}$/D', $limpios['incoterm'])) {
            throw new RuntimeException('Seleccione un Incoterm válido.');
        }
        if ($limpios['incoterm_detalle'] !== '' && $limpios['incoterm'] === '') {
            throw new RuntimeException('Para informar el detalle del Incoterm, seleccione primero un Incoterm.');
        }
        if ($limpios['cuit_pais'] !== '' && !preg_match('/^\d{11}$/D', $limpios['cuit_pais'])) {
            throw new RuntimeException('El CUIT del país debe tener 11 dígitos.');
        }
        if ($limpios['permiso_existente'] !== '' && !isset(self::opcionesPermisoEmbarque()[$limpios['permiso_existente']])) {
            throw new RuntimeException('Indique si dispone de permisos de embarque.');
        }
        $permisos = $datos['permisos'] ?? [];
        if (!is_array($permisos)) {
            throw new RuntimeException('Los permisos de embarque no son válidos.');
        }
        $limpios['permisos'] = [];
        $formatoPermiso = self::formatoPermisoEmbarque();
        foreach ($permisos as $permiso) {
            if (!is_array($permiso) || !is_string($permiso['numero'] ?? null)) {
                throw new RuntimeException('Uno de los permisos de embarque no es válido.');
            }
            $numero = strtoupper(trim($permiso['numero']));
            $pais = $permiso['pais'] ?? '';
            if ($numero === '' && $pais === '') {
                continue;
            }
            if (!preg_match('/^' . $formatoPermiso['patron'] . '$/D', $numero)) {
                throw new RuntimeException('El permiso de embarque debe respetar el formato indicado. ' . $formatoPermiso['ayuda'] . ' Ejemplo: ' . $formatoPermiso['ejemplo'] . '.');
            }
            if (!is_int($pais) && !is_string($pais)) {
                throw new RuntimeException('El país del permiso de embarque no es válido.');
            }
            $pais = filter_var($pais, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
            if ($pais === false) {
                throw new RuntimeException('El país del permiso de embarque no es válido.');
            }
            $limpios['permisos'][] = ['numero' => $numero, 'pais' => $pais];
        }
        if ($limpios['fecha_pago'] !== '') {
            $fecha = DateTime::createFromFormat('!Y-m-d', $limpios['fecha_pago']);
            if (!$fecha || $fecha->format('Y-m-d') !== $limpios['fecha_pago']) {
                throw new RuntimeException('La fecha de pago de exportación no es válida.');
            }
        }
        if ($completos) {
            $reglasTipo = self::reglasFormulario()['tipos'][$limpios['tipo']] ?? null;
            if (!isset(self::tiposExportacion()[$limpios['tipo']]) || !$limpios['pais']) {
                throw new RuntimeException('Complete tipo de exportación y país de destino.');
            }
            if ($limpios['id_impositivo'] === '' && $limpios['cuit_pais'] === '') {
                throw new RuntimeException('Complete la identificación tributaria extranjera o el CUIT del país del comprador.');
            }
            if ($esFactura && $limpios['forma_pago'] === '') {
                throw new RuntimeException('Complete la forma de pago para ARCA en hasta 50 caracteres.');
            }
            if ($esFactura && $reglasTipo['incoterm_obligatorio'] && $limpios['incoterm'] === '') {
                throw new RuntimeException('La exportación de bienes requiere un Incoterm.');
            }
            if ($esFactura && $reglasTipo['permisos'] && $limpios['permiso_existente'] === '') {
                throw new RuntimeException('Para exportar bienes, indique si dispone de permisos de embarque.');
            }
            if (!$reglasTipo['permisos'] && ($limpios['permiso_existente'] !== '' || $limpios['permisos'])) {
                throw new RuntimeException('Los permisos de embarque solo corresponden a exportación de bienes.');
            }
            if ($esFactura && (($limpios['permiso_existente'] === 'S') !== (count($limpios['permisos']) > 0))) {
                throw new RuntimeException('Los permisos deben completarse únicamente si indicó que dispone de ellos.');
            }
            if (!$esFactura && ($limpios['permiso_existente'] !== '' || $limpios['fecha_pago'] !== '')) {
                throw new RuntimeException('Las notas E no deben informar fecha de pago ni el indicador de permisos.');
            }
            if ($esFactura && $reglasTipo['fecha_pago_obligatoria'] && $limpios['fecha_pago'] === '') {
                throw new RuntimeException('La exportación de servicios u otros conceptos requiere fecha de pago.');
            }
        }
        return $limpios;
    }

    public static function validarUnidadItem($valor, bool $obligatoria = true): ?int
    {
        if ($valor === null || $valor === '') {
            if ($obligatoria) {
                throw new RuntimeException('Seleccione la unidad de medida de exportación en cada ítem.');
            }
            return null;
        }
        if (!is_string($valor) && !is_int($valor)) {
            throw new RuntimeException('La unidad de medida de exportación del ítem no es válida.');
        }
        $unidad = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999]]);
        if ($unidad === false) {
            throw new RuntimeException('La unidad de medida de exportación del ítem no es válida.');
        }
        return $unidad;
    }

    public static function payload(array $registro, int $numero, int $idSolicitud): array
    {
        if ($idSolicitud < 1 || $idSolicitud > 999999999999999) {
            throw new RuntimeException('El identificador de solicitud WSFEX está fuera de rango.');
        }
        $detalle = json_decode($registro['detalle_comprobante'], true, 512, JSON_THROW_ON_ERROR);
        $receptor = json_decode($registro['datos_receptor'], true, 512, JSON_THROW_ON_ERROR);
        $condiciones = implode(', ', $detalle['condiciones_venta'] ?? []);
        $tipoComprobante = (int)($registro['tipo_comprobante'] ?? 19);
        $exportacion = self::validarDatos($detalle['exportacion'] ?? [], true, $condiciones, $tipoComprobante);
        $items = [];
        foreach ($detalle['items'] as $item) {
            $unidad = self::validarUnidadItem($item['unidad_medida_exportacion'] ?? $exportacion['unidad']);
            $total = (float)$item['total_item'];
            $cantidad = (float)$item['cantidad'];
            $descuento = (float)$item['descuento_porcentaje'];
            $precio = (float)$item['precio_unitario'];
            if ($cantidad <= 0 || $total < 0) {
                throw new RuntimeException('El detalle de exportación contiene cantidades o importes inválidos.');
            }
            if ($descuento < 100) {
                $precio = round($total / $cantidad / (1 - $descuento / 100), 6);
            }
            $bonificacion = max(0, round($cantidad * $precio - $total, 6));
            if (in_array($unidad, [0, 97], true)) {
                $cantidad = 0;
                $precio = 0;
                $bonificacion = 0;
            } elseif ($unidad === 99) {
                throw new RuntimeException('La unidad 99 requiere un renglón negativo. Utilice el descuento de los ítems para bonificaciones.');
            }
            if (mb_strlen((string)$item['codigo']) > 50 || mb_strlen((string)$item['descripcion']) > 4000) {
                throw new RuntimeException('El código o la descripción de un ítem supera la longitud admitida por WSFEX.');
            }
            $items[] = [
                'Pro_codigo' => (string)$item['codigo'],
                'Pro_ds' => (string)$item['descripcion'],
                'Pro_qty' => $cantidad,
                'Pro_umed' => $unidad,
                'Pro_precio_uni' => $precio,
                'Pro_bonificacion' => $bonificacion,
                'Pro_total_item' => $total,
            ];
        }
        if (mb_strlen($receptor['razon_social']) > 200 || mb_strlen($receptor['domicilio']) > 300
            || mb_strlen($condiciones) > 4000 || mb_strlen((string)($detalle['observaciones'] ?? '')) > 1000) {
            throw new RuntimeException('Los datos del comprador, condiciones u observaciones superan la longitud admitida por WSFEX.');
        }
        $sumaItems = array_sum(array_column($items, 'Pro_total_item'));
        if (abs($sumaItems - (float)$registro['importe_total']) > 0.005) {
            throw new RuntimeException('El importe de exportación no coincide con la suma de sus ítems.');
        }
        $solicitud = [
            'Id' => $idSolicitud, 'Fecha_cbte' => str_replace('-', '', $registro['fecha_comprobante']),
            'Cbte_Tipo' => $tipoComprobante, 'Punto_vta' => (int)$registro['punto_venta'], 'Cbte_nro' => $numero,
            'Tipo_expo' => $exportacion['tipo'], 'Permiso_existente' => $exportacion['permiso_existente'],
            'Dst_cmp' => $exportacion['pais'], 'Cliente' => $receptor['razon_social'],
            'Cuit_pais_cliente' => (int)$exportacion['cuit_pais'], 'Id_impositivo' => $exportacion['id_impositivo'],
            'Domicilio_cliente' => $receptor['domicilio'], 'Moneda_Id' => $registro['moneda'],
            'Moneda_ctz' => (float)$registro['cotizacion'], 'Imp_total' => (float)$registro['importe_total'],
            'Idioma_cbte' => 1, 'Items' => ['Item' => $items], 'Obs_comerciales' => $condiciones,
            'Obs' => (string)($detalle['observaciones'] ?? ''), 'Forma_pago' => $exportacion['forma_pago'],
        ];
        if ($exportacion['incoterm'] !== '') {
            $solicitud['Incoterms'] = $exportacion['incoterm'];
            $solicitud['Incoterms_Ds'] = $exportacion['incoterm_detalle'];
        }
        if ($exportacion['fecha_pago'] !== '') {
            $solicitud['Fecha_pago'] = str_replace('-', '', $exportacion['fecha_pago']);
        }
        if ($exportacion['permisos']) {
            $solicitud['Permisos']['Permiso'] = [];
            foreach ($exportacion['permisos'] as $permiso) {
                $solicitud['Permisos']['Permiso'][] = ['Id_permiso' => $permiso['numero'], 'Dst_merc' => $permiso['pais']];
            }
        }
        if ($tipoComprobante !== 19) {
            $asociados = $detalle['comprobantes_asociados'] ?? [];
            if (!$asociados) {
                throw new RuntimeException('La nota E debe asociarse a una factura de exportación autorizada.');
            }
            $solicitud['Cmps_asoc']['Cmp_asoc'] = [];
            foreach ($asociados as $asociado) {
                $solicitud['Cmps_asoc']['Cmp_asoc'][] = [
                    'Cbte_cuit' => $asociado['cuit'] ?? $registro['emisor_cuit'],
                    'Cbte_tipo' => (int)$asociado['tipo'],
                    'Cbte_punto_vta' => (int)$asociado['punto_venta'],
                    'Cbte_nro' => (int)$asociado['numero'],
                ];
            }
        }
        if (!empty($detalle['actividad_arca_id'])) {
            $solicitud['Actividades'] = ['Actividad' => [['Id' => (int)$detalle['actividad_arca_id']]]];
        }
        return $solicitud;
    }

    public static function coincide(object $comprobante, array $solicitud): bool
    {
        foreach (['Id', 'Fecha_cbte', 'Punto_vta', 'Cbte_nro', 'Tipo_expo', 'Permiso_existente', 'Dst_cmp', 'Cliente', 'Cuit_pais_cliente', 'Id_impositivo', 'Domicilio_cliente', 'Moneda_Id', 'Incoterms', 'Incoterms_Ds', 'Fecha_pago', 'Idioma_cbte', 'Forma_pago', 'Obs_comerciales', 'Obs'] as $campo) {
            if ((string)($comprobante->{$campo} ?? '') !== (string)($solicitud[$campo] ?? '')) {
                return false;
            }
        }
        if ((int)($comprobante->Cbte_tipo ?? 0) !== (int)$solicitud['Cbte_Tipo']) {
            return false;
        }
        foreach (['Imp_total' => 0.005, 'Moneda_ctz' => 0.000001] as $campo => $tolerancia) {
            if (!isset($comprobante->{$campo}) || abs((float)$comprobante->{$campo} - (float)$solicitud[$campo]) > $tolerancia) {
                return false;
            }
        }
        $recibidos = $comprobante->Items->Item ?? [];
        if (is_object($recibidos)) {
            $recibidos = [$recibidos];
        }
        if (!is_array($recibidos)) {
            return false;
        }
        if (count($recibidos) !== count($solicitud['Items']['Item'])) {
            return false;
        }
        foreach ($solicitud['Items']['Item'] as $indice => $esperado) {
            foreach ($esperado as $campo => $valor) {
                $actual = $recibidos[$indice]->{$campo} ?? null;
                if (is_float($valor) || is_int($valor)) {
                    if ($actual === null || abs((float)$actual - $valor) > 0.000001) {
                        return false;
                    }
                } elseif ((string)$actual !== $valor) {
                    return false;
                }
            }
        }
        $permisos = $comprobante->Permisos->Permiso ?? [];
        if (is_object($permisos)) {
            $permisos = [$permisos];
        }
        if (!is_array($permisos)) {
            return false;
        }
        $normalizarPermisos = static function (array $filas): array {
            $normalizados = [];
            foreach ($filas as $fila) {
                $dato = (array)$fila;
                $normalizados[] = (string)($dato['Id_permiso'] ?? '') . '|' . (int)($dato['Dst_merc'] ?? 0);
            }
            sort($normalizados);
            return $normalizados;
        };
        if ($normalizarPermisos($permisos) !== $normalizarPermisos($solicitud['Permisos']['Permiso'] ?? [])) {
            return false;
        }
        $asociados = $comprobante->Cmps_asoc->Cmp_asoc ?? [];
        if (is_object($asociados)) {
            $asociados = [$asociados];
        }
        if (!is_array($asociados)) {
            return false;
        }
        $normalizarAsociados = static function (array $filas): array {
            $normalizados = [];
            foreach ($filas as $fila) {
                $fila = (array)$fila;
                $normalizados[] = (int)($fila['Cbte_tipo'] ?? 0) . '|' . (int)($fila['Cbte_punto_vta'] ?? 0) . '|' . (int)($fila['Cbte_nro'] ?? 0) . '|' . (string)($fila['Cbte_cuit'] ?? '');
            }
            sort($normalizados);
            return $normalizados;
        };
        if ($normalizarAsociados($asociados) !== $normalizarAsociados($solicitud['Cmps_asoc']['Cmp_asoc'] ?? [])) {
            return false;
        }
        return (string)($comprobante->Resultado ?? '') === 'A';
    }
}
