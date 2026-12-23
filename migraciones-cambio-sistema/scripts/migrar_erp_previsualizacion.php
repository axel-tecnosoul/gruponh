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
if (empty($_SESSION['csrf_migracion_erp'])) {
    $_SESSION['csrf_migracion_erp'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_migracion_erp'];

$entityLabels = [
    'sitios' => 'Sitios',
    'proyectos' => 'Proyectos',
    'presupuestos' => 'Presupuestos',
    'tareas' => 'Tareas',
];
$entityOrder = ['sitios', 'proyectos', 'presupuestos', 'tareas'];
$tableColumns = [
    'sitios' => ['id_empresa', 'id_sitio_superior', 'nombre', 'direccion', 'latitud', 'longitud', 'observaciones', 'id_pais', 'id_provincia', 'id_localidad', 'id_tipo_estructura', 'altura', 'ancho_cara', 'peso_estructura', 'id_tipo_montaje', 'paso', 'beta', 'rugosidad', 'id_cuenta_duenio', 'nro_subsitio', 'nro_sitio', 'directorio', 'id_cliente_historico'],
    'proyectos' => ['id_sitio', 'nro', 'nombre', 'descripcion', 'observaciones', 'solicitante', 'fecha_pedido', 'fecha_entrega', 'id_tipo_proyecto', 'id_estado_proyecto', 'id_usuario', 'usuario_origen', 'informacion_entrada', 'facturado', 'id_gerente', 'id_linea_negocio', 'anulado', 'id_cliente', 'tags', 'fecha_alta_o_edicion', 'monto_presupuestado', 'monto_presupuestado_uss', 'monto_facturado', 'monto_facturado_uss', 'id_cliente_historico', 'directorio'],
    'presupuestos' => ['nro', 'id_empresa', 'nro_revision', 'fecha', 'id_cuenta', 'solicitante', 'referencia', 'descripcion', 'id_moneda', 'monto', 'adjudicado', 'observaciones', 'certificacion', 'forma_pago', 'plazo_entrega_dias', 'validez_oferta_dias', 'id_usuario', 'anulado', 'es_marco', 'id_linea_negocio', 'fecha_hora_alta', 'comentarios_revision', 'fecha_hora_revision', 'emisor_origen', 'cliente_origen'],
    'tareas' => ['id_proyecto', 'estructura', 'id_sector', 'id_tipo_tarea', 'id_recurso', 'observaciones', 'id_coordinador', 'fecha_inicio_estimada', 'fecha_fin_estimada', 'fecha_inicio_real', 'fecha_fin_real', 'anulado', 'id_tarea_origen', 'id_empresa_origen', 'tarea_origen'],
];

function previewValidRunId(string $value): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{1,80}$/', $value);
}

function previewPointer(string $reportDir): ?array
{
    $path = $reportDir . DIRECTORY_SEPARATOR . 'previsualizacion_actual.json';
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string)file_get_contents($path), true);
    if (!is_array($data) || !previewValidRunId((string)($data['run_id'] ?? ''))) {
        return null;
    }
    $sqlite = basename((string)($data['sqlite'] ?? ''));
    if ($sqlite === '' || !is_file($reportDir . DIRECTORY_SEPARATOR . $sqlite)) {
        return null;
    }
    $data['sqlite'] = $sqlite;
    return $data;
}

