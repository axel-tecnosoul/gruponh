-- LIMPIEZA PREVIA A LA MIGRACION ERP: SITIOS, PRESUPUESTOS, PROYECTOS Y TAREAS
-- Preparado a partir del procedimiento limpiar_migracion_erp y del esquema
-- migraciones-cambio-sistema/logs/copia_f8ef252_20261218.sql.
-- Antes de ejecutar: contrastar tablas y relaciones con la base gruponh actual.
-- La lista puede no incluir relaciones logicas o cambios posteriores a esa copia.
-- Requiere respaldo y mantenimiento. El borrado y los ALTER no son reversibles
-- mediante ROLLBACK. Si hay un error, detenerse y restaurar el respaldo.
-- No ejecutar despues de cargar los datos ERP que se deseen conservar.
-- Se conservan cuentas, cuentas_origen, usuarios, empresas y catalogos.
-- Se eliminan tablas relacionadas completas, incluidas compras, facturas de
-- venta, comprobantes ARCA, polizas, adjuntos e historial de produccion.
-- Los archivos fisicos de adjuntos no se eliminan con estas consultas.
-- Usar la base gruponh y ejecutar el bloque completo en una misma sesion.

USE `gruponh`;

-- Conservar el valor de sesion y suspender verificaciones durante la limpieza.
SET @previa_migracion_foreign_key_checks = @@SESSION.FOREIGN_KEY_CHECKS;
SET SESSION FOREIGN_KEY_CHECKS = 0;

-- Vaciar tablas ERP y dependencias identificadas en el esquema de referencia.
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
DELETE FROM `computos_old`;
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
DELETE FROM `listas_corte_revisiones_old`;
DELETE FROM `listas_corte_revisiones_old2`;
DELETE FROM `occ`;
DELETE FROM `occ_detalles`;
DELETE FROM `occ_tipos_cobertura`;
DELETE FROM `ordenes_trabajo`;
DELETE FROM `ordenes_trabajo_detalle`;
DELETE FROM `ordenes_trabajo_detalle_log`;
DELETE FROM `ordenes_trabajo_old`;
DELETE FROM `ordenes_trabajo_revisiones`;
DELETE FROM `packing_lists`;
DELETE FROM `packing_lists_componentes`;
DELETE FROM `packing_lists_revisiones`;
DELETE FROM `packing_lists_revisiones_old`;
DELETE FROM `packing_lists_secciones`;
DELETE FROM `pedidos`;
DELETE FROM `pedidos_detalle`;
DELETE FROM `polizas`;
DELETE FROM `presupuestos`;
DELETE FROM `presupuestos_detalle`;
DELETE FROM `presupuestos_detalle_old`;
DELETE FROM `presupuestos_old`;
DELETE FROM `presupuestos_revisiones`;
DELETE FROM `presupuestos_revisiones_old`;
DELETE FROM `proyectos`;
DELETE FROM `proyectos_presupuestos`;
DELETE FROM `sitios`;
DELETE FROM `sucesos`;
DELETE FROM `sucesos_proyecto`;
DELETE FROM `tareas`;

-- Limpiar referencias logicas por modulo, enlace y tipo de notificacion.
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
DELETE FROM `notificaciones` WHERE `id_tipo_notificacion` BETWEEN 1 AND 21;

-- Reiniciar los contadores de las tablas vaciadas que tienen AUTO_INCREMENT.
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
ALTER TABLE `computos_old` AUTO_INCREMENT = 1;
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
ALTER TABLE `listas_corte_revisiones_old` AUTO_INCREMENT = 1;
ALTER TABLE `listas_corte_revisiones_old2` AUTO_INCREMENT = 1;
ALTER TABLE `occ` AUTO_INCREMENT = 1;
ALTER TABLE `occ_detalles` AUTO_INCREMENT = 1;
ALTER TABLE `occ_tipos_cobertura` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_detalle_log` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_old` AUTO_INCREMENT = 1;
ALTER TABLE `ordenes_trabajo_revisiones` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_componentes` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_revisiones` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_revisiones_old` AUTO_INCREMENT = 1;
ALTER TABLE `packing_lists_secciones` AUTO_INCREMENT = 1;
ALTER TABLE `pedidos` AUTO_INCREMENT = 1;
ALTER TABLE `pedidos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `polizas` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos_detalle` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos_detalle_old` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos_old` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos_revisiones` AUTO_INCREMENT = 1;
ALTER TABLE `presupuestos_revisiones_old` AUTO_INCREMENT = 1;
ALTER TABLE `proyectos` AUTO_INCREMENT = 1;
ALTER TABLE `proyectos_presupuestos` AUTO_INCREMENT = 1;
ALTER TABLE `sitios` AUTO_INCREMENT = 1;
ALTER TABLE `sucesos` AUTO_INCREMENT = 1;
ALTER TABLE `sucesos_proyecto` AUTO_INCREMENT = 1;
ALTER TABLE `tareas` AUTO_INCREMENT = 1;

-- Restablecer el valor original en esta sesion.
SET SESSION FOREIGN_KEY_CHECKS = @previa_migracion_foreign_key_checks;
