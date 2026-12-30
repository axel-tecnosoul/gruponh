<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** Lector XLSX secuencial: evita construir el grafo completo de celdas en memoria. */
final class XlsxStreamReader
{
    private ZipArchive $zip;
    private array $sheetPaths = [];
    private array $sharedStrings = [];

    public function __construct(private string $path)
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($path) !== true) {
            throw new RuntimeException('No se pudo abrir el XLSX: ' . basename($path));
        }
        $this->loadSheets();
        $this->loadSharedStrings();
    }

    public function sheetNames(): array
    {
        return array_keys($this->sheetPaths);
    }

    public function rows(string $sheetName): Generator
    {
        if (!isset($this->sheetPaths[$sheetName])) {
            throw new RuntimeException('No existe la hoja ' . $sheetName . ' en ' . basename($this->path));
        }
        $xml = $this->zip->getFromName($this->sheetPaths[$sheetName]);
        if ($xml === false) {
            throw new RuntimeException('No se pudo leer el XML de la hoja ' . $sheetName . '.');
        }
        $reader = new XMLReader();
        if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('XML inválido en la hoja ' . $sheetName . '.');
        }
        $fallbackRow = 0;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                continue;
            }
            $rowNumber = (int)($reader->getAttribute('r') ?: ++$fallbackRow);
            $cells = [];
            $rowDepth = $reader->depth;
            if (!$reader->isEmptyElement) {
                while ($reader->read()) {
                    if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $rowDepth && $reader->localName === 'row') {
                        break;
                    }
                    if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') {
                        continue;
                    }
                    $reference = (string)$reader->getAttribute('r');
                    if (!preg_match('/^([A-Z]+)\d+$/', $reference, $refMatch)) {
                        continue;
                    }
                    $column = $refMatch[1];
                    $type = (string)$reader->getAttribute('t');
                    $cellDepth = $reader->depth;
                    $raw = null;
                    $inlineText = '';
                    if (!$reader->isEmptyElement) {
                        while ($reader->read()) {
                            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $cellDepth && $reader->localName === 'c') {
                                break;
                            }
                            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'v') {
                                $raw = $reader->readString();
                            } elseif ($type === 'inlineStr' && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't') {
                                $inlineText .= $reader->readString();
                            }
                        }
                    }
                    if ($type === 'inlineStr') {
                        $value = $inlineText;
                    } elseif ($type === 's') {
                        $value = $raw === null ? null : ($this->sharedStrings[(int)$raw] ?? '');
                    } elseif ($type === 'b') {
                        $value = $raw === null ? null : $raw === '1';
                    } else {
                        $value = $raw;
                    }
                    $cells[$column] = $value;
                }
            }
            yield $rowNumber => $cells;
        }
        $reader->close();
        unset($xml);
    }

    private function loadSheets(): void
    {
        $workbookXml = $this->zip->getFromName('xl/workbook.xml');
        $relsXml = $this->zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbookXml === false || $relsXml === false) {
            throw new RuntimeException('El XLSX no contiene el índice de hojas esperado.');
        }
        $workbook = simplexml_load_string($workbookXml, SimpleXMLElement::class, LIBXML_NONET);
        $relationships = simplexml_load_string($relsXml, SimpleXMLElement::class, LIBXML_NONET);
        if (!$workbook || !$relationships) {
            throw new RuntimeException('No se pudieron leer las hojas del XLSX.');
        }
        $targets = [];
        foreach ($relationships->xpath('//*[local-name()="Relationship"]') ?: [] as $relationship) {
            $attrs = $relationship->attributes();
            $targets[(string)$attrs['Id']] = (string)$attrs['Target'];
        }
        foreach ($workbook->xpath('//*[local-name()="sheet"]') ?: [] as $sheet) {
            $attrs = $sheet->attributes();
            $relAttrs = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $name = (string)$attrs['name'];
            $target = $targets[(string)$relAttrs['id']] ?? '';
            if ($name === '' || $target === '') {
                continue;
            }
            $target = ltrim(str_replace('\\', '/', $target), '/');
            $this->sheetPaths[$name] = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }
    }

    private function loadSharedStrings(): void
    {
        $xml = $this->zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return;
        }
        $reader = new XMLReader();
        if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('No se pudo leer sharedStrings.xml.');
        }
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $siDepth = $reader->depth;
                $text = '';
                if (!$reader->isEmptyElement) {
                    while ($reader->read()) {
                        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $siDepth && $reader->localName === 'si') {
                            break;
                        }
                        if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't') {
                            $text .= $reader->readString();
                        }
                    }
                }
                $this->sharedStrings[] = $text;
            }
        }
        $reader->close();
        unset($xml);
    }

    private function decodeTextRuns(string $xml): string
    {
        if (!preg_match_all('/<t(?:\s[^>]*)?>(.*?)<\/t>/s', $xml, $matches)) {
            return '';
        }
        $text = '';
        foreach ($matches[1] as $run) {
            $text .= html_entity_decode($run, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return $text;
    }

    public function close(): void
    {
        $this->zip->close();
    }
}

if (PHP_SAPI !== 'cli') {
    require __DIR__ . '/migrar_erp_web2.php';
    exit;
}

$projectRoot = dirname(__DIR__, 2);
$autoload = $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "No se encontró vendor/autoload.php. Instale las dependencias de Composer antes de continuar.\n");
    exit(2);
}
require $autoload;
require_once $projectRoot . DIRECTORY_SEPARATOR . 'database.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'migracion_erp_import2.php';

const CHUNK_SIZE = 2000;
const REQUIRED_TASK_COLUMNS = [
    'IdTareaDeTrabajo',
    'Sitio',
    'SubSitio',
    'NumeroDeTrabajo',
    'Tarea',
    'IdTipoTarea',
    'IdRecurso',
    'Observaciones',
    'FechaDeInicioPrevista',
    'FechaFinalPrevista',
    'FechaDeInicioReal',
    'FechaFinalReal',
    'FechaPresentado',
    'FechaAprobado',
    'Aprobado',
    'IdCoordinador',
];

final class MigrationChunkReadFilter implements IReadFilter
{
    public function __construct(private int $startRow, private int $endRow)
    {
    }

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        return $row >= $this->startRow && $row <= $this->endRow;
    }
}

function normalizedHeader(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    $header = preg_replace('/^\xEF\xBB\xBF/', '', (string)$value) ?? (string)$value;
    return trim(str_replace("\u{00A0}", ' ', $header));
}

function normalizedValue(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if ($value instanceof DateTimeInterface) {
        return $value->format('Y-m-d H:i:s');
    }
    $normalized = trim(str_replace("\u{00A0}", ' ', (string)$value));
    return preg_match('/^(null|nul)$/i', $normalized) ? '' : $normalized;
}

function isBlankRow(array $values): bool
{
    foreach ($values as $value) {
        if (normalizedValue($value) !== '') {
            return false;
        }
    }
    return true;
}

function validInteger(mixed $value, bool $allowZero = true): bool
{
    $value = normalizedValue($value);
    if ($value === '' || !preg_match('/^\d+$/', $value)) {
        return false;
    }
    return $allowZero || (int)$value > 0;
}

