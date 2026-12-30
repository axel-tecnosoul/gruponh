<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

const ERP_MONEDAS_POR_ID_ORIGEN = [
    1 => ['id_destino' => '2', 'simbolo' => '$'],
    2 => ['id_destino' => '1', 'simbolo' => 'U$S'],
];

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
        $rowHasData = array_filter($row, static fn($value) => erpRaw($value) !== null) !== [];
        if ($rowHasData && basename($path) === 'Sitios.xlsx' && $keyHeaders === ['IdSitio', 'SubSitio']) {
            $site = erpRaw($row['IdSitio'] ?? null);
            $subsite = erpRaw($row['SubSitio'] ?? null);
            $continuacionSitio = $current !== null;
            foreach ($row as $header => $value) {
                if (erpRaw($value) !== null && !in_array($header, $continuationHeaders, true)) {
                    $continuacionSitio = false;
                }
            }
            if ($site === null && $subsite === null && !$continuacionSitio) {
                $directory = erpRaw($row['Directorio'] ?? null) ?? '';
                if (preg_match('/^(\d+)\s*-/u', $directory, $match) === 1) {
                    $row['IdSitio'] = (string)(int)$match[1];
                    $row['SubSitio'] = '0';
                    $row['_clave_sitio_fallback'] = 'directorio';
                } else {
                    $row['_hoja'] = $sheetName;
                    $row['_fila_origen'] = $rowNumber;
                    $issue(
                        'clave_sitio_no_derivable',
                        basename($path),
                        $sheetName,
                        $rowNumber,
                        null,
                        'IdSitio y SubSitio están vacíos y Directorio no tiene prefijo numérico; esta fila se omitirá, sin bloquear la importación de las demás.',
                        false,
                        $row
                    );
                    continue;
                }
            }
        }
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
        $approvedSourceName = trim((string)($row['nombre_origen'] ?? ''));
        if ($approvedSourceName === '' || normalizedCatalogName($approvedSourceName) !== normalizedCatalogName($sourceName)) {
            $issue('mapa_origen_inconsistente', $table, $sheet, null, $oldId, 'El nombre del Excel no coincide con el mapeo aprobado: ' . $sourceName . '.', true);
            return null;
        }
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
        $issue('mapa_no_confirmado', $table, $sheet, null, $oldId, 'El mapeo existente no está confirmado ni aprobado como alta de catálogo.', true);
        return null;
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

function erpValidarCatalogosSitio(array $registro, array $estructuras, array $montajes, callable $issue): bool
{
    $hoja = (string)($registro['_hoja'] ?? '');
    $fila = (int)($registro['_fila_origen'] ?? 0);
    $clave = (string)erpRaw($registro['IdSitio'] ?? null) . '/' . (string)erpRaw($registro['SubSitio'] ?? null);
    $valido = true;
    foreach (['TipoEstructura' => $estructuras, 'TipoMontaje' => $montajes] as $campo => $mapeos) {
        $valor = erpRaw($registro[$campo] ?? null);
        if ($valor !== null && !isset($mapeos[$hoja][$valor])) {
            $issue('catalogo_sitio_sin_equivalencia', 'Sitios.xlsx', $hoja, $fila, $clave, 'No se resolvió ' . $campo . ' con ID de origen ' . $valor . '.', true);
            $valido = false;
        }
    }
    return $valido;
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

function erpResolveUnknownUserId(PDO $pdo, bool $dryRun = false): int|string
{
    $stmt = $pdo->prepare('SELECT `id` FROM `usuarios` WHERE LOWER(TRIM(`usuario`)) = LOWER(TRIM(?))');
    $stmt->execute(['Desconocido']);
    $userIds = array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    if (count($userIds) === 1) return $userIds[0];
    if (count($userIds) > 1) {
        throw new RuntimeException('Hay varios usuarios con nombre Desconocido: ' . implode('|', $userIds) . '.');
    }
    if ($dryRun) return 'Nuevo: Desconocido (usuario inactivo al importar)';

    $profileStmt = $pdo->query('SELECT `id` FROM `perfiles` WHERE `anulado` = 0 ORDER BY `id` LIMIT 1');
    $profileId = $profileStmt->fetchColumn();
    if ($profileId === false) {
        throw new RuntimeException('No se puede crear el usuario Desconocido: no hay perfiles válidos en esta base.');
    }

    $randomPasswordHash = md5(random_bytes(32));
    $insert = $pdo->prepare(
        'INSERT INTO `usuarios` (`usuario`, `contrasenia`, `email`, `id_perfil`, `fecha_alta`, `activo`, `anulado`)
         VALUES (?, ?, ?, ?, ?, 0, 0)'
    );
    $insert->execute(['Desconocido', $randomPasswordHash, '', (int)$profileId, date('Y-m-d')]);
    return (int)$pdo->lastInsertId();
}

function erpLoadAccountMap(PDO $pdo): array
{
    try {
        $stmt = $pdo->query(
            'SELECT `id_empresa`, `id_cuenta_antiguo`, `id_cuenta`, `datos_originales`
             FROM `cuentas_origen`
             WHERE `id_empresa` IN (1, 2)'
        );
    } catch (Throwable $exception) {
        throw new RuntimeException('No se pudo leer el diccionario `cuentas_origen`: ' . $exception->getMessage(), 0, $exception);
    }

    $map = [];
    while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
        $companyId = (int)$row['id_empresa'];
        $newId = (int)$row['id_cuenta'];
        if ($companyId < 1 || $newId < 1) continue;

        $legacyIds = [];
        $oldId = erpRaw($row['id_cuenta_antiguo'] ?? null);
        if ($oldId !== null) $legacyIds[] = $oldId;

        $original = json_decode((string)($row['datos_originales'] ?? ''), true);
        $originalAccountId = is_array($original) ? erpRaw($original['IdCuenta'] ?? null) : null;
        if ($originalAccountId !== null) $legacyIds[] = $originalAccountId;

        foreach (array_unique($legacyIds) as $legacyId) {
            $map[$companyId][$legacyId][$newId] = $newId;
        }
    }

    foreach ($map as &$companyMap) {
        foreach ($companyMap as &$oldIdMap) {
            $oldIdMap = array_values($oldIdMap);
        }
        unset($oldIdMap);
    }
    unset($companyMap);

    return $map;
}

function erpMapSourceAccountFields(
    array $record,
    int $companyId,
    array $fields,
    array $accountMap,
    callable $issue,
    string $file,
    string $sheet,
    ?int $row,
    ?string $recordKey
): array {
    $valid = true;
    $sinEquivalencia = [];
    foreach ($fields as $field) {
        $oldId = erpRaw($record[$field] ?? null);
        if ($oldId === null) {
            continue;
        }

        // El ERP permitía cotizar a nombre de un cliente aún sin ficha.
        if ($file === 'Cotizaciones.xlsx' && $field === 'IdCliente' && $oldId === '0') {
            $record[$field] = null;
            continue;
        }

        $matches = $accountMap[$companyId][$oldId] ?? [];
        if (count($matches) === 1) {
            $record[$field] = (string)$matches[0];
            continue;
        }

        $record[$field] = null;
        if ($matches === []) {
            $sinEquivalencia[$field] = $oldId;
            $issue(
                'cuenta_origen_sin_equivalencia',
                $file,
                $sheet,
                $row,
                $recordKey,
                'El campo ' . $field . ' contiene el ID antiguo ' . $oldId . ' y no existe equivalencia en cuentas_origen para la empresa ' . $companyId . '; se guardará NULL en la relación y se conservará el registro.'
            );
            continue;
        }

        $valid = false;
        $issue(
            'cuenta_origen_ambigua',
            $file,
            $sheet,
            $row,
            $recordKey,
            'El campo ' . $field . ' con ID antiguo ' . $oldId . ' tiene varias cuentas destino en cuentas_origen para la empresa ' . $companyId . ': ' . implode('|', $matches) . '.',
            true
        );
    }

    return ['record' => $record, 'valid' => $valid, 'sin_equivalencia' => $sinEquivalencia];
}

