<?php
require("config.php");
if (empty($_SESSION['user'])) {
  header("Location: index.php");
  die("Redirecting to index.php");
}
require 'database.php';
require_once 'calculoExportacionBejerman.php';
require_once 'FacturacionARCA.php';

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$ids = [];
if (isset($_GET['ids'])) {
  if (!is_string($_GET['ids']) || !preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', $_GET['ids'])) {
    http_response_code(400);
    exit('La selección de comprobantes no es válida.');
  }
  $ids = array_values(array_unique(array_map('intval', explode(',', $_GET['ids']))));
}

$idFilter = '';
$params = [];
$tiposFactura = implode(',', array_map('intval', array_keys(FacturacionARCA::tiposFacturaVenta())));
$extraFilter = " AND fv.id_estado = 3
    AND IF(fv.id_tipo_comprobante >= 1001, fv.id_tipo_comprobante - 1000, fv.id_tipo_comprobante) IN ($tiposFactura)
    AND EXISTS (
      SELECT 1 FROM comprobantes_arca ca
      WHERE ca.id_factura_venta = fv.id
        AND ca.homologacion = 0
        AND ca.estado = 'autorizado'
        AND ca.cae REGEXP '^[0-9]{14}$'
        AND ca.tipo_comprobante = IF(fv.id_tipo_comprobante >= 1001, fv.id_tipo_comprobante - 1000, fv.id_tipo_comprobante)
        AND ca.numero_comprobante IS NOT NULL
        AND fv.numero = CONCAT(LPAD(ca.punto_venta, GREATEST(4, CHAR_LENGTH(ca.punto_venta)), '0'), '-', LPAD(ca.numero_comprobante, 8, '0'))
    ) ";
if ($ids) {
  $placeholders = implode(',', array_fill(0, count($ids), '?'));
  $idFilter = " AND fv.id IN ($placeholders) ";
  $params = $ids;
} else {
  $extraFilter .= ' AND fv.exportada = 0 ';
}

