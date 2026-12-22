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
            $issue('error_insert_registro', basename($path), (string)($record['_hoja'] ?? ''), (int)($record['_fila_origen'] ?? 0), implode('|', $sourceKey), $exception->getMessage());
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

function erpPreviewNewCatalogLabel(string $name, ?string $fixedId = null): string
{
    return $fixedId !== null && $fixedId !== ''
        ? 'Nuevo (ID ' . $fixedId . '): ' . $name
        : 'Nuevo: ' . $name;
}

function erpEnsureCatalog(PDO $pdo, string $table, string $labelColumn, string $name, callable $issue, bool $dryRun = false): int|string|null
{
    $rows = erpCatalogRows($pdo, $table, $labelColumn);
    $matches = array_values(array_filter($rows, static fn($row) => normalizedCatalogName((string)$row['nombre']) === normalizedCatalogName($name)));
    if (count($matches) === 1) return (int)$matches[0]['id'];
    if (count($matches) > 1) {
        $issue('catalogo_destino_duplicado', $table, null, null, $name, 'IDs ' . implode('|', array_column($matches, 'id')) . '; requiere equivalencia confirmada, no se elige automáticamente.', true);
        return null;
    }
    if ($dryRun) return erpPreviewNewCatalogLabel($name);
    $stmt = $pdo->prepare("INSERT INTO `$table` (`$labelColumn`) VALUES (?)");
    $stmt->execute([$name]);
    return (int)$pdo->lastInsertId();
}

function erpResolveMappedId(PDO $pdo, array $approved, string $entity, string $sheet, string $oldId, string $sourceName, string $table, string $labelColumn, callable $issue, bool $dryRun = false): int|string|null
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
                    if ($dryRun) return erpPreviewNewCatalogLabel($targetName, $targetId);
                    $pdo->prepare("INSERT INTO `$table` (`id`, `$labelColumn`) VALUES (?, ?)")->execute([(int)$targetId, $targetName]);
                    return (int)$targetId;
                }
                if (normalizedCatalogName((string)$existingName) === normalizedCatalogName($targetName)) return (int)$targetId;
                $issue('catalogo_id_conflictivo', $table, $sheet, null, $oldId, 'El ID fijo ' . $targetId . ' ya tiene otro significado.', true);
                return null;
            }
            if ($dryRun) return erpPreviewNewCatalogLabel($targetName);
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

function erpResolveAccountUser(PDO $pdo, ?string $value): ?int
{
    if ($value === null || trim($value) === '') return null;
    $q = $pdo->prepare('SELECT `id` FROM `usuarios` WHERE LOWER(TRIM(`usuario`)) = LOWER(TRIM(?))');
    $q->execute([$value]);
    $users = $q->fetchAll(PDO::FETCH_COLUMN);
    if (count($users) === 1) return (int)$users[0];
    $q = $pdo->prepare('SELECT `id_usuario` FROM `cuentas` WHERE LOWER(TRIM(`nombre`)) = LOWER(TRIM(?)) AND `id_usuario` IS NOT NULL');
    $q->execute([$value]);
    $accountUsers = $q->fetchAll(PDO::FETCH_COLUMN);
    return count($accountUsers) === 1 ? (int)$accountUsers[0] : null;
}

function erpIsExcludedBudgetRecord(array $r): bool
{
    return ($r['_hoja'] ?? '') === 'NHC' && in_array((int)erpRaw($r['Numero'] ?? null), [0, 99, 100], true);
}

function erpBuildSiteRecord(array $r, array $structureMap, array $mountMap, array $sourceCompany): array
{
    $sheet = (string)$r['_hoja'];
    $company = $sourceCompany[$sheet];
    $site = (string)erpRaw($r['IdSitio'] ?? null);
    $sub = (string)erpRaw($r['SubSitio'] ?? null);
    $typeStructure = erpRaw($r['TipoEstructura'] ?? null);
    $typeMount = erpRaw($r['TipoMontaje'] ?? null);
    $values = [
        'id_sitio_superior' => null, 'nombre' => erpRaw($r['Nombre'] ?? null) ?? '', 'direccion' => erpRaw($r['Direccion'] ?? null) ?? '',
        'latitud' => erpRaw($r['Latitud'] ?? null) ?? '', 'longitud' => erpRaw($r['Longitud'] ?? null) ?? '',
        'observaciones' => erpRaw($r['Observaciones'] ?? null) ?? '', 'id_pais' => erpRaw($r['IdPais'] ?? null),
        'id_provincia' => erpRaw($r['IdProvincia'] ?? null), 'id_localidad' => erpRaw($r['IdLocalidad'] ?? null),
        'id_tipo_estructura' => $typeStructure === null ? null : ($structureMap[$sheet][$typeStructure] ?? null),
        'altura' => erpParseNumber($r['Altura'] ?? null), 'ancho_cara' => erpParseNumber($r['AnchoCara'] ?? null), 'peso_estructura' => erpParseNumber($r['PesoEstructura'] ?? null),
        'id_tipo_montaje' => $typeMount === null ? null : ($mountMap[$sheet][$typeMount] ?? null),
        'paso' => erpParseNumber($r['Paso'] ?? null), 'beta' => erpParseNumber($r['Beta'] ?? null), 'rugosidad' => erpRaw($r['Rugosidad'] ?? null),
        'id_cuenta_duenio' => erpRaw($r['IdCliente'] ?? null), 'nro_subsitio' => (int)$sub, 'nro_sitio' => (int)$site,
        'id_empresa' => $company, 'directorio' => erpRaw($r['Directorio'] ?? null), 'id_cliente_historico' => erpRaw($r['IdClienteHistorico'] ?? null),
    ];
    return [
        'entity' => 'sitios', 'table' => 'sitios', 'file' => 'Sitios.xlsx', 'sheet' => $sheet,
        'source_key' => $sheet . '|' . $site . '|' . $sub, 'natural_key' => $company . '|' . $site . '|' . $sub,
        'display_key' => $site . '/' . $sub, 'company_id' => $company, 'company' => $sourceCompany[$sheet] === 1 ? 'NH Construcciones' : 'NH Net',
        'site' => $site, 'sub' => $sub, 'values' => $values,
    ];
}

