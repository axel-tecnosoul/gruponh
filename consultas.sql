-- CORRECCIÓN 1: Normalizar los valores negativos de reservado a 0 por el tema de los negativos
UPDATE computos_detalle SET reservado = 0 WHERE reservado < 0;

-- CORRECCIÓN 2: Agregar el puerto de correo electrónico a la tabla parametros para el envío de emails.
INSERT INTO parametros (id, parametro, valor) VALUES (6, 'E-MAIL port', 587);

-- Nuevo estado para las compras.
INSERT INTO estados_compra (id, estado) VALUES (5, 'Superado');

ejecutar el .php llamado fix_nro_oc.php, http://localhost/gruponh/fix_nro_oc.php?ejecutar=1 para que modifique http://localhost/gruponh/fix_nro_oc.php para ver los cambios que haría

-- CORRECCIÓN 3: Modificar el tipo de dato de nro_remito a VARCHAR para permitir números de remito con guiones o letras, si es necesario.
ALTER TABLE `ingresos` CHANGE `nro_remito` `nro_remito` VARCHAR(99) NOT NULL;

-- CORRECCIÓN 4: Agregar una nueva columna para almacenar la ruta del documento asociado al ingreso, como el remito escaneado o factura.
ALTER TABLE `ingresos` ADD `ruta_documento` VARCHAR(500) NOT NULL AFTER `nro_remito`;

-- CORRECCIÓN 5: Permitir que la ruta del documento sea NULL en caso de que no se haya subido un documento asociado al ingreso.
ALTER TABLE `ingresos` CHANGE `ruta_documento` `ruta_documento` VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL;

ALTER TABLE `computos` ADD `fecha_hora_alta` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `id_cuenta_valido`, ADD `fecha_hora_ultima_modificacion` DATETIME on update CURRENT_TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `fecha_hora_alta`;

-- CORRECCIÓN 6: Agregar una nueva columna para almacenar el perímetro de los materiales, si es relevante para el cálculo de costos o logística.
ALTER TABLE materiales ADD COLUMN perimetro DECIMAL(10,2) NULL;

ALTER TABLE materiales ADD `fecha_hora_alta` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, ADD `fecha_hora_ultima_modificacion` DATETIME on update CURRENT_TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `fecha_hora_alta`;

-- CORRECCIÓN 7: Colores para estados_pedidos_detalle (para usar en badges en el frontend)
ALTER TABLE `estados_pedidos_detalle` ADD COLUMN `color` VARCHAR(30) NULL DEFAULT NULL AFTER `descripcion`;

UPDATE `estados_pedidos_detalle` SET `color` = 'badge-secondary' WHERE `id` = 1; -- Pendiente
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-warning'   WHERE `id` = 2; -- Comprando
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-info'      WHERE `id` = 3; -- Comprando Parcial
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-primary'   WHERE `id` = 4; -- Comprando y Entregando
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-success'   WHERE `id` = 5; -- Comprando Total
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-success'   WHERE `id` = 6; -- Entregado Parcial
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-success'   WHERE `id` = 7; -- Entregado
UPDATE `estados_pedidos_detalle` SET `color` = 'badge-danger'    WHERE `id` = 8; -- Cancelado

--- CORRECCIÓN 8: Agregar columnas subtotal y total separadas en compras_detalle.
ALTER TABLE compras_detalle ADD COLUMN total DOUBLE NOT NULL DEFAULT 0 AFTER subtotal;

UPDATE compras_detalle SET total = ROUND(subtotal, 2);

UPDATE compras_detalle SET subtotal = ROUND(CASE WHEN descuento > 0 AND descuento < 100 THEN subtotal / (1 - descuento / 100) ELSE subtotal END, 2) WHERE descuento > 0;

-- CORRECCIÓN 9: Agregar fecha y tipo de colada de origen en coladas, y vincular coladas internas a una colada de origen.
ALTER TABLE `coladas`
  MODIFY `id_compra` int(11) NULL,
  MODIFY `id_proveedor` int(11) NULL,
  ADD `fecha` DATE NULL,
  ADD `es_origen` TINYINT(1) NOT NULL DEFAULT 0;

--TODO APLICADO HASTA ACA

-- CORRECCIÓN 9: Registrar el porcentaje de anticipo en certificados maestros.
ALTER TABLE `certificados_maestros`
ADD COLUMN IF NOT EXISTS `porcentaje_anticipo` DOUBLE NOT NULL DEFAULT 0 AFTER `cotizacion_dolar`;

-- CORRECCIÓN 10: Fase 1 Certificado Maestro Detalle - trazabilidad de origen OCC y aperturado.
ALTER TABLE `certificados_maestros_detalles`
ADD COLUMN IF NOT EXISTS `id_occ_detalle` INT(11) NULL AFTER `id_certificado_maestro`;

ALTER TABLE `certificados_maestros_detalles`
ADD COLUMN IF NOT EXISTS `incidencia_porcentaje` DOUBLE NOT NULL DEFAULT 0 AFTER `subtotal`;

ALTER TABLE `certificados_maestros_detalles`
ADD COLUMN IF NOT EXISTS `monto_base_occ` DOUBLE NOT NULL DEFAULT 0 AFTER `incidencia_porcentaje`;

ALTER TABLE `certificados_maestros_detalles`
ADD COLUMN IF NOT EXISTS `lote_aperturado` VARCHAR(64) NULL AFTER `monto_base_occ`;

-- CORRECCIÓN 11: Fase 5 Certificado Maestro Detalle - persistir modo de generacion.
ALTER TABLE `certificados_maestros_detalles`
ADD COLUMN IF NOT EXISTS `modo_generacion` VARCHAR(20) NULL AFTER `lote_aperturado`;

-- Compatibilidad con registros existentes previos al aperturado.
UPDATE `certificados_maestros_detalles`
SET `modo_generacion` = 'legacy'
WHERE `modo_generacion` IS NULL OR `modo_generacion` = '';

UPDATE `certificados_maestros_detalles`
SET `lote_aperturado` = CONCAT('LEGACY-', `id`)
WHERE (`lote_aperturado` IS NULL OR `lote_aperturado` = '')
	AND `modo_generacion` = 'legacy';

-- CORRECCIÓN 12: Relación N a N entre lote de aperturado e items OCC.
-- Esta tabla permite conocer exactamente qué items OCC integra cada lote (agrupado o separado).
CREATE TABLE IF NOT EXISTS `certificados_maestros_lotes_occ_detalle` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`id_certificado_maestro` INT(11) NOT NULL,
	`lote_aperturado` VARCHAR(64) NOT NULL,
	`id_occ_detalle` INT(11) NOT NULL,
	`modo_generacion` VARCHAR(20) NULL,
	`fecha_hora_alta` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `uq_cm_lote_occ` (`id_certificado_maestro`,`lote_aperturado`,`id_occ_detalle`),
	KEY `idx_cm_lote` (`id_certificado_maestro`,`lote_aperturado`),
	KEY `idx_occ_detalle` (`id_occ_detalle`),
	CONSTRAINT `fk_cm_lote_occ_cm` FOREIGN KEY (`id_certificado_maestro`) REFERENCES `certificados_maestros` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
	CONSTRAINT `fk_cm_lote_occ_det` FOREIGN KEY (`id_occ_detalle`) REFERENCES `occ_detalles` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- MIGRACIÓN 12.1: Poblar membresías exactas para lotes que ya tengan id_occ_detalle informado.
INSERT IGNORE INTO `certificados_maestros_lotes_occ_detalle`
(`id_certificado_maestro`, `lote_aperturado`, `id_occ_detalle`, `modo_generacion`)
SELECT DISTINCT
	cmd.`id_certificado_maestro`,
	cmd.`lote_aperturado`,
	cmd.`id_occ_detalle`,
	cmd.`modo_generacion`
FROM `certificados_maestros_detalles` cmd
WHERE cmd.`lote_aperturado` IS NOT NULL
	AND cmd.`lote_aperturado` <> ''
	AND cmd.`id_occ_detalle` IS NOT NULL;

-- MIGRACIÓN 12.2: Backfill para lotes agrupados históricos sin id_occ_detalle.
-- Criterio: vincular el lote a TODOS los items de la OCC del certificado para mantener el comportamiento actual.
INSERT IGNORE INTO `certificados_maestros_lotes_occ_detalle`
(`id_certificado_maestro`, `lote_aperturado`, `id_occ_detalle`, `modo_generacion`)
SELECT DISTINCT
	cmd.`id_certificado_maestro`,
	cmd.`lote_aperturado`,
	od.`id` AS `id_occ_detalle`,
	cmd.`modo_generacion`
FROM `certificados_maestros_detalles` cmd
INNER JOIN `certificados_maestros` cm ON cm.`id` = cmd.`id_certificado_maestro`
INNER JOIN `occ_detalles` od ON od.`id_occ` = cm.`id_occ`
WHERE cmd.`lote_aperturado` IS NOT NULL
	AND cmd.`lote_aperturado` <> ''
	AND cmd.`modo_generacion` = 'agrupar'
	AND cmd.`id_occ_detalle` IS NULL;

ALTER TABLE `ingresos_detalle`
  ADD `id_colada_origen` int(11) NULL AFTER `id_colada`;

ALTER TABLE `ingresos_detalle`
  ADD CONSTRAINT `ingresos_detalle_ibfk_3` FOREIGN KEY (`id_colada_origen`) REFERENCES `coladas` (`id`);

INSERT INTO `estados_lista_corte` (`id`, `estado`) VALUES (NULL, 'Gestionada');

ALTER TABLE coladas
ADD COLUMN fecha DATE NULL AFTER adjunto,
ADD COLUMN es_origen TINYINT(1) NOT NULL DEFAULT 0 AFTER fecha;

ALTER TABLE coladas
MODIFY id_proveedor INT NULL,
MODIFY id_compra INT NULL,
MODIFY adjunto VARCHAR(500) NULL;

-- CORRECCIÓN 13: Separar lote_aperturado en lote (batch) y aperturado (breakdown)

ALTER TABLE `certificados_maestros_detalles`
  ADD COLUMN `posicion_aperturado` VARCHAR(32) NULL AFTER `modo_generacion`;

ALTER TABLE `certificados_maestros_detalles`
    CHANGE `lote_aperturado` `aperturado` VARCHAR(64) NULL;

ALTER TABLE `certificados_maestros_detalles`
    ADD COLUMN `lote` VARCHAR(64) NULL AFTER `aperturado`;

-- Backfill: para datos existentes, lote = aperturado
UPDATE `certificados_maestros_detalles`
    SET `lote` = `aperturado`
    WHERE `lote` IS NULL AND `aperturado` IS NOT NULL AND `aperturado` <> '';

-- Tabla N:N
ALTER TABLE `certificados_maestros_lotes_occ_detalle`
    CHANGE `lote_aperturado` `aperturado` VARCHAR(64) NOT NULL;

ALTER TABLE `certificados_maestros_lotes_occ_detalle`
    ADD COLUMN `lote` VARCHAR(64) NULL AFTER `aperturado`;

UPDATE `certificados_maestros_lotes_occ_detalle`
    SET `lote` = `aperturado`
    WHERE `lote` IS NULL;