function previewSqlitePath(string $reportDir, string $runId, ?array $pointer): ?string
{
    if (!previewValidRunId($runId)) {
        return null;
    }
    $candidate = $reportDir . DIRECTORY_SEPARATOR . 'previsualizacion_' . $runId . '.sqlite';
    if (is_file($candidate)) {
        return $candidate;
    }
    if ($pointer !== null && (string)($pointer['run_id'] ?? '') === $runId) {
        $candidate = $reportDir . DIRECTORY_SEPARATOR . basename((string)($pointer['sqlite'] ?? ''));
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function previewJson(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (isset($_GET['api'])) {
    $pointer = previewPointer($reportDir);
    $runId = (string)($_GET['run'] ?? ($pointer['run_id'] ?? ''));
    $sqlitePath = previewSqlitePath($reportDir, $runId, $pointer);
    if ($sqlitePath === null) {
        previewJson(['error' => 'Vista previa no encontrada.'], 404);
    }
    try {
        $previewDb = new PDO('sqlite:' . $sqlitePath);
        $previewDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $previewDb->exec('PRAGMA query_only = ON');

        if (isset($_GET['detalle'])) {
            $id = (int)$_GET['detalle'];
            $stmt = $previewDb->prepare('SELECT id, entidad, tabla_destino, archivo, hoja, fila_origen, fila_origen_fin, clave_origen, estado, accion, id_destino, empresa_id, empresa, valores_json, origen_json, avisos_json FROM registros WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                previewJson(['error' => 'Registro no encontrado.'], 404);
            }
            $row['id'] = (int)$row['id'];
            $row['fila_origen'] = $row['fila_origen'] !== null ? (int)$row['fila_origen'] : null;
            $row['fila_origen_fin'] = $row['fila_origen_fin'] !== null ? (int)$row['fila_origen_fin'] : null;
            $row['id_destino'] = $row['id_destino'] !== null ? (int)$row['id_destino'] : null;
            $row['empresa_id'] = $row['empresa_id'] !== null ? (int)$row['empresa_id'] : null;
            $row['valores'] = json_decode((string)$row['valores_json'], true) ?: [];
            $row['origen'] = json_decode((string)$row['origen_json'], true) ?: [];
            $row['avisos'] = json_decode((string)$row['avisos_json'], true) ?: [];
            unset($row['valores_json'], $row['origen_json'], $row['avisos_json']);
            previewJson(['registro' => $row]);
        }

        $entidad = (string)($_GET['entidad'] ?? 'sitios');
        if (!isset($tableColumns[$entidad])) {
            $entidad = 'sitios';
        }
        $draw = (int)($_GET['draw'] ?? 1);
        $start = max(0, (int)($_GET['start'] ?? 0));
        $length = (int)($_GET['length'] ?? 25);
        if ($length < 1 || $length > 200) {
            $length = 25;
        }
        $search = trim((string)($_GET['search']['value'] ?? ($_GET['buscar'] ?? '')));
        $hoja = (string)($_GET['hoja'] ?? '');
        $estado = (string)($_GET['estado'] ?? '');
        $empresa = (string)($_GET['empresa'] ?? '');

        $where = ['entidad = ?'];
        $params = [$entidad];
        if (in_array($hoja, ['NHC', 'NHNET'], true)) {
            $where[] = 'hoja = ?';
            $params[] = $hoja;
        }
        if (in_array($estado, ['nuevo', 'existente', 'error'], true)) {
            $where[] = 'estado = ?';
            $params[] = $estado;
        }
        if (in_array($empresa, ['1', '2'], true)) {
            $where[] = 'empresa_id = ?';
            $params[] = (int)$empresa;
        }
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search, 'UTF-8'));
            $where[] = "busqueda LIKE ? ESCAPE '\\'";
            $params[] = '%' . $escaped . '%';
        }
        $whereSql = implode(' AND ', $where);

        $countTotal = $previewDb->prepare('SELECT COUNT(*) FROM registros WHERE entidad = ?');
        $countTotal->execute([$entidad]);
        $recordsTotal = (int)$countTotal->fetchColumn();

        $countFiltered = $previewDb->prepare("SELECT COUNT(*) FROM registros WHERE $whereSql");
        $countFiltered->execute($params);
        $recordsFiltered = (int)$countFiltered->fetchColumn();

        $sql = "SELECT id, tabla_destino, archivo, hoja, fila_origen, fila_origen_fin, clave_origen, estado, accion, id_destino, empresa_id, empresa, valores_json, avisos_json
                FROM registros WHERE $whereSql ORDER BY id LIMIT ? OFFSET ?";
        $stmt = $previewDb->prepare($sql);
        $position = 1;
        foreach ($params as $param) {
            $stmt->bindValue($position++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue($position++, $length, PDO::PARAM_INT);
        $stmt->bindValue($position++, $start, PDO::PARAM_INT);
        $stmt->execute();

        $data = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $valores = json_decode((string)$row['valores_json'], true);
            $avisos = json_decode((string)$row['avisos_json'], true);
            $data[] = [
                'id' => (int)$row['id'],
                'tabla_destino' => $row['tabla_destino'],
                'archivo' => $row['archivo'],
                'hoja' => $row['hoja'],
                'fila_origen' => $row['fila_origen'] !== null ? (int)$row['fila_origen'] : null,
                'fila_origen_fin' => $row['fila_origen_fin'] !== null ? (int)$row['fila_origen_fin'] : null,
                'clave_origen' => $row['clave_origen'],
                'estado' => $row['estado'],
                'accion' => $row['accion'],
                'id_destino' => $row['id_destino'] !== null ? (int)$row['id_destino'] : null,
                'empresa_id' => $row['empresa_id'] !== null ? (int)$row['empresa_id'] : null,
                'empresa' => $row['empresa'],
                'valores' => is_array($valores) ? $valores : [],
                'avisos' => is_array($avisos) ? $avisos : [],
                'avisos_count' => is_array($avisos) ? count($avisos) : 0,
            ];
        }
        previewJson([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    } catch (Throwable $exception) {
        previewJson(['error' => $exception->getMessage()], 500);
    }
}

if (isset($_GET['estado'])) {
    header('Content-Type: application/json; charset=utf-8');
    $requestedJob = (string)($_GET['job'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $requestedJob)
        || !hash_equals((string)($_SESSION['migracion_erp_preview_job'] ?? ''), $requestedJob)) {
        http_response_code(403);
        echo json_encode(['error' => 'Ejecución no autorizada']);
        exit;
    }
    $outputPath = $logDir . DIRECTORY_SEPARATOR . 'consola_' . $requestedJob . '.txt';
    $text = is_file($outputPath) ? (string)file_get_contents($outputPath) : '';
    $progressPath = $logDir . DIRECTORY_SEPARATOR . 'estado_' . $requestedJob . '.json';
    $progress = is_file($progressPath) ? json_decode((string)file_get_contents($progressPath), true) : null;
    $finished = is_array($progress) && str_starts_with((string)($progress['estado'] ?? ''), 'terminado');
    echo json_encode(['finalizado' => $finished, 'salida' => $text, 'progreso' => $progress], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$error = '';
$jobId = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'generar') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Token CSRF inválido.');
    }
    $jobId = bin2hex(random_bytes(16));
    $salida = $logDir . DIRECTORY_SEPARATOR . 'consola_' . $jobId . '.txt';
    $archivoConfiguracionPhp = php_ini_loaded_file();
    $phpCli = is_string($archivoConfiguracionPhp) ? dirname($archivoConfiguracionPhp) . DIRECTORY_SEPARATOR . 'php.exe' : '';
    $script = __DIR__ . DIRECTORY_SEPARATOR . 'migrar_erp.php';
    $quote = static fn(string $value): string => '"' . str_replace('"', '\\"', $value) . '"';
    $command = 'cmd /c start "" /B ' . $quote($phpCli)
        . ' -d extension=zip ' . $quote($script) . ' --previsualizar --job=' . $jobId
        . ' > ' . $quote($salida) . ' 2>&1';
    try {
        if ($phpCli === '' || !is_file($phpCli)) {
            throw new RuntimeException('No se encontró php.exe junto al archivo php.ini de la instalación.');
        }
        $proceso = popen($command, 'r');
        if ($proceso === false) {
            throw new RuntimeException('No se pudo abrir el proceso de vista previa.');
        }
        $resultado = pclose($proceso);
        if ($resultado !== 0) {
            throw new RuntimeException('El comando de inicio terminó con código ' . $resultado . '.');
        }
        $_SESSION['migracion_erp_preview_job'] = $jobId;
    } catch (Throwable $exception) {
        $error = 'No se pudo iniciar la vista previa: ' . $exception->getMessage();
        $jobId = '';
    }
}

$pointer = previewPointer($reportDir);
$runId = $pointer['run_id'] ?? '';
$currentEntity = (string)($_GET['entidad'] ?? 'sitios');
if (!isset($tableColumns[$currentEntity])) {
    $currentEntity = 'sitios';
}
$registros = is_array($pointer['registros'] ?? null) ? $pointer['registros'] : [];
$columnsForJs = array_map(static fn(string $column): array => ['key' => $column, 'data' => 'valores.' . $column], $tableColumns[$currentEntity]);
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Migración ERP - Vista previa destino</title>
  <link rel="stylesheet" href="/assets/css/bootstrap.css">
  <link rel="stylesheet" href="/assets/css/fontawesome.css">
  <link rel="stylesheet" href="/assets/css/datatables.css">
  <link rel="stylesheet" href="/assets/css/style.css">
  <link rel="stylesheet" href="/assets/css/estilos.css">
  <style>
    body{background:#f4f6f9;color:#222}
    .preview-wrap{max-width:1700px;margin:1.5rem auto;padding:0 1rem}
    .preview-card{background:#fff;border-radius:8px;box-shadow:0 1px 6px rgba(0,0,0,.08);padding:1.25rem;margin-bottom:1rem}
    .preview-head{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}
    .preview-head h1{font-size:1.35rem;margin:0}
    .preview-tabs{display:flex;gap:.35rem;flex-wrap:wrap;margin-bottom:1rem}
    .preview-tabs a{border:1px solid #ced4da;border-radius:6px;padding:.45rem .8rem;color:#333;text-decoration:none;background:#fff}
    .preview-tabs a.active{background:#0d6efd;border-color:#0d6efd;color:#fff}
    .preview-tabs .badge{margin-left:.35rem}
    .preview-filtros{display:flex;gap:1rem;flex-wrap:wrap;align-items:flex-end;margin-bottom:.75rem}
    .preview-filtros label{display:flex;flex-direction:column;font-size:.82rem;color:#555;margin:0;gap:.2rem}
    .preview-filtros select{min-width:150px}
    .valor-celda{display:inline-block;max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:middle}
    .col-chica{max-width:170px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    #tablaPrevia{font-size:.86rem;width:100%!important}
    #tablaPrevia th{white-space:nowrap}
    .btn-detalle{padding:.2rem .45rem;line-height:1}
    .aviso-consola{white-space:pre-wrap;background:#f4f4f4;padding:1rem;min-height:6rem;max-height:24rem;overflow:auto;margin:0}
    .detalle-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:2050;align-items:flex-start;justify-content:center;overflow:auto;padding:2rem 1rem}
    .detalle-overlay.open{display:flex}
    .detalle-panel{background:#fff;border-radius:8px;max-width:1250px;width:100%;padding:1.25rem;box-shadow:0 8px 30px rgba(0,0,0,.25)}
    .detalle-head{display:flex;justify-content:space-between;align-items:center;gap:1rem;margin-bottom:1rem}
    .detalle-head h2{font-size:1.15rem;margin:0}
    .detalle-grid{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
    .detalle-grid h3{font-size:1rem;margin:.25rem 0 .5rem}
    .detalle-tabla{width:100%;border-collapse:collapse;font-size:.85rem}
    .detalle-tabla th,.detalle-tabla td{border:1px solid #dee2e6;padding:.35rem .45rem;text-align:left;vertical-align:top;word-break:break-word}
    .detalle-tabla th{background:#f8f9fa;width:38%}
    .detalle-valor{white-space:pre-wrap}
    .detalle-avisos{margin:0 0 1rem 0;padding:.65rem .9rem;background:#fff3cd;border:1px solid #ffeeba;border-radius:6px}
    @media (max-width:900px){.detalle-grid{grid-template-columns:1fr}}
  </style>
</head>
<body>
  <div class="preview-wrap">
    <div class="preview-card">
      <div class="preview-head">
        <h1>Migración ERP — Vista previa destino</h1>
        <div>
          <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_resultados.php">Resultados</a>
          <a class="btn btn-sm btn-outline-secondary" href="migrar_erp_web.php">Volver a migración</a>
        </div>
      </div>
      <?php if ($error !== ''): ?><p class="text-danger mt-3 mb-0"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></p><?php endif; ?>
      <p class="text-muted mt-3 mb-0">La vista previa asume tablas destino vacías. El importador no las vacía; revise el alcance con <code>CALL limpiar_migracion_erp(0)</code> y ejecute la limpieza con backup. Si luego corre Probar, repita la limpieza antes de Confirmar para reiniciar los autoincrementos consumidos.</p>
      <form method="post" class="mt-3">
        <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')?>">
        <button type="submit" name="accion" value="generar" class="btn btn-primary">Generar vista previa</button>
        <?php if (is_array($pointer)): ?>
          <span class="text-muted ml-2">Última generación: <?=htmlspecialchars((string)($pointer['generado'] ?? ''), ENT_QUOTES, 'UTF-8')?></span>
        <?php endif; ?>
      </form>
    </div>

    <?php if ($jobId !== ''): ?>
      <div class="preview-card">
        <h2 class="h5">Generando vista previa</h2>
        <pre id="salida" class="aviso-consola">Iniciando vista previa…</pre>
      </div>
      <script>
        const job = <?=json_encode($jobId)?>;
        const output = document.getElementById('salida');
        async function consultar() {
          const response = await fetch('?estado=1&job=' + encodeURIComponent(job), {credentials:'same-origin'});
          const result = await response.json();
          const progress = result.progreso || {};
          const progressText = progress.archivo
            ? `${progress.etapa || 'Procesando'} — ${progress.archivo} / ${progress.hoja || ''} (${progress.registros || 0} registros)\n`
            : (progress.etapa ? `${progress.etapa}${progress.registros ? ` — ${progress.registros} registros` : ''}\n` : '');
          output.textContent = (progressText + (result.salida || 'Procesando…')).slice(-16000);
          if (!result.finalizado) {
            setTimeout(consultar, 1500);
          } else if (result.progreso && result.progreso.sqlite) {
            setTimeout(() => window.location.reload(), 800);
          }
        }
        consultar();
      </script>
    <?php endif; ?>

    <?php if (!is_array($pointer)): ?>
      <div class="preview-card">
        <p class="mb-0 text-muted">Todavía no hay una vista previa generada.</p>
      </div>
    <?php else: ?>
      <div class="preview-tabs">
        <?php foreach ($entityOrder as $entity): ?>
          <?php
            $entityCounts = is_array($registros[$entity] ?? null) ? $registros[$entity] : [];
            $entityTotal = (int)($entityCounts['total'] ?? 0);
            $entityErrors = (int)($entityCounts['error'] ?? 0);
          ?>
          <a href="?entidad=<?=htmlspecialchars($entity, ENT_QUOTES, 'UTF-8')?>" class="<?=$entity === $currentEntity ? 'active' : ''?>">
            <?=htmlspecialchars($entityLabels[$entity], ENT_QUOTES, 'UTF-8')?>
            <span class="badge badge-light"><?=htmlspecialchars((string)$entityTotal, ENT_QUOTES, 'UTF-8')?></span>
            <?php if ($entityErrors > 0): ?><span class="badge badge-danger"><?=htmlspecialchars((string)$entityErrors, ENT_QUOTES, 'UTF-8')?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
      <div class="preview-card">
        <div class="preview-filtros">
          <label>Hoja
            <select id="filtroHoja" class="form-control form-control-sm">
              <option value="">Todas</option>
              <option value="NHC">NHC</option>
              <option value="NHNET">NHNET</option>
            </select>
          </label>
          <label>Estado
            <select id="filtroEstado" class="form-control form-control-sm">
              <option value="">Todos</option>
              <option value="nuevo">Nuevo</option>
              <option value="existente">Ya existe</option>
              <option value="error">Con error</option>
            </select>
          </label>
          <label>Empresa
            <select id="filtroEmpresa" class="form-control form-control-sm">
              <option value="">Todas</option>
              <option value="1">NH Construcciones</option>
              <option value="2">NH Net SA</option>
            </select>
          </label>
        </div>
        <div class="table-responsive">
          <table id="tablaPrevia" class="display nowrap" style="width:100%">
            <thead></thead>
            <tbody></tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div id="detalleOverlay" class="detalle-overlay" role="dialog" aria-modal="true" aria-labelledby="detalleTitulo">
    <div class="detalle-panel">
      <div class="detalle-head">
        <h2 id="detalleTitulo">Detalle del registro</h2>
        <button type="button" class="btn btn-sm btn-secondary" id="cerrarDetalle">Cerrar</button>
      </div>
      <div id="detalleMeta" class="mb-3"></div>
      <div id="detalleAvisos"></div>
      <div class="detalle-grid">
        <div>
          <h3>Registro origen</h3>
          <table class="detalle-tabla" id="detalleOrigen"></table>
        </div>
        <div>
          <h3>Fila destino</h3>
          <table class="detalle-tabla" id="detalleDestino"></table>
        </div>
      </div>
    </div>
  </div>

  <script src="/assets/js/jquery-3.2.1.min.js"></script>
  <script src="/assets/js/datatable/datatables/jquery.dataTables.min.js"></script>
  <script src="/assets/js/datatable/datatable-extension/dataTables.bootstrap4.min.js"></script>
  <?php if (is_array($pointer)): ?>
  <script>
    const runId = <?=json_encode($runId)?>;
    const currentEntity = <?=json_encode($currentEntity)?>;
    const destinationColumns = <?=json_encode($columnsForJs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)?>;

    function escapeHtml(value) {
      return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function renderValue(data) {
      if (data === null || data === undefined) {
        return '<span class="badge badge-secondary">NULL</span>';
      }
      if (data === '') {
        return '<span class="text-muted">(vacío)</span>';
      }
      const text = String(data);
      const shortText = text.length > 180 ? text.slice(0, 180) + '…' : text;
      const titleText = text.length > 800 ? text.slice(0, 800) + '…' : text;
      return '<span class="valor-celda" title="' + escapeHtml(titleText) + '">' + escapeHtml(shortText).replace(/\n/g, ' ↵ ') + '</span>';
    }

    function renderOrigen(data, type, row) {
      const desde = row.fila_origen ?? '';
      const hasta = row.fila_origen_fin && row.fila_origen_fin !== row.fila_origen ? '–' + row.fila_origen_fin : '';
      return '<div class="col-chica" title="' + escapeHtml(row.archivo) + '"><strong>' + escapeHtml(row.archivo) + '</strong></div>'
        + '<div class="col-chica text-muted">' + escapeHtml(row.hoja) + ' · fila ' + escapeHtml(desde + hasta) + '</div>'
        + '<div class="col-chica" title="' + escapeHtml(row.clave_origen) + '"><code>' + escapeHtml(row.clave_origen) + '</code></div>';
    }

    function renderEstado(data, type, row) {
      const labels = {nuevo: 'Nuevo', existente: 'Ya existe', error: 'Con error'};
      const colors = {nuevo: 'badge-success', existente: 'badge-info', error: 'badge-danger'};
      return '<span class="badge ' + (colors[row.estado] || 'badge-secondary') + '">' + escapeHtml(labels[row.estado] || row.estado) + '</span>';
    }

    function renderIdDestino(data, type, row) {
      if (row.id_destino !== null && row.id_destino !== undefined) {
        return escapeHtml(row.id_destino);
      }
      if (row.estado === 'error') return '—';
      return '<span class="text-muted">Se asigna al importar</span>';
    }

    function renderAvisos(data, type, row) {
      if (!row.avisos_count) return '';
      return '<span class="badge badge-warning" title="Tiene avisos">' + escapeHtml(row.avisos_count) + '</span>';
    }

    function renderDetalleBoton(data, type, row) {
      return '<button type="button" class="btn btn-sm btn-outline-secondary btn-detalle" data-id="' + escapeHtml(row.id) + '" title="Ver registro origen y destino"><i class="fa fa-eye"></i></button>';
    }

    const columnas = [
      {title: '', data: null, orderable: false, searchable: false, render: renderDetalleBoton},
      {title: 'Origen', data: null, orderable: false, searchable: false, render: renderOrigen},
      {title: 'Estado', data: null, orderable: false, searchable: false, render: renderEstado},
      {title: 'ID destino', data: null, orderable: false, searchable: false, render: renderIdDestino},
      {title: 'Avisos', data: null, orderable: false, searchable: false, render: renderAvisos}
    ];
    destinationColumns.forEach(function (col) {
      columnas.push({title: col.key, data: col.data, orderable: false, searchable: false, render: renderValue});
    });

    const tabla = $('#tablaPrevia').DataTable({
      serverSide: true,
      processing: true,
      searchDelay: 400,
      pageLength: 25,
      lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
      scrollX: true,
      autoWidth: false,
      order: [],
      columns: columnas,
      ajax: {
        url: '?api=1',
        data: function (d) {
          d.run = runId;
          d.entidad = currentEntity;
          d.hoja = document.getElementById('filtroHoja').value;
          d.estado = document.getElementById('filtroEstado').value;
          d.empresa = document.getElementById('filtroEmpresa').value;
        }
      },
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

    ['filtroHoja', 'filtroEstado', 'filtroEmpresa'].forEach(function (id) {
      document.getElementById(id).addEventListener('change', function () {
        tabla.ajax.reload();
      });
    });

    function valorTexto(valor) {
      if (valor === null || valor === undefined) return 'NULL';
      if (typeof valor === 'object') return JSON.stringify(valor);
      return String(valor);
    }

    function llenarTablaDetalle(tablaId, datos) {
      const table = document.getElementById(tablaId);
      table.innerHTML = '';
      const keys = Object.keys(datos || {});
      if (!keys.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 2;
        td.textContent = 'Sin datos';
        tr.appendChild(td);
        table.appendChild(tr);
        return;
      }
      keys.forEach(function (key) {
        const tr = document.createElement('tr');
        const th = document.createElement('th');
        th.textContent = key;
        const td = document.createElement('td');
        td.className = 'detalle-valor';
        const valor = datos[key];
        if (valor === null || valor === undefined) {
          const badge = document.createElement('span');
          badge.className = 'badge badge-secondary';
          badge.textContent = 'NULL';
          td.appendChild(badge);
        } else {
          td.textContent = valorTexto(valor);
        }
        tr.appendChild(th);
        tr.appendChild(td);
        table.appendChild(tr);
      });
    }

    function abrirDetalle(id) {
      fetch('?api=1&detalle=' + encodeURIComponent(id) + '&run=' + encodeURIComponent(runId), {credentials: 'same-origin'})
        .then(function (response) { return response.json(); })
        .then(function (result) {
          if (result.error) {
            alert(result.error);
            return;
          }
          const r = result.registro;
          document.getElementById('detalleTitulo').textContent = r.tabla_destino + ' · ' + r.archivo + ' · ' + r.hoja + ' · fila ' + (r.fila_origen ?? '');
          const meta = document.getElementById('detalleMeta');
          meta.innerHTML = '';
          const estados = {nuevo: 'Nuevo', existente: 'Ya existe', error: 'Con error'};
          const metaTexto = 'Clave origen: ' + r.clave_origen + ' · Empresa: ' + r.empresa + ' · Estado: ' + (estados[r.estado] || r.estado)
            + (r.id_destino !== null ? ' · ID destino: ' + r.id_destino : ' · ID destino: se asigna al importar');
          meta.textContent = metaTexto;

          const avisosCont = document.getElementById('detalleAvisos');
          avisosCont.innerHTML = '';
          if (r.avisos && r.avisos.length) {
            const box = document.createElement('div');
            box.className = 'detalle-avisos';
            const ul = document.createElement('ul');
            ul.className = 'mb-0';
            r.avisos.forEach(function (aviso) {
              const li = document.createElement('li');
              li.textContent = (aviso.bloqueante ? '[Bloqueante] ' : '') + aviso.tipo + ': ' + aviso.detalle;
              ul.appendChild(li);
            });
            box.appendChild(ul);
            avisosCont.appendChild(box);
          }

          llenarTablaDetalle('detalleOrigen', r.origen);
          llenarTablaDetalle('detalleDestino', r.valores);
          document.getElementById('detalleOverlay').classList.add('open');
        })
        .catch(function () { alert('No se pudo cargar el detalle.'); });
    }

    $('#tablaPrevia tbody').on('click', '.btn-detalle', function () {
      abrirDetalle(this.dataset.id);
    });
    document.getElementById('cerrarDetalle').addEventListener('click', function () {
      document.getElementById('detalleOverlay').classList.remove('open');
    });
    document.getElementById('detalleOverlay').addEventListener('click', function (event) {
      if (event.target === this) this.classList.remove('open');
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') document.getElementById('detalleOverlay').classList.remove('open');
    });
  </script>
  <?php endif; ?>
</body>
</html>
