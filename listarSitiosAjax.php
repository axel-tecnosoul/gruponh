<?php
require 'config.php';
require 'database.php';
require_once __DIR__ . '/gestionComercial.php';

$pdo = Database::connect();
[$desde, $parametros] = consultaSitios(filtrosSitios($_GET));
$campos = [
    's.id', 'e.empresa', 's.nro_sitio', 's.nro_subsitio', 's.nombre', 's.activo',
    'cue.nombre', "COALESCE(CONVERT(p.nombre USING utf8mb4), CONCAT('País pendiente (', s.id_pais, ')'))",
    'prov.provincia', 'loc.localidad', 's.direccion'
];
$orden = [];
foreach ((array)($_GET['order'] ?? []) as $criterio) {
    $indice = filter_var($criterio['column'] ?? null, FILTER_VALIDATE_INT);
    if ($indice !== false && isset($campos[$indice])) {
        $direccion = 'ASC';
        if (($criterio['dir'] ?? '') === 'desc') {
            $direccion = 'DESC';
        }
        $orden[] = $campos[$indice] . ' ' . $direccion;
    }
}
$orden[] = 's.id';
$inicio = max(0, (int)($_GET['start'] ?? 0));
$cantidad = max(1, min(1000, (int)($_GET['length'] ?? 10)));
$total = (int)$pdo->query('SELECT COUNT(*) FROM sitios')->fetchColumn();
$conteo = $pdo->prepare('SELECT COUNT(*)' . $desde);
$conteo->execute($parametros);
$filtrados = (int)$conteo->fetchColumn();
$consulta = $pdo->prepare('SELECT ' . implode(', ', $campos) . $desde . ' ORDER BY ' . implode(', ', $orden) . " LIMIT $cantidad OFFSET $inicio");
$consulta->execute($parametros);
$datos = [];
while ($fila = $consulta->fetch(PDO::FETCH_NUM)) {
    $fila = array_map('escaparHtml', $fila);
    $fila[1] = empresaEnColumna($fila[1]);
    $fila[5] = (int)$fila[5];
    $datos[] = $fila;
}
Database::disconnect();
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'draw' => (int)($_GET['draw'] ?? 0),
    'data' => $datos,
    'recordsTotal' => $total,
    'recordsFiltered' => $filtrados
]);
