<?php
require("config.php");
if (empty($_SESSION['user'])) {
    header("Location: index.php");
    die("Redirecting to index.php");
}
require 'database.php';
$prod = isset($_REQUEST['prod']) ? (int)$_REQUEST['prod'] : null;
$prodQuery = $prod ? '?prod=' . $prod : '';
$prodParam = $prod ? '&prod=' . $prod : '';

$id_lista_corte_conjunto = null;
if (!empty($_GET['id_lista_corte_conjunto'])) {
  $id_lista_corte_conjunto = $_REQUEST['id_lista_corte_conjunto'];
}

if (null==$id_lista_corte_conjunto) {
  header("Location: listarListasCorte.php$prodQuery");
}

if (!empty($_POST)) {
  // validacion AJAX de posicion libre
  if (!empty($_POST['validar_posicion'])) {
    $pdo = Database::connect();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $posicion = trim($_POST['posicion']);
    $id_material = trim($_POST['id_material']);
    $ancho = trim($_POST['ancho']);
    $largo = trim($_POST['largo']);
    $diametro = trim($_POST['diametro']);

    $sqlProyecto = "SELECT lc.id_proyecto FROM listas_corte_conjuntos lcc JOIN listas_corte lc ON lcc.id_lista_corte = lc.id WHERE lcc.id = ?";
    $qProyecto = $pdo->prepare($sqlProyecto);
    $qProyecto->execute([$id_lista_corte_conjunto]);
    $id_proyecto = $qProyecto->fetchColumn();

    $id_posicion_ajax = trim($_POST['id_posicion'] ?? 0);

    $sqlNum = "SELECT pos.id_material, pos.ancho, pos.largo, pos.diametro FROM lista_corte_posiciones pos JOIN listas_corte_conjuntos lcc ON pos.id_lista_corte_conjunto = lcc.id JOIN listas_corte lc ON lcc.id_lista_corte = lc.id WHERE lc.id_proyecto = ? AND pos.posicion = ? AND pos.id != ? AND lc.id_estado_lista_corte IN (1,2,3,4,5,8) LIMIT 1";
    $qNum = $pdo->prepare($sqlNum);
    $qNum->execute([$id_proyecto, $posicion, $id_posicion_ajax]);
    $dataNum = $qNum->fetch(PDO::FETCH_ASSOC);

    Database::disconnect();

    if (!empty($dataNum)) {
      if ($dataNum['id_material'] != $id_material || $dataNum['ancho'] != $ancho || $dataNum['largo'] != $largo || floatval($dataNum['diametro']) != floatval($diametro)) {
        echo json_encode(['ok' => false, 'error' => "El número de Posición $posicion ya existe con otro material o medidas en el proyecto"]);
        exit;
      }
    }

    echo json_encode(['ok' => true]);
    exit;
  }

  // insert data
  $pdo = Database::connect();
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

  $modoDebug=0;

  if ($modoDebug==1) {
    $pdo->beginTransaction();
    var_dump($_POST);
    var_dump($_FILES);
  }

  $nombre_posicion=trim($_POST['nombre_posicion']);
  $id_material=trim($_POST['id_material']);
  $cantidad_posicion=trim($_POST['cantidad_posicion']);
  $largo=trim($_POST['largo']);
  $ancho=trim($_POST['ancho']);
  $marca=trim($_POST['marca']);
  $peso=trim($_POST['peso']);
  $observaciones=trim($_POST['observaciones'] ?? '');
  $peso_calculado_posicion=0;
  // Normalizamos el diámetro para evitar diferencias entre 0 y cadena vacía
  $diametro = isset($_POST['diametro']) && $_POST['diametro'] !== '' ? trim($_POST['diametro']) : 0;

  $procesosSeleccionados = $_POST['proceso'] ?? [];
  $id_terminacion = $_POST['id_terminacion'] ?? null;

  if (empty($procesosSeleccionados) && empty($id_terminacion)) {
    Database::disconnect();
    header("Location: nuevaListaCortePosiciones.php?error_proceso=1&id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
    exit;
  }

  // Validación de dimensiones según el tipo de material
  if (!empty($id_material)) {
    $sqlVal = "SELECT concepto FROM materiales WHERE id = ?";
    $qVal = $pdo->prepare($sqlVal);
    $params = [$id_material];
    $qVal->execute($params);
    $conceptoMat = (string)$qVal->fetchColumn();

    if ($modoDebug == 1) {
      // Generar y mostrar la consulta “real”
      $fullSql = debugQuery($pdo, $sqlVal, $params);
      echo $fullSql . "<br><br>";
      echo "Concepto material: " . $conceptoMat . "<br><br>";
    }

    if (stripos($conceptoMat, 'Chapa') === 0) {
      if (!is_numeric($ancho) || $ancho <= 0 || !is_numeric($largo) || $largo <= 0) {
        Database::disconnect();
        header("Location: nuevaListaCortePosiciones.php?error_medidas=1&id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
        exit;
      }
    } else {
      if (!is_numeric($largo) || $largo <= 0) {
        Database::disconnect();
        header("Location: nuevaListaCortePosiciones.php?error_medidas=1&id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
        exit;
      }
    }
  }

  // El peso unitario se calcula siempre en el servidor, sin confiar en el
  // valor que pueda enviar el navegador.
  $peso_calculado_posicion = calcularPesoUnitarioPosicion($peso, $largo, $ancho, $conceptoMat ?? '');

  if (!empty($_POST['btn3'])) {
    //editar posicion
    $id_lista_corte_posicion=$_POST['btn3'];

    $sql = "SELECT pos.cantidad, id_material, id_lista_corte_conjunto, id_lista_corte FROM lista_corte_posiciones pos INNER JOIN listas_corte_conjuntos lcc ON pos.id_lista_corte_conjunto=lcc.id WHERE pos.id = ?";
    $q = $pdo->prepare($sql);
    $params = [$id_lista_corte_posicion];
    $q->execute($params);
    $data = $q->fetch(PDO::FETCH_ASSOC);
    $id_lista_corte=$data['id_lista_corte'];
    $id_lista_corte_conjunto=$data['id_lista_corte_conjunto'];

    if ($modoDebug == 1) {
      // Generar y mostrar la consulta “real”
      $fullSql = debugQuery($pdo, $sql, $params);
      echo $fullSql . "<br><br>";
      var_dump($data);
    }

    /*$sql = "UPDATE listas_corte_conjuntos set peso = peso - (SELECT peso_metro * ? FROM materiales WHERE id = ?) where id = ?";
    $q = $pdo->prepare($sql);
    $q->execute([$data['cantidad'],$data['id_material'],$id_lista_corte_conjunto]);*/

    //recalculo de colada y calidad del nuevo material
    $idColada = null;
    $sql = "SELECT col.id FROM coladas col inner join compras com on com.id = col.id_compra inner join pedidos p on p.id = com.id_pedido inner join computos c on c.id = p.id_computo inner join tareas t on t.id = c.id_tarea inner join proyectos pr on pr.id = t.id_proyecto inner join listas_corte lc on lc.id_proyecto = pr.id inner join listas_corte_conjuntos lcc on lcc.id_lista_corte = lc.id WHERE col.id_material = ? and lcc.id = ? ";
    $qCol = $pdo->prepare($sql);
    $params = [$id_material,$id_lista_corte_conjunto];
    $qCol->execute($params);
    $dataCol = $qCol->fetch(PDO::FETCH_ASSOC);
    if (!empty($dataCol['id'])) {
      $idColada = $dataCol['id'];
    }

    if ($modoDebug == 1) {
      // Generar y mostrar la consulta “real”
      $fullSql = debugQuery($pdo, $sql, $params);
      echo $fullSql . "<br><br>";
      var_dump($dataCol);
    }

    $calidad = null;
    if (!empty($id_material)) {
      $sqlM = " SELECT calidad from materiales where id = ?";
      $qM = $pdo->prepare($sqlM);
      $qM->execute([$id_material]);
      $dataM = $qM->fetch(PDO::FETCH_ASSOC);
      $calidad = $dataM['calidad'];
    }
    //obtener el id_proyecto del conjunto actual
    $sqlProyecto = "SELECT lc.id_proyecto FROM listas_corte_conjuntos lcc JOIN listas_corte lc ON lcc.id_lista_corte = lc.id WHERE lcc.id = ?";
    $qProyecto = $pdo->prepare($sqlProyecto);
    $qProyecto->execute([$id_lista_corte_conjunto]);
    $id_proyecto = $qProyecto->fetchColumn();

    //validación del número de posición a nivel de proyecto
    $sqlNum = "SELECT pos.id_material, pos.ancho, pos.largo, pos.diametro FROM lista_corte_posiciones pos JOIN listas_corte_conjuntos lcc ON pos.id_lista_corte_conjunto = lcc.id JOIN listas_corte lc ON lcc.id_lista_corte = lc.id WHERE lc.id_proyecto = ? AND pos.posicion = ? AND pos.id != ? AND lc.id_estado_lista_corte IN (1,2,3,4,5,8) LIMIT 1";
    $qNum = $pdo->prepare($sqlNum);
    $params = [$id_proyecto, $nombre_posicion, $id_lista_corte_posicion];
    $qNum->execute($params);
    $dataNum = $qNum->fetch(PDO::FETCH_ASSOC);

    if ($modoDebug == 1) {
      // Generar y mostrar la consulta “real”
      $fullSql = debugQuery($pdo, $sqlNum, $params);
      echo $fullSql . "<br><br>";
      var_dump($dataNum);
    }

    if (!empty($dataNum)) {
      if (
        $dataNum['id_material'] != $id_material ||
        $dataNum['ancho'] != $ancho ||
        $dataNum['largo'] != $largo ||
        floatval($dataNum['diametro']) != floatval($diametro)
      ) {
        Database::disconnect();
        header("Location: nuevaListaCortePosiciones.php?error_numero=".urlencode($nombre_posicion)."&id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
        exit;
      }
    }


    if ($modoDebug==1) {
      $q->debugDumpParams();
      echo "<br><br>Afe: ".$q->rowCount();
      echo "<br><br>";
    }

    $sql = "UPDATE lista_corte_posiciones set id_material=?, largo=?, ancho=?, marca=?, peso=?, peso_calculado_posicion=?, diametro=?, id_colada=?, calidad=?, observaciones=? where id = ?";
    $q = $pdo->prepare($sql);
    $q->execute([$id_material,$largo,$ancho,$marca,$peso,$peso_calculado_posicion,$diametro,$idColada,$calidad,$observaciones,$id_lista_corte_posicion]);

    if(isset($cantidad_posicion) and isset($nombre_posicion)){
      $sql = "UPDATE lista_corte_posiciones set cantidad=?, posicion=? where id = ?";
      $q = $pdo->prepare($sql);
      $q->execute([$cantidad_posicion,$nombre_posicion,$id_lista_corte_posicion]);

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }
    }

    if ($modoDebug==1) {
      $q->debugDumpParams();
      echo "<br><br>Afe: ".$q->rowCount();
      echo "<br><br>";
    }

    $sql = "DELETE from lista_corte_procesos WHERE id_lista_corte_posicion = ?";
    $q = $pdo->prepare($sql);
    $q->execute([$id_lista_corte_posicion]);

    //pasamos los procesos a un nuevo array y le agregamos el id_terminación que lo manejamos como un proceso mas
    $procesos = $procesosSeleccionados;
    if (!empty($id_terminacion)) {
      $procesos[] = $id_terminacion;
    }

    if ($modoDebug==1) {
      var_dump($procesos);
    }

    foreach ($procesos as $key => $id_proceso) {
      $observacionProceso="";

      $sql = "INSERT INTO lista_corte_procesos (id_lista_corte_posicion, id_tipo_proceso, id_estado_lista_corte_proceso, observaciones) VALUES (?,?,1,?)";
      $q = $pdo->prepare($sql);
      $q->execute([$id_lista_corte_posicion,$id_proceso,$observacionProceso]);

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }
    }

    recalcularPesoConjunto($pdo, (int)$id_lista_corte_conjunto);

    if ($modoDebug==1) {
      $q->debugDumpParams();
      echo "<br><br>Afe: ".$q->rowCount();
      echo "<br><br>";
    }

    $sql = "INSERT INTO logs(fecha_hora, id_usuario, detalle_accion,modulo,link) VALUES (now(),?,'Modificación de posición ID #$id_lista_corte_posicion en conjunto de lista de corte','Listas de Corte','')";
    $q = $pdo->prepare($sql);
    $q->execute(array($_SESSION['user']['id']));

    if ($modoDebug==1) {
      $q->debugDumpParams();
      echo "<br><br>Afe: ".$q->rowCount();
      echo "<br><br>";
    }

    if ($modoDebug==1) {
      $pdo->rollBack();
      die();
    } else {
      Database::disconnect();
      header("Location: nuevaListaCortePosiciones.php?id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
      /*if (!empty($_POST['btn2'])) {
        header("Location: nuevoConjuntoListaCorte.php?id_lista_corte=".$id_lista_corte.$prodParam);
      } else {
        header("Location: nuevaListaCortePosiciones.php?id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
      }*/
    }

  }else{
    //insertar posicion
    $idColada = null;
    //$sql = "SELECT col.id FROM coladas col inner join compras com on com.id = col.id_compra inner join pedidos p on p.id = com.id_pedido inner join computos c on c.id = p.id_computo inner join tareas t on t.id = c.id_tarea inner join proyectos pr on pr.id = t.id_proyecto inner join listas_corte_revisiones lcr on lcr.id_proyecto = pr.id inner join listas_corte_conjuntos lcc on lcc.id_lista_corte = lcr.id WHERE col.id_material = ? and lcc.id = ? ";
    $sql = "SELECT col.id FROM coladas col inner join compras com on com.id = col.id_compra inner join pedidos p on p.id = com.id_pedido inner join computos c on c.id = p.id_computo inner join tareas t on t.id = c.id_tarea inner join proyectos pr on pr.id = t.id_proyecto inner join listas_corte lc on lc.id_proyecto = pr.id inner join listas_corte_conjuntos lcc on lcc.id_lista_corte = lc.id WHERE col.id_material = ? and lcc.id = ? ";
    $q = $pdo->prepare($sql);
    $q->execute([$_POST['id_material'],$id_lista_corte_conjunto]);
    $data = $q->fetch(PDO::FETCH_ASSOC);
    if (!empty($data['id'])) {
      $idColada = $data['id'];
    }

    if ($modoDebug == 1) {
      // Generar y mostrar la consulta “real”
      $fullSql = debugQuery($pdo, $sql, $params);
      echo $fullSql . "<br><br>";
      var_dump($data);
    }

    $calidad = null;
    if (!empty($id_material)) {
      $sqlM = " SELECT calidad from materiales where id = ?";
      $qM = $pdo->prepare($sqlM);
      $qM->execute([$id_material]);
      $dataM = $qM->fetch(PDO::FETCH_ASSOC);
      $calidad = $dataM['calidad'];
    }
    //obtener el id_proyecto del conjunto actual
    $sqlProyecto = "SELECT lc.id_proyecto FROM listas_corte_conjuntos lcc JOIN listas_corte lc ON lcc.id_lista_corte = lc.id WHERE lcc.id = ?";
    $qProyecto = $pdo->prepare($sqlProyecto);
    $qProyecto->execute([$id_lista_corte_conjunto]);
    $id_proyecto = $qProyecto->fetchColumn();

    //validación del número de posición a nivel de proyecto
    $sqlNum = "SELECT pos.id_material, pos.ancho, pos.largo, pos.diametro FROM lista_corte_posiciones pos JOIN listas_corte_conjuntos lcc ON pos.id_lista_corte_conjunto = lcc.id JOIN listas_corte lc ON lcc.id_lista_corte = lc.id WHERE lc.id_proyecto = ? AND pos.posicion = ? AND lc.id_estado_lista_corte IN (1,2,3,4,5,8) LIMIT 1";
    $qNum = $pdo->prepare($sqlNum);
    $params = [$id_proyecto, $nombre_posicion];
    $qNum->execute($params);
    $dataNum = $qNum->fetch(PDO::FETCH_ASSOC);

    if ($modoDebug == 1) {
      // Generar y mostrar la consulta “real”
      $fullSql = debugQuery($pdo, $sqlNum, $params);
      echo $fullSql . "<br><br>";
      var_dump($dataNum);
    }

    if (!empty($dataNum)) {
      if (
        $dataNum['id_material'] != $id_material ||
        $dataNum['ancho'] != $ancho ||
        $dataNum['largo'] != $largo ||
        floatval($dataNum['diametro']) != floatval($diametro)
      ) {
        Database::disconnect();
        header("Location: nuevaListaCortePosiciones.php?error_numero=".urlencode($nombre_posicion)."&id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
        exit;
      }
    }

	
	  //validacion de repetido
	  $sqlP = " SELECT count(*) cant from lista_corte_posiciones where posicion = ? and id_lista_corte_conjunto = ? AND id_material = ? AND cantidad = ? AND largo = ? AND ancho = ? AND marca = ? AND peso = ? AND diametro = ?";// AND id_colada = ? AND calidad = ?
    $qP = $pdo->prepare($sqlP);
    $params = [$nombre_posicion,$id_lista_corte_conjunto,$id_material,$cantidad_posicion,$largo,$ancho,$marca,$peso,$diametro];//,$idColada,$calidad
    //echo debugQuery($pdo, $sqlP, $params);
    $qP->execute($params);
    $dataP = $qP->fetch(PDO::FETCH_ASSOC);
    
    if ($dataP['cant'] == 0) {
      
      $sql = "INSERT INTO lista_corte_posiciones (id_lista_corte_conjunto, id_material, posicion, cantidad, largo, ancho, marca, peso, peso_calculado_posicion, finalizado, id_colada, diametro, calidad, observaciones) VALUES (?,?,?,?,?,?,?,?,?,0,?,?,?,?)";
      $q = $pdo->prepare($sql);
      $q->execute([$id_lista_corte_conjunto,$id_material,$nombre_posicion,$cantidad_posicion,$largo,$ancho,$marca,$peso,$peso_calculado_posicion,$idColada,$diametro,$calidad,$observaciones]);
      $id_posicion = $pdo->lastInsertId();

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }
      
      //pasamos los procesos a un nuevo array y le agregamos el id_terminación que lo manejamos como un proceso mas
      $procesos = $procesosSeleccionados;
      if (!empty($id_terminacion)) {
        $procesos[] = $id_terminacion;
      }

      if ($modoDebug==1) {
        var_dump($procesos);
      }
      
      foreach ($procesos as $key => $id_proceso) {
        $observacionProceso="";

        $sql = "INSERT INTO lista_corte_procesos (id_lista_corte_posicion, id_tipo_proceso, id_estado_lista_corte_proceso, observaciones) VALUES (?,?,1,?)";
        $q = $pdo->prepare($sql);
        $q->execute([$id_posicion,$id_proceso,$observacionProceso]);

        if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
        }
      }

      recalcularPesoConjunto($pdo, (int)$id_lista_corte_conjunto);

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }

      $idComputoDetalle = 0;
      //$sql = "SELECT cd.id idComputoDetalle from computos_detalle cd inner join materiales m on m.id = cd.id_material inner join computos c on c.id = cd.id_computo inner join tareas t on t.id = c.id_tarea inner join proyectos p on p.id = t.id_proyecto inner join listas_corte_revisiones lcr on lcr.id_proyecto = p.id inner join listas_corte_conjuntos lcc on lcc.id_lista_corte = lcr.id where cd.cancelado = 0 and lcc.id = ? and m.id = ?";
      $sql = "SELECT cd.id idComputoDetalle from computos_detalle cd inner join materiales m on m.id = cd.id_material inner join computos c on c.id = cd.id_computo inner join tareas t on t.id = c.id_tarea inner join proyectos p on p.id = t.id_proyecto inner join listas_corte lc on lc.id_proyecto = p.id inner join listas_corte_conjuntos lcc on lcc.id_lista_corte = lc.id where cd.cancelado = 0 and lcc.id = ? and m.id = ?";
      $q = $pdo->prepare($sql);
      $q->execute([$id_lista_corte_conjunto,$_POST['id_material']]);
      $data = $q->fetch(PDO::FETCH_ASSOC);
      $idComputoDetalle = $data['idComputoDetalle'];

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }
        
      $sql = "UPDATE computos_detalle set comprado = comprado + ?, reservado = reservado - ?  where id = ?";
      $q = $pdo->prepare($sql);
      $q->execute([$_POST['cantidad_posicion'],$_POST['cantidad_posicion'],$idComputoDetalle]);

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }
        
      $sql = "INSERT INTO logs (fecha_hora, id_usuario, detalle_accion,modulo,link) VALUES (now(),?,'Nueva Posición ID #$id_posicion de Concepto en Conjunto de Lista de Corte','Listas de Corte','')";
      $q = $pdo->prepare($sql);
      $q->execute(array($_SESSION['user']['id']));

      if ($modoDebug==1) {
        $q->debugDumpParams();
        echo "<br><br>Afe: ".$q->rowCount();
        echo "<br><br>";
      }
        
      if ($modoDebug==1) {
        $pdo->rollBack();
        die();
      } else {
        Database::disconnect();
        if (!empty($_POST['btn2'])) {
          $sql = "SELECT id_lista_corte FROM listas_corte_conjuntos WHERE id = ? ";
          $q = $pdo->prepare($sql);
          $q->execute([$id_lista_corte_conjunto]);
          $data = $q->fetch(PDO::FETCH_ASSOC);

          header("Location: nuevaListaCorteConjuntos.php?modo=update&id_lista_corte=".$data["id_lista_corte"].$prodParam);
        } else {
          header("Location: nuevaListaCortePosiciones.php?id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
        }
      }
    } else {
      header("Location: nuevaListaCortePosiciones.php?error_repetido=1&id_lista_corte_conjunto=".$id_lista_corte_conjunto.$prodParam);
    }
      
    
  }
  
}