function erpGuardarCuentasPendientes(PDO $pdo, string $ejecucion, string $entidad, int $idDestino, int $idEmpresa, array $cuentas): void
{
    if ($cuentas === []) {
        return;
    }

    $consulta = $pdo->prepare(
        'INSERT INTO `migracion_erp_cuentas_pendientes`
            (`ejecucion`, `entidad`, `id_destino`, `id_empresa`, `campo_origen`, `id_cuenta_origen`)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ($cuentas as $campo => $idCuenta) {
        $consulta->execute([$ejecucion, $entidad, $idDestino, $idEmpresa, $campo, $idCuenta]);
    }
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
        'display_key' => $site . '/' . $sub, 'company_id' => $company, 'company' => $sourceCompany[$sheet] === 1 ? 'NH Construcciones' : 'NH Net SA',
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
        'display_key' => $site . '/' . $sub . '/' . $number, 'company_id' => $company, 'company' => $company === 1 ? 'NH Construcciones' : 'NH Net SA',
        'site' => $site, 'sub' => $sub, 'number' => $number, 'site_key' => $sheet . '|' . $site . '|' . $sub,
        'user_name' => $userName, 'user_id' => $userId, 'type_id' => $typeId, 'state_id' => $stateId, 'values' => $data,
    ];
}

function erpBuildBudgetRecord(array $r, ?int $mappedUserId, int|string $desconocidoUser, array $sourceCompany): ?array
{
    if (erpIsExcludedBudgetRecord($r)) return null;
    $sheet = (string)$r['_hoja'];
    $company = $sourceCompany[$sheet];
    $number = (int)erpRaw($r['Numero'] ?? null);
    $revision = (int)erpRaw($r['Revision'] ?? null);
    $emisor = erpRaw($r['Emisor'] ?? null);
    $userId = $mappedUserId ?? $desconocidoUser;
    $fechaAlta = new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires'));
    $sourceCurrencyId = erpRaw($r['IdMoneda'] ?? null);
    $currencyId = ERP_MONEDAS_POR_ID_ORIGEN[$sourceCurrencyId]['id_destino'] ?? $sourceCurrencyId;
    $data = [
        'nro' => $number, 'id_empresa' => $company, 'nro_revision' => $revision,
        'fecha' => erpParseDate($r['Fecha'] ?? null), 'id_cuenta' => erpRaw($r['IdCliente'] ?? null),
        'solicitante' => erpRaw($r['Solicitante'] ?? null), 'referencia' => erpRaw($r['Referencia'] ?? null),
        'descripcion' => erpRaw($r['Descripcion'] ?? null), 'id_moneda' => $currencyId,
        'monto' => erpParseNumber($r['Monto'] ?? null), 'adjudicado' => erpParseBoolean($r['Adjudicado'] ?? null),
        'observaciones' => erpRaw($r['Observaciones'] ?? null), 'certificacion' => '', 'forma_pago' => '',
        'plazo_entrega_dias' => null, 'validez_oferta_dias' => null, 'id_usuario' => $userId,
        'anulado' => 0, 'es_marco' => erpParseBoolean($r['EsMarco'] ?? null), 'id_linea_negocio' => null,
        'fecha_hora_alta' => $fechaAlta->format('Y-m-d H:i:s'), 'comentarios_revision' => null, 'fecha_hora_revision' => null,
        'emisor_origen' => $emisor, 'cliente_origen' => erpRaw($r['Cliente'] ?? null),
    ];
    return [
        'entity' => 'presupuestos', 'table' => 'presupuestos', 'file' => 'Cotizaciones.xlsx', 'sheet' => $sheet,
        'source_key' => $number . '/' . $revision, 'natural_key' => $company . '|' . $number . '|' . $revision,
        'display_key' => $number . '/' . $revision, 'company_id' => $company, 'company' => $company === 1 ? 'NH Construcciones' : 'NH Net SA',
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
        'display_key' => $sourceTaskId, 'company_id' => $company, 'company' => $company === 1 ? 'NH Construcciones' : 'NH Net SA',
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

function erpOriginRecordJson(array $record): string
{
    $origin = [];
    foreach ($record as $field => $value) {
        if (str_starts_with((string)$field, '_')) continue;
        $origin[$field] = $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : $value;
    }
    $json = json_encode($origin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) throw new RuntimeException('No se pudo serializar una fila de origen omitida.');
    return $json;
}

function erpStoreSkippedRecord(
    PDO $pdo,
    string $runId,
    string $entity,
    string $file,
    ?string $sheet,
    ?int $row,
    ?string $sourceKey,
    string $reason,
    string $detail,
    array $sourceRecord
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO `migracion_erp_omitidos`
            (`ejecucion`, `entidad`, `archivo`, `hoja`, `fila_origen`, `clave_origen`, `motivo`, `detalle`, `registro_origen`)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $runId,
        $entity,
        $file,
        $sheet,
        $row,
        $sourceKey,
        $reason,
        $detail,
        erpOriginRecordJson($sourceRecord),
    ]);
}

function erpMigrationDependencyTables(PDO $pdo): array
{
    $roots = ['sitios', 'proyectos', 'presupuestos', 'tareas'];
    $tableRows = $pdo->query(
        'SELECT `TABLE_NAME` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE()'
    )->fetchAll(PDO::FETCH_COLUMN);
    $existingTables = array_fill_keys(array_map('strval', $tableRows), true);
    $missingRoots = array_values(array_filter($roots, static fn(string $table): bool => !isset($existingTables[$table])));
    if ($missingRoots !== []) {
        throw new RuntimeException('Faltan tablas ERP destino: ' . implode(', ', $missingRoots) . '.');
    }

    $edges = $pdo->query(
        'SELECT `TABLE_NAME`, `REFERENCED_TABLE_NAME`
         FROM `INFORMATION_SCHEMA`.`KEY_COLUMN_USAGE`
         WHERE `TABLE_SCHEMA` = DATABASE()
           AND `REFERENCED_TABLE_SCHEMA` = DATABASE()
           AND `REFERENCED_TABLE_NAME` IS NOT NULL'
    )->fetchAll(PDO::FETCH_ASSOC);
    $childrenByParent = [];
    foreach ($edges as $edge) {
        $parent = (string)$edge['REFERENCED_TABLE_NAME'];
        $child = (string)$edge['TABLE_NAME'];
        $childrenByParent[$parent][$child] = $child;
    }

    $tables = array_fill_keys($roots, true);
    $queue = $roots;
    while ($queue !== []) {
        $parent = array_pop($queue);
        foreach ($childrenByParent[$parent] ?? [] as $child) {
            if (isset($tables[$child])) continue;
            $tables[$child] = true;
            $queue[] = $child;
        }
    }

    // Legacy tables retain logical parent IDs but do not have foreign keys.
    foreach ([
        'computos_old', 'presupuestos_old', 'presupuestos_detalle_old',
        'presupuestos_revisiones', 'presupuestos_revisiones_old',
        'listas_corte_revisiones_old', 'ordenes_trabajo_old', 'packing_lists_revisiones_old',
    ] as $table) {
        if (isset($existingTables[$table])) $tables[$table] = true;
    }

    $tableNames = array_keys($tables);
    sort($tableNames, SORT_STRING);
    return $tableNames;
}