-- Migración: múltiples OC por factura de compra
-- Paso 1: Crear tabla pivote
CREATE TABLE IF NOT EXISTS `facturas_compra_x_compras` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `id_factura_compra` int(11) NOT NULL,
  `id_compra` int(11) NOT NULL,
  `estado_anterior` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `id_factura_compra` (`id_factura_compra`),
  KEY `id_compra` (`id_compra`),
  CONSTRAINT `fcxc_ibfk_1` FOREIGN KEY (`id_factura_compra`) REFERENCES `facturas_compra` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fcxc_ibfk_2` FOREIGN KEY (`id_compra`) REFERENCES `compras` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Paso 2: Migrar datos existentes
INSERT INTO facturas_compra_x_compras (id_factura_compra, id_compra, estado_anterior)
SELECT fc.id, fc.id_orden_compra, NULL
FROM facturas_compra fc
WHERE fc.id_orden_compra IS NOT NULL;

-- Paso 3: Eliminar columna id_orden_compra
ALTER TABLE facturas_compra DROP FOREIGN KEY facturas_compra_ibfk_7;
ALTER TABLE facturas_compra DROP COLUMN id_orden_compra;

-- Paso 4: Agregar columna descripcion a facturas_compra_detalle
ALTER TABLE `facturas_compra_detalle`
ADD COLUMN `descripcion` varchar(255) DEFAULT NULL AFTER `id_concepto_contable`;

INSERT INTO estados_factura (id, estado) VALUES (5, 'Exportada');

ALTER TABLE facturas_compra ADD pagada tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE facturas_venta ADD pagada tinyint(1) NOT NULL DEFAULT 0;

UPDATE facturas_compra SET pagada = 1 WHERE id_estado = 4;
UPDATE facturas_venta SET pagada = 1 WHERE id_estado = 4;

ALTER TABLE facturas_compra ADD COLUMN IF NOT EXISTS exportada tinyint(4) NOT NULL DEFAULT 0;
ALTER TABLE facturas_venta ADD COLUMN IF NOT EXISTS exportada tinyint(4) NOT NULL DEFAULT 0;

UPDATE facturas_compra SET exportada = 1 WHERE id_estado = 5;
UPDATE facturas_venta SET exportada = 1 WHERE id_estado = 5;

UPDATE facturas_compra SET id_estado = 3 WHERE id_estado IN (4, 5);
UPDATE facturas_venta SET id_estado = 3 WHERE id_estado IN (4, 5);

DELETE FROM estados_factura WHERE id IN (4, 5);

ALTER TABLE `facturas_compra_detalle_x_compras_detalle`
  ADD COLUMN `cantidad` DOUBLE NOT NULL DEFAULT 0 AFTER `id_compra_detalle`,
  ADD COLUMN `precio` DOUBLE NOT NULL DEFAULT 0 AFTER `cantidad`;

ALTER TABLE `conceptos_contables`
  ADD COLUMN `id_alicuota_iva` INT(11) DEFAULT NULL;

ALTER TABLE `facturas_compra_detalle`
  ADD COLUMN `porc_descuento` double NOT NULL DEFAULT 0 AFTER `descripcion`;

UPDATE facturas_compra SET id_estado = 2 WHERE id_estado = 1;
UPDATE facturas_venta SET id_estado = 2 WHERE id_estado = 1;

DELETE FROM estados_factura WHERE id = 1;

--TODO APLICADO HASTA ACA

INSERT INTO tipos_notificacion (id, tipo, mensaje, redirect) VALUES
(22, 'Exceso en Facturación de OC', 'Se detectó un exceso de cantidad al facturar respecto a la OC', 'verFacturaCompra.php?id=');

ALTER TABLE `materiales` 
  ADD COLUMN `espesor` DECIMAL(10,2) NULL AFTER `descripcion`,
  ADD COLUMN `ancho` DECIMAL(10,2) NULL AFTER `espesor`;

UPDATE facturas_compra SET observaciones = TRIM(CONCAT(
    COALESCE(descripcion,''),
    CASE WHEN COALESCE(descripcion,'') != '' AND COALESCE(observaciones,'') != '' THEN CHAR(10) ELSE '' END,
    COALESCE(observaciones,'')
)) WHERE COALESCE(descripcion,'') != '';

UPDATE facturas_venta SET observaciones = TRIM(CONCAT(
    COALESCE(descripcion,''),
    CASE WHEN COALESCE(descripcion,'') != '' AND COALESCE(observaciones,'') != '' THEN CHAR(10) ELSE '' END,
    COALESCE(observaciones,'')
)) WHERE COALESCE(descripcion,'') != '';

----------Hay que deshabilitar el check de las claves foraneas, si da error puede que esté habilitado un checkbox debajo del textbox de la consulta

SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE `categorias`;

INSERT INTO categorias (id, categoria) VALUES
(1, 'Metales (alum/cobre/bronce)'),
(2, 'Balizamiento'),
(3, 'Bulones / Varillas'),
(4, 'Cables / Riendas / Accesorios'),
(5, 'Caños'),
(6, 'Chapas'),
(7, 'Electricidad'),
(8, 'Ferreteria'),
(9, 'Galvanizado'),
(10, 'Perfiles'),
(11, 'Pinturas'),
(12, 'Sanitarios'),
(13, 'Maderas'),
(14, 'Corralon'),
(15, 'Electronicos'),
(16, 'Servicios'),
(17, 'Rodados'),
(18, 'Art. Varios'),
(19, 'Mano de Obra'),
(20, 'Ingenieria'),
(21, 'Certificaciones/ensayos'),
(22, 'Hospedaje'),
(23, 'Herramientas'),
(24, 'Fabricacion/taller'),
(25, 'Librería/imprenta'),
(26, 'Honorarios'),
(27, 'Limpieza'),
(28, 'Computacion'),
(29, 'Estudios'),
(30, 'Acero Inoxidable');

SET FOREIGN_KEY_CHECKS = 1;

ALTER TABLE regimenes_facturacion ADD COLUMN codigo VARCHAR(99) DEFAULT NULL AFTER id;
ALTER TABLE regimenes_facturacion ADD COLUMN articulo VARCHAR(99) DEFAULT NULL AFTER codigo;
ALTER TABLE regimenes_facturacion ADD COLUMN monto DOUBLE DEFAULT 0 AFTER porcentaje;

ALTER TABLE facturas_compra_retenciones ADD COLUMN porcentaje DOUBLE DEFAULT 0 AFTER monto;
ALTER TABLE facturas_compra_retenciones ADD COLUMN base_imponible DOUBLE DEFAULT 0 AFTER porcentaje;

ALTER TABLE facturas_venta_retenciones ADD COLUMN porcentaje DOUBLE DEFAULT 0 AFTER monto;
ALTER TABLE facturas_venta_retenciones ADD COLUMN base_imponible DOUBLE DEFAULT 0 AFTER porcentaje;

UPDATE facturas_compra_retenciones r
INNER JOIN regimenes_facturacion rf ON rf.id = r.id_regimen_facturacion
SET r.porcentaje = rf.porcentaje;

UPDATE facturas_venta_retenciones r
INNER JOIN regimenes_facturacion rf ON rf.id = r.id_regimen_facturacion
SET r.porcentaje = rf.porcentaje;

ALTER TABLE conceptos_contables ADD COLUMN anulado TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE materiales DROP COLUMN activo;
ALTER TABLE facturas_compra DROP COLUMN pagada;

ALTER TABLE facturas_compra_retenciones ADD COLUMN regimen_text VARCHAR(99) DEFAULT NULL AFTER id_factura_compra;
ALTER TABLE facturas_compra_retenciones ADD COLUMN codigo VARCHAR(99) DEFAULT NULL AFTER regimen_text;
ALTER TABLE facturas_compra_retenciones ADD COLUMN articulo VARCHAR(99) DEFAULT NULL AFTER codigo;

ALTER TABLE facturas_venta_retenciones ADD COLUMN regimen_text VARCHAR(99) DEFAULT NULL AFTER id_factura_venta;
ALTER TABLE facturas_venta_retenciones ADD COLUMN codigo VARCHAR(99) DEFAULT NULL AFTER regimen_text;
ALTER TABLE facturas_venta_retenciones ADD COLUMN articulo VARCHAR(99) DEFAULT NULL AFTER codigo;

-- ---------------------------------------------------------------------------
-- ELIMINAR id_regimen_facturacion de facturas_compra_retenciones y
-- facturas_venta_retenciones (la info ya está desnormalizada en regimen_text,
-- codigo, articulo, porcentaje, base_imponible)
-- ---------------------------------------------------------------------------

-- 1) Backfill histórico antes de borrar la FK
ALTER TABLE facturas_compra_retenciones ADD COLUMN regimen_text VARCHAR(99) DEFAULT NULL AFTER id_factura_compra;
ALTER TABLE facturas_compra_retenciones ADD COLUMN codigo VARCHAR(99) DEFAULT NULL AFTER regimen_text;
ALTER TABLE facturas_compra_retenciones ADD COLUMN articulo VARCHAR(99) DEFAULT NULL AFTER codigo;

ALTER TABLE facturas_venta_retenciones ADD COLUMN regimen_text VARCHAR(99) DEFAULT NULL AFTER id_factura_venta;
ALTER TABLE facturas_venta_retenciones ADD COLUMN codigo VARCHAR(99) DEFAULT NULL AFTER regimen_text;
ALTER TABLE facturas_venta_retenciones ADD COLUMN articulo VARCHAR(99) DEFAULT NULL AFTER codigo;

UPDATE facturas_compra_retenciones r
INNER JOIN regimenes_facturacion rf ON rf.id = r.id_regimen_facturacion
SET r.regimen_text    = COALESCE(NULLIF(r.regimen_text, ''), rf.regimen),
    r.codigo          = COALESCE(NULLIF(r.codigo, ''), rf.codigo),
    r.articulo        = COALESCE(NULLIF(r.articulo, ''), rf.articulo),
    r.porcentaje      = CASE WHEN r.porcentaje IS NULL OR r.porcentaje = 0 THEN rf.porcentaje ELSE r.porcentaje END,
    r.base_imponible  = CASE WHEN r.base_imponible IS NULL OR r.base_imponible = 0
                             THEN CASE WHEN rf.porcentaje > 0 THEN r.monto / (rf.porcentaje / 100) ELSE r.monto END
                             ELSE r.base_imponible END;

UPDATE facturas_venta_retenciones r
INNER JOIN regimenes_facturacion rf ON rf.id = r.id_regimen_facturacion
SET r.regimen_text    = COALESCE(NULLIF(r.regimen_text, ''), rf.regimen),
    r.codigo          = COALESCE(NULLIF(r.codigo, ''), rf.codigo),
    r.articulo        = COALESCE(NULLIF(r.articulo, ''), rf.articulo),
    r.porcentaje      = CASE WHEN r.porcentaje IS NULL OR r.porcentaje = 0 THEN rf.porcentaje ELSE r.porcentaje END,
    r.base_imponible  = CASE WHEN r.base_imponible IS NULL OR r.base_imponible = 0
                             THEN CASE WHEN rf.porcentaje > 0 THEN r.monto / (rf.porcentaje / 100) ELSE r.monto END
                             ELSE r.base_imponible END;

-- 2) Drop de FK, índice y columna
ALTER TABLE facturas_compra_retenciones DROP FOREIGN KEY facturas_compra_retenciones_ibfk_2;
ALTER TABLE facturas_compra_retenciones DROP KEY id_regimen_facturacion;
ALTER TABLE facturas_compra_retenciones DROP COLUMN id_regimen_facturacion;

ALTER TABLE facturas_venta_retenciones DROP FOREIGN KEY facturas_venta_retenciones_ibfk_2;
ALTER TABLE facturas_venta_retenciones DROP KEY id_regimen_facturacion;
ALTER TABLE facturas_venta_retenciones DROP COLUMN id_regimen_facturacion;

TRUNCATE `regimenes_facturacion`;

-- ---------------------------------------------------------------------------
-- SIGNOS DE REGIMENES (res_SignoCpr / res_SignoVta)
-- 1 = suma (importe positivo) | 2 = resta (importe negativo)
-- ---------------------------------------------------------------------------
ALTER TABLE regimenes_facturacion ADD COLUMN signo_cpr TINYINT NOT NULL DEFAULT 1 AFTER monto;
ALTER TABLE regimenes_facturacion ADD COLUMN signo_vta TINYINT NOT NULL DEFAULT 1 AFTER signo_cpr;

-- ---------------------------------------------------------------------------
-- TEXTO A IMPRIMIR POR LINEA EN FACTURAS DE VENTA + LIMPIEZA DE CAMPOS
-- 1) facturas_venta_detalle: agregar descripcion (igual que facturas_compra_detalle)
-- 2) texto_impreso nunca se escribia: se reemplaza por descripcion
-- 3) Cabecera: descripcion de facturas_compra/facturas_venta se unifica en
--    observaciones (el backfill de datos ya esta en las lineas 252-262)
-- ---------------------------------------------------------------------------
ALTER TABLE `facturas_venta_detalle`
  ADD COLUMN `descripcion` varchar(255) DEFAULT NULL AFTER `id_concepto_contable`;

ALTER TABLE `facturas_compra_detalle` DROP COLUMN `texto_impreso`;
ALTER TABLE `facturas_venta_detalle` DROP COLUMN `texto_impreso`;

ALTER TABLE `facturas_compra` DROP COLUMN `descripcion`;
ALTER TABLE `facturas_venta` DROP COLUMN `descripcion`;


-- ---------------------------------------------------------------------------
-- CORRECCIÓN 14: Cambiar nombre de columna numero a numero_x en certificados_maestros para evitar conflicto con palabra reservada.
-- ---------------------------------------------------------------------------

ALTER TABLE `certificados_maestros` CHANGE `numero` `numero_x` VARCHAR(99) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 15: Agregar columna cotizacion_dolar en certificados_avances_cabecera para registrar la cotización del dólar al momento de la certificación.
-- ---------------------------------------------------------------------------

ALTER TABLE certificados_avances_cabecera
  ADD COLUMN cotizacion_dolar double NOT NULL DEFAULT 0 AFTER fecha_fin;

-- Ejecutar manualmente. Este archivo no es ejecutado por la aplicación.
-- Anticipos: vinculados al Certificado Maestro.
CREATE TABLE IF NOT EXISTS `certificados_anticipos` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `id_certificado_maestro` INT(11) NOT NULL,
  `fecha` DATE NOT NULL,
  `monto_base` DOUBLE NOT NULL DEFAULT 0,
  `porcentaje` DOUBLE NOT NULL DEFAULT 0,
  `monto_anticipo` DOUBLE NOT NULL DEFAULT 0,
  `observaciones` TEXT NULL,
  `id_usuario` INT(11) NOT NULL,
  `fecha_hora_alta` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_certificados_anticipos_cm` (`id_certificado_maestro`),
  CONSTRAINT `fk_certificados_anticipos_cm`
    FOREIGN KEY (`id_certificado_maestro`) REFERENCES `certificados_maestros` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Ajustes: vinculados a un Certificado de Avance.