//$id_lista_corte_conjunto=$_GET['id_lista_corte_conjunto'];
$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sql = "SELECT lcc.nombre, lcc.cantidad AS cantidad_conjunto, lcc.id_lista_corte, lc.id_estado_lista_corte, lc.id AS id_lista_corte_revision, lc.id_proyecto, lc.numero, lc.nro_revision FROM listas_corte_conjuntos lcc INNER JOIN listas_corte lc ON lcc.id_lista_corte=lc.id WHERE lcc.id = ? ";
$q = $pdo->prepare($sql);
$q->execute([$id_lista_corte_conjunto]);
$data = $q->fetch(PDO::FETCH_ASSOC);

$descripcionProyecto = getDescripcionProyecto($pdo, $data["id_proyecto"]);

Database::disconnect();?>

<!DOCTYPE html>
<html lang="en">
  <head>
    <?php include('head_forms.php');?>
    <link rel="stylesheet" type="text/css" href="assets/css/select2.css">
    <link rel="stylesheet" type="text/css" href="assets/css/datatables.css">
  </head>
  <body>
    <!-- Loader ends-->
    <!-- page-wrapper Start-->
    <div class="page-wrapper">
      <?php include('header.php');?>
      <!-- Page Header Start-->
      <div class="page-body-wrapper">
        <?php include('menu.php');?>
        <!-- Page Sidebar Start-->
        <!-- Right sidebar Ends-->
        <div class="page-body"><?php
          $ubicacion="Nueva Posicion";
          include_once("head_page.php");?>
          <!-- Container-fluid starts-->
          <div class="container-fluid">
            <div class="row">
              <div class="col-sm-12">
                <div class="card">
                  <div class="card-header">
                    <h5>Posiciones para el Conjunto <?=$data['nombre']?> LC Nº <?=$data['numero']?> - Rev <?=$data['nro_revision']?><?=$descripcionProyecto?>
                      &nbsp;&nbsp;<?php
                      /*if (!empty(tienePermiso(331))) {?>
                        <a href="nuevoPosicionListaCorte.php?id_lista_corte_conjunto=<?=$id_lista_corte_conjunto?>"><img src="img/icon_alta.png" width="24" height="25" border="0" alt="Nueva Posicion" title="Nueva Posicion"></a>&nbsp;&nbsp;<?php
                      }*/
                      if (!empty(tienePermiso(329))) {?>
                        <!-- <a href="#" id="link_modificar_posicion"><img src="img/icon_modificar.png" width="24" height="25" border="0" alt="Modificar" title="Modificar"></a>&nbsp;&nbsp; -->
                        <img src="img/icon_modificar.png" id="link_modificar_posicion" style="cursor: pointer;" width="24" height="25" border="0" alt="Modificar" title="Modificar">&nbsp;&nbsp;<?php
                      }
                      if (!empty(tienePermiso(330))) {?>
                        <a href="#" id="link_eliminar_posicion" data-id=""><img src="img/icon_baja.png" width="24" height="25" border="0" alt="Eliminar" title="Eliminar"></a>&nbsp;&nbsp;<?php
                      }
                      /*if (!empty(tienePermiso(331))) {?>
                        <a href="#" id="link_nueva_posicion"><img src="img/edit3.png" width="24" height="25" border="0" alt="Nueva Posición" title="Nueva Posición"></a>&nbsp;&nbsp;<?php
                      }*/?>
                      <a href="#" data-toggle="modal" data-target="#modalPosicionesProyecto"><img src="img/eye.png" width="24" height="15" border="0" alt="Ver todas las posiciones" title="Ver todas las posiciones"></a>&nbsp;&nbsp;
                    </h5>
                  </div>
                  <form class="form theme-form" role="form" method="post" action="nuevaListaCortePosiciones.php?id_lista_corte_conjunto=<?=$id_lista_corte_conjunto?><?= $prodParam ?>">
                    <input type="hidden" name="prod" value="<?= $_REQUEST['prod'] ?? '' ?>">
                    <div class="card-body">
                      <div class="row">
                        <div class="form-group col-12">
                          <div class="dt-ext table-responsive">
                            <table class="display" id="dataTables-example667">
                              <thead>
                                <tr>
                                  <th class="d-none">ID</th>
                                  <th>Posicion</th>
                                  <th>Cantidad</th>
                                  <th>Material</th>
                                  <th>Ancho</th>
                                  <th>Largo</th>
                                  <th>Diametro</th>
                                  <th>Marca</th>
                                  <th>Peso posición (kg)</th>
                                  <th>Procesos</th>
                                  <th>Observaciones</th>
                                </tr>
                              </thead>
                              <tbody><?php
                                $pesoTotal = 0;
                                $pesoPosicion = 0;
                                $pdo = Database::connect();
                                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                                
                                $sql = " SELECT pos.id, pos.posicion, pos.cantidad, m.concepto, pos.id_material, pos.ancho, pos.largo, pos.diametro, pos.marca, pos.peso, pos.peso_calculado_posicion, pos.observaciones, GROUP_CONCAT(tp.tipo SEPARATOR ',') AS procesos, GROUP_CONCAT(tp.id SEPARATOR ',') AS id_procesos, pos.finalizado FROM lista_corte_posiciones pos inner join materiales m on m.id = pos.id_material LEFT JOIN lista_corte_procesos lcp ON lcp.id_lista_corte_posicion=pos.id LEFT JOIN tipos_procesos tp ON lcp.id_tipo_proceso=tp.id WHERE pos.id_lista_corte_conjunto = ".$id_lista_corte_conjunto." GROUP BY pos.id ";
                                foreach ($pdo->query($sql) as $row) {
                                  $pesoUnitario = pesoUnitarioDesdePosicion($row, $row["concepto"]);
                                  $pesoPosicion = calcularPesoPosicion($row, $row["concepto"]);
                                  $pesoTotal += $pesoPosicion;?>
                                  <tr data-peso="<?=$row["peso"]?>" data-peso-calculado="<?=$pesoUnitario?>" data-observaciones="<?=htmlspecialchars($row["observaciones"] ?? '', ENT_QUOTES)?>">
                                    <td class="d-none"><?=$row["id"]?></td>
                                    <td><?=$row["posicion"]?></td>
                                    <td><?=$row["cantidad"]?></td>
                                    <td data-id="<?=$row["id_material"]?>"><?=$row["concepto"]?></td>
                                    <td><?=$row["ancho"]?></td>
                                    <td><?=$row["largo"]?></td>
                                    <td><?=$row["diametro"]?></td>
                                    <td><?=$row["marca"]?></td>
                                    <td><?=number_format($pesoPosicion,2,',','.')?></td>
                                    <td data-id="<?=$row["id_procesos"]?>"><?=$row["procesos"]?></td>
                                    <td><?=htmlspecialchars($row["observaciones"] ?? '')?></td>
                                  </tr><?php
                                }
                                $pesoTotalConjunto = round($pesoTotal * numeroListaCorte($data["cantidad_conjunto"]), 2);
                                Database::disconnect();?>
                              </tbody>
                            </table>
                            <div class="mt-2 mb-3">
                              <b class="d-block">PESO TOTAL CONJUNTO:&nbsp;<?= number_format($pesoTotalConjunto, 2, ",", ".") ?>&nbsp;kgs</b>
                              <small class="text-muted d-block">Incluye la cantidad de posiciones y la cantidad de conjuntos (<?= numeroListaCorte($data["cantidad_conjunto"]) ?>).</small>
                            </div>
                          </div>
                        </div>
                      </div>
                      <div class="row">
                        <div class="form-group col-2">
                          <label>Posicion(*)</label>
                          <input name="nombre_posicion" type="text" maxlength="99" autofocus class="form-control nombre_posicion" required="required" value=""><?php
                          if (!empty($_GET['error_repetido'])) {
                            echo "<font color='red'><b>El nombre de Posición utilizado ya está en uso</b></font>";
                          }
                          if (!empty($_GET['error_numero'])) {
                            $posError = ($_GET['error_numero'] !== '1') ? ' ' . htmlspecialchars($_GET['error_numero']) : '';
                            echo "<font color='red'><b>El número de Posición{$posError} ya existe con otro material o medidas en el proyecto</b></font>";
                          }?>
                          <span id="error_posicion" style="color:red;font-weight:bold;display:none;"></span>
                        </div>
                        <div class="form-group col-2">
                          <label>Cantidad(*)</label>
                          <input name="cantidad_posicion" type="number" step="0.01" min="0.01" maxlength="99" class="form-control cantidad_posicion" required="required" value="">
                        </div>
                        <div class="form-group col-8">
                          <label>Concepto(*)</label><br>
                          <select name="id_material" class="js-example-basic-single id_material" required="required">
                            <option value="">Seleccione...</option><?php
                            $pdo = Database::connect();
                            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                            //$sqlZon = "SELECT distinct m.id, m.codigo, m.concepto, c.nro_computo, max(c.nro_revision) from computos_detalle cd inner join materiales m on m.id = cd.id_material inner join computos c on c.id = cd.id_computo inner join tareas t on t.id = c.id_tarea inner join proyectos p on p.id = t.id_proyecto inner join listas_corte lc on lc.id_proyecto = p.id inner join listas_corte_conjuntos lcc on lcc.id_lista_corte = lc.id where lcc.id = ".$id_lista_corte_conjunto." GROUP BY m.id, m.codigo, m.concepto, c.nro_computo ";
							              //$sqlZon = "SELECT `id`, `concepto`, `codigo` FROM `materiales` WHERE anulado = 0 "; //que traiga los conceptos 
                            $sqlZon = "SELECT cd.id AS id_computo_detalle, c.id AS id_computo, m.id AS id_material, m.codigo, m.concepto, c.nro AS nro_computo, c.nro_revision FROM listas_corte_conjuntos lcc JOIN listas_corte lc ON lcc.id_lista_corte=lc.id JOIN proyectos p ON lc.id_proyecto=p.id JOIN tareas t ON t.id_proyecto=p.id JOIN computos c ON c.id_tarea=t.id JOIN computos_detalle cd ON cd.id_computo=c.id JOIN materiales m ON cd.id_material=m.id WHERE lcc.id=$id_lista_corte_conjunto AND c.id_estado IN (3,4,5) ORDER BY m.concepto";
							              $q = $pdo->prepare($sqlZon);
                            $q->execute();
                            while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {?>
                              <option value='<?=$fila['id_material']?>'><?=$fila['concepto']." (".$fila['codigo'].") - Computo N° ".$fila['nro_computo']. " Rev. ".$fila['nro_revision']?></option><?php
                            }
                            Database::disconnect();?>
                          </select>
                        </div>
                      </div>
                      <div class="row">
                        <div class="form-group col-2">
                          <label>Ancho (En mm)</label>
                          <input name="ancho" type="number" step="0.01" maxlength="99" class="form-control ancho" value="">
                          <?php if (!empty($_GET['error_medidas'])) { echo "<font color='red'><b>Complete las medidas requeridas para el material seleccionado</b></font>"; } ?>
                        </div>
                        <div class="form-group col-2">
                          <label>Largo (En mm)</label>
                          <input name="largo" type="number" step="0.01" maxlength="99" class="form-control largo" value="">
                        </div>
                        <div class="form-group col-2">
                          <label>Diametro (En mm)</label>
                          <input name="diametro" type="number" step="0.01" maxlength="99" class="form-control diametro" value="">
                        </div>
                        <div class="form-group col-2">
                          <label>Marca</label>
                          <input name="marca" type="text" maxlength="99" class="form-control marca" value="">
                        </div>
                        <div class="form-group col-2">
                          <label>Peso KG x Metro</label>
                          <span id="pesokg"><input name="peso" type="number" step="0.01" maxlength="99" class="form-control peso" value=""></span>
                        </div>
                        <div class="form-group col-2">
                          <label>Peso estimado calculado</label><br>
                          <span id="pesoCalculado" style="font-weight: bold;font-size: x-large;">0 kg</span>
                          <input type="hidden" name="hiddenPesoCalculado" id="hiddenPesoCalculado" value="0">
                        </div>

                      </div>
                      <div class="row">
                        <div class="form-group col-9">
                          <label>Procesos(*)</label><br><?php
                          $pdo = Database::connect();
                          $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                          $sqlZon = "SELECT id,tipo from tipos_procesos WHERE LENGTH(tipo)<=2";
                          $q = $pdo->prepare($sqlZon);
                          $q->execute();
                          while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
                            $id="proceso_".$fila['id']?>
                            <div class="custom-control custom-checkbox d-inline-block pr-4">
                              <input type="checkbox" name="proceso[]" class="custom-control-input proceso" id="<?=$id?>" value="<?=$fila['id']?>">
                              <label class="custom-control-label" for="<?=$id?>"><?=$fila['tipo']?></label>
                            </div><?php
                          }
                          Database::disconnect();?>
                        </div>
                        <div class="form-group col-3">
                          <label>Terminación(*)</label><br>
                          <select name="id_terminacion" class="js-example-basic-single id_terminacion" required="required">
                            <option value="">Seleccione...</option><?php
                            $pdo = Database::connect();
                            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                            $sqlZon = "SELECT id,tipo from tipos_procesos WHERE LENGTH(tipo)>2";
                            $q = $pdo->prepare($sqlZon);
                            $q->execute();
                            while ($fila = $q->fetch(PDO::FETCH_ASSOC)) {
                              echo "<option value='".$fila['id']."'>".$fila['tipo']."</option>";
                            }
                            Database::disconnect();?>
                          </select>
                        </div>
                        <?php if (!empty($_GET['error_proceso'])) { echo "<div class='col-12'><font color='red'><b>Seleccione al menos un proceso</b></font></div>"; } ?>
                      </div>
                      <div class="row">
                        <div class="form-group col-12">
                          <label>Observaciones</label>
                          <textarea name="observaciones" rows="2" maxlength="2000" class="form-control observaciones" placeholder="Notas u observaciones de la posición"></textarea>
                        </div>
                      </div>
                    </div>
                    <div class="card-footer">
                      <div class="col-12">
                        <button type="submit" value="1" name="btn1" class="btn btn-success addPosicion">Crear y Agregar otra Posicion</button>
                        <button type="submit" value="2" name="btn2" class="btn btn-primary addPosicion">Crear y volver a Conjuntos</button>
                        <button type="submit" value="3" name="btn3" id="editPosicion" class="btn btn-primary d-none">Modificar</button>
                        <button type="button" id="cancelEditPosicion" class="btn btn-danger d-none">Cancelar Modificar</button>
                        <a href='nuevaListaCorteConjuntos.php?modo=update&id_lista_corte=<?=$data["id_lista_corte"]?><?= $prodParam ?>' id="guardarVolver" class="btn btn-danger volverConjuntos">Guardar y volver a Conjuntos</a>
                        <?php if ($data['id_estado_lista_corte'] == 1) { ?>
                        <button class="btn btn-primary" type="button" id="btnEnviarAprobacion">Enviar a aprobación</button>
                        <?php } ?>
                      </div>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          </div>
          <!-- Container-fluid Ends-->
        </div>
        <!-- Modal con todas las posiciones del proyecto -->
        <?php
          $pdoEstados = Database::connect();
          $pdoEstados->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
          $qEstados = $pdoEstados->prepare("SELECT estado FROM estados_lista_corte WHERE id IN (1,2,3,4,5,8) ORDER BY id");
          $qEstados->execute();
          $nombresEstados = $qEstados->fetchAll(PDO::FETCH_COLUMN);
          Database::disconnect();
        ?>
        <div class="modal fade" id="modalPosicionesProyecto" tabindex="-1" role="dialog" aria-labelledby="modalPosicionesProyectoLabel" aria-hidden="true">
          <div class="modal-dialog modal-xl" style="max-width: 80%;" role="document">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title" id="modalPosicionesProyectoLabel">Posiciones del Proyecto <?=$descripcionProyecto?></h5>
                <button class="close" type="button" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">×</span></button>
              </div>
              <div class="modal-body">
                <small class="text-muted">Se toman en cuenta todas las listas de corte en estado: <?= implode(', ', $nombresEstados) ?></small>
                <div class="table-responsive">
                  <table class="table" id="tablaPosicionesProyecto">
                    <thead>
                      <tr>
                        <th style="width:70px;">LC Nº</th>
                        <th style="width:50px;">Rev</th>
                        <th style="width:100px;">Conjunto</th>
                        <th style="width:70px;">Posicion</th>
                        <th style="width:70px;">Cantidad</th>
                        <th style="width:300px;">Material</th>
                        <th style="width:70px;">Ancho</th>
                        <th style="width:70px;">Largo</th>
                        <th style="width:70px;">Diametro</th>
                        <th style="width:70px;">Marca</th>
                        <th style="width:120px;">Procesos</th>
                        <th style="width:100px;">Estado</th>
                      </tr>
                    </thead>
                    <tbody><?php
                      $pdoModal = Database::connect();
                      $pdoModal->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                      $sqlModal = "SELECT lc.numero, lc.nro_revision, lcc.nombre, pos.posicion, pos.cantidad, m.concepto, pos.ancho, pos.largo, pos.diametro, pos.marca, GROUP_CONCAT(tp.tipo SEPARATOR ', ') AS procesos, els.estado
                      FROM listas_corte lc
                        JOIN listas_corte_conjuntos lcc ON lcc.id_lista_corte = lc.id
                        JOIN lista_corte_posiciones pos ON pos.id_lista_corte_conjunto = lcc.id
                        JOIN materiales m ON m.id = pos.id_material
                        LEFT JOIN lista_corte_procesos lcp ON lcp.id_lista_corte_posicion = pos.id
                        LEFT JOIN tipos_procesos tp ON tp.id = lcp.id_tipo_proceso
                        LEFT JOIN estados_lista_corte els ON els.id = lc.id_estado_lista_corte
                      WHERE lc.id_proyecto = ? AND lc.id_estado_lista_corte IN (1,2,3,4,5,8) GROUP BY pos.id ORDER BY lc.numero, lcc.nombre, pos.posicion";
                      $qModal = $pdoModal->prepare($sqlModal);
                      $qModal->execute([$data['id_proyecto']]);
                      while ($rowModal = $qModal->fetch(PDO::FETCH_ASSOC)) {?>
                        <tr>
                          <td><?=$rowModal['numero']?></td>
                          <td><?=$rowModal['nro_revision']?></td>
                          <td><?=$rowModal['nombre']?></td>
                          <td><?=$rowModal['posicion']?></td>
                          <td><?=$rowModal['cantidad']?></td>
                          <td><?=$rowModal['concepto']?></td>
                          <td><?=$rowModal['ancho']?></td>
                          <td><?=$rowModal['largo']?></td>
                          <td><?=$rowModal['diametro']?></td>
                          <td><?=$rowModal['marca']?></td>
                          <td><?=$rowModal['procesos']?></td>
                          <td><?=$rowModal['estado']?></td>
                        </tr><?php
                      }
                      Database::disconnect();?>
                    </tbody>
                  </table>
                </div>
              </div>
              <div class="modal-footer">
                <button class="btn btn-light" type="button" data-dismiss="modal">Cerrar</button>
              </div>
            </div>
          </div>
        </div>
        <!-- Modal Enviar a Aprobación -->
        <div class="modal fade" id="modalEnviarAprobacion" tabindex="-1" role="dialog">
          <div class="modal-dialog" role="document">
            <div class="modal-content">
              <form id="formEnviarAprobacion" method="post" action="enviarAprobacionListaCorte.php?id_lista_corte=<?=$data['id_lista_corte']?><?= $prodParam ?>">
                <input type="hidden" name="prod" value="<?= $_REQUEST['prod'] ?? '' ?>">
                <div class="modal-header">
                  <h5 class="modal-title">Confirmar envío a aprobación</h5>
                  <button type="button" class="close" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                  <p>¿Estás seguro de que quieres enviar esta revisión a aprobación?</p>
                </div>
                <div class="modal-footer">
                  <button type="button" class="btn btn-light" data-dismiss="modal">Cancelar</button>
                  <button type="submit" class="btn btn-primary">Confirmar</button>
                </div>
              </form>
            </div>
          </div>
        </div>
        <!-- Modal para eliminas posiciones -->
        <div class="modal fade" id="eliminarPosicion" tabindex="-1" role="dialog" aria-labelledby="exampleModalConjuntoLabel" aria-hidden="true">
          <div class="modal-dialog" role="document">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title" id="exampleModalConjuntoLabel">Confirmación</h5>
                <button class="close" type="button" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">×</span></button>
              </div>
              <div class="modal-body">¿Está seguro que desea eliminar la posicion?</div>
              <div class="modal-footer">
                <a href="#" class="btn btn-primary">Eliminar</a>
                <button class="btn btn-light" type="button" data-dismiss="modal" aria-label="Close">Volver</button>
              </div>
            </div>
          </div>
        </div>
        <!-- footer start-->
        <?php include("footer.php"); ?>
      </div>
    </div>
    <!-- latest jquery-->
    <script src="assets/js/jquery-3.2.1.min.js"></script>
    <!-- Bootstrap js-->
    <script src="assets/js/bootstrap/popper.min.js"></script>
    <script src="assets/js/bootstrap/bootstrap.js"></script>
    <!-- feather icon js-->
    <script src="assets/js/icons/feather-icon/feather.min.js"></script>
    <script src="assets/js/icons/feather-icon/feather-icon.js"></script>
    <!-- Sidebar jquery-->
    <script src="assets/js/sidebar-menu.js"></script>
    <script src="assets/js/config.js"></script>
    <!-- Plugins JS start-->
    <script src="assets/js/chat-menu.js"></script>
    <script src="assets/js/tooltip-init.js"></script>
    <!-- Plugins JS Ends-->
    <script src="assets/js/datatable/datatables/jquery.dataTables.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.buttons.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/jszip.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.colVis.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/pdfmake.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/vfs_fonts.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.autoFill.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.select.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.bootstrap4.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.html5.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/buttons.print.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.bootstrap4.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.responsive.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/responsive.bootstrap4.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.keyTable.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.colReorder.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.fixedHeader.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.rowReorder.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/dataTables.scroller.min.js"></script>
    <script src="assets/js/datatable/datatable-extension/custom.js"></script>
    <!-- Theme js-->
    <script src="assets/js/script.js"></script>
    <!-- Plugin used-->
    <script src="assets/js/select2/select2.full.min.js"></script>
    <script src="assets/js/select2/select2-custom.js"></script>
    <script>
      $(document).ready(function () {
        var id_estado_lista_corte="<?=$data["id_estado_lista_corte"]?>"
        let cargandoPosicion = false;

        $("select[name='id_material']").on("change", function(){
          if (cargandoPosicion) { return; }
          jsCompletarPeso(this.value);
        });
        // Setup - add a text input to each footer cell
        $('#dataTables-example667 tfoot th').each( function () {
          var title = $(this).text();
          $(this).html( '<input type="text" size="'+title.length+'" size="'+title.length+'" placeholder="'+title+'" />' );
        } );
	      
        var table=$('#dataTables-example667').DataTable({
          stateSave: false,
          responsive: false,
          paging: false,
          searching: false,
          language: {
          "decimal": "",
          "emptyTable": "No hay información",
          "info": "Mostrando _START_ a _END_ de _TOTAL_ Registros",
          "infoEmpty": "Mostrando 0 to 0 of 0 Registros",
          "infoFiltered": "(Filtrado de _MAX_ total registros)",
          "infoPostFix": "",
          "thousands": ",",
          "lengthMenu": "Mostrar _MENU_ Registros",
          "loadingRecords": "Cargando...",
          "processing": "Procesando...",
          "search": "Buscar:",
          "zeroRecords": "No hay resultados",
          "paginate": {
              "first": "Primero",
              "last": "Ultimo",
              "next": "Siguiente",
              "previous": "Anterior"
          }}
        });

        //$('#tablaPosicionesProyecto').DataTable({
        var tablaPosicionesProyecto = $('#tablaPosicionesProyecto').DataTable({
          stateSave: false,
          responsive: true,
          autoWidth: false,
          columnDefs: [
            { width: '70px', targets: [0,1,3,4,6,7,8,9] },
            { width: '100px', targets: [2,10] },
            { width: '80px', targets: [11] },
            { width: '300px', targets: [5] }
          ],
          language: {
          "decimal": "",
          "emptyTable": "No hay información",
          "info": "Mostrando _START_ a _END_ de _TOTAL_ Registros",
          "infoEmpty": "Mostrando 0 to 0 of 0 Registros",
          "infoFiltered": "(Filtrado de _MAX_ total registros)",
          "infoPostFix": "",
          "thousands": ",",
          "lengthMenu": "Mostrar _MENU_ Registros",
          "loadingRecords": "Cargando...",
          "processing": "Procesando...",
          "search": "Buscar:",
          "zeroRecords": "No hay resultados",
          "paginate": {
              "first": "Primero",
              "last": "Ultimo",
              "next": "Siguiente",
              "previous": "Anterior"
          }}
        });

        $('#modalPosicionesProyecto').on('shown.bs.modal', function () {
          tablaPosicionesProyecto.columns.adjust();
        });
 
        //$('#dataTables-example667').find("tbody tr td").not(":last-child").on( 'click', function () {
        $(document).on("click","#dataTables-example667 tbody tr td", function(){
          
          var t=$(this).parent();
          //t.parent().find("tr").removeClass("selected");

          let id_posicion=t.find("td:first-child").html();
          let nro_revision = t.find("td:nth-child(3)").html();
          if(t.hasClass('selected')){
            deselectRow(t);
            // $("#link_modificar_posicion").attr("href","#");
            $("#link_eliminar_posicion").data("id","");
            $("#link_ver_posicion_lc").attr("href","#");
          }else{
            table.rows().nodes().each( function (rowNode, index) {
              $(rowNode).removeClass("selected");
            });
            selectRow(t);
            // $("#link_modificar_posicion").attr("href","modificarPosicionListaCorte_old.php?id="+id_posicion);
            $("#link_modificar_posicion").on("click",function(){
              let posicion = t.find("td:nth-child(2)").html();
              let cantidad = t.find("td:nth-child(3)").html();
              let id_material = t.find("td:nth-child(4)").data("id");
              let ancho = t.find("td:nth-child(5)").html();
              let largo = t.find("td:nth-child(6)").html();
              let diametro = t.find("td:nth-child(7)").html();
              let marca = t.find("td:nth-child(8)").html();
              let pesoKgM = t.data("peso");
              let observaciones = t.data("observaciones") ?? "";
              let procesos = t.find("td:nth-child(10)").data("id");
              console.log(procesos);
              //let aProcesos = procesos.split(",");
              let aProcesos = String(procesos ?? '').split(',').filter(Boolean)

              let disablePosicion=false
              if(id_estado_lista_corte>1){
                disablePosicion=true
              }
              $("input[name='nombre_posicion']").val(posicion).attr("readonly",disablePosicion)
              $("input[name='cantidad_posicion']").val(cantidad).attr("readonly",disablePosicion)
              cargandoPosicion = true;
              $("select[name='id_material']").val(id_material).trigger('change');
              $("input[name='ancho']").val(ancho).focus()
              $("input[name='largo']").val(largo)
              $("input[name='diametro']").val(diametro)
              $("input[name='marca']").val(marca)
              $("input[name='peso']").val(pesoKgM)
              $("textarea[name='observaciones']").val(observaciones)
              $("input[name='proceso[]']").each(function(){
                this.checked=false;
                if (aProcesos.includes(this.value)) {
                  this.checked=true;
                }
              })
              var id_terminacion = $('select[name="id_terminacion"] option').map(function() {
                if (aProcesos.includes($(this).val())) {
                  return $(this).val()
                }
              }).get();
              $("select[name='id_terminacion']").val(id_terminacion).trigger('change');
              cargandoPosicion = false;
              calcularPesoMaterial();

              $("#editPosicion").val(id_posicion)
              if($("#editPosicion").hasClass("d-none")){
                $(".addPosicion").toggleClass("d-none")
                $("#editPosicion").toggleClass("d-none")
                $("#cancelEditPosicion").toggleClass("d-none")
                $("#guardarVolver").toggleClass("d-none")
              }
            })
            //$("#link_eliminar_posicion").attr("href","eliminarPosicionListaCorte.php?id="+id_posicion);
            $("#link_eliminar_posicion").data("id",id_posicion);
            $("#link_ver_posicion_lc").attr("href","verPosicionConjuntoListaCorte.php?id="+id_posicion);
          }
        });

        $("input[name='largo'], input[name='ancho'], input[name='peso'], input[name='cantidad_posicion']").on("input change", calcularPesoMaterial);
        $("select[name='id_material']").on("input change", calcularPesoMaterial);

        $("#link_eliminar_posicion").on("click",function(){
          let id_posicion=$(this).data("id")
          if(id_posicion!="" && id_posicion>0){
            let modal=$("#eliminarPosicion")
            modal.modal("show")
            modal.find(".modal-footer a").attr("href","eliminarPosicionListaCorte.php?id="+id_posicion)
          }
        });

        $("#cancelEditPosicion").on("click",function(){
          $("input[name='nombre_posicion']").val("").attr("readonly",false)
          $("input[name='cantidad_posicion']").val("").attr("readonly",false)
          $("select[name='id_material']").val("").trigger('change');
          $("input[name='ancho']").val("")
          $("input[name='largo']").val("")
          $("input[name='diametro']").val("")
          $("input[name='marca']").val("")
          $("input[name='peso']").val("")
          $("textarea[name='observaciones']").val("")
          $("input[name='proceso[]']").each(function(){
            this.checked=false;
          })
          $("select[name='id_terminacion']").val("").trigger('change');
          calcularPesoMaterial();

          $(".addPosicion").toggleClass("d-none")
          $("#editPosicion").toggleClass("d-none")
          $("#editPosicion").val("")
          $("#cancelEditPosicion").toggleClass("d-none")
          $("#guardarVolver").toggleClass("d-none")
        })

        var posicionValida = true;

        $("input[name='nombre_posicion']").on('blur', function() {
          var posicion = $(this).val();
          var id_material = $("select[name='id_material']").val();
          if (!posicion) { posicionValida = true; $("#error_posicion").hide(); return; }

          $.ajax({
            type: "POST",
            url: window.location.pathname + window.location.search,
            data: {
              validar_posicion: 1,
              posicion: posicion,
              id_material: id_material || '',
              ancho: $("input[name='ancho']").val() || '0',
              largo: $("input[name='largo']").val() || '0',
              diametro: $("input[name='diametro']").val() || '0',
              id_posicion: $("#editPosicion").val() || 0
            },
            dataType: 'json',
            success: function(resp) {
              if (resp.ok) {
                $("#error_posicion").hide().text('');
                posicionValida = true;
              } else {
                $("#error_posicion").show().text(resp.error);
                posicionValida = false;
              }
            }
          });
        });

        $('#btnEnviarAprobacion').on('click', function(){
          var nombre = $("input[name='nombre_posicion']").val();
          var cantidad = $("input[name='cantidad_posicion']").val();
          var material = $("select[name='id_material']").val();
          var observaciones = $("textarea[name='observaciones']").val();
          if(nombre !== "" || cantidad !== "" || material !== "" || observaciones !== ""){
            alert("No se puede enviar a aprobación si hay datos sin guardar.");
            return false;
          }
          $('#modalEnviarAprobacion').modal('show');
        });

        $("button[name='btn2']").on("click", function(e){
          e.preventDefault();
          const form = $(this).closest('form');
          if(!conjuntoTieneMarcas()){
            if(confirm('El conjunto no tiene marcas. ¿Desea agregar?')){
              return;
            }
          }
          form.find("input[name='btn2']").remove();
          form.append('<input type="hidden" name="btn2" value="2">');
          form.submit();
        });

        $(".volverConjuntos").on('click', function(e){
          e.preventDefault();
          const nombre = $("input[name='nombre_posicion']").val();
          const cantidad = $("input[name='cantidad_posicion']").val();
          const material = $("select[name='id_material']").val();
          const ancho = $("input[name='ancho']").val();
          const largo = $("input[name='largo']").val();
          const diametro = $("input[name='diametro']").val();
          const marca = $("input[name='marca']").val();
          const peso = $("input[name='peso']").val();
          const observaciones = $("textarea[name='observaciones']").val();
          const procesos = $("input[name='proceso[]']:checked").length;
          const terminacion = $("select[name='id_terminacion']").val();
          const tieneDatos = nombre !== "" || cantidad !== "" || material !== "" || ancho !== "" || largo !== "" || diametro !== "" || marca !== "" || peso !== "" || observaciones !== "" || procesos > 0 || terminacion !== "";
          if(tieneDatos){
            alert("No se puede guardar y volver si hay datos sin crear.");
            return;
          }
          const url = $(this).attr('href');
          if(!conjuntoTieneMarcas()){
            if(confirm('El conjunto no tiene marcas. ¿Desea agregar?')){
              return;
            }
          }
          window.location.href = url;
        });

        $("form.theme-form").on("submit", function(e){
          if (!posicionValida) {
            alert('Corrija el número de posición antes de guardar.');
            e.preventDefault();
            return;
          }

          const procesos = $("input[name='proceso[]']:checked").length;
          //const terminacion = $("select[name='id_terminacion']").val();
          //if (procesos === 0 && (!terminacion || terminacion === "")) {
          if (procesos === 0) {
            alert('Seleccione al menos un proceso');
            e.preventDefault();
            return;
          }

          const tipoMaterial = $("select[name='id_material'] option:selected").text().trim();
          const largo = parseFloat(String($("input[name='largo']").val()).replace(',', '.'));
          const ancho = parseFloat(String($("input[name='ancho']").val()).replace(',', '.'));
          let errores = [];

          if (tipoMaterial.startsWith("Chapa")) {
            if (!isFinite(ancho) || ancho <= 0) { errores.push('el ancho'); }
            if (!isFinite(largo) || largo <= 0) { errores.push('el largo'); }
          } else {
            if (!isFinite(largo) || largo <= 0) { errores.push('el largo'); }
          }

          if (errores.length > 0) {
            alert('Debe especificar ' + errores.join(' y ') + ' de la posición.');
            e.preventDefault();
          }
        });
      });

      function conjuntoTieneMarcas() {
        let tiene = false;
        $('#dataTables-example667 tbody tr').each(function(){
          const marca = $(this).find('td').eq(7).text().trim();
          if(marca !== ''){
            tiene = true;
            return false;
          }
        });
        return tiene;
      }

      function calcularPesoMaterial() {
        const tipoMaterial = $("select[name='id_material'] option:selected").text().trim(); // "Chapa", "Perfil", "Caño", etc.
        const largoRaw = $("input[name='largo']").val();
        const anchoRaw = $("input[name='ancho']").val();
        const pesoRaw  = $("input[name='peso']").val();

        // Permite coma decimal y convierte a número
        const largo = parseFloat(String(largoRaw).replace(',', '.'));   // mm
        const ancho = parseFloat(String(anchoRaw).replace(',', '.'));   // mm
        const peso  = parseFloat(String(pesoRaw ).replace(',', '.'));   // kg/m (lineal) o kg/m² (chapa)

        // Helper para redondear a 2 decimales sin problemas de flotantes
        const r2 = (n) => Math.round(n * 100) / 100;

        let pesoCalculado = 0;

        // Validaciones mínimas
        if (!isFinite(largo) || !isFinite(peso)) {
          pesoCalculado = 0;
        } else if (tipoMaterial.startsWith("Chapa")) {
          // Chapa: cálculo por área = (largo * ancho) en m²
          if (!isFinite(ancho)) {
            pesoCalculado = 0; // falta ancho para chapa
          } else {
            const area_m2 = (largo / 1000) * (ancho / 1000);
            pesoCalculado = r2(area_m2 * peso); // kg (peso es kg/m²)
          }
        } else if (tipoMaterial.startsWith("Perfil") || tipoMaterial.startsWith("Caño")) {
          // Perfil / Caño: cálculo lineal; se IGNORA el ancho
          const largo_m = largo / 1000;
          pesoCalculado = r2(largo_m * peso); // kg (peso es kg/m)
        } else {
          // Otros tipos: por defecto, lineal (si querés otro comportamiento, ajustá acá)
          const largo_m = largo / 1000;
          pesoCalculado = r2(largo_m * peso);
        }

        const cantidad = parseFloat(String($("input[name='cantidad_posicion']").val()).replace(',', '.'));
        const pesoTotal = r2(pesoCalculado * (isFinite(cantidad) ? cantidad : 0));

        // Actualiza UI / hidden. El hidden conserva el peso UNITARIO, que es
        // lo que se guarda en peso_calculado_posicion.
        $("#pesoCalculado").html(
          `${pesoTotal.toFixed(2)} kg total ` +
          `<small class="text-muted">(${pesoCalculado.toFixed(2)} kg/unidad × ${isFinite(cantidad) ? cantidad : 0})</small>`
        );
        $("#hiddenPesoCalculado").val(pesoCalculado); // valor numérico (con . decimal)
      }


      function selectRow(t){
        t.addClass('selected');
      }
      function deselectRow(t){
        t.removeClass('selected');
      }
	  
      function jsCompletarPeso(val) {
        $.ajax({
          type: "POST",
          url: "ajaxPeso.php",
          data: "id_concepto="+val,
          success: function(resp){
            //$("#pesokg").html(resp);
            $("input[name='peso']").val(resp);
            calcularPesoMaterial();
          }
        });
	    }
      
    </script>
  </body>
</html>
