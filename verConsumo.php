<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

if (!tienePermiso(314)) {
  http_response_code(403);
  exit('Acceso denegado.');
}

$volver = 'listarConsumos.php';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
  header('Location: ' . $volver);
  exit;
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$consulta = $pdo->prepare("SELECT DATE_FORMAT(c.fecha, '%d/%m/%Y') AS fecha, c.descripcion,
    c.id_orden_trabajo_revision, c.nro_revision, c.anulado, u.usuario,
    DATE_FORMAT(c.fecha_hora_alta, '%d/%m/%Y %H:%i') AS alta,
    ot.nro_orden_trabajo, ot.titulo
  FROM consumos c
  LEFT JOIN ordenes_trabajo ot ON ot.id = c.id_orden_trabajo_revision
  LEFT JOIN usuarios u ON u.id = c.id_usuario
  WHERE c.id = ?");
$consulta->execute([$id]);
$consumo = $consulta->fetch(PDO::FETCH_ASSOC);
if (!$consumo) {
  Database::disconnect();
  header('Location: ' . $volver);
  exit;
}

$consulta = $pdo->prepare("SELECT d.id, m.codigo, m.concepto, c.nro_colada,
    d.situacion, d.cantidad, um.unidad_medida, d.observacion
  FROM consumos_detalle d
  LEFT JOIN materiales m ON m.id = d.id_material
  LEFT JOIN coladas c ON c.id = d.id_colada
  LEFT JOIN unidades_medida um ON um.id = d.id_unidad_medida
  WHERE d.id_consumo = ?
  ORDER BY d.id");
$consulta->execute([$id]);
$filas = $consulta->fetchAll(PDO::FETCH_ASSOC);
Database::disconnect();

$estado = 'Activo';
if ($consumo['anulado']) {
  $estado = 'Anulado';
}
$orden = $consumo['nro_orden_trabajo'];
if ($orden === null && $consumo['id_orden_trabajo_revision'] !== null) {
  $orden = 'ID ' . $consumo['id_orden_trabajo_revision'];
}
$ubicacion = 'Ver Consumo';
$cabecera = [
  'Fecha' => $consumo['fecha'],
  'Estado' => $estado,
  'Orden de trabajo' => $orden,
  'Título de la orden' => $consumo['titulo'],
  'Fecha de alta' => $consumo['alta'],
  'Usuario' => $consumo['usuario'],
  'Revisión' => $consumo['nro_revision'],
  'Descripción' => $consumo['descripcion']
];
$tituloDetalle = 'Detalle del consumo';
$columnas = [
  'id' => 'ID',
  'codigo' => 'Código',
  'concepto' => 'Material',
  'nro_colada' => 'Colada',
  'situacion' => 'Situación',
  'cantidad' => 'Cantidad',
  'unidad_medida' => 'Medida',
  'observacion' => 'Observación'
];
require __DIR__ . '/vistaDetalleStock.php';