function erpMigrationRelatedLogModules(): array
{
    return [
        'Sitios', 'Proyectos', 'Presupuestos', 'Tareas', 'Cómputos', 'Computos', 'CÃ³mputos',
        'Listas de Corte', 'Lista de Corte', 'Packing List', 'Pedidos', 'Despachos', 'Egresos',
        'Compras', 'Facturas de Venta', 'Facturas de Compra', 'Ordenes de Trabajo', 'Orden de Trabajo',
        'Orden Compra Clientes', 'Ordenes de Compra Clientes', 'Orden de Compra Cliente',
        'Certificado Avance', 'Certificado de Avance', 'Certificados Maestros', 'Certificado Maestro', 'Sucesos', 'Sucesos Proyecto',
    ];
}

function erpAssertMigrationTargetsEmpty(PDO $pdo): void
{
    $nonEmpty = [];
    foreach (erpMigrationDependencyTables($pdo) as $table) {
        $count = (int)$pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '`')->fetchColumn();
        if ($count > 0) $nonEmpty[] = $table . ' (' . $count . ')';
    }

    $logModules = erpMigrationRelatedLogModules();
    $modulePlaceholders = implode(',', array_fill(0, count($logModules), '?'));
    $logLinkPatterns = [
        'verSitio.php?id=%', 'verProyecto.php?id=%', 'verPresupuesto.php?id=%', 'verTarea.php?id=%',
        'verComputo.php?id=%', 'verDespacho.php?id=%', 'verOrdenCompraCliente.php?id=%',
        'verFacturaVenta.php?id=%', 'imprimirListaCorte.php?id=%', 'verPackingList.php?id=%',
        'verPedidoDirecto.php?id=%', 'verPedido.php?id=%', 'verCompra.php?id=%',
        'verOrdenTrabajo.php?id=%', 'verCertificadoMaestro.php?id=%', 'verCertificadoAvance.php?id=%',
        'verEgreso.php?id=%',
    ];
    $logLinkConditions = array_fill(0, count($logLinkPatterns), '`link` LIKE ?');
    $logWhere = '`modulo` IN (' . $modulePlaceholders . ') OR ' . implode(' OR ', $logLinkConditions);
    $logQuery = $pdo->prepare('SELECT COUNT(*) FROM `logs` WHERE ' . $logWhere);
    $logQuery->execute(array_merge($logModules, $logLinkPatterns));
    $relatedLogCount = (int)$logQuery->fetchColumn();
    if ($relatedLogCount > 0) $nonEmpty[] = 'logs relacionados (' . $relatedLogCount . ')';

    $notificationQuery = $pdo->query('SELECT COUNT(*) FROM `notificaciones` WHERE `id_tipo_notificacion` BETWEEN 1 AND 21');
    $relatedNotificationCount = (int)$notificationQuery->fetchColumn();
    if ($relatedNotificationCount > 0) $nonEmpty[] = 'notificaciones relacionadas (' . $relatedNotificationCount . ')';

    if ($nonEmpty !== []) {
        throw new RuntimeException(
            'El importador ya no vacía tablas. Limpie manualmente, con respaldo, las tablas destino, dependencias, logs y notificaciones relacionados usando consultas.sql. Aún contienen datos: ' . implode(', ', $nonEmpty) . '.'
        );
    }
}

function erpMigrationSchemaIssues(PDO $pdo): array
{
    $required = [
        'presupuestos' => ['emisor_origen', 'cliente_origen'],
        'sitios' => ['directorio', 'id_cliente_historico'],
        'proyectos' => ['usuario_origen', 'fecha_alta_o_edicion', 'monto_presupuestado', 'monto_presupuestado_uss', 'monto_facturado', 'monto_facturado_uss', 'id_cliente_historico', 'directorio'],
        'tareas' => ['id_tarea_origen', 'id_empresa_origen', 'tarea_origen'],
        'cuentas_origen' => ['id_cuenta', 'id_empresa', 'id_cuenta_antiguo', 'datos_originales'],
        'migracion_erp_omitidos' => ['id', 'ejecucion', 'entidad', 'archivo', 'hoja', 'fila_origen', 'clave_origen', 'motivo', 'detalle', 'registro_origen', 'fecha_registro'],
        'migracion_erp_cuentas_pendientes' => ['id', 'ejecucion', 'entidad', 'id_destino', 'id_empresa', 'campo_origen', 'id_cuenta_origen'],
        'logs' => ['modulo'],
        'notificaciones' => ['id_tipo_notificacion'],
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
        'tareas' => ['id_recurso', 'id_coordinador'],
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
        throw new RuntimeException('Faltan campos o el diccionario cuentas_origen no está disponible. Revise el esquema y el migrador de cuentas: ' . implode(', ', $missing));
    }
}

function erpBaseDestino(PDO $pdo): string {
    $consulta = $pdo->query('SELECT DATABASE()');
    if ($consulta === false) {
        throw new RuntimeException('No se pudo consultar la base de datos activa.');
    }
    $baseDestino = $consulta->fetchColumn();
    if (!is_string($baseDestino) || $baseDestino === '') {
        throw new RuntimeException('La conexión del sistema no tiene una base de datos seleccionada.');
    }
    return $baseDestino;
}

function erpIdentificadorDestino(string $baseDestino): string {
    $configuracion = Database::configuracionConexion();
    return hash('sha256', $configuracion['host'] . "\0" . $baseDestino);
}

function erpRunImport(PDO $pdo, string $mode, string $excelDir, string $scriptDir, string $runId, callable $writeIssue, callable $writeProgress, ?string $destinoEsperado = null): array {
    $databaseName = erpBaseDestino($pdo);
    if ($destinoEsperado !== null && $destinoEsperado !== erpIdentificadorDestino($databaseName)) {
        throw new RuntimeException('Cambió la base de destino. Recargá la página y verificá el destino antes de continuar.');
    }
    erpAssertMigrationSchema($pdo);
    $lockName = 'gruponh_migracion_erp_' . $databaseName;
    $lockQuery = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lockQuery->execute([$lockName]);
    if ((int)$lockQuery->fetchColumn() !== 1) {
        throw new RuntimeException('Ya hay otra migración ERP en ejecución. Espere a que finalice antes de iniciar otra.');
    }

    try {
        return erpRunImportWithLock($pdo, $mode, $excelDir, $scriptDir, $runId, $writeIssue, $writeProgress);
    } finally {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        } catch (Throwable) {
        }
    }
}