CREATE TABLE IF NOT EXISTS `certificados_ajustes` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `id_certificado_avance` INT(11) NOT NULL,
  `fecha` DATE NOT NULL,
  `tipo_ajuste` VARCHAR(50) NOT NULL,
  `observaciones` TEXT NULL,
  `monto` DOUBLE NOT NULL DEFAULT 0,
  `id_usuario` INT(11) NOT NULL,
  `fecha_hora_alta` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_certificados_ajustes_ca` (`id_certificado_avance`),
  CONSTRAINT `fk_certificados_ajustes_ca`
    FOREIGN KEY (`id_certificado_avance`) REFERENCES `certificados_avances_cabecera` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Esta primera etapa no actualiza los acumulados de certificados_maestros
-- ni de certificados_avances_cabecera.

-- CORRECCIÓN 16: Aprobación del Certificado Maestro.
-- Los certificados existentes quedan pendientes al crear la columna.
ALTER TABLE `certificados_maestros`
ADD COLUMN `aprobado_cliente` TINYINT(1) NOT NULL DEFAULT 0
AFTER `porcentaje_anticipo`;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 17: Numeración y revisiones de Certificados de Avance.
-- Sintaxis compatible con MySQL/MariaDB sin ADD COLUMN IF NOT EXISTS.
-- Ejecutar una sola vez; si alguna columna ya existe, omitir esa sentencia.
-- ---------------------------------------------------------------------------

ALTER TABLE `certificados_avances_cabecera`
  ADD COLUMN `nro_certificado` INT(11) NOT NULL DEFAULT 0 AFTER `id_certificado_maestro`;

ALTER TABLE `certificados_avances_cabecera`
  ADD COLUMN `nro_revision` INT(11) NOT NULL DEFAULT 1 AFTER `nro_certificado`;

ALTER TABLE `certificados_avances_cabecera`
  ADD COLUMN `id_certificado_avance_origen` INT(11) NULL DEFAULT NULL AFTER `nro_revision`;

ALTER TABLE `certificados_avances_cabecera`
  ADD COLUMN `motivo_revision` VARCHAR(255) NULL DEFAULT NULL AFTER `id_certificado_avance_origen`;

ALTER TABLE `certificados_avances_cabecera`
  ADD COLUMN `fecha_hora_revision` DATETIME NULL DEFAULT NULL AFTER `motivo_revision`;

ALTER TABLE `certificados_avances_cabecera`
  ADD COLUMN `id_usuario_revision` INT(11) NULL DEFAULT NULL AFTER `fecha_hora_revision`;

-- Backfill: numerar los certificados de avance por Certificado Maestro (1, 2, 3...).
UPDATE `certificados_avances_cabecera` cac
INNER JOIN (
    SELECT t.id,
           @rn := IF(@grp = t.id_certificado_maestro, @rn + 1, 1) AS rn,
           @grp := t.id_certificado_maestro AS grp
    FROM (
        SELECT id, id_certificado_maestro
        FROM certificados_avances_cabecera
        ORDER BY id_certificado_maestro, id
    ) t
    CROSS JOIN (SELECT @rn := 0, @grp := 0) v
) seq ON seq.id = cac.id
SET cac.`nro_certificado` = seq.rn;

UPDATE `certificados_avances_cabecera` SET `nro_revision` = 1 WHERE `nro_revision` = 0;

-- Impacto del ajuste: -1 resta, 1 suma. Desacopio y descuento siempre restan.
-- Redeterminación admite ambos signos desde el formulario.
ALTER TABLE `certificados_ajustes`
  ADD COLUMN `impacto` TINYINT(4) NOT NULL DEFAULT -1 AFTER `monto`;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 18: Numeración de posiciones en los detalles de OCC.
-- Ejecutar una sola vez; si la columna ya existe, omitir estas sentencias.
-- ---------------------------------------------------------------------------

ALTER TABLE `occ_detalles`
  ADD COLUMN `posicion` VARCHAR(50) NULL AFTER `id_occ`;

UPDATE `occ_detalles` d
INNER JOIN (
    SELECT t.id,
           @pos := IF(@grupo = t.id_occ, @pos + 10, 10) AS nueva_pos,
           @grupo := t.id_occ AS grupo
    FROM (
        SELECT id, id_occ
        FROM occ_detalles
        ORDER BY id_occ, id
    ) t
    CROSS JOIN (SELECT @pos := 0, @grupo := NULL) v
) secuencia ON secuencia.id = d.id
SET d.posicion = secuencia.nueva_pos;

ALTER TABLE `occ_detalles`
  MODIFY COLUMN `posicion` VARCHAR(50) NOT NULL;

ALTER TABLE `occ_detalles`
  ADD INDEX `idx_occ_detalles_posicion` (`id_occ`, `posicion`);

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 20: Link opcional de archivo asociado a una OCC.
-- ---------------------------------------------------------------------------
ALTER TABLE `occ`
  ADD COLUMN `link_archivo` VARCHAR(1000) NULL AFTER `observaciones`;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 19: Perfil Operaciones — acceso CM/CA sin información económica
-- Opción A: nuevo permiso/acción para vista medición-only
-- ---------------------------------------------------------------------------
-- Perfil
SET @next_perfil := (SELECT COALESCE(MAX(id),0)+1 FROM perfiles);
INSERT INTO perfiles (id, perfil, anulado)
SELECT @next_perfil, 'Operaciones', 0 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM perfiles WHERE perfil='Operaciones');
SET @idOp := (SELECT id FROM perfiles WHERE perfil='Operaciones' LIMIT 1);

-- Permiso contenedor
SET @next_permiso := (SELECT COALESCE(MAX(id),0)+1 FROM permisos);
INSERT INTO permisos (id, permiso, anulado)
SELECT @next_permiso, 'Operaciones_Sin_Economico', 0 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE permiso='Operaciones_Sin_Economico');
SET @idPermOp := (SELECT id FROM permisos WHERE permiso='Operaciones_Sin_Economico' LIMIT 1);

-- Acción para gatear vista sin montos
SET @next_accion := (SELECT COALESCE(MAX(id),0)+1 FROM acciones);
INSERT INTO acciones (id, accion)
SELECT @next_accion, 'Ver_Certificados_Sin_Montos' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM acciones WHERE accion='Ver_Certificados_Sin_Montos');
SET @idAccSinMontos := (SELECT id FROM acciones WHERE accion='Ver_Certificados_Sin_Montos' LIMIT 1);

-- Vincular acción <-> permiso
SET @next_ap := (SELECT COALESCE(MAX(id),0)+1 FROM acciones_permisos);
INSERT INTO acciones_permisos (id, id_accion, id_permiso)
SELECT @next_ap, @idAccSinMontos, @idPermOp FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM acciones_permisos WHERE id_accion=@idAccSinMontos AND id_permiso=@idPermOp);

-- Asignar al permiso Operaciones las acciones mínimas: 373 (Menu Certificados), 376 (Ver CA), 377 (Nuevo CA), 378 (Modificar CA)
-- Corrección: acciones_permisos vincula permiso -> acción; permisos_perfil vincula perfil -> permiso (1 fila)
SET @next_ap := (SELECT COALESCE(MAX(id),0)+1 FROM acciones_permisos);
INSERT INTO acciones_permisos (id, id_accion, id_permiso)
SELECT @next_ap, 373, @idPermOp FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM acciones_permisos WHERE id_accion=373 AND id_permiso=@idPermOp);
SET @next_ap := (SELECT COALESCE(MAX(id),0)+1 FROM acciones_permisos);
INSERT INTO acciones_permisos (id, id_accion, id_permiso)
SELECT @next_ap, 376, @idPermOp FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM acciones_permisos WHERE id_accion=376 AND id_permiso=@idPermOp);
SET @next_ap := (SELECT COALESCE(MAX(id),0)+1 FROM acciones_permisos);
INSERT INTO acciones_permisos (id, id_accion, id_permiso)
SELECT @next_ap, 377, @idPermOp FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM acciones_permisos WHERE id_accion=377 AND id_permiso=@idPermOp);
SET @next_ap := (SELECT COALESCE(MAX(id),0)+1 FROM acciones_permisos);
INSERT INTO acciones_permisos (id, id_accion, id_permiso)
SELECT @next_ap, 378, @idPermOp FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM acciones_permisos WHERE id_accion=378 AND id_permiso=@idPermOp);

-- Vincular perfil Operaciones -> permiso Operaciones (único vínculo)
SET @next_pp := (SELECT COALESCE(MAX(id),0)+1 FROM permisos_perfil);
INSERT INTO permisos_perfil (id, id_permiso, id_perfil)
SELECT @next_pp, @idPermOp, @idOp FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM permisos_perfil WHERE id_permiso=@idPermOp AND id_perfil=@idOp);

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 21: Empresas configurables (CUIT, dirección, email, IVA, IIBB, inicio).
-- Ejecutar una sola vez; si alguna columna ya existe, omitir esa sentencia.
-- ---------------------------------------------------------------------------
ALTER TABLE `empresas` ADD COLUMN `cuit` VARCHAR(99) NULL;
ALTER TABLE `empresas` ADD COLUMN `direccion` VARCHAR(199) NULL;
ALTER TABLE `empresas` ADD COLUMN `email` VARCHAR(99) NULL;
ALTER TABLE `empresas` ADD COLUMN `id_condicion_iva` INT(11) NULL;
ALTER TABLE `empresas` ADD COLUMN `iibb` VARCHAR(99) NULL;
ALTER TABLE `empresas` ADD COLUMN `fecha_inicio_actividades` DATE NULL;

-- FK a condiciones_iva (omitir si ya existe: error 1826).
ALTER TABLE `empresas`
  ADD CONSTRAINT `empresas_ibfk_1` FOREIGN KEY (`id_condicion_iva`) REFERENCES `condiciones_iva` (`id`);

-- Acción Menu_Empresas (id por MAX+1, no hardcodea 393 de desarrollo).
SET @next_accion := (SELECT COALESCE(MAX(id),0)+1 FROM acciones);
INSERT INTO acciones (id, accion)
SELECT @next_accion, 'Menu_Empresas' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM acciones WHERE accion='Menu_Empresas');
SET @idAccEmpresas := (SELECT id FROM acciones WHERE accion='Menu_Empresas' LIMIT 1);

-- Vincular al permiso 102 ('Total', mismo que Menu Regimenes).
SET @next_ap := (SELECT COALESCE(MAX(id),0)+1 FROM acciones_permisos);
INSERT INTO acciones_permisos (id, id_accion, id_permiso)
SELECT @next_ap, @idAccEmpresas, 102 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM acciones_permisos WHERE id_accion=@idAccEmpresas AND id_permiso=102);

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 22: La primera revisión de Certificados de Avance es la 0.
-- Solo nuevas altas (el código inserta 0); sin migración de historial.
-- Este DEFAULT es para ambientes nuevos; en desarrollo ya está aplicado el dato.
-- ---------------------------------------------------------------------------
ALTER TABLE `certificados_avances_cabecera` ALTER COLUMN `nro_revision` SET DEFAULT 0;

INSERT INTO parametros (id, parametro, valor) VALUES (12, 'Monto mínimo Factura de crédito electrónica MiPyme', '5549862');

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 23: Descuento por renglón en facturas de venta.
-- La migración ARCA y el guardado de facturas usan esta columna.
-- Es idempotente para poder ejecutar el bloque en bases que ya la tienen.
-- ---------------------------------------------------------------------------
SET @discount_column_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'facturas_venta_detalle'
    AND COLUMN_NAME = 'porcentaje_descuento'
);
SET @discount_column_sql := IF(
  @discount_column_exists = 0,
  'ALTER TABLE `facturas_venta_detalle` ADD COLUMN `porcentaje_descuento` DECIMAL(9,4) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE discount_column_statement FROM @discount_column_sql;
EXECUTE discount_column_statement;
DEALLOCATE PREPARE discount_column_statement;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 24: Configuración local de ARCA por empresa.
-- Permite mantener puntos de venta, tipos asociados y padrones provinciales.
-- ---------------------------------------------------------------------------
SET @retention_column_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'empresas'
    AND COLUMN_NAME = 'es_agente_retencion'
);
SET @retention_column_sql := IF(
  @retention_column_exists = 0,
  'ALTER TABLE `empresas` ADD COLUMN `es_agente_retencion` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE retention_column_statement FROM @retention_column_sql;
EXECUTE retention_column_statement;
DEALLOCATE PREPARE retention_column_statement;

CREATE TABLE IF NOT EXISTS `arca_puntos_venta` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `id_empresa` INT NOT NULL,
  `numero` INT NOT NULL,
  `emision_tipo` VARCHAR(50) NOT NULL DEFAULT '',
  `bloqueado` TINYINT(1) NOT NULL DEFAULT 0,
  `fecha_baja` VARCHAR(10) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_arca_punto_venta_empresa_numero` (`id_empresa`, `numero`),
  CONSTRAINT `fk_arca_punto_venta_empresa`
    FOREIGN KEY (`id_empresa`) REFERENCES `empresas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `arca_tipos_comprobante` (
  `codigo` INT NOT NULL,
  `descripcion` VARCHAR(255) NOT NULL,
  `fecha_desde` VARCHAR(10) NOT NULL DEFAULT '',
  `fecha_hasta` VARCHAR(10) NOT NULL DEFAULT '',
  PRIMARY KEY (`codigo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `arca_tipos_comprobante` (`codigo`, `descripcion`) VALUES
  (1, 'Factura A'), (2, 'Nota de Débito A'), (3, 'Nota de Crédito A'),
  (4, 'Recibo A'), (5, 'Nota de Venta al Contado A'),
  (6, 'Factura B'), (7, 'Nota de Débito B'), (8, 'Nota de Crédito B'),
  (9, 'Recibo B'), (10, 'Nota de Venta al Contado B'),
  (11, 'Factura C'), (12, 'Nota de Débito C'), (13, 'Nota de Crédito C'),
  (15, 'Recibo C'), (19, 'Factura E'), (20, 'Nota de Débito E'),
  (21, 'Nota de Crédito E'),
  (201, 'Factura de Crédito Electrónica MiPyME A'),
  (202, 'Nota de Débito Electrónica MiPyME A'),
  (203, 'Nota de Crédito Electrónica MiPyME A'),
  (206, 'Factura de Crédito Electrónica MiPyME B'),
  (207, 'Nota de Débito Electrónica MiPyME B'),
  (208, 'Nota de Crédito Electrónica MiPyME B'),
  (211, 'Factura de Crédito Electrónica MiPyME C'),
  (212, 'Nota de Débito Electrónica MiPyME C'),
  (213, 'Nota de Crédito Electrónica MiPyME C')
ON DUPLICATE KEY UPDATE `codigo` = VALUES(`codigo`);

