-- LIMPIEZA DE SITIOS, PROYECTOS, PRESUPUESTOS, TAREAS Y DEPENDENCIAS
-- Alcance: esas cuatro tablas y las tablas que las referencian directa o
-- indirectamente mediante claves foraneas en la copia de referencia:
-- migraciones-cambio-sistema/logs/copia_f8ef252_20261218.sql.
-- Antes de ejecutar, comparar este alcance con el esquema actual de gruponh.
-- No incluye tablas relacionadas solo de forma logica, logs ni notificaciones.
-- Conserva cuentas, cuentas_origen y las asociaciones de tipos de cuenta.
-- Incluye compras, facturas de venta, comprobantes ARCA y polizas completos.
-- Los archivos fisicos de adjuntos no se eliminan con estas consultas.
-- Requiere respaldo y mantenimiento. DELETE y ALTER no se pueden deshacer
-- conjuntamente con ROLLBACK. Si hay un error, detenerse y restaurar el respaldo.
-- No ejecutar despues de cargar los datos ERP que se deseen conservar.
-- Ejecutar el bloque completo en una misma sesion.

USE `gruponh`;

SET @previa_erp_foreign_key_checks = @@SESSION.FOREIGN_KEY_CHECKS;
SET SESSION FOREIGN_KEY_CHECKS = 0;

-- Vaciar las tablas de destino y sus dependencias por clave foranea.
DELETE FROM `adjuntos_proyecto`;
DELETE FROM `adjuntos_sitio`;
DELETE FROM `bultos`;
DELETE FROM `bultos_detalle`;
DELETE FROM `certificados_ajustes`;
DELETE FROM `certificados_anticipos`;
DELETE FROM `certificados_avances_cabecera`;
DELETE FROM `certificados_avances_detalle`;
DELETE FROM `certificados_maestros`;
DELETE FROM `certificados_maestros_detalles`;
DELETE FROM `certificados_maestros_lotes_occ_detalle`;
DELETE FROM `coladas`;
DELETE FROM `compras`;
DELETE FROM `compras_detalle`;
DELETE FROM `compras_pagos`;
DELETE FROM `compras_revisiones`;
DELETE FROM `compras_sucesos`;
DELETE FROM `comprobantes_arca`;
DELETE FROM `comprobantes_arca_asociados`;
DELETE FROM `comprobantes_arca_iva`;
DELETE FROM `comprobantes_arca_tributos`;
DELETE FROM `computos`;
DELETE FROM `computos_detalle`;
DELETE FROM `consumos`;
DELETE FROM `consumos_detalle`;
DELETE FROM `despachos`;
DELETE FROM `despachos_occ`;
DELETE FROM `egresos`;
DELETE FROM `estados_tareas`;
DELETE FROM `facturas_compra_detalle_x_compras_detalle`;
DELETE FROM `facturas_compra_x_compras`;
DELETE FROM `facturas_venta`;
DELETE FROM `facturas_venta_condiciones_pago`;
DELETE FROM `facturas_venta_detalle`;
DELETE FROM `facturas_venta_detalle_x_certificados_avance`;
DELETE FROM `facturas_venta_otros`;
DELETE FROM `facturas_venta_retenciones`;
DELETE FROM `ingresos_detalle`;
DELETE FROM `lista_corte_posiciones`;
DELETE FROM `lista_corte_procesos`;
DELETE FROM `listas_corte`;
DELETE FROM `listas_corte_conjuntos`;
DELETE FROM `listas_corte_old2`;
DELETE FROM `listas_corte_revisiones_old2`;
DELETE FROM `occ`;
DELETE FROM `occ_detalles`;
DELETE FROM `occ_tipos_cobertura`;
DELETE FROM `ordenes_trabajo`;
DELETE FROM `ordenes_trabajo_detalle`;
DELETE FROM `ordenes_trabajo_detalle_log`;
DELETE FROM `ordenes_trabajo_revisiones`;
DELETE FROM `packing_lists`;
DELETE FROM `packing_lists_componentes`;
DELETE FROM `packing_lists_revisiones`;
DELETE FROM `packing_lists_secciones`;
DELETE FROM `pedidos`;
DELETE FROM `pedidos_detalle`;
DELETE FROM `polizas`;
DELETE FROM `presupuestos`;
DELETE FROM `presupuestos_detalle`;
DELETE FROM `proyectos`;
DELETE FROM `proyectos_presupuestos`;
DELETE FROM `sitios`;
DELETE FROM `sucesos`;
DELETE FROM `sucesos_proyecto`;
DELETE FROM `tareas`;

