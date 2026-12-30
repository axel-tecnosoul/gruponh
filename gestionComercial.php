<?php

const ESTADO_PROYECTO_TERMINADO = 4;

const EMPRESAS_ABREVIADAS = [
    'NH Construcciones SRL' => 'NHC',
    'NH Net SA' => 'NH Net'
];

function campoEmpresaListado(string $campo): string {
    $expresion = "CASE TRIM($campo)";
    foreach (EMPRESAS_ABREVIADAS as $nombre => $sigla) {
        $expresion .= " WHEN '$nombre' THEN '$sigla'";
    }
    return $expresion . " ELSE $campo END";
}

function empresaEnColumna(string $nombre): string {
    return EMPRESAS_ABREVIADAS[trim($nombre)] ?? $nombre;
}

function obtenerEmpresasFiltro(PDO $pdo): array {
    return $pdo->query('SELECT id, empresa FROM empresas ORDER BY empresa')->fetchAll(PDO::FETCH_ASSOC);
}

function textoFiltroComercial(array $entrada, string $clave): string {
    if (!isset($entrada[$clave]) || !is_string($entrada[$clave])) {
        return '';
    }
    return trim($entrada[$clave]);
}

function filtrosSitios(array $entrada): array {
    $estado = textoFiltroComercial($entrada, 'activo');
    if (!in_array($estado, ['0', '1', 'todos'], true)) {
        $estado = '1';
    }
    return [
        'activo' => $estado,
        'id_empresa' => (int)textoFiltroComercial($entrada, 'id_empresa'),
        'nro' => textoFiltroComercial($entrada, 'nro'),
        'nombre' => textoFiltroComercial($entrada, 'nombre'),
        'cliente' => textoFiltroComercial($entrada, 'cliente')
    ];
}

function consultaSitios(array $filtros, bool $incluirTipos = false): array {
    $sql = ' FROM sitios s
        INNER JOIN empresas e ON e.id = s.id_empresa
        LEFT JOIN paises p ON p.id = s.id_pais
        LEFT JOIN provincias prov ON prov.id = s.id_provincia
        LEFT JOIN localidades loc ON loc.id = s.id_localidad
        LEFT JOIN cuentas cue ON cue.id = s.id_cuenta_duenio';
    if ($incluirTipos) {
        $sql .= ' LEFT JOIN tipos_estructura te ON te.id = s.id_tipo_estructura
            LEFT JOIN tipos_montaje tm ON tm.id = s.id_tipo_montaje';
    }
    $sql .= ' WHERE 1 = 1';
    $parametros = [];
    if ($filtros['activo'] !== 'todos') {
        $sql .= ' AND s.activo = ?';
        $parametros[] = $filtros['activo'];
    }
    if ($filtros['id_empresa'] > 0) {
        $sql .= ' AND s.id_empresa = ?';
        $parametros[] = $filtros['id_empresa'];
    }
    if ($filtros['nro'] !== '') {
        $sql .= ' AND s.nro_sitio = ?';
        $parametros[] = $filtros['nro'];
    }
    foreach (['nombre' => 's.nombre', 'cliente' => 'cue.nombre'] as $filtro => $campo) {
        if ($filtros[$filtro] !== '') {
            $sql .= " AND $campo LIKE ?";
            $parametros[] = '%' . $filtros[$filtro] . '%';
        }
    }
    return [$sql, $parametros];
}

function sitioBloqueado(PDO $pdo, int $id): array {
    $consulta = $pdo->prepare('SELECT * FROM sitios WHERE id = ? FOR UPDATE');
    $consulta->execute([$id]);
    $sitio = $consulta->fetch(PDO::FETCH_ASSOC);
    if (!$sitio) {
        throw new DomainException('El sitio ya no existe.');
    }
    return $sitio;
}