function erpBuildProjectRecord(array $r, mixed $siteId, array $typeProjectMap, array $stateMap, mixed $lineIndefinida, ?int $userId, array $sourceCompany): array
{
    $sheet = (string)$r['_hoja'];
    $company = $sourceCompany[$sheet];
    $site = (string)erpRaw($r['Sitio'] ?? null);
    $sub = (string)erpRaw($r['SubSitio'] ?? null);
    $number = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
    $sourceKey = implode('|', [$sheet, $site, $sub, $number]);
    $observations = [];
    foreach (['DatosAdicionales', 'DatosAdicionales2'] as $field) {
        $text = erpRaw($r[$field] ?? null);
        if ($text !== null) $observations[] = $field . ':' . PHP_EOL . $text;
    }
    $userName = erpRaw($r['Usuario'] ?? null);
    $sourceTypeId = (string)erpRaw($r['IdTipoTrabajo'] ?? null);
    $sourceStateId = (string)erpRaw($r['IdEstadoOperativoTrabajo'] ?? null);
    $typeId = $typeProjectMap[$sheet][$sourceTypeId] ?? null;
    $stateId = $stateMap[$sourceStateId] ?? null;
    $data = [
        'id_sitio' => $siteId, 'descripcion' => erpRaw($r['Descripcion'] ?? null) ?? '', 'id_tipo_proyecto' => $typeId,
        'observaciones' => implode(PHP_EOL . PHP_EOL, $observations), 'solicitante' => erpRaw($r['SolicitadoPor'] ?? null) ?? '',
        'fecha_pedido' => erpParseDate($r['FechaPedido'] ?? null), 'fecha_entrega' => erpParseDate($r['FechaEntrega'] ?? null),
        'id_estado_proyecto' => $stateId, 'id_usuario' => $userId, 'informacion_entrada' => erpRaw($r['DatosDeEntrada'] ?? null),
        'facturado' => erpParseBoolean($r['Facturado'] ?? null), 'id_gerente' => erpRaw($r['IdGerente'] ?? null),
        'id_linea_negocio' => $lineIndefinida, 'anulado' => 0, 'id_cliente' => erpRaw($r['IdCliente'] ?? null),
        'nombre' => erpRaw($r['Nombre'] ?? null) ?? '', 'tags' => '', 'nro' => (int)$number,
        'usuario_origen' => $userName, 'fecha_alta_o_edicion' => erpParseDateTime($r['FechaAltaOEdicion'] ?? null),
        'monto_presupuestado' => erpParseNumber($r['MontoPresupuestado'] ?? null), 'monto_presupuestado_uss' => erpParseNumber($r['MontoPresupuestadoUSS'] ?? null),
        'monto_facturado' => erpParseNumber($r['MontoFacturado'] ?? null), 'monto_facturado_uss' => erpParseNumber($r['MontoFacturadoUSS'] ?? null),
        'id_cliente_historico' => erpRaw($r['IdClienteHistorico'] ?? null), 'directorio' => erpRaw($r['Directorio'] ?? null),
    ];
    return [
        'entity' => 'proyectos', 'table' => 'proyectos', 'file' => 'Trabajos.xlsx', 'sheet' => $sheet,
        'source_key' => $sourceKey, 'natural_key' => $siteId . '|' . $number,
        'display_key' => $site . '/' . $sub . '/' . $number, 'company_id' => $company, 'company' => $company === 1 ? 'NH Construcciones' : 'NH Net',
        'site' => $site, 'sub' => $sub, 'number' => $number, 'site_key' => $sheet . '|' . $site . '|' . $sub,
        'user_name' => $userName, 'user_id' => $userId, 'type_id' => $typeId, 'state_id' => $stateId, 'values' => $data,
    ];
}