-- Reiniciar los contadores de las tablas vaciadas que usan AUTO_INCREMENT.
ALTER TABLE `adjuntos_proyecto` AUTO_INCREMENT = 1;
ALTER TABLE `adjuntos_sitio` AUTO_INCREMENT = 1;
ALTER TABLE `bultos` AUTO_INCREMENT = 1;
ALTER TABLE `bultos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_ajustes` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_anticipos` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_avances_cabecera` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_avances_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_maestros` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_maestros_detalles` AUTO_INCREMENT = 1;
ALTER TABLE `certificados_maestros_lotes_occ_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `coladas` AUTO_INCREMENT = 1;
ALTER TABLE `compras` AUTO_INCREMENT = 1;
ALTER TABLE `compras_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `compras_pagos` AUTO_INCREMENT = 1;
ALTER TABLE `compras_revisiones` AUTO_INCREMENT = 1;
ALTER TABLE `compras_sucesos` AUTO_INCREMENT = 1;
ALTER TABLE `comprobantes_arca` AUTO_INCREMENT = 1;
ALTER TABLE `comprobantes_arca_asociados` AUTO_INCREMENT = 1;
ALTER TABLE `comprobantes_arca_iva` AUTO_INCREMENT = 1;
ALTER TABLE `comprobantes_arca_tributos` AUTO_INCREMENT = 1;
ALTER TABLE `computos` AUTO_INCREMENT = 1;
ALTER TABLE `computos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `consumos` AUTO_INCREMENT = 1;
ALTER TABLE `consumos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `despachos` AUTO_INCREMENT = 1;
ALTER TABLE `despachos_occ` AUTO_INCREMENT = 1;
ALTER TABLE `egresos` AUTO_INCREMENT = 1;
ALTER TABLE `estados_tareas` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_compra_detalle_x_compras_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_compra_x_compras` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_venta` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_venta_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_venta_detalle_x_certificados_avance` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_venta_otros` AUTO_INCREMENT = 1;
ALTER TABLE `facturas_venta_retenciones` AUTO_INCREMENT = 1;
ALTER TABLE `ingresos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `lista_corte_posiciones` AUTO_INCREMENT = 1;
ALTER TABLE `lista_corte_procesos` AUTO_INCREMENT = 1;
ALTER TABLE `listas_corte` AUTO_INCREMENT = 1;
ALTER TABLE `listas_corte_conjuntos` AUTO_INCREMENT = 1;
ALTER TABLE `listas_corte_old2` AUTO_INCREMENT = 1;
ALTER TABLE `listas_corte_revisiones_old2` AUTO_INCREMENT = 1;
ALTER TABLE `occ` AUTO_INCREMENT = 1;
ALTER TABLE `occ_detalles` AUTO_INCREMENT = 1;
ALTER TABLE `occ_tipos_cobertura` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_detalle_log` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_revisiones` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_componentes` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_revisiones` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_secciones` AUTO_INCREMENT = 1;
ALTER TABLE `pedidos` AUTO_INCREMENT = 1;
ALTER TABLE `pedidos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `polizas` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `proyectos` AUTO_INCREMENT = 1;
ALTER TABLE `proyectos_presupuestos` AUTO_INCREMENT = 1;
ALTER TABLE `sitios` AUTO_INCREMENT = 1;
ALTER TABLE `sucesos` AUTO_INCREMENT = 1;
ALTER TABLE `sucesos_proyecto` AUTO_INCREMENT = 1;
ALTER TABLE `tareas` AUTO_INCREMENT = 1;

SET SESSION FOREIGN_KEY_CHECKS = @previa_erp_foreign_key_checks;