function validOptionalDate(mixed $value): bool
{
    $text = normalizedValue($value);
    if ($text === '') {
        return true;
    }
    if ($value instanceof DateTimeInterface) {
        return true;
    }
    if (is_numeric($text)) {
        try {
            ExcelDate::excelToDateTimeObject((float)$text);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    foreach (['!Y-m-d H:i:s.v', '!Y-m-d H:i:s.u', '!Y-m-d H:i:s', '!Y-m-d', '!d/m/Y H:i:s', '!d/m/Y'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return true;
        }
    }
    return false;
}

function validBoolean(mixed $value): bool
{
    if (is_bool($value) || $value === 0 || $value === 1) {
        return true;
    }
    return in_array(strtolower(normalizedValue($value)), ['true', 'false', '1', '0', 'sí', 'si', 'no'], true);
}

/** Escanea un Excel tabular sin cargar la hoja completa y agrupa continuaciones de texto. */
function inspectLogicalWorkbook(
    string $path,
    array $requiredSheets,
    array $requiredHeaders,
    array $keyHeaders,
    array $continuationHeaders,
    callable $writeIssue,
    ?callable $onProgress = null
): array {
    $reader = IOFactory::createReaderForFile($path);
    $reader->setReadDataOnly(true);
    $reader->setReadEmptyCells(false);
    $infos = $reader->listWorksheetInfo($path);
    $names = array_column($infos, 'worksheetName');
    $result = [];

    foreach ($requiredSheets as $sheetName) {
        if (!in_array($sheetName, $names, true)) {
            $writeIssue([
                'tipo' => 'hoja_faltante',
                'archivo' => basename($path),
                'hoja' => $sheetName,
                'detalle' => 'Falta una hoja fuente requerida.',
            ]);
            continue;
        }

        $info = null;
        foreach ($infos as $candidate) {
            if ($candidate['worksheetName'] === $sheetName) {
                $info = $candidate;
                break;
            }
        }
        $totalRows = (int)($info['totalRows'] ?? 0);
        $lastColumn = (string)($info['lastColumnLetter'] ?? 'A');
        $indexes = [];
        $seenKeys = [];
        $records = 0;
        $continuations = 0;
        $blankRows = 0;
        $excludedNumbers = 0;
        $currentKey = null;
        $currentStart = null;
        $sheetIssueCount = 0;

        for ($chunkStart = 1; $chunkStart <= max(1, $totalRows); $chunkStart += CHUNK_SIZE) {
            $chunkEnd = min($totalRows, $chunkStart + CHUNK_SIZE - 1);
            $reader->setLoadSheetsOnly([$sheetName]);
            $reader->setReadFilter(new MigrationChunkReadFilter($chunkStart, $chunkEnd));
            $book = $reader->load($path);
            $sheet = $book->getSheetByName($sheetName);
            if ($sheet === null) {
                throw new RuntimeException('No se pudo leer la hoja ' . $sheetName . '.');
            }

            for ($rowNumber = $chunkStart; $rowNumber <= $chunkEnd; $rowNumber++) {
                $values = $sheet->rangeToArray('A' . $rowNumber . ':' . $lastColumn . $rowNumber, null, true, false)[0] ?? [];
                if ($rowNumber === 1) {
                    foreach ($values as $index => $value) {
                        $header = normalizedHeader($value);
                        if ($header !== '') {
                            $indexes[$header] = $index;
                        }
                    }
                    $missingHeaders = array_values(array_diff($requiredHeaders, array_keys($indexes)));
                    foreach ($missingHeaders as $missingHeader) {
                        $writeIssue([
                            'tipo' => 'encabezado_faltante',
                            'archivo' => basename($path),
                            'hoja' => $sheetName,
                            'fila' => 1,
                            'columna' => $missingHeader,
                        ]);
                        $sheetIssueCount++;
                    }
                    continue;
                }

                if (isBlankRow($values)) {
                    $blankRows++;
                    continue;
                }

                $row = [];
                foreach ($indexes as $header => $index) {
                    $row[$header] = $values[$index] ?? null;
                }
                if (basename($path) === 'Sitios.xlsx' && $keyHeaders === ['IdSitio', 'SubSitio']) {
                    $site = normalizedValue($row['IdSitio'] ?? null);
                    $subsite = normalizedValue($row['SubSitio'] ?? null);
                    $continuacionSitio = $currentKey !== null;
                    foreach ($row as $header => $value) {
                        if (normalizedValue($value) !== '' && !in_array($header, $continuationHeaders, true)) {
                            $continuacionSitio = false;
                        }
                    }
                    if ($site === '' && $subsite === '' && !$continuacionSitio) {
                        $directory = normalizedValue($row['Directorio'] ?? null);
                        if (preg_match('/^(\d+)\s*-/u', $directory, $match) === 1) {
                            $row['IdSitio'] = (string)(int)$match[1];
                            $row['SubSitio'] = '0';
                            $writeIssue([
                                'tipo' => 'clave_sitio_derivada_de_directorio',
                                'archivo' => basename($path),
                                'hoja' => $sheetName,
                                'fila' => $rowNumber,
                                'clave' => $row['IdSitio'] . '|0',
                                'detalle' => 'IdSitio se derivó del prefijo numérico de Directorio; SubSitio se asignó a 0.',
                                'bloqueante' => false,
                            ]);
                            $sheetIssueCount++;
                        } else {
                            $writeIssue([
                                'tipo' => 'clave_sitio_no_derivable',
                                'archivo' => basename($path),
                                'hoja' => $sheetName,
                                'fila' => $rowNumber,
                                'detalle' => 'IdSitio y SubSitio están vacíos y Directorio no tiene prefijo numérico; esta fila se omitirá, sin bloquear la importación de las demás.',
                                'bloqueante' => false,
                            ]);
                            $sheetIssueCount++;
                            continue;
                        }
                    }
                }
                $keyValues = array_map(static fn(string $column): string => normalizedValue($row[$column] ?? null), $keyHeaders);
                $presentKeys = count(array_filter($keyValues, static fn(string $value): bool => $value !== ''));

                if ($presentKeys === 0) {
                    $nonblank = [];
                    foreach ($row as $header => $value) {
                        if (normalizedValue($value) !== '') {
                            $nonblank[] = $header;
                        }
                    }
                    $unexpected = array_values(array_diff($nonblank, $continuationHeaders));
                    if ($unexpected !== []) {
                        $writeIssue([
                            'tipo' => 'fila_sin_clave_con_datos',
                            'archivo' => basename($path),
                            'hoja' => $sheetName,
                            'fila' => $rowNumber,
                            'clave_previa' => $currentKey,
                            'columnas' => $unexpected,
                            'detalle' => 'No se concatenó automáticamente porque la continuación contiene columnas no textuales.',
                        ]);
                        $sheetIssueCount++;
                    } elseif ($currentKey === null) {
                        $writeIssue([
                            'tipo' => 'continuacion_huerfana',
                            'archivo' => basename($path),
                            'hoja' => $sheetName,
                            'fila' => $rowNumber,
                            'columnas' => $nonblank,
                        ]);
                        $sheetIssueCount++;
                    } else {
                        $continuations++;
                    }
                    continue;
                }

                if ($presentKeys !== count($keyHeaders)) {
                    $writeIssue([
                        'tipo' => 'clave_parcial',
                        'archivo' => basename($path),
                        'hoja' => $sheetName,
                        'fila' => $rowNumber,
                        'clave_previa' => $currentKey,
                        'detalle' => 'Falta parte de la clave compuesta de origen.',
                    ]);
                    $sheetIssueCount++;
                    $currentKey = null;
                    $currentStart = null;
                    continue;
                }

                $keyParts = [];
                foreach ($keyValues as $value) {
                    $keyParts[] = mb_strtolower($value, 'UTF-8');
                }
                $key = implode('|', $keyParts);
                if (isset($seenKeys[$key])) {
                    $writeIssue([
                        'tipo' => 'clave_duplicada_en_origen',
                        'archivo' => basename($path),
                        'hoja' => $sheetName,
                        'fila' => $rowNumber,
                        'fila_previa' => $seenKeys[$key],
                        'clave' => $key,
                    ]);
                    $sheetIssueCount++;
                } else {
                    $seenKeys[$key] = $rowNumber;
                }

                if ($currentStart !== null) {
                    $records++;
                }
                $currentKey = $key;
                $currentStart = $rowNumber;

                if ($sheetName === 'NHC' && basename($path) === 'Cotizaciones.xlsx'
                    && in_array((int)$keyValues[0], [0, 99, 100], true)) {
                    $excludedNumbers++;
                }
            }

            $book->disconnectWorksheets();
            unset($sheet, $book);
            gc_collect_cycles();
            if ($onProgress !== null) {
                $onProgress(['archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $chunkEnd, 'total_filas' => $totalRows]);
            }
        }

        if ($currentStart !== null) {
            $records++;
        }
        $result[$sheetName] = [
            'filas_fisicas_excel' => $totalRows,
            'registros_ancla' => $records,
            'filas_continuacion_textual' => $continuations,
            'filas_vacias_o_formato' => $blankRows,
            'cotizaciones_excluidas_por_regla' => $excludedNumbers,
            'incidencias' => $sheetIssueCount,
        ];
    }

    return $result;
}

/** Cuenta las filas reales de un catálogo y detecta IDs repetidos por hoja. */
function inspectCatalogWorkbook(string $path, array $requiredSheets, string $idColumn, string $labelColumn, callable $writeIssue, ?callable $onProgress = null): array
{
    $reader = IOFactory::createReaderForFile($path);
    $reader->setReadDataOnly(true);
    $reader->setReadEmptyCells(false);
    $infos = $reader->listWorksheetInfo($path);
    $result = [];
    $catalogHeaderIndexes = [];

    foreach ($requiredSheets as $sheetName) {
        $info = null;
        foreach ($infos as $candidate) {
            if ($candidate['worksheetName'] === $sheetName) {
                $info = $candidate;
                break;
            }
        }
        if ($info === null) {
            $writeIssue(['tipo' => 'hoja_catalogo_faltante', 'archivo' => basename($path), 'hoja' => $sheetName]);
            continue;
        }

        $ids = [];
        $rows = 0;
        $nullRows = 0;
        for ($chunkStart = 1, $totalRows = (int)$info['totalRows']; $chunkStart <= max(1, $totalRows); $chunkStart += CHUNK_SIZE) {
            $chunkEnd = min($totalRows, $chunkStart + CHUNK_SIZE - 1);
            $reader->setLoadSheetsOnly([$sheetName]);
            $reader->setReadFilter(new MigrationChunkReadFilter($chunkStart, $chunkEnd));
            $book = $reader->load($path);
            $sheet = $book->getSheetByName($sheetName);
            if ($sheet === null) {
                throw new RuntimeException('No se pudo abrir la hoja ' . $sheetName . '.');
            }
            $headers = [];
            if ($chunkStart === 1) {
                $headerValues = $sheet->rangeToArray('A1:' . $info['lastColumnLetter'] . '1', null, true, false)[0] ?? [];
                foreach ($headerValues as $index => $value) {
                    $header = normalizedHeader($value);
                    if ($header !== '') {
                        $headers[$header] = $index;
                    }
                }
                if (!isset($headers[$idColumn], $headers[$labelColumn])) {
                    $writeIssue(['tipo' => 'encabezados_catalogo_invalidos', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => 1]);
                }
            } else {
                // El encabezado ya fue obtenido en el primer bloque.
                $headers = $catalogHeaderIndexes[$sheetName] ?? [];
            }
            if ($chunkStart === 1) {
                $catalogHeaderIndexes[$sheetName] = $headers;
            }
            for ($rowNumber = $chunkStart; $rowNumber <= $chunkEnd; $rowNumber++) {
                $values = $sheet->rangeToArray('A' . $rowNumber . ':' . $info['lastColumnLetter'] . $rowNumber, null, true, false)[0] ?? [];
                if ($rowNumber === 1) {
                    continue;
                }
                // Los catálogos entregados tienen encabezados en la primera fila.
                $idIndex = $headers[$idColumn] ?? null;
                $labelIndex = $headers[$labelColumn] ?? null;
                if ($idIndex === null || $labelIndex === null) {
                    continue;
                }
                $id = normalizedValue($values[$idIndex] ?? null);
                $label = normalizedValue($values[$labelIndex] ?? null);
                if ($id === '' && $label === '') {
                    continue;
                }
                if ($id === '' || $label === '') {
                    $nullRows++;
                    continue;
                }
                if (isset($ids[$id])) {
                    $writeIssue(['tipo' => 'id_catalogo_duplicado', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'id' => $id, 'fila_previa' => $ids[$id]]);
                    continue;
                }
                $ids[$id] = $rowNumber;
                $rows++;
            }
            $book->disconnectWorksheets();
            unset($sheet, $book);
            gc_collect_cycles();
            if ($onProgress !== null) {
                $onProgress(['archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $chunkEnd, 'total_filas' => $totalRows]);
            }
        }
        $result[$sheetName] = ['ids_validos' => $rows, 'filas_null_o_incompletas' => $nullRows];
    }
    return $result;
}

/** Version secuencial de la inspección; no crea objetos de celda para toda la hoja. */
function streamInspectLogicalWorkbook(
    string $path,
    array $requiredSheets,
    array $requiredHeaders,
    array $keyHeaders,
    array $continuationHeaders,
    callable $writeIssue,
    ?callable $onProgress = null
): array {
    $reader = new XlsxStreamReader($path);
    $result = [];
    foreach ($requiredSheets as $sheetName) {
        if (!in_array($sheetName, $reader->sheetNames(), true)) {
            $writeIssue(['tipo' => 'hoja_faltante', 'archivo' => basename($path), 'hoja' => $sheetName]);
            continue;
        }
        $headers = [];
        $seenKeys = [];
        $currentKey = null;
        $currentStart = null;
        $records = 0;
        $continuations = 0;
        $blankRows = 0;
        $excludedNumbers = 0;
        $maxRow = 0;
        $sheetIssues = 0;
        foreach ($reader->rows($sheetName) as $rowNumber => $cells) {
            $rowNumber = (int)$rowNumber;
            $maxRow = max($maxRow, $rowNumber);
            if ($rowNumber === 1) {
                foreach ($cells as $column => $value) {
                    $header = normalizedHeader($value);
                    if ($header !== '') {
                        $headers[$header] = $column;
                    }
                }
                foreach (array_diff($requiredHeaders, array_keys($headers)) as $missing) {
                    $writeIssue(['tipo' => 'encabezado_faltante', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => 1, 'columna' => $missing]);
                    $sheetIssues++;
                }
                continue;
            }
            if (isBlankRow(array_values($cells))) {
                $blankRows++;
                continue;
            }
            $row = [];
            foreach ($headers as $header => $column) {
                $row[$header] = $cells[$column] ?? null;
            }
            if (basename($path) === 'Sitios.xlsx' && $keyHeaders === ['IdSitio', 'SubSitio']) {
                $site = normalizedValue($row['IdSitio'] ?? null);
                $subsite = normalizedValue($row['SubSitio'] ?? null);
                $continuacionSitio = $currentKey !== null;
                foreach ($row as $header => $value) {
                    if (normalizedValue($value) !== '' && !in_array($header, $continuationHeaders, true)) {
                        $continuacionSitio = false;
                    }
                }
                if ($site === '' && $subsite === '' && !$continuacionSitio) {
                    $directory = normalizedValue($row['Directorio'] ?? null);
                    if (preg_match('/^(\d+)\s*-/u', $directory, $match) === 1) {
                        $row['IdSitio'] = (string)(int)$match[1];
                        $row['SubSitio'] = '0';
                        $writeIssue([
                            'tipo' => 'clave_sitio_derivada_de_directorio',
                            'archivo' => basename($path),
                            'hoja' => $sheetName,
                            'fila' => $rowNumber,
                            'clave' => $row['IdSitio'] . '|0',
                            'detalle' => 'IdSitio se derivó del prefijo numérico de Directorio; SubSitio se asignó a 0.',
                            'bloqueante' => false,
                        ]);
                        $sheetIssues++;
                    } else {
                        $writeIssue([
                            'tipo' => 'clave_sitio_no_derivable',
                            'archivo' => basename($path),
                            'hoja' => $sheetName,
                            'fila' => $rowNumber,
                            'detalle' => 'IdSitio y SubSitio están vacíos y Directorio no tiene prefijo numérico; esta fila se omitirá, sin bloquear la importación de las demás.',
                            'bloqueante' => false,
                        ]);
                        $sheetIssues++;
                        continue;
                    }
                }
            }
            $keyValues = array_map(static fn(string $column): string => normalizedValue($row[$column] ?? null), $keyHeaders);
            $presentKeys = count(array_filter($keyValues, static fn(string $value): bool => $value !== ''));
            if ($presentKeys === 0) {
                $nonblank = [];
                foreach ($row as $header => $value) {
                    if (normalizedValue($value) !== '') {
                        $nonblank[] = $header;
                    }
                }
                $unexpected = array_values(array_diff($nonblank, $continuationHeaders));
                if ($unexpected !== []) {
                    $writeIssue(['tipo' => 'fila_sin_clave_con_datos', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'clave_previa' => $currentKey, 'columnas' => $unexpected]);
                    $sheetIssues++;
                } elseif ($currentKey === null) {
                    $writeIssue(['tipo' => 'continuacion_huerfana', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'columnas' => $nonblank]);
                    $sheetIssues++;
                } else {
                    $continuations++;
                }
                continue;
            }
            if ($presentKeys !== count($keyHeaders)) {
                $writeIssue(['tipo' => 'clave_parcial', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'clave_previa' => $currentKey]);
                $sheetIssues++;
                $currentKey = null;
                $currentStart = null;
                continue;
            }
            $key = implode('|', array_map(static fn(string $value): string => mb_strtolower($value, 'UTF-8'), $keyValues));
            if (isset($seenKeys[$key])) {
                $writeIssue(['tipo' => 'clave_duplicada_en_origen', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'fila_previa' => $seenKeys[$key], 'clave' => $key]);
                $sheetIssues++;
            } else {
                $seenKeys[$key] = $rowNumber;
            }
            if ($currentStart !== null) {
                $records++;
            }
            $currentKey = $key;
            $currentStart = $rowNumber;
            if ($sheetName === 'NHC' && basename($path) === 'Cotizaciones.xlsx' && in_array((int)$keyValues[0], [0, 99, 100], true)) {
                $excludedNumbers++;
            }
        }
        if ($currentStart !== null) {
            $records++;
        }
        $result[$sheetName] = [
            'filas_fisicas_con_datos' => $maxRow,
            'registros_ancla' => $records,
            'filas_continuacion_textual' => $continuations,
            'filas_vacias' => $blankRows,
            'cotizaciones_excluidas_por_regla' => $excludedNumbers,
            'incidencias' => $sheetIssues,
        ];
        if ($onProgress !== null) {
            $onProgress(['archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $maxRow, 'total_filas' => $maxRow]);
        }
    }
    $reader->close();
    return $result;
}

function streamInspectCatalogWorkbook(string $path, array $requiredSheets, string $idColumn, string $labelColumn, callable $writeIssue, ?callable $onProgress = null): array
{
    $reader = new XlsxStreamReader($path);
    $result = [];
    foreach ($requiredSheets as $sheetName) {
        if (!in_array($sheetName, $reader->sheetNames(), true)) {
            $writeIssue(['tipo' => 'hoja_catalogo_faltante', 'archivo' => basename($path), 'hoja' => $sheetName]);
            continue;
        }
        $headers = [];
        $ids = [];
        $items = [];
        $validRows = 0;
        $nullRows = 0;
        $maxRow = 0;
        foreach ($reader->rows($sheetName) as $rowNumber => $cells) {
            $rowNumber = (int)$rowNumber;
            $maxRow = max($maxRow, $rowNumber);
            if ($rowNumber === 1) {
                foreach ($cells as $column => $value) {
                    $header = normalizedHeader($value);
                    if ($header !== '') {
                        $headers[$header] = $column;
                    }
                }
                if (!isset($headers[$idColumn], $headers[$labelColumn])) {
                    $writeIssue(['tipo' => 'encabezados_catalogo_invalidos', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => 1]);
                }
                continue;
            }
            $id = normalizedValue($cells[$headers[$idColumn] ?? ''] ?? null);
            $label = normalizedValue($cells[$headers[$labelColumn] ?? ''] ?? null);
            if ($id === '' && $label === '') {
                continue;
            }
            if ($id === '' || $label === '') {
                $nullRows++;
                continue;
            }
            if (isset($ids[$id])) {
                $writeIssue(['tipo' => 'id_catalogo_duplicado', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'id' => $id, 'fila_previa' => $ids[$id]]);
                continue;
            }
            $ids[$id] = $rowNumber;
            $items[$id] = $label;
            $validRows++;
        }
        $result[$sheetName] = ['ids_validos' => $validRows, 'filas_null_o_incompletas' => $nullRows, 'filas_fisicas_con_datos' => $maxRow, 'items' => $items];
        if ($onProgress !== null) {
            $onProgress(['archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $maxRow, 'total_filas' => $maxRow]);
        }
    }
    $reader->close();
    return $result;
}

function streamInspectTasks(string $path, callable $writeIssue, callable $onProgress): array
{
    $reader = new XlsxStreamReader($path);
    $summary = [];
    foreach (['NHC', 'NHNET'] as $sheetName) {
        if (!in_array($sheetName, $reader->sheetNames(), true)) {
            $writeIssue(['tipo' => 'hoja_faltante', 'archivo' => basename($path), 'hoja' => $sheetName]);
            continue;
        }
        $headers = [];
        $seen = [];
        $rows = 0;
        $nullReferences = ['IdRecurso' => 0, 'IdCoordinador' => 0];
        $sheetIssueCount = 0;
        $physicalRow = 0;
        foreach ($reader->rows($sheetName) as $rowNumber => $cells) {
            $rowNumber = (int)$rowNumber;
            $physicalRow = max($physicalRow, $rowNumber);
            if ($rowNumber === 1) {
                foreach ($cells as $column => $value) {
                    $header = normalizedHeader($value);
                    if ($header !== '') {
                        $headers[$header] = $column;
                    }
                }
                $missing = array_values(array_diff(REQUIRED_TASK_COLUMNS, array_keys($headers)));
                foreach ($missing as $column) {
                    $writeIssue(['tipo' => 'encabezado_faltante', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => 1, 'columna' => $column]);
                    $sheetIssueCount++;
                }
                continue;
            }
            $row = [];
            foreach (REQUIRED_TASK_COLUMNS as $header) {
                $column = $headers[$header] ?? null;
                $row[$header] = $column === null ? null : ($cells[$column] ?? null);
            }
            if (isBlankRow($row)) {
                continue;
            }
            $rows++;
            $sourceId = normalizedValue($row['IdTareaDeTrabajo']);
            $emit = static function (string $type, string $detail) use ($writeIssue, $path, $sheetName, $rowNumber, $sourceId, &$sheetIssueCount): void {
                $writeIssue(['tipo' => $type, 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'id_tarea_origen' => $sourceId !== '' ? $sourceId : null, 'detalle' => $detail]);
                $sheetIssueCount++;
            };
            if ($sourceId === '' || !validInteger($row['IdTareaDeTrabajo'], false)) {
                $emit('id_tarea_origen_invalido', 'IdTareaDeTrabajo falta o no es un entero positivo.');
            } elseif (isset($seen[$sourceId])) {
                $emit('id_tarea_origen_duplicado', 'La clave antigua se repite en esta hoja.');
            } else {
                $seen[$sourceId] = true;
            }
            foreach (['Sitio', 'SubSitio', 'NumeroDeTrabajo'] as $column) {
                if (!validInteger($row[$column], true)) {
                    $emit('clave_proyecto_invalida', $column . ' falta o no es un entero no negativo.');
                }
            }
            if (!validInteger($row['IdTipoTarea'], false)) {
                $emit('id_tipo_tarea_invalido', 'IdTipoTarea falta o no es un entero positivo.');
            }
            foreach (['IdRecurso', 'IdCoordinador'] as $column) {
                if (normalizedValue($row[$column]) === '') {
                    $nullReferences[$column]++;
                }
            }
            foreach (['FechaDeInicioPrevista', 'FechaFinalPrevista', 'FechaDeInicioReal', 'FechaFinalReal'] as $column) {
                if (!validOptionalDate($row[$column])) {
                    $emit('fecha_invalida', $column . ' no se reconoce como fecha.');
                }
            }
            foreach (['Tarea', 'Observaciones'] as $column) {
                $text = normalizedValue($row[$column]);
                if ($text !== '' && preg_match('//u', $text) !== 1) {
                    $emit('texto_utf8_invalido', $column . ' no es UTF-8 válido.');
                }
            }
            if (($rows % 2000) === 0) {
                $onProgress(['estado' => 'procesando', 'etapa' => 'tareas', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $rowNumber, 'total_filas' => null]);
            }
        }
        $summary[$sheetName] = ['filas_con_datos' => $rows, 'ids_origen_unicos' => count($seen), 'referencias_cuenta_null' => $nullReferences, 'incidencias' => $sheetIssueCount, 'ultima_fila_fisica' => $physicalRow];
        $onProgress(['estado' => 'procesando', 'etapa' => 'tareas', 'archivo' => basename($path), 'hoja' => $sheetName, 'fila' => $physicalRow, 'total_filas' => $physicalRow]);
    }
    $reader->close();
    return $summary;
}

function normalizedCatalogName(string $value): string
{
    $value = trim(str_replace("\u{00A0}", ' ', $value));
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    $value = $ascii === false ? $value : $ascii;
    $value = mb_strtolower($value, 'UTF-8');
    return preg_replace('/\s+/', ' ', $value) ?? $value;
}

function loadApprovedMappings(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return [];
    }
    $headers = fgetcsv($handle, 0, ';');
    if (!$headers) {
        fclose($handle);
        return [];
    }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]) ?? (string)$headers[0];
    $mappings = [];
    while (($values = fgetcsv($handle, 0, ';')) !== false) {
        if (count($values) !== count($headers)) {
            continue;
        }
        $row = array_combine($headers, $values);
        if (!$row) {
            continue;
        }
        $key = implode('|', [(string)$row['entidad'], (string)$row['hoja_origen'], (string)$row['id_origen']]);
        $mappings[$key] = $row;
    }
    fclose($handle);
    return $mappings;
}

function buildCatalogMappingReport(PDO $pdo, array $catalogSummary, string $reportPath, string $approvedPath): array
{
    $targetDefinitions = [
        'empresas' => ['empresas', 'empresa'],
        'tipos_proyecto' => ['tipos_proyecto', 'tipo'],
        'estados_proyecto' => ['estados_proyecto', 'estado'],
        'tipos_tarea' => ['tipos_tarea', 'tipo'],
        'tipos_estructura' => ['tipos_estructura', 'tipo'],
        'tipos_montaje' => ['tipos_montaje', 'tipo'],
        'monedas' => ['monedas', 'moneda'],
    ];
    $target = [];
    foreach ($targetDefinitions as $entity => [$table, $labelColumn]) {
        $rows = $pdo->query("SELECT `id`, `$labelColumn` AS `etiqueta` FROM `$table` ORDER BY `id`")->fetchAll(PDO::FETCH_ASSOC);
        $target[$entity] = ['rows' => $rows, 'by_name' => []];
        foreach ($rows as $row) {
            $key = normalizedCatalogName((string)$row['etiqueta']);
            $target[$entity]['by_name'][$key][] = $row;
        }
    }

    $mapRows = [];
    $approvedMappings = loadApprovedMappings($approvedPath);
    $add = static function (string $entity, string $sourceSheet, string $oldId, string $sourceName, string $targetTable, string $status, string $reason, string $targetId = '', string $targetName = '') use (&$mapRows, $approvedMappings, $target): void {
        $key = implode('|', [$entity, $sourceSheet, $oldId]);
        $approved = $approvedMappings[$key] ?? null;
        if (is_array($approved)) {
            $approvedStatus = strtoupper(trim((string)($approved['estado'] ?? '')));
            $approvedId = trim((string)($approved['id_destino_candidato'] ?? ''));
            $approvedName = trim((string)($approved['nombre_destino'] ?? ''));
            if ($approvedStatus === 'CONFIRMADO' && $approvedId !== '') {
                $definition = $target[$targetTable] ?? null;
                $matchFound = false;
                if ($definition !== null) {
                    foreach ($definition['rows'] as $candidate) {
                        if ((string)$candidate['id'] === $approvedId
                            && ($approvedName === '' || normalizedCatalogName((string)$candidate['etiqueta']) === normalizedCatalogName($approvedName))) {
                            $matchFound = true;
                            $targetName = (string)$candidate['etiqueta'];
                            break;
                        }
                    }
                } else {
                    $matchFound = true;
                }
                if ($matchFound) {
                    $targetId = $approvedId;
                    $status = 'CONFIRMADO';
                    $reason = 'Mapeo confirmado por el usuario; se respeta el ID seleccionado.';
                } else {
                    $status = 'CONFLICTO_MAPEO';
                    $reason = 'El ID destino aprobado no existe o su nombre no coincide en el catálogo actual.';
                    $targetId = $approvedId;
                    $targetName = $approvedName;
                }
            } elseif ($approvedStatus === 'ALTA_CATALOGO') {
                $targetName = $approvedName !== '' ? $approvedName : $sourceName;
                $definition = $target[$targetTable] ?? null;
                $matches = $definition['by_name'][normalizedCatalogName($targetName)] ?? [];
                if (count($matches) === 1) {
                    $targetId = (string)$matches[0]['id'];
                    $targetName = (string)$matches[0]['etiqueta'];
                    $status = 'YA_EXISTE';
                    $reason = 'El catálogo ya contiene este nombre; se reutiliza el ID existente.';
                } elseif (count($matches) > 1) {
                    $targetId = implode('|', array_map(static fn($row) => (string)$row['id'], $matches));
                    $status = 'AMBIGUO';
                    $reason = 'El nombre de alta ya existe con varios IDs; requiere selección.';
                } elseif ($approvedId !== '' && $definition !== null) {
                    $occupied = null;
                    foreach ($definition['rows'] as $candidate) {
                        if ((string)$candidate['id'] === $approvedId) {
                            $occupied = $candidate;
                            break;
                        }
                    }
                    if ($occupied !== null && normalizedCatalogName((string)$occupied['etiqueta']) !== normalizedCatalogName($targetName)) {
                        $status = 'CONFLICTO_ID';
                        $reason = 'El ID fijo está ocupado por otro nombre; no se sobrescribe.';
                        $targetId = $approvedId;
                    } else {
                        $status = 'ALTA_ID_FIJO';
                        $reason = 'Insertar el nombre con el ID aprobado si todavía no existe.';
                        $targetId = $approvedId;
                    }
                } else {
                    $status = 'ALTA_CATALOGO';
                    $reason = 'Alta de catálogo solicitada; el ID destino lo asigna la base al insertar.';
                }
            }
        }
        $mapRows[] = [$entity, $sourceSheet, $oldId, $sourceName, $targetTable, $targetId, $targetName, $status, $reason];
    };

    $catalogSources = [
        ['TipoTrabajo.xlsx', 'tipo_proyecto', 'tipos_proyecto'],
        ['EstadoOperativoTrabajo.xlsx', 'estado_proyecto', 'estados_proyecto'],
        ['Tipos de Tarea.xlsx', 'tipo_tarea', 'tipos_tarea'],
    ];
    foreach ($catalogSources as [$file, $entity, $targetEntity]) {
        foreach (($catalogSummary[$file] ?? []) as $sheet => $sheetData) {
            foreach (($sheetData['items'] ?? []) as $oldId => $sourceName) {
                $key = normalizedCatalogName((string)$sourceName);
                $matches = $target[$targetEntity]['by_name'][$key] ?? [];
                if (count($matches) === 1) {
                    $add($entity, $sheet, (string)$oldId, (string)$sourceName, $targetEntity, 'CANDIDATO', 'Coincidencia exacta normalizada por nombre.', (string)$matches[0]['id'], (string)$matches[0]['etiqueta']);
                } elseif (count($matches) > 1) {
                    $ids = implode('|', array_map(static fn($row) => (string)$row['id'], $matches));
                    $add($entity, $sheet, (string)$oldId, (string)$sourceName, $targetEntity, 'AMBIGUO', 'Elegir explícitamente el ID destino; no se modifican IDs existentes.', $ids, (string)$sourceName);
                } else {
                    $add($entity, $sheet, (string)$oldId, (string)$sourceName, $targetEntity, 'ALTA_CATALOGO', 'Agregar si sigue sin existir al ejecutar la migración.', '', (string)$sourceName);
                }
            }
        }
    }

    foreach (($catalogSummary['TipoEstructura.xlsx'] ?? []) as $sheet => $sheetData) {
        foreach (($sheetData['items'] ?? []) as $oldId => $sourceName) {
            if ($sheet === 'NHC') {
                $targetId = (int)$oldId;
                $targetName = match ($targetId) {
                    7 => 'Fast Site Contrapesado',
                    8 => 'MPL',
                    9 => 'Radiobase Móvil',
                    default => (string)$sourceName,
                };
                $targetRow = null;
                foreach ($target['tipos_estructura']['rows'] as $candidate) {
                    if ((int)$candidate['id'] === $targetId) {
                        $targetRow = $candidate;
                        break;
                    }
                }
                if ((int)$oldId >= 7 && (int)$oldId <= 9) {
                    if ($targetRow !== null && normalizedCatalogName((string)$targetRow['etiqueta']) === normalizedCatalogName($targetName)) {
                        $status = 'EXISTENTE_ID_FIJO';
                        $reason = 'Ya existe el tipo con el ID y significado esperado.';
                    } elseif ($targetRow !== null) {
                        $status = 'CONFLICTO_ID';
                        $reason = 'El ID destino acordado está ocupado por otro valor; no se sobrescribe.';
                    } else {
                        $status = 'ALTA_ID_FIJO';
                        $reason = 'Insertar el código con el ID acordado si el ID y el nombre no están ocupados.';
                    }
                } else {
                    $status = 'CONFIRMADO_DIRECTO';
                    $reason = 'Conservar el ID de NHC tal como se recibió; la traducción descriptiva queda para corrección posterior.';
                }
                $add('tipo_estructura', $sheet, (string)$oldId, (string)$sourceName, 'tipos_estructura', $status, $reason, (string)$targetId, $targetRow ? (string)$targetRow['etiqueta'] : $targetName);
                continue;
            }
            $matches = $target['tipos_estructura']['by_name'][normalizedCatalogName((string)$sourceName)] ?? [];
            if (count($matches) === 1) {
                $add('tipo_estructura', $sheet, (string)$oldId, (string)$sourceName, 'tipos_estructura', 'CANDIDATO', 'Coincidencia por nombre en la hoja NHNET.', (string)$matches[0]['id'], (string)$matches[0]['etiqueta']);
            } elseif (count($matches) > 1) {
                $ids = implode('|', array_map(static fn($row) => (string)$row['id'], $matches));
                $add('tipo_estructura', $sheet, (string)$oldId, (string)$sourceName, 'tipos_estructura', 'AMBIGUO', 'Elegir explícitamente el ID destino.', $ids, (string)$sourceName);
            } else {
                $add('tipo_estructura', $sheet, (string)$oldId, (string)$sourceName, 'tipos_estructura', 'ALTA_CATALOGO', 'Agregar el tipo si no existe.', '', (string)$sourceName);
            }
        }
    }

    foreach (($catalogSummary['TipoMontaje.xlsx'] ?? []) as $sheet => $sheetData) {
        foreach (($sheetData['items'] ?? []) as $oldId => $sourceName) {
            $matches = $target['tipos_montaje']['by_name'][normalizedCatalogName((string)$sourceName)] ?? [];
            if (count($matches) === 1) {
                $add('tipo_montaje', $sheet, (string)$oldId, (string)$sourceName, 'tipos_montaje', 'CANDIDATO', 'Coincidencia por nombre; el ID antiguo queda en el mapa de origen.', (string)$matches[0]['id'], (string)$matches[0]['etiqueta']);
            } elseif (count($matches) > 1) {
                $ids = implode('|', array_map(static fn($row) => (string)$row['id'], $matches));
                $add('tipo_montaje', $sheet, (string)$oldId, (string)$sourceName, 'tipos_montaje', 'AMBIGUO', 'Elegir explícitamente el ID destino.', $ids, (string)$sourceName);
            } else {
                $add('tipo_montaje', $sheet, (string)$oldId, (string)$sourceName, 'tipos_montaje', 'ALTA_CATALOGO', 'Agregar el tipo si no existe.', '', (string)$sourceName);
            }
        }
    }

    foreach (['NHC' => 1, 'NHNET' => 2] as $sourceSheet => $companyId) {
        $companyName = $sourceSheet === 'NHC' ? 'NH Construcciones' : 'NH Net SA';
        $add('empresa', $sourceSheet, $sourceSheet, $companyName, 'empresas', 'CONFIRMADO', 'ID de empresa indicado para la hoja.', (string)$companyId, $companyName);
    }
    foreach (ERP_MONEDAS_POR_ID_ORIGEN as $idOrigen => $moneda) {
        $add(
            'moneda',
            'NHC/NHNET',
            (string)$idOrigen,
            $moneda['simbolo'],
            'monedas',
            'CONFIRMADO',
            'Equivalencia de moneda confirmada para las dos empresas.',
            $moneda['id_destino'],
            $moneda['simbolo']
        );
    }

    $handle = fopen($reportPath, 'wb');
    if ($handle === false) {
        throw new RuntimeException('No se pudo crear el CSV de equivalencias.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, ['entidad', 'hoja_origen', 'id_origen', 'nombre_origen', 'tabla_destino', 'id_destino_candidato', 'nombre_destino', 'estado', 'criterio'], ';');
    foreach ($mapRows as $row) {
        fputcsv($handle, $row, ';');
    }
    fclose($handle);
    return ['archivo' => $reportPath, 'filas_mapeo' => count($mapRows), 'ambiguas' => count(array_filter($mapRows, static fn($row) => $row[7] === 'AMBIGUO')), 'altas_catalogo' => count(array_filter($mapRows, static fn($row) => in_array($row[7], ['ALTA_CATALOGO', 'ALTA_ID_FIJO'], true)))];
}

function cliOptions(array $argv): array
{
    $mode = null;
    $jobId = null;
    $destinoEsperado = null;
    foreach (array_slice($argv, 1) as $argument) {
        if (in_array($argument, ['--validar', '--probar', '--confirmar', '--previsualizar'], true)) {
            $mode = substr($argument, 2);
        } elseif (str_starts_with($argument, '--job=')) {
            $candidate = substr($argument, 6);
            if (preg_match('/^[a-f0-9]{32}$/', $candidate)) {
                $jobId = $candidate;
            }
        } elseif (preg_match('/^--destino-esperado=([a-f0-9]{64})$/D', $argument, $coincidencias)) {
            $destinoEsperado = $coincidencias[1];
        } else {
            fwrite(STDERR, "Argumento no reconocido: " . $argument . PHP_EOL);
            exit(2);
        }
    }
    if ($mode === null) {
        fwrite(STDERR, "Uso: php migrar_erp.php --validar|--previsualizar|--probar|--confirmar [--job=<token>]\n");
        exit(2);
    }
    return [$mode, $jobId, $destinoEsperado];
}

[$mode, $jobId, $destinoEsperado] = cliOptions($argv);

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Falta la extensión PHP zip (ZipArchive), requerida para leer XLSX. En esta instalación puede probar con: php -d extension=zip migrar_erp.php --validar\n");
    exit(2);
}

$baseDir = dirname(__DIR__);
$excelDir = $baseDir . DIRECTORY_SEPARATOR . 'excels';
$logDir = $baseDir . DIRECTORY_SEPARATOR . 'logs';
$reportDir = $baseDir . DIRECTORY_SEPARATOR . 'reportes';
if (!is_dir($logDir) && !mkdir($logDir, 0775, true) && !is_dir($logDir)) {
    fwrite(STDERR, "No se pudo crear el directorio de logs.\n");
    exit(2);
}
if (!is_dir($reportDir) && !mkdir($reportDir, 0775, true) && !is_dir($reportDir)) {
    fwrite(STDERR, "No se pudo crear el directorio de reportes.\n");
    exit(2);
}

$runId = $jobId ?? date('Ymd_His');
$issuesPath = $logDir . DIRECTORY_SEPARATOR . 'validacion_' . $runId . '.jsonl';
$summaryPath = $logDir . DIRECTORY_SEPARATOR . 'resumen_' . $runId . '.json';
$progressPath = $logDir . DIRECTORY_SEPARATOR . 'estado_' . $runId . '.json';
$issuesHandle = fopen($issuesPath, 'ab');
if ($issuesHandle === false) {
    fwrite(STDERR, "No se pudo abrir el archivo de log.\n");
    exit(2);
}

$startedAt = microtime(true);
$issueCount = 0;
$blockingIssueCount = 0;
$missingFiles = [];
$fatalErrors = [];
$expectedFiles = [
    'Cotizaciones.xlsx',
    'Sitios.xlsx',
    'Trabajos.xlsx',
    'Tareas de Trabajos.xlsx',
    'Tipos de Tarea.xlsx',
    'TipoTrabajo.xlsx',
    'EstadoOperativoTrabajo.xlsx',
    'TipoEstructura.xlsx',
    'TipoMontaje.xlsx',
];

$writeIssue = static function (array $issue) use ($issuesHandle, &$issueCount, &$blockingIssueCount): void {
    $issueCount++;
    if (($issue['bloqueante'] ?? true) !== false) $blockingIssueCount++;
    fwrite($issuesHandle, json_encode($issue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
};
$writeProgress = static function (array $state) use ($progressPath, $runId): void {
    $state['ejecucion'] = $runId;
    $state['actualizado'] = date(DATE_ATOM);
    $temporaryPath = $progressPath . '.tmp';
    file_put_contents($temporaryPath, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    rename($temporaryPath, $progressPath);
};
$writeProgress(['estado' => 'iniciando', 'etapa' => 'inventario']);

if (in_array($mode, ['probar', 'confirmar'], true)) {
    $schemaIssues = [];
    try {
        $schemaPdo = Database::connect();
        $schemaIssues = erpMigrationSchemaIssues($schemaPdo);
        Database::disconnect();
    } catch (Throwable $exception) {
        Database::disconnect();
        $schemaIssues[] = 'No se pudo comprobar el esquema destino: ' . $exception->getMessage();
    }
    if ($schemaIssues !== []) {
        $schemaMessage = 'Faltan cambios de esquema. Revise y ejecute manualmente la sección ERP de consultas.sql: ' . implode(', ', $schemaIssues);
        $fatalErrors[] = $schemaMessage;
        $writeIssue(['tipo' => 'error_fatal_esquema', 'detalle' => $schemaMessage]);
        fclose($issuesHandle);
        $summary = [
            'ejecucion' => $runId,
            'modo' => $mode,
            'archivos_esperados' => $expectedFiles,
            'archivos_faltantes' => [],
            'catalogos' => [],
            'mapeos_candidatos' => null,
            'estructura_registros' => [],
            'validacion_tareas' => [],
            'resultado_importacion' => null,
            'incidencias_registradas' => $issueCount,
            'incidencias_bloqueantes' => $blockingIssueCount,
            'errores_fatales' => $fatalErrors,
            'duracion_segundos' => round(microtime(true) - $startedAt, 2),
            'memoria_pico_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            'log_detallado' => $issuesPath,
            'escrituras_en_bd' => false,
        ];
        file_put_contents($summaryPath, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
        $writeProgress([
            'estado' => 'terminado_con_incidencias',
            'etapa' => 'finalizado',
            'resumen' => $summaryPath,
            'log' => $issuesPath,
            'incidencias' => $issueCount,
        ]);
        echo $schemaMessage . PHP_EOL;
        echo 'Resumen: ' . $summaryPath . PHP_EOL;
        echo 'Detalle: ' . $issuesPath . PHP_EOL;
        echo 'Duración: ' . $summary['duracion_segundos'] . ' s; memoria pico: ' . $summary['memoria_pico_mb'] . ' MB' . PHP_EOL;
        exit(1);
    }
}

foreach ($expectedFiles as $filename) {
    if (!is_file($excelDir . DIRECTORY_SEPARATOR . $filename)) {
        $missingFiles[] = $filename;
        $writeIssue([
            'tipo' => 'archivo_faltante',
            'archivo' => $filename,
            'detalle' => 'Archivo de origen requerido aún no disponible; no se importará ninguna tabla en modo validación.',
        ]);
    }
}

if ($mode === 'previsualizar') {
    $previewSummary = null;
    if ($missingFiles === [] && $fatalErrors === []) {
        try {
            $pdo = Database::connect();
            $previewSummary = erpRunPreview($pdo, $excelDir, __DIR__, $runId, $writeIssue, $writeProgress);
            Database::disconnect();
        } catch (Throwable $exception) {
            Database::disconnect();
            $fatalErrors[] = $exception->getMessage();
            $writeIssue(['tipo' => 'error_fatal_previsualizacion', 'detalle' => $exception->getMessage()]);
        }
    }
    fclose($issuesHandle);
    $summary = [
        'ejecucion' => $runId,
        'modo' => $mode,
        'archivos_faltantes' => $missingFiles,
        'resultado_previsualizacion' => $previewSummary,
        'incidencias_registradas' => $issueCount,
        'incidencias_bloqueantes' => $blockingIssueCount,
        'advertencias' => $issueCount - $blockingIssueCount,
        'errores_fatales' => $fatalErrors,
        'duracion_segundos' => round(microtime(true) - $startedAt, 2),
        'memoria_pico_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
        'log_detallado' => $issuesPath,
        'escrituras_en_bd' => false,
    ];
    file_put_contents($summaryPath, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
    $writeProgress([
        'estado' => ($fatalErrors !== [] || $missingFiles !== [] || $blockingIssueCount > 0) ? 'terminado_con_incidencias' : 'terminado',
        'etapa' => 'finalizado',
        'resumen' => $summaryPath,
        'log' => $issuesPath,
        'incidencias' => $issueCount,
        'sqlite' => $previewSummary['sqlite'] ?? null,
    ]);
    echo ($fatalErrors === [] && $missingFiles === [])
        ? 'Vista previa terminada; no se modificó la base de datos.' . PHP_EOL
        : 'Vista previa terminada con incidencias.' . PHP_EOL;
    if ($previewSummary !== null) {
        echo 'Registros: ' . json_encode($previewSummary['registros'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        echo 'Archivo: ' . $previewSummary['sqlite'] . PHP_EOL;
    }
    echo 'Archivos de origen faltantes: ' . count($missingFiles) . PHP_EOL;
    echo 'Incidencias registradas: ' . $issueCount . PHP_EOL;
    echo 'Advertencias no bloqueantes: ' . ($issueCount - $blockingIssueCount) . PHP_EOL;
    echo 'Duración: ' . $summary['duracion_segundos'] . ' s; memoria pico: ' . $summary['memoria_pico_mb'] . ' MB' . PHP_EOL;
    echo 'Resumen: ' . $summaryPath . PHP_EOL;
    echo 'Detalle: ' . $issuesPath . PHP_EOL;
    exit(($fatalErrors !== [] || $missingFiles !== [] || $blockingIssueCount > 0) ? 1 : 0);
}

// Los catálogos se cuentan por IDs con datos reales; no se usa el rango
// físico del Excel, que en estos archivos se extiende por formato/combines.
$catalogSummary = [];
$catalogSpecs = [
    'TipoTrabajo.xlsx' => [['NHC', 'NHNET'], 'IdTipoTrabajo', 'Nombre'],
    'EstadoOperativoTrabajo.xlsx' => [['NHC-NHNET'], 'IdEstadoOperativoTrabajo', 'Estado'],
    'TipoEstructura.xlsx' => [['NHC', 'NHNET'], 'Id', 'Nombre'],
    'TipoMontaje.xlsx' => [['NHC', 'NHNET'], 'Id', 'Nombre'],
    'Tipos de Tarea.xlsx' => [['NHC', 'NHNET'], 'IdTipoTarea', 'Nombre'],
];
foreach ($catalogSpecs as $filename => [$sheets, $idColumn, $labelColumn]) {
    $path = $excelDir . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path)) {
        try {
            $catalogSummary[$filename] = streamInspectCatalogWorkbook($path, $sheets, $idColumn, $labelColumn, $writeIssue, $writeProgress);
        } catch (Throwable $exception) {
            $fatalErrors[] = $filename . ': ' . $exception->getMessage();
            $writeIssue(['tipo' => 'error_lectura_catalogo', 'archivo' => $filename, 'detalle' => $exception->getMessage()]);
        }
    }
}

$mappingReportSummary = null;
try {
    $targetPdo = Database::connect();
    $mappingReportSummary = buildCatalogMappingReport(
        $targetPdo,
        $catalogSummary,
        $reportDir . DIRECTORY_SEPARATOR . 'mapeos_candidatos.csv',
        __DIR__ . DIRECTORY_SEPARATOR . 'mapeos_candidatos.csv'
    );
    Database::disconnect();
} catch (Throwable $exception) {
    Database::disconnect();
    $writeIssue([
        'tipo' => 'no_se_pudieron_generar_mapeos',
        'detalle' => 'No se pudo leer el catálogo destino para producir candidatos: ' . $exception->getMessage(),
    ]);
}

$logicalSummary = [];
$logicalSpecs = [
    'Cotizaciones.xlsx' => [
        ['Numero', 'Revision'],
        ['Descripcion', 'Observaciones'],
        ['Numero', 'Revision', 'Fecha', 'Referencia', 'Descripcion', 'Monto', 'Adjudicado', 'Observaciones', 'PresupuestoBaseNumero', 'PresupuestoBaseRevision', 'IdCliente', 'Cliente', 'IdMoneda', 'Emisor', 'Solicitante', 'EsMarco'],
    ],
    'Sitios.xlsx' => [
        ['IdSitio', 'SubSitio'],
        ['Observaciones'],
        ['IdSitio', 'SubSitio', 'Nombre', 'Direccion', 'Latitud', 'Longitud', 'IdCliente', 'Directorio', 'Observaciones', 'IdClienteHistorico', 'IdPais', 'IdProvincia', 'IdLocalidad', 'TipoEstructura', 'Altura', 'AnchoCara', 'PesoEstructura', 'TipoMontaje', 'Paso', 'Beta', 'Rugosidad'],
    ],
    'Trabajos.xlsx' => [
        ['Sitio', 'SubSitio', 'NumeroDeTrabajo'],
        ['Descripcion', 'DatosDeEntrada', 'DatosAdicionales', 'DatosAdicionales2'],
        ['Sitio', 'SubSitio', 'NumeroDeTrabajo', 'Nombre', 'IdTipoTrabajo', 'Descripcion', 'IdCliente', 'SolicitadoPor', 'FechaPedido', 'FechaEntrega', 'IdEstadoOperativoTrabajo', 'Usuario', 'FechaAltaOEdicion', 'DatosDeEntrada', 'MontoPresupuestado', 'MontoPresupuestadoUSS', 'MontoFacturado', 'MontoFacturadoUSS', 'PrevisionDeCosto', 'GastoEspecificoMaterial', 'GastoEspecificoStock', 'GastoEspecificoManoObra', 'GastoEspecificoOtros', 'GastoGeneralEnMonto', 'GastoGeneneralEnPorcentaje', 'ContribucionMarginalPrevista', 'ContribucionMarginalReal', 'Facturado', 'IdClienteHistorico', 'IdGerente', 'Directorio', 'FechaEjecutado', 'DatosAdicionales', 'DatosAdicionales2'],
    ],
];
foreach ($logicalSpecs as $filename => [$keys, $continuationColumns, $headers]) {
    $path = $excelDir . DIRECTORY_SEPARATOR . $filename;
    if (!is_file($path)) {
        continue;
    }
    try {
        $logicalSummary[$filename] = streamInspectLogicalWorkbook($path, ['NHC', 'NHNET'], $headers, $keys, $continuationColumns, $writeIssue, $writeProgress);
    } catch (Throwable $exception) {
        $fatalErrors[] = $filename . ': ' . $exception->getMessage();
        $writeIssue(['tipo' => 'error_lectura_registros', 'archivo' => $filename, 'detalle' => $exception->getMessage()]);
    }
}

$taskFile = $excelDir . DIRECTORY_SEPARATOR . 'Tareas de Trabajos.xlsx';
$taskSummary = [];

if (is_file($taskFile)) {
    try {
        $taskSummary = streamInspectTasks($taskFile, $writeIssue, $writeProgress);
    } catch (Throwable $exception) {
        $fatalErrors[] = $exception->getMessage();
        $writeIssue(['tipo' => 'error_fatal_lectura_tareas', 'archivo' => basename($taskFile), 'detalle' => $exception->getMessage()]);
    }
}

// Validador por PhpSpreadsheet conservado temporalmente como respaldo; el
// recorrido activo usa XlsxStreamReader para reducir tiempo y memoria.
if (false && is_file($taskFile)) {
    try {
        $reader = IOFactory::createReaderForFile($taskFile);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $worksheetInfo = $reader->listWorksheetInfo($taskFile);
        $worksheetNames = array_column($worksheetInfo, 'worksheetName');
        foreach (['NHC', 'NHNET'] as $requiredSheet) {
            if (!in_array($requiredSheet, $worksheetNames, true)) {
                $writeIssue([
                    'tipo' => 'hoja_faltante',
                    'archivo' => basename($taskFile),
                    'hoja' => $requiredSheet,
                    'detalle' => 'No se encontró una hoja de empresa requerida.',
                ]);
                continue;
            }

            $info = null;
            foreach ($worksheetInfo as $candidate) {
                if ($candidate['worksheetName'] === $requiredSheet) {
                    $info = $candidate;
                    break;
                }
            }
            $totalRows = (int)($info['totalRows'] ?? 0);
            $lastColumn = (string)($info['lastColumnLetter'] ?? 'P');
            $lastColumnIndex = Coordinate::columnIndexFromString($lastColumn);
            $expectedHeaderIndexes = [];
            $seenSourceIds = [];
            $sheetRows = 0;
            $nullAccountReferences = ['IdRecurso' => 0, 'IdCoordinador' => 0];
            $sheetIssuesStart = $issueCount;

            for ($chunkStart = 1; $chunkStart <= max(1, $totalRows); $chunkStart += CHUNK_SIZE) {
                $chunkEnd = min($totalRows, $chunkStart + CHUNK_SIZE - 1);
                $reader->setLoadSheetsOnly([$requiredSheet]);
                $reader->setReadFilter(new MigrationChunkReadFilter($chunkStart, $chunkEnd));
                $book = $reader->load($taskFile);
                $sheet = $book->getSheetByName($requiredSheet);
                if ($sheet === null) {
                    throw new RuntimeException('No se pudo abrir la hoja ' . $requiredSheet . '.');
                }

                for ($rowNumber = $chunkStart; $rowNumber <= $chunkEnd; $rowNumber++) {
                    $values = $sheet->rangeToArray('A' . $rowNumber . ':' . $lastColumn . $rowNumber, null, true, false)[0] ?? [];
                    if ($rowNumber === 1) {
                        foreach ($values as $index => $value) {
                            $header = normalizedHeader($value);
                            if ($header !== '') {
                                $expectedHeaderIndexes[$header] = $index;
                            }
                        }
                        $missingHeaders = array_values(array_diff(REQUIRED_TASK_COLUMNS, array_keys($expectedHeaderIndexes)));
                        if ($missingHeaders !== []) {
                            $writeIssue([
                                'tipo' => 'encabezados_faltantes',
                                'archivo' => basename($taskFile),
                                'hoja' => $requiredSheet,
                                'fila' => 1,
                                'columnas' => $missingHeaders,
                            ]);
                        }
                        continue;
                    }
                    if (isBlankRow($values)) {
                        continue;
                    }

                    $sheetRows++;
                    $row = [];
                    foreach (REQUIRED_TASK_COLUMNS as $column) {
                        $index = $expectedHeaderIndexes[$column] ?? null;
                        $row[$column] = $index === null ? null : ($values[$index] ?? null);
                    }
                    $rowKey = normalizedValue($row['IdTareaDeTrabajo']);
                    $emitRowIssue = static function (string $code, string $detail) use ($writeIssue, $taskFile, $requiredSheet, $rowNumber, $rowKey): void {
                        $writeIssue([
                            'tipo' => $code,
                            'archivo' => basename($taskFile),
                            'hoja' => $requiredSheet,
                            'fila' => $rowNumber,
                            'id_tarea_origen' => $rowKey !== '' ? $rowKey : null,
                            'detalle' => $detail,
                        ]);
                    };

                    if ($rowKey === '') {
                        $emitRowIssue('clave_origen_vacia', 'IdTareaDeTrabajo está vacío.');
                    } elseif (!validInteger($row['IdTareaDeTrabajo'], false)) {
                        $emitRowIssue('clave_origen_invalida', 'IdTareaDeTrabajo debe ser un entero positivo.');
                    } elseif (isset($seenSourceIds[$rowKey])) {
                        $emitRowIssue('clave_origen_duplicada', 'IdTareaDeTrabajo está repetido en la misma hoja; no se deduplicará automáticamente.');
                    } else {
                        $seenSourceIds[$rowKey] = true;
                    }

                    foreach (['Sitio', 'SubSitio', 'NumeroDeTrabajo'] as $column) {
                        if (!validInteger($row[$column], true)) {
                            $emitRowIssue('clave_proyecto_invalida', $column . ' debe contener un entero no negativo.');
                        }
                    }
                    if (!validInteger($row['IdTipoTarea'], false)) {
                        $emitRowIssue('tipo_tarea_origen_invalido', 'IdTipoTarea debe contener un entero positivo.');
                    }
                    foreach (['IdRecurso', 'IdCoordinador'] as $column) {
                        if (normalizedValue($row[$column]) === '') {
                            $nullAccountReferences[$column]++;
                        }
                    }
                    foreach (['FechaDeInicioPrevista', 'FechaFinalPrevista', 'FechaDeInicioReal', 'FechaFinalReal'] as $column) {
                        if (!validOptionalDate($row[$column])) {
                            $emitRowIssue('fecha_invalida', $column . ' no se reconoce como una fecha válida.');
                        }
                    }

                    foreach (['Tarea', 'Observaciones'] as $column) {
                        $text = normalizedValue($row[$column]);
                        if ($text !== '' && preg_match('//u', $text) !== 1) {
                            $emitRowIssue('texto_no_utf8', $column . ' contiene una secuencia de texto no válida en UTF-8.');
                        }
                    }
                }

                $book->disconnectWorksheets();
                unset($sheet, $book);
                gc_collect_cycles();
                $writeProgress([
                    'estado' => 'procesando',
                    'etapa' => 'tareas',
                    'archivo' => basename($taskFile),
                    'hoja' => $requiredSheet,
                    'fila' => $chunkEnd,
                    'total_filas' => $totalRows,
                ]);
            }

            $taskSummary[$requiredSheet] = [
                'filas_con_datos' => $sheetRows,
                'ids_origen_unicos' => count($seenSourceIds),
                'referencias_cuenta_null' => $nullAccountReferences,
                'incidencias' => $issueCount - $sheetIssuesStart,
                'columnas_excel' => $lastColumnIndex,
            ];
        }
    } catch (Throwable $exception) {
        $fatalErrors[] = $exception->getMessage();
        $writeIssue([
            'tipo' => 'error_fatal_lectura',
            'archivo' => basename($taskFile),
            'detalle' => $exception->getMessage(),
        ]);
    }
}

$importSummary = null;
if (in_array($mode, ['probar', 'confirmar'], true)) {
    if ($blockingIssueCount > 0 || $missingFiles !== [] || $fatalErrors !== []) {
        $writeIssue([
            'tipo' => 'importacion_bloqueada',
            'detalle' => 'La prevalidación detectó incidencias; no se inició la escritura. Revise el log.',
        ]);
    } else {
        try {
            $pdo = Database::connect();
            $importSummary = erpRunImport($pdo, $mode, $excelDir, __DIR__, $runId, $writeIssue, $writeProgress, $destinoEsperado);
            Database::disconnect();
        } catch (Throwable $exception) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
            Database::disconnect();
            $fatalErrors[] = $exception->getMessage();
            $writeIssue(['tipo' => 'error_fatal_importacion', 'detalle' => $exception->getMessage()]);
        }
    }
}

fclose($issuesHandle);
$summary = [
    'ejecucion' => $runId,
    'modo' => $mode,
    'archivos_esperados' => $expectedFiles,
    'archivos_faltantes' => $missingFiles,
    'catalogos' => $catalogSummary,
    'mapeos_candidatos' => $mappingReportSummary,
    'estructura_registros' => $logicalSummary,
    'validacion_tareas' => $taskSummary,
    'resultado_importacion' => $importSummary,
    'incidencias_registradas' => $issueCount,
    'incidencias_bloqueantes' => $blockingIssueCount,
    'advertencias' => $issueCount - $blockingIssueCount,
    'errores_fatales' => $fatalErrors,
    'duracion_segundos' => round(microtime(true) - $startedAt, 2),
    'memoria_pico_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
    'log_detallado' => $issuesPath,
    'escrituras_en_bd' => (($importSummary['estado'] ?? '') === 'confirmada' || !empty($importSummary['contadores_reiniciados'])),
];
file_put_contents($summaryPath, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
$writeProgress([
    'estado' => ($fatalErrors !== [] || $missingFiles !== [] || $blockingIssueCount > 0) ? 'terminado_con_incidencias' : 'terminado',
    'etapa' => 'finalizado',
    'resumen' => $summaryPath,
    'log' => $issuesPath,
    'incidencias' => $issueCount,
]);

echo $mode === 'validar'
    ? 'Validación de archivos terminada; no se modificó la base de datos.' . PHP_EOL
    : 'Proceso de migración terminado en modo ' . $mode . '.' . PHP_EOL;
echo 'Estructura lógica: ' . json_encode($logicalSummary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'Catálogos: ' . json_encode($catalogSummary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'Tareas: ' . json_encode($taskSummary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
if ($importSummary !== null) echo 'Importación: ' . json_encode($importSummary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'Archivos de origen faltantes: ' . count($missingFiles) . PHP_EOL;
echo 'Incidencias registradas: ' . $issueCount . PHP_EOL;
echo 'Advertencias no bloqueantes: ' . ($issueCount - $blockingIssueCount) . PHP_EOL;
echo 'Duración: ' . $summary['duracion_segundos'] . ' s; memoria pico: ' . $summary['memoria_pico_mb'] . ' MB' . PHP_EOL;
echo 'Resumen: ' . $summaryPath . PHP_EOL;
echo 'Detalle: ' . $issuesPath . PHP_EOL;

exit(($fatalErrors !== [] || $missingFiles !== [] || $blockingIssueCount > 0) ? 1 : 0);
