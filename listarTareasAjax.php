<?php
require("config.php");
include 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$aContactos = [];
$pdo = Database::connect();

$draw   = isset($_GET['draw'])   ? intval($_GET['draw'])   : 1;
$length = isset($_GET['length']) ? intval($_GET['length']) : 10;
$start  = isset($_GET['start'])  ? intval($_GET['start'])  : 0;

$orden = textoFiltroComercial($_GET, 'orden');
$submitted     = isset($_GET['submitted']) ? $_GET['submitted'] : "0";

$sqlComputoId = "(SELECT c.id FROM computos c WHERE c.id_tarea = t.id AND c.id_estado NOT IN (6, 7) ORDER BY c.nro_revision DESC, c.id DESC LIMIT 1)";
$sqlComputoNro = "(SELECT c.nro FROM computos c WHERE c.id_tarea = t.id AND c.id_estado NOT IN (6, 7) ORDER BY c.nro_revision DESC, c.id DESC LIMIT 1)";
$sqlListaCorteId = "(SELECT lc.id FROM listas_corte lc WHERE lc.id_tarea = t.id AND lc.anulado = 0 AND lc.id_estado_lista_corte NOT IN (6, 7) ORDER BY lc.nro_revision DESC, lc.id DESC LIMIT 1)";
$sqlListaCorteNro = "(SELECT lc.numero FROM listas_corte lc WHERE lc.id_tarea = t.id AND lc.anulado = 0 AND lc.id_estado_lista_corte NOT IN (6, 7) ORDER BY lc.nro_revision DESC, lc.id DESC LIMIT 1)";
$sqlPackingListId = "(SELECT plr.id FROM packing_lists pl INNER JOIN packing_lists_revisiones plr ON plr.id_packing_list = pl.id WHERE pl.id_tarea = t.id AND pl.anulado = 0 AND plr.anulado = 0 AND plr.id_estado_packing_list NOT IN (6, 7, 8) ORDER BY plr.nro_revision DESC, plr.id DESC LIMIT 1)";
$sqlPackingListNro = "(SELECT plr.numero FROM packing_lists pl INNER JOIN packing_lists_revisiones plr ON plr.id_packing_list = pl.id WHERE pl.id_tarea = t.id AND pl.anulado = 0 AND plr.anulado = 0 AND plr.id_estado_packing_list NOT IN (6, 7, 8) ORDER BY plr.nro_revision DESC, plr.id DESC LIMIT 1)";
$sqlIdEntregable = "CASE tt.id WHEN 5 THEN $sqlComputoId WHEN 12 THEN $sqlListaCorteId WHEN 24 THEN $sqlPackingListId ELSE NULL END";
$sqlNroEntregable = "CASE tt.id WHEN 5 THEN $sqlComputoNro WHEN 12 THEN $sqlListaCorteNro WHEN 24 THEN $sqlPackingListNro ELSE NULL END";

if ($submitted !== "1") {
    echo json_encode([
        "draw"            => isset($_GET['draw']) ? intval($_GET['draw']) : 1,
        "recordsTotal"    => 0,
        "recordsFiltered" => 0,
        "data"            => []
    ]);
    exit;
}

$fields = [
    "t.`id`",
    "p.`nombre`",
    "s.nombre",
    "t.`estructura`",
    "sec.`sector`",
    "tt.`tipo`",
    "c.`nombre`",
    "date_format(t.`fecha_inicio_estimada`,'%d/%m/%y')",
    "date_format(t.`fecha_fin_estimada`,'%d/%m/%y')",
    "date_format(t.`fecha_inicio_real`,'%d/%m/%y')",
    "date_format(t.`fecha_fin_real`,'%d/%m/%y')",
    "c2.`nombre`",
    "t.observaciones",
    "s.nro_sitio",
    "s.nro_subsitio",
    "p.nro",
    "p.nombre",
    "date_format(t.`fecha_inicio_estimada`,'%Y%m%d')",
    "date_format(t.`fecha_fin_estimada`,'%Y%m%d')",
    "date_format(t.`fecha_inicio_real`,'%Y%m%d')",
    "date_format(t.`fecha_fin_real`,'%Y%m%d')",
    "tt.id",
    "CASE WHEN t.fecha_inicio_real IS NOT NULL AND t.fecha_inicio_real <> '0000-00-00' THEN 'Si' ELSE 'No' END",
    $sqlIdEntregable,
    $sqlNroEntregable,
    'emp.empresa'
];