function validarEstadoSitio(PDO $pdo, array $sitio, int $activo): void {
    if ((int)$sitio['activo'] === $activo) {
        return;
    }
    if ($activo === 1) {
        if ((int)$sitio['nro_subsitio'] > 0) {
            $padre = $pdo->prepare('SELECT activo FROM sitios WHERE id_empresa = ? AND nro_sitio = ? AND nro_subsitio = 0 FOR UPDATE');
            $padre->execute([$sitio['id_empresa'], $sitio['nro_sitio']]);
            if ((int)$padre->fetchColumn() !== 1) {
                throw new DomainException('Activá primero el sitio principal.');
            }
        }
        return;
    }

    if (tieneSubsitios($pdo, $sitio, true)) {
        throw new DomainException('Desactivá primero los subsitios activos.');
    }
    $proyectos = $pdo->prepare('SELECT nro FROM proyectos WHERE id_sitio = ? AND anulado = 0
        AND (id_estado_proyecto IS NULL OR id_estado_proyecto <> ?) ORDER BY nro LIMIT 1 FOR UPDATE');
    $proyectos->execute([$sitio['id'], ESTADO_PROYECTO_TERMINADO]);
    $numero = $proyectos->fetchColumn();
    if ($numero !== false) {
        throw new DomainException('El proyecto ' . $numero . ' sigue abierto. Solo se puede desactivar un sitio con proyectos terminados o anulados.');
    }
}

function tieneSubsitios(PDO $pdo, array $sitio, bool $soloActivos): bool {
    // Comprobar también los subsitios migrados que aún no estén enlazados.
    $sql = 'SELECT id FROM sitios WHERE (id_sitio_superior = ? OR
        (? = 0 AND id_empresa = ? AND nro_sitio = ? AND nro_subsitio > 0))';
    if ($soloActivos) {
        $sql .= ' AND activo = 1';
    }
    $consulta = $pdo->prepare($sql . ' LIMIT 1 FOR UPDATE');
    $consulta->execute([$sitio['id'], $sitio['nro_subsitio'], $sitio['id_empresa'], $sitio['nro_sitio']]);
    return $consulta->fetchColumn() !== false;
}

function validarEliminacionSitio(PDO $pdo, array $sitio): void {
    if (tieneSubsitios($pdo, $sitio, false)) {
        throw new DomainException('El sitio tiene subsitios, incluso si están inactivos. No se eliminó ningún registro.');
    }
    $relaciones = [
        'proyectos' => ['id_sitio', 'proyectos, incluso anulados'],
        'adjuntos_sitio' => ['id_sitio', 'adjuntos'],
        'egresos' => ['id_sitio_destino', 'egresos']
    ];
    foreach ($relaciones as $tabla => [$campo, $motivo]) {
        $consulta = $pdo->prepare("SELECT 1 FROM $tabla WHERE $campo = ? LIMIT 1 FOR UPDATE");
        $consulta->execute([$sitio['id']]);
        if ($consulta->fetchColumn() !== false) {
            throw new DomainException('El sitio tiene ' . $motivo . '. Para conservar su historial, usá la opción Activo en Modificar.');
        }
    }
}

function motivoBloqueoProyecto(PDO $pdo, int $idProyecto): string {
    $dependencias = [
        'tareas' => 'tareas',
        'proyectos_presupuestos' => 'presupuestos',
        'pedidos' => 'pedidos',
        'despachos' => 'despachos',
        'egresos' => 'egresos',
        'listas_corte' => 'listas de corte',
        'listas_corte_revisiones_old2' => 'revisiones de listas de corte',
        'packing_lists_revisiones' => 'packing lists',
        'facturas_venta' => 'facturas de venta',
        'certificados_maestros_detalles' => 'certificados',
        'estados_tareas' => 'estados de tareas'
    ];
    foreach ($dependencias as $tabla => $motivo) {
        $consulta = $pdo->prepare("SELECT 1 FROM $tabla WHERE id_proyecto = ? LIMIT 1");
        $consulta->execute([$idProyecto]);
        if ($consulta->fetchColumn() !== false) {
            return 'No se puede cambiar el sitio porque el proyecto tiene ' . $motivo . '.';
        }
    }
    return '';
}

