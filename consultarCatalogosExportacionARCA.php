<?php
require_once __DIR__ . '/config.php';
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'La sesión expiró.']);
    exit;
}
require_once __DIR__ . '/FacturacionARCA.php';
require_once __DIR__ . '/permisos.php';

try {
    set_error_handler(static function (int $tipo, string $mensaje, string $archivo, int $linea): bool {
        if (!(error_reporting() & $tipo)) {
            return false;
        }
        throw new ErrorException($mensaje, 0, $tipo, $archivo, $linea);
    }, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE);
    $token = $_POST['csrf_token'] ?? null;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token)
        || empty($_SESSION['csrf_factura_arca']) || !hash_equals($_SESSION['csrf_factura_arca'], $token)) {
        http_response_code(403);
        throw new RuntimeException('La sesión del formulario venció. Actualice la página.');
    }
    $idEmpresa = filter_input(INPUT_POST, 'id_empresa', FILTER_VALIDATE_INT);
    if (!$idEmpresa || $idEmpresa < 1) {
        http_response_code(400);
        throw new RuntimeException('Seleccione la empresa emisora.');
    }
    $actualizar = $_POST['actualizar'] ?? '0';
    if (!is_string($actualizar) || !in_array($actualizar, ['0', '1'], true)) {
        http_response_code(400);
        throw new RuntimeException('La opción de actualización de catálogos no es válida.');
    }
    $pdo = Database::connect();
    $permiso = $pdo->query("SELECT id FROM acciones WHERE accion = 'Menu_Empresas' LIMIT 1")->fetchColumn();
    if ($permiso && !tienePermiso((int)$permiso) && !tienePermiso(337) && !tienePermiso(339)) {
        http_response_code(403);
        throw new RuntimeException('No tiene permiso para consultar empresas.');
    }
    $ambiente = 'homologacion';
    if (obtenerVariableEntorno('ARCA_HOMOLOGACION') === '0') {
        $ambiente = 'produccion';
    }
    $claveCatalogos = $ambiente . ':' . $idEmpresa;
    if (!isset($_SESSION['catalogos_exportacion_arca']) || !is_array($_SESSION['catalogos_exportacion_arca'])) {
        $_SESSION['catalogos_exportacion_arca'] = [];
    }
    $cacheCatalogos = $_SESSION['catalogos_exportacion_arca'][$claveCatalogos] ?? null;
    $ahora = time();
    $vigenciaCatalogos = 86400;
    $usarCache = $actualizar !== '1' && is_array($cacheCatalogos)
        && isset($cacheCatalogos['guardado_en'], $cacheCatalogos['datos']['cuits_paises'])
        && is_int($cacheCatalogos['guardado_en']) && is_array($cacheCatalogos['datos'])
        && $cacheCatalogos['guardado_en'] <= $ahora
        && $ahora - $cacheCatalogos['guardado_en'] < $vigenciaCatalogos;
    if ($usarCache) {
        $catalogos = $cacheCatalogos['datos'];
    } else {
        $catalogos = FacturacionARCA::consultarCatalogosExportacion($pdo, $idEmpresa);
        $_SESSION['catalogos_exportacion_arca'][$claveCatalogos] = ['guardado_en' => $ahora, 'datos' => $catalogos];
    }
    FacturacionExportacionARCA::guardarPaises($pdo, $catalogos['paises']);
    echo json_encode(['ok' => true, 'cache' => $usarCache] + $catalogos, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($error instanceof ErrorException) {
        error_log((string)$error);
    }
    if (http_response_code() < 400) {
        http_response_code(500);
    }
    $mensaje = $error->getMessage();
    if (stripos($mensaje, 'alreadyAuthenticated') !== false || stripos($mensaje, 'ya posee un TA') !== false) {
        $mensaje = FacturacionARCA::mensajeErrorAccesoArca($error);
    }
    if (stripos($mensaje, 'Computador no autorizado a acceder al servicio') !== false) {
        $instruccion = 'En producción, revise la delegación de Factura Electrónica de Exportación y su asociación al computador fiscal del certificado.';
        if (obtenerVariableEntorno('ARCA_HOMOLOGACION') !== '0') {
            $instruccion = 'En homologación, autorice el servicio wsfex para el certificado de pruebas desde WSASS.';
        }
        $mensaje = 'ARCA no autorizó al certificado para Factura Electrónica de Exportación (wsfex). '
            . $instruccion . ' Detalle de ARCA: ' . $mensaje;
    }
    echo json_encode(['ok' => false, 'error' => $mensaje], JSON_UNESCAPED_UNICODE);
} finally {
    restore_error_handler();
    if (isset($pdo)) {
        Database::disconnect();
    }
}
