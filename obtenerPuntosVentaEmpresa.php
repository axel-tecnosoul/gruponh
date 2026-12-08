<?php
require_once __DIR__ . '/config.php';
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'La sesión expiró. Vuelva a iniciar sesión.']);
    exit;
}
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/permisos.php';
require_once __DIR__ . '/FacturacionARCA.php';

try {
    set_error_handler(static function (int $tipo, string $mensaje, string $archivo, int $linea): bool {
        if (!(error_reporting() & $tipo)) {
            return false;
        }
        throw new ErrorException($mensaje, 0, $tipo, $archivo, $linea);
    }, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE);
    $pdo = Database::connect();
    $guard = $pdo->query("SELECT id FROM acciones WHERE accion='Menu_Empresas' LIMIT 1")->fetchColumn();
    if ($guard && !tienePermiso((int)$guard) && !tienePermiso(337) && !tienePermiso(339)) {
        http_response_code(403);
        throw new RuntimeException('No tiene permiso para consultar empresas.');
    }
    $companyId = filter_input(INPUT_GET, 'id_empresa', FILTER_VALIDATE_INT);
    if (!$companyId || $companyId < 1) {
        http_response_code(400);
        throw new RuntimeException('La empresa seleccionada no es válida.');
    }
    $diagnostico = FacturacionARCA::diagnosticoEmpresa($pdo, $companyId);
    if (($_GET['verificar'] ?? '') === '1') {
        if (!$diagnostico['habilitada']) {
            throw new RuntimeException('La comunicación con ARCA está deshabilitada.');
        }
        if ($diagnostico['faltantes']) {
            throw new RuntimeException(implode(' ', $diagnostico['faltantes']));
        }
        $punto = filter_input(INPUT_GET, 'punto', FILTER_VALIDATE_INT);
        $tipo = filter_input(INPUT_GET, 'tipo', FILTER_VALIDATE_INT);
        if (!$punto || $punto < 1 || $punto > 99998 || !$tipo) {
            throw new RuntimeException('Seleccione un punto de venta y un tipo de comprobante válidos.');
        }
        $claveVerificacion = $diagnostico['ambiente'] . ':' . $companyId . ':' . $punto . ':' . $tipo;
        $verificacion = $_SESSION['verificaciones_puntos_arca'][$claveVerificacion] ?? null;
        if (!is_array($verificacion) || !isset($verificacion['fecha'], $verificacion['datos'])
            || time() - (int)$verificacion['fecha'] >= 300) {
            $verificacion = ['fecha' => time(), 'datos' => FacturacionARCA::verificarPuntoVenta($pdo, $companyId, $punto, $tipo)];
            $_SESSION['verificaciones_puntos_arca'][$claveVerificacion] = $verificacion;
        }
        echo json_encode(['ok' => true, 'verificacion' => $verificacion['datos']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
    $query = $pdo->prepare(
        'SELECT p.numero, p.emision_tipo, t.codigo_tipo_comprobante
         FROM arca_puntos_venta p
         LEFT JOIN arca_punto_venta_tipos t ON t.id_punto_venta = p.id
         WHERE p.id_empresa = ? AND p.bloqueado = 0 AND p.fecha_baja IS NULL
         ORDER BY p.numero, t.codigo_tipo_comprobante'
    );
    $query->execute([$companyId]);
    $points = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $number = (int)$row['numero'];
        if (!isset($points[$number])) {
            $points[$number] = [
                'numero' => $number,
                'emision_tipo' => (string)$row['emision_tipo'],
                'tipos' => [],
            ];
        }
        if ($row['codigo_tipo_comprobante'] !== null) {
            $points[$number]['tipos'][] = (int)$row['codigo_tipo_comprobante'];
        }
    }
    echo json_encode(['ok' => true, 'puntos_venta' => array_values($points), 'diagnostico' => $diagnostico], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    if (http_response_code() < 400) {
        http_response_code(500);
    }
    echo json_encode(['ok' => false, 'error' => FacturacionARCA::mensajeErrorAccesoArca($exception)], JSON_UNESCAPED_UNICODE);
} finally {
    restore_error_handler();
    if (isset($pdo) && $pdo instanceof PDO) {
        Database::disconnect();
    }
}