CREATE TABLE IF NOT EXISTS `arca_punto_venta_tipos` (
  `id_punto_venta` INT NOT NULL,
  `codigo_tipo_comprobante` INT NOT NULL,
  PRIMARY KEY (`id_punto_venta`, `codigo_tipo_comprobante`),
  CONSTRAINT `fk_arca_punto_venta_tipos_punto`
    FOREIGN KEY (`id_punto_venta`) REFERENCES `arca_puntos_venta` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_arca_punto_venta_tipos_tipo`
    FOREIGN KEY (`codigo_tipo_comprobante`) REFERENCES `arca_tipos_comprobante` (`codigo`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Actividades económicas sincronizadas por empresa desde el padrón ARCA (WS SR Padrón A5).
CREATE TABLE IF NOT EXISTS `arca_actividades_empresa` (
  `id_empresa` INT NOT NULL,
  `regimen` VARCHAR(32) NOT NULL,
  `codigo` BIGINT NOT NULL,
  `descripcion` VARCHAR(255) NOT NULL DEFAULT '',
  `nomenclador` INT NOT NULL DEFAULT 0,
  `orden` INT NOT NULL DEFAULT 0,
  `periodo` INT NULL,
  `fecha_sincronizacion` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id_empresa`, `regimen`, `nomenclador`, `codigo`),
  KEY `idx_arca_actividades_empresa_codigo` (`codigo`),
  CONSTRAINT `fk_arca_actividades_empresa_empresa`
    FOREIGN KEY (`id_empresa`) REFERENCES `empresas` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `empresas_padrones_retencion` (
  `id_empresa` INT NOT NULL,
  `id_provincia` INT NOT NULL,
  `url_padron` VARCHAR(2048) NOT NULL,
  PRIMARY KEY (`id_empresa`, `id_provincia`),
  CONSTRAINT `fk_empresas_padrones_retencion_empresa`
    FOREIGN KEY (`id_empresa`) REFERENCES `empresas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_empresas_padrones_retencion_provincia`
    FOREIGN KEY (`id_provincia`) REFERENCES `provincias` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 25: Padrón completo de tipos de comprobante (Excel AFIP 001-104).
-- Amplía sin reemplazar: conserva filas legacy de `tipos_comprobante` (id 1-6)
-- y el catálogo parcial de `arca_tipos_comprobante`. 077/078/079 se omiten
-- por estar vacíos en el Excel. Los tipos MiPyME (201-213) se conservan.
-- Empresas (configurarEmpresaARCA) lee `arca_tipos_comprobante`;
-- facturas de compra/venta leen `tipos_comprobante`.
-- ---------------------------------------------------------------------------

-- 25.1) Ampliar arca_tipos_comprobante (Empresas/ARCA) con el padrón completo.
INSERT INTO `arca_tipos_comprobante` (`codigo`, `descripcion`) VALUES
  (1, 'FACTURA A'),
  (2, 'NOTA DE DEBITO A'),
  (3, 'NOTA DE CREDITO A'),
  (4, 'RECIBO A'),
  (5, 'NOTA DE VENTA AL CONTADO A'),
  (6, 'FACTURA B'),
  (7, 'NOTA DE DEBITO B'),
  (8, 'NOTA DE CREDITO B'),
  (9, 'RECIBO B'),
  (10, 'NOTA DE VENTA AL CONTADO B'),
  (11, 'FACTURA C'),
  (12, 'NOTA DE DEBITO C'),
  (13, 'NOTA DE CREDITO C'),
  (14, 'DOCUMENTO ADUANERO'),
  (15, 'RECIBO C'),
  (16, 'NOTA DE VENTA AL CONTADO C'),
  (19, 'FACTURAS DE EXPORTACION'),
  (20, 'NOTA DE DEBITO POR OPERACIONES CON EL EXTERIOR'),
  (21, 'NOTA DE CREDITO POR OPERACIONES CON EL EXTERIOR'),
  (22, 'FACTURA - PERMISO EXPORTACION SIMPLIFICADO - DTO. 855/97'),
  (30, 'COMPROBANTE DE COMPRA DE BIENES USADOS'),
  (31, 'MANDATO - CONSIGNACION'),
  (32, 'COMPROBANTE PARA RECICLAR MATERIALES'),
  (34, 'COMPROBANTE A DEL APARTADO A INCISO F R G N 1415'),
  (35, 'COMPROBANTE B DEL ANEXO I, APARTADO A, INC. F), RG N 1415'),
  (36, 'COMPROBANTE C DEL ANEXO I, APARTADO A, INC. F), R.G. N 1415'),
  (37, 'NOTA DE DEBITO O DOCUMENTO EQUIVALENTE QUE CUMPLA CON LA R.G. N 1415'),
  (38, 'NOTA DE CREDITO O DOCUMENTO EQUIVALENTE QUE CUMPLA CON LA R.G. N 1415'),
  (39, 'OTRO COMPROBANTE A QUE CUMPLE CON LA R G 1415'),
  (40, 'OTRO COMPROBANTE B QUE CUMPLA CON LA R.G. N 1415'),
  (41, 'OTRO COMPROBANTE C QUE CUMPLA CON LA R.G. N 1415'),
  (50, 'RECIBO FACTURA A REGIMEN DE FACTURA DE CREDITO'),
  (51, 'FACTURA M'),
  (52, 'NOTA DE DEBITO M'),
  (53, 'NOTA DE CREDITO M'),
  (54, 'RECIBO M'),
  (55, 'NOTA DE VENTA AL CONTADO M'),
  (56, 'COMPROBANTE M DEL ANEXO I APARTADO A INC F R G N 1415'),
  (57, 'OTRO COMPROBANTE M QUE CUMPLA CON LA R G N 1415'),
  (58, 'CUENTA DE VENTA Y LIQUIDO PRODUCTO M'),
  (59, 'LIQUIDACION M'),
  (60, 'CUENTA DE VENTA Y LIQUIDO PRODUCTO A'),
  (61, 'CUENTA DE VENTA Y LIQUIDO PRODUCTO B'),
  (63, 'LIQUIDACION A'),
  (64, 'LIQUIDACION B'),
  (65, 'NOTA DE CREDITO DE COMPROBANTE CON COD. 34, 39, 58, 59, 60, 63, 96, 97'),
  (66, 'DESPACHO DE IMPORTACION'),
  (67, 'IMPORTACION DE SERVICIOS'),
  (68, 'LIQUIDACION C'),
  (70, 'RECIBO FACTURA DE CREDITO'),
  (71, 'CREDITO FISCAL POR CONTRIBUCION PATRONAL'),
  (73, 'FORMULARIO 1116 RT'),
  (74, 'CARTA DE PORTE PARA EL TRANSPORTE AUTOMOTOR PARA GRANOS'),
  (75, 'CARTA DE PORTE PARA EL TRANSPORTE FERROVIARIO PARA GRANOS'),
  (80, 'COMPROBANTE DIARIO DE CIERRE (ZETA)'),
  (81, 'TIQUE FACTURA A CONTROLADORES FISCALES'),
  (82, 'TIQUE - FACTURA B'),
  (83, 'TIQUE'),
  (84, 'COMPROBANTE FACTURA DE SERVICIOS PUBLICOS INTERESES FINANCIEROS'),
  (85, 'NOTA DE CREDITO SERVICIOS PUBLICOS NOTA DE CREDITO CONTROLADORES FISCALES'),
  (86, 'NOTA DE DEBITO SERVICIOS PUBLICOS'),
  (87, 'OTRO COMPROBANTE - SERVICIOS DEL EXTERIOR'),
  (88, 'OTRO COMPROBANTE - DOCUMENTO EXCEPTUADO / REMITO ELECTRONICO'),
  (89, 'OTRO COMPROBANTE - DOCUMENTO EXCEPTUADO - NOTA DE DEBITO / RESUMEN DE DATO'),
  (90, 'OTRO COMPROBANTE - DOCUMENTO EXCEPTUADO - NOTA DE CREDITO'),
  (91, 'REMITO R'),
  (92, 'AJUSTE CONTABLE QUE INCREMENTA EL DEBITO FISCAL'),
  (93, 'AJUSTE CONTABLE QUE DISMINUYE EL DEBITO FISCAL'),
  (94, 'AJUSTE CONTABLE QUE INCREMENTA EL CREDITO FISCAL'),
  (95, 'AJUSTE CONTABLE QUE DISMINUYE EL CREDITO FISCAL'),
  (96, 'FORMULARIO 1116 B'),
  (97, 'FORMULARIO 1116 C'),
  (99, 'OTROS COMP QUE NO CUMPLEN CON LA R G 3419 Y SUS MODIF'),
  (101, 'AJUSTE ANUAL PROVENIENTE DE LA D J DEL IVA POSITIVO'),
  (102, 'AJUSTE ANUAL PROVENIENTE DE LA D J DEL IVA NEGATIVO'),
  (103, 'NOTA DE ASIGNACION'),
  (104, 'NOTA DE CREDITO DE ASIGNACION'),
  (201, 'Factura de Crédito Electrónica MiPyME A'),
  (202, 'Nota de Débito Electrónica MiPyME A'),
  (203, 'Nota de Crédito Electrónica MiPyME A'),
  (206, 'Factura de Crédito Electrónica MiPyME B'),
  (207, 'Nota de Débito Electrónica MiPyME B'),
  (208, 'Nota de Crédito Electrónica MiPyME B'),
  (211, 'Factura de Crédito Electrónica MiPyME C'),
  (212, 'Nota de Débito Electrónica MiPyME C'),
  (213, 'Nota de Crédito Electrónica MiPyME C')
ON DUPLICATE KEY UPDATE `descripcion` = VALUES(`descripcion`);

-- 25.2) Ampliar tipos_comprobante (facturas compra/venta) sin borrar id 1-6.
-- Se agregan columnas de forma idempotente (mismo patrón que CORRECCIÓN 23/24).
SET @tc_codigo_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'tipos_comprobante'
    AND COLUMN_NAME = 'codigo_afip'
);
SET @tc_codigo_sql := IF(
  @tc_codigo_exists = 0,
  'ALTER TABLE `tipos_comprobante` ADD COLUMN `codigo_afip` INT NULL',
  'SELECT 1'
);
PREPARE tc_codigo_statement FROM @tc_codigo_sql;
EXECUTE tc_codigo_statement;
DEALLOCATE PREPARE tc_codigo_statement;

SET @tc_activo_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'tipos_comprobante'
    AND COLUMN_NAME = 'activo'
);
SET @tc_activo_sql := IF(
  @tc_activo_exists = 0,
  'ALTER TABLE `tipos_comprobante` ADD COLUMN `activo` TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT 1'
);
PREPARE tc_activo_statement FROM @tc_activo_sql;
EXECUTE tc_activo_statement;
DEALLOCATE PREPARE tc_activo_statement;

SET @tc_codigo_uq_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'tipos_comprobante'
    AND INDEX_NAME = 'uq_tipos_comprobante_codigo'
);
SET @tc_codigo_uq_sql := IF(
  @tc_codigo_uq_exists = 0,
  'ALTER TABLE `tipos_comprobante` ADD UNIQUE KEY `uq_tipos_comprobante_codigo` (`codigo_afip`)',
  'SELECT 1'
);
PREPARE tc_codigo_uq_statement FROM @tc_codigo_uq_sql;
EXECUTE tc_codigo_uq_statement;
DEALLOCATE PREPARE tc_codigo_uq_statement;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 26: Persistir montos por imputación en factura de venta.
-- facturas_venta_detalle_x_certificados_avance solo guardaba ids, por eso al
-- editar el lápiz mostraba 1 x monto_total y perdía lo tipeado.
-- ---------------------------------------------------------------------------
SET @fvxca_cant_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'facturas_venta_detalle_x_certificados_avance'
    AND COLUMN_NAME = 'cantidad'
);
SET @fvxca_cant_sql := IF(
  @fvxca_cant_exists = 0,
  'ALTER TABLE `facturas_venta_detalle_x_certificados_avance` ADD COLUMN `cantidad` DOUBLE NOT NULL DEFAULT 1 AFTER `id_certificado_avance`',
  'SELECT 1'
);
PREPARE fvxca_cant_statement FROM @fvxca_cant_sql;
EXECUTE fvxca_cant_statement;
DEALLOCATE PREPARE fvxca_cant_statement;

SET @fvxca_prec_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'facturas_venta_detalle_x_certificados_avance'
    AND COLUMN_NAME = 'precio'
);
SET @fvxca_prec_sql := IF(
  @fvxca_prec_exists = 0,
  'ALTER TABLE `facturas_venta_detalle_x_certificados_avance` ADD COLUMN `precio` DOUBLE NOT NULL DEFAULT 0 AFTER `cantidad`',
  'SELECT 1'
);
PREPARE fvxca_prec_statement FROM @fvxca_prec_sql;
EXECUTE fvxca_prec_statement;
DEALLOCATE PREPARE fvxca_prec_statement;

-- Backfill histórico: precio = monto_total del CA, cantidad = 1.
UPDATE `facturas_venta_detalle_x_certificados_avance` fvxca
INNER JOIN `certificados_avances_cabecera` ca ON ca.`id` = fvxca.`id_certificado_avance`
SET fvxca.`precio` = ca.`monto_total`,
    fvxca.`cantidad` = 1
WHERE fvxca.`precio` IS NULL OR fvxca.`precio` = 0;

ALTER TABLE `facturas_compra_detalle` CHANGE `porc_descuento` `porcentaje_descuento` DOUBLE NOT NULL DEFAULT '0';

ALTER TABLE `facturas_venta_otros`
  ADD COLUMN `regimen_text` VARCHAR(99) NULL DEFAULT NULL AFTER `id_regimen`,
  ADD COLUMN `codigo` VARCHAR(99) NULL DEFAULT NULL AFTER `regimen_text`,
  ADD COLUMN `articulo` VARCHAR(99) NULL DEFAULT NULL AFTER `codigo`;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 27: Eliminar la tabla tipos_comprobante.
-- El sistema ya usa arca_tipos_comprobante (por codigo ARCA). Primero hay que
-- quitar las FK que referencian la tabla; omitir cada ALTER si no existe en
-- el ambiente. Ejecutar manualmente.
-- ---------------------------------------------------------------------------
ALTER TABLE `facturas_venta`  DROP FOREIGN KEY `facturas_venta_ibfk_8`;
ALTER TABLE `facturas_compra` DROP FOREIGN KEY `facturas_compra_ibfk_8`;

DROP TABLE IF EXISTS `tipos_comprobante`;

-- ---------------------------------------------------------------------------
-- CORRECCION 28 (Computos): fecha de alta y de ultima modificacion del computo.
-- Sirve para ordenar la pantalla de inicio por modificacion (los mas recientes
-- primero). La columna de modificacion se actualiza sola en cada UPDATE.
-- Nota: si ya se aplico (linea 21 de este archivo), omitir el ALTER para que
-- no de error de columna duplicada.
-- ---------------------------------------------------------------------------
ALTER TABLE `computos` ADD `fecha_hora_alta` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `id_cuenta_valido`, ADD `fecha_hora_ultima_modificacion` DATETIME on update CURRENT_TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `fecha_hora_alta`;

UPDATE empresas SET cuit = '30680640919', direccion = 'Gutierrez Ricardo 2874 Piso: 1 y 2 - Ciudad de Buenos Aires', email = '', iibb = '901-165299-7', fecha_inicio_actividades = '1994-09-01' WHERE empresas.id = 1;
UPDATE empresas SET cuit = '30711153957', direccion = 'Av. Nicolas Milazzo 3251 - Ranelagh, Buenas Aires', id_condicion_iva = '1', iibb = '901-535262-3', fecha_inicio_actividades = '2009-11-01' WHERE empresas.id = 2;

UPDATE condiciones_iva SET condicion_iva = 'IVA Responsable Inscripto' WHERE condiciones_iva.id = 1;

-- ---------------------------------------------------------------------------
-- CORRECCION 29 (Facturación ARCA): facturas_venta/facturas_compra.id_tipo_comprobante
-- ---------------------------------------------------------------------------
UPDATE facturas_venta SET id_tipo_comprobante = id_tipo_comprobante - 1000 WHERE id_tipo_comprobante >= 1001;
UPDATE facturas_compra SET id_tipo_comprobante = id_tipo_comprobante - 1000 WHERE id_tipo_comprobante >= 1001;

ALTER TABLE `facturas_venta` ADD CONSTRAINT `facturas_venta_ibfk_8` FOREIGN KEY (`id_tipo_comprobante`) REFERENCES `arca_tipos_comprobante` (`codigo`);
ALTER TABLE `facturas_compra` ADD CONSTRAINT `facturas_compra_ibfk_8` FOREIGN KEY (`id_tipo_comprobante`) REFERENCES `arca_tipos_comprobante` (`codigo`);

UPDATE `empresas` SET `empresa` = 'NH Construcciones SRL' WHERE `empresas`.`id` = 1
UPDATE `empresas` SET `empresa` = 'NH Net SA' WHERE `empresas`.`id` = 2
-- ---------------------------------------------------------------------------
-- CORRECCION 30 (Listas de Corte): observaciones/notas por posicion.
-- Ejecutar una sola vez. Si la columna ya existe, omitir este ALTER.
-- ---------------------------------------------------------------------------
ALTER TABLE `lista_corte_posiciones`
  ADD COLUMN `observaciones` TEXT NULL DEFAULT NULL AFTER `calidad`;
-- =====================================================================
-- consultas.sql
-- Cambios de BD aplicados para el módulo de Packing List (29/10/2026)
-- =====================================================================

-- ---------------------------------------------------------------------
-- 1) Nuevos tipos de notificación para el módulo de Packing List
--    23: Aprobación de Packing List
--    24: Cancelación de Packing List
--    Ambos redirigen a la vista de la packing list correspondiente.
-- ---------------------------------------------------------------------
INSERT INTO tipos_notificacion (id, tipo, mensaje, redirect)
SELECT 23, 'Aprobación de Packing List', 'La packing list ha sido aprobada en el sistema', 'verPackingList.php?id='
WHERE NOT EXISTS (SELECT 1 FROM tipos_notificacion WHERE id = 23 OR tipo = 'Aprobación de Packing List');

INSERT INTO tipos_notificacion (id, tipo, mensaje, redirect)
SELECT 24, 'Cancelación de Packing List', 'La packing list ha sido cancelada en el sistema', 'verPackingList.php?id='
WHERE NOT EXISTS (SELECT 1 FROM tipos_notificacion WHERE id = 24 OR tipo = 'Cancelación de Packing List');

-- ---------------------------------------------------------------------
-- 2) Suscripciones a los nuevos tipos de notificación
--    Se copian los mismos usuarios que ya estaban suscriptos al tipo 7
--    ("Packing List para aprobar") para que reciban también los avisos
--    de aprobación y cancelación.
--    (Las consultas son idempotentes: no duplican si ya existen.)
-- ---------------------------------------------------------------------
INSERT INTO usuarios_tipos_notificacion (id_usuario, id_tipo_notificacion)
  SELECT DISTINCT t.id_usuario, 23 FROM usuarios_tipos_notificacion t
  WHERE t.id_tipo_notificacion = 7
    AND NOT EXISTS (
      SELECT 1 FROM usuarios_tipos_notificacion x
      WHERE x.id_usuario = t.id_usuario AND x.id_tipo_notificacion = 23
    );

