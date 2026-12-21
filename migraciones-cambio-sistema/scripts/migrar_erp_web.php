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
if (isset($_GET['reporte'])) {
    $allowedReports = [
        'mapeos_aprobados.csv' => [__DIR__ . DIRECTORY_SEPARATOR . 'mapeos_candidatos.csv', 'text/csv; charset=utf-8'],
        'mapeos_candidatos.csv' => [$reportDir . DIRECTORY_SEPARATOR . 'mapeos_candidatos.csv', 'text/csv; charset=utf-8'],
        'simulacion_resultado_final.md' => [$reportDir . DIRECTORY_SEPARATOR . 'simulacion_resultado_final.md', 'text/markdown; charset=utf-8'],
    ];
    $reportName = basename((string)$_GET['reporte']);
    if (!isset($allowedReports[$reportName]) || !is_file($allowedReports[$reportName][0])) {
        http_response_code(404);
        exit('Reporte no encontrado.');
    }
    header('Content-Type: ' . $allowedReports[$reportName][1]);
    header('X-Content-Type-Options: nosniff');
    readfile($allowedReports[$reportName][0]);
    exit;
}
if (!is_dir($logDir)) {
    mkdir($logDir, 0775, true);
}

if (empty($_SESSION['csrf_migracion_erp'])) {
    $_SESSION['csrf_migracion_erp'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_migracion_erp'];
$error = '';
$jobId = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['accion'] ?? ''), ['validar', 'probar', 'confirmar'], true)) {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Token CSRF inválido.');
    }

    $jobId = bin2hex(random_bytes(16));
    $mode = (string)$_POST['accion'];
    $salida = $logDir . DIRECTORY_SEPARATOR . 'consola_' . $jobId . '.txt';
    $archivoConfiguracionPhp = php_ini_loaded_file();
    $phpCli = '';
    if (is_string($archivoConfiguracionPhp)) {
        $phpCli = dirname($archivoConfiguracionPhp) . DIRECTORY_SEPARATOR . 'php.exe';
    }
    $script = __DIR__ . DIRECTORY_SEPARATOR . 'migrar_erp.php';
    $quote = static fn(string $value): string => '"' . str_replace('"', '\\"', $value) . '"';
    $command = 'cmd /c start "" /B ' . $quote($phpCli)
        . ' -d extension=zip ' . $quote($script) . ' --' . $mode . ' --job=' . $jobId
        . ' > ' . $quote($salida) . ' 2>&1';

    try {
        if ($phpCli === '' || !is_file($phpCli)) {
            throw new RuntimeException('No se encontró php.exe junto al archivo php.ini de la instalación.');
        }
        $proceso = popen($command, 'r');
        if ($proceso === false) {
            throw new RuntimeException('No se pudo abrir el proceso de validación.');
        }
        $resultado = pclose($proceso);
        if ($resultado !== 0) {
            throw new RuntimeException('El comando de inicio terminó con código ' . $resultado . '.');
        }
        $_SESSION['migracion_erp_job'] = $jobId;
    } catch (Throwable $e) {
        $error = 'No se pudo iniciar el proceso de validación: ' . $e->getMessage();
        $jobId = '';
    }
}

if (isset($_GET['estado'])) {
    header('Content-Type: application/json; charset=utf-8');
    $requestedJob = (string)($_GET['job'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $requestedJob)
        || !hash_equals((string)($_SESSION['migracion_erp_job'] ?? ''), $requestedJob)) {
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
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Migración ERP</title>
  <style>
    body{font:16px system-ui,sans-serif;max-width:980px;margin:2rem auto;padding:0 1rem;color:#222}
    button{padding:.65rem 1rem;cursor:pointer} pre{white-space:pre-wrap;background:#f4f4f4;padding:1rem;min-height:8rem}
    .error{color:#a00}.note{color:#555}
  </style>
</head>
<body>
  <h1>Migración ERP</h1>
  <p class="note">Validar no escribe. Probar abre una transacción y termina con ROLLBACK. Confirmar escribe y requiere haber revisado previamente el mapeo y el resumen.</p>
  <p>Revisión de mapeos: <a href="?reporte=mapeos_aprobados.csv">CSV aprobado</a> · <a href="?reporte=mapeos_candidatos.csv">candidatos calculados para esta base</a> · <a href="?reporte=simulacion_resultado_final.md">simulación de resultado</a></p>
  <?php if ($error !== ''): ?><p class="error"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></p><?php endif; ?>
  <form method="post" onsubmit="return validarAccion(event)">
    <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')?>">
    <button type="submit" name="accion" value="validar">Validar</button>
    <button type="submit" name="accion" value="probar">Probar con rollback</button>
    <button type="submit" name="accion" value="confirmar">Confirmar migración</button>
  </form>
  <script>
    function validarAccion(event) {
      const accion = event.submitter?.value;
      if (accion === 'confirmar' && !confirm('¿Confirmás la migración real? Esta acción guardará datos en la base.')) {
        event.preventDefault();
        return false;
      }
      return true;
    }
  </script>
  <?php if ($jobId !== ''): ?>
    <h2>Resultado</h2>
    <pre id="salida">Iniciando validación…</pre>
    <script>
      const job = <?=json_encode($jobId)?>;
      const output = document.getElementById('salida');
      async function consultar() {
        const response = await fetch('?estado=1&job=' + encodeURIComponent(job), {credentials:'same-origin'});
        const result = await response.json();
        const progress = result.progreso || {};
        const progressText = progress.archivo
          ? `${progress.etapa || 'Procesando'} — ${progress.archivo} / ${progress.hoja || ''} (${progress.fila || 0}/${progress.total_filas || 0})\n`
          : (progress.etapa ? `${progress.etapa}${progress.registros ? ` — ${progress.registros} registros` : ''}\n` : '');
        output.textContent = (progressText + (result.salida || 'Procesando…')).slice(-16000);
        if (!result.finalizado) setTimeout(consultar, 1500);
      }
      consultar();
    </script>
  <?php endif; ?>
</body>
</html>