$from = " FROM `tareas` t
          INNER JOIN proyectos p    ON p.id   = t.`id_proyecto`
          INNER JOIN sitios s       ON s.id   = p.id_sitio
          INNER JOIN empresas emp ON emp.id = s.id_empresa
          INNER JOIN sectores sec   ON sec.id  = t.`id_sector`
          INNER JOIN tipos_tarea tt ON tt.id   = t.`id_tipo_tarea`
          LEFT  JOIN cuentas c      ON c.id    = t.`id_coordinador`
          LEFT  JOIN cuentas c2     ON c2.id   = t.`id_recurso` ";

[$where, $parametros] = condicionesTareas($_GET);

$colSearchMap = [
    1  => ["campo" => "s.nro_sitio",                                    "tipo" => "texto"],
    2  => ["campo" => "s.nro_subsitio",                                  "tipo" => "texto"],
    3  => ["campo" => "p.nro",                                           "tipo" => "texto"],
    4  => ["campo" => "p.nombre",                                        "tipo" => "texto"],
    5  => ["campo" => "t.estructura",                                    "tipo" => "texto"],
    6  => ["campo" => "sec.sector",                                      "tipo" => "texto"],
    7  => ["campo" => "tt.tipo",                                         "tipo" => "texto"],
    8  => ["campo" => "c2.nombre",                                       "tipo" => "texto"],
    9  => ["campo" => "c.nombre",                                        "tipo" => "texto"],
    10 => ["campo" => "t.observaciones",                                 "tipo" => "texto"],
    11 => ["campo" => "date_format(t.`fecha_inicio_estimada`,'%d/%m/%y')", "tipo" => "fecha"],
    12 => ["campo" => "date_format(t.`fecha_fin_estimada`,'%d/%m/%y')",    "tipo" => "fecha"],
    13 => ["campo" => "date_format(t.`fecha_inicio_real`,'%d/%m/%y')",     "tipo" => "fecha"],
    14 => ["campo" => "date_format(t.`fecha_fin_real`,'%d/%m/%y')",        "tipo" => "fecha"],
    15 => ["campo" => "IF(date_format(t.`fecha_fin_real`,'%d/%m/%y') != '00/00/00','Si','No')", "tipo" => "texto"],
    16 => ["campo" => "CASE WHEN t.fecha_inicio_real IS NOT NULL AND t.fecha_inicio_real <> '0000-00-00' THEN 'Si' ELSE 'No' END", "tipo" => "texto"],
    17 => ["campo" => $sqlNroEntregable, "tipo" => "texto"],
];

$camposBusqueda = [1 => campoEmpresaListado('emp.empresa')];
foreach ($colSearchMap as $indice => $campo) {
    $camposBusqueda[$indice + 1] = $campo['campo'];
}
aplicarBusquedaListado($camposBusqueda, $where, $parametros);

$colOrderMap = [
    1  => 's.nro_sitio',
    2  => 's.nro_subsitio',
    3  => 'p.nro',
    4  => 'p.nombre',
    5  => 't.estructura',
    6  => 'sec.sector',
    7  => 'tt.tipo',
    8  => 'c2.nombre',
    9  => 'c.nombre',
    10 => 't.observaciones',
    11 => 't.fecha_inicio_estimada',
    12 => 't.fecha_fin_estimada',
    13 => 't.fecha_inicio_real',
    14 => 't.fecha_fin_real',
    15 => 't.fecha_fin_real',
    16 => 't.fecha_inicio_real',
    17 => $sqlNroEntregable,
];