INSERT INTO usuarios_tipos_notificacion (id_usuario, id_tipo_notificacion)
  SELECT DISTINCT t.id_usuario, 24 FROM usuarios_tipos_notificacion t
  WHERE t.id_tipo_notificacion = 7
    AND NOT EXISTS (
      SELECT 1 FROM usuarios_tipos_notificacion x
      WHERE x.id_usuario = t.id_usuario AND x.id_tipo_notificacion = 24
    );

-- ---------------------------------------------------------------------
-- CONSULTAS DE VERIFICACIÓN (sin cambios): correr para validar después
-- ---------------------------------------------------------------------
-- Tipos nuevos creados:
SELECT id, tipo, mensaje, redirect FROM tipos_notificacion WHERE id IN (23, 24);

-- Suscripciones activas a los tipos nuevos:
SELECT id_usuario, id_tipo_notificacion
  FROM usuarios_tipos_notificacion
  WHERE id_tipo_notificacion IN (23, 24)
  ORDER BY id_tipo_notificacion, id_usuario;

-- ---------------------------------------------------------------------
-- PENDIENTE DE REVISIÓN CON EL NEGOCIO (no se aplicó nada)
-- La tabla estados_packing_list tiene dos estados con nombre "Superado"
-- (ids 7 y 8). Evaluar si corresponde eliminar uno y cómo afecta a los
-- datos históricos de packing_lists_revisiones.id_estado_packing_list.
-- ---------------------------------------------------------------------
-- SELECT id, estado, COUNT(*) FROM estados_packing_list GROUP BY id, estado HAVING COUNT(*) > 1;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 31: Actividad ARCA y múltiples condiciones de venta en facturas.
-- La actividad seleccionada se envía en WSFE como Actividades.Actividad.Id.
-- Las condiciones de venta reutilizan formas_pago; WSFE no tiene un campo
-- estructurado para enviarlas, por lo que se conservan como datos internos.
-- ---------------------------------------------------------------------------
SET @actividad_factura_column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'facturas_venta'
    AND COLUMN_NAME = 'actividad_arca_id'
);
SET @actividad_factura_column_sql := IF(
  @actividad_factura_column_exists = 0,
  'ALTER TABLE `facturas_venta` ADD COLUMN `actividad_arca_id` BIGINT NULL AFTER `id_empresa`',
  'SELECT 1'
);
PREPARE actividad_factura_column_statement FROM @actividad_factura_column_sql;
EXECUTE actividad_factura_column_statement;
DEALLOCATE PREPARE actividad_factura_column_statement;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 32: Leyenda fiscal editable y remito R relacionado en ventas.
-- ---------------------------------------------------------------------------
SET @leyenda_factura_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta'
    AND COLUMN_NAME = 'leyenda_impositiva'
);
SET @leyenda_factura_sql := IF(
  @leyenda_factura_exists = 0,
  'ALTER TABLE `facturas_venta` ADD COLUMN `leyenda_impositiva` TEXT NULL AFTER `observaciones`',
  'SELECT 1'
);
PREPARE leyenda_factura_statement FROM @leyenda_factura_sql;
EXECUTE leyenda_factura_statement;
DEALLOCATE PREPARE leyenda_factura_statement;

SET @remito_pv_factura_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta'
    AND COLUMN_NAME = 'remito_punto_venta'
);
SET @remito_pv_factura_sql := IF(
  @remito_pv_factura_exists = 0,
  'ALTER TABLE `facturas_venta` ADD COLUMN `remito_punto_venta` INT NULL AFTER `leyenda_impositiva`',
  'SELECT 1'
);
PREPARE remito_pv_factura_statement FROM @remito_pv_factura_sql;
EXECUTE remito_pv_factura_statement;
DEALLOCATE PREPARE remito_pv_factura_statement;

SET @remito_num_factura_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta'
    AND COLUMN_NAME = 'remito_numero'
);
SET @remito_num_factura_sql := IF(
  @remito_num_factura_exists = 0,
  'ALTER TABLE `facturas_venta` ADD COLUMN `remito_numero` INT NULL AFTER `remito_punto_venta`',
  'SELECT 1'
);
PREPARE remito_num_factura_statement FROM @remito_num_factura_sql;
EXECUTE remito_num_factura_statement;
DEALLOCATE PREPARE remito_num_factura_statement;

CREATE TABLE IF NOT EXISTS `facturas_venta_condiciones_pago` (
  `id_factura_venta` INT NOT NULL,
  `id_forma_pago` INT NOT NULL,
  PRIMARY KEY (`id_factura_venta`, `id_forma_pago`),
  CONSTRAINT `fk_factura_venta_condiciones_pago_factura`
    FOREIGN KEY (`id_factura_venta`) REFERENCES `facturas_venta` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_factura_venta_condiciones_pago_forma`
    FOREIGN KEY (`id_forma_pago`) REFERENCES `formas_pago` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registro ficticio solo para probar el selector de actividades en desarrollo.
-- El código 999999 no corresponde al padrón ARCA y la emisión se bloquea desde el código.
INSERT INTO `arca_actividades_empresa`
  (`id_empresa`, `regimen`, `codigo`, `descripcion`, `nomenclador`, `orden`, `periodo`)
SELECT e.id, 'prueba', 999999, 'Actividad de prueba (no válida para emisión ARCA)', 0, 0, NULL
FROM `empresas` e
WHERE e.empresa = 'NH Construcciones' AND e.cuit = '30680640919'
  AND NOT EXISTS (
    SELECT 1 FROM `arca_actividades_empresa` a
    WHERE a.id_empresa = e.id AND a.regimen = 'prueba' AND a.codigo = 999999
  );

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 33: Datos y plazos para Factura de Crédito Electrónica MiPyME.
-- ---------------------------------------------------------------------------
SET @fce_company_cbu_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empresas' AND COLUMN_NAME = 'cbu_emisor');
SET @fce_company_cbu_sql := IF(@fce_company_cbu_exists = 0, 'ALTER TABLE `empresas` ADD COLUMN `cbu_emisor` VARCHAR(22) NULL', 'SELECT 1');
PREPARE fce_company_cbu_statement FROM @fce_company_cbu_sql; EXECUTE fce_company_cbu_statement; DEALLOCATE PREPARE fce_company_cbu_statement;

SET @fce_company_alias_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empresas' AND COLUMN_NAME = 'alias_cbu');
SET @fce_company_alias_sql := IF(@fce_company_alias_exists = 0, 'ALTER TABLE `empresas` ADD COLUMN `alias_cbu` VARCHAR(20) NULL', 'SELECT 1');
PREPARE fce_company_alias_statement FROM @fce_company_alias_sql; EXECUTE fce_company_alias_statement; DEALLOCATE PREPARE fce_company_alias_statement;

SET @fce_payment_days_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'formas_pago' AND COLUMN_NAME = 'dias_vencimiento');
SET @fce_payment_days_sql := IF(@fce_payment_days_exists = 0, 'ALTER TABLE `formas_pago` ADD COLUMN `dias_vencimiento` INT NULL', 'SELECT 1');
PREPARE fce_payment_days_statement FROM @fce_payment_days_sql; EXECUTE fce_payment_days_statement; DEALLOCATE PREPARE fce_payment_days_statement;

SET @fce_invoice_date_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fce_fecha_vencimiento');
SET @fce_invoice_date_sql := IF(@fce_invoice_date_exists = 0, 'ALTER TABLE `facturas_venta` ADD COLUMN `fce_fecha_vencimiento` DATE NULL', 'SELECT 1');
PREPARE fce_invoice_date_statement FROM @fce_invoice_date_sql; EXECUTE fce_invoice_date_statement; DEALLOCATE PREPARE fce_invoice_date_statement;

SET @fce_invoice_cbu_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fce_cbu');
SET @fce_invoice_cbu_sql := IF(@fce_invoice_cbu_exists = 0, 'ALTER TABLE `facturas_venta` ADD COLUMN `fce_cbu` VARCHAR(22) NULL', 'SELECT 1');
PREPARE fce_invoice_cbu_statement FROM @fce_invoice_cbu_sql; EXECUTE fce_invoice_cbu_statement; DEALLOCATE PREPARE fce_invoice_cbu_statement;

SET @fce_invoice_alias_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fce_alias_cbu');
SET @fce_invoice_alias_sql := IF(@fce_invoice_alias_exists = 0, 'ALTER TABLE `facturas_venta` ADD COLUMN `fce_alias_cbu` VARCHAR(20) NULL', 'SELECT 1');
PREPARE fce_invoice_alias_statement FROM @fce_invoice_alias_sql; EXECUTE fce_invoice_alias_statement; DEALLOCATE PREPARE fce_invoice_alias_statement;

SET @fce_invoice_transfer_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fce_transferencia');
SET @fce_invoice_transfer_sql := IF(@fce_invoice_transfer_exists = 0, 'ALTER TABLE `facturas_venta` ADD COLUMN `fce_transferencia` VARCHAR(3) NULL', 'SELECT 1');
PREPARE fce_invoice_transfer_statement FROM @fce_invoice_transfer_sql; EXECUTE fce_invoice_transfer_statement; DEALLOCATE PREPARE fce_invoice_transfer_statement;

// Tablas que faltaban


CREATE TABLE IF NOT EXISTS `tipos_cuenta` (
  `id` int NOT NULL AUTO_INCREMENT,
  `tipo_cuenta` varchar(99) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cuentas_x_tipos_cuenta` (
  `id_cuenta` int NOT NULL,
  `id_tipo_cuenta` int NOT NULL,
  PRIMARY KEY (`id_cuenta`,`id_tipo_cuenta`),
  KEY `fk_cxt_tipo` (`id_tipo_cuenta`),
  CONSTRAINT `fk_cxt_cuenta` FOREIGN KEY (`id_cuenta`) REFERENCES `cuentas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cxt_tipo` FOREIGN KEY (`id_tipo_cuenta`) REFERENCES `tipos_cuenta` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- CORRECCIÓN 34: NCM por renglón en facturas de venta (exportaciones ARCA).
-- Se envía en WSFE como Items.Item[].Ncm y se imprime en el PDF.
-- ---------------------------------------------------------------------------
SET @ncm_column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'facturas_venta_detalle'
    AND COLUMN_NAME = 'ncm'
);
SET @ncm_column_sql := IF(
  @ncm_column_exists = 0,
  'ALTER TABLE `facturas_venta_detalle` ADD COLUMN `ncm` VARCHAR(20) NULL AFTER `descripcion`',
  'SELECT 1'
);
PREPARE ncm_column_statement FROM @ncm_column_sql;
EXECUTE ncm_column_statement;
DEALLOCATE PREPARE ncm_column_statement;

-- Parámetro 13: NCM por defecto para nuevas líneas de factura de venta.
INSERT INTO parametros (id, parametro, valor)
SELECT 13, 'NCM por defecto Factura Venta', '73.08.20.00' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM parametros WHERE id = 13);

