<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

function erpRaw(mixed $value): ?string
{
    if ($value === null || $value === '') return null;
    if ($value instanceof DateTimeInterface) return $value->format('Y-m-d H:i:s');
    $text = trim(str_replace("\u{00A0}", ' ', (string)$value));
    return ($text === '' || preg_match('/^(null|nul)$/i', $text)) ? null : $text;
}

function erpParseDate(mixed $value): ?string
{
    $text = erpRaw($value);
    if ($text === null) return null;
    if (is_numeric($text)) {
        try { return ExcelDate::excelToDateTimeObject((float)$text)->format('Y-m-d'); }
        catch (Throwable) { return null; }
    }
    foreach (['!Y-m-d H:i:s.v', '!Y-m-d H:i:s.u', '!Y-m-d H:i:s', '!Y-m-d', '!d/m/Y'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) return $date->format('Y-m-d');
    }
    return null;
}

function erpParseDateTime(mixed $value): ?string
{
    $text = erpRaw($value);
    if ($text === null) return null;
    if (is_numeric($text)) {
        try { return ExcelDate::excelToDateTimeObject((float)$text)->format('Y-m-d H:i:s'); }
        catch (Throwable) { return null; }
    }
    foreach (['!Y-m-d H:i:s.v', '!Y-m-d H:i:s.u', '!Y-m-d H:i:s', '!Y-m-d'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) return $date->format('Y-m-d H:i:s');
    }
    return null;
}

function erpParseNumber(mixed $value): ?float
{
    $text = erpRaw($value);
    if ($text === null) return null;
    if (is_numeric($text)) return (float)$text;
    $text = str_replace(' ', '', $text);
    if (str_contains($text, ',') && str_contains($text, '.')) $text = str_replace('.', '', $text);
    $text = str_replace(',', '.', $text);
    return is_numeric($text) ? (float)$text : null;
}

function erpParseBoolean(mixed $value): ?int
{
    $text = mb_strtolower((string)(erpRaw($value) ?? ''), 'UTF-8');
    if (in_array($text, ['true', '1', 'sí', 'si', 'yes'], true)) return 1;
    if (in_array($text, ['false', '0', 'no'], true)) return 0;
    return null;
}

function erpApprovedMap(string $path): array
{
    $out = [];
    if (!is_file($path) || ($handle = fopen($path, 'rb')) === false) return $out;
    $headers = fgetcsv($handle, 0, ';');
    if (!$headers) { fclose($handle); return $out; }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]) ?? (string)$headers[0];
    while (($values = fgetcsv($handle, 0, ';')) !== false) {
        if (count($values) !== count($headers)) continue;
        $row = array_combine($headers, $values);
        if ($row) $out[implode('|', [$row['entidad'], $row['hoja_origen'], $row['id_origen']])] = $row;
    }
    fclose($handle);
    return $out;
}

/** Ejecuta una entidad recorriendo las filas físicas y agrupando sus continuaciones textuales. */
function erpForEachLogicalRecord(string $path, string $sheetName, array $keyHeaders, array $continuationHeaders, callable $callback, callable $issue): void
{
    $reader = new XlsxStreamReader($path);
    $headers = [];
    $current = null;
    $dispatch = static function (array $record) use ($callback, $issue, $path, $keyHeaders): void {
        try {
            $callback($record);
        } catch (Throwable $exception) {
            $sourceKey = [];
            foreach ($keyHeaders as $header) $sourceKey[] = erpRaw($record[$header] ?? null) ?? 'NULL';
            $issue('error_insert_registro', basename($path), (string)($record['_hoja'] ?? ''), (int)($record['_source_row_start'] ?? 0), implode('|', $sourceKey), $exception->getMessage());
        }
    };
    foreach ($reader->rows($sheetName) as $rowNumber => $cells) {
        $rowNumber = (int)$rowNumber;
        if ($rowNumber === 1) {
            foreach ($cells as $column => $value) {
                $header = normalizedHeader($value);
                if ($header !== '') $headers[$header] = $column;
            }
            continue;
        }
        $row = [];
        foreach ($headers as $header => $column) $row[$header] = $cells[$column] ?? null;
        $nonblank = array_filter($row, static fn($value) => erpRaw($value) !== null);
        if ($nonblank === []) continue;
        $keyValues = array_map(static fn($header) => erpRaw($row[$header] ?? null), $keyHeaders);
        $keyCount = count(array_filter($keyValues, static fn($value) => $value !== null));
        if ($keyCount === count($keyHeaders)) {
            if ($current !== null) $dispatch($current);
            $current = $row;
            $current['_hoja'] = $sheetName;
            $current['_fila_origen'] = $rowNumber;
            continue;
        }
        if ($keyCount === 0 && $current !== null) {
            $unexpected = [];
            foreach ($nonblank as $header => $_) if (!in_array($header, $continuationHeaders, true)) $unexpected[] = $header;
            if ($unexpected !== []) {
                $issue('continuacion_inesperada', basename($path), $sheetName, $rowNumber, null, implode(',', $unexpected));
                continue;
            }
            foreach ($continuationHeaders as $header) {
                $fragment = erpRaw($row[$header] ?? null);
                if ($fragment !== null) $current[$header] = trim((string)($current[$header] ?? '') . "\n" . $fragment);
            }
            $current['_fila_origen_fin'] = $rowNumber;
            continue;
        }
        $issue('clave_origen_incompleta', basename($path), $sheetName, $rowNumber, null, 'Clave compuesta incompleta; registro no importado.');
    }
    if ($current !== null) $dispatch($current);
    $reader->close();
}

