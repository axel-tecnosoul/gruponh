<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/config.php';

if ((int)($_SESSION['user']['id_perfil'] ?? 0) !== 1) {
    http_response_code(403);
    exit('Acceso restringido al perfil administrador.');
}

$baseDir = dirname(__DIR__);
$logDir = $baseDir . DIRECTORY_SEPARATOR . 'logs';
$reportDir = $baseDir . DIRECTORY_SEPARATOR . 'reportes';
if (!is_dir($logDir)) {
    mkdir($logDir, 0775, true);
}
if (!is_dir($reportDir)) {
    mkdir($reportDir, 0775, true);
}

function resultRunIdValid(string $value): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{1,80}$/', $value);
}

function resultReadJson(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function resultEquivalencePath(string $reportDir, array $run): ?string
{
    $runId = (string)$run['run_id'];
    if (!resultRunIdValid($runId)) {
        return null;
    }
    $modo = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$run['modo']);
    $specific = $reportDir . DIRECTORY_SEPARATOR . 'equivalencias_' . $modo . '_' . $runId . '.csv';
    if (is_file($specific)) {
        return $specific;
    }
    $candidates = glob($reportDir . DIRECTORY_SEPARATOR . 'equivalencias_*_' . $runId . '.csv') ?: [];
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function resultClassify(array $run): array
{
    $fatal = $run['errores_fatales'];
    $missing = $run['archivos_faltantes'];
    $importState = $run['estado_importacion'];
    $previewBlockers = (int)($run['preview']['bloqueantes'] ?? 0);
    $incidencias = (int)$run['incidencias'];

    if ($fatal !== []) {
        return ['key' => 'error', 'label' => 'Error fatal', 'badge' => 'badge-danger'];
    }
    if ($missing !== []) {
        return ['key' => 'error', 'label' => 'Archivos faltantes', 'badge' => 'badge-danger'];
    }
    if ($run['modo'] === 'confirmar') {
        if ($importState === 'confirmada') {
            return ['key' => 'confirmada', 'label' => 'Confirmada', 'badge' => 'badge-success'];
        }
        if ($importState === 'rollback_por_bloqueantes') {
            return ['key' => 'bloqueada', 'label' => 'Rollback por bloqueantes', 'badge' => 'badge-danger'];
        }
        if ($importState === null && $incidencias > 0) {
            return ['key' => 'bloqueada', 'label' => 'Bloqueada por prevalidación', 'badge' => 'badge-danger'];
        }
        return ['key' => 'sin_confirmar', 'label' => 'Sin confirmar', 'badge' => 'badge-warning'];
    }
    if ($run['modo'] === 'probar') {
        if ($importState === 'prueba_rollback') {
            return ['key' => 'rollback', 'label' => 'Prueba rollback OK', 'badge' => 'badge-info'];
        }
        if ($importState === 'rollback_por_bloqueantes') {
            return ['key' => 'bloqueada', 'label' => 'Rollback por bloqueantes', 'badge' => 'badge-danger'];
        }
        if ($importState === null && $incidencias > 0) {
            return ['key' => 'bloqueada', 'label' => 'Bloqueada por prevalidación', 'badge' => 'badge-danger'];
        }
        return ['key' => 'sin_probar', 'label' => 'Prueba no realizada', 'badge' => 'badge-warning'];
    }
    if ($run['modo'] === 'previsualizar') {
        if ($run['preview'] === null) {
            return ['key' => 'sin_vista', 'label' => 'Sin vista previa', 'badge' => 'badge-warning'];
        }
        if ($previewBlockers > 0) {
            return ['key' => 'con_bloqueantes', 'label' => 'Vista previa con bloqueantes', 'badge' => 'badge-danger'];
        }
        if ($incidencias > 0) {
            return ['key' => 'con_avisos', 'label' => 'Vista previa con avisos', 'badge' => 'badge-warning'];
        }
        return ['key' => 'ok', 'label' => 'Vista previa OK', 'badge' => 'badge-success'];
    }
    if ($incidencias > 0) {
        return ['key' => 'con_avisos', 'label' => 'Validación con incidencias', 'badge' => 'badge-warning'];
    }
    return ['key' => 'ok', 'label' => 'Validación OK', 'badge' => 'badge-success'];
}

function resultRuns(string $logDir, string $reportDir): array
{
    $runs = [];
    $files = glob($logDir . DIRECTORY_SEPARATOR . 'resumen_*.json') ?: [];
    foreach ($files as $path) {
        $data = resultReadJson($path);
        if ($data === null) {
            continue;
        }
        $runId = (string)($data['ejecucion'] ?? '');
        if ($runId === '') {
            $runId = substr(basename($path, '.json'), strlen('resumen_'));
        }
        if (!resultRunIdValid($runId)) {
            continue;
        }
        $preview = is_array($data['resultado_previsualizacion'] ?? null) ? $data['resultado_previsualizacion'] : null;
        $import = is_array($data['resultado_importacion'] ?? null) ? $data['resultado_importacion'] : null;
        $equivalencePath = resultEquivalencePath($reportDir, ['run_id' => $runId, 'modo' => (string)($data['modo'] ?? '')]);
        $sqlitePath = $reportDir . DIRECTORY_SEPARATOR . 'previsualizacion_' . $runId . '.sqlite';
        $logPath = $logDir . DIRECTORY_SEPARATOR . 'validacion_' . $runId . '.jsonl';
        $run = [
            'run_id' => $runId,
            'modo' => (string)($data['modo'] ?? 'desconocido'),
            'mtime' => (int)@filemtime($path),
            'duracion_segundos' => $data['duracion_segundos'] ?? null,
            'memoria_pico_mb' => $data['memoria_pico_mb'] ?? null,
            'incidencias' => (int)($data['incidencias_registradas'] ?? 0),
            'errores_fatales' => is_array($data['errores_fatales'] ?? null) ? array_values(array_map('strval', $data['errores_fatales'])) : [],
            'archivos_faltantes' => is_array($data['archivos_faltantes'] ?? null) ? array_values($data['archivos_faltantes']) : [],
            'escrituras_en_bd' => !empty($data['escrituras_en_bd']),
            'resultado_importacion' => $import,
            'resultado_previsualizacion' => $preview,
            'estado_importacion' => is_string($import['estado'] ?? null) ? $import['estado'] : null,
            'tablas' => is_array($import['tablas'] ?? null) ? $import['tablas'] : null,
            'nulls' => is_array($import['nulls_por_tabla_campo'] ?? null)
                ? $import['nulls_por_tabla_campo']
                : (is_array($preview['nulls_por_tabla_campo'] ?? null) ? $preview['nulls_por_tabla_campo'] : null),
            'preview' => $preview,
            'resumen_path' => $path,
            'log_path' => is_file($logPath) ? $logPath : null,
            'equivalence_path' => $equivalencePath,
            'sqlite_path' => is_file($sqlitePath) ? $sqlitePath : null,
        ];
        $run['status'] = resultClassify($run);
        $runs[] = $run;
    }
    usort($runs, static function (array $a, array $b): int {
        return [$b['mtime'], $b['run_id']] <=> [$a['mtime'], $a['run_id']];
    });
    return $runs;
}

function resultReadIssues(string $path, int $limit = 250): array
{
    $summary = ['total' => 0, 'tipos' => [], 'items' => []];
    if (!is_file($path)) {
        return $summary;
    }
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return $summary;
    }
    while (($line = fgets($handle)) !== false) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $issue = json_decode($line, true);
        if (!is_array($issue)) {
            continue;
        }
        $summary['total']++;
        $tipo = (string)($issue['tipo'] ?? 'sin_tipo');
        $summary['tipos'][$tipo] = ($summary['tipos'][$tipo] ?? 0) + 1;
        if (count($summary['items']) < $limit) {
            $summary['items'][] = [
                'tipo' => $tipo,
                'archivo' => (string)($issue['archivo'] ?? ''),
                'hoja' => (string)($issue['hoja'] ?? ''),
                'fila' => $issue['fila'] ?? null,
                'clave' => (string)($issue['clave_origen'] ?? ''),
                'detalle' => (string)($issue['detalle'] ?? ''),
            ];
        }
    }
    fclose($handle);
    arsort($summary['tipos']);
    return $summary;
}