function erpReiniciarContadoresDestino(PDO $pdo, array $tablasDestino): void
{
    foreach ($tablasDestino as $tabla) {
        $consulta = $pdo->query('SELECT COUNT(*) FROM `' . $tabla . '`');
        if ($consulta === false) {
            throw new RuntimeException('No se reiniciaron los contadores: no se pudo verificar que la tabla ' . $tabla . ' esté vacía.');
        }
        $cantidad = $consulta->fetchColumn();
        if ($cantidad === false || (int)$cantidad !== 0) {
            throw new RuntimeException('No se reiniciaron los contadores: no se pudo verificar que la tabla ' . $tabla . ' esté vacía.');
        }
    }

    foreach ($tablasDestino as $tabla) {
        try {
            $resultado = $pdo->exec('ALTER TABLE `' . $tabla . '` AUTO_INCREMENT = 1');
            if ($resultado === false) {
                throw new RuntimeException('La base no aceptó el reinicio del contador.');
            }
        } catch (Throwable $exception) {
            throw new RuntimeException('No se pudo reiniciar el contador de ' . $tabla . '. Algunos contadores podrían haberse reiniciado; verifíquelos antes de continuar.', 0, $exception);
        }
    }
}

function erpUnificarTiposTarea(PDO $pdo, array $mapeos): array
{
    $tipos = [
        ['duplicado' => 6, 'conservado' => 16, 'nombre' => 'Informe'],
        ['duplicado' => 7, 'conservado' => 17, 'nombre' => 'Certificación'],
        ['duplicado' => 8, 'conservado' => 22, 'nombre' => 'Despacho'],
    ];
    $referencias = ['tareas', 'estados_tareas'];

    $tablas = $pdo->query(
        "SELECT `TABLE_NAME`, `ENGINE` FROM `INFORMATION_SCHEMA`.`TABLES`
         WHERE `TABLE_SCHEMA` = DATABASE()
           AND `TABLE_NAME` IN ('tipos_tarea', 'tareas', 'estados_tareas')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['tipos_tarea', 'tareas', 'estados_tareas'] as $tabla) {
        if (!isset($tablas[$tabla]) || strtoupper((string)$tablas[$tabla]) !== 'INNODB') {
            throw new RuntimeException('La unificación requiere la tabla InnoDB ' . $tabla . '.');
        }
    }

    $consultaReferencias = $pdo->query(
        "SELECT `TABLE_SCHEMA`, `TABLE_NAME`, `COLUMN_NAME` FROM `INFORMATION_SCHEMA`.`KEY_COLUMN_USAGE`
         WHERE `REFERENCED_TABLE_SCHEMA` = DATABASE() AND `REFERENCED_TABLE_NAME` = 'tipos_tarea'
         UNION
         SELECT `TABLE_SCHEMA`, `TABLE_NAME`, `COLUMN_NAME` FROM `INFORMATION_SCHEMA`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = 'id_tipo_tarea'"
    );
    $baseActual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    foreach ($consultaReferencias->fetchAll(PDO::FETCH_ASSOC) as $referencia) {
        if ($referencia['TABLE_SCHEMA'] !== $baseActual || !in_array($referencia['TABLE_NAME'], $referencias, true) || $referencia['COLUMN_NAME'] !== 'id_tipo_tarea') {
            throw new RuntimeException('Existe una referencia adicional a tipos_tarea que debe revisarse: ' . $referencia['TABLE_SCHEMA'] . '.' . $referencia['TABLE_NAME'] . '.' . $referencia['COLUMN_NAME'] . '.');
        }
    }

    $consultaTipo = $pdo->prepare('SELECT `tipo` FROM `tipos_tarea` WHERE `id` = ? FOR UPDATE');
    foreach ($tipos as $tipo) {
        $consultaTipo->execute([$tipo['conservado']]);
        $nombreConservado = $consultaTipo->fetchColumn();
        if ($nombreConservado === false || normalizedCatalogName((string)$nombreConservado) !== normalizedCatalogName($tipo['nombre'])) {
            throw new RuntimeException('El tipo de tarea a conservar no coincide con el catálogo: ' . $tipo['conservado'] . '.');
        }
        $consultaTipo->execute([$tipo['duplicado']]);
        $nombreDuplicado = $consultaTipo->fetchColumn();
        if ($nombreDuplicado !== false && normalizedCatalogName((string)$nombreDuplicado) !== normalizedCatalogName($tipo['nombre'])) {
            throw new RuntimeException('El tipo de tarea a unificar no coincide con el catálogo: ' . $tipo['duplicado'] . '.');
        }
    }

    foreach ($mapeos as $clave => $mapeo) {
        if (($mapeo['entidad'] ?? '') !== 'tipo_tarea') {
            continue;
        }
        foreach ($tipos as $tipo) {
            if (normalizedCatalogName((string)($mapeo['nombre_origen'] ?? '')) !== normalizedCatalogName($tipo['nombre'])) {
                continue;
            }
            if (strtoupper(trim((string)($mapeo['estado'] ?? ''))) !== 'CONFIRMADO' || (string)($mapeo['id_destino_candidato'] ?? '') !== (string)$tipo['conservado']) {
                throw new RuntimeException('El mapeo de tipo de tarea no coincide con el ID a conservar: ' . $clave . '.');
            }
        }
    }

    $eliminar = $pdo->prepare('DELETE FROM `tipos_tarea` WHERE `id` = ?');
    $resultado = [];
    foreach ($tipos as $tipo) {
        $actualizadas = [];
        foreach ($referencias as $tabla) {
            $actualizar = $pdo->prepare('UPDATE `' . $tabla . '` SET `id_tipo_tarea` = ? WHERE `id_tipo_tarea` = ?');
            if (!$actualizar->execute([$tipo['conservado'], $tipo['duplicado']])) {
                throw new RuntimeException('No se pudieron actualizar las referencias de ' . $tabla . '.');
            }
            $actualizadas[$tabla] = $actualizar->rowCount();
        }
        if (!$eliminar->execute([$tipo['duplicado']])) {
            throw new RuntimeException('No se pudo eliminar el tipo de tarea duplicado ' . $tipo['duplicado'] . '.');
        }
        $resultado[] = [
            'nombre' => $tipo['nombre'],
            'id_conservado' => $tipo['conservado'],
            'id_duplicado' => $tipo['duplicado'],
            'referencias_actualizadas' => $actualizadas,
            'duplicado_eliminado' => $eliminar->rowCount() === 1,
        ];
    }
    return $resultado;
}

