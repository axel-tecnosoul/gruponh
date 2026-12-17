<?php
    require("config.php");
    if (empty($_SESSION['user'])) {
        header("Location: index.php");
        die("Redirecting to index.php");
    }

    require 'database.php';
    require_once __DIR__ . '/FacturacionARCA.php';

    $id = !empty($_GET['id']) ? (int)$_GET['id'] : null;

    if (null == $id) {
        header("Location: listarFacturasVenta.php");
        exit;
    }

    $pdo = Database::connect();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $condicionAutorizada = FacturacionARCA::condicionFacturaAutorizadaSQL('fv');
    $q = $pdo->prepare("SELECT fv.id_estado, fv.pagada, $condicionAutorizada AS autorizada FROM facturas_venta fv WHERE fv.id = ?");
    $q->execute([$id]);
    $data = $q->fetch(PDO::FETCH_ASSOC);

    if (!$data) {
        Database::disconnect();
        header("Location: listarFacturasVenta.php");
        exit;
    }

    if ($data['id_estado'] != 3) {
        Database::disconnect();
        header("Location: listarFacturasVenta.php?error=" . urlencode("Solo se pueden marcar como pagadas facturas definitivas."));
        exit;
    }

    if ((int)$data['autorizada'] !== 1) {
        Database::disconnect();
        header("Location: listarFacturasVenta.php?error=" . urlencode("Solo se pueden marcar como pagadas facturas autorizadas por ARCA en el ambiente actual."));
        exit;
    }

    if ($data['pagada'] == 1) {
        Database::disconnect();
        header("Location: listarFacturasVenta.php?error=" . urlencode("Esta factura ya fue pagada."));
        exit;
    }

    $q = $pdo->prepare("UPDATE facturas_venta fv SET fv.pagada = 1 WHERE fv.id = ? AND fv.id_estado = 3 AND fv.pagada = 0 AND $condicionAutorizada");
    $q->execute([$id]);
    if ($q->rowCount() !== 1) {
        Database::disconnect();
        header("Location: listarFacturasVenta.php?error=" . urlencode("No se pudo marcar la factura como pagada. Actualice el listado."));
        exit;
    }

    $sql = "INSERT INTO logs(fecha_hora, id_usuario, detalle_accion, modulo, link) VALUES (now(),?,'Factura de Venta marcada como pagada ID #$id','Facturas de Venta','verFacturaVenta.php?id=$id')";
    $q = $pdo->prepare($sql);
    $q->execute(array($_SESSION['user']['id']));

    Database::disconnect();
    header("Location: listarFacturasVenta.php");