$zipPath = null;
try {
  // Cabeceras de facturas
  $qCab = $pdo->prepare("SELECT fv.id, tc.descripcion AS tipo, tc.codigo AS codigo_tipo, fv.numero,
                              cu.nombre, cu.cuit, e.empresa,
                              DATE_FORMAT(fv.fecha_emitida,'%Y%m%d') as fe,
                              fv.total, fv.iva, fv.otros
                       FROM facturas_venta fv
                       INNER JOIN arca_tipos_comprobante tc ON tc.codigo = IF(fv.id_tipo_comprobante >= 1001, fv.id_tipo_comprobante - 1000, fv.id_tipo_comprobante)
                       INNER JOIN cuentas cu ON cu.id = fv.id_cuenta_destino
                       INNER JOIN empresas e ON e.id = fv.id_empresa
                       WHERE 1 $extraFilter $idFilter
                       ORDER BY fv.id");
  $qCab->execute($params);
  $facturas = $qCab->fetchAll(PDO::FETCH_ASSOC);

  if (empty($facturas)) {
    throw new RuntimeException('No hay facturas definitivas autorizadas en producción para exportar.');
  }
  if ($ids && count($facturas) !== count($ids)) {
    throw new RuntimeException('La selección contiene comprobantes inexistentes, que no son facturas o sin autorización de producción. No se exportó ninguno.');
  }

  // Todos los items de todas las facturas
  $qDet = $pdo->prepare("SELECT fv.id as factura_id, d.cantidad, d.subtotal, d.tasa_iva,
                              COALESCE(d.descripcion, cc.descripcion, '') as descripcion_det,
                              CONCAT(s.nro_sitio, '-', s.nro_subsitio, '-', p.nro) as proyecto_det
                       FROM facturas_venta fv
                       INNER JOIN facturas_venta_detalle d ON d.id_factura_venta = fv.id
                       LEFT JOIN conceptos_contables cc ON cc.id = d.id_concepto_contable
                       LEFT JOIN proyectos p ON p.id = fv.id_proyecto
                       LEFT JOIN sitios s ON s.id = p.id_sitio
                       WHERE 1 $extraFilter $idFilter
                       ORDER BY fv.id, d.id");
  $qDet->execute($params);
  $itemsRaw = $qDet->fetchAll(PDO::FETCH_ASSOC);

  // Todas las retenciones de todas las facturas
  $qRet = $pdo->prepare("SELECT fv.id as factura_id, r.monto, COALESCE(r.regimen_text, r.codigo, r.articulo, '') AS regimen
                       FROM facturas_venta fv
                       INNER JOIN facturas_venta_retenciones r ON r.id_factura_venta = fv.id
                       WHERE 1 $extraFilter $idFilter
                       ORDER BY fv.id");
  $qRet->execute($params);
  $retsRaw = $qRet->fetchAll(PDO::FETCH_ASSOC);

  // Agrupar items y retenciones por factura_id
  $itemsPorFactura = [];
  foreach ($itemsRaw as $r) {
    $itemsPorFactura[$r['factura_id']][] = $r;
  }
  $retsPorFactura = [];
  foreach ($retsRaw as $r) {
    $retsPorFactura[$r['factura_id']][] = $r;
  }

  $hCab = [];
  $hItems = [];
  $hReg = [];

  $totalItems = 0;
  $totalRets = 0;

  foreach ($facturas as $f) {
    $idFactura = $f['id'];
    $tipo = $f['tipo'] ?? 'FC';
    // La letra se deriva del tipo (la tabla letras_comprobante fue eliminada).
    $letra = letraComprobanteDesdeTipo($tipo, $f['codigo_tipo']);
    $tipoLetra = str_pad(substr($tipo, 0, 2) . $letra, 4);
    $numero = str_pad($f['numero'] ?? '', 12, '0', STR_PAD_LEFT);
    $fecha = $f['fe'] ?? date('Ymd');
    $codEmpresa = str_pad(substr(preg_replace('/[^A-Za-z0-9]/', '', $f['empresa'] ?? ''), 0, 6), 6);
    $prefix = $tipoLetra . $numero . str_repeat(' ', 8) . $fecha . $codEmpresa;

    // Cabecera
    $razonSocial = str_pad(mb_substr($f['nombre'] ?? '', 0, 40), 40);
    $cuit = str_pad(preg_replace('/[^0-9]/', '', $f['cuit'] ?? ''), 15, '0', STR_PAD_LEFT);
    $total = str_pad(number_format($f['total'] ?? 0, 2, '.', ''), 18, ' ', STR_PAD_LEFT);
    $cabLine = $prefix . $razonSocial . $cuit . str_repeat(' ', 60) . $fecha . str_repeat(' ', 6) . $total . str_repeat(' ', 260) . $total;
    $hCab[] = str_pad($cabLine, 610) . PHP_EOL;

    // Items
    $items = $itemsPorFactura[$idFactura] ?? [];
    try {
      $importesItems = calcularItemsBejerman($items, in_array($letra, ['C', 'E'], true), $f['iva'], $f['otros'], $f['total']);
    } catch (RuntimeException $error) {
      throw new RuntimeException('Factura de venta #' . $idFactura . ': ' . $error->getMessage(), 0, $error);
    }
    foreach ($items as $indice => $det) {
      $totalItems++;
      $descDet = str_pad(mb_substr(($det['proyecto_det'] ? $det['proyecto_det'] . ' ' : '') . ($det['descripcion_det'] ?? ''), 0, 35), 35);
      $cantidad = str_pad(number_format($det['cantidad'] ?? 0, 2, '.', ''), 12, ' ', STR_PAD_LEFT);
      $itemSubtotal = $importesItems[$indice]['subtotal_centavos'] / 100;
      $subtotal = str_pad(number_format($itemSubtotal, 2, '.', ''), 18, ' ', STR_PAD_LEFT);
      $tasaDet = str_pad(number_format($importesItems[$indice]['tasa'], 2, '.', ''), 8, ' ', STR_PAD_LEFT);
      $ivaDet = str_pad(number_format($importesItems[$indice]['iva_centavos'] / 100, 2, '.', ''), 12, ' ', STR_PAD_LEFT);
      $totalDet = str_pad(number_format($itemSubtotal, 2, '.', ''), 18, ' ', STR_PAD_LEFT);
      $itemLine = $prefix . $descDet . $cantidad . str_repeat(' ', 13) . '0.00' . str_repeat(' ', 56) . $subtotal . $tasaDet . '    0.00     ' . $ivaDet . str_repeat(' ', 12) . '0.00' . str_repeat(' ', 6) . $totalDet . str_repeat(' ', 12) . '0.00' . str_repeat(' ', 12) . '0.00' . str_repeat(' ', 12) . '0.00' . str_repeat(' ', 16) . '0.001' . str_repeat(' ', 14) . '0.00' . str_repeat(' ', 34) . $totalDet;
      $hItems[] = str_pad($itemLine, 548) . PHP_EOL;
    }

    // Retenciones
    $rets = $retsPorFactura[$idFactura] ?? [];
    foreach ($rets as $ret) {
      $totalRets++;
      $regimen = str_pad(substr(preg_replace('/[^A-Za-z0-9]/', '', $ret['regimen'] ?? ''), 0, 8), 8);
      $montoReg = str_pad(number_format($ret['monto'] ?? 0, 2, '.', ''), 14, ' ', STR_PAD_LEFT);
      $regLine = $prefix . $regimen . $montoReg . str_repeat(' ', 14) . '0.00';
      $hReg[] = str_pad($regLine, 78) . PHP_EOL;
    }
  }

  // El ZIP debe estar completo y legible antes de marcar los comprobantes.
  $archivos = [
    'VCabecer.txt' => implode('', $hCab),
    'VItems.txt' => implode('', $hItems),
    'VRegEsp.txt' => implode('', $hReg),
  ];
  $zipPath = tempnam(sys_get_temp_dir(), 'ventas_bejerman_');
  if ($zipPath === false) {
    $zipPath = null;
    throw new RuntimeException('No se pudo preparar el archivo de exportación.');
  }
  $zip = new ZipArchive();
  if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('No se pudo crear el archivo de exportación.');
  }
  foreach ($archivos as $nombre => $contenido) {
    if (!$zip->addFromString($nombre, $contenido)) {
      $zip->close();
      throw new RuntimeException('No se pudo incorporar un archivo a la exportación.');
    }
  }
  if (!$zip->close()) {
    throw new RuntimeException('No se pudo finalizar el archivo de exportación.');
  }
  $verificacion = new ZipArchive();
  if ($verificacion->open($zipPath, ZipArchive::CHECKCONS) !== true) {
    throw new RuntimeException('No se pudo verificar el archivo de exportación.');
  }
  foreach ($archivos as $nombre => $contenido) {
    if ($verificacion->getFromName($nombre) !== $contenido) {
      $verificacion->close();
      throw new RuntimeException('El contenido del archivo de exportación no es válido.');
    }
  }
  $verificacion->close();
  $contenidoZip = file_get_contents($zipPath);
  if ($contenidoZip === false || $contenidoZip === '') {
    throw new RuntimeException('No se pudo leer el archivo de exportación.');
  }

  $idsExportados = array_map('intval', array_column($facturas, 'id'));
  $marcas = implode(',', array_fill(0, count($idsExportados), '?'));
  $pdo->beginTransaction();
  $verificar = $pdo->prepare("SELECT fv.id FROM facturas_venta fv WHERE fv.id IN ($marcas) $extraFilter FOR UPDATE");
  $verificar->execute($idsExportados);
  if (count($verificar->fetchAll(PDO::FETCH_COLUMN)) !== count($idsExportados)) {
    throw new RuntimeException('Los comprobantes cambiaron durante la exportación. Vuelva a intentarlo.');
  }
  $actualizar = $pdo->prepare("UPDATE facturas_venta SET exportada = 1 WHERE id IN ($marcas)");
  $actualizar->execute($idsExportados);
  $pdo->commit();

  if (ob_get_level() > 0) {
    ob_clean();
  }
  header('Content-Type: application/zip');
  header('Content-Disposition: attachment; filename="facturas_venta_bejerman.zip"');
  header('Content-Length: ' . strlen($contenidoZip));
  header('Pragma: public');
  echo $contenidoZip;
} catch (Throwable $error) {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  http_response_code(500);
  error_log('Error al exportar ventas a Bejerman: ' . $error->getMessage());
  echo 'Error al exportar: ' . escaparHtml($error->getMessage());
} finally {
  if ($zipPath !== null && is_file($zipPath) && !unlink($zipPath)) {
    error_log('No se pudo eliminar el archivo temporal de exportación a Bejerman.');
  }
}

exit;