const CLIENTES_PRESUPUESTO_SQL = ' FROM cuentas cli
    INNER JOIN cuentas_x_tipos_cuenta tipo ON tipo.id_cuenta = cli.id
    WHERE tipo.id_tipo_cuenta = 1 AND cli.activo = 1 AND cli.anulado = 0';
const AVISO_ADJUDICAR_CLIENTE = 'Para adjudicar, vinculá una cuenta de cliente activa. Si todavía no existe, registrala en Cuentas y luego seleccionala en Modificar presupuesto.';
const AVISO_NOMBRE_CLIENTE = 'Seleccioná una cuenta o ingresá el nombre del cliente.';

function clientesPresupuesto(PDO $pdo): array {
    $consulta = $pdo->query('SELECT cli.id, cli.nombre' . CLIENTES_PRESUPUESTO_SQL . ' ORDER BY cli.nombre');
    return $consulta->fetchAll(PDO::FETCH_KEY_PAIR);
}

function validarCuentaPresupuesto(PDO $pdo, int $idCuenta): void {
    if ($idCuenta < 1) {
        throw new DomainException(AVISO_ADJUDICAR_CLIENTE);
    }
    $consulta = $pdo->prepare('SELECT cli.id' . CLIENTES_PRESUPUESTO_SQL . ' AND cli.id = ? FOR UPDATE');
    $consulta->execute([$idCuenta]);
    if ($consulta->fetchColumn() === false) {
        throw new DomainException('La cuenta ya no está disponible como cliente activo. Revisá la selección.');
    }
}

function resolverClientePresupuesto(PDO $pdo, array $entrada, array $anterior = [], bool $esEdicion = false): array {
    if (!in_array($entrada['adjudicado'] ?? null, ['0', '1'], true)) {
        throw new DomainException('Indicá si el presupuesto está adjudicado.');
    }
    if (!is_string($entrada['id_cuenta'] ?? null)) {
        throw new DomainException(AVISO_NOMBRE_CLIENTE);
    }

    $nombreAnterior = trim((string)($anterior['cliente_origen'] ?? ''));
    if ($entrada['id_cuenta'] !== '') {
        $idCuenta = filter_var($entrada['id_cuenta'], FILTER_VALIDATE_INT);
        if (!$idCuenta || $idCuenta < 1) {
            throw new DomainException('Seleccioná una cuenta de cliente válida.');
        }
        validarCuentaPresupuesto($pdo, $idCuenta);

        // Conservar el nombre histórico al vincular una cuenta.
        if ($nombreAnterior === '' || (!$esEdicion && (int)($anterior['id_cuenta'] ?? 0) !== $idCuenta)) {
            $nombreAnterior = null;
        }
        return [$idCuenta, $nombreAnterior];
    }

    $nombre = textoFiltroComercial($entrada, 'cliente_origen');
    // Permitir corregir otros datos de una adjudicación migrada sin cambiar su cliente.
    $historico = $esEdicion && (int)($anterior['adjudicado'] ?? 0) === 1
        && $anterior['id_cuenta'] === null && $nombre === $nombreAnterior;
    if ($entrada['adjudicado'] === '1' && !$historico) {
        throw new DomainException(AVISO_ADJUDICAR_CLIENTE);
    }
    if ($nombre === '') {
        throw new DomainException(AVISO_NOMBRE_CLIENTE);
    }
    if (strlen($nombre) > 65535) {
        throw new DomainException('El nombre del cliente es demasiado largo.');
    }
    return [null, $nombre];
}