function erpBuildBudgetRecord(array $r, ?int $mappedUserId, int $desconocidoUser, array $sourceCompany): ?array
{
    if (erpIsExcludedBudgetRecord($r)) return null;
    $sheet = (string)$r['_hoja'];
    $company = $sourceCompany[$sheet];
    $number = (int)erpRaw($r['Numero'] ?? null);
    $revision = (int)erpRaw($r['Revision'] ?? null);
    $emisor = erpRaw($r['Emisor'] ?? null);
    $userId = $mappedUserId ?? $desconocidoUser;
    $sourceCurrencyId = erpRaw($r['IdMoneda'] ?? null);
    $currencyId = match ($sourceCurrencyId) {
        '1' => '2',
        '2' => '1',
        default => $sourceCurrencyId,
    };
    $data = [
        'nro' => $number, 'id_empresa' => $company, 'nro_revision' => $revision,
        'fecha' => erpParseDate($r['Fecha'] ?? null), 'id_cuenta' => erpRaw($r['IdCliente'] ?? null),
        'solicitante' => erpRaw($r['Solicitante'] ?? null), 'referencia' => erpRaw($r['Referencia'] ?? null),
        'descripcion' => erpRaw($r['Descripcion'] ?? null), 'id_moneda' => $currencyId,
        'monto' => erpParseNumber($r['Monto'] ?? null), 'adjudicado' => erpParseBoolean($r['Adjudicado'] ?? null),
        'observaciones' => erpRaw($r['Observaciones'] ?? null), 'certificacion' => '', 'forma_pago' => '',
        'plazo_entrega_dias' => null, 'validez_oferta_dias' => null, 'id_usuario' => $userId,
        'anulado' => 0, 'es_marco' => erpParseBoolean($r['EsMarco'] ?? null), 'id_linea_negocio' => null,
        'fecha_hora_alta' => date('Y-m-d H:i:s'), 'comentarios_revision' => null, 'fecha_hora_revision' => null,
        'emisor_origen' => $emisor, 'cliente_origen' => erpRaw($r['Cliente'] ?? null),
    ];
    return [
        'entity' => 'presupuestos', 'table' => 'presupuestos', 'file' => 'Cotizaciones.xlsx', 'sheet' => $sheet,
        'source_key' => $number . '/' . $revision, 'natural_key' => $company . '|' . $number . '|' . $revision,
        'display_key' => $number . '/' . $revision, 'company_id' => $company, 'company' => $company === 1 ? 'NH Construcciones' : 'NH Net',
        'number' => $number, 'revision' => $revision, 'emisor' => $emisor, 'mapped_user_id' => $mappedUserId, 'values' => $data,
    ];
}

function erpBuildTaskRecord(array $r, mixed $projectId, mixed $typeId, mixed $sectorUnknown, array $sourceCompany): array
{
    $sheet = (string)$r['_hoja'];
    $company = $sourceCompany[$sheet];
    $sourceTaskId = (string)erpRaw($r['IdTareaDeTrabajo'] ?? null);
    $site = (string)erpRaw($r['Sitio'] ?? null);
    $sub = (string)erpRaw($r['SubSitio'] ?? null);
    $job = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
    $data = [
        'id_proyecto' => $projectId, 'estructura' => '', 'id_sector' => $sectorUnknown,
        'id_tipo_tarea' => $typeId, 'id_recurso' => erpRaw($r['IdRecurso'] ?? null),
        'observaciones' => erpRaw($r['Observaciones'] ?? null), 'id_coordinador' => erpRaw($r['IdCoordinador'] ?? null),
        'fecha_inicio_estimada' => erpParseDate($r['FechaDeInicioPrevista'] ?? null), 'fecha_fin_estimada' => erpParseDate($r['FechaFinalPrevista'] ?? null),
        'fecha_inicio_real' => erpParseDate($r['FechaDeInicioReal'] ?? null), 'fecha_fin_real' => erpParseDate($r['FechaFinalReal'] ?? null),
        'anulado' => 0, 'id_tarea_origen' => (int)$sourceTaskId, 'id_empresa_origen' => $company,
        'tarea_origen' => erpRaw($r['Tarea'] ?? null),
    ];
    return [
        'entity' => 'tareas', 'table' => 'tareas', 'file' => 'Tareas de Trabajos.xlsx', 'sheet' => $sheet,
        'source_key' => $sheet . '|' . $site . '|' . $sub . '|' . $job, 'natural_key' => $company . '|' . $sourceTaskId,
        'display_key' => $sourceTaskId, 'company_id' => $company, 'company' => $company === 1 ? 'NH Construcciones' : 'NH Net',
        'site' => $site, 'sub' => $sub, 'job' => $job, 'source_task_id' => $sourceTaskId, 'type_id' => $typeId, 'values' => $data,
    ];
}

function erpInsertRecord(PDO $pdo, string $table, array $data): int
{
    $columns = array_keys($data);
    $quoted = array_map(static fn($column) => '`' . str_replace('`', '``', $column) . '`', $columns);
    $sql = 'INSERT INTO `' . str_replace('`', '``', $table) . '` (' . implode(',', $quoted) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
    $insert = $pdo->prepare($sql);
    $insert->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

function erpClearDestinationTables(PDO $pdo): array
{
    $deleted = [];
    foreach (['tareas', 'presupuestos', 'proyectos', 'sitios'] as $table) {
        $deleted[$table] = (int)$pdo->exec('DELETE FROM `' . $table . '`');
    }
    return $deleted;
}

function erpMigrationSchemaIssues(PDO $pdo): array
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
    return $missing;
}