-- ---------------------------------------------------------------------------
-- tipos_iva: tasas de IVA por concepto contable (relación lógica con
-- conceptos_contables.id_alicuota_iva, sin FK). Usado por gestionarPedido,
-- listarConceptosContables, importConceptosContables y FacturacionARCA.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tipos_iva` (
  `id` int NOT NULL AUTO_INCREMENT,
  `tasa` decimal(5,2) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tipos_iva` (`id`, `tasa`) SELECT 1, 0.00 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_iva` WHERE `id` = 1);
INSERT INTO `tipos_iva` (`id`, `tasa`) SELECT 2, 10.50 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_iva` WHERE `id` = 2);
INSERT INTO `tipos_iva` (`id`, `tasa`) SELECT 3, 21.00 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_iva` WHERE `id` = 3);

-- ---------------------------------------------------------------------------
-- Backfill de cuentas_x_tipos_cuenta a partir de la columna legada
-- cuentas.id_tipo_cuenta. Solo útil para bases restauradas del dump viejo
-- (donde la pivote no existía). Idempotente.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `cuentas_x_tipos_cuenta` (`id_cuenta`, `id_tipo_cuenta`)
SELECT `id`, `id_tipo_cuenta`
FROM `cuentas`
WHERE `id_tipo_cuenta` IS NOT NULL
  AND `id_tipo_cuenta` > 0
  AND `id_tipo_cuenta` IN (SELECT `id` FROM `tipos_cuenta`);

CREATE TABLE IF NOT EXISTS `despachos_occ` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `id_despacho` INT(11) NOT NULL,
  `id_occ` INT(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_despachos_occ` (`id_despacho`, `id_occ`),
  KEY `idx_despachos_occ_occ` (`id_occ`),
  CONSTRAINT `fk_despachos_occ_despacho`
    FOREIGN KEY (`id_despacho`) REFERENCES `despachos` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_despachos_occ_occ`
    FOREIGN KEY (`id_occ`) REFERENCES `occ` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `despachos_occ` (`id_despacho`, `id_occ`)
SELECT des.`id`, o.`id`
FROM `despachos` des
INNER JOIN `proyectos` p
    ON p.`id` = des.`id_proyecto`
INNER JOIN (
    SELECT `id_cuenta_cliente`, `numero`, MIN(`id`) AS `id`
    FROM `occ`
    GROUP BY `id_cuenta_cliente`, `numero`
    HAVING COUNT(*) = 1
) o
    ON o.`id_cuenta_cliente` = p.`id_cliente`
   AND o.`numero` = des.`detalle_oc`
WHERE des.`detalle_oc` <> '';

-- Ejecutar solo si la columna aún no existe
ALTER TABLE `despachos`
    ADD COLUMN `fecha_hora_despachado` DATETIME NULL AFTER `fecha`;

-- Recalcular el total para contar solo despachos confirmados
UPDATE `packing_lists_componentes` plc
LEFT JOIN (
    SELECT bd.`id_detalle_bulto` AS `id_componente`,
           SUM(bd.`cantidad`) AS `cantidad_despachada`
    FROM `bultos_detalle` bd
    INNER JOIN `bultos` b
        ON b.`id` = bd.`id_bulto`
    INNER JOIN `despachos` des
        ON des.`id` = b.`id_despacho`
    WHERE bd.`id_tipo_bulto` IN (1, 2)
      AND des.`id_estado_despacho` = 2
    GROUP BY bd.`id_detalle_bulto`
) despachados
    ON despachados.`id_componente` = plc.`id`
SET plc.`cantidad_despachada` =
    COALESCE(despachados.`cantidad_despachada`, 0);

-- ---------------------------------------------------------------------------
-- Presupuestos: datos de cabecera de la oferta
-- Ejecutar solo si las columnas aǧn no existen.
-- ---------------------------------------------------------------------------
ALTER TABLE `presupuestos`
    ADD COLUMN `certificacion` VARCHAR(199) NOT NULL DEFAULT '' AFTER `observaciones`,
    ADD COLUMN `forma_pago` VARCHAR(199) NOT NULL DEFAULT '' AFTER `certificacion`,
    ADD COLUMN `plazo_entrega_dias` INT(11) NULL DEFAULT NULL AFTER `forma_pago`,
    ADD COLUMN `validez_oferta_dias` INT(11) NULL DEFAULT NULL AFTER `plazo_entrega_dias`;

-- ---------------------------------------------------------------------------
-- Eliminar "Otros Regímenes" de facturas de venta.
-- La información fiscal de percepciones queda en facturas_venta_retenciones.
-- EJECUTAR MANUALMENTE Y CON BACKUP PREVIO.
-- ---------------------------------------------------------------------------
DROP TABLE IF EXISTS `facturas_venta_otros`;

-- Tipos historicos de cuentas: conservar las siglas originales.
-- No fijar IDs ni volver a insertar un tipo que ya exista.
INSERT INTO `tipos_cuenta` (`tipo_cuenta`)
SELECT 'PRVA'
WHERE NOT EXISTS (
    SELECT 1 FROM `tipos_cuenta`
    WHERE UPPER(TRIM(`tipo_cuenta`)) = 'PRVA'
);

INSERT INTO `tipos_cuenta` (`tipo_cuenta`)
SELECT 'META'
WHERE NOT EXISTS (
    SELECT 1 FROM `tipos_cuenta`
    WHERE UPPER(TRIM(`tipo_cuenta`)) = 'META'
);

-- Factura E: ejecutar este bloque antes de guardar facturas de exportación.
-- Conserva los datos de exportación en borradores y en la copia fiscal histórica.
SET @columna_exportacion_existe = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta'
      AND COLUMN_NAME = 'datos_exportacion'
);
SET @sql_columna_exportacion = IF(
    @columna_exportacion_existe = 0,
    'ALTER TABLE facturas_venta ADD COLUMN datos_exportacion LONGTEXT NULL',
    'SELECT 1'
);
PREPARE columna_exportacion FROM @sql_columna_exportacion;
EXECUTE columna_exportacion;
DEALLOCATE PREPARE columna_exportacion;

-- Factura E: unidad de medida de exportación por ítem.
-- Ejecutar este bloque antes de guardar ítems de exportación con unidades diferentes.
SET @unidad_exportacion_existe = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta_detalle'
      AND COLUMN_NAME = 'unidad_medida_exportacion'
);
SET @sql_unidad_exportacion = IF(
    @unidad_exportacion_existe = 0,
    'ALTER TABLE facturas_venta_detalle ADD COLUMN unidad_medida_exportacion SMALLINT UNSIGNED NULL',
    'SELECT 1'
);
PREPARE unidad_exportacion_item FROM @sql_unidad_exportacion;
EXECUTE unidad_exportacion_item;
DEALLOCATE PREPARE unidad_exportacion_item;

-- Catálogo de países de destino WSFEX para imprimir comprobantes sin consultar ARCA.
-- Se completa al actualizar los catálogos de exportación desde el sistema.
CREATE TABLE IF NOT EXISTS arca_paises_exportacion (
    codigo SMALLINT UNSIGNED NOT NULL PRIMARY KEY,
    descripcion VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `usuarios`
    (`usuario`, `contrasenia`, `email`, `id_perfil`, `fecha_alta`, `activo`, `anulado`)
SELECT
    'Desconocido', MD5(UUID()), '', p.`id`, CURRENT_DATE(), 0, 0
FROM `perfiles` p
WHERE p.`perfil` = 'Externo'
  AND p.`anulado` = 0
  AND NOT EXISTS (
      SELECT 1
      FROM `usuarios` u
      WHERE TRIM(u.`usuario`) = 'Desconocido'
  )
LIMIT 1;

SELECT u.`id`, u.`usuario`, p.`perfil`, u.`activo`, u.`anulado`
FROM `usuarios` u
INNER JOIN `perfiles` p ON p.`id` = u.`id_perfil`
WHERE TRIM(u.`usuario`) = 'Desconocido';

-- ---------------------------------------------------------------------------
-- MIGRACIÓN ERP Grupo NH: esquema previo requerido por migrar_erp.php.
-- Revisar contra la base destino y ejecutar manualmente una sola vez,
-- con backup previo. Este agente no ejecuta estas consultas.
-- ---------------------------------------------------------------------------

-- Conservar los valores de origen que no tienen columna funcional equivalente.
ALTER TABLE `presupuestos`
    ADD COLUMN `emisor_origen` TEXT NULL AFTER `id_usuario`,
    ADD COLUMN `cliente_origen` TEXT NULL AFTER `emisor_origen`;

ALTER TABLE `sitios`
    ADD COLUMN `directorio` TEXT NULL AFTER `observaciones`,
    ADD COLUMN `id_cliente_historico` INT NULL AFTER `id_cuenta_duenio`;

ALTER TABLE `proyectos`
    ADD COLUMN `usuario_origen` VARCHAR(199) NULL AFTER `id_usuario`,
    ADD COLUMN `fecha_alta_o_edicion` DATETIME NULL AFTER `usuario_origen`,
    ADD COLUMN `monto_presupuestado` DOUBLE NULL,
    ADD COLUMN `monto_presupuestado_uss` DOUBLE NULL,
    ADD COLUMN `monto_facturado` DOUBLE NULL,
    ADD COLUMN `monto_facturado_uss` DOUBLE NULL,
    ADD COLUMN `id_cliente_historico` INT NULL,
    ADD COLUMN `directorio` TEXT NULL;

ALTER TABLE `tareas`
    ADD COLUMN `id_tarea_origen` INT NULL,
    ADD COLUMN `id_empresa_origen` INT NULL,
    ADD COLUMN `tarea_origen` VARCHAR(199) NULL,
    ADD UNIQUE KEY `uq_tareas_origen_empresa_id` (`id_empresa_origen`, `id_tarea_origen`);

-- Un valor ausente del ERP se guardará como NULL. Las claves foráneas se
-- conservarán; el importador suspende su comprobación solo en su conexión.
ALTER TABLE `presupuestos`
    MODIFY COLUMN `fecha` DATE NULL,
    MODIFY COLUMN `id_cuenta` INT NULL,
    MODIFY COLUMN `solicitante` VARCHAR(199) NULL,
    MODIFY COLUMN `referencia` VARCHAR(299) NULL,
    MODIFY COLUMN `descripcion` TEXT NULL,
    MODIFY COLUMN `id_moneda` INT NULL,
    MODIFY COLUMN `monto` DOUBLE NULL,
    MODIFY COLUMN `adjudicado` TINYINT NULL,
    MODIFY COLUMN `observaciones` TEXT NULL,
    MODIFY COLUMN `es_marco` TINYINT NULL,
    MODIFY COLUMN `id_linea_negocio` INT NULL;

ALTER TABLE `sitios`
    MODIFY COLUMN `observaciones` TEXT NULL,
    MODIFY COLUMN `id_cuenta_duenio` INT NULL,
    MODIFY COLUMN `id_pais` INT NULL,
    MODIFY COLUMN `id_provincia` INT NULL,
    MODIFY COLUMN `id_localidad` INT NULL;

ALTER TABLE `proyectos`
    MODIFY COLUMN `descripcion` TEXT NULL,
    MODIFY COLUMN `fecha_pedido` DATE NULL,
    MODIFY COLUMN `id_cliente` INT NULL,
    MODIFY COLUMN `id_gerente` INT NULL,
    MODIFY COLUMN `id_usuario` INT NULL,
    MODIFY COLUMN `solicitante` VARCHAR(199) NULL,
    MODIFY COLUMN `informacion_entrada` TEXT NULL,
    MODIFY COLUMN `facturado` BOOLEAN NULL DEFAULT NULL
      COMMENT 'Campo sin uso identificado. Se utiliza?';

-- El importador crea el sector "Desconocido" y la línea "Indefinida"
-- idempotentemente, y usa los IDs devueltos por la base; no fija esos IDs.

-- Preparar catálogos que faltan en la base destino. No sobrescribir IDs existentes.
INSERT INTO `tipos_estructura` (`id`, `tipo`)
SELECT 7, 'FSC' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_estructura` WHERE `id` = 7)
  AND NOT EXISTS (SELECT 1 FROM `tipos_estructura` WHERE UPPER(TRIM(`tipo`)) = 'FSC');
INSERT INTO `tipos_estructura` (`id`, `tipo`)
SELECT 8, 'MPL' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_estructura` WHERE `id` = 8)
  AND NOT EXISTS (SELECT 1 FROM `tipos_estructura` WHERE UPPER(TRIM(`tipo`)) = 'MPL');
INSERT INTO `tipos_estructura` (`id`, `tipo`)
SELECT 9, 'RMNH' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_estructura` WHERE `id` = 9)
  AND NOT EXISTS (SELECT 1 FROM `tipos_estructura` WHERE UPPER(TRIM(`tipo`)) = 'RMNH');

INSERT INTO `tipos_montaje` (`tipo`)
SELECT 'Caño' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_montaje` WHERE UPPER(TRIM(`tipo`)) = 'CAÑO');
INSERT INTO `tipos_montaje` (`tipo`)
SELECT 'Macizo' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tipos_montaje` WHERE UPPER(TRIM(`tipo`)) = 'MACIZO');

INSERT INTO `sectores` (`sector`)
SELECT 'Desconocido' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `sectores` WHERE UPPER(TRIM(`sector`)) = 'DESCONOCIDO');
INSERT INTO `lineas_negocio` (`linea_negocio`)
SELECT 'Indefinida' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `lineas_negocio` WHERE UPPER(TRIM(`linea_negocio`)) = 'INDEFINIDA');
INSERT INTO `estados_proyecto` (`estado`)
SELECT 'En certificación' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `estados_proyecto` WHERE UPPER(TRIM(`estado`)) = 'EN CERTIFICACIÓN');
INSERT INTO `estados_proyecto` (`estado`)
SELECT 'En Stock' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `estados_proyecto` WHERE UPPER(TRIM(`estado`)) = 'EN STOCK');

-- ARCA: identificar el documento sin volver a cargar el numero de la cuenta.
SET @documento_cuenta_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas' AND COLUMN_NAME = 'tipo_documento_arca');
SET @documento_cuenta_sql = IF(@documento_cuenta_existe = 0,
    'ALTER TABLE cuentas ADD COLUMN tipo_documento_arca SMALLINT UNSIGNED NULL', 'SELECT 1');
PREPARE documento_cuenta FROM @documento_cuenta_sql;
EXECUTE documento_cuenta;
DEALLOCATE PREPARE documento_cuenta;


-- Facturación ARCA: conservar concepto y fechas en los borradores.
-- Ejecutar este bloque manualmente antes de usar la versión actualizada.
SET @campo_borrador_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'concepto_arca');
SET @campo_borrador_sql = IF(@campo_borrador_existe = 0,
    'ALTER TABLE facturas_venta ADD COLUMN concepto_arca TINYINT UNSIGNED NULL', 'SELECT 1');
PREPARE campo_borrador FROM @campo_borrador_sql;
EXECUTE campo_borrador;
DEALLOCATE PREPARE campo_borrador;

SET @campo_borrador_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fecha_servicio_desde');
SET @campo_borrador_sql = IF(@campo_borrador_existe = 0,
    'ALTER TABLE facturas_venta ADD COLUMN fecha_servicio_desde DATE NULL', 'SELECT 1');
PREPARE campo_borrador FROM @campo_borrador_sql;
EXECUTE campo_borrador;
DEALLOCATE PREPARE campo_borrador;

SET @campo_borrador_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fecha_servicio_hasta');
SET @campo_borrador_sql = IF(@campo_borrador_existe = 0,
    'ALTER TABLE facturas_venta ADD COLUMN fecha_servicio_hasta DATE NULL', 'SELECT 1');
PREPARE campo_borrador FROM @campo_borrador_sql;
EXECUTE campo_borrador;
DEALLOCATE PREPARE campo_borrador;

SET @campo_borrador_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'facturas_venta' AND COLUMN_NAME = 'fecha_vencimiento_pago');
SET @campo_borrador_sql = IF(@campo_borrador_existe = 0,
    'ALTER TABLE facturas_venta ADD COLUMN fecha_vencimiento_pago DATE NULL', 'SELECT 1');
PREPARE campo_borrador FROM @campo_borrador_sql;
EXECUTE campo_borrador;
DEALLOCATE PREPARE campo_borrador;

-- ARCA: modalidad A, reutilizando el CBU existente del emisor.
SET @modalidad_a_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empresas' AND COLUMN_NAME = 'modalidad_factura_a');
SET @modalidad_a_sql = IF(@modalidad_a_existe = 0,
    'ALTER TABLE empresas ADD COLUMN modalidad_factura_a VARCHAR(12) NOT NULL DEFAULT ''comun''', 'SELECT 1');
PREPARE modalidad_a FROM @modalidad_a_sql;
EXECUTE modalidad_a;
DEALLOCATE PREPARE modalidad_a;

-- Ampliar el catalogo existente sin cambiar sus identificadores locales.
INSERT INTO condiciones_iva (condicion_iva) SELECT 'Proveedor del Exterior'
WHERE NOT EXISTS (SELECT 1 FROM condiciones_iva WHERE condicion_iva = 'Proveedor del Exterior');
INSERT INTO condiciones_iva (condicion_iva) SELECT 'Cliente del Exterior'
WHERE NOT EXISTS (SELECT 1 FROM condiciones_iva WHERE condicion_iva = 'Cliente del Exterior');
INSERT INTO condiciones_iva (condicion_iva) SELECT 'IVA Liberado - Ley N° 19.640'
WHERE NOT EXISTS (SELECT 1 FROM condiciones_iva WHERE condicion_iva = 'IVA Liberado - Ley N° 19.640');
INSERT INTO condiciones_iva (condicion_iva) SELECT 'Monotributista Social'
WHERE NOT EXISTS (SELECT 1 FROM condiciones_iva WHERE condicion_iva = 'Monotributista Social');
INSERT INTO condiciones_iva (condicion_iva) SELECT 'IVA No Alcanzado'
WHERE NOT EXISTS (SELECT 1 FROM condiciones_iva WHERE condicion_iva = 'IVA No Alcanzado');
INSERT INTO condiciones_iva (condicion_iva) SELECT 'Monotributo Trabajador Independiente Promovido'
WHERE NOT EXISTS (SELECT 1 FROM condiciones_iva WHERE condicion_iva = 'Monotributo Trabajador Independiente Promovido');
INSERT INTO arca_tipos_comprobante (codigo, descripcion, fecha_desde, fecha_hasta) VALUES (51, 'Factura A con leyenda Operación sujeta a retención', '', '')
ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion);
INSERT INTO arca_tipos_comprobante (codigo, descripcion, fecha_desde, fecha_hasta) VALUES (52, 'Nota de Débito A con leyenda Operación sujeta a retención', '', '')
ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion);
INSERT INTO arca_tipos_comprobante (codigo, descripcion, fecha_desde, fecha_hasta) VALUES (53, 'Nota de Crédito A con leyenda Operación sujeta a retención', '', '')
ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion);