function erpCatalogSource(string $path, string $sheet, string $idHeader, string $nameHeader): array
{
    $reader = new XlsxStreamReader($path);
    $headers = [];
    $out = [];
    foreach ($reader->rows($sheet) as $rowNumber => $cells) {
        if ((int)$rowNumber === 1) {
            foreach ($cells as $column => $value) {
                $header = normalizedHeader($value);
                if ($header !== '') $headers[$header] = $column;
            }
            continue;
        }
        $id = erpRaw($cells[$headers[$idHeader] ?? ''] ?? null);
        $name = erpRaw($cells[$headers[$nameHeader] ?? ''] ?? null);
        if ($id !== null && $name !== null) $out[$id] = $name;
    }
    $reader->close();
    return $out;
}

function erpCatalogRows(PDO $pdo, string $table, string $labelColumn): array
{
    return $pdo->query("SELECT `id`, `$labelColumn` AS `nombre` FROM `$table` ORDER BY `id`")->fetchAll(PDO::FETCH_ASSOC);
}

function erpEnsureCatalog(PDO $pdo, string $table, string $labelColumn, string $name, callable $issue): ?int
{
    $rows = erpCatalogRows($pdo, $table, $labelColumn);
    $matches = array_values(array_filter($rows, static fn($row) => normalizedCatalogName((string)$row['nombre']) === normalizedCatalogName($name)));
    if (count($matches) === 1) return (int)$matches[0]['id'];
    if (count($matches) > 1) {
        $issue('catalogo_destino_duplicado', $table, null, null, $name, 'IDs ' . implode('|', array_column($matches, 'id')) . '; requiere equivalencia confirmada, no se elige automáticamente.', true);
        return null;
    }
    $stmt = $pdo->prepare("INSERT INTO `$table` (`$labelColumn`) VALUES (?)");
    $stmt->execute([$name]);
    return (int)$pdo->lastInsertId();
}

function erpResolveMappedId(PDO $pdo, array $approved, string $entity, string $sheet, string $oldId, string $sourceName, string $table, string $labelColumn, callable $issue): ?int
{
    $key = implode('|', [$entity, $sheet, $oldId]);
    $row = $approved[$key] ?? null;
    if (is_array($row)) {
        $status = strtoupper(trim((string)($row['estado'] ?? '')));
        $targetId = trim((string)($row['id_destino_candidato'] ?? ''));
        $targetName = trim((string)($row['nombre_destino'] ?? '')) ?: $sourceName;
        if ($status === 'CONFIRMADO' && ctype_digit($targetId)) {
            $q = $pdo->prepare("SELECT `$labelColumn` FROM `$table` WHERE `id` = ?");
            $q->execute([(int)$targetId]);
            $existingName = $q->fetchColumn();
            if ($existingName !== false && normalizedCatalogName((string)$existingName) === normalizedCatalogName($targetName)) return (int)$targetId;
            $issue('mapa_destino_inconsistente', $table, $sheet, null, $oldId, 'El ID confirmado ' . $targetId . ' no coincide con el catálogo actual.', true);
            return null;
        }
        if ($status === 'ALTA_CATALOGO') {
            $sameName = array_values(array_filter(
                erpCatalogRows($pdo, $table, $labelColumn),
                static fn($candidate) => normalizedCatalogName((string)$candidate['nombre']) === normalizedCatalogName($targetName)
            ));
            if (count($sameName) === 1) {
                if ($targetId !== '' && (string)$sameName[0]['id'] !== $targetId) {
                    $issue('catalogo_id_fijo_conflictivo', $table, $sheet, null, $oldId, 'El nombre existe con ID ' . $sameName[0]['id'] . ', distinto del ID fijo aprobado ' . $targetId . '.', true);
                    return null;
                }
                return (int)$sameName[0]['id'];
            }
            if (count($sameName) > 1) {
                $issue('catalogo_nombre_ambiguo', $table, $sheet, null, $oldId, 'El nombre ya existe con varios IDs; no se inserta ni se elige automáticamente.', true);
                return null;
            }
            if ($targetId !== '' && ctype_digit($targetId)) {
                $q = $pdo->prepare("SELECT `$labelColumn` FROM `$table` WHERE `id` = ?");
                $q->execute([(int)$targetId]);
                $existingName = $q->fetchColumn();
                if ($existingName === false) {
                    $pdo->prepare("INSERT INTO `$table` (`id`, `$labelColumn`) VALUES (?, ?)")->execute([(int)$targetId, $targetName]);
                    return (int)$targetId;
                }
                if (normalizedCatalogName((string)$existingName) === normalizedCatalogName($targetName)) return (int)$targetId;
                $issue('catalogo_id_conflictivo', $table, $sheet, null, $oldId, 'El ID fijo ' . $targetId . ' ya tiene otro significado.', true);
                return null;
            }
            return erpEnsureCatalog($pdo, $table, $labelColumn, $targetName, $issue);
        }
    }
    $matches = array_values(array_filter(
        erpCatalogRows($pdo, $table, $labelColumn),
        static fn($candidate) => normalizedCatalogName((string)$candidate['nombre']) === normalizedCatalogName($sourceName)
    ));
    if (count($matches) === 1) return (int)$matches[0]['id'];
    if (count($matches) > 1) {
        $issue('catalogo_mapeo_ambiguo', $table, $sheet, null, $oldId, 'Coincidencia por nombre con varios IDs: ' . implode('|', array_column($matches, 'id')), true);
    } else {
        $issue('catalogo_mapeo_ausente', $table, $sheet, null, $oldId, 'Falta una equivalencia aprobada; no se creará automáticamente: ' . $sourceName, true);
    }
    return null;
}

