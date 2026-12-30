# Simulación de resultado de migración

**Estado:** demostración, no es una migración ejecutada. Los valores de origen ilustran filas reales de los Excel; los IDs de destino autoincrementales se muestran como pendientes porque no se escribió en la base. Las tablas destino y sus dependencias deben vaciarse manualmente con respaldo antes de importar; el migrador no las borra.

## Reglas que explican los IDs

- La hoja **NHC** corresponde a `empresas.id = 1`; **NHNET**, a `empresas.id = 2`.
- Los IDs de origen se interpretan dentro de su Excel y hoja. Por eso `IdTipoTarea = 1` no significa lo mismo en NHC y NHNET.
- Las claves primarias nuevas (`id`) las genera la base. Las equivalencias usan el ID de origen, la entidad y la empresa/hoja.
- Las referencias a cuentas actuales se traducen con `cuentas_origen`, usando `id_empresa` y `id_cuenta_antiguo` o `datos_originales.IdCuenta` para obtener `id_cuenta`. Si no hay equivalencia, la relación queda `NULL`, el registro se conserva y se registra un aviso; las equivalencias ambiguas bloquean. `IdClienteHistorico` se conserva como valor histórico y no se traduce.
- Las continuaciones de texto se agregan al registro ancla; no se convierten en registros nuevos.

## Muestras por Excel

### `Cotizaciones.xlsx` → `presupuestos`

**Origen:** NHC, filas 219–221. Una cotización ocupa tres filas físicas porque la descripción continúa en E.

| Campo de origen | Valor recibido / tratamiento |
|---|---|
| Numero / Revision | `315 / 0` |
| Fecha | `2001-09-03 00:00:00`; guardar solo la fecha |
| Referencia | `Torre 54 m` |
| Descripción | Concatenar la fila ancla y las dos continuaciones de E, en ese orden |
| Adjudicado | `True` → verdadero |
| Observaciones | `NULL` |
| IdCliente | `NULL` → `id_cuenta = NULL` |
| IdMoneda | `1` → `monedas.id = 2` (pesos), `2` → `monedas.id = 1` (USD) |
| Emisor | Conservar el texto original; buscar usuario por nombre y usar `Desconocido` si no hay coincidencia única. Si no existe, se crea inactivo dentro de la transacción |
| id_empresa | `1`, derivado de la hoja NHC |
| id | No se toma del Excel; lo genera la base |

En la versión 2, `IdCliente = 0` indica una cotización sin cuenta. Se guarda `id_cuenta = NULL`, se conserva el texto de `Cliente` en `cliente_origen` y se omite la advertencia de cuenta pendiente. La hora de alta se genera en la zona horaria de Buenos Aires.

La misma fila física no se duplica: las filas 220–221 solo aportan fragmentos a la descripción de la fila 219. No se crea detalle ni relación con proyectos.

### `Sitios.xlsx` → `sitios`

**Origen:** NHC, filas 6–7. La observación aparece en dos celdas físicas; se concatena en orden.

| Campo de origen | Valor recibido / tratamiento |
|---|---|
| IdSitio / SubSitio | `100 / 4` → clave de origen `(NHC, 100, 4)` |
| IdCliente | `3000125` → guardar tal cual en `id_cuenta_duenio`, sin validarlo |
| IdClienteHistorico | `NULL` → guardar `NULL` en el campo histórico |
| IdPais / IdProvincia / IdLocalidad | `12 / 30 / 12907` → usar los IDs actuales, según la equivalencia confirmada |
| TipoEstructura / TipoMontaje | `NULL` en esta muestra |
| PesoEstructura | `NULL` en esta muestra; si trae valor, pasa directamente a `peso_estructura` |
| Observaciones | Unir el texto de las filas 6 y 7 |
| id_empresa | `1`, por hoja NHC |
| id_sitio_superior | `NULL`, según la decisión actual |
| id | Autoincremental; no es `IdSitio` |

### `Trabajos.xlsx` → `proyectos`

**Origen:** NHC, filas 1998–2001. La clave `Sitio/SubSitio/NumeroDeTrabajo = 443/0/1` aparece en la fila ancla; las continuaciones de `DatosDeEntrada` se unen a ese proyecto.

