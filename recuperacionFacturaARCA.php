<?php

trait RecuperacionFacturaARCA
{
    public static function ambienteRecuperacion(array $registro): string
    {
        if ((int)$registro['homologacion'] === 1) {
            return 'Homologación';
        }
        return 'Producción';
    }

    public static function permiteRecuperar(array $registro): bool
    {
        return self::habilitada() && self::homologacion() === (int)$registro['homologacion']
            && in_array($registro['estado'], ['incierto', 'enviando'], true)
            && (int)$registro['numero_comprobante'] > 0;
    }

    public static function conciliar(PDO $pdo, int $idFactura, ?int $idUsuario = null, bool $reenviar = false, array $decision = []): array
    {
        $registro = self::loadByInvoice($pdo, $idFactura);
        if (!$registro || !self::permiteRecuperar($registro)) {
            throw new RuntimeException('El comprobante no está pendiente de confirmación en el ambiente activo.');
        }
        $ambiente = self::ambienteRecuperacion($registro);
        $lock = self::lock($pdo, $registro);
        try {
            $registro = self::loadById($pdo, (int)$registro['id']);
            if (!$registro || !self::permiteRecuperar($registro)) {
                throw new RuntimeException('El estado cambió. Actualice el detalle de la factura.');
            }
            $resultado = self::recuperarBloqueado($pdo, $registro, self::billing($registro), $idUsuario, $reenviar, $decision, !$reenviar || !empty($decision));
            $resultado['mensaje'] = $ambiente . ' · ' . $resultado['mensaje'];
            return $resultado;
        } catch (Throwable $error) {
            throw new RuntimeException($ambiente . ' · ' . $error->getMessage(), 0, $error);
        } finally {
            self::unlock($pdo, $lock);
        }
    }