function erpInsertOrReuse(PDO $pdo, string $table, array $data, string $whereSql, array $whereParams, callable $issue): array
{
    $find = $pdo->prepare("SELECT `id` FROM `$table` WHERE $whereSql LIMIT 2");
    $find->execute($whereParams);
    $found = $find->fetchAll(PDO::FETCH_COLUMN);
    if (count($found) === 1) return ['id' => (int)$found[0], 'insertado' => false];
    if (count($found) > 1) {
        $issue('duplicado_destino', $table, null, null, implode(',', $whereParams), 'Más de un registro coincide con la clave natural. No se insertó.', true);
        return ['id' => null, 'insertado' => false];
    }
    $columns = array_keys($data);
    $quoted = array_map(static fn($column) => '`' . str_replace('`', '``', $column) . '`', $columns);
    $sql = 'INSERT INTO `' . $table . '` (' . implode(',', $quoted) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
    $insert = $pdo->prepare($sql);
    $insert->execute(array_values($data));
    return ['id' => (int)$pdo->lastInsertId(), 'insertado' => true];
}

function erpAssertMigrationSchema(PDO $pdo): void
{
    $required = [
        'presupuestos' => ['emisor_origen', 'cliente_origen'],
        'sitios' => ['directorio', 'id_cliente_historico'],
        'proyectos' => ['usuario_origen', 'fecha_alta_o_edicion', 'monto_presupuestado', 'monto_presupuestado_uss', 'monto_facturado', 'monto_facturado_uss', 'id_cliente_historico', 'directorio'],
        'tareas' => ['id_tarea_origen', 'id_empresa_origen', 'tarea_origen'],
    ];
    $missing = [];
    $check = $pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    foreach ($required as $table => $columns) {
        foreach ($columns as $column) {
            $check->execute([$table, $column]);
            if ((int)$check->fetchColumn() === 0) $missing[] = $table . '.' . $column;
        }
    }
    $nullableColumns = [
        'presupuestos' => ['id_cuenta', 'id_moneda', 'id_linea_negocio'],
        'sitios' => ['id_cuenta_duenio', 'id_pais', 'id_provincia', 'id_localidad'],
        'proyectos' => ['id_cliente', 'id_gerente', 'id_usuario', 'fecha_pedido'],
    ];
    $nullableCheck = $pdo->prepare('SELECT `IS_NULLABLE` FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    foreach ($nullableColumns as $table => $columns) {
        foreach ($columns as $column) {
            $nullableCheck->execute([$table, $column]);
            if (strtoupper((string)$nullableCheck->fetchColumn()) !== 'YES') $missing[] = $table . '.' . $column . ' (debe admitir NULL)';
        }
    }
    if ($missing !== []) {
        throw new RuntimeException('Faltan cambios de esquema. Revise y ejecute manualmente la sección ERP de consultas.sql: ' . implode(', ', $missing));
    }
}

