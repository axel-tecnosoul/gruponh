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

$schemaIssues = [];
$schemaCheckError = '';
$baseDestino = '';
$identificadorDestino = '';
$titulo = 'Migración ERP';
try {
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'database.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'migracion_erp_import2.php';
    $schemaPdo = Database::connect();
    $baseDestino = erpBaseDestino($schemaPdo);
    $identificadorDestino = erpIdentificadorDestino($baseDestino);
    $titulo .= ' en ' . $baseDestino;
    $schemaIssues = erpMigrationSchemaIssues($schemaPdo);
    Database::disconnect();
} catch (Throwable $exception) {
    if (class_exists(Database::class)) {
        Database::disconnect();
    }
    $schemaCheckError = $exception->getMessage();
}
$schemaReady = $schemaCheckError === '' && $schemaIssues === [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['accion'] ?? ''), ['validar', 'probar', 'confirmar'], true)) {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Token CSRF inválido.');
    }

    $mode = (string)$_POST['accion'];
    $requiereDestino = in_array($mode, ['probar', 'confirmar'], true);
    if ($requiereDestino && !$schemaReady) {
        $schemaDetail = $schemaCheckError;
        if ($schemaIssues !== []) {
            $schemaDetail = implode(', ', $schemaIssues);
        }
        $error = 'No se inició la migración: faltan requisitos del esquema ERP o el diccionario cuentas_origen. Revise consultas.sql y confirme que el migrador de cuentas se haya ejecutado. ' . $schemaDetail;
    } elseif ($requiereDestino && ($_POST['destino_esperado'] ?? null) !== $identificadorDestino) {
        $error = 'La base de destino cambió desde que abriste la página. Verificá el destino antes de volver a intentarlo.';
    } else {
        $jobId = bin2hex(random_bytes(16));
        $salida = $logDir . DIRECTORY_SEPARATOR . 'consola_' . $jobId . '.txt';
        $archivoConfiguracionPhp = php_ini_loaded_file();
        $phpCli = '';
        if (is_string($archivoConfiguracionPhp)) {
            $phpCli = dirname($archivoConfiguracionPhp) . DIRECTORY_SEPARATOR . 'php.exe';
        }
        $script = __DIR__ . DIRECTORY_SEPARATOR . 'migrar_erp2.php';
        $quote = static fn(string $value): string => '"' . str_replace('"', '\\"', $value) . '"';
        $command = 'cmd /c start "" /B ' . $quote($phpCli)
            . ' -d extension=zip ' . $quote($script) . ' --' . $mode . ' --job=' . $jobId;
        if ($requiereDestino) {
            $command .= ' --destino-esperado=' . $identificadorDestino;
        }
        $command .= ' > ' . $quote($salida) . ' 2>&1';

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
    $summaryPath = $logDir . DIRECTORY_SEPARATOR . 'resumen_' . $requestedJob . '.json';
    $summary = is_file($summaryPath) ? json_decode((string)file_get_contents($summaryPath), true) : null;
    $finished = is_array($progress) && str_starts_with((string)($progress['estado'] ?? ''), 'terminado');
    echo json_encode([
        'finalizado' => $finished,
        'salida' => $text,
        'progreso' => $progress,
        'resumen' => is_array($summary) ? $summary : null,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?=escaparHtml($titulo)?></title>
  <style>
    body{font:16px system-ui,sans-serif;max-width:1080px;margin:2rem auto;padding:0 1rem;color:#222}
    h1{margin-top:0}
    .note{color:#555}
    .links{margin:.75rem 0 1.25rem}
    .links a{margin-right:1rem}
    button{padding:.65rem 1rem;cursor:pointer}
    button:disabled{opacity:.55;cursor:not-allowed}
    pre{white-space:pre-wrap;background:#f4f4f4;padding:1rem;min-height:8rem;border-radius:6px}
    .alert{padding:1rem 1.15rem;border-radius:6px;margin:1rem 0;border:1px solid}
    .alert-danger{background:#f8d7da;border-color:#f5c2c7;color:#842029}
    .alert-warning{background:#fff3cd;border-color:#ffeeba;color:#664d03}
    .alert-info{background:#e7f1ff;border-color:#b6d4fe;color:#084298}
    .alert ul{margin:.5rem 0 0 1.2rem;padding:0}
    .resultado-resumen{background:#f8f9fa;border:1px solid #dee2e6;border-radius:6px;padding:1rem 1.15rem;margin:1rem 0}
    .resultado-resumen h2{font-size:1.1rem;margin:0 0 .65rem}
    .resultado-resumen ul{margin:.5rem 0 1rem 1.2rem;padding:0}
    .resultado-resumen table{border-collapse:collapse;margin:.5rem 0 1rem;font-size:.92rem}
    .resultado-resumen th,.resultado-resumen td{border:1px solid #dee2e6;padding:.3rem .55rem;text-align:left}
    .resultado-resumen th{background:#fff}
    .lista-errores{color:#842029}
  </style>
</head>
<body>
  <h1><?=escaparHtml($titulo)?></h1>
  <p class="note">La migración requiere vacías las tablas sitios, presupuestos, proyectos y tareas. También unifica los tipos de tarea duplicados y actualiza sus referencias. Probar revierte los cambios y reinicia los contadores de las cuatro tablas. Confirmar guarda los cambios en la base indicada.</p>
  <p class="links">
    <a href="migrar_erp_resultados.php">Resultados e historial de migraciones</a>
    <a href="migrar_erp_previsualizacion.php">Vista previa de tablas destino</a>
  </p>
  <p>Revisión de mapeos: <a href="?reporte=mapeos_aprobados.csv">CSV aprobado</a> · <a href="?reporte=mapeos_candidatos.csv">candidatos calculados para esta base</a> · <a href="?reporte=simulacion_resultado_final.md">simulación de resultado</a></p>

  <?php if (!$schemaReady): ?>
    <div class="alert alert-danger">
      <strong>La base destino no está preparada para importar.</strong>
      <?php if ($schemaIssues !== []): ?>
        <p class="mb-1 mt-2">Faltan estos requisitos de esquema o equivalencias:</p>
        <ul>
          <?php foreach ($schemaIssues as $issue): ?>
            <li><code><?=htmlspecialchars($issue, ENT_QUOTES, 'UTF-8')?></code></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="mb-1 mt-2">No se pudo comprobar el esquema: <?=htmlspecialchars($schemaCheckError, ENT_QUOTES, 'UTF-8')?></p>
      <?php endif; ?>
      <p class="mb-0">Realice un respaldo, aplique manualmente las consultas pendientes y ejecute el migrador de cuentas si falta el diccionario. Mientras tanto, <strong>Probar con rollback</strong> y <strong>Confirmar migración</strong> quedan bloqueados.</p>
    </div>
  <?php else: ?>
    <div class="alert alert-info">Esquema destino verificado. Puede ejecutar la validación, la prueba con rollback o la confirmación.</div>
  <?php endif; ?>

  <?php if ($error !== ''): ?><div class="alert alert-danger"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>

  <form method="post" onsubmit="return validarAccion(event)" data-base-destino="<?=escaparHtml($baseDestino)?>">
    <input type="hidden" name="destino_esperado" value="<?=escaparHtml($identificadorDestino)?>">
    <input type="hidden" name="csrf" value="<?=htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8')?>">
    <button type="submit" name="accion" value="validar">Validar</button>
    <button type="submit" name="accion" value="probar" <?=$schemaReady ? '' : 'disabled' ?>>Probar con rollback</button>
    <button type="submit" name="accion" value="confirmar" <?=$schemaReady ? '' : 'disabled' ?>>Confirmar migración</button>
  </form>
  <script>
    function validarAccion(event) {
      const accion = event.submitter?.value;
      const baseDestino = event.currentTarget.dataset.baseDestino;
      if (accion === 'confirmar' && !confirm('¿Confirmás la importación en ' + baseDestino + '? Las tablas relacionadas conservarán sus datos y podrían apuntar a otros registros.')) {
        event.preventDefault();
        return false;
      }
      return true;
    }
  </script>

  <?php if ($jobId !== ''): ?>
    <h2>Resultado</h2>
    <div id="resumenFinal" class="resultado-resumen" hidden></div>
    <pre id="salida">Iniciando validación…</pre>
    <script>
      const job = <?=json_encode($jobId)?>;
      const output = document.getElementById('salida');
      const resumenFinal = document.getElementById('resumenFinal');

      function agregarLinea(lista, etiqueta, valor) {
        const li = document.createElement('li');
        const strong = document.createElement('strong');
        strong.textContent = etiqueta + ': ';
        li.appendChild(strong);
        li.appendChild(document.createTextNode(String(valor)));
        lista.appendChild(li);
      }

      function mostrarResumen(resumen) {
        resumenFinal.innerHTML = '';
        resumenFinal.hidden = false;
        const titulo = document.createElement('h2');
        titulo.textContent = 'Resumen de la ejecución';
        resumenFinal.appendChild(titulo);

        const lista = document.createElement('ul');
        agregarLinea(lista, 'Ejecución', resumen.ejecucion || job);
        agregarLinea(lista, 'Modo', resumen.modo || '');
        agregarLinea(lista, 'Duración', (resumen.duracion_segundos !== undefined ? resumen.duracion_segundos + ' s' : '—'));
        agregarLinea(lista, 'Incidencias registradas', resumen.incidencias_registradas ?? 0);
        agregarLinea(lista, 'Escrituras en BD', resumen.escrituras_en_bd ? 'Sí' : 'No');

        if (resumen.resultado_importacion) {
          const imp = resumen.resultado_importacion;
          agregarLinea(lista, 'Estado de importación', imp.estado || '—');
          if (Array.isArray(imp.contadores_reiniciados)) {
            agregarLinea(lista, 'Contadores reiniciados', imp.contadores_reiniciados.join(', '));
          }
          if (Array.isArray(imp.unificacion_tipos_tarea)) {
            imp.unificacion_tipos_tarea.forEach(function (tipo) {
              const referencias = tipo.referencias_actualizadas || {};
              const detalle = tipo.id_duplicado + ' → ' + tipo.id_conservado
                + '; tareas: ' + (referencias.tareas ?? 0)
                + '; estados de tareas: ' + (referencias.estados_tareas ?? 0);
              agregarLinea(lista, 'Tipo ' + tipo.nombre, detalle);
            });
          }
          if (Array.isArray(imp.unificacion_catalogos)) {
            agregarLinea(lista, 'Duplicados de otros catálogos unificados', imp.unificacion_catalogos.length);
            imp.unificacion_catalogos.forEach(function (catalogo) {
              agregarLinea(lista, catalogo.tabla, catalogo.id_duplicado + ' → ' + catalogo.id_conservado);
            });
          }
          if (imp.bloqueantes !== undefined) agregarLinea(lista, 'Bloqueantes', imp.bloqueantes);
          if (imp.tablas && typeof imp.tablas === 'object') {
            const tabla = document.createElement('table');
            const cabecera = document.createElement('tr');
            ['Tabla', 'Insertados'].forEach(function (texto) {
              const th = document.createElement('th');
              th.textContent = texto;
              cabecera.appendChild(th);
            });
            tabla.appendChild(cabecera);
            Object.keys(imp.tablas).forEach(function (entidad) {
              const datos = imp.tablas[entidad] || {};
              const fila = document.createElement('tr');
              [entidad, datos.insertados ?? 0].forEach(function (valor) {
                const td = document.createElement('td');
                td.textContent = String(valor);
                fila.appendChild(td);
              });
              tabla.appendChild(fila);
            });
            resumenFinal.appendChild(lista);
            resumenFinal.appendChild(tabla);
          } else {
            resumenFinal.appendChild(lista);
          }
        } else if (resumen.resultado_previsualizacion) {
          agregarLinea(lista, 'Registros previsualizados', JSON.stringify(resumen.resultado_previsualizacion.registros || {}));
          resumenFinal.appendChild(lista);
        } else {
          resumenFinal.appendChild(lista);
        }

        if (Array.isArray(resumen.errores_fatales) && resumen.errores_fatales.length) {
          const erroresTitulo = document.createElement('h3');
          erroresTitulo.className = 'h6';
          erroresTitulo.textContent = 'Errores fatales';
          resumenFinal.appendChild(erroresTitulo);
          const errores = document.createElement('ul');
          errores.className = 'lista-errores';
          resumen.errores_fatales.forEach(function (texto) {
            const li = document.createElement('li');
            li.textContent = texto;
            errores.appendChild(li);
          });
          resumenFinal.appendChild(errores);
        }

        const enlace = document.createElement('a');
        enlace.href = 'migrar_erp_resultados.php?run=' + encodeURIComponent(resumen.ejecucion || job);
        enlace.textContent = 'Ver resultado detallado y descargar archivos';
        resumenFinal.appendChild(enlace);
      }

      async function consultar() {
        const response = await fetch('?estado=1&job=' + encodeURIComponent(job), {credentials:'same-origin'});
        const result = await response.json();
        const progress = result.progreso || {};
        const progressText = progress.archivo
          ? `${progress.etapa || 'Procesando'} — ${progress.archivo} / ${progress.hoja || ''} (${progress.fila || 0}/${progress.total_filas || 0})\n`
          : (progress.etapa ? `${progress.etapa}${progress.registros ? ` — ${progress.registros} registros` : ''}\n` : '');
        output.textContent = (progressText + (result.salida || 'Procesando…')).slice(-16000);
        if (!result.finalizado) {
          setTimeout(consultar, 1500);
        } else {
          output.hidden = true;
          if (result.resumen) {
            mostrarResumen(result.resumen);
          } else {
            resumenFinal.hidden = false;
            const aviso = document.createElement('p');
            aviso.textContent = 'El proceso terminó, pero todavía no se encontró el resumen.';
            resumenFinal.appendChild(aviso);
            const enlace = document.createElement('a');
            enlace.href = 'migrar_erp_resultados.php?run=' + encodeURIComponent(job);
            enlace.textContent = 'Ver resultado detallado';
            resumenFinal.appendChild(enlace);
          }
        }
      }
      consultar();
    </script>
  <?php endif; ?>
</body>
</html>