| Campo de origen | Valor recibido / tratamiento |
|---|---|
| Sitio / SubSitio / NumeroDeTrabajo | `443 / 0 / 1` → resolver sitio y guardar `nro = 1` |
| IdTipoTrabajo | `2`; en la hoja NHC significa **Ingenieria** → `tipos_proyecto.id = 2` por equivalencia de nombre |
| IdEstadoOperativoTrabajo | `4`; **Terminado** → `estados_proyecto.id = 4` |
| IdCliente / IdGerente | `3000211 / 4000049` → guardar recibidos, sin consulta de existencia |
| Usuario / id_usuario | `NULL` en esta muestra; `usuario_origen = NULL` e `id_usuario = NULL` |
| DatosDeEntrada | Unir las partes de la fila ancla y continuaciones, en orden |
| DatosAdicionales / DatosAdicionales2 | Ambos llegan como `NULL` en esta muestra; `observaciones` queda vacía (`''`) porque el destino la requiere |
| Facturado | `False` → falso; el destino se prepara como booleano |
| IdClienteHistorico | `3000002` → conservar como historial |
| Directorio | Conservar en el campo histórico |
| id_linea_negocio | Usar la línea `Indefinida` del catálogo |
| anulado | `0`; tags vacíos según el Word |
| id | Autoincremental; el número de trabajo no se usa como PK |

El Excel no trae una columna literal `Observaciones`; el texto destino se forma con `DatosAdicionales` y `DatosAdicionales2`.

### `Tareas de Trabajos.xlsx` → `tareas`

**Origen:** NHC, fila 2.

| Campo de origen | Valor recibido / tratamiento |
|---|---|
| IdTareaDeTrabajo | `379074` → guardar como `id_tarea_origen`, junto con empresa de origen `1` |
| Sitio / SubSitio / NumeroDeTrabajo | `142 / 0 / 5` → buscar proyecto por esa clave y NHC |
| Tarea | `18` → guardar como `tarea_origen`; no usar como `estructura` |
| IdTipoTarea | `4`; en NHC significa **Fabricación** → `tipos_tarea.id = 13` por equivalencia de nombre |
| IdRecurso / IdCoordinador | `4000069 / 4000070` → copiar IDs recibidos sin validarlos |
| Observaciones y fechas operativas | Pasan a sus campos correspondientes |
| FechaPresentado / FechaAprobado / Aprobado | Omitidos |
| estructura | Cadena vacía |
| id_sector | ID del sector `Desconocido`, obtenido de la base |
| anulado | `0` |
| id | Autoincremental; no se usa `IdTareaDeTrabajo` como PK |

### Archivos de catálogos

| Excel / hoja | Ejemplo de equivalencia | Motivo |
|---|---|---|
| `Tipos de Tarea.xlsx` / NHC | ID viejo `1`, Relevamiento/Inspeccion → `tipos_tarea.id = 10` | El nombre coincide; el ID viejo NHC 1 no se copia como destino |
| `Tipos de Tarea.xlsx` / NHNET | ID viejo `1`, Ejec. Lista Corte → `tipos_tarea.id = 1` | Mismo ID viejo, significado distinto por hoja |
| `TipoTrabajo.xlsx` / NHC | ID viejo `2`, Ingenieria → `tipos_proyecto.id = 2` | Equivalencia por nombre del catálogo |
| `EstadoOperativoTrabajo.xlsx` / NHC-NHNET | ID viejo `1`, En curso → `estados_proyecto.id = 2` | El catálogo tiene una sola hoja compartida; el nombre determina el ID destino |
| `TipoEstructura.xlsx` / NHC | IDs 1–6 pasan según lo acordado; 7/8/9 → FSC/MPL/RMNH | Los tres registros nuevos conservan los IDs indicados; no traducir los seis anteriores automáticamente |
| `TipoMontaje.xlsx` / NHC | Chapa/Ángulo usan tipos existentes; Caño/Macizo se agregan si faltan | El ID destino se obtiene del catálogo, no se presupone igual al antiguo |

`Cuentas.xlsx` no se importa. Este reporte no muestra contraseñas, CUIT, CBU, domicilios ni nombres personales innecesarios.

## Resumen simulado

- Registros mostrados: 4; todos son ejemplos de trazabilidad, no confirmaciones de inserción.
- IDs destino autoincrementales: pendientes de ejecución.
- Claves de cuentas actuales: se resuelven mediante `cuentas_origen` por empresa e ID antiguo, incluyendo el ID dentro de `datos_originales.IdCuenta`; una equivalencia faltante deja la relación `NULL` con aviso, una equivalencia ambigua es bloqueante y los `NULL` de origen se conservan. Los IDs de `IdClienteHistorico` se guardan como referencia histórica sin traducir.
- Log final: solo incidencias, claves de origen y cantidades de `NULL`; no una copia completa de todos los registros.
- Base de datos modificada: **no**.