-- ARCA: clasificacion de regimenes importados de Bejerman. No crea tablas.
-- Ejecutar manualmente antes de importar el Excel o configurar su tratamiento fiscal.
SET @campo_regimen_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'regimenes_facturacion' AND COLUMN_NAME = 'clase_impuesto_bejerman');
SET @campo_regimen_sql = IF(@campo_regimen_existe = 0,
    'ALTER TABLE regimenes_facturacion ADD COLUMN clase_impuesto_bejerman TINYINT UNSIGNED NULL', 'SELECT 1');
PREPARE campo_regimen FROM @campo_regimen_sql;
EXECUTE campo_regimen;
DEALLOCATE PREPARE campo_regimen;

SET @campo_regimen_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'regimenes_facturacion' AND COLUMN_NAME = 'tipo_regimen_bejerman');
SET @campo_regimen_sql = IF(@campo_regimen_existe = 0,
    'ALTER TABLE regimenes_facturacion ADD COLUMN tipo_regimen_bejerman TINYINT UNSIGNED NULL', 'SELECT 1');
PREPARE campo_regimen FROM @campo_regimen_sql;
EXECUTE campo_regimen;
DEALLOCATE PREPARE campo_regimen;

SET @campo_regimen_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'regimenes_facturacion' AND COLUMN_NAME = 'computo_venta_bejerman');
SET @campo_regimen_sql = IF(@campo_regimen_existe = 0,
    'ALTER TABLE regimenes_facturacion ADD COLUMN computo_venta_bejerman TINYINT UNSIGNED NULL', 'SELECT 1');
PREPARE campo_regimen FROM @campo_regimen_sql;
EXECUTE campo_regimen;
DEALLOCATE PREPARE campo_regimen;

SET @campo_regimen_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'regimenes_facturacion' AND COLUMN_NAME = 'habilitado_bejerman');
SET @campo_regimen_sql = IF(@campo_regimen_existe = 0,
    'ALTER TABLE regimenes_facturacion ADD COLUMN habilitado_bejerman TINYINT UNSIGNED NULL', 'SELECT 1');
PREPARE campo_regimen FROM @campo_regimen_sql;
EXECUTE campo_regimen;
DEALLOCATE PREPARE campo_regimen;

SET @campo_regimen_existe = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'regimenes_facturacion' AND COLUMN_NAME = 'codigo_tributo_arca');
SET @campo_regimen_sql = IF(@campo_regimen_existe = 0,
    'ALTER TABLE regimenes_facturacion ADD COLUMN codigo_tributo_arca SMALLINT UNSIGNED NULL', 'SELECT 1');
PREPARE campo_regimen FROM @campo_regimen_sql;
EXECUTE campo_regimen;
DEALLOCATE PREPARE campo_regimen;

-- Facturas de compra: conservar la alícuota aplicada a cada ítem.
ALTER TABLE facturas_compra_detalle ADD COLUMN tasa_iva DECIMAL(6,2) NULL;

-- Facturas de venta: conservar la alícuota aplicada a cada ítem.
ALTER TABLE facturas_venta_detalle ADD COLUMN tasa_iva DECIMAL(6,2) NULL;

-- Completar las alícuotas soportadas por el sistema, sin modificar las existentes.
INSERT INTO tipos_iva (tasa) SELECT 0.00 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tasa = 0.00);
INSERT INTO tipos_iva (tasa) SELECT 2.50 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tasa = 2.50);
INSERT INTO tipos_iva (tasa) SELECT 5.00 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tasa = 5.00);
INSERT INTO tipos_iva (tasa) SELECT 10.50 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tasa = 10.50);
INSERT INTO tipos_iva (tasa) SELECT 21.00 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tasa = 21.00);
INSERT INTO tipos_iva (tasa) SELECT 27.00 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM tipos_iva WHERE tasa = 27.00);

-- Verificar la definición de la columna antes de ejecutar: el esquema de referencia
-- la define como DOUBLE NOT NULL. MODIFY debe conservar su definición vigente.
ALTER TABLE facturas_compra_detalle
  MODIFY COLUMN precio DOUBLE NOT NULL
  COMMENT 'La carga actual guarda 0; los precios se almacenan por imputación. El informe de centros de costo aún consulta esta columna y puede mostrar 0.';

-- Caso 5.2. Aplicar antes de habilitar reintentos con números compartidos.
-- Mantener la garantía de un único comprobante autorizado por número y serie.
SET @alta_columna_numero_cae := IF(EXISTS(
    SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'comprobantes_arca' AND column_name = 'numero_comprobante_activo'
), 'MODIFY', 'ADD');
SET @quitar_indice_numero_anterior := IF(EXISTS(
    SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE()
    AND table_name = 'comprobantes_arca' AND index_name = 'uq_comprobante_fiscal'
), ', DROP INDEX uq_comprobante_fiscal', '');
SET @crear_indice_numero_cae := IF(EXISTS(
    SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE()
    AND table_name = 'comprobantes_arca' AND index_name = 'uq_comprobante_fiscal_activo'
), '', ', ADD UNIQUE KEY uq_comprobante_fiscal_activo (homologacion, emisor_cuit, punto_venta, tipo_comprobante, numero_comprobante_activo)');
SET @migracion_numero_cae := CONCAT(
    'ALTER TABLE comprobantes_arca MODIFY estado ENUM(''pendiente'',''enviando'',''autorizado'',''rechazado'',''incierto'',''descartado'') NOT NULL DEFAULT ''pendiente'', ',
    @alta_columna_numero_cae, ' numero_comprobante_activo BIGINT UNSIGNED GENERATED ALWAYS AS ',
    '(CASE WHEN estado = ''autorizado'' THEN numero_comprobante ELSE NULL END) STORED',
    @quitar_indice_numero_anterior, @crear_indice_numero_cae
);
PREPARE migracion_numero_cae FROM @migracion_numero_cae;
EXECUTE migracion_numero_cae;
DEALLOCATE PREPARE migracion_numero_cae;


-- Proyectos: revisar si el campo facturado se utiliza.
ALTER TABLE proyectos
    MODIFY COLUMN facturado BOOLEAN NULL DEFAULT NULL
    COMMENT 'Campo sin uso identificado. Se utiliza?';

-- Migración ERP: conservar direcciones y nombres históricos completos.
-- Revisar los formularios, listados y validaciones antes de utilizar estos campos.
-- Ejecutar manualmente, luego de verificar la definición vigente y contar con respaldo.
ALTER TABLE sitios
    MODIFY COLUMN direccion TEXT NOT NULL;

ALTER TABLE proyectos
    MODIFY COLUMN nombre TEXT NOT NULL;

