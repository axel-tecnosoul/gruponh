<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';

if (!tienePermiso(313)) {
  http_response_code(403);
  exit('Acceso denegado.');
}

$volver = 'listarColadas.php';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
  header('Location: ' . $volver);
  exit;
}

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$consulta = $pdo->prepare("SELECT c.nro_colada, c.es_origen, c.cod_fabricante, c.adjunto,
    DATE_FORMAT(c.fecha, '%d/%m/%Y') AS fecha, m.codigo, m.concepto,
    ca.categoria, p.nombre AS proveedor, oc.nro_oc
  FROM coladas c
  LEFT JOIN materiales m ON m.id = c.id_material
  LEFT JOIN categorias ca ON ca.id = m.id_categoria
  LEFT JOIN cuentas p ON p.id = c.id_proveedor
  LEFT JOIN compras oc ON oc.id = c.id_compra
  WHERE c.id = ?");
$consulta->execute([$id]);
$colada = $consulta->fetch(PDO::FETCH_ASSOC);
if (!$colada) {
  Database::disconnect();
  header('Location: ' . $volver);
  exit;
}

// El ingreso puede vincular la colada directamente o como origen de una interna.
$consulta = $pdo->prepare("SELECT d.id_ingreso, d.nro_colada_interna, d.cantidad, d.saldo,
    um.unidad_medida, DATE_FORMAT(i.fecha_hora, '%d/%m/%Y') AS fecha
  FROM ingresos_detalle d
  LEFT JOIN ingresos i ON i.id = d.id_ingreso
  LEFT JOIN unidades_medida um ON um.id = d.id_unidad_medida
  WHERE d.id_colada = ? OR d.id_colada_origen = ?
  ORDER BY d.id_ingreso, d.id");
$consulta->execute([$id, $id]);
$filas = $consulta->fetchAll(PDO::FETCH_ASSOC);
Database::disconnect();

$esOrigen = 'No';
if ($colada['es_origen']) {
  $esOrigen = 'Sí';
}
$ubicacion = 'Ver Colada';
$cabecera = [
  'Nro. de colada' => $colada['nro_colada'],
  'Fecha' => $colada['fecha'],
  'Código' => $colada['codigo'],
  'Material' => $colada['concepto'],
  'Categoría' => $colada['categoria'],
  'Código de fabricante' => $colada['cod_fabricante'],
  'Proveedor' => $colada['proveedor'],
  'Nro. OC' => $colada['nro_oc'],
  'Colada de origen' => $esOrigen,
  'Certificado adjunto' => $colada['adjunto']
];
$tituloDetalle = 'Ingresos asociados';
$columnas = [
  'id_ingreso' => 'ID de ingreso',
  'fecha' => 'Fecha',
  'nro_colada_interna' => 'Colada interna',
  'cantidad' => 'Cantidad',
  'saldo' => 'Saldo',
  'unidad_medida' => 'Medida'
];
require __DIR__ . '/vistaDetalleStock.php';