function erpAssertMigrationSchema(PDO $pdo): void
{
    $missing = erpMigrationSchemaIssues($pdo);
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
        foreach ([1 => 'NH Construcciones SRL', 2 => 'NH Net SA'] as $companyId => $companyName) {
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

        $tableStats = [
            'sitios' => ['eliminados' => 0, 'insertados' => 0],
            'proyectos' => ['eliminados' => 0, 'insertados' => 0],
            'presupuestos' => ['eliminados' => 0, 'insertados' => 0],
            'tareas' => ['eliminados' => 0, 'insertados' => 0],
        ];
        $deletedCounts = erpClearDestinationTables($pdo);
        foreach ($tableStats as $table => &$stats) {
            $stats['eliminados'] = $deletedCounts[$table] ?? 0;
        }
        unset($stats);
        $writeProgress(['estado' => 'importando', 'etapa' => 'eliminando_datos_destino']);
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
        $seenSiteKeys = [];
        $insertSite = function (array $r) use ($pdo, $sourceCompany, $structureMap, $mountMap, &$siteIds, &$tableStats, $log, $progress, $writeEquivalence, &$seenSiteKeys, $countNulls): void {
            $record = erpBuildSiteRecord($r, $structureMap, $mountMap, $sourceCompany);
            $sheet = $record['sheet']; $site = $record['site']; $sub = $record['sub'];
            $values = $record['values'];
            $countNulls('sitios', $values);
            $key = $record['source_key'];
            $naturalKey = $record['natural_key'];
            if (isset($seenSiteKeys[$naturalKey])) {
                $log('clave_destino_duplicada', 'Sitios.xlsx', $sheet, $r['_fila_origen'] ?? null, $key, 'Hay más de un registro de origen con esta clave destino.', true);
                return;
            }
            $seenSiteKeys[$naturalKey] = true;
            $targetId = erpInsertRecord($pdo, 'sitios', $values);
            $siteIds[$key] = $targetId;
            $tableStats['sitios']['insertados']++;
            $writeEquivalence('sitios', $sheet, $site . '/' . $sub, $targetId);
            $progress('sitios', $tableStats['sitios']['insertados']);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Sitios.xlsx', $sheet, ['IdSitio', 'SubSitio'], ['Observaciones'], $insertSite, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $seenProjectKeys = [];
        $insertProject = function (array $r) use ($pdo, $sourceCompany, $typeProjectMap, $stateMap, $lineIndefinida, &$siteIds, &$projectIds, &$tableStats, &$seenProjectKeys, $log, $progress, $writeEquivalence, $countNulls): void {
            $sheet = (string)$r['_hoja']; $company = $sourceCompany[$sheet];
            $site = (string)erpRaw($r['Sitio'] ?? null); $sub = (string)erpRaw($r['SubSitio'] ?? null); $number = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $sourceKey = implode('|', [$sheet, $site, $sub, $number]);
            $siteKey = implode('|', [$sheet, $site, $sub]);
            $siteId = $siteIds[$siteKey] ?? null;
            if ($siteId === null) { $log('sitio_origen_sin_equivalencia', 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'No se encontró el sitio/subsitio destino.', true); return; }
            $sourceTypeId = (string)erpRaw($r['IdTipoTrabajo'] ?? null);
            $sourceStateId = (string)erpRaw($r['IdEstadoOperativoTrabajo'] ?? null);
            $typeId = $typeProjectMap[$sheet][$sourceTypeId] ?? null;
            $stateId = $stateMap[$sourceStateId] ?? null;
            if ($typeId === null || $stateId === null) { $log('catalogo_proyecto_sin_mapa', 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'Falta equivalencia de tipo o estado de proyecto.', true); return; }
            $userName = erpRaw($r['Usuario'] ?? null);
            $userId = erpResolveAccountUser($pdo, $userName);
            if ($userName !== null && $userId === null) $log('usuario_proyecto_sin_coincidencia', 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'id_usuario quedará NULL; se conserva el texto en usuario_origen.');
            $record = erpBuildProjectRecord($r, $siteId, $typeProjectMap, $stateMap, $lineIndefinida, $userId, $sourceCompany);
            $data = $record['values'];
            $countNulls('proyectos', $data);
            $naturalKey = $record['natural_key'];
            if (isset($seenProjectKeys[$naturalKey])) {
                $log('duplicado_destino', 'proyectos', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'Hay más de un registro de origen con esta clave destino.', true);
                return;
            }
            $seenProjectKeys[$naturalKey] = true;
            $targetId = erpInsertRecord($pdo, 'proyectos', $data);
            $projectIds[$sourceKey] = $targetId;
            $tableStats['proyectos']['insertados']++;
            $writeEquivalence('proyectos', $sheet, $site . '/' . $sub . '/' . $number, $targetId);
            $progress('proyectos', $tableStats['proyectos']['insertados']);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Trabajos.xlsx', $sheet, ['Sitio', 'SubSitio', 'NumeroDeTrabajo'], ['Descripcion', 'DatosDeEntrada', 'DatosAdicionales', 'DatosAdicionales2'], $insertProject, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $seenBudgetKeys = [];
        $insertBudget = function (array $r) use ($pdo, $sourceCompany, $desconocidoUser, &$tableStats, &$seenBudgetKeys, $log, $progress, $writeEquivalence, $countNulls): void {
            if (erpIsExcludedBudgetRecord($r)) return;
            $sheet = (string)$r['_hoja'];
            $number = (int)erpRaw($r['Numero'] ?? null); $revision = (int)erpRaw($r['Revision'] ?? null);
            $emisor = erpRaw($r['Emisor'] ?? null);
            $mappedUserId = erpResolveAccountUser($pdo, $emisor);
            if ($emisor !== null && $mappedUserId === null) $log('emisor_sin_coincidencia_unica', 'Cotizaciones.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), (string)$number, 'Se asignó usuarios.id=29 y se conserva el texto en emisor_origen.');
            $record = erpBuildBudgetRecord($r, $mappedUserId, $desconocidoUser, $sourceCompany);
            if ($record === null) return;
            $data = $record['values'];
            $countNulls('presupuestos', $data);
            $naturalKey = $record['natural_key'];
            if (isset($seenBudgetKeys[$naturalKey])) {
                $log('duplicado_destino', 'presupuestos', $sheet, (int)($r['_fila_origen'] ?? 0), $number . '/' . $revision, 'Hay más de un registro de origen con esta clave destino.', true);
                return;
            }
            $seenBudgetKeys[$naturalKey] = true;
            $targetId = erpInsertRecord($pdo, 'presupuestos', $data);
            $tableStats['presupuestos']['insertados']++;
            $writeEquivalence('presupuestos', $sheet, $number . '/' . $revision, $targetId);
            $progress('presupuestos', $tableStats['presupuestos']['insertados']);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Cotizaciones.xlsx', $sheet, ['Numero', 'Revision'], ['Descripcion', 'Observaciones'], $insertBudget, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $seenTaskKeys = [];
        $insertTask = function (array $r) use ($pdo, $sourceCompany, $taskTypeMap, $sectorUnknown, &$projectIds, &$tableStats, &$seenTaskKeys, $log, $progress, $writeEquivalence, $countNulls): void {
            $sheet = (string)$r['_hoja']; $company = $sourceCompany[$sheet];
            $sourceTaskId = (string)erpRaw($r['IdTareaDeTrabajo'] ?? null);
            $site = (string)erpRaw($r['Sitio'] ?? null); $sub = (string)erpRaw($r['SubSitio'] ?? null); $job = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $projectKey = implode('|', [$sheet, $site, $sub, $job]);
            $projectId = $projectIds[$projectKey] ?? null;
            if ($projectId === null) { $log('proyecto_origen_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId, 'No se encontró el proyecto destino.', true); return; }
            $oldType = (string)erpRaw($r['IdTipoTarea'] ?? null); $typeId = $taskTypeMap[$sheet][$oldType] ?? null;
            if ($typeId === null) { $log('tipo_tarea_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId, 'No se resolvió el tipo de tarea.', true); return; }
            $record = erpBuildTaskRecord($r, $projectId, $typeId, $sectorUnknown, $sourceCompany);
            $data = $record['values'];
            $countNulls('tareas', $data);
            $naturalKey = $record['natural_key'];
            if (isset($seenTaskKeys[$naturalKey])) {
                $log('duplicado_destino', 'tareas', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId, 'Hay más de un registro de origen con esta clave destino.', true);
                return;
            }
            $seenTaskKeys[$naturalKey] = true;
            $targetId = erpInsertRecord($pdo, 'tareas', $data);
            $tableStats['tareas']['insertados']++;
            $writeEquivalence('tareas', $sheet, $sourceTaskId, $targetId);
            $progress('tareas', $tableStats['tareas']['insertados']);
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

function erpPreviewHasBlockingIssues(array $issues): bool
{
    foreach ($issues as $issue) {
        if (!empty($issue['bloqueante'])) return true;
    }
    return false;
}

function erpPreviewRecordSnapshot(array $record): array
{
    $snapshot = [];
    foreach ($record as $key => $value) {
        if (str_starts_with((string)$key, '_')) continue;
        $raw = erpRaw($value);
        if ($raw !== null) $snapshot[(string)$key] = $raw;
    }
    return $snapshot;
}

function erpRunPreview(PDO $pdo, string $excelDir, string $scriptDir, string $runId, callable $writeIssue, callable $writeProgress): array
{
    $startedAt = microtime(true);
    $approved = erpApprovedMap($scriptDir . DIRECTORY_SEPARATOR . 'mapeos_candidatos.csv');
    $reportDir = dirname($scriptDir) . DIRECTORY_SEPARATOR . 'reportes';
    if (!is_dir($reportDir) && !mkdir($reportDir, 0775, true) && !is_dir($reportDir)) {
        throw new RuntimeException('No se pudo crear el directorio de reportes.');
    }
    $sqlitePath = $reportDir . DIRECTORY_SEPARATOR . 'previsualizacion_' . $runId . '.sqlite';
    if (is_file($sqlitePath)) @unlink($sqlitePath);
    $preview = new PDO('sqlite:' . $sqlitePath);
    $preview->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $preview->exec('PRAGMA synchronous = OFF');
    $preview->exec('CREATE TABLE registros (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        entidad TEXT NOT NULL,
        tabla_destino TEXT NOT NULL,
        archivo TEXT NOT NULL,
        hoja TEXT NOT NULL,
        fila_origen INTEGER,
        fila_origen_fin INTEGER,
        clave_origen TEXT,
        estado TEXT NOT NULL,
        accion TEXT NOT NULL,
        id_destino INTEGER,
        empresa_id INTEGER,
        empresa TEXT,
        valores_json TEXT NOT NULL,
        origen_json TEXT NOT NULL,
        avisos_json TEXT NOT NULL,
        busqueda TEXT NOT NULL
    )');

    $issues = 0;
    $blockers = 0;
    $log = static function (string $kind, string $file, ?string $sheet, ?int $row, ?string $key, string $detail, bool $blocking = false) use (&$issues, &$blockers, $writeIssue): void {
        $issues++;
        if ($blocking) $blockers++;
        $writeIssue(['tipo' => $kind, 'archivo' => $file, 'hoja' => $sheet, 'fila' => $row, 'clave_origen' => $key, 'detalle' => $detail]);
    };
    $sourceCompany = ['NHC' => 1, 'NHNET' => 2];
    $companyNames = [1 => 'NH Construcciones SRL', 2 => 'NH Net SA'];


        foreach ($companyNames as $companyId => $companyName) {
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

        $sourceProjectTypes = [];
        foreach (['NHC', 'NHNET'] as $sheet) $sourceProjectTypes[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'TipoTrabajo.xlsx', $sheet, 'IdTipoTrabajo', 'Nombre');
        $sourceTaskTypes = [];
        foreach (['NHC', 'NHNET'] as $sheet) $sourceTaskTypes[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'Tipos de Tarea.xlsx', $sheet, 'IdTipoTarea', 'Nombre');
        $sourceStates = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'EstadoOperativoTrabajo.xlsx', 'NHC-NHNET', 'IdEstadoOperativoTrabajo', 'Estado');
        $sourceStructures = [];
        foreach (['NHC', 'NHNET'] as $sheet) $sourceStructures[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'TipoEstructura.xlsx', $sheet, 'Id', 'Nombre');
        $sourceMounts = [];
        foreach (['NHC', 'NHNET'] as $sheet) $sourceMounts[$sheet] = erpCatalogSource($excelDir . DIRECTORY_SEPARATOR . 'TipoMontaje.xlsx', $sheet, 'Id', 'Nombre');

        $sectorUnknown = erpEnsureCatalog($pdo, 'sectores', 'sector', 'Desconocido', $log, true);
        $lineIndefinida = erpEnsureCatalog($pdo, 'lineas_negocio', 'linea_negocio', 'Indefinida', $log, true);
        $desconocidoUser = 29;
        if ($sectorUnknown === null || $lineIndefinida === null) {
            throw new RuntimeException('No se pudo resolver el sector Desconocido o la línea Indefinida.');
        }

        $typeProjectMap = $stateMap = $taskTypeMap = $structureMap = $mountMap = [];
        foreach (['NHC', 'NHNET'] as $sheet) {
            foreach ($sourceProjectTypes[$sheet] as $oldId => $name) {
                $typeProjectMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_proyecto', $sheet, (string)$oldId, $name, 'tipos_proyecto', 'tipo', $log, true);
            }
            foreach ($sourceTaskTypes[$sheet] as $oldId => $name) {
                $taskTypeMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_tarea', $sheet, (string)$oldId, $name, 'tipos_tarea', 'tipo', $log, true);
            }
            foreach ($sourceStructures[$sheet] as $oldId => $name) {
                if ($sheet === 'NHC' && (int)$oldId <= 6) {
                    $structureQuery = $pdo->prepare('SELECT `id` FROM `tipos_estructura` WHERE `id` = ?');
                    $structureQuery->execute([(int)$oldId]);
                    $structureMap[$sheet][$oldId] = $structureQuery->fetchColumn() === false ? null : (int)$oldId;
                    if ($structureMap[$sheet][$oldId] === null) $log('estructura_nhc_id_ausente', 'TipoEstructura.xlsx', $sheet, null, (string)$oldId, 'El ID directo no existe en destino.', true);
                } else {
                    $structureMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_estructura', $sheet, (string)$oldId, $name, 'tipos_estructura', 'tipo', $log, true);
                }
            }
            foreach ($sourceMounts[$sheet] as $oldId => $name) {
                $mountMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_montaje', $sheet, (string)$oldId, $name, 'tipos_montaje', 'tipo', $log, true);
            }
        }
        foreach ($sourceStates as $oldId => $name) {
            $stateMap[$oldId] = erpResolveMappedId($pdo, $approved, 'estado_proyecto', 'NHC-NHNET', (string)$oldId, $name, 'estados_proyecto', 'estado', $log, true);
        }

        $seenSites = [];
        $seenProjects = [];
        $seenBudgets = [];
        $seenTasks = [];

        $preview->beginTransaction();
        $insertRow = $preview->prepare('INSERT INTO registros (entidad, tabla_destino, archivo, hoja, fila_origen, fila_origen_fin, clave_origen, estado, accion, id_destino, empresa_id, empresa, valores_json, origen_json, avisos_json, busqueda) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $counts = [
            'sitios' => ['total' => 0, 'nuevo' => 0, 'existente' => 0, 'error' => 0],
            'proyectos' => ['total' => 0, 'nuevo' => 0, 'existente' => 0, 'error' => 0],
            'presupuestos' => ['total' => 0, 'nuevo' => 0, 'existente' => 0, 'error' => 0],
            'tareas' => ['total' => 0, 'nuevo' => 0, 'existente' => 0, 'error' => 0],
        ];
        $nulls = [];
        $encode = static fn(mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $writeRow = static function (array $meta, array $record, string $estado, string $accion, ?int $idDestino, array $rowIssues) use ($insertRow, $encode, &$counts, &$nulls, $writeProgress): void {
            $entity = $meta['entity'];
            if (erpPreviewHasBlockingIssues($rowIssues)) {
                $estado = 'error';
                $accion = 'omitir';
                $idDestino = null;
            }
            $snapshot = erpPreviewRecordSnapshot($record);
            $searchParts = [$meta['file'], $meta['sheet'], (string)$meta['display_key'], (string)$meta['company'], (string)($record['_fila_origen'] ?? '')];
            foreach ($meta['values'] as $value) {
                if (is_scalar($value)) $searchParts[] = mb_substr((string)$value, 0, 160, 'UTF-8');
            }
            foreach ($meta['values'] as $field => $value) {
                if ($value === null) $nulls[$entity][$field] = ($nulls[$entity][$field] ?? 0) + 1;
            }
            $counts[$entity]['total']++;
            $counts[$entity][$estado] = ($counts[$entity][$estado] ?? 0) + 1;
            $insertRow->execute([
                $entity,
                $meta['table'],
                $meta['file'],
                $meta['sheet'],
                $record['_fila_origen'] ?? null,
                $record['_fila_origen_fin'] ?? ($record['_fila_origen'] ?? null),
                $meta['display_key'],
                $estado,
                $accion,
                $idDestino,
                $meta['company_id'],
                $meta['company'],
                $encode($meta['values']),
                $encode($snapshot),
                $encode($rowIssues),
                mb_strtolower(implode(' ', $searchParts), 'UTF-8'),
            ]);
            $done = $counts[$entity]['total'];
            if ($done === 1 || ($done % 250) === 0) {
                $writeProgress(['estado' => 'previsualizando', 'etapa' => $entity, 'archivo' => $meta['file'], 'hoja' => $meta['sheet'], 'registros' => $done]);
            }
        };
        $rowLogger = static function (array &$rowIssues, callable $log): callable {
            return static function (string $kind, string $file, ?string $sheet, ?int $row, ?string $key, string $detail, bool $blocking = false) use (&$rowIssues, $log): void {
                $rowIssues[] = ['tipo' => $kind, 'detalle' => $detail, 'bloqueante' => $blocking];
                $log($kind, $file, $sheet, $row, $key, $detail, $blocking);
            };
        };
        $recordIssue = static fn(string $type, string $file, string $sheet, ?int $row, ?string $key, string $detail) => $log($type, $file, $sheet, $row, $key, $detail, true);

        $siteRefs = [];
        $processSite = function (array $r) use ($sourceCompany, $structureMap, $mountMap, $recordIssue, $writeRow, $log, $rowLogger, &$siteRefs, &$seenSites): void {
            $meta = erpBuildSiteRecord($r, $structureMap, $mountMap, $sourceCompany);
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $naturalKey = $meta['natural_key'];
            if (isset($seenSites[$naturalKey])) {
                $recordLog('clave_destino_duplicada', 'Sitios.xlsx', $meta['sheet'], $r['_fila_origen'] ?? null, $meta['source_key'], 'Hay más de un registro de origen con esta clave destino.', true);
                $estado = 'error'; $accion = 'omitir'; $idDestino = null; $siteRef = null;
            } else {
                $seenSites[$naturalKey] = true;
                $estado = 'nuevo'; $accion = 'insertar'; $idDestino = null; $siteRef = 'Nuevo: ' . $meta['sheet'] . ' ' . $meta['display_key'];
            }
            if ($siteRef !== null) $siteRefs[$meta['source_key']] = $siteRef;
            $writeRow($meta, $r, $estado, $accion, $idDestino, $rowIssues);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Sitios.xlsx', $sheet, ['IdSitio', 'SubSitio'], ['Observaciones'], $processSite, $recordIssue);
        }

        $projectRefs = [];
        $processProject = function (array $r) use ($pdo, $sourceCompany, $typeProjectMap, $stateMap, $lineIndefinida, $recordIssue, $writeRow, $log, $rowLogger, &$siteRefs, &$projectRefs, &$seenProjects): void {
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)$r['_hoja'];
            $site = (string)erpRaw($r['Sitio'] ?? null);
            $sub = (string)erpRaw($r['SubSitio'] ?? null);
            $number = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $sourceKey = implode('|', [$sheet, $site, $sub, $number]);
            $siteKey = implode('|', [$sheet, $site, $sub]);
            $siteRef = $siteRefs[$siteKey] ?? null;
            if ($siteRef === null) {
                $recordLog('sitio_origen_sin_equivalencia', 'Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceKey, 'No se encontró el sitio/subsitio destino.', true);
            }
            $sourceTypeId = (string)erpRaw($r['IdTipoTrabajo'] ?? null);
            $sourceStateId = (string)erpRaw($r['IdEstadoOperativoTrabajo'] ?? null);
            if (($typeProjectMap[$sheet][$sourceTypeId] ?? null) === null || ($stateMap[$sourceStateId] ?? null) === null) {
                $recordLog('catalogo_proyecto_sin_mapa', 'Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceKey, 'Falta equivalencia de tipo o estado de proyecto.', true);
            }
            $userName = erpRaw($r['Usuario'] ?? null);
            $userId = erpResolveAccountUser($pdo, $userName);
            if ($userName !== null && $userId === null) {
                $recordLog('usuario_proyecto_sin_coincidencia', 'Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceKey, 'id_usuario quedará NULL; se conserva el texto en usuario_origen.');
            }
            $meta = erpBuildProjectRecord($r, $siteRef, $typeProjectMap, $stateMap, $lineIndefinida, $userId, $sourceCompany);
            $duplicate = $siteRef !== null && isset($seenProjects[$meta['natural_key']]);
            if ($duplicate) {
                $recordLog('duplicado_destino', 'proyectos', $sheet, $r['_fila_origen'] ?? null, $sourceKey, 'Hay más de un registro de origen con esta clave destino.', true);
            }
            if ($duplicate || erpPreviewHasBlockingIssues($rowIssues)) {
                $estado = 'error'; $accion = 'omitir'; $idDestino = null; $projectRef = null;
            } else {
                $seenProjects[$meta['natural_key']] = true;
                $estado = 'nuevo'; $accion = 'insertar'; $idDestino = null; $projectRef = 'Nuevo: ' . $sheet . ' ' . $site . '/' . $sub . '/' . $number;
            }
            if ($projectRef !== null) $projectRefs[$sourceKey] = $projectRef;
            $writeRow($meta, $r, $estado, $accion, $idDestino, $rowIssues);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Trabajos.xlsx', $sheet, ['Sitio', 'SubSitio', 'NumeroDeTrabajo'], ['Descripcion', 'DatosDeEntrada', 'DatosAdicionales', 'DatosAdicionales2'], $processProject, $recordIssue);
        }

        $processBudget = function (array $r) use ($pdo, $sourceCompany, $desconocidoUser, $recordIssue, $writeRow, $log, $rowLogger, &$seenBudgets): void {
            if (erpIsExcludedBudgetRecord($r)) return;
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)$r['_hoja'];
            $emisor = erpRaw($r['Emisor'] ?? null);
            $mappedUserId = erpResolveAccountUser($pdo, $emisor);
            if ($emisor !== null && $mappedUserId === null) {
                $recordLog('emisor_sin_coincidencia_unica', 'Cotizaciones.xlsx', $sheet, $r['_fila_origen'] ?? null, (string)erpRaw($r['Numero'] ?? null), 'Se asignó usuarios.id=29 y se conserva el texto en emisor_origen.');
            }
            $meta = erpBuildBudgetRecord($r, $mappedUserId, $desconocidoUser, $sourceCompany);
            if ($meta === null) return;
            $duplicate = isset($seenBudgets[$meta['natural_key']]);
            if ($duplicate) {
                $recordLog('duplicado_destino', 'presupuestos', $sheet, $r['_fila_origen'] ?? null, $meta['natural_key'], 'Hay más de un registro de origen con esta clave destino.', true);
            }
            if ($duplicate || erpPreviewHasBlockingIssues($rowIssues)) {
                $estado = 'error'; $accion = 'omitir'; $idDestino = null;
            } else {
                $seenBudgets[$meta['natural_key']] = true;
                $estado = 'nuevo'; $accion = 'insertar'; $idDestino = null;
            }
            $writeRow($meta, $r, $estado, $accion, $idDestino, $rowIssues);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Cotizaciones.xlsx', $sheet, ['Numero', 'Revision'], ['Descripcion', 'Observaciones'], $processBudget, $recordIssue);
        }

        $processTask = function (array $r) use ($sourceCompany, $taskTypeMap, $sectorUnknown, $recordIssue, $writeRow, $log, $rowLogger, &$projectRefs, &$seenTasks): void {
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)$r['_hoja'];
            $sourceTaskId = (string)erpRaw($r['IdTareaDeTrabajo'] ?? null);
            $site = (string)erpRaw($r['Sitio'] ?? null);
            $sub = (string)erpRaw($r['SubSitio'] ?? null);
            $job = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $projectKey = implode('|', [$sheet, $site, $sub, $job]);
            $projectRef = $projectRefs[$projectKey] ?? null;
            if ($projectRef === null) {
                $recordLog('proyecto_origen_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceTaskId, 'No se encontró el proyecto destino.', true);
            }
            $oldType = (string)erpRaw($r['IdTipoTarea'] ?? null);
            $typeId = $taskTypeMap[$sheet][$oldType] ?? null;
            if ($typeId === null) {
                $recordLog('tipo_tarea_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceTaskId, 'No se resolvió el tipo de tarea.', true);
            }
            $meta = erpBuildTaskRecord($r, $projectRef, $typeId, $sectorUnknown, $sourceCompany);
            $duplicate = isset($seenTasks[$meta['natural_key']]);
            if ($duplicate) {
                $recordLog('duplicado_destino', 'tareas', $sheet, $r['_fila_origen'] ?? null, $meta['natural_key'], 'Hay más de un registro de origen con esta clave destino.', true);
            }
            if ($duplicate || erpPreviewHasBlockingIssues($rowIssues)) {
                $estado = 'error'; $accion = 'omitir'; $idDestino = null;
            } else {
                $seenTasks[$meta['natural_key']] = true;
                $estado = 'nuevo'; $accion = 'insertar'; $idDestino = null;
            }
            $writeRow($meta, $r, $estado, $accion, $idDestino, $rowIssues);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Tareas de Trabajos.xlsx', $sheet, ['IdTareaDeTrabajo'], ['Observaciones'], $processTask, $recordIssue);
        }

        $preview->commit();
        $preview->exec('CREATE INDEX idx_registros_filtros ON registros (entidad, hoja, estado, empresa_id)');
        $preview->exec('CREATE INDEX idx_registros_clave ON registros (entidad, clave_origen)');

        $pointer = [
            'run_id' => $runId,
            'sqlite' => basename($sqlitePath),
            'generado' => date(DATE_ATOM),
            'registros' => $counts,
            'incidencias' => $issues,
            'bloqueantes' => $blockers,
            'duracion_segundos' => round(microtime(true) - $startedAt, 2),
        ];
        $pointerPath = $reportDir . DIRECTORY_SEPARATOR . 'previsualizacion_actual.json';
        $temporaryPointer = $pointerPath . '.tmp';
        file_put_contents($temporaryPointer, json_encode($pointer, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
        if (!@rename($temporaryPointer, $pointerPath)) {
            @unlink($pointerPath);
            @rename($temporaryPointer, $pointerPath);
        }
        $preview = null;
        return [
            'estado' => 'previsualizacion_lista',
            'sqlite' => $sqlitePath,
            'registros' => $counts,
            'nulls_por_tabla_campo' => $nulls,
            'incidencias' => $issues,
            'bloqueantes' => $blockers,
            'duracion_segundos' => round(microtime(true) - $startedAt, 2),
        ];

}