-- ---------------------------------------------------------------------------
-- CUARENTENA DE REGISTROS ERP OMITIDOS
-- Ejecutar manualmente antes de --probar/--confirmar. Esta tabla conserva las
-- filas omitidas con sus datos originales y no se vacía con limpiar_migracion_erp.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `migracion_erp_omitidos` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ejecucion` VARCHAR(80) NOT NULL,
  `entidad` VARCHAR(40) NOT NULL,
  `archivo` VARCHAR(255) NOT NULL,
  `hoja` VARCHAR(64) DEFAULT NULL,
  `fila_origen` INT UNSIGNED DEFAULT NULL,
  `clave_origen` VARCHAR(512) DEFAULT NULL,
  `motivo` VARCHAR(100) NOT NULL,
  `detalle` TEXT NOT NULL,
  `registro_origen` LONGTEXT NOT NULL,
  `fecha_registro` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_migracion_erp_omitidos_ejecucion` (`ejecucion`),
  KEY `idx_migracion_erp_omitidos_origen` (`entidad`, `archivo`(80), `hoja`, `fila_origen`),
  KEY `idx_migracion_erp_omitidos_motivo` (`motivo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Consultar los registros omitidos de una ejecución:
-- SELECT `entidad`, `archivo`, `hoja`, `fila_origen`, `clave_origen`, `motivo`, `detalle`, `registro_origen`, `fecha_registro`
-- FROM `migracion_erp_omitidos`
-- WHERE `ejecucion` = '<id_ejecucion>'
-- ORDER BY `entidad`, `archivo`, `hoja`, `fila_origen`, `id`;

-- ---------------------------------------------------------------------------
-- VACIADO Y REINICIO DE IDs PARA LA CARGA ERP (manual, separado del migrador)
-- Revisar primero con CALL limpiar_migracion_erp(0). Solo después de validar
-- la lista y tener backup, ejecutar CALL limpiar_migracion_erp(1).
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;
DROP PROCEDURE IF EXISTS `limpiar_migracion_erp`;
DELIMITER $$
CREATE PROCEDURE `limpiar_migracion_erp`(IN p_ejecutar TINYINT)
limpieza: BEGIN
  DECLARE v_roots INT DEFAULT 0;
  DECLARE v_added INT DEFAULT 1;
  DECLARE v_pending INT DEFAULT 0;
  DECLARE v_table VARCHAR(64) DEFAULT NULL;
  DECLARE v_auto_increment INT DEFAULT 0;
  DECLARE v_deleted BIGINT DEFAULT 0;
  DECLARE v_logs_deleted BIGINT DEFAULT 0;
  DECLARE v_notifications_deleted BIGINT DEFAULT 0;

  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    SET FOREIGN_KEY_CHECKS = 1;
    DROP TEMPORARY TABLE IF EXISTS `_migracion_erp_limpieza`;
    DROP TEMPORARY TABLE IF EXISTS `_migracion_erp_candidatas`;
    RESIGNAL;
  END;

  SELECT COUNT(DISTINCT `TABLE_NAME`) INTO v_roots
  FROM `INFORMATION_SCHEMA`.`TABLES`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` IN ('sitios', 'proyectos', 'presupuestos', 'tareas');

  IF v_roots <> 4 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Faltan una o más tablas destino ERP: sitios, proyectos, presupuestos, tareas.';
  END IF;

  DROP TEMPORARY TABLE IF EXISTS `_migracion_erp_limpieza`;
  CREATE TEMPORARY TABLE `_migracion_erp_limpieza` (
    `table_name` VARCHAR(64) NOT NULL PRIMARY KEY,
    `procesada` TINYINT NOT NULL DEFAULT 0,
    `filas_eliminadas` BIGINT NOT NULL DEFAULT 0
  ) ENGINE=InnoDB;
  CREATE TEMPORARY TABLE `_migracion_erp_candidatas` (
    `table_name` VARCHAR(64) NOT NULL PRIMARY KEY
  ) ENGINE=InnoDB;

  INSERT IGNORE INTO `_migracion_erp_limpieza` (`table_name`)
  SELECT `TABLE_NAME`
  FROM `INFORMATION_SCHEMA`.`TABLES`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` IN ('sitios', 'proyectos', 'presupuestos', 'tareas');

  -- Tablas legadas relacionadas lógicamente pero sin una FK declarada.
  INSERT IGNORE INTO `_migracion_erp_limpieza` (`table_name`)
  SELECT `TABLE_NAME`
  FROM `INFORMATION_SCHEMA`.`TABLES`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` IN (
      'computos_old', 'presupuestos_old', 'presupuestos_detalle_old',
      'presupuestos_revisiones', 'presupuestos_revisiones_old',
      'listas_corte_revisiones_old', 'ordenes_trabajo_old', 'packing_lists_revisiones_old'
    );

  -- Descubrir en el esquema activo las dependencias FK directas y transitivas.
  SET v_added = 1;
  WHILE v_added > 0 DO
    DELETE FROM `_migracion_erp_candidatas`;
    INSERT IGNORE INTO `_migracion_erp_candidatas` (`table_name`)
    SELECT DISTINCT kcu.`TABLE_NAME`
    FROM `INFORMATION_SCHEMA`.`KEY_COLUMN_USAGE` kcu
    INNER JOIN `_migracion_erp_limpieza` padre
      ON padre.`table_name` = kcu.`REFERENCED_TABLE_NAME`
    WHERE kcu.`TABLE_SCHEMA` = DATABASE()
      AND kcu.`REFERENCED_TABLE_SCHEMA` = DATABASE()
      AND kcu.`REFERENCED_TABLE_NAME` IS NOT NULL;
    INSERT IGNORE INTO `_migracion_erp_limpieza` (`table_name`)
    SELECT `table_name` FROM `_migracion_erp_candidatas`;
    SET v_added = ROW_COUNT();
  END WHILE;

  -- El inventario previo muestra estimación de filas y si la tabla tiene ID autoincremental.
  SELECT limpieza.`table_name`, tablas.`TABLE_ROWS` AS `filas_estimadas`,
         EXISTS (
           SELECT 1 FROM `INFORMATION_SCHEMA`.`COLUMNS` columnas
           WHERE columnas.`TABLE_SCHEMA` = DATABASE()
             AND columnas.`TABLE_NAME` = limpieza.`table_name`
             AND columnas.`EXTRA` LIKE '%auto_increment%'
         ) AS `reiniciara_auto_increment`
  FROM `_migracion_erp_limpieza` limpieza
  LEFT JOIN `INFORMATION_SCHEMA`.`TABLES` tablas
    ON tablas.`TABLE_SCHEMA` = DATABASE()
   AND tablas.`TABLE_NAME` = limpieza.`table_name`
  ORDER BY limpieza.`table_name`;

  -- Referencias lógicas sin FK: se eliminan solo los logs y avisos de módulos
  -- cuyo ID de entidad se va a reutilizar; se conserva el resto del historial.
  IF EXISTS (SELECT 1 FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'logs') THEN
    SELECT 'logs relacionados' AS `grupo`, COUNT(*) AS `filas_estimadas`
    FROM `logs`
    WHERE `modulo` IN (
      'Sitios', 'Proyectos', 'Presupuestos', 'Tareas', 'Cómputos', 'Computos', 'CÃ³mputos',
      'Listas de Corte', 'Lista de Corte', 'Packing List', 'Pedidos', 'Despachos', 'Egresos',
      'Compras', 'Facturas de Venta', 'Facturas de Compra', 'Ordenes de Trabajo', 'Orden de Trabajo',
      'Orden Compra Clientes', 'Ordenes de Compra Clientes', 'Orden de Compra Cliente',
      'Certificado Avance', 'Certificado de Avance', 'Certificados Maestros', 'Certificado Maestro', 'Sucesos', 'Sucesos Proyecto'
    ) OR `link` LIKE 'verSitio.php?id=%'
      OR `link` LIKE 'verProyecto.php?id=%'
      OR `link` LIKE 'verPresupuesto.php?id=%'
      OR `link` LIKE 'verTarea.php?id=%'
      OR `link` LIKE 'verComputo.php?id=%'
      OR `link` LIKE 'verDespacho.php?id=%'
      OR `link` LIKE 'verOrdenCompraCliente.php?id=%'
      OR `link` LIKE 'verFacturaVenta.php?id=%'
      OR `link` LIKE 'imprimirListaCorte.php?id=%'
      OR `link` LIKE 'verPackingList.php?id=%'
      OR `link` LIKE 'verPedidoDirecto.php?id=%'
      OR `link` LIKE 'verPedido.php?id=%'
      OR `link` LIKE 'verCompra.php?id=%'
      OR `link` LIKE 'verOrdenTrabajo.php?id=%'
      OR `link` LIKE 'verCertificadoMaestro.php?id=%'
      OR `link` LIKE 'verCertificadoAvance.php?id=%'
      OR `link` LIKE 'verEgreso.php?id=%';
  END IF;
  IF EXISTS (SELECT 1 FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'notificaciones') THEN
    SELECT 'notificaciones relacionadas (tipos 1-21)' AS `grupo`, COUNT(*) AS `filas_estimadas`
    FROM `notificaciones` WHERE `id_tipo_notificacion` BETWEEN 1 AND 21;
  END IF;

  IF COALESCE(p_ejecutar, 0) <> 1 THEN
    DROP TEMPORARY TABLE `_migracion_erp_limpieza`;
    DROP TEMPORARY TABLE `_migracion_erp_candidatas`;
    LEAVE limpieza;
  END IF;

  -- Se vacía toda la clausura de dependencias; cuentas, cuentas_origen,
  -- usuarios, empresas y catálogos no son descendientes y se conservan.
  SET FOREIGN_KEY_CHECKS = 0;
  SET v_pending = 1;
  WHILE v_pending > 0 DO
    SELECT COUNT(*) INTO v_pending
    FROM `_migracion_erp_limpieza`
    WHERE `procesada` = 0;

    IF v_pending > 0 THEN
      SELECT `table_name` INTO v_table
      FROM `_migracion_erp_limpieza`
      WHERE `procesada` = 0
      ORDER BY `table_name`
      LIMIT 1;

      SET @migracion_erp_sql = CONCAT(
        'DELETE FROM `', REPLACE(v_table, '`', '``'), '`'
      );
      PREPARE migracion_erp_stmt FROM @migracion_erp_sql;
      EXECUTE migracion_erp_stmt;
      SET v_deleted = ROW_COUNT();
      DEALLOCATE PREPARE migracion_erp_stmt;

      UPDATE `_migracion_erp_limpieza`
      SET `procesada` = 1, `filas_eliminadas` = v_deleted
      WHERE `table_name` = v_table;
    END IF;
  END WHILE;

  -- Logs y notificaciones contienen IDs de entidad en texto/campo genérico,
  -- por eso se limpian por módulo/tipo sin vaciar sus tablas completas.
  IF EXISTS (SELECT 1 FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'logs') THEN
    DELETE FROM `logs`
    WHERE `modulo` IN (
      'Sitios', 'Proyectos', 'Presupuestos', 'Tareas', 'Cómputos', 'Computos', 'CÃ³mputos',
      'Listas de Corte', 'Lista de Corte', 'Packing List', 'Pedidos', 'Despachos', 'Egresos',
      'Compras', 'Facturas de Venta', 'Facturas de Compra', 'Ordenes de Trabajo', 'Orden de Trabajo',
      'Orden Compra Clientes', 'Ordenes de Compra Clientes', 'Orden de Compra Cliente',
      'Certificado Avance', 'Certificado de Avance', 'Certificados Maestros', 'Certificado Maestro', 'Sucesos', 'Sucesos Proyecto'
    ) OR `link` LIKE 'verSitio.php?id=%'
      OR `link` LIKE 'verProyecto.php?id=%'
      OR `link` LIKE 'verPresupuesto.php?id=%'
      OR `link` LIKE 'verTarea.php?id=%'
      OR `link` LIKE 'verComputo.php?id=%'
      OR `link` LIKE 'verDespacho.php?id=%'
      OR `link` LIKE 'verOrdenCompraCliente.php?id=%'
      OR `link` LIKE 'verFacturaVenta.php?id=%'
      OR `link` LIKE 'imprimirListaCorte.php?id=%'
      OR `link` LIKE 'verPackingList.php?id=%'
      OR `link` LIKE 'verPedidoDirecto.php?id=%'
      OR `link` LIKE 'verPedido.php?id=%'
      OR `link` LIKE 'verCompra.php?id=%'
      OR `link` LIKE 'verOrdenTrabajo.php?id=%'
      OR `link` LIKE 'verCertificadoMaestro.php?id=%'
      OR `link` LIKE 'verCertificadoAvance.php?id=%'
      OR `link` LIKE 'verEgreso.php?id=%';
    SET v_logs_deleted = ROW_COUNT();
  END IF;
  IF EXISTS (SELECT 1 FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'notificaciones') THEN
    DELETE FROM `notificaciones` WHERE `id_tipo_notificacion` BETWEEN 1 AND 21;
    SET v_notifications_deleted = ROW_COUNT();
  END IF;

  -- DELETE conserva el contador; reiniciar solo tablas con AUTO_INCREMENT.
  UPDATE `_migracion_erp_limpieza` SET `procesada` = 0;
  SET v_pending = 1;
  WHILE v_pending > 0 DO
    SELECT COUNT(*) INTO v_pending
    FROM `_migracion_erp_limpieza`
    WHERE `procesada` = 0;

    IF v_pending > 0 THEN
      SELECT `table_name` INTO v_table
      FROM `_migracion_erp_limpieza`
      WHERE `procesada` = 0
      ORDER BY `table_name`
      LIMIT 1;

      SELECT COUNT(*) INTO v_auto_increment
      FROM `INFORMATION_SCHEMA`.`COLUMNS`
      WHERE `TABLE_SCHEMA` = DATABASE()
        AND `TABLE_NAME` = v_table
        AND `EXTRA` LIKE '%auto_increment%';

      IF v_auto_increment > 0 THEN
        SET @migracion_erp_sql = CONCAT(
          'ALTER TABLE `', REPLACE(v_table, '`', '``'), '` AUTO_INCREMENT = 1'
        );
        PREPARE migracion_erp_stmt FROM @migracion_erp_sql;
        EXECUTE migracion_erp_stmt;
        DEALLOCATE PREPARE migracion_erp_stmt;
      END IF;

      UPDATE `_migracion_erp_limpieza`
      SET `procesada` = 1
      WHERE `table_name` = v_table;
    END IF;
  END WHILE;

  SET FOREIGN_KEY_CHECKS = 1;
  SELECT `table_name`, `filas_eliminadas`, 'vaciada; AUTO_INCREMENT reiniciado si correspondía' AS `resultado`
  FROM `_migracion_erp_limpieza`
  UNION ALL SELECT 'logs relacionados', v_logs_deleted, 'borrados por módulo/enlace'
  UNION ALL SELECT 'notificaciones relacionadas', v_notifications_deleted, 'borradas por tipo 1-21'
  ORDER BY `table_name`;
  DROP TEMPORARY TABLE `_migracion_erp_limpieza`;
  DROP TEMPORARY TABLE `_migracion_erp_candidatas`;
END$$
DELIMITER ;

-- Revisar la lista con CALL limpiar_migracion_erp(0). Luego del backup y
-- aprobación del alcance, ejecutar CALL limpiar_migracion_erp(1).
-- Ejecutar --probar sobre las tablas vacías. Después del ROLLBACK, volver a
-- ejecutar CALL limpiar_migracion_erp(1) antes de confirmar: el ROLLBACK no
-- necesariamente revierte los contadores AUTO_INCREMENT consumidos por la prueba.
-- El proceso es irreversible; si se interrumpe, restaurar el backup antes de migrar.
-- Ejecutar --confirmar en mantenimiento y al terminar limpiar el auxiliar:
-- DROP PROCEDURE IF EXISTS `limpiar_migracion_erp`;

-- Inventario de claves foráneas declaradas en la base seleccionada.
-- Incluye relaciones indirectas que pueden intervenir en la limpieza ERP.
SELECT
  `TABLE_NAME` AS `tabla_dependiente`,
  `COLUMN_NAME` AS `columna_dependiente`,
  `CONSTRAINT_NAME` AS `clave_foranea`,
  `REFERENCED_TABLE_NAME` AS `tabla_referenciada`,
  `REFERENCED_COLUMN_NAME` AS `columna_referenciada`
FROM `INFORMATION_SCHEMA`.`KEY_COLUMN_USAGE`
WHERE `TABLE_SCHEMA` = DATABASE()
  AND `REFERENCED_TABLE_SCHEMA` = DATABASE()
  AND `REFERENCED_TABLE_NAME` IS NOT NULL
ORDER BY `REFERENCED_TABLE_NAME`, `TABLE_NAME`, `CONSTRAINT_NAME`, `ORDINAL_POSITION`;

-- Control posterior de la migración ERP confirmada en gruponh_old.
-- Seleccionar gruponh_old antes de ejecutar estas consultas de solo lectura.
SELECT 'sitios' AS `tabla`, COUNT(*) AS `registros`, MIN(`id`) AS `id_minimo`, MAX(`id`) AS `id_maximo` FROM `sitios`
UNION ALL
SELECT 'presupuestos', COUNT(*), MIN(`id`), MAX(`id`) FROM `presupuestos`
UNION ALL
SELECT 'proyectos', COUNT(*), MIN(`id`), MAX(`id`) FROM `proyectos`
UNION ALL
SELECT 'tareas', COUNT(*), MIN(`id`), MAX(`id`) FROM `tareas`;

SELECT `entidad`, `motivo`, COUNT(*) AS `registros`
FROM `migracion_erp_omitidos`
WHERE `ejecucion` = '23eca4a0e4acbd189cbba84d828c0fb2'
GROUP BY `entidad`, `motivo`
ORDER BY `entidad`, `motivo`;

SELECT `entidad`, `archivo`, `hoja`, `fila_origen`, `clave_origen`, `motivo`, `detalle`
FROM `migracion_erp_omitidos`
WHERE `ejecucion` = '23eca4a0e4acbd189cbba84d828c0fb2'
ORDER BY `entidad`, `archivo`, `hoja`, `fila_origen`;

-- Cuentas de origen sin equivalencia durante la migración ERP.
CREATE TABLE IF NOT EXISTS `migracion_erp_cuentas_pendientes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ejecucion` VARCHAR(80) NOT NULL,
  `entidad` VARCHAR(40) NOT NULL,
  `id_destino` BIGINT UNSIGNED NOT NULL,
  `id_empresa` INT NOT NULL,
  `campo_origen` VARCHAR(64) NOT NULL,
  `id_cuenta_origen` VARCHAR(99) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cuentas_pendientes_registro` (`ejecucion`, `entidad`, `id_destino`),
  KEY `idx_cuentas_pendientes_origen` (`id_empresa`, `id_cuenta_origen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Ajustes manuales de gruponh_old para la carga del 23/12/2026.
-- Seleccionar gruponh_old. Ejecutar primero los dos controles y revisar las cantidades.
-- Se esperan 1325 avisos y 13259 altas antes de corregir, y cero al repetir los controles.
SELECT COUNT(*) AS `avisos_sin_cliente`
FROM `gruponh_old`.`migracion_erp_cuentas_pendientes` AS m
INNER JOIN `gruponh_old`.`presupuestos` AS p ON p.id = m.id_destino AND p.id_empresa = m.id_empresa
WHERE DATABASE() = 'gruponh_old'
  AND m.ejecucion = '55f1d0d93a80cbd1be18a4485c41beb3'
  AND m.entidad = 'presupuestos'
  AND m.campo_origen = 'IdCliente'
  AND m.id_cuenta_origen = '0'
  AND p.id_cuenta IS NULL;

SELECT COUNT(*) AS `altas_adelantadas`,
       MIN(DATE_SUB(fecha_hora_alta, INTERVAL 4 HOUR)) AS `primera_alta_corregida`,
       MAX(DATE_SUB(fecha_hora_alta, INTERVAL 4 HOUR)) AS `ultima_alta_corregida`
FROM `gruponh_old`.`presupuestos`
WHERE DATABASE() = 'gruponh_old'
  AND id BETWEEN 1 AND 13259
  AND fecha_hora_alta BETWEEN '2026-12-23 22:21:56' AND '2026-12-23 22:22:08';

-- Con respaldo, ejecutar desde START TRANSACTION hasta COMMIT solo si coinciden los controles.
START TRANSACTION;

-- Eliminar únicamente los avisos de cotizaciones sin cliente dado de alta.
DELETE m
FROM `gruponh_old`.`migracion_erp_cuentas_pendientes` AS m
INNER JOIN `gruponh_old`.`presupuestos` AS p ON p.id = m.id_destino AND p.id_empresa = m.id_empresa
WHERE DATABASE() = 'gruponh_old'
  AND m.ejecucion = '55f1d0d93a80cbd1be18a4485c41beb3'
  AND m.entidad = 'presupuestos'
  AND m.campo_origen = 'IdCliente'
  AND m.id_cuenta_origen = '0'
  AND p.id_cuenta IS NULL;

-- Corregir solo la hora generada en esta carga. Conservar la fecha original de cotización.
UPDATE `gruponh_old`.`presupuestos`
SET fecha_hora_alta = DATE_SUB(fecha_hora_alta, INTERVAL 4 HOUR)
WHERE DATABASE() = 'gruponh_old'
  AND id BETWEEN 1 AND 13259
  AND fecha_hora_alta BETWEEN '2026-12-23 22:21:56' AND '2026-12-23 22:22:08';

COMMIT;

-- Estado de sitios. Aplicar una vez antes de habilitar las pantallas actualizadas.
-- Los índices únicos de sitios, proyectos y presupuestos ya están instalados en gruponh_old.
ALTER TABLE `gruponh_old`.`sitios`
    ADD COLUMN IF NOT EXISTS `activo` TINYINT(1) NOT NULL DEFAULT 1;

-- Vincular los subsitios migrados con el sitio principal de su empresa en gruponh_old.
-- Aplicar con la versión de eliminarSitio.php que bloquea la baja si hay subsitios.
-- Con el índice único de empresa, sitio y subsitio, cada hijo tiene a lo sumo un padre.
-- Ejecutar este control antes y después. No continuar si faltan padres o hay vínculos incorrectos.
SELECT s.id_empresa,
       COUNT(*) AS subsitios,
       SUM(p.id IS NULL) AS sin_padre,
       SUM(p.id IS NOT NULL AND s.id_sitio_superior IS NULL) AS pendientes,
       SUM(s.id_sitio_superior IS NOT NULL AND NOT (s.id_sitio_superior <=> p.id)) AS incorrectos,
       SUM(p.id IS NOT NULL AND s.id_sitio_superior <=> p.id) AS vinculados
FROM `gruponh_old`.`sitios` AS s
LEFT JOIN `gruponh_old`.`sitios` AS p
    ON p.id_empresa = s.id_empresa
   AND p.nro_sitio = s.nro_sitio
   AND p.nro_subsitio = 0
WHERE DATABASE() = 'gruponh_old'
  AND s.nro_subsitio > 0
GROUP BY s.id_empresa;

-- Seleccionar gruponh_old y ejecutar solo con respaldo. Se conservan los vínculos existentes.
UPDATE `gruponh_old`.`sitios` AS s
INNER JOIN `gruponh_old`.`sitios` AS p
    ON p.id_empresa = s.id_empresa
   AND p.nro_sitio = s.nro_sitio
   AND p.nro_subsitio = 0
SET s.id_sitio_superior = p.id
WHERE DATABASE() = 'gruponh_old'
  AND s.nro_subsitio > 0
  AND s.id_sitio_superior IS NULL;