    private static function ultimoNumero($servicio, array $registro): int
    {
        $ultimo = $servicio->GetLastVoucher((int)$registro['punto_venta'], (int)$registro['tipo_comprobante']);
        $numero = filter_var($ultimo, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 99999999]]);
        if ($numero === false || $ultimo === false) {
            throw new RuntimeException('ARCA no informó un último número válido.');
        }
        return $numero;
    }

    private static function errorNumeracion(string $mensaje): bool
    {
        return preg_match('/\(10016\)|consecutiv|correlativ|numeraci[oó]n|[uú]ltimo (?:n[uú]mero|comprobante)|(?:n[uú]mero|comprobante|identificador|solicitud).*(?:ya existe|ya fue|registrad[oa]|duplicad[oa])/iu', $mensaje) === 1;
    }

    private static function enviarSolicitudGuardada(PDO $pdo, array $registro, $servicio, array $solicitud): array
    {
        try {
            $respuesta = $servicio->CreateVoucher($solicitud, true);
        } catch (Throwable $error) {
            $estado = 'incierto';
            $mensaje = 'Pendiente de confirmación. Consulte el número en ARCA.';
            $mensaje .= ' ' . mb_substr($error->getMessage(), 0, 1000);
            self::setState($pdo, (int)$registro['id'], $estado, $mensaje);
            return ['estado' => $estado, 'mensaje' => $mensaje, 'id' => (int)$registro['id']];
        }
        return self::handleVoucherResponse($pdo, $registro, $respuesta);
    }

    private static function solicitudDelIntento(array $registro): array
    {
        $solicitud = json_decode((string)$registro['solicitud_arca'], true, 512, JSON_THROW_ON_ERROR);
        $numero = (int)$registro['numero_comprobante'];
        $punto = (int)$registro['punto_venta'];
        $tipo = (int)$registro['tipo_comprobante'];
        if (in_array($tipo, [19, 20, 21], true)) {
            // Las notas E sólo admiten asociados del mismo emisor fiscal.
            foreach ($solicitud['Cmps_asoc']['Cmp_asoc'] ?? [] as $indice => $asociado) {
                if (!isset($asociado['Cbte_cuit'])) {
                    $solicitud['Cmps_asoc']['Cmp_asoc'][$indice]['Cbte_cuit'] = $registro['emisor_cuit'];
                }
            }
            $valida = (int)($solicitud['Punto_vta'] ?? 0) === $punto && (int)($solicitud['Cbte_Tipo'] ?? 0) === $tipo
                && (int)($solicitud['Cbte_nro'] ?? 0) === $numero && (int)($solicitud['Id'] ?? 0) > 0;
        } else {
            $valida = (int)($solicitud['PtoVta'] ?? 0) === $punto && (int)($solicitud['CbteTipo'] ?? 0) === $tipo
                && (int)($solicitud['CbteDesde'] ?? 0) === $numero && (int)($solicitud['CbteHasta'] ?? 0) === $numero;
        }
        if (!$valida) {
            throw new RuntimeException('La solicitud guardada no coincide con el número del intento.');
        }
        return $solicitud;
    }

    private static function pendientesDelNumero(PDO $pdo, array $registro): array
    {
        $q = $pdo->prepare("SELECT ca.*, fv.id_empresa FROM comprobantes_arca ca
            JOIN facturas_venta fv ON fv.id = ca.id_factura_venta
            WHERE ca.homologacion = ? AND ca.emisor_cuit = ? AND ca.punto_venta = ? AND ca.tipo_comprobante = ?
              AND ca.numero_comprobante = ? AND ca.estado IN ('enviando', 'incierto', 'autorizado') ORDER BY ca.id");
        $q->execute([$registro['homologacion'], $registro['emisor_cuit'], $registro['punto_venta'], $registro['tipo_comprobante'], $registro['numero_comprobante']]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function recuperarBloqueado(PDO $pdo, array $registro, $servicio, ?int $usuario = null, bool $reenviar = false, array $decision = [], bool $renumerar = false): array
    {
        $numero = (int)$registro['numero_comprobante'];
        $punto = (int)$registro['punto_venta'];
        $tipo = (int)$registro['tipo_comprobante'];
        $solicitud = self::solicitudDelIntento($registro);
        $pendiente = ['estado' => 'incierto', 'id' => (int)$registro['id']];
        $ultimo = null;
        $comprobante = $servicio->GetVoucherInfo($numero, $punto, $tipo);
        if ($comprobante === null) {
            $ultimo = self::ultimoNumero($servicio, $registro);
            if ($ultimo >= $numero) {
                $comprobante = $servicio->GetVoucherInfo($numero, $punto, $tipo);
            }
        }
        if ($comprobante === null) {
            if ($decision || $ultimo + 1 !== $numero) {
                return $pendiente + ['mensaje' => 'La consulta y la numeración requieren una nueva verificación.'];
            }
            foreach (self::pendientesDelNumero($pdo, $registro) as $intento) {
                if ($intento['estado'] === 'autorizado') {
                    return $pendiente + ['mensaje' => 'Ya existe un CAE local para este número. Vuelva a consultar a ARCA.'];
                }
            }
            if (!$reenviar) {
                return $pendiente + ['accion' => 'reintentar', 'mensaje' => "ARCA no encontró el comprobante $numero. Puede reintentar con ese número."];
            }
            return self::reenviarConNumero($pdo, $registro, $servicio, $solicitud, $numero);
        }

        $autorizacion = self::autorizacionConsultada($comprobante, $registro);
        $compatibles = [];
        $titular = null;
        $intentos = self::pendientesDelNumero($pdo, $registro);
        foreach ($intentos as $intento) {
            if ($intento['estado'] === 'autorizado') {
                if ((string)$intento['cae'] !== $autorizacion['cae']) {
                    throw new RuntimeException('El CAE local y el consultado difieren. Se requiere revisión.');
                }
                $titular = $intento;
                break;
            }
        }
        foreach ($intentos as $intento) {
            if ($titular) {
                break;
            }
            $pedido = self::solicitudDelIntento($intento);
            if (self::coincide($comprobante, $pedido)) {
                $compatibles[(int)$intento['id']] = $intento;
            } elseif (!self::otraOperacion($comprobante, $pedido)) {
                return $pendiente + ['mensaje' => 'Los datos consultados no alcanzan para identificar la operación. Revise el comprobante antes de continuar.'];
            }
        }
        if (!$titular && count($compatibles) > 1) {
            return self::resolverCoincidencias($pdo, $registro, $servicio, $autorizacion, $compatibles, $usuario, $decision);
        }
        if ($decision) {
            throw new RuntimeException('La comparación cambió. Consulte nuevamente antes de decidir.');
        }
        if (!$titular && $compatibles) {
            $titular = reset($compatibles);
            self::guardarAutorizacionConsultada($pdo, $titular, $autorizacion, $usuario);
        }
        if ($titular && (int)$titular['id'] === (int)$registro['id']) {
            return ['estado' => 'autorizado', 'id' => (int)$registro['id'], 'mensaje' => "Se recuperó el CAE del comprobante $numero."];
        }
        if (!$renumerar) {
            return $pendiente + ['mensaje' => "El número $numero corresponde a otra operación. Use Consultar y recuperar para emitir con el próximo número disponible."];
        }
        $ultimo = self::ultimoNumero($servicio, $registro);
        if ($ultimo < $numero || $ultimo >= 99999999) {
            return $pendiente + ['mensaje' => 'ARCA no confirmó un próximo número disponible.'];
        }
        $resultado = self::reenviarConNumero($pdo, $registro, $servicio, $solicitud, $ultimo + 1);
        $resultado['mensaje'] = 'El número ' . $numero . ' correspondía a otra operación. Se utilizó el ' . ($ultimo + 1) . '. ' . $resultado['mensaje'];
        return $resultado;
    }

    private static function autorizacionConsultada($comprobante, array $registro): array
    {
        $tipo = (int)$registro['tipo_comprobante'];
        $numero = (int)$registro['numero_comprobante'];
        $punto = (int)$registro['punto_venta'];
        if (in_array($tipo, [19, 20, 21], true)) {
            $identidad = (int)self::field($comprobante, 'Cbte_tipo') === $tipo && (int)self::field($comprobante, 'Punto_vta') === $punto
                && (int)self::field($comprobante, 'Cbte_nro') === $numero;
            $numericos = ['Id', 'Imp_total', 'Moneda_ctz'];
            $fechaFiscal = self::field($comprobante, 'Fecha_cbte');
            $moneda = self::field($comprobante, 'Moneda_Id');
        } else {
            $identidad = (int)self::field($comprobante, 'CbteTipo') === $tipo && (int)self::field($comprobante, 'PtoVta') === $punto
                && (int)self::field($comprobante, 'CbteDesde') === $numero && (int)self::field($comprobante, 'CbteHasta') === $numero
                && self::field($comprobante, 'EmisionTipo') === 'CAE';
            $numericos = ['DocTipo', 'DocNro', 'Concepto', 'ImpTotal', 'ImpNeto', 'ImpIVA', 'ImpOpEx', 'ImpTotConc', 'ImpTrib', 'MonCotiz'];
            $fechaFiscal = self::field($comprobante, 'CbteFch');
            $moneda = self::field($comprobante, 'MonId');
        }
        foreach ($numericos as $campo) {
            if (!is_numeric(self::field($comprobante, $campo))) {
                throw new RuntimeException('La respuesta fiscal está incompleta. El comprobante sigue pendiente de confirmación.');
            }
        }
        self::validDate(self::dateValue($fechaFiscal), 'fecha del comprobante');
        $cae = (string)self::field($comprobante, 'CodAutorizacion', self::field($comprobante, 'CAE'));
        if (!$identidad || !is_string($moneda) || trim($moneda) === '' || self::field($comprobante, 'Resultado') !== 'A' || !preg_match('/^\d{14}$/D', $cae)) {
            throw new RuntimeException('ARCA no devolvió una autorización verificable para este comprobante. Sigue pendiente de confirmación.');
        }
        $fecha = self::dateValue(self::field($comprobante, 'FchVto', self::field($comprobante, 'CAEFchVto')));
        return ['cae' => $cae, 'vence' => self::validDate($fecha, 'vencimiento del CAE'),
            'respuesta' => ['conciliado' => true, 'resultado' => 'A', 'observaciones' => self::field($comprobante, 'Observaciones'), 'consulta' => $comprobante]];
    }

    private static function guardarAutorizacionConsultada(PDO $pdo, array $titular, array $autorizacion, ?int $usuario): void
    {
        self::authorize($pdo, $titular, $autorizacion['cae'], $autorizacion['vence'], $autorizacion['respuesta'], $usuario);
    }

    private static function otraOperacion($comprobante, array $solicitud): bool
    {
        // Una diferencia de forma o un campo omitido no prueban que sea otra operación.
        $campos = ['DocNro', 'DocTipo', 'Concepto', 'CbteFch', 'MonId', 'ImpTotal', 'ImpNeto', 'ImpIVA',
            'ImpTotConc', 'ImpOpEx', 'ImpTrib', 'CondicionIVAReceptorId', 'FchServDesde', 'FchServHasta', 'FchVtoPago'];
        if (isset($solicitud['Cbte_Tipo'])) {
            $campos = ['Id', 'Id_impositivo', 'Fecha_cbte', 'Moneda_Id', 'Imp_total'];
        }
        $cotizacion = 'MonCotiz';
        if (isset($solicitud['Cbte_Tipo'])) {
            $cotizacion = 'Moneda_ctz';
        }
        $actual = self::field($comprobante, $cotizacion);
        if (is_numeric($actual) && isset($solicitud[$cotizacion]) && round((float)$actual, 6) !== round((float)$solicitud[$cotizacion], 6)) {
            return true;
        }
        foreach ($campos as $campo) {
            $actual = self::field($comprobante, $campo);
            $anterior = $solicitud[$campo] ?? null;
            if (!is_scalar($actual) || !is_scalar($anterior) || trim((string)$actual) === '' || trim((string)$anterior) === '') {
                continue;
            }
            if (is_numeric($anterior) && is_numeric($actual)) {
                if (round((float)$actual, 2) !== round((float)$anterior, 2)) {
                    return true;
                }
            } elseif (trim((string)$actual) !== trim((string)$anterior)) {
                return true;
            }
        }
        // Cuando ambos servicios informan filas, contrastar sólo datos completos.
        $grupos = [
            'Iva' => ['AlicIva', ['Id', 'BaseImp', 'Importe']],
            'Tributos' => ['Tributo', ['Id', 'Desc', 'BaseImp', 'Alic', 'Importe']],
            'Opcionales' => ['Opcional', ['Id', 'Valor']],
            'CbtesAsoc' => ['CbteAsoc', ['Tipo', 'PtoVta', 'Nro']],
            'Actividades' => ['Actividad', ['Id']],
        ];
        foreach ($grupos as $grupo => [$elemento, $claves]) {
            $recibidas = self::listResponse(self::field(self::field($comprobante, $grupo), $elemento));
            $esperadas = $solicitud[$grupo][$elemento] ?? $solicitud[$grupo] ?? [];
            if (!$recibidas || !$esperadas) {
                continue;
            }
            foreach ($recibidas as $fila) {
                foreach ($claves as $clave) {
                    if (self::field($fila, $clave) === null) {
                        continue 3;
                    }
                }
            }
            if (!self::coincidenFilas($recibidas, $esperadas, $claves)) {
                return true;
            }
        }
        return false;
    }

    private static function resolverCoincidencias(PDO $pdo, array $registro, $servicio, array $autorizacion, array $compatibles, ?int $usuario, array $decision): array
    {
        $firmas = [];
        foreach ($compatibles as $id => $intento) {
            $firmas[$id] = [$intento['id_factura_venta'], $intento['solicitud_arca'], $intento['fecha_ultimo_envio']];
        }
        $huella = hash('sha256', self::encode([$registro['homologacion'], $autorizacion['cae'], $firmas]));
        if (!$decision) {
            $filas = [];
            $q = $pdo->prepare("SELECT p.nombre AS proyecto, u.usuario, m.moneda, fv.total,
                (SELECT GROUP_CONCAT(d.descripcion ORDER BY d.id SEPARATOR ' · ') FROM facturas_venta_detalle d
                 WHERE d.id_factura_venta = fv.id) AS descripcion,
                (SELECT GROUP_CONCAT(DISTINCT c.nro_certificado ORDER BY c.nro_certificado SEPARATOR ', ')
                 FROM facturas_venta_detalle d JOIN facturas_venta_detalle_x_certificados_avance i ON i.id_factura_venta_detalle = d.id
                 JOIN certificados_avances_cabecera c ON c.id = i.id_certificado_avance WHERE d.id_factura_venta = fv.id) AS certificados
                FROM facturas_venta fv LEFT JOIN proyectos p ON p.id = fv.id_proyecto LEFT JOIN usuarios u ON u.id = fv.id_usuario
                LEFT JOIN monedas m ON m.id = fv.id_moneda WHERE fv.id = ?");
            foreach ($compatibles as $id => $intento) {
                $q->execute([$intento['id_factura_venta']]);
                $fila = $q->fetch(PDO::FETCH_ASSOC);
                if (!$fila) {
                    throw new RuntimeException('No se pudo cargar una factura para comparar.');
                }
                $filas[$id] = $fila + ['factura' => (int)$intento['id_factura_venta'], 'fecha' => $intento['creado_en']];
            }
            return ['estado' => 'incierto', 'id' => (int)$registro['id'], 'mensaje' => 'Hay varias facturas compatibles con el mismo CAE.',
                'revision' => ['huella' => $huella, 'cae' => $autorizacion['cae'], 'filas' => $filas]];
        }
        if (!$usuario || !is_string($decision['huella'] ?? null) || !hash_equals($huella, $decision['huella'])) {
            throw new RuntimeException('La comparación venció. Consulte nuevamente a ARCA.');
        }
        $acciones = $decision['acciones'] ?? null;
        if (!is_array($acciones) || count($acciones) !== count($compatibles)) {
            throw new RuntimeException('Indique qué hacer con cada factura.');
        }
        $titular = null;
        $emitir = [];
        $descartar = [];
        foreach ($compatibles as $id => $intento) {
            $accion = $acciones[$id] ?? null;
            if ($accion === 'asignar' && !$titular) {
                $titular = $intento;
            } elseif ($accion === 'emitir') {
                $emitir[] = $intento;
            } elseif ($accion === 'descartar') {
                $descartar[] = $intento;
            } else {
                throw new RuntimeException('Asigne el CAE a una sola factura y elija qué hacer con las demás.');
            }
        }
        if (!$titular) {
            throw new RuntimeException('El CAE ya fue otorgado. Seleccione la factura que corresponde al comprobante emitido.');
        }
        $pdo->beginTransaction();
        try {
            self::guardarAutorizacionConsultada($pdo, $titular, $autorizacion, $usuario);
            $q = $pdo->prepare("UPDATE comprobantes_arca SET estado = 'descartado', usuario_conciliacion = ?,
                fecha_conciliacion = NOW(), ultimo_error = ? WHERE id = ? AND estado IN ('enviando','incierto')");
            foreach ($descartar as $intento) {
                $q->execute([$usuario, 'Descartada al asignar el CAE a la factura #' . $titular['id_factura_venta'], $intento['id']]);
                if ($q->rowCount() !== 1) {
                    throw new RuntimeException('La factura a descartar cambió de estado.');
                }
            }
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
        $mensajes = ['CAE asignado a la factura #' . $titular['id_factura_venta'] . '.'];
        foreach ($emitir as $intento) {
            try {
                $resultado = self::recuperarBloqueado($pdo, $intento, $servicio, $usuario, true, [], true);
                $mensajes[] = 'Factura #' . $intento['id_factura_venta'] . ': ' . $resultado['mensaje'];
            } catch (Throwable $error) {
                $mensajes[] = 'Revise la factura #' . $intento['id_factura_venta'] . ' para continuar. ' . $error->getMessage();
            }
        }
        $actual = self::loadById($pdo, (int)$registro['id']);
        return ['estado' => $actual['estado'], 'id' => (int)$registro['id'], 'mensaje' => implode(' ', $mensajes)];
    }

    private static function reenviarConNumero(PDO $pdo, array $registro, $servicio, array $solicitud, int $numero): array
    {
        $propuesto = $registro;
        $propuesto['numero_comprobante'] = $numero;
        foreach (self::pendientesDelNumero($pdo, $propuesto) as $otro) {
            if ($otro['estado'] === 'autorizado') {
                throw new RuntimeException('El próximo número informado ya tiene un CAE local. Vuelva a consultar.');
            }
        }
        if (isset($solicitud['Cbte_Tipo'])) {
            if ($numero !== (int)$registro['numero_comprobante'] || $servicio->ultimoIdSolicitud() >= (int)$solicitud['Id']) {
                $solicitud['Id'] = self::nuevoIdExportacion($pdo, $registro, $servicio);
            }
            $solicitud['Cbte_nro'] = $numero;
        } else {
            $solicitud['CbteDesde'] = $numero;
            $solicitud['CbteHasta'] = $numero;
        }
        $pdo->beginTransaction();
        try {
            $consulta = $pdo->prepare('SELECT estado, numero_comprobante, solicitud_arca FROM comprobantes_arca WHERE id = ? FOR UPDATE');
            $consulta->execute([$registro['id']]);
            $actual = $consulta->fetch(PDO::FETCH_ASSOC);
            if (!$actual || !in_array($actual['estado'], ['incierto', 'enviando'], true)
                || (int)$actual['numero_comprobante'] !== (int)$registro['numero_comprobante']
                || $actual['solicitud_arca'] !== $registro['solicitud_arca']) {
                throw new RuntimeException('El intento cambió antes del reenvío. Vuelva a consultar.');
            }
            $q = $pdo->prepare("UPDATE comprobantes_arca SET numero_comprobante = ?, solicitud_arca = ?, estado = 'enviando',
                fecha_ultimo_envio = NOW(), ultimo_error = NULL WHERE id = ? AND estado IN ('incierto','enviando') AND numero_comprobante = ?");
            $q->execute([$numero, self::encode($solicitud), $registro['id'], $registro['numero_comprobante']]);
            $q = $pdo->prepare('UPDATE facturas_venta SET numero = ? WHERE id = ?');
            $q->execute([sprintf('%04d-%08d', $registro['punto_venta'], $numero), $registro['id_factura_venta']]);
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
        $registro['numero_comprobante'] = $numero;
        return self::enviarSolicitudGuardada($pdo, $registro, $servicio, $solicitud);
    }
}