function erpRunImport(PDO $pdo, string $mode, string $excelDir, string $scriptDir, string $runId, callable $writeIssue, callable $writeProgress): array
{
    erpAssertMigrationSchema($pdo);
    $approved = erpApprovedMap($scriptDir . DIRECTORY_SEPARATOR . 'mapeos_candidatos.csv');
    $issues = 0;
    $blockers = 0;
    $counts = [];
    $siteIds = [];
    $projectIds = [];
    $nulls = [];
    $reportDir = dirname($scriptDir) . DIRECTORY_SEPARATOR . 'reportes';
    $equivalencePath = $reportDir . DIRECTORY_SEPARATOR . 'equivalencias_' . $mode . '_' . $runId . '.csv';
    $equivalenceHandle = fopen($equivalencePath, 'ab');
    if ($equivalenceHandle === false) throw new RuntimeException('No se pudo crear el archivo de equivalencias.');
    if (filesize($equivalencePath) === 0) {
        fwrite($equivalenceHandle, "\xEF\xBB\xBF");
        fputcsv($equivalenceHandle, ['entidad', 'hoja_origen', 'clave_origen', 'id_destino', 'modo'], ';');
    }
    $writeEquivalence = static function (string $entity, string $sheet, string $sourceKey, int $targetId) use ($equivalenceHandle, $mode): void {
        fputcsv($equivalenceHandle, [$entity, $sheet, $sourceKey, $targetId, $mode], ';');
    };
    $log = static function (string $kind, string $file, string $sheet, ?int $row, ?string $key, string $detail, bool $blocking = false) use (&$issues, &$blockers, $writeIssue): void {
        $issues++;
        if ($blocking) $blockers++;
        $writeIssue(['tipo' => $kind, 'archivo' => $file, 'hoja' => $sheet, 'fila' => $row, 'clave_origen' => $key, 'detalle' => $detail]);
    };
    $sourceCompany = ['NHC' => 1, 'NHNET' => 2];
    $sourceProjectTypes = [];
    foreach (['NHC', 'NHNET'] as $sheet) $sourceProjectTypes[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'TipoTrabajo.xlsx', $sheet, 'IdTipoTrabajo', 'Nombre');
    $sourceTaskTypes = [];
    foreach (['NHC', 'NHNET'] as $sheet) $sourceTaskTypes[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'Tipos de Tarea.xlsx', $sheet, 'IdTipoTarea', 'Nombre');
    $sourceStates = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'EstadoOperativoTrabajo.xlsx', 'NHC-NHNET', 'IdEstadoOperativoTrabajo', 'Estado');
    $sourceStructures = [];
    foreach (['NHC', 'NHNET'] as $sheet) $sourceStructures[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'TipoEstructura.xlsx', $sheet, 'Id', 'Nombre');
    $sourceMounts = [];
    foreach (['NHC', 'NHNET'] as $sheet) $sourceMounts[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'TipoMontaje.xlsx', $sheet, 'Id', 'Nombre');

    $foreignKeysDisabled = false;
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $foreignKeysDisabled = true;
        $pdo->beginTransaction();
        foreach ([1 => 'NH Construcciones', 2 => 'NH Net'] as $companyId => $companyName) {
            $companyQuery = $pdo->prepare('SELECT `empresa` FROM `empresas` WHERE `id` = ?');
            $companyQuery->execute([$companyId]);
            if (normalizedCatalogName((string)$companyQuery->fetchColumn()) !== normalizedCatalogName($companyName)) {
                throw new RuntimeException('La empresa destino ' . $companyId . ' no coincide con el mapa aprobado (' . $companyName . ').');
            }
        }
        $unknownUserQuery = $pdo->query('SELECT `usuario` FROM `usuarios` WHERE `id` = 29');
        if (normalizedCatalogName((string)$unknownUserQuery->fetchColumn()) !== normalizedCatalogName('Desconocido')) {
            throw new RuntimeException('No se encontró `usuarios.id=29` con nombre Desconocido en esta base.');
        }
        $sectorUnknown = erpEnsureCatalog($pdo, 'sectores', 'sector', 'Desconocido', $log);
        $lineIndefinida = erpEnsureCatalog($pdo, 'lineas_negocio', 'linea_negocio', 'Indefinida', $log);
        $desconocidoUser = 29;
        if ($sectorUnknown === null || $lineIndefinida === null) {
            throw new RuntimeException('No se pudo resolver el sector Desconocido o la línea Indefinida.');
        }

        // Catálogos por significado; los IDs antiguos se conservan en el mapa de origen.
        $typeProjectMap = $stateMap = $taskTypeMap = $structureMap = $mountMap = [];
        foreach (['NHC', 'NHNET'] as $sheet) {
            foreach ($sourceProjectTypes[$sheet] as $oldId => $name) {
                $typeProjectMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_proyecto', $sheet, (string)$oldId, $name, 'tipos_proyecto', 'tipo', $log);
            }
            foreach ($sourceTaskTypes[$sheet] as $oldId => $name) {
                $taskTypeMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_tarea', $sheet, (string)$oldId, $name, 'tipos_tarea', 'tipo', $log);
            }
            foreach ($sourceStructures[$sheet] as $oldId => $name) {
                if ($sheet === 'NHC' && (int)$oldId <= 6) {
                    $structureQuery = $pdo->prepare('SELECT `id` FROM `tipos_estructura` WHERE `id` = ?');
                    $structureQuery->execute([(int)$oldId]);
                    $structureMap[$sheet][$oldId] = $structureQuery->fetchColumn() === false ? null : (int)$oldId;
                    if ($structureMap[$sheet][$oldId] === null) $log('estructura_nhc_id_ausente', 'TipoEstructura.xlsx', $sheet, null, (string)$oldId, 'El ID directo no existe en destino.', true);
                } else {
                    $structureMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_estructura', $sheet, (string)$oldId, $name, 'tipos_estructura', 'tipo', $log);
                }
            }
            foreach ($sourceMounts[$sheet] as $oldId => $name) {
                $mountMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_montaje', $sheet, (string)$oldId, $name, 'tipos_montaje', 'tipo', $log);
            }
        }
        foreach ($sourceStates as $oldId => $name) {
            $stateMap[$oldId] = erpResolveMappedId($pdo, $approved, 'estado_proyecto', 'NHC-NHNET', (string)$oldId, $name, 'estados_proyecto', 'estado', $log);
        }

        $tableStats = ['sitios' => ['insertados' => 0, 'reutilizados' => 0], 'proyectos' => ['insertados' => 0, 'reutilizados' => 0], 'presupuestos' => ['insertados' => 0, 'reutilizados' => 0], 'tareas' => ['insertados' => 0, 'reutilizados' => 0]];
        $progressCounts = [];
        $progress = static function (string $table, int $done) use ($writeProgress, &$progressCounts): void {
            $progressCounts[$table] = $done;
            if ($done !== 1 && ($done % 250) !== 0) return;
            $writeProgress(['estado' => 'importando', 'etapa' => $table, 'registros' => $done]);
        };
        $countNulls = static function (string $table, array $data) use (&$nulls): void {
            foreach ($data as $field => $value) {
                if ($value === null) $nulls[$table][$field] = ($nulls[$table][$field] ?? 0) + 1;
            }
        };
        $nullableRaw = static fn($value) => erpRaw($value);
        $insertSite = function (array $r) use ($pdo, $sourceCompany, $structureMap, $mountMap, &$siteIds, &$tableStats, $nullableRaw, $log, $progress, $writeEquivalence): void {
            $sheet = $r['_hoja']; $company = $sourceCompany[$sheet];
            $site = (string)erpRaw($r['IdSitio']); $sub = (string)erpRaw($r['SubSitio']);
            $typeStructure = erpRaw($r['TipoEstructura']); $typeMount = erpRaw($r['TipoMontaje']);
            $values = [
                'id_sitio_superior' => null, 'nombre' => $nullableRaw($r['Nombre']) ?? '', 'direccion' => $nullableRaw($r['Direccion']) ?? '',
                'latitud' => $nullableRaw($r['Latitud']) ?? '', 'longitud' => $nullableRaw($r['Longitud']) ?? '',
                'observaciones' => $nullableRaw($r['Observaciones']) ?? '', 'id_pais' => $nullableRaw($r['IdPais']),
                'id_provincia' => $nullableRaw($r['IdProvincia']), 'id_localidad' => $nullableRaw($r['IdLocalidad']),
                'id_tipo_estructura' => $typeStructure === null ? null : ($structureMap[$sheet][$typeStructure] ?? null),
                'altura' => erpParseNumber($r['Altura']), 'ancho_cara' => erpParseNumber($r['AnchoCara']), 'peso_estructura' => erpParseNumber($r['PesoEstructura']),
                'id_tipo_montaje' => $typeMount === null ? null : ($mountMap[$sheet][$typeMount] ?? null),
                'paso' => erpParseNumber($r['Paso']), 'beta' => erpParseNumber($r['Beta']), 'rugosidad' => $nullableRaw($r['Rugosidad']),
                'id_cuenta_duenio' => $nullableRaw($r['IdCliente']), 'nro_subsitio' => (int)$sub, 'nro_sitio' => (int)$site,
                'id_empresa' => $company, 'directorio' => $nullableRaw($r['Directorio']), 'id_cliente_historico' => $nullableRaw($r['IdClienteHistorico']),
            ];
            $countNulls('sitios', $values);
            $key = $sheet . '|' . $site . '|' . $sub;
            $stmt = $pdo->prepare('SELECT id FROM sitios WHERE id_empresa=? AND nro_sitio=? AND nro_subsitio=? LIMIT 2');
            $stmt->execute([$company, $site, $sub]); $found = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (count($found) > 1) { $log('clave_destino_duplicada', 'Sitios.xlsx', $sheet, $r['_source_row_start'], $key, 'Hay más de un sitio con esta clave destino.', true); return; }
            if (count($found) === 1) { $siteIds[$key] = (int)$found[0]; $tableStats['sitios']['reutilizados']++; $writeEquivalence('sitios', $sheet, $site . '/' . $sub, (int)$found[0]); return; }
            $result = erpInsertOrReuse($pdo, 'sitios', $values, 'id_empresa=? AND nro_sitio=? AND nro_subsitio=?', [$company, $site, $sub], $log);
            if ($result['id'] !== null) { $siteIds[$key] = $result['id']; $tableStats['sitios'][$result['insertado'] ? 'insertados' : 'reutilizados']++; $writeEquivalence('sitios', $sheet, $site . '/' . $sub, $result['id']); }
            $progress('sitios', array_sum($tableStats['sitios']));
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Sitios.xlsx', $sheet, ['IdSitio', 'SubSitio'], ['Observaciones'], $insertSite, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $resolveAccountUser = static function (?string $value) use ($pdo): ?int {
            if ($value === null || trim($value) === '') return null;
            $q = $pdo->prepare('SELECT `id` FROM `usuarios` WHERE LOWER(TRIM(`usuario`)) = LOWER(TRIM(?))');
            $q->execute([$value]);
            $users = $q->fetchAll(PDO::FETCH_COLUMN);
            if (count($users) === 1) return (int)$users[0];
            $q = $pdo->prepare('SELECT `id_usuario` FROM `cuentas` WHERE LOWER(TRIM(`nombre`)) = LOWER(TRIM(?)) AND `id_usuario` IS NOT NULL');
            $q->execute([$value]);
            $accountUsers = $q->fetchAll(PDO::FETCH_COLUMN);
            return count($accountUsers) === 1 ? (int)$accountUsers[0] : null;
        };

        $insertProject = function (array $r) use ($pdo, $sourceCompany, $typeProjectMap, $stateMap, $lineIndefinida, &$siteIds, &$projectIds, &$tableStats, $nullableRaw, $resolveAccountUser, $log, $progress, $writeEquivalence): void {
            $sheet = $r['_hoja']; $company = $sourceCompany[$sheet];
            $site = (string)erpRaw($r['Sitio']); $sub = (string)erpRaw($r['SubSitio']); $number = (string)erpRaw($r['NumeroDeTrabajo']);
            $sourceKey = implode('|', [$sheet, $site, $sub, $number]);
            $siteKey = implode('|', [$sheet, $site, $sub]);
            $siteId = $siteIds[$siteKey] ?? null;
            if ($siteId === null) {
                $q = $pdo->prepare('SELECT `id` FROM `sitios` WHERE `id_empresa` = ? AND `nro_sitio` = ? AND `nro_subsitio` = ? LIMIT 2');
                $q->execute([$company, $site, $sub]); $found = $q->fetchAll(PDO::FETCH_COLUMN);
                if (count($found) === 1) $siteId = (int)$found[0];
            }
            if ($siteId === null) { $log('sitio_origen_sin_equivalencia', 'Trabajos.xlsx', $sheet, (int)$r['_source_row_start'], $sourceKey, 'No se encontró el sitio/subsitio destino.', true); return; }
            $sourceTypeId = (string)erpRaw($r['IdTipoTrabajo']);
            $sourceStateId = (string)erpRaw($r['IdEstadoOperativoTrabajo']);
            $typeId = $typeProjectMap[$sheet][$sourceTypeId] ?? null;
            $stateId = $stateMap[$sourceStateId] ?? null;
            if ($typeId === null || $stateId === null) { $log('catalogo_proyecto_sin_mapa', 'Trabajos.xlsx', $sheet, (int)$r['_source_row_start'], $sourceKey, 'Falta equivalencia de tipo o estado de proyecto.', true); return; }
            $observations = [];
            foreach (['DatosAdicionales', 'DatosAdicionales2'] as $field) { $text = $nullableRaw($r[$field]); if ($text !== null) $observations[] = $field . ':' . PHP_EOL . $text; }
            $userName = $nullableRaw($r['Usuario']);
            $userId = $resolveAccountUser($userName);
            if ($userName !== null && $userId === null) $log('usuario_proyecto_sin_coincidencia', 'Trabajos.xlsx', $sheet, (int)$r['_source_row_start'], $sourceKey, 'id_usuario quedará NULL; se conserva el texto en usuario_origen.');
            $data = [
                'id_sitio' => $siteId, 'descripcion' => $nullableRaw($r['Descripcion']) ?? '', 'id_tipo_proyecto' => $typeId,
                'observaciones' => implode(PHP_EOL . PHP_EOL, $observations), 'solicitante' => $nullableRaw($r['SolicitadoPor']) ?? '',
                'fecha_pedido' => erpParseDate($r['FechaPedido']), 'fecha_entrega' => erpParseDate($r['FechaEntrega']),
                'id_estado_proyecto' => $stateId, 'id_usuario' => $userId, 'informacion_entrada' => $nullableRaw($r['DatosDeEntrada']),
                'facturado' => erpParseBoolean($r['Facturado']), 'id_gerente' => $nullableRaw($r['IdGerente']),
                'id_linea_negocio' => $lineIndefinida, 'anulado' => 0, 'id_cliente' => $nullableRaw($r['IdCliente']),
                'nombre' => $nullableRaw($r['Nombre']) ?? '', 'tags' => '', 'nro' => (int)$number,
                'usuario_origen' => $userName, 'fecha_alta_o_edicion' => erpParseDateTime($r['FechaAltaOEdicion']),
                'monto_presupuestado' => erpParseNumber($r['MontoPresupuestado']), 'monto_presupuestado_uss' => erpParseNumber($r['MontoPresupuestadoUSS']),
                'monto_facturado' => erpParseNumber($r['MontoFacturado']), 'monto_facturado_uss' => erpParseNumber($r['MontoFacturadoUSS']),
                'id_cliente_historico' => $nullableRaw($r['IdClienteHistorico']), 'directorio' => $nullableRaw($r['Directorio']),
            ];
            $countNulls('proyectos', $data);
            $result = erpInsertOrReuse($pdo, 'proyectos', $data, '`id_sitio` = ? AND `nro` = ?', [$siteId, $number], $log);
            if ($result['id'] !== null) { $projectIds[$sourceKey] = $result['id']; $tableStats['proyectos'][$result['insertado'] ? 'insertados' : 'reutilizados']++; $writeEquivalence('proyectos', $sheet, $site . '/' . $sub . '/' . $number, $result['id']); }
            $progress('proyectos', array_sum($tableStats['proyectos']));
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Trabajos.xlsx', $sheet, ['Sitio', 'SubSitio', 'NumeroDeTrabajo'], ['Descripcion', 'DatosDeEntrada', 'DatosAdicionales', 'DatosAdicionales2'], $insertProject, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $insertBudget = function (array $r) use ($pdo, $sourceCompany, $desconocidoUser, &$tableStats, $nullableRaw, $resolveAccountUser, $log, $progress, $writeEquivalence): void {
            $sheet = $r['_hoja']; $company = $sourceCompany[$sheet];
            $number = (int)erpRaw($r['Numero']); $revision = (int)erpRaw($r['Revision']);
            if ($sheet === 'NHC' && in_array($number, [0, 99, 100], true)) return;
            $emisor = $nullableRaw($r['Emisor']);
            $mappedUserId = $resolveAccountUser($emisor);
            if ($emisor !== null && $mappedUserId === null) $log('emisor_sin_coincidencia_unica', 'Cotizaciones.xlsx', $sheet, (int)$r['_source_row_start'], (string)$number, 'Se asignó usuarios.id=29 y se conserva el texto en emisor_origen.');
            $userId = $mappedUserId ?? $desconocidoUser;
            $data = [
                'nro' => $number, 'id_empresa' => $company, 'nro_revision' => $revision,
                'fecha' => erpParseDate($r['Fecha']), 'id_cuenta' => $nullableRaw($r['IdCliente']),
                'solicitante' => $nullableRaw($r['Solicitante']), 'referencia' => $nullableRaw($r['Referencia']),
                'descripcion' => $nullableRaw($r['Descripcion']), 'id_moneda' => $nullableRaw($r['IdMoneda']),
                'monto' => erpParseNumber($r['Monto']), 'adjudicado' => erpParseBoolean($r['Adjudicado']),
                'observaciones' => $nullableRaw($r['Observaciones']), 'certificacion' => '', 'forma_pago' => '',
                'plazo_entrega_dias' => null, 'validez_oferta_dias' => null, 'id_usuario' => $userId,
                'anulado' => 0, 'es_marco' => erpParseBoolean($r['EsMarco']), 'id_linea_negocio' => null,
                'fecha_hora_alta' => date('Y-m-d H:i:s'), 'comentarios_revision' => null, 'fecha_hora_revision' => null,
                'emisor_origen' => $emisor, 'cliente_origen' => $nullableRaw($r['Cliente']),
            ];
            $countNulls('presupuestos', $data);
            $result = erpInsertOrReuse($pdo, 'presupuestos', $data, '`id_empresa` = ? AND `nro` = ? AND `nro_revision` = ?', [$company, $number, $revision], $log);
            if ($result['id'] !== null) { $tableStats['presupuestos'][$result['insertado'] ? 'insertados' : 'reutilizados']++; $writeEquivalence('presupuestos', $sheet, $number . '/' . $revision, $result['id']); }
            $progress('presupuestos', array_sum($tableStats['presupuestos']));
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Cotizaciones.xlsx', $sheet, ['Numero', 'Revision'], ['Descripcion', 'Observaciones'], $insertBudget, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $insertTask = function (array $r) use ($pdo, $sourceCompany, $taskTypeMap, $sectorUnknown, &$projectIds, &$tableStats, $nullableRaw, $log, $progress, $writeEquivalence): void {
            $sheet = $r['_hoja']; $company = $sourceCompany[$sheet];
            $sourceTaskId = (string)erpRaw($r['IdTareaDeTrabajo']);
            $site = (string)erpRaw($r['Sitio']); $sub = (string)erpRaw($r['SubSitio']); $job = (string)erpRaw($r['NumeroDeTrabajo']);
            $projectKey = implode('|', [$sheet, $site, $sub, $job]);
            $projectId = $projectIds[$projectKey] ?? null;
            if ($projectId === null) { $log('proyecto_origen_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, (int)$r['_source_row_start'], $sourceTaskId, 'No se encontró el proyecto destino.', true); return; }
            $oldType = (string)erpRaw($r['IdTipoTarea']); $typeId = $taskTypeMap[$sheet][$oldType] ?? null;
            if ($typeId === null) { $log('tipo_tarea_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, (int)$r['_source_row_start'], $sourceTaskId, 'No se resolvió el tipo de tarea.', true); return; }
            $data = [
                'id_proyecto' => $projectId, 'estructura' => '', 'id_sector' => $sectorUnknown,
                'id_tipo_tarea' => $typeId, 'id_recurso' => $nullableRaw($r['IdRecurso']),
                'observaciones' => $nullableRaw($r['Observaciones']), 'id_coordinador' => $nullableRaw($r['IdCoordinador']),
                'fecha_inicio_estimada' => erpParseDate($r['FechaDeInicioPrevista']), 'fecha_fin_estimada' => erpParseDate($r['FechaFinalPrevista']),
                'fecha_inicio_real' => erpParseDate($r['FechaDeInicioReal']), 'fecha_fin_real' => erpParseDate($r['FechaFinalReal']),
                'anulado' => 0, 'id_tarea_origen' => (int)$sourceTaskId, 'id_empresa_origen' => $company,
                'tarea_origen' => $nullableRaw($r['Tarea']),
            ];
            $countNulls('tareas', $data);
            $result = erpInsertOrReuse($pdo, 'tareas', $data, '`id_empresa_origen` = ? AND `id_tarea_origen` = ?', [$company, $sourceTaskId], $log);
            if ($result['id'] !== null) { $tableStats['tareas'][$result['insertado'] ? 'insertados' : 'reutilizados']++; $writeEquivalence('tareas', $sheet, $sourceTaskId, $result['id']); }
            $progress('tareas', array_sum($tableStats['tareas']));
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Tareas de Trabajos.xlsx', $sheet, ['IdTareaDeTrabajo'], ['Observaciones'], $insertTask, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        if ($mode === 'probar') {
            $pdo->rollBack();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            fclose($equivalenceHandle);
            return ['estado' => 'prueba_rollback', 'tablas' => $tableStats, 'nulls_por_tabla_campo' => $nulls, 'incidencias' => $issues, 'bloqueantes' => $blockers, 'mapeo_generado' => $equivalencePath];
        }
        if ($blockers > 0) {
            $pdo->rollBack();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            fclose($equivalenceHandle);
            return ['estado' => 'rollback_por_bloqueantes', 'tablas' => $tableStats, 'nulls_por_tabla_campo' => $nulls, 'incidencias' => $issues, 'bloqueantes' => $blockers, 'mapeo_generado' => $equivalencePath];
        }
        $pdo->commit();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        fclose($equivalenceHandle);
        return ['estado' => 'confirmada', 'tablas' => $tableStats, 'nulls_por_tabla_campo' => $nulls, 'incidencias' => $issues, 'bloqueantes' => $blockers, 'mapeo_generado' => $equivalencePath];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($foreignKeysDisabled) {
            try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Throwable) {}
        }
        if (is_resource($equivalenceHandle)) fclose($equivalenceHandle);
        throw $e;
    }
}