$runs = resultRuns($logDir, $reportDir);
$runsById = [];
foreach ($runs as $run) {
    $runsById[$run['run_id']] = $run;
}

if (isset($_GET['descargar'])) {
    $runId = (string)($_GET['run'] ?? '');
    $tipo = (string)$_GET['descargar'];
    if (!resultRunIdValid($runId) || !isset($runsById[$runId])) {
        http_response_code(404);
        exit('Ejecución no encontrada.');
    }
    $run = $runsById[$runId];
    $download = null;
    if ($tipo === 'log') {
        $download = $run['log_path'] !== null
            ? [$run['log_path'], 'validacion_' . $runId . '.jsonl', 'application/x-ndjson; charset=utf-8']
            : null;
    } elseif ($tipo === 'resumen') {
        $download = [$run['resumen_path'], 'resumen_' . $runId . '.json', 'application/json; charset=utf-8'];
    } elseif ($tipo === 'equivalencias') {
        $download = $run['equivalence_path'] !== null
            ? [$run['equivalence_path'], 'equivalencias_' . $runId . '.csv', 'text/csv; charset=utf-8']
            : null;
    }
    if ($download === null || !is_file($download[0])) {
        http_response_code(404);
        exit('Archivo no encontrado.');
    }
    header('Content-Type: ' . $download[2]);
    header('Content-Disposition: attachment; filename="' . basename($download[1]) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($download[0]);
    exit;
}

$selectedRunId = (string)($_GET['run'] ?? '');
$selectedRun = null;
$detailError = '';
if ($selectedRunId !== '') {
    if (!resultRunIdValid($selectedRunId)) {
        $detailError = 'Identificador de ejecución inválido.';
    } elseif (!isset($runsById[$selectedRunId])) {
        $detailError = 'No se encontró el resumen de la ejecución solicitada.';
    } else {
        $selectedRun = $runsById[$selectedRunId];
        $selectedRun['issues'] = $selectedRun['log_path'] !== null
            ? resultReadIssues($selectedRun['log_path'])
            : ['total' => 0, 'tipos' => [], 'items' => []];
    }
}

$previewPointer = resultReadJson($reportDir . DIRECTORY_SEPARATOR . 'previsualizacion_actual.json');
$currentPreviewRun = is_array($previewPointer) ? (string)($previewPointer['run_id'] ?? '') : '';
$entityLabels = [
    'sitios' => 'Sitios',
    'proyectos' => 'Proyectos',
    'presupuestos' => 'Presupuestos',
    'tareas' => 'Tareas',
];
$entityOrder = ['sitios', 'proyectos', 'presupuestos', 'tareas'];

function resultFormatValue(mixed $value): string
{
    if ($value === null) {
        return '—';
    }
    if (is_bool($value)) {
        return $value ? 'Sí' : 'No';
    }
    if (is_array($value)) {
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return (string)$value;
}

function resultFormatDate(int $timestamp): string
{
    return $timestamp > 0 ? date('d/m/Y H:i:s', $timestamp) : '—';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Migración ERP - Resultados</title>
  <link rel="stylesheet" href="/assets/css/bootstrap.css">
  <link rel="stylesheet" href="/assets/css/fontawesome.css">
  <link rel="stylesheet" href="/assets/css/datatables.css">
  <link rel="stylesheet" href="/assets/css/style.css">
  <link rel="stylesheet" href="/assets/css/estilos.css">
  <style>
    body{background:#f4f6f9;color:#222}
    .results-wrap{max-width:1500px;margin:1.5rem auto;padding:0 1rem}
    .results-card{background:#fff;border-radius:8px;box-shadow:0 1px 6px rgba(0,0,0,.08);padding:1.25rem;margin-bottom:1rem}
    .results-head{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}
    .results-head h1{font-size:1.35rem;margin:0}
    .results-meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.75rem;margin:.75rem 0}
    .results-meta div{background:#f8f9fa;border:1px solid #dee2e6;border-radius:6px;padding:.55rem .75rem;font-size:.9rem}
    .results-meta strong{display:block;color:#555;font-size:.78rem;text-transform:uppercase;letter-spacing:.03em}
    .results-table{width:100%!important;font-size:.88rem}
    .actions-cell{white-space:nowrap}
    .actions-cell a{margin-right:.35rem}
    .detail-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1rem}
    .detail-table{width:100%;border-collapse:collapse;font-size:.85rem}
    .detail-table th,.detail-table td{border:1px solid #dee2e6;padding:.35rem .45rem;text-align:left;vertical-align:top;word-break:break-word}
    .detail-table th{background:#f8f9fa}
    .detalle-avisos{margin:.75rem 0;padding:.75rem .9rem;background:#fff3cd;border:1px solid #ffeeba;border-radius:6px}
    .detalle-error{margin:.75rem 0;padding:.75rem .9rem;background:#f8d7da;border:1px solid #f5c2c7;color:#842029;border-radius:6px}
    .json-pre{white-space:pre-wrap;max-height:22rem;overflow:auto;background:#f4f4f4;padding:.75rem;border-radius:6px;font-size:.82rem;margin:.5rem 0 0}
    .small-muted{font-size:.82rem;color:#666}
  </style>
</head>
<body>
  <div class="results-wrap">
    <?php if ($selectedRun === null): ?>
      <div class="results-card">
        <div class="results-head">
          <h1>Migración ERP — Resultados</h1>
          <div>
            <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_web.php" title="Volver a migración"><i class="fa fa-arrow-left"></i></a>
            <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_previsualizacion.php" title="Abrir vista previa"><i class="fa fa-table"></i></a>
          </div>
        </div>
        <p class="small-muted mb-0 mt-2">Historial de ejecuciones de validación, vista previa, prueba con rollback y confirmación, incluidas las lanzadas por terminal.</p>
      </div>

      <?php if ($detailError !== ''): ?><div class="detalle-error"><?=htmlspecialchars($detailError, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>

      <div class="results-card">
        <?php if ($runs === []): ?>
          <p class="mb-0 text-muted">Todavía no hay ejecuciones registradas.</p>
        <?php else: ?>
          <table id="tablaResultados" class="display results-table">
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Ejecución</th>
                <th>Modo</th>
                <th>Estado</th>
                <th>Duración</th>
                <th>Incidencias</th>
                <th>Escrituras BD</th>
                <th>Acciones</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($runs as $run): ?>
                <tr>
                  <td><?=htmlspecialchars(resultFormatDate((int)$run['mtime']), ENT_QUOTES, 'UTF-8')?></td>
                  <td><code><?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?></code></td>
                  <td><?=htmlspecialchars($run['modo'], ENT_QUOTES, 'UTF-8')?></td>
                  <td><span class="badge <?=htmlspecialchars($run['status']['badge'], ENT_QUOTES, 'UTF-8')?>"><?=htmlspecialchars($run['status']['label'], ENT_QUOTES, 'UTF-8')?></span></td>
                  <td><?=htmlspecialchars($run['duracion_segundos'] !== null ? $run['duracion_segundos'] . ' s' : '—', ENT_QUOTES, 'UTF-8')?></td>
                  <td><?=htmlspecialchars((string)$run['incidencias'], ENT_QUOTES, 'UTF-8')?></td>
                  <td><?=$run['escrituras_en_bd'] ? 'Sí' : 'No'?></td>
                  <td class="actions-cell">
                    <a class="btn btn-sm btn-outline-secondary" href="?run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Ver detalle" aria-label="Ver detalle"><i class="fa fa-eye"></i></a>
                    <?php if ($run['log_path'] !== null): ?>
                      <a class="btn btn-sm btn-outline-secondary" href="?descargar=log&run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Descargar log" aria-label="Descargar log"><i class="fa fa-file-text-o"></i></a>
                    <?php endif; ?>
                    <?php if ($run['equivalence_path'] !== null): ?>
                      <a class="btn btn-sm btn-outline-secondary" href="?descargar=equivalencias&run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Descargar equivalencias CSV" aria-label="Descargar equivalencias CSV"><i class="fa fa-file-excel-o"></i></a>
                    <?php endif; ?>
                    <a class="btn btn-sm btn-outline-secondary" href="?descargar=resumen&run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Descargar resumen JSON" aria-label="Descargar resumen JSON"><i class="fa fa-download"></i></a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <?php
        $run = $selectedRun;
        $import = $run['resultado_importacion'];
        $preview = $run['resultado_previsualizacion'];
      ?>
      <div class="results-card">
        <div class="results-head">
          <h1>Ejecución <code><?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?></code></h1>
          <div>
            <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_resultados.php" title="Volver al historial"><i class="fa fa-history"></i></a>
            <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_web.php" title="Ir a migración"><i class="fa fa-arrow-left"></i></a>
            <?php if ($run['run_id'] === $currentPreviewRun): ?>
              <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_previsualizacion.php" title="Abrir vista previa actual"><i class="fa fa-table"></i></a>
            <?php endif; ?>
            <span class="badge <?=htmlspecialchars($run['status']['badge'], ENT_QUOTES, 'UTF-8')?> ml-1"><?=htmlspecialchars($run['status']['label'], ENT_QUOTES, 'UTF-8')?></span>
          </div>
        </div>
        <div class="results-meta">
          <div><strong>Fecha</strong><?=htmlspecialchars(resultFormatDate((int)$run['mtime']), ENT_QUOTES, 'UTF-8')?></div>
          <div><strong>Modo</strong><?=htmlspecialchars($run['modo'], ENT_QUOTES, 'UTF-8')?></div>
          <div><strong>Duración</strong><?=htmlspecialchars($run['duracion_segundos'] !== null ? $run['duracion_segundos'] . ' s' : '—', ENT_QUOTES, 'UTF-8')?></div>
          <div><strong>Memoria pico</strong><?=htmlspecialchars($run['memoria_pico_mb'] !== null ? $run['memoria_pico_mb'] . ' MB' : '—', ENT_QUOTES, 'UTF-8')?></div>
          <div><strong>Incidencias</strong><?=htmlspecialchars((string)$run['incidencias'], ENT_QUOTES, 'UTF-8')?></div>
          <div><strong>Escrituras en BD</strong><?=$run['escrituras_en_bd'] ? 'Sí' : 'No'?></div>
          <div><strong>Estado importación</strong><?=htmlspecialchars(resultFormatValue($run['estado_importacion']), ENT_QUOTES, 'UTF-8')?></div>
        </div>
        <div>
          <?php if ($run['log_path'] !== null): ?>
            <a class="btn btn-sm btn-outline-secondary" href="?descargar=log&run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Descargar log"><i class="fa fa-file-text-o"></i></a>
          <?php endif; ?>
          <?php if ($run['equivalence_path'] !== null): ?>
            <a class="btn btn-sm btn-outline-secondary" href="?descargar=equivalencias&run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Descargar equivalencias CSV"><i class="fa fa-file-excel-o"></i></a>
          <?php endif; ?>
          <a class="btn btn-sm btn-outline-secondary" href="?descargar=resumen&run=<?=htmlspecialchars($run['run_id'], ENT_QUOTES, 'UTF-8')?>" title="Descargar resumen JSON"><i class="fa fa-download"></i></a>
        </div>
      </div>

      <?php if ($run['errores_fatales'] !== []): ?>
        <div class="results-card">
          <h2 class="h5">Errores fatales</h2>
          <div class="detalle-error">
            <ul class="mb-0">
              <?php foreach ($run['errores_fatales'] as $fatal): ?>
                <li><?=htmlspecialchars($fatal, ENT_QUOTES, 'UTF-8')?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </div>
      <?php endif; ?>

      <?php if ($run['archivos_faltantes'] !== []): ?>
        <div class="results-card">
          <h2 class="h5">Archivos de origen faltantes</h2>
          <div class="detalle-avisos"><?=htmlspecialchars(implode(', ', $run['archivos_faltantes']), ENT_QUOTES, 'UTF-8')?></div>
        </div>
      <?php endif; ?>

      <?php if (is_array($run['tablas']) && $run['tablas'] !== []): ?>
        <?php
          $hasDeleted = false;
          $hasReused = false;
          foreach ($run['tablas'] as $statsCheck) {
            if (!is_array($statsCheck)) continue;
            if (array_key_exists('eliminados', $statsCheck)) $hasDeleted = true;
            if ((int)($statsCheck['reutilizados'] ?? 0) > 0) $hasReused = true;
          }
        ?>
        <div class="results-card">
          <h2 class="h5">Resumen por tabla</h2>
          <?php if ($run['modo'] === 'probar' || $run['estado_importacion'] === 'rollback_por_bloqueantes'): ?>
            <p class="small-muted">Los totales corresponden a la transacción de prueba, revertida con ROLLBACK.</p>
          <?php endif; ?>
          <div class="table-responsive">
            <table class="detail-table">
              <thead>
                <tr>
                  <th>Tabla</th>
                  <?php if ($hasDeleted): ?><th>Eliminados</th><?php endif; ?>
                  <th>Insertados</th>
                  <?php if ($hasReused): ?><th>Reutilizados</th><?php endif; ?>
                  <th>Total</th>
                </tr>
              </thead>
              <tbody>
                <?php
                  $tableKeys = array_values(array_unique(array_merge($entityOrder, array_keys($run['tablas']))));
                  foreach ($tableKeys as $entity):
                    if (!is_array($run['tablas'][$entity] ?? null)) continue;
                    $stats = $run['tablas'][$entity];
                    $inserted = (int)($stats['insertados'] ?? 0);
                    $reused = (int)($stats['reutilizados'] ?? 0);
                    $deleted = array_key_exists('eliminados', $stats) ? (int)$stats['eliminados'] : null;
                ?>
                  <tr>
                    <td><?=htmlspecialchars($entityLabels[$entity] ?? $entity, ENT_QUOTES, 'UTF-8')?></td>
                    <?php if ($hasDeleted): ?><td><?=htmlspecialchars((string)($deleted ?? 0), ENT_QUOTES, 'UTF-8')?></td><?php endif; ?>
                    <td><?=htmlspecialchars((string)$inserted, ENT_QUOTES, 'UTF-8')?></td>
                    <?php if ($hasReused): ?><td><?=htmlspecialchars((string)$reused, ENT_QUOTES, 'UTF-8')?></td><?php endif; ?>
                    <td><?=htmlspecialchars((string)($inserted + $reused), ENT_QUOTES, 'UTF-8')?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>

      <?php if (is_array($preview['registros'] ?? null)): ?>
        <div class="results-card">
          <h2 class="h5">Resumen de vista previa</h2>
          <div class="results-meta">
            <div><strong>Bloqueantes</strong><?=htmlspecialchars((string)($preview['bloqueantes'] ?? 0), ENT_QUOTES, 'UTF-8')?></div>
            <div><strong>Incidencias</strong><?=htmlspecialchars((string)($preview['incidencias'] ?? 0), ENT_QUOTES, 'UTF-8')?></div>
            <div><strong>Archivo SQLite</strong><?=htmlspecialchars(isset($preview['sqlite']) ? basename((string)$preview['sqlite']) : '—', ENT_QUOTES, 'UTF-8')?></div>
            <div><strong>Duración</strong><?=htmlspecialchars(isset($preview['duracion_segundos']) ? $preview['duracion_segundos'] . ' s' : '—', ENT_QUOTES, 'UTF-8')?></div>
          </div>
          <div class="table-responsive">
            <table class="detail-table">
              <thead>
                <tr><th>Tabla</th><th>Total</th><th>Nuevos</th><th>Ya existen</th><th>Con error</th></tr>
              </thead>
              <tbody>
                <?php
                  $previewEntities = array_values(array_unique(array_merge($entityOrder, array_keys($preview['registros']))));
                  foreach ($previewEntities as $entity):
                    if (!is_array($preview['registros'][$entity] ?? null)) continue;
                    $counts = $preview['registros'][$entity];
                ?>
                  <tr>
                    <td><?=htmlspecialchars($entityLabels[$entity] ?? $entity, ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars((string)($counts['total'] ?? 0), ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars((string)($counts['nuevo'] ?? 0), ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars((string)($counts['existente'] ?? 0), ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars((string)($counts['error'] ?? 0), ENT_QUOTES, 'UTF-8')?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>

      <?php if (is_array($run['nulls']) && $run['nulls'] !== []): ?>
        <div class="results-card">
          <h2 class="h5">Campos con valores NULL</h2>
          <div class="table-responsive">
            <table class="detail-table">
              <thead><tr><th>Tabla</th><th>Campo</th><th>Cantidad</th></tr></thead>
              <tbody>
                <?php foreach ($run['nulls'] as $entity => $fields): ?>
                  <?php if (!is_array($fields)) continue; ?>
                  <?php foreach ($fields as $field => $count): ?>
                    <tr>
                      <td><?=htmlspecialchars($entityLabels[$entity] ?? (string)$entity, ENT_QUOTES, 'UTF-8')?></td>
                      <td><code><?=htmlspecialchars((string)$field, ENT_QUOTES, 'UTF-8')?></code></td>
                      <td><?=htmlspecialchars((string)$count, ENT_QUOTES, 'UTF-8')?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>

      <div class="results-card">
        <h2 class="h5">Incidencias de la ejecución</h2>
        <?php $issues = $run['issues']; ?>
        <p class="small-muted mb-2">Total leído del log: <?=htmlspecialchars((string)$issues['total'], ENT_QUOTES, 'UTF-8')?>.</p>
        <?php if ($issues['tipos'] !== []): ?>
          <div class="table-responsive">
            <table class="detail-table">
              <thead><tr><th>Tipo</th><th>Cantidad</th></tr></thead>
              <tbody>
                <?php foreach ($issues['tipos'] as $tipo => $count): ?>
                  <tr>
                    <td><code><?=htmlspecialchars((string)$tipo, ENT_QUOTES, 'UTF-8')?></code></td>
                    <td><?=htmlspecialchars((string)$count, ENT_QUOTES, 'UTF-8')?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-muted mb-2">No se registraron incidencias.</p>
        <?php endif; ?>

        <?php if ($issues['items'] !== []): ?>
          <h3 class="h6 mt-3">Primeras <?=count($issues['items'])?> incidencias <?php if ($issues['total'] > count($issues['items'])): ?><span class="small-muted">(descargue el log para ver el resto)</span><?php endif; ?></h3>
          <div class="table-responsive">
            <table class="detail-table">
              <thead>
                <tr><th>Tipo</th><th>Archivo</th><th>Hoja</th><th>Fila</th><th>Clave origen</th><th>Detalle</th></tr>
              </thead>
              <tbody>
                <?php foreach ($issues['items'] as $issue): ?>
                  <tr>
                    <td><code><?=htmlspecialchars($issue['tipo'], ENT_QUOTES, 'UTF-8')?></code></td>
                    <td><?=htmlspecialchars($issue['archivo'], ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars($issue['hoja'], ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars(resultFormatValue($issue['fila']), ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars($issue['clave'], ENT_QUOTES, 'UTF-8')?></td>
                    <td><?=htmlspecialchars($issue['detalle'], ENT_QUOTES, 'UTF-8')?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($selectedRun === null && $runs !== []): ?>
  <script src="/assets/js/jquery-3.2.1.min.js"></script>
  <script src="/assets/js/datatable/datatables/jquery.dataTables.min.js"></script>
  <script src="/assets/js/datatable/datatable-extension/dataTables.bootstrap4.min.js"></script>
  <script>
    $(document).ready(function () {
      $('#tablaResultados').DataTable({
        order: [],
        pageLength: 10,
        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
        autoWidth: false,
        language: {
          decimal: '',
          emptyTable: 'No hay información',
          info: 'Mostrando _START_ a _END_ de _TOTAL_ Registros',
          infoEmpty: 'Mostrando 0 a 0 de 0 Registros',
          infoFiltered: '(Filtrado de _MAX_ total registros)',
          infoPostFix: '',
          thousands: ',',
          lengthMenu: 'Mostrar _MENU_ Registros',
          loadingRecords: 'Cargando...',
          processing: 'Procesando...',
          search: 'Buscar:',
          zeroRecords: 'No hay resultados',
          paginate: {first: 'Primero', last: 'Ultimo', next: 'Siguiente', previous: 'Anterior'}
        }
      });
    });
  </script>
  <?php endif; ?>
</body>
</html>