function motivoBloqueoEmpresa(PDO $pdo, array $presupuesto): string {
    if ((int)$presupuesto['adjudicado'] === 1) {
        return 'El presupuesto ya fue adjudicado.';
    }
    if ((int)$presupuesto['nro_revision'] > 0) {
        return 'El presupuesto tiene revisiones.';
    }
    $consulta = $pdo->prepare('SELECT EXISTS(SELECT 1 FROM proyectos_presupuestos WHERE id_presupuesto = ?) AS proyecto,
        EXISTS(SELECT 1 FROM occ WHERE id_presupuesto = ?) AS orden_cliente,
        EXISTS(SELECT 1 FROM presupuestos_revisiones WHERE id_presupuesto = ?) AS historial');
    $consulta->execute([$presupuesto['id'], $presupuesto['id'], $presupuesto['id']]);
    $vinculos = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($vinculos['proyecto']) {
        return 'El presupuesto está vinculado a un proyecto.';
    }
    if ($vinculos['orden_cliente']) {
        return 'El presupuesto tiene una orden de compra de cliente.';
    }
    if ($vinculos['historial']) {
        return 'El presupuesto tiene revisiones anteriores.';
    }
    return '';
}

function ultimaRevisionPresupuesto(PDO $pdo, array $presupuesto): int {
    $consulta = $pdo->prepare('SELECT MAX(nro_revision) FROM presupuestos WHERE id_empresa = ? AND nro = ?');
    $consulta->execute([$presupuesto['id_empresa'], $presupuesto['nro']]);
    $numero = $consulta->fetchColumn();
    if ($numero === false || $numero === null) {
        throw new DomainException('No se encontró la serie del presupuesto.');
    }
    return (int)$numero;
}

function validarPresupuestoActual(PDO $pdo, array $presupuesto): void {
    if ((int)$presupuesto['anulado'] === 1) {
        throw new DomainException('El presupuesto está anulado.');
    }
    if ((int)$presupuesto['nro_revision'] !== ultimaRevisionPresupuesto($pdo, $presupuesto)) {
        throw new DomainException('Ya existe una revisión posterior. Abrí la última revisión para continuar.');
    }
}

function mensajeErrorComercial(Throwable $error): string {
    if ($error instanceof DomainException) {
        return $error->getMessage();
    }
    error_log($error->getMessage());
    return 'No se pudo guardar la operación. Actualizá la pantalla y volvé a intentarlo.';
}

function sitiosParaProyecto(PDO $pdo, int $actual = 0, bool $soloActual = false): array {
    $consulta = $pdo->prepare('SELECT s.id, s.nombre, s.nro_sitio, s.nro_subsitio, s.activo, e.empresa
        FROM sitios s INNER JOIN empresas e ON e.id = s.id_empresa
        WHERE (s.activo = 1 AND ? = 0) OR s.id = ? ORDER BY e.empresa, s.nro_sitio, s.nro_subsitio');
    $consulta->execute([(int)$soloActual, $actual]);
    return $consulta->fetchAll(PDO::FETCH_ASSOC);
}

function descripcionSitioProyecto(array $sitio, bool $compacto = true): string {
    $empresa = $sitio['empresa'];
    if ($compacto) {
        $empresa = empresaEnColumna($empresa);
    }
    $texto = $empresa . ' — ' . $sitio['nombre'] . ' (' . $sitio['nro_sitio'] . ' / ' . $sitio['nro_subsitio'] . ')';
    if (!(int)$sitio['activo']) {
        $texto .= ' · Inactivo';
    }
    return $texto;
}

function volverConErrorComercial(PDO $pdo, Throwable $error, string $ruta): void {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error_comercial'] = mensajeErrorComercial($error);
    header('Location: ' . $ruta);
    exit;
}

function condicionesProyectos(array $entrada): array {
    $sql = 'p.anulado = 0';
    $params = [];
    foreach (['empresa' => 's.id_empresa', 'linea' => 'p.id_linea_negocio'] as $filtro => $campo) {
        $valor = (int)textoFiltroComercial($entrada, $filtro);
        if ($valor > 0) {
            $sql .= " AND $campo = ?";
            $params[] = $valor;
        }
    }
    $estados = array_filter(array_map('intval', explode(',', textoFiltroComercial($entrada, 'estado'))));
    if ($estados) {
        $sql .= ' AND p.id_estado_proyecto IN (' . implode(',', array_fill(0, count($estados), '?')) . ')';
        array_push($params, ...array_values($estados));
    }
    $nro = textoFiltroComercial($entrada, 'nro');
    if ($nro !== '') {
        $sql .= ' AND (p.nro = ? OR s.nro_sitio = ?)';
        $params[] = $nro;
        $params[] = $nro;
    }
    foreach (['nombre' => 'p.nombre', 'cliente' => 'c.nombre'] as $filtro => $campo) {
        $valor = textoFiltroComercial($entrada, $filtro);
        if ($valor !== '') {
            $sql .= " AND $campo LIKE ?";
            $params[] = '%' . $valor . '%';
        }
    }
    return [$sql, $params];
}

function condicionesTareas(array $entrada): array {
    $sql = 't.anulado = 0 AND p.anulado = 0';
    $params = [];
    foreach (['id_empresa' => 's.id_empresa', 'id_tipo_tarea' => 'tt.id'] as $filtro => $campo) {
        $valor = (int)textoFiltroComercial($entrada, $filtro);
        if ($valor > 0) {
            $sql .= " AND $campo = ?";
            $params[] = $valor;
        }
    }
    $nro = textoFiltroComercial($entrada, 'nro');
    if ($nro !== '') {
        $partes = array_map('intval', explode('-', $nro));
        if (count($partes) >= 2) {
            $sql .= ' AND s.nro_sitio = ? AND s.nro_subsitio = ?';
            array_push($params, $partes[0], $partes[1]);
            if (isset($partes[2])) {
                $sql .= ' AND p.nro = ?';
                $params[] = $partes[2];
            }
        } else {
            $sql .= ' AND (p.nro = ? OR s.nro_sitio = ? OR s.nro_subsitio = ?)';
            array_push($params, $partes[0], $partes[0], $partes[0]);
        }
    }
    $completada = textoFiltroComercial($entrada, 'completada');
    if ($completada === '1') {
        $sql .= " AND t.fecha_fin_real IS NOT NULL AND t.fecha_fin_real <> '0000-00-00'";
    } elseif ($completada === '0') {
        $sql .= " AND (t.fecha_fin_real IS NULL OR t.fecha_fin_real = '0000-00-00')";
    }
    return [$sql, $params];
}

function aplicarBusquedaListado(array $columnas, string &$condicion, array &$parametros): void {
    $global = textoFiltroComercial((array)($_GET['search'] ?? []), 'value');
    $alternativas = [];
    foreach ($columnas as $indice => $campo) {
        if ($campo === null) {
            continue;
        }
        $valor = textoFiltroComercial((array)($_GET['columns'][$indice]['search'] ?? []), 'value');
        if ($valor !== '') {
            $condicion .= " AND $campo LIKE ?";
            $parametros[] = '%' . $valor . '%';
        }
        if ($global !== '') {
            $alternativas[] = "$campo LIKE ?";
        }
    }
    if ($alternativas) {
        $condicion .= ' AND (' . implode(' OR ', $alternativas) . ')';
        array_push($parametros, ...array_fill(0, count($alternativas), '%' . $global . '%'));
    }
}

function filtrosAlVolver(string $listado): array {
    if (isset($_GET['volver_tarea']) && empty($_POST)) {
        return $_SESSION['filtros_tarea'][$listado] ?? [];
    }
    $entrada = array_intersect_key($_POST, array_flip([
        'buscar', 'nro', 'nombre', 'cliente', 'id_linea_negocio', 'id_empresa',
        'id_estado', 'id_tipo_tarea', 'completada', 'orden'
    ]));
    $_SESSION['filtros_tarea'][$listado] = $entrada;
    return $entrada;
}