function erpUnificarCatalogosAprobados(PDO $pdo, array $mapeos): array
{
    $catalogos = [
        'tipo_estructura' => ['tabla' => 'tipos_estructura', 'nombre' => 'tipo', 'columna' => 'id_tipo_estructura', 'referencias' => ['sitios']],
        'tipo_montaje' => ['tabla' => 'tipos_montaje', 'nombre' => 'tipo', 'columna' => 'id_tipo_montaje', 'referencias' => ['sitios']],
        'tipo_proyecto' => ['tabla' => 'tipos_proyecto', 'nombre' => 'tipo', 'columna' => 'id_tipo_proyecto', 'referencias' => ['proyectos']],
        'estado_proyecto' => ['tabla' => 'estados_proyecto', 'nombre' => 'estado', 'columna' => 'id_estado_proyecto', 'referencias' => ['proyectos', 'estados_tareas']],
    ];
    $baseActual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $consultaMotor = $pdo->prepare('SELECT `ENGINE` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?');
    $consultaReferencias = $pdo->prepare(
        'SELECT `TABLE_SCHEMA`, `TABLE_NAME`, `COLUMN_NAME` FROM `INFORMATION_SCHEMA`.`KEY_COLUMN_USAGE`
         WHERE `REFERENCED_TABLE_SCHEMA` = DATABASE() AND `REFERENCED_TABLE_NAME` = ?
         UNION
         SELECT `TABLE_SCHEMA`, `TABLE_NAME`, `COLUMN_NAME` FROM `INFORMATION_SCHEMA`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = ?'
    );
    $planes = [];

    foreach ($catalogos as $entidad => $configuracion) {
        $tabla = $configuracion['tabla'];
        foreach (array_merge([$tabla], $configuracion['referencias']) as $tablaRequerida) {
            $consultaMotor->execute([$tablaRequerida]);
            if (strtoupper((string)$consultaMotor->fetchColumn()) !== 'INNODB') {
                throw new RuntimeException('La unificación requiere la tabla InnoDB ' . $tablaRequerida . '.');
            }
        }
        $consultaReferencias->execute([$tabla, $configuracion['columna']]);
        foreach ($consultaReferencias->fetchAll(PDO::FETCH_ASSOC) as $referencia) {
            if ($referencia['TABLE_SCHEMA'] !== $baseActual || !in_array($referencia['TABLE_NAME'], $configuracion['referencias'], true) || $referencia['COLUMN_NAME'] !== $configuracion['columna']) {
                throw new RuntimeException('Existe una referencia adicional a ' . $tabla . ' que debe revisarse: ' . $referencia['TABLE_SCHEMA'] . '.' . $referencia['TABLE_NAME'] . '.' . $referencia['COLUMN_NAME'] . '.');
            }
        }

        $aprobados = [];
        foreach ($mapeos as $mapeo) {
            if (($mapeo['entidad'] ?? '') !== $entidad) {
                continue;
            }
            $estado = strtoupper(trim((string)($mapeo['estado'] ?? '')));
            if (!in_array($estado, ['CONFIRMADO', 'ALTA_CATALOGO'], true)) {
                throw new RuntimeException('Hay un mapeo sin aprobar para ' . $tabla . '.');
            }
            $nombre = trim((string)($mapeo['nombre_destino'] ?? ''));
            if ($nombre === '') {
                $nombre = trim((string)($mapeo['nombre_origen'] ?? ''));
            }
            $clave = normalizedCatalogName($nombre);
            $id = trim((string)($mapeo['id_destino_candidato'] ?? ''));
            if ($clave === '' || ($id !== '' && !ctype_digit($id)) || ($estado === 'CONFIRMADO' && $id === '')) {
                throw new RuntimeException('Hay un mapeo incompleto para ' . $tabla . '.');
            }
            if (isset($aprobados[$clave]) && $id !== '' && $aprobados[$clave] !== '' && $aprobados[$clave] !== $id) {
                throw new RuntimeException('Hay IDs aprobados incompatibles para ' . $tabla . ': ' . $nombre . '.');
            }
            if (!isset($aprobados[$clave]) || $id !== '') {
                $aprobados[$clave] = $id;
            }
        }

        $registros = $pdo->query('SELECT `id`, `' . $configuracion['nombre'] . '` AS `nombre` FROM `' . $tabla . '` FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        $porNombre = [];
        $porId = [];
        foreach ($registros as $registro) {
            $id = (int)$registro['id'];
            $clave = normalizedCatalogName((string)$registro['nombre']);
            $porNombre[$clave][] = $id;
            $porId[$id] = $clave;
        }
        foreach ($aprobados as $clave => $id) {
            if ($id !== '' && isset($porId[(int)$id]) && $porId[(int)$id] !== $clave) {
                throw new RuntimeException('El ID aprobado ' . $id . ' de ' . $tabla . ' tiene otro nombre.');
            }
        }
        foreach ($porNombre as $clave => $ids) {
            if (count($ids) < 2) {
                continue;
            }
            $conservado = $aprobados[$clave] ?? '';
            if ($conservado === '' || !in_array((int)$conservado, $ids, true)) {
                throw new RuntimeException('Hay duplicados en ' . $tabla . ' sin un ID a conservar aprobado: ' . implode(', ', $ids) . '.');
            }
            foreach ($ids as $id) {
                if ($id !== (int)$conservado) {
                    $planes[] = ['tabla' => $tabla, 'columna' => $configuracion['columna'], 'referencias' => $configuracion['referencias'], 'duplicado' => $id, 'conservado' => (int)$conservado];
                }
            }
        }
    }

    $resultado = [];
    foreach ($planes as $plan) {
        $actualizadas = [];
        foreach ($plan['referencias'] as $tabla) {
            $actualizar = $pdo->prepare('UPDATE `' . $tabla . '` SET `' . $plan['columna'] . '` = ? WHERE `' . $plan['columna'] . '` = ?');
            if (!$actualizar->execute([$plan['conservado'], $plan['duplicado']])) {
                throw new RuntimeException('No se pudieron actualizar las referencias de ' . $tabla . '.');
            }
            $actualizadas[$tabla] = $actualizar->rowCount();
        }
        $eliminar = $pdo->prepare('DELETE FROM `' . $plan['tabla'] . '` WHERE `id` = ?');
        if (!$eliminar->execute([$plan['duplicado']]) || $eliminar->rowCount() !== 1) {
            throw new RuntimeException('No se pudo eliminar el duplicado ' . $plan['duplicado'] . ' de ' . $plan['tabla'] . '.');
        }
        $resultado[] = ['tabla' => $plan['tabla'], 'id_duplicado' => $plan['duplicado'], 'id_conservado' => $plan['conservado'], 'referencias_actualizadas' => $actualizadas];
    }
    return $resultado;
}

function erpRunImportWithLock(PDO $pdo, string $mode, string $excelDir, string $scriptDir, string $runId, callable $writeIssue, callable $writeProgress): array
{
    $tablasDestino = ['sitios', 'presupuestos', 'proyectos', 'tareas'];
    $nonEmpty = [];
    foreach ($tablasDestino as $table) {
        $count = (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
        if ($count > 0) {
            $nonEmpty[] = $table . ' (' . $count . ')';
        }
    }
    if ($nonEmpty !== []) {
        throw new RuntimeException('Las tablas destino deben estar vacías: ' . implode(', ', $nonEmpty) . '.');
    }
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
        $writeIssue(['tipo' => $kind, 'archivo' => $file, 'hoja' => $sheet, 'fila' => $row, 'clave_origen' => $key, 'detalle' => $detail, 'bloqueante' => $blocking]);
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
        $unificacionTiposTarea = erpUnificarTiposTarea($pdo, $approved);
        $unificacionCatalogos = erpUnificarCatalogosAprobados($pdo, $approved);
        $accountMap = erpLoadAccountMap($pdo);
        foreach ([1 => 'NH Construcciones SRL', 2 => 'NH Net SA'] as $companyId => $companyName) {
            $companyQuery = $pdo->prepare('SELECT `empresa` FROM `empresas` WHERE `id` = ?');
            $companyQuery->execute([$companyId]);
            if (normalizedCatalogName((string)$companyQuery->fetchColumn()) !== normalizedCatalogName($companyName)) {
                throw new RuntimeException('La empresa destino ' . $companyId . ' no coincide con el mapa aprobado (' . $companyName . ').');
            }
        }
        $desconocidoUser = erpResolveUnknownUserId($pdo);
        $sectorUnknown = erpEnsureCatalog($pdo, 'sectores', 'sector', 'Desconocido', $log);
        $lineIndefinida = erpEnsureCatalog($pdo, 'lineas_negocio', 'linea_negocio', 'Indefinida', $log);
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
                $structureMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_estructura', $sheet, (string)$oldId, $name, 'tipos_estructura', 'tipo', $log);
            }
            foreach ($sourceMounts[$sheet] as $oldId => $name) {
                $mountMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_montaje', $sheet, (string)$oldId, $name, 'tipos_montaje', 'tipo', $log);
            }
        }
        foreach ($sourceStates as $oldId => $name) {
            $stateMap[$oldId] = erpResolveMappedId($pdo, $approved, 'estado_proyecto', 'NHC-NHNET', (string)$oldId, $name, 'estados_proyecto', 'estado', $log);
        }

        $tableStats = [
            'sitios' => ['insertados' => 0],
            'proyectos' => ['insertados' => 0],
            'presupuestos' => ['insertados' => 0],
            'tareas' => ['insertados' => 0],
        ];
        $writeProgress(['estado' => 'importando', 'etapa' => 'insertando_registros']);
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
        $skippedCounts = [];
        $recordSkipped = static function (
            string $entity,
            string $file,
            array $sourceRecord,
            ?string $sourceKey,
            string $reason,
            string $detail,
            bool $emitIssue = true
        ) use ($pdo, $mode, $runId, &$skippedCounts, $log): void {
            $sheet = erpRaw($sourceRecord['_hoja'] ?? null);
            $row = isset($sourceRecord['_fila_origen']) ? (int)$sourceRecord['_fila_origen'] : null;
            $skippedCounts[$entity] = ($skippedCounts[$entity] ?? 0) + 1;
            if ($emitIssue) $log($reason, $file, $sheet, $row, $sourceKey, $detail);
            if ($mode === 'confirmar') {
                erpStoreSkippedRecord($pdo, $runId, $entity, $file, $sheet, $row, $sourceKey, $reason, $detail, $sourceRecord);
            }
        };
        $seenSiteKeys = [];
        $insertSite = function (array $r) use ($pdo, $runId, $sourceCompany, $structureMap, $mountMap, $accountMap, &$siteIds, &$tableStats, $log, $progress, $writeEquivalence, &$seenSiteKeys, $countNulls): void {
            $sheet = (string)($r['_hoja'] ?? '');
            $site = (string)erpRaw($r['IdSitio'] ?? null);
            $sub = (string)erpRaw($r['SubSitio'] ?? null);
            if (($r['_clave_sitio_fallback'] ?? null) === 'directorio') {
                $log('clave_sitio_derivada_de_directorio', 'Sitios.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $site . '/' . $sub, 'IdSitio se derivó del prefijo numérico de Directorio; SubSitio se asignó a 0.');
            }
            if (!erpValidarCatalogosSitio($r, $structureMap, $mountMap, $log)) {
                return;
            }
            $mappedAccounts = erpMapSourceAccountFields($r, $sourceCompany[$sheet], ['IdCliente'], $accountMap, $log, 'Sitios.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $site . '/' . $sub);
            if (!$mappedAccounts['valid']) return;
            $record = erpBuildSiteRecord($mappedAccounts['record'], $structureMap, $mountMap, $sourceCompany);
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
            erpGuardarCuentasPendientes($pdo, $runId, 'sitios', $targetId, $sourceCompany[$sheet], $mappedAccounts['sin_equivalencia']);
            $siteIds[$key] = $targetId;
            $tableStats['sitios']['insertados']++;
            $writeEquivalence('sitios', $sheet, $site . '/' . $sub, $targetId);
            $progress('sitios', $tableStats['sitios']['insertados']);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Sitios.xlsx', $sheet, ['IdSitio', 'SubSitio'], ['Observaciones'], $insertSite, static function ($type, $file, $srcSheet, $row, $key, $detail, $blocking = true, $sourceRecord = null) use ($log, $recordSkipped): void {
                if ($type === 'clave_sitio_no_derivable' && is_array($sourceRecord)) {
                    $recordSkipped('sitios', $file, $sourceRecord, null, $type, $detail, false);
                    return;
                }
                $log($type, $file, $srcSheet, $row, $key, $detail, $blocking);
            });
        }

        $seenProjectKeys = [];
        $insertProject = function (array $r) use ($pdo, $runId, $sourceCompany, $typeProjectMap, $stateMap, $lineIndefinida, $accountMap, &$siteIds, &$projectIds, &$tableStats, &$seenProjectKeys, $log, $recordSkipped, $progress, $writeEquivalence, $countNulls): void {
            $sheet = (string)$r['_hoja']; $company = $sourceCompany[$sheet];
            $site = (string)erpRaw($r['Sitio'] ?? null); $sub = (string)erpRaw($r['SubSitio'] ?? null); $number = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $sourceKey = implode('|', [$sheet, $site, $sub, $number]);
            $mappedAccounts = erpMapSourceAccountFields($r, $company, ['IdCliente', 'IdGerente'], $accountMap, $log, 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey);
            if (!$mappedAccounts['valid']) return;
            $siteKey = implode('|', [$sheet, $site, $sub]);
            $siteId = $siteIds[$siteKey] ?? null;
            if ($siteId === null) {
                $recordSkipped('proyectos', 'Trabajos.xlsx', $r, $sourceKey, 'sitio_origen_sin_equivalencia', 'No se encontró el sitio/subsitio destino; el proyecto se conserva como omitido.');
                return;
            }
            $sourceTypeId = (string)erpRaw($r['IdTipoTrabajo'] ?? null);
            $sourceStateId = (string)erpRaw($r['IdEstadoOperativoTrabajo'] ?? null);
            $typeId = $typeProjectMap[$sheet][$sourceTypeId] ?? null;
            $stateId = $stateMap[$sourceStateId] ?? null;
            if ($typeId === null || $stateId === null) { $log('catalogo_proyecto_sin_mapa', 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'Falta equivalencia de tipo o estado de proyecto.', true); return; }
            $userName = erpRaw($r['Usuario'] ?? null);
            $userId = erpResolveAccountUser($pdo, $userName);
            if ($userName !== null && $userId === null) $log('usuario_proyecto_sin_coincidencia', 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'id_usuario quedará NULL; se conserva el texto en usuario_origen.');
            $record = erpBuildProjectRecord($mappedAccounts['record'], $siteId, $typeProjectMap, $stateMap, $lineIndefinida, $userId, $sourceCompany);
            $data = $record['values'];
            $countNulls('proyectos', $data);
            $naturalKey = $record['natural_key'];
            if (isset($seenProjectKeys[$naturalKey])) {
                $log('duplicado_destino', 'proyectos', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey, 'Hay más de un registro de origen con esta clave destino.', true);
                return;
            }
            $seenProjectKeys[$naturalKey] = true;
            $targetId = erpInsertRecord($pdo, 'proyectos', $data);
            erpGuardarCuentasPendientes($pdo, $runId, 'proyectos', $targetId, $company, $mappedAccounts['sin_equivalencia']);
            $projectIds[$sourceKey] = $targetId;
            $tableStats['proyectos']['insertados']++;
            $writeEquivalence('proyectos', $sheet, $site . '/' . $sub . '/' . $number, $targetId);
            $progress('proyectos', $tableStats['proyectos']['insertados']);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Trabajos.xlsx', $sheet, ['Sitio', 'SubSitio', 'NumeroDeTrabajo'], ['Descripcion', 'DatosDeEntrada', 'DatosAdicionales', 'DatosAdicionales2'], $insertProject, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $seenBudgetKeys = [];
        $insertBudget = function (array $r) use ($pdo, $runId, $sourceCompany, $desconocidoUser, $accountMap, &$tableStats, &$seenBudgetKeys, $log, $progress, $writeEquivalence, $countNulls): void {
            if (erpIsExcludedBudgetRecord($r)) return;
            $sheet = (string)$r['_hoja'];
            $number = (int)erpRaw($r['Numero'] ?? null); $revision = (int)erpRaw($r['Revision'] ?? null);
            $sourceKey = $number . '/' . $revision;
            $mappedAccounts = erpMapSourceAccountFields($r, $sourceCompany[$sheet], ['IdCliente'], $accountMap, $log, 'Cotizaciones.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey);
            if (!$mappedAccounts['valid']) return;
            $emisor = erpRaw($r['Emisor'] ?? null);
            $mappedUserId = erpResolveAccountUser($pdo, $emisor);
            if ($emisor !== null && $mappedUserId === null) $log('emisor_sin_coincidencia_unica', 'Cotizaciones.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), (string)$number, 'Se asignó usuarios.id=' . $desconocidoUser . ' (Desconocido) y se conserva el texto en emisor_origen.');
            $record = erpBuildBudgetRecord($mappedAccounts['record'], $mappedUserId, $desconocidoUser, $sourceCompany);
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
            erpGuardarCuentasPendientes($pdo, $runId, 'presupuestos', $targetId, $sourceCompany[$sheet], $mappedAccounts['sin_equivalencia']);
            $tableStats['presupuestos']['insertados']++;
            $writeEquivalence('presupuestos', $sheet, $number . '/' . $revision, $targetId);
            $progress('presupuestos', $tableStats['presupuestos']['insertados']);
        };
        foreach (['NHC', 'NHNET'] as $sheet) {
            erpForEachLogicalRecord($excelDir . DIRECTORY_SEPARATOR . 'Cotizaciones.xlsx', $sheet, ['Numero', 'Revision'], ['Descripcion', 'Observaciones'], $insertBudget, static fn($type, $file, $srcSheet, $row, $key, $detail) => $log($type, $file, $srcSheet, $row, $key, $detail, true));
        }

        $seenTaskKeys = [];
        $insertTask = function (array $r) use ($pdo, $runId, $sourceCompany, $taskTypeMap, $sectorUnknown, $accountMap, &$projectIds, &$tableStats, &$seenTaskKeys, $log, $recordSkipped, $progress, $writeEquivalence, $countNulls): void {
            $sheet = (string)$r['_hoja']; $company = $sourceCompany[$sheet];
            $sourceTaskId = (string)erpRaw($r['IdTareaDeTrabajo'] ?? null);
            $mappedAccounts = erpMapSourceAccountFields($r, $company, ['IdRecurso', 'IdCoordinador'], $accountMap, $log, 'Tareas de Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId);
            if (!$mappedAccounts['valid']) return;
            $site = (string)erpRaw($r['Sitio'] ?? null); $sub = (string)erpRaw($r['SubSitio'] ?? null); $job = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $projectKey = implode('|', [$sheet, $site, $sub, $job]);
            $projectId = $projectIds[$projectKey] ?? null;
            if ($projectId === null) {
                $recordSkipped('tareas', 'Tareas de Trabajos.xlsx', $r, $sourceTaskId, 'proyecto_origen_sin_equivalencia', 'No se encontró el proyecto destino; la tarea se conserva como omitida.');
                return;
            }
            $oldType = (string)erpRaw($r['IdTipoTarea'] ?? null); $typeId = $taskTypeMap[$sheet][$oldType] ?? null;
            if ($typeId === null) { $log('tipo_tarea_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId, 'No se resolvió el tipo de tarea.', true); return; }
            $record = erpBuildTaskRecord($mappedAccounts['record'], $projectId, $typeId, $sectorUnknown, $sourceCompany);
            $data = $record['values'];
            $countNulls('tareas', $data);
            $naturalKey = $record['natural_key'];
            if (isset($seenTaskKeys[$naturalKey])) {
                $log('duplicado_destino', 'tareas', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId, 'Hay más de un registro de origen con esta clave destino.', true);
                return;
            }
            $seenTaskKeys[$naturalKey] = true;
            $targetId = erpInsertRecord($pdo, 'tareas', $data);
            erpGuardarCuentasPendientes($pdo, $runId, 'tareas', $targetId, $company, $mappedAccounts['sin_equivalencia']);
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
            erpReiniciarContadoresDestino($pdo, $tablasDestino);
            fclose($equivalenceHandle);
            return ['estado' => 'prueba_rollback', 'unificacion_tipos_tarea' => $unificacionTiposTarea, 'unificacion_catalogos' => $unificacionCatalogos, 'contadores_reiniciados' => $tablasDestino, 'tablas' => $tableStats, 'registros_omitidos' => $skippedCounts, 'nulls_por_tabla_campo' => $nulls, 'incidencias' => $issues, 'bloqueantes' => $blockers, 'mapeo_generado' => $equivalencePath];
        }
        if ($blockers > 0) {
            $pdo->rollBack();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            fclose($equivalenceHandle);
            return ['estado' => 'rollback_por_bloqueantes', 'tablas' => $tableStats, 'registros_omitidos' => $skippedCounts, 'nulls_por_tabla_campo' => $nulls, 'incidencias' => $issues, 'bloqueantes' => $blockers, 'mapeo_generado' => $equivalencePath];
        }
        $pdo->commit();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        fclose($equivalenceHandle);
        return ['estado' => 'confirmada', 'unificacion_tipos_tarea' => $unificacionTiposTarea, 'unificacion_catalogos' => $unificacionCatalogos, 'tablas' => $tableStats, 'registros_omitidos' => $skippedCounts, 'nulls_por_tabla_campo' => $nulls, 'incidencias' => $issues, 'bloqueantes' => $blockers, 'mapeo_generado' => $equivalencePath];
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
        $writeIssue(['tipo' => $kind, 'archivo' => $file, 'hoja' => $sheet, 'fila' => $row, 'clave_origen' => $key, 'detalle' => $detail, 'bloqueante' => $blocking]);
    };
    $sourceCompany = ['NHC' => 1, 'NHNET' => 2];
    $accountMap = erpLoadAccountMap($pdo);
    $companyNames = [1 => 'NH Construcciones SRL', 2 => 'NH Net SA'];


        foreach ($companyNames as $companyId => $companyName) {
            $companyQuery = $pdo->prepare('SELECT `empresa` FROM `empresas` WHERE `id` = ?');
            $companyQuery->execute([$companyId]);
            if (normalizedCatalogName((string)$companyQuery->fetchColumn()) !== normalizedCatalogName($companyName)) {
                throw new RuntimeException('La empresa destino ' . $companyId . ' no coincide con el mapa aprobado (' . $companyName . ').');
            }
        }
        $desconocidoUser = erpResolveUnknownUserId($pdo, true);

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
                $structureMap[$sheet][$oldId] = erpResolveMappedId($pdo, $approved, 'tipo_estructura', $sheet, (string)$oldId, $name, 'tipos_estructura', 'tipo', $log, true);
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
        $recordIssue = static fn(string $type, string $file, string $sheet, ?int $row, ?string $key, string $detail, bool $blocking = true, ?array $sourceRecord = null) => $log($type, $file, $sheet, $row, $key, $detail, $blocking);

        $siteRefs = [];
        $processSite = function (array $r) use ($sourceCompany, $structureMap, $mountMap, $accountMap, $recordIssue, $writeRow, $log, $rowLogger, &$siteRefs, &$seenSites): void {
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)($r['_hoja'] ?? '');
            $site = (string)erpRaw($r['IdSitio'] ?? null);
            $sub = (string)erpRaw($r['SubSitio'] ?? null);
            if (($r['_clave_sitio_fallback'] ?? null) === 'directorio') {
                $recordLog('clave_sitio_derivada_de_directorio', 'Sitios.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $site . '/' . $sub, 'IdSitio se derivó del prefijo numérico de Directorio; SubSitio se asignó a 0.');
            }
            $catalogosValidos = erpValidarCatalogosSitio($r, $structureMap, $mountMap, $recordLog);
            $mappedAccounts = erpMapSourceAccountFields($r, $sourceCompany[$sheet], ['IdCliente'], $accountMap, $recordLog, 'Sitios.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $site . '/' . $sub);
            $meta = erpBuildSiteRecord($mappedAccounts['record'], $structureMap, $mountMap, $sourceCompany);
            $naturalKey = $meta['natural_key'];
            if (isset($seenSites[$naturalKey])) {
                $recordLog('clave_destino_duplicada', 'Sitios.xlsx', $meta['sheet'], $r['_fila_origen'] ?? null, $meta['source_key'], 'Hay más de un registro de origen con esta clave destino.', true);
                $estado = 'error'; $accion = 'omitir'; $idDestino = null; $siteRef = null;
            } elseif (!$mappedAccounts['valid'] || !$catalogosValidos) {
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
        $processProject = function (array $r) use ($pdo, $sourceCompany, $typeProjectMap, $stateMap, $lineIndefinida, $accountMap, $recordIssue, $writeRow, $log, $rowLogger, &$siteRefs, &$projectRefs, &$seenProjects): void {
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)$r['_hoja'];
            $site = (string)erpRaw($r['Sitio'] ?? null);
            $sub = (string)erpRaw($r['SubSitio'] ?? null);
            $number = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $sourceKey = implode('|', [$sheet, $site, $sub, $number]);
            $mappedAccounts = erpMapSourceAccountFields($r, $sourceCompany[$sheet], ['IdCliente', 'IdGerente'], $accountMap, $recordLog, 'Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceKey);
            $siteKey = implode('|', [$sheet, $site, $sub]);
            $siteRef = $siteRefs[$siteKey] ?? null;
            $siteMissing = $siteRef === null;
            if ($siteMissing) {
                $recordLog('sitio_origen_sin_equivalencia', 'Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceKey, 'No se encontró el sitio/subsitio destino; el proyecto se conservará como omitido.', false);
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
            $meta = erpBuildProjectRecord($mappedAccounts['record'], $siteRef, $typeProjectMap, $stateMap, $lineIndefinida, $userId, $sourceCompany);
            $duplicate = $siteRef !== null && isset($seenProjects[$meta['natural_key']]);
            if ($duplicate) {
                $recordLog('duplicado_destino', 'proyectos', $sheet, $r['_fila_origen'] ?? null, $sourceKey, 'Hay más de un registro de origen con esta clave destino.', true);
            }
            if ($siteMissing || $duplicate || erpPreviewHasBlockingIssues($rowIssues)) {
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

        $processBudget = function (array $r) use ($pdo, $sourceCompany, $desconocidoUser, $accountMap, $recordIssue, $writeRow, $log, $rowLogger, &$seenBudgets): void {
            if (erpIsExcludedBudgetRecord($r)) return;
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)$r['_hoja'];
            $number = (string)erpRaw($r['Numero'] ?? null);
            $revision = (string)erpRaw($r['Revision'] ?? null);
            $mappedAccounts = erpMapSourceAccountFields($r, $sourceCompany[$sheet], ['IdCliente'], $accountMap, $recordLog, 'Cotizaciones.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $number . '/' . $revision);
            $emisor = erpRaw($r['Emisor'] ?? null);
            $mappedUserId = erpResolveAccountUser($pdo, $emisor);
            if ($emisor !== null && $mappedUserId === null) {
                $recordLog('emisor_sin_coincidencia_unica', 'Cotizaciones.xlsx', $sheet, $r['_fila_origen'] ?? null, (string)erpRaw($r['Numero'] ?? null), 'Se asignó usuarios.id=' . $desconocidoUser . ' (Desconocido) y se conserva el texto en emisor_origen.');
            }
            $meta = erpBuildBudgetRecord($mappedAccounts['record'], $mappedUserId, $desconocidoUser, $sourceCompany);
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

        $processTask = function (array $r) use ($sourceCompany, $taskTypeMap, $sectorUnknown, $accountMap, $recordIssue, $writeRow, $log, $rowLogger, &$projectRefs, &$seenTasks): void {
            $rowIssues = [];
            $recordLog = $rowLogger($rowIssues, $log);
            $sheet = (string)$r['_hoja'];
            $sourceTaskId = (string)erpRaw($r['IdTareaDeTrabajo'] ?? null);
            $mappedAccounts = erpMapSourceAccountFields($r, $sourceCompany[$sheet], ['IdRecurso', 'IdCoordinador'], $accountMap, $recordLog, 'Tareas de Trabajos.xlsx', $sheet, (int)($r['_fila_origen'] ?? 0), $sourceTaskId);
            $site = (string)erpRaw($r['Sitio'] ?? null);
            $sub = (string)erpRaw($r['SubSitio'] ?? null);
            $job = (string)erpRaw($r['NumeroDeTrabajo'] ?? null);
            $projectKey = implode('|', [$sheet, $site, $sub, $job]);
            $projectRef = $projectRefs[$projectKey] ?? null;
            $projectMissing = $projectRef === null;
            if ($projectMissing) {
                $recordLog('proyecto_origen_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceTaskId, 'No se encontró el proyecto destino; la tarea se conservará como omitida.', false);
            }
            $oldType = (string)erpRaw($r['IdTipoTarea'] ?? null);
            $typeId = $taskTypeMap[$sheet][$oldType] ?? null;
            if ($typeId === null) {
                $recordLog('tipo_tarea_sin_equivalencia', 'Tareas de Trabajos.xlsx', $sheet, $r['_fila_origen'] ?? null, $sourceTaskId, 'No se resolvió el tipo de tarea.', true);
            }
            $meta = erpBuildTaskRecord($mappedAccounts['record'], $projectRef, $typeId, $sectorUnknown, $sourceCompany);
            $duplicate = isset($seenTasks[$meta['natural_key']]);
            if ($duplicate) {
                $recordLog('duplicado_destino', 'tareas', $sheet, $r['_fila_origen'] ?? null, $meta['natural_key'], 'Hay más de un registro de origen con esta clave destino.', true);
            }
            if ($projectMissing || $duplicate || erpPreviewHasBlockingIssues($rowIssues)) {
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
