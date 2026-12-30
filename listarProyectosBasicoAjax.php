<?php
require("config.php");
include 'database.php';
require_once __DIR__ . '/gestionComercial.php';
require_once __DIR__ . '/FacturacionARCA.php';

$facturaAutorizada = FacturacionARCA::condicionFacturaAutorizadaSQL('fv');

$aContactos=[];

$pdo = Database::connect();


$fields = [ 
	"p.`id`", 
	"s.nro_sitio", 
	"s.nro_subsitio", 
	"p.nombre", 
	"p.`descripcion`", 
	"c.nombre", 
	"ep.`estado`", 
	"c2.nombre", 
	"date_format(p.`fecha_pedido`,'%d/%m/%y')", 
	"date_format(p.`fecha_entrega`,'%d/%m/%y')", 
	"ln.`linea_negocio`", 
	"p.`tags`", 
	"date_format(p.`fecha_pedido`,'%Y%m%d')", 
	"date_format(p.`fecha_entrega`,'%Y%m%d')",
  "p.nro",
  "emp.empresa"
];

[$where, $parametros] = condicionesProyectos($_GET);
// Buscadores del pie de la tabla: búsqueda global y por columna (serverSide).
// El índice es el de la columna visible del listado básico.
$columnasBusqueda = [
  "concat(s.nro_sitio,' / ',s.nro_subsitio)",
	"p.`id`",                                   // 1 Proy (oculta)
	"p.nro",                                    // 2 Proy
	"p.nombre",                                 // 3 Nombre
  campoEmpresaListado('emp.empresa'),
	"p.`descripcion`",                          // 4 Descripción
	"c.nombre",                                 // 5 Cliente
	"ep.`estado`",                              // 6 Estado
	"c2.nombre",                                // 7 Responsable
	"date_format(p.`fecha_pedido`,'%d/%m/%y')", // 8 F Adjudicado
	"date_format(p.`fecha_entrega`,'%d/%m/%y')",// 9 F Entrega
	"ln.`linea_negocio`",                       // 10 Línea de Negocio
	"p.`tags`",                                 // 11 Claves
];

aplicarBusquedaListado($columnasBusqueda, $where, $parametros);
$orden = [];
foreach ((array)($_GET['order'] ?? []) as $criterio) {
    $indice = (int)($criterio['column'] ?? -1);
    if (!isset($columnasBusqueda[$indice])) {
        continue;
    }
    $direccion = 'ASC';
    if (($criterio['dir'] ?? '') === 'desc') {
        $direccion = 'DESC';
    }
    $camposOrden = [0 => ['s.nro_sitio', 's.nro_subsitio'], 9 => ['p.fecha_pedido'], 10 => ['p.fecha_entrega']];
    foreach ($camposOrden[$indice] ?? [$columnasBusqueda[$indice]] as $campo) {
        $orden[] = $campo . ' ' . $direccion;
    }
}
$orden[] = 'p.id';
$orderBy = ' ORDER BY ' . implode(', ', $orden);
$length = max(1, min(1000, (int)($_GET['length'] ?? 10)));
$start = max(0, (int)($_GET['start'] ?? 0));

$from=" FROM `proyectos` p inner join lineas_negocio ln on ln.id = p.`id_linea_negocio` inner join tipos_proyecto tp on tp.id = p.`id_tipo_proyecto` inner join estados_proyecto ep on ep.id = p.`id_estado_proyecto` inner join sitios s on s.id = p.id_sitio inner join empresas emp on emp.id = s.id_empresa inner join cuentas c on c.id = p.id_cliente inner join cuentas c2 on c2.id = p.id_gerente ";

$countSql = "SELECT count($fields[0]) as Total $from";
$countSt = $pdo->query($countSql);
$total = $countSt->fetch()['Total'];


$queryFiltered = "SELECT COUNT(p.id) $from WHERE $where";
$resFilterLength = $pdo->prepare($queryFiltered);
$resFilterLength->execute($parametros);
$recordsFiltered = (int)$resFilterLength->fetchColumn();
$campos = implode(',', $fields);
$sql = "SELECT $campos $from WHERE $where $orderBy LIMIT $length OFFSET $start";
$st = $pdo->prepare($sql);
$st->execute($parametros);

if ($st) {
    while ($row = $st->fetch(PDO::FETCH_NUM)) {
        $row = array_map('escaparHtml', $row);
	$aContactos[]=[
      $row[1] . ' / ' . $row[2],
      $row[0],
	  $row[14],
	  $row[3],
      empresaEnColumna($row[15]),
	  $row[4],
	  $row[5],
	  $row[6],
	  $row[7],
	  '<span style="display: none;">'. $row[12] . '</span>'. $row[8],
	  '<span style="display: none;">'. $row[13] . '</span>'. $row[9],
	  $row[10],
	  $row[11]
    ];
  }

  Database::disconnect();

  echo json_encode([
    'draw' => (int)($_GET['draw'] ?? 0),
    'data' => $aContactos,
    'recordsTotal' => $total,
    'recordsFiltered' => $recordsFiltered,
  ]);
} else {
  var_dump($pdo->errorInfo());
  die;
}