$ordenesPermitidos = ["t.id asc", "t.id desc", "tt.tipo asc", "tt.tipo desc"];
$ordenSQL = in_array($orden, $ordenesPermitidos) ? $orden : "t.id asc";

if (
    isset($_GET['order'][0]['column']) &&
    isset($_GET['order'][0]['dir'])
) {
    $orderColIdx = intval($_GET['order'][0]['column']);
    $orderDir    = ($_GET['order'][0]['dir'] === 'desc') ? 'DESC' : 'ASC';

    if ($orderColIdx === 1) {
        $ordenSQL = 'emp.empresa ' . $orderDir;
    } elseif (isset($colOrderMap[$orderColIdx - 1])) {
        $ordenSQL = $colOrderMap[$orderColIdx - 1] . ' ' . $orderDir;
    }
}

$countSql        = "SELECT COUNT(t.`id`) AS Total $from WHERE t.anulado = 0 AND p.anulado = 0";
$total           = $pdo->query($countSql)->fetch()['Total'];

$queryFiltered   = "SELECT COUNT(t.`id`) AS recordsFiltered $from WHERE $where";
$resFilterLength = $pdo->prepare($queryFiltered);
$resFilterLength->execute($parametros);
$recordsFiltered = (int)$resFilterLength->fetchColumn();

$campos = implode(",", $fields);
$length = max(1, min(1000, $length));
$start = max(0, $start);
$sql = "SELECT $campos $from WHERE $where ORDER BY $ordenSQL, t.id LIMIT $length OFFSET $start";
$st = $pdo->prepare($sql);
$st->execute($parametros);

if ($st) {
    while ($row = $st->fetch(PDO::FETCH_NUM)) {

        $completadaTexto = ($row[10] != '00/00/00' && $row[10] != null) ? "Si" : "No";
        $iniciadaTexto = $row[22];
        $idEntregable = (int)($row[23] ?? 0);
        $nroEntregable = (string)($row[24] ?? '');
        $tipoTareaId = (int)$row[21];
        $tituloEntregable = [5 => 'Ver Cómputo', 12 => 'Ver Lista de Corte', 24 => 'Ver Packing List'][$tipoTareaId] ?? 'Ver entregable';
        $paginaEntregable = [5 => 'verDetalleComputo.php', 12 => 'verListaCorte.php', 24 => 'verPackingList.php'][$tipoTareaId] ?? '';
        $nroEntregableHtml = '';
        if ($idEntregable > 0 && $nroEntregable !== '' && $paginaEntregable !== '') {
            $nroEntregableHtml = '<a href="' . $paginaEntregable . '?id=' . $idEntregable . '" target="_blank" title="' . $tituloEntregable . '"><i class="fa fa-file-text-o" style="margin-right: 5px;"></i>' . htmlspecialchars($nroEntregable, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
        }

    $row = array_map('escaparHtml', $row);
    $aContactos[] = [
      $row[0],
      empresaEnColumna($row[25]),
            $row[13],
            $row[14],
            $row[15],
            $row[16],
            $row[3],
            $row[4],
            $row[5],
            $row[11],
            $row[6],
            $row[12],
            '<span style="display:none;">' . $row[17] . '</span>' . $row[7],
            '<span style="display:none;">' . $row[18] . '</span>' . $row[8],
            '<span style="display:none;">' . $row[19] . '</span>' . $row[9],
            '<span style="display:none;">' . $row[20] . '</span>' . $row[10],
            $completadaTexto,
            $iniciadaTexto,
            $nroEntregableHtml,
        ];
    }

    Database::disconnect();

    echo json_encode([
        'draw'            => $draw,
        'recordsTotal'    => $total,
        'recordsFiltered' => $recordsFiltered,
        'data'            => $aContactos,
    ]);

} else {
    echo json_encode([
        'draw'            => $draw,
        'recordsTotal'    => 0,
        'recordsFiltered' => 0,
        'data'            => [],
        'error'           => implode(' | ', $pdo->errorInfo()),
    ]);
}
