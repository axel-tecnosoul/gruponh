<?php
require_once __DIR__ . '/../funciones.php';

$_SERVER['SCRIPT_NAME'] = '/gruponh/login.php';
$_SERVER['HTTP_HOST'] = 'localhost';

$casos = [
  ['dashboard.php', 'dashboard.php'],
  ['listarCuentas.php', 'listarCuentas.php'],
  ['listarTareas.php', 'listarTareas.php'],
  ['modificarProyecto.php?id=123', 'modificarProyecto.php?id=123'],
  ['/gruponh/modificarProyecto.php?id=123', 'modificarProyecto.php?id=123'],
  ['https://localhost/gruponh/verProyecto.php?id=123', 'verProyecto.php?id=123'],
  ['nuevaTarea.php?id=123', 'nuevaTarea.php?id=123'],
  ['modificarEstadoTarea.php?id=123', 'modificarEstadoTarea.php?id=123'],
  ['revisionListasCorte.php?id=123', 'revisionListasCorte.php?id=123'],
  ['verProyecto.php?id=123#detalle', 'verProyecto.php?id=123#detalle'],
  ['migracion/migrarCuentas.php?caso=123', 'migracion/migrarCuentas.php?caso=123'],
  ['/gruponh/migracion/migrarCuentas.php', 'migracion/migrarCuentas.php'],
  ['migracion/MigradorCuentas.php', ''],
  ['migracion/migrarCuentasDetalle.php', ''],
  ['/gruponh/migracion/../dashboard.php', ''],
  [null, ''],
  [[], ''],
  [123, ''],
  ['', ''],
  ['https://externo.test/gruponh/listarCuentas.php', ''],
  ['//externo.test/gruponh/listarCuentas.php', ''],
  ['https://localhost@externo.test/gruponh/listarCuentas.php', ''],
  ['javascript:alert(1)', ''],
  ['/otro/listarCuentas.php', ''],
  ['../gruponh/listarCuentas.php', ''],
  ['/gruponh/../gruponh/listarCuentas.php', ''],
  ['/gruponh/%2e%2e/gruponh/listarCuentas.php', ''],
  ['listarCuentas.php?x=%0d%0aLocation:externo', ''],
  ['listarCuentas.php?x=%5cexterno', ''],
  ['listarInexistentes.php', ''],
  ['eliminarProyecto.php?id=123', ''],
  ['aprobarCompra.php?id=123', ''],
  ['pagarFacturaVenta.php?id=123', ''],
  ['marcarNotificacionLeida.php?id=123', ''],
  ['modificarEstadoCompra.php', ''],
  ['modificarEstadoComputo.php', ''],
  ['modificarCantidadesPosicionesOT.php', ''],
  ['nuevaRevisionPackingList.php', ''],
  ['revisionOC.php', ''],
  ['listarCuentasAjax.php', ''],
  ['importCuentasScript.php', ''],
  ['verificarRevisionOC.php', ''],
  ['logout.php', ''],
  ['login.php', ''],
  ['index.php', ''],
  ['keepalive.php', '']
];

foreach ($casos as $indice => $caso) {
  $resultado = normalizarUrlRetornoSesion($caso[0]);
  if ($resultado !== $caso[1]) {
    throw new RuntimeException('Destino incorrecto en el caso ' . $indice . ': ' . json_encode($resultado));
  }
}

$_SERVER['REQUEST_URI'] = '/gruponh/modificarProyecto.php?id=123';
$_SERVER['HTTP_REFERER'] = 'http://localhost/gruponh/listarProyectos.php';
$_POST = ['descripcion' => 'No se debe reenviar'];
if (obtenerUrlLoginSesion() !== 'login.php?sesion=1') {
  throw new RuntimeException('La direccion del login no debe incluir la pantalla ni el contenido del POST.');
}

$_SERVER['REQUEST_URI'] = '/gruponh/listarCuentas.php';
$_POST = ['nombre_corto' => 'Filtro enviado'];
if (obtenerUrlLoginSesion() !== 'login.php?sesion=1') {
  throw new RuntimeException('Los filtros enviados no deben agregarse a la direccion de retorno.');
}

$_SERVER['REQUEST_URI'] = '/gruponh/pagarFacturaVenta.php?id=123';
$_SERVER['HTTP_REFERER'] = 'http://localhost/gruponh/verFacturaVenta.php?id=123';
if (obtenerUrlLoginSesion() !== 'login.php?sesion=1') {
  throw new RuntimeException('Una accion no debe aparecer en la direccion del login.');
}

$_SERVER['HTTP_REFERER'] = 'https://externo.test/gruponh/verFacturaVenta.php?id=123';
if (obtenerUrlLoginSesion() !== 'login.php?sesion=1') {
  throw new RuntimeException('Un origen externo no debe definir el retorno.');
}

$_SERVER['SCRIPT_NAME'] = '/login.php';
if (normalizarUrlRetornoSesion('/modificarProyecto.php?id=123') !== 'modificarProyecto.php?id=123') {
  throw new RuntimeException('El retorno debe funcionar al instalar el sistema en la raiz del sitio.');
}

$_SERVER['SCRIPT_NAME'] = '/gruponh/migracion/migrarCuentas.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__) . '/migracion/migrarCuentas.php';
$_SERVER['REQUEST_URI'] = '/gruponh/migracion/migrarCuentas.php?caso=123';
if (normalizarUrlRetornoSesion($_SERVER['REQUEST_URI']) !== 'migracion/migrarCuentas.php?caso=123') {
  throw new RuntimeException('El migrador debe conservar una direccion relativa a la raiz del sistema, fuera de la URL del login.');
}

$menu = file_get_contents(__DIR__ . '/../menu.php');
if ($menu === false) {
  throw new RuntimeException('No se pudo leer el menu del sistema.');
}
preg_match_all('/href="([A-Za-z0-9_]+\.php)(?:\?[^\"]*)?"/', $menu, $coincidenciasMenu);
$pantallasMenu = array_unique($coincidenciasMenu[1]);
if (empty($pantallasMenu)) {
  throw new RuntimeException('No se encontraron pantallas para comprobar el control comun.');
}

foreach ($pantallasMenu as $pantallaMenu) {
  $contenido = file_get_contents(__DIR__ . '/../' . $pantallaMenu);
  if ($contenido === false) {
    throw new RuntimeException('No se pudo leer la pantalla ' . $pantallaMenu . '.');
  }

  $codigoActivo = '';
  foreach (token_get_all($contenido) as $token) {
    if (is_array($token)) {
      if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
        $codigoActivo .= $token[1];
      }
    } else {
      $codigoActivo .= $token;
    }
  }

  if (!preg_match('/(?:require|include)(?:_once)?\s*\(?[^;\r\n]*[\'\"][^\'\"]*config\.php[\'\"]/', $codigoActivo)) {
    throw new RuntimeException('La pantalla ' . $pantallaMenu . ' no carga el control comun de sesion.');
  }
  if (preg_match('/\bsession_start\s*\(/', $codigoActivo)) {
    throw new RuntimeException('La pantalla ' . $pantallaMenu . ' conserva una inicializacion de sesion propia.');
  }
}

echo count($casos) . ' destinos, 6 recorridos de retorno y ' . count($pantallasMenu) . " pantallas del menu verificados sin base de datos.\n";
