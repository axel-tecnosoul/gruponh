# Emisión de facturas de venta por ARCA

La emisión se ejecuta al elegir **Emitir y guardar definitivo** en una factura de venta. Los borradores siguen siendo locales. El número correlativo lo consulta ARCA y se guarda localmente antes de enviar la solicitud.

Para verificar la actualización, seguir el [manual de pruebas](#manual-de-pruebas) y registrar los resultados. El [listado de pendientes](#pendientes-y-decisiones-conservadas) distingue las funciones que todavía no se pueden dar por terminadas.

## Facturas de exportación E

Los códigos 19/20/21 usan WSFEXV1 (`wsfex` en WSAA). El certificado configurado se reutiliza, pero el servicio de facturación electrónica de exportación debe estar delegado, aceptado y asociado al computador fiscal para el CUIT emisor. El punto de venta debe corresponder a Comprobantes de Exportación - Web Services; las asociaciones locales no acreditan por sí solas esa habilitación.

Antes de guardar una factura E, ejecutar únicamente el bloque «Factura E» al final de `consultas.sql`, que agrega `facturas_venta.datos_exportacion`. El sistema conserva esos datos en el borrador y en el snapshot fiscal. No se ejecutan migraciones automáticamente.

Al elegir factura E se cargan automáticamente los países, unidades e Incoterms. Se reutilizan durante 24 horas en la sesión, separados por empresa y ambiente; el botón de actualización fuerza una nueva consulta a ARCA. Completar tipo de exportación, país e identificación del comprador (ID tributario extranjero y/o CUIT del país, al menos uno). Para clientes con país extranjero conocido, se precarga la identificación fiscal desde `cuentas.cuit`, conservando lo escrito manualmente o recuperado de un envío anterior; al cambiar el cliente se actualiza su identificación. La ficha de cuentas conserva el mismo campo, rotulado «CUIT / CUIL / Identificación fiscal».

Elegir la unidad para facturar en cada ítem; se conserva en `facturas_venta_detalle.unidad_medida_exportacion`, independientemente de la unidad interna y sin convertir cantidades automáticamente. Ejecutar el bloque «Factura E: unidad de medida de exportación por ítem» de `consultas.sql` antes de guardar estos detalles. Los comprobantes anteriores conservan como respaldo la unidad general de su snapshot. Para bienes, indicar Incoterm y marcar si existen permisos de embarque; si existen, detallar sus números y destinos. Servicios y otros requieren fecha de pago. La representación PDF se genera en español.

Los permisos se muestran únicamente para bienes, y sus números y destinos solo al seleccionar que existen. El detalle del Incoterm se muestra al elegir un Incoterm; es opcional. Incoterm y fecha de pago siguen disponibles como opcionales en los casos donde WSFEX no los exige. Las reglas se comparten entre la validación PHP y el formulario. Los controles ocultos no se envían y los borradores permiten datos de exportación incompletos.

La forma de pago WSFEX es obligatoria y admite hasta 50 caracteres. Se sugiere desde las condiciones de venta cuando entran completas; puede editarse un resumen y las condiciones internas completas se conservan en el snapshot y en las observaciones comerciales enviadas a WSFEX. La consulta de catálogos informa sus estados de carga, éxito y error. Si WSAA no autoriza al computador, el mensaje orienta a WSASS en homologación o a la delegación y asociación del certificado en producción.

El envío conserva el número y el Id de solicitud WSFEX antes de autorizar. Los Id se asignan con un bloqueo compartido por CUIT y ambiente, tomando el mayor entre el historial local y FEXGetLast_ID. La conciliación compara cabecera e ítems de FEXGetCMP. En ambos ambientes, la recuperación conserva el contenido fiscal. Si debe renumerar o el Id de solicitud ya fue utilizado, obtiene un nuevo Id antes del envío.

Las facturas y notas E no calculan IVA ni admiten percepciones locales. Las notas E parten de una factura E autorizada, conservan sus datos de exportación y comprador, y envían el comprobante asociado. Omiten fecha de pago e indicador de existencia de permisos, exclusivos de la factura; los permisos de bienes pueden heredarse. Antes de reservar un número, se comprueban con FEXCheck_Permiso los permisos informados. Los WSDL oficiales se distribuyen en `wsdl/wsfexv1*.wsdl`. Producción siempre conserva el CUIT real del emisor, aunque APP_ENV sea development.

La comunicación ARCA está deshabilitada por defecto. Para guardar facturas definitivas sin validación ni envío remoto, no configure `FACTURACION_ARCA_HABILITADA` (o asígnele `0`). Para habilitar la validación y emisión, establezca `FACTURACION_ARCA_HABILITADA=1` en la configuración de entorno de PHP/Apache. Los endpoints de emisión y conciliación también verifican esta variable.

## Instalación

1. Respaldar la base de datos y ejecutar una sola vez [`facturacion_arca.sql`](./facturacion_arca.sql). La migración agrega los datos fiscales, el historial de emisión y las tablas de IVA, tributos y comprobantes asociados.
2. Ejecutar `composer install` para instalar el generador local de QR.
3. Habilitar `soap` y `openssl` en el PHP usado por Apache. La extensión SOAP también debe estar disponible en cualquier proceso de emisión en consola.
4. Cargar los datos fiscales de las empresas en `empresas` y las condiciones de IVA en `cuentas`. Los campos fiscales de `empresas` se agregan con las consultas de configuración existentes en [`consultas.sql`](./consultas.sql).
5. Configurar certificados fuera del repositorio para cada ambiente. El certificado personal puede representar empresas que hayan delegado y asociado el servicio al computador. El certificado y su clave privada deben estar en el mismo directorio, y ese directorio debe permitir la copia de los WSDL del SDK.
6. Ejecutar la corrección 24 de [`consultas.sql`](./consultas.sql) para agregar puntos de venta, catálogo de comprobantes, asociaciones por punto de venta y padrones provinciales.
7. Ejecutar la corrección 33 de [`consultas.sql`](./consultas.sql) para agregar datos FCE y plazos configurables.

En `env.php` —archivo local ignorado por Git— se devuelve la configuración local como un array. `config.php` la conserva por petición y `obtenerVariableEntorno()` la reutiliza; si una opción no está en ese array, se toma del entorno del servidor. No usar `putenv()` para configurar cada petición de Apache: las peticiones simultáneas pueden interferir entre sí.

```php
return [
    'APP_ENV' => 'development',
    'FACTURACION_ARCA_HABILITADA' => '1',
    'ARCA_HOMOLOGACION' => '1',
    'ARCA_CERT_HOMOLOGACION' => 'C:\\seguridad\\arca\\certificado.crt',
    'ARCA_KEY_HOMOLOGACION' => 'C:\\seguridad\\arca\\clave.key',
    'ARCA_CUIT_REPRESENTADO_PADRON' => 'CUIT_AUTORIZADO_AL_PADRON',
];
```

Las rutas de producción se configuran con `ARCA_CERT_PRODUCCION` y `ARCA_KEY_PRODUCCION`. Si `ARCA_HOMOLOGACION` no está definida, se usa homologación. Para producción se requieren certificados y autorización de producción y se configura `ARCA_HOMOLOGACION=0`; no cambiarlo para probar.

`ARCA_CUIT_REPRESENTADO_PADRON` identifica al CUIT autorizado a consultar `ws_sr_constancia_inscripcion`. La sincronización de actividades de Empresas y `testingAfip.php` reutilizan esa representación para consultar el CUIT seleccionado. Deben distribuirse los WSDL oficiales incluidos en `wsdl/`. La facturación sigue representando al CUIT de la empresa emisora.

La actividad de una factura es opcional: se guarda `NULL` y se omite `Actividades` de la solicitud WSFE cuando no se selecciona. Si se informa una actividad, se valida que esté configurada para la empresa; las actividades de prueba siguen bloqueadas al emitir. La vista previa y las notas relacionadas admiten facturas sin actividad.

## Flujo y formato

- Se usa el SDK y el PDF de referencia de `Facturador` incluidos en la carpeta de documentación.
- Se congelan los datos del emisor, receptor y los renglones al iniciar la emisión. La reimpresión lee únicamente esa copia y los datos de autorización ARCA.
- La referencia del proyecto se muestra antes de la tabla cuando existe; el N.C.M. fijo `73.08.20.00` se conserva en cada renglón y en el PDF, pero no se envía como campo WSFE porque el servicio usado no define ese dato en la solicitud.
- Para las facturas en dólares, el PDF muestra el total convertido a pesos con la cotización guardada en la factura y ubica esa conversión dentro del panel de resumen impositivo. El resumen conserva una posición fija en la parte inferior, independientemente de la cantidad de renglones.
- El período del servicio se solicita para conceptos de servicios o mixtos. El vencimiento de pago también se informa para las Facturas de Crédito Electrónicas MiPyME de productos; para estas últimas puede proponerse según los días configurados en la condición de venta.
- Los importes de los renglones se consideran netos. Las alícuotas de los conceptos contables se agrupan antes de redondear; se soportan 2,5%, 5%, 10,5%, 21% y 27%. En facturas A/B se bloquea una tasa 0% hasta que exista un mapeo que la distinga de importes exentos o no gravados.
- Se soportan facturas A, B, C y E en pesos (PES) y dólares (DOL). En moneda local no se solicita cotización y se guarda/informa 1; para dólares sí se requiere la cotización. Para C no se discrimina IVA. La letra se valida contra las condiciones fiscales del emisor y del receptor; A admite responsables inscriptos y monotributistas. La condición de exento del comprador no elimina el IVA de una operación gravada.
- El PDF sigue la estructura visual de las facturas de referencia, incorpora CAE, QR ARCA y una marca de agua en homologación. La letra queda libre de los separadores del encabezado; la cantidad y los importes usan dos decimales y la moneda se indica en los títulos de columna, no junto a cada cifra. El resumen y las leyendas fiscales ocupan zonas fijas inferiores; los renglones se compactan y, si no alcanzara el espacio, continúan en hojas adicionales. Solo se ofrece para comprobantes autorizados.
- Un corte de conexión después del envío deja el intento incierto. La acción «Consultar y recuperar» verifica ese número. Recupera el CAE si identifica al titular, resuelve un número ocupado o solicita una decisión si hay varias facturas compatibles.

## Alcance fiscal actual

El flujo emite facturas comunes A/B/C, E, A con leyenda de retención (51) y Facturas de Crédito Electrónicas MiPyME A/B/C (201/206/211), junto con las notas de crédito y débito de esas familias. Para FCE se envían el vencimiento y los opcionales ARCA 2101 (CBU), 2102 (alias) y 27 (SCA/ADC). Sus notas se asocian a una sola factura FCE y envían únicamente el opcional 22 de ajuste/anulación; no heredan CBU, alias ni modalidad de transferencia. La anulación de una factura rechazada por el comprador requiere nota de crédito. La elegibilidad automática del régimen FCE sigue pendiente de definición.

La importación de Bejerman conserva clase de impuesto, tipo de régimen, cómputo de ventas y habilitación. Lee las columnas por su nombre; res_Monto es la columna K y res_MontoMin no se usa como monto. Los datos maestros, incluidos descripción, porcentaje y monto, se actualizan desde el Excel; la pantalla de configuración solo permite guardar el tratamiento local para ARCA. Al usar un régimen sin equivalencia, la factura solicita su tipo de tributo ARCA y propone una opción cuando puede identificarse. Se guarda junto con la factura o percepción, en la misma transacción; las próximas facturas la reutilizan sin volver a pedirla. La reimportación conserva el tratamiento confirmado; si cambia clase/tipo/cómputo exige revisarlo.

Las percepciones de venta configuradas se conservan en el snapshot y en la tabla existente comprobantes_arca_tributos; se incluyen en ImpTrib, Tributos, el total fiscal y el PDF. Se valida el catálogo vigente antes de reservar número. La base, alícuota e importe se informan desde la operación; guardar una factura no modifica la tasa maestra importada. Los regímenes no clasificados, deshabilitados, con importe negativo, de retención o cómputo a favor del contribuyente no se envían como tributos de factura. Exportación E mantiene excluidas las percepciones locales.

Queda pendiente definir los ajustes de percepciones en las notas: por ahora se bloquea crear una nota fiscal de una factura que tenga esos tributos, para no omitir su tratamiento. También sigue pendiente distinguir importes exentos o no gravados de gravado al 0%; esos renglones A/B se bloquean.

La pantalla de venta consulta WSFECRED por CUIT receptor y fecha de emisión después de seleccionar un punto de venta que tenga habilitada alguna FCE. Muestra junto al cliente si el receptor está obligado o no; cuando lo está, la ayuda emergente indica el umbral. La respuesta se conserva en memoria durante la edición y se compara con el total en pesos, incluido el ítem en carga. Al alcanzar el umbral se selecciona la FCE de la misma letra si está habilitada para el punto de venta, sin impedir una elección posterior del usuario. Al reabrir un borrador se respeta el tipo guardado; un cambio posterior de empresa, cliente, fecha o punto permite generar una nueva sugerencia. Esa respuesta no determina por sí sola si la operación está alcanzada. Ante fallos de la consulta se puede guardar temporal o definitivamente. El servicio wsfecred requiere su propia autorización WSAA y su habilitación para el certificado. Las facturas en moneda extranjera requieren revisar el monto manualmente. El parámetro 12 no reemplaza la consulta ni determina por sí solo la obligación.

Si al modificar un ítem el total queda por debajo del umbral, un aviso informa el importe y el cambio a factura común. Se recupera el tipo común anterior o, si no se conoce, se usa el único tipo compatible disponible; si no puede identificarse, se pide revisar el punto de venta. Se respeta una elección manual posterior del usuario.

Aplicar manualmente los bloques nuevos al final de `consultas.sql`: documento ARCA de cuentas, concepto y fechas del borrador, modalidad A de empresas y ampliación de los catálogos existentes. No se crean tablas nuevas para estas ampliaciones. El tipo de documento reutiliza el número de identificación de la cuenta. El formulario verifica automáticamente datos del emisor y acceso al punto/tipo seleccionado; esta consulta no reserva ni emite comprobantes. Los borradores permanecen disponibles si faltan datos fiscales o autorización remota.

Las rutas de modificación comparten permiso, token de formulario, validación del estado y recálculo de totales. Ninguna factura con intentos ARCA puede modificarse por las rutas antiguas. El PDF incluye las leyendas A y monotributo y la transparencia fiscal para consumidor final. Se eliminó la declaración automática sobre no haber exportado: solo se imprime una declaración explícitamente guardada.

Los catálogos y certificados deben validarse con ARCA para cada CUIT y punto de venta. Homologación es el valor seguro por defecto; habilitar producción requiere completar previamente esas verificaciones.

## Configuración por empresa

Desde **Empresas**, seleccione una empresa y abra **Configurar ARCA**. El catálogo inicial permite configurar los tipos implementados sin conectarse a ARCA. La consulta remota combina puntos WSFE (`GetSalesPoints()`) y WSFEX (`FEXGetPARAM_PtoVenta`), y actualiza el catálogo general con `GetVoucherTypes()`. Un servicio no autorizado no impide ver los resultados del otro: se muestra su aviso. La consulta requiere `FACTURACION_ARCA_HABILITADA=1`, SOAP y el certificado del ambiente; los puntos importados se agregan solo cuando el usuario los elige y guarda.

El método del SDK para tipos no recibe un punto de venta: devuelve el catálogo general del servicio, no los tipos habilitados para cada punto. Por eso la ficha permite asociar manualmente tipos a cada punto. El formulario de factura sugiere los puntos guardados y la validación previa a emitir comprueba la asociación local de punto y tipo. El punto de venta 12 de NH Construcciones quedó configurado localmente para Factura A y Factura B; las facturas C requieren un emisor con condición fiscal habilitada para ese tipo. La consulta del último número autorizado y la emisión/conciliación siguen requiriendo comunicación con ARCA.

La ficha también permite marcar a la empresa como agente de retención y guardar una URL por cada provincia aplicable. Al desmarcar el indicador se eliminan las asociaciones provinciales. Permite configurar A común, A con CBU informada o A sujeta a retención. El CBU existente del emisor se reutiliza tanto para la modalidad A correspondiente como para FCE; no se carga dos veces. Los días de vencimiento por condición de venta se mantienen desde **Configurar días de vencimiento**, disponible en el formulario de factura.

La emisión guarda la solicitud y el número antes de enviar. En homologación y en producción, «Consultar y recuperar» consulta el comprobante original. Cuando el número pertenece a otra operación, envía la misma factura con el próximo disponible. Si ARCA informa que el número sigue libre, ofrece reintentar con él. Cada reintento vuelve a consultar. Un error del servicio o dos respuestas contradictorias conservan el estado pendiente de confirmación. Un rechazo fiscal explícito por los datos cierra el intento.

El índice único protege los números autorizados. Los intentos pendientes pueden compartir un número y se coordinan con el bloqueo del servidor durante el envío. Si varios corresponden a los datos de un CAE y falta identificar al titular, el detalle permite comparar las facturas, asignar el comprobante autorizado y emitir o descartar cada intento restante. Una nota de crédito sigue su circuito habitual. Para habilitar esta versión, aplicar el bloque «Caso 5.2» de consultas.sql.

En una base existente, aplicar una sola vez `migracion_facturacion_arca_rechazos_reutilizables.sql`. Las instalaciones nuevas obtienen este índice desde `facturacion_arca.sql`.

## PDF y copias

La copia local y el comprobante fiscal autorizado se imprimen como **Original**, **Duplicado** y **Triplicado**, siguiendo la estructura de los modelos de `Facturador`. El encabezado identifica el código ARCA a partir del tipo y la letra: factura A/B/C/E, notas de débito/crédito y factura de crédito electrónica MiPyME. El detalle A discrimina IVA por renglón; B/C/E usa las columnas de bonificación y subtotal del modelo sin exponer una alícuota en cada renglón. La copia local mantiene en las tres hojas la leyenda de documento interno sin validez fiscal.

## Manual de pruebas

Estado de revisión: 1 de diciembre de 2026. Cada resultado de las tablas siguientes es un resultado esperado, para comprobar manualmente. No representa una prueba ya realizada contra ARCA.

### 1. Preparar el ambiente

1. Trabajar en una copia de la base destinada a pruebas. Las emisiones de homologación no son comprobantes fiscales de producción, pero el sistema sí guarda las facturas, notas y sus estados en la base que tenga configurada.
2. Aplicar únicamente los bloques pendientes de `consultas.sql`, no ejecutar todo el archivo histórico. Los bloques de esta actualización empiezan en «ARCA: identificar el documento sin volver a cargar el numero de la cuenta» y siguen hasta el final: documento de cuenta, concepto/fechas del borrador, modalidad A y catálogos. Las migraciones anteriores de facturación y exportación también deben estar aplicadas si aún faltan.
3. Conservar el `env.php` local actualizado, que ahora devuelve un array. No reemplazar sus rutas por las del ejemplo de instalación. No hace falta cambiar certificados para corregir el error intermitente de comunicación deshabilitada.
4. Comprobar estos valores antes de abrir el formulario:

| Opción | Valor para las pruebas | Qué controla |
|---|---|---|
| `FACTURACION_ARCA_HABILITADA` | `'1'` | Permite consultar y emitir a ARCA |
| `ARCA_HOMOLOGACION` | `'1'` | Usa los servicios de pruebas de ARCA |
| `APP_ENV` | Actualmente `'development'` | Modo de la aplicación; por sí solo no elige homologación |
| `ARCA_CUIT_HOMOLOGACION` | Actualmente `'20351290340'` | Con development y homologación, reemplaza el CUIT del emisor al emitir y verificar el último número |

5. Recargar el navegador con Ctrl+F5. Si la sesión venció, ingresar nuevamente.
6. Abrir **Facturas de venta → Nueva factura**, seleccionar empresa y punto de venta. Esperar la verificación automática. Debe indicar **Homologación: acceso al servicio verificado**, o explicar el dato o autorización que falta. Mientras consulta, el botón de emisión queda deshabilitado; Guardar Temporal sigue disponible.

La configuración fue corregida para evitar que peticiones simultáneas de Apache cambien la lectura del estado habilitado, ambiente, CUIT y certificados. No se cambió a producción.

### 2. Entender con qué CUIT se prueba

| Caso | Empresa en la pantalla | CUIT enviado al emitir | Qué acredita la prueba |
|---|---|---|---|
| Configuración local actual | La empresa que selecciones | Tu CUIT `20351290340`, por el reemplazo de desarrollo | El armado y envío de la factura bajo tu CUIT de homologación |
| Prueba de una empresa representada en homologación | La empresa cliente | Su CUIT, si se deja vacío `ARCA_CUIT_HOMOLOGACION` | La autorización de ese CUIT en homologación, cuando esté habilitado allí |
| Producción | La empresa cliente | El CUIT real de esa empresa | El circuito fiscal real; no usar para los ensayos de este manual |

Los catálogos de puntos se consultan para el CUIT de la empresa seleccionada; el reemplazo de desarrollo afecta la emisión y la consulta de último número. Por eso, un punto guardado de una empresa no demuestra que ese mismo punto exista bajo tu CUIT de homologación. Para la primera emisión elegir un punto habilitado para el CUIT que realmente se enviará y para el servicio correspondiente.

Constancia de Inscripción funciona de otra manera: el CUIT representado es `ARCA_CUIT_REPRESENTADO_PADRON`, y el CUIT consultado es el de la empresa seleccionada. Obtener actividades no demuestra que WSFE o WSFEX estén autorizados, ni ocurre lo contrario.

### 3. Revisar empresa y cliente

1. Desde **Empresas**, abrir **Configurar ARCA** de la empresa de prueba.
2. Revisar CUIT, condición IVA, domicilio, Ingresos Brutos y fecha de inicio de actividades. La configuración local no otorga una habilitación fiscal que ARCA no haya concedido.
3. En **Puntos de venta y tipos de comprobante**, consultar el catálogo con el icono de importar. Revisar lo encontrado, asociar los tipos y guardar. Consultar no guarda automáticamente la selección.
4. Para un punto de mercado interno, asociar los tipos de factura que correspondan y sus notas si se van a probar. Para el punto de exportación 2, revisar los códigos **19, 20 y 21**, si ese punto está habilitado para WSFEX bajo el CUIT usado en la prueba.
5. Consultar actividades y guardar. Deben conservarse después de reabrir la configuración, con fecha de sincronización legible. La actividad sigue siendo opcional y no se vincula obligatoriamente a un punto de venta.
6. En **Cuentas**, revisar razón social, condición IVA, domicilio, país e identificación del cliente. El nuevo tipo de documento usa el número ya existente en la ficha; no hay que cargar un segundo número.
7. Para la primera factura usar un cliente y un concepto contable que ya tengan datos válidos. Elegir una alícuota explícita, por ejemplo 21%, y no agregar percepciones en esa primera prueba.

### 4. Probar el borrador antes de emitir

1. Crear una factura con empresa, cliente, punto, tipo, moneda y condición de venta.
2. Agregar un ítem manual: cantidad **1**, precio neto **1.000**, descuento **0%** y un concepto existente con IVA **21%**. El sistema utiliza precios netos.
3. Elegir **Servicios**, cargar período y vencimiento. Para esta prueba de guardado no hace falta emitir.
4. Dejar la actividad vacía y presionar **Guardar Temporal**.
5. Reabrir desde el listado y comprobar cliente, punto, tipo, moneda, condiciones de venta, ítems, concepto Productos/Servicios/Ambos y fechas.
6. Modificar un importe y guardar otra vez. Verificar que no se dupliquen renglones ni imputaciones.
7. Probar un temporal con un período incompleto. Debe poder conservar el dato válido cargado; al emitir se exigirá completar lo obligatorio. Una fecha inválida o un período invertido debe informar el error.
8. En una factura E repetir el guardado con identificación del comprador y una unidad por ítem. Deben reaparecer al editar el temporal.

### 5. Probar puntos, tipos y sugerencias

| Prueba | Resultado esperado |
|---|---|
| Seleccionar un punto | Se selecciona un único radiobutton y aparecen solamente facturas configuradas para ese punto, compatibles con la condición fiscal cuando puede determinarse |
| Punto 2 de exportación | Factura E debe ser una opción; no deben aparecer notas como opciones de nueva factura |
| Emisor RI y comprador RI | Se sugiere A, según la modalidad A configurada |
| Emisor RI y comprador monotributista | Se sugiere A; el servidor también debe admitirla |
| Emisor RI y comprador exento o consumidor final | Se sugiere B |
| Emisor monotributista o exento | Se sugiere C para operaciones internas |
| Cambiar el cliente | Se vuelve a evaluar el tipo; no debe conservarse una opción incompatible |
| Empresa con un solo punto | Se selecciona automáticamente en un alta nueva |
| Empresa con varios puntos | Después de guardar, se recuerda el punto usado en la sesión; un temporal conserva su selección propia |
| Punto sin un tipo compatible | Se informa la falta de configuración; no se reemplaza silenciosamente por otro comprobante |
| Tipo FCE disponible | Si WSFECRED informa un receptor obligado y se alcanza el umbral en pesos, se selecciona la FCE de la misma letra cuando está habilitada; el usuario puede cambiarla |

Para comparar A/B/C, usar emisores y receptores de prueba con esas condiciones reales. Cambiar un dato local no cambia la situación que ARCA tiene registrada para un CUIT.

### 6. Probar importes, certificados y condiciones de venta

| Prueba | Resultado esperado |
|---|---|
| A/B: neto 1.000 con concepto al 21% | Neto 1.000, IVA 210, total 1.210, sin otros importes |
| B para comprador exento, con la misma operación gravada | Conserva IVA 210 y total 1.210; la condición del comprador no vuelve exenta la operación |
| C o E: ítem neto 1.000 | IVA 0 y total 1.000, sin otros importes |
| A/B: 10% de descuento sobre 1.000 al 21% | Neto 900, IVA 189, total 1.089 |
| Varios renglones con igual tasa | Se agrupan las bases de esa tasa antes de calcular el IVA; revisar también importes pequeños con centavos |
| Moneda pesos | Cotización informada igual a 1 |
| Moneda dólares | Exige cotización positiva y la conserva al reabrir; la política fiscal de cotización/pago en la misma moneda sigue pendiente |
| Crear desde varios certificados de avance | Se precargan los detalles y todas las condiciones de venta de los certificados asociados, sin duplicar condiciones |
| Certificado en otra moneda | No debe poder imputarse a la factura; el servidor también lo controla |
| Cambiar cantidades o precios imputados y reabrir | Se conservan las imputaciones y sus importes |
| Modificar un ítem desde una ruta anterior del sistema | Conserva el descuento y recalcula el total de la factura editable |

### 7. Probar la factura E

Primera prueba recomendada: exportación de **Servicios**, con un cliente extranjero y datos válidos de homologación. Emitir solamente cuando todas las verificaciones locales anteriores estén correctas.

1. Seleccionar el punto de exportación y **Factura E (19)**.
2. Esperar la verificación de WSFEX y la carga automática de países, unidades, Incoterms y CUIT de países. No hace falta presionar actualizar en cada factura; los catálogos se reutilizan durante 24 horas en la sesión por empresa y ambiente.
3. Verificar que desaparezcan percepciones y su fila del resumen. Si antes se habían cargado percepciones en una factura local, no deben entrar en el total ni en los datos de una E. Si se vuelve al tipo local durante la edición, se recupera lo que estaba cargado.
4. Elegir **Servicios** y país de destino. Si la ficha del cliente tiene un país que coincide de forma única con el catálogo, se precarga; revisar siempre el resultado.
5. Comprobar la identificación extranjera precargada desde la ficha. Completar **identificación tributaria extranjera y/o CUIT del país**: al menos uno es obligatorio. El CUIT del país se selecciona del catálogo; no es el CUIT argentino de la empresa emisora.
6. Elegir una unidad para facturar en cada ítem. Es independiente de la unidad interna y no convierte cantidades.
7. Completar fecha de pago y forma de pago para WSFEX. Se propone un resumen de las condiciones de venta cuando entra en el límite de 50 caracteres; si no, escribir un resumen adecuado.
8. Guardar Temporal, reabrir y revisar. Luego presionar **Emitir y guardar definitivo** una sola vez y esperar el resultado.
9. Abrir el detalle y comprobar estado **autorizado**, número, CAE, vencimiento y PDF con marca de homologación.

Repetir después estos casos:

| Caso | Qué verificar |
|---|---|
| Bienes sin permisos | Incoterm obligatorio; checkbox sin marcar; no se envían permisos |
| Bienes con permisos | Marcar el checkbox, agregar número y destino; eliminar una fila debe dejar alineados los controles restantes |
| Permiso con formato inválido | Debe impedir emitir y mostrar el formato esperado |
| Permiso con formato válido pero no confirmado por ARCA | Debe informar el problema antes de reservar numeración; no inventar permisos para obtener un caso exitoso |
| Servicios y Otros | Fecha de pago obligatoria; permisos ocultos; Incoterm opcional |
| Ambos campos de identificación vacíos | Bloquea la emisión; al completar cualquiera de los dos se resuelve ese requisito |
| Dos ítems con unidades distintas | Se conservan y envían por separado |
| Editar la identificación precargada | Respeta lo escrito; al cambiar el cliente propone sus propios datos |
| Presionar actualizar catálogos | Muestra carga, finalización o error y vuelve a habilitar el botón; no debe quedar girando ni devolver HTML en lugar de JSON |

La unidad 99 tiene un circuito especial de bonificación que no está implementado; se excluye del catálogo seleccionable. Los casos de bienes con permisos solo se pueden completar de extremo a extremo cuando se cuenta con datos aceptados por homologación.

### 8. Emitir una factura interna y revisar su PDF

1. Usar una factura A/B/C de la familia y condiciones fiscales que correspondan al CUIT autorizado en homologación.
2. Para Servicios o Ambos, completar período y vencimiento. Para Productos, no exigir período; FCE tiene su propio vencimiento obligatorio.
3. Emitir desde el botón definitivo y esperar el resultado. No cerrar la pestaña durante el envío.
4. Comprobar número asignado, total, estado ARCA y CAE. La confirmación de acceso previa no equivale a una autorización del comprobante.
5. Abrir el PDF y revisar Original, Duplicado y Triplicado, emisor/receptor, documento, punto/número, moneda, cotización, detalle, descuento, IVA, condiciones de venta, fechas, CAE, QR y marca de homologación.
6. En B a consumidor final, comprobar el bloque de transparencia fiscal y el IVA contenido. En A a monotributista, comprobar su leyenda. En dólares, verificar la conversión impresa con la cotización guardada.
7. Probar suficientes renglones y descripciones extensas para revisar cortes de página y que no se superpongan con totales o pie. La revisión con datos reales del cliente sigue siendo necesaria aunque existan PDFs simulados revisados.
8. La vista previa del formulario debe permanecer oculta, como se pidió.

### 9. Probar documentos de consumidor final

1. En una cuenta de prueba de consumidor final, dejar el tipo de documento en automático y el número vacío.
2. Por debajo de $10.000.000, el sistema debe permitir no identificarlo, siempre que el resto de los datos sea válido.
3. Desde $10.000.000 inclusive, debe avisar que hay que identificarlo y bloquear la emisión sin documento. En dólares, el control considera el equivalente en pesos con la cotización guardada.
4. Completar un DNI válido o seleccionar el tipo de documento correspondiente en la ficha y volver a probar.
5. Probar un CUIT inválido para una factura A: debe rechazarse antes de enviar. No utilizar documentos inventados para buscar una autorización exitosa.

Un pasaporte con letras no se convierte silenciosamente en otro número: WSFE utiliza un documento numérico y el sistema pide una identificación numérica admitida. La identificación tributaria extranjera de factura E sí admite letras.

### 10. Probar modalidades A y FCE

Estos casos requieren habilitación y datos fiscales apropiados para el CUIT de homologación. No alcanza con cambiar un selector local para obtener una autorización exitosa.

| Configuración/caso | Resultado esperado |
|---|---|
| A común | Familia 1/2/3, sin leyenda de CBU ni de retención |
| A con CBU informada | Reutiliza el CBU del emisor, exige 22 dígitos y muestra la leyenda y el CBU; sigue siendo familia 1/2/3 |
| A sujeta a retención | Familia 51/52/53 y leyenda «Operación sujeta a retención» |
| FCE A/B/C seleccionada manualmente | Usa 201/206/211, vencimiento, datos bancarios del emisor y modalidad SCA/ADC |
| FCE sin datos obligatorios | Informa el dato faltante; no debe autorizar un definitivo con datos incompletos |

La determinación completa de si corresponde FCE sigue requiriendo revisar el emisor y la operación; WSFECRED asiste con el estado del receptor y el monto. Esta sección prueba el circuito de una FCE que ya se determinó que corresponde emitir.

### 11. Probar notas de crédito y débito

1. En el listado, seleccionar una factura definitiva **autorizada** de homologación y usar la acción **NC** o **ND**. Las notas de facturas con percepciones siguen bloqueadas hasta definir cómo ajustar esos regímenes; no se debe aprobar este caso como implementado.
2. Comprobar la familia: A→2/3, B→7/8, C→12/13, E→20/21, A sujeta a retención→52/53 y FCE→202/203, 207/208 o 212/213.
3. Revisar los ítems precargados. La nota tiene sus propios importes: corregirlos según el ajuste que se quiere probar. Para una primera prueba, hacer un ajuste parcial pequeño y claramente identificado.
4. Verificar que conserve el punto de venta, moneda, cotización y datos fiscales originales del comprador. La factura original debe estar siempre asociada; la fecha de la nota no puede ser anterior.
5. En una nota común o E, probar la búsqueda opcional de otras facturas asociables. Solo debe admitir las compatibles con el mismo emisor, receptor, ambiente y familia.
6. En E, revisar identificación, datos de exportación y unidad por ítem. No debe pedir fecha de pago ni indicador de permisos como una factura nueva; los permisos de bienes pueden heredarse.
7. En FCE, indicar si el comprador rechazó la factura. Elegir **No** para un ajuste y **Sí** para anular una factura rechazada mediante nota de crédito. No se debe ofrecer anular la factura mediante una nota de débito ni asociar varias FCE a una sola nota.
8. Emitir, comprobar CAE y abrir el PDF. Las notas FCE no deben mostrar un vencimiento de pago inventado ni heredar los opcionales bancarios exclusivos de emisión de la FCE.
9. Para verificar datos congelados, en la copia de pruebas cambiar la ficha del cliente después de autorizar una factura y antes de abrir su nota. La nota debe conservar los datos fiscales de esa factura. Restaurar la ficha luego de la prueba.

### 12. Probar bloqueos y errores

| Prueba | Resultado esperado |
|---|---|
| Factura autorizada | No se puede modificar cabecera, detalle ni regímenes por el formulario principal ni por rutas antiguas |
| Factura con intento ARCA rechazado o incierto | No se permite editarla para ocultar o alterar el intento |
| Factura pagada o exportada | Se conserva el bloqueo de modificación |
| Usuario sin permiso de creación/modificación | El servidor impide la acción, aunque se intente acceder por URL |
| Formulario de otra sesión o token inválido | Rechaza guardar, eliminar o emitir; no alcanza con ocultar botones |
| Doble clic al emitir | No debe crear dos comprobantes para la misma operación; comprobar número, estado e historial |
| Renglón A/B al 0% o sin alícuota | Bloquea emitir hasta resolver la clasificación fiscal; permite conservar el temporal |
| Agregar una percepción de venta configurada | Debe incluir base, alícuota e importe en Tributos e ImpTrib, conservarlos y sumar el mismo importe al total fiscal y PDF |
| Régimen sin tratamiento confirmado, deshabilitado o de retención/cobro | Bloquea emitir; no omite silenciosamente sus importes |
| Rechazo definitivo de ARCA | Conserva el diagnóstico y el historial; revisar la causa y crear otra factura, según lo acordado |

Si un envío queda **incierto**, consultar su estado y conciliar desde las acciones disponibles del detalle. No crear inmediatamente otra factura para reemplazarlo: podría haberse autorizado aunque se haya perdido la respuesta. El reintento seguro utiliza siempre el ambiente original y conserva los datos fiscales del intento.

La caída de conexión después del envío, dos emisiones simultáneas del mismo CUIT/punto/tipo y la recuperación de una autorización deben ensayarse en un entorno controlado de homologación. No se provocaron cortes reales en esta revisión.

### 13. Registrar el resultado de cada prueba

Para cada caso anotar: empresa seleccionada, CUIT efectivamente informado, ambiente, punto, tipo, moneda/cotización, ID local de factura o nota, importe, resultado esperado, resultado obtenido y mensaje exacto de ARCA. Marcar **OK**, **Falla** o **No probado**. Un caso sin los datos o permisos necesarios queda **No probado**, no aprobado.

Antes de pasar a producción, completar al menos una emisión y reimpresión por cada familia que se vaya a utilizar, sus notas necesarias, un borrador reabierto y los bloqueos de edición. Si un caso no se usará, dejarlo identificado como fuera del alcance de esa puesta en marcha.

### 14. Pruebas automáticas disponibles

Desde `C:\xampp\htdocs\gruponh`, en PowerShell:

```powershell
C:\xampp\php\php.exe -d xdebug.mode=off tests/configuracionEntorno.php
C:\xampp\php\php.exe -d xdebug.mode=off tests/facturacionExportacion.php
C:\xampp\php\php.exe -d xdebug.mode=off tests/reglasFacturacionVenta.php
```

Deben terminar con mensajes `OK`, sin errores ni warnings. Son pruebas simuladas: no conectan con la base ni con ARCA. Verifican configuración estable, validaciones, cálculos, tipos, asociaciones de notas, catálogos, documentos, permisos de embarque, conciliación simulada y bloqueos de edición. No sustituyen las pruebas manuales de navegador ni la homologación real de cada CUIT.

En esta revisión también se comprobaron sintaxis PHP/JavaScript, comportamiento JavaScript simulado, PDFs con datos ficticios y 32 peticiones simultáneas a Apache con la configuración corregida. El endpoint temporal usado para esta última prueba fue eliminado.

### 15. Probar la importación de regímenes y sus tributos

1. Aplicar manualmente el bloque final de `consultas.sql` titulado **ARCA: clasificacion de regimenes importados de Bejerman**. Agrega cinco columnas en la tabla existente; no crea otra tabla.
2. Abrir **Regímenes**, importar el Excel desde su acción habitual y verificar los datos del listado. Este proceso actualiza registros y marca como anulados los ausentes, como lo hacía antes; realizar primero la prueba en una copia.
3. El listado de Regímenes es de consulta: muestra únicamente datos importados, con descripciones para los códigos de Bejerman. No muestra ID interno, tratamiento ARCA ni acciones de modificación o eliminación. La importación sigue siendo la fuente de actualización. La equivalencia se completa desde la factura al usar el régimen por primera vez, sin modificar los datos maestros importados.
4. En nuevaFacturaVenta.php, su alternativa nuevaFacturaVenta2.php o nuevaRetencionFacturaVenta.php, elegir un régimen sin equivalencia. Debe aparecer Tipo de tributo ARCA, obligatorio al agregarlo; para uno ya configurado no se pide. La equivalencia se conserva al guardar; si falla el guardado, se revierte. Para una percepción de venta habilitada y aplicable a la operación, cargar una factura gravada: neto 1.000, IVA 210, base de percepción 1.000 y tasa 3%. La percepción debe ser 30 y el total 1.240. Los números son un ejemplo aritmético, no una alícuota legal predeterminada.
5. Emitir en homologación y verificar importe total, otros tributos y detalle del régimen en el PDF. La respuesta de ARCA debe conservar el mismo tributo si luego se concilia.
6. Reimportar sin cambios, o modificando solo descripción, porcentaje, monto o habilitación: la equivalencia ARCA debe mantenerse. Si cambia clase/tipo/cómputo, debe volver a solicitarse al usar ese régimen. Si desaparece, queda anulado conservando la equivalencia. Código y artículo identifican el régimen; una combinación nueva empieza sin equivalencia. Si se importó otra clasificación mientras la factura estaba abierta, actualizar y revisar antes de guardar.
7. Intentar emitir con régimen no clasificado, deshabilitado, retención, cómputo de ventas a favor del contribuyente, importe negativo o base/tasa/importe incoherentes: el servidor debe impedir el envío.

### 16. Comparar la alternativa visual

Abrir `nuevaFacturaVenta2.php?id_proyecto=2&certificados[]=24`. Comparte guardado, permisos y validaciones con la factura habitual. La cabecera se distribuye en filas: empresa/proyecto, cliente/condición IVA, CUIT o identificación/CUIT del país (este último solo en exportación). La identificación se muestra como dato informativo de la cuenta. Para exportación, esta alternativa exige que esté cargada en cuentas.cuit y la lee nuevamente de la base al guardar, independientemente del valor enviado en el formulario o del CUIT del país seleccionado. Probar una cuenta sin identificación: debe impedir crear incluso un borrador y permitirlo después de completar la cuenta y recargar la página. Luego aparecen punto de venta/fecha, tipo/moneda y actividad/cotización, con una línea antes de Concepto. Tipo de dólar e importe quedan separados por un pequeño espacio, conservando el estado adjunto al importe. El remito se muestra sin desplegable, a media anchura, y los certificados quedan al final. Se mantienen los campos condicionales para servicios, FCE y exportación. Verificar catálogos extensos con Select2 y orden alfabético.

## Pendientes y decisiones conservadas

Los primeros cuatro puntos requieren definición o validación antes de incorporar más lógica. Los demás son pruebas o preparativos de puesta en marcha.

| Prioridad | Pendiente | Situación y siguiente paso |
|---|---|---|
| Alta | Aplicación y ajustes de regímenes (punto 3) | Ya se importan los datos de clasificación de Bejerman y se envían las percepciones de venta confirmadas como tributos. Falta definir qué corresponde aplicar por empresa/cliente, cálculos automáticos con bases/escalas/mínimos y el tratamiento en notas. No se agregó un motor automático ni procesos de retención/cobro. |
| Alta | Clasificación del IVA de conceptos (punto 9) | Los conceptos con alícuota positiva permiten conocer el IVA gravado. Para 0% o ausencia de dato falta distinguir gravado al 0%, exento y no gravado. Definir el dato adicional mínimo y cómo conservarlo al importar; no hace falta esperar el Excel para revisar los conceptos existentes desde el sistema. No se agregaron todavía esos campos. |
| Alta | Determinar cuándo corresponde FCE (punto 7) | WSFECRED informa el estado del receptor y el umbral; se propone la FCE al alcanzar ese monto en pesos, con posibilidad de cambiarla. Falta probar el servicio en homologación y definir la evaluación del emisor, la operación y los importes en moneda extranjera. |
| Alta | Moneda y pago en la misma moneda (punto 6) | Definir cuándo se informará el indicador correspondiente y cómo se obtendrá/aplicará la cotización fiscal. La cotización comercial o de certificados no debe asumirse automáticamente equivalente a la exigida para cada caso. Se mantiene el comportamiento actual hasta acordarlo. |
| Alta | Prueba integral de las emisiones y notas implementadas | A/B/C/E, A con leyendas y FCE están implementadas, pero deben verificarse con los CUIT, puntos, permisos y datos válidos que se utilizarán. Las simulaciones no acreditan autorizaciones reales. |
| Alta | Datos y autorizaciones de producción | Verificar certificado/clave vigentes de producción, servicios delegados y asociados al computador por empresa, puntos de venta y condiciones fiscales. Mantener homologación mientras se prueba. Revisar el reemplazo de CUIT de desarrollo para no confundir la prueba de una empresa con la realizada bajo el CUIT personal. |
| Media | Pruebas de incertidumbre y concurrencia fiscal | Ensayar recuperación/conciliación y doble envío en un entorno controlado. El fallo de configuración con peticiones simultáneas ya fue reproducido y corregido; es una prueba distinta de dos emisiones simultáneas. |
| Media | Revisión del PDF con datos del cliente | Revisar textos largos, varias páginas, QR, copias, leyendas, condiciones de venta e importes con ejemplos reales de homologación. La vista previa sigue oculta. |
| Media | Revisar datos previamente importados de regímenes | El importador confundía monto mínimo con monto. Comparar los registros existentes con el Excel y decidir su actualización desde el proceso habitual; no se ejecutaron actualizaciones sobre esos datos. Importar puede actualizar registros y anular los ausentes, por eso probar primero en la copia. |

Se mantienen estas decisiones, sin ampliar el alcance:

- **Rechazos (punto 5):** no se agrega un proceso general para editar y reenviar una factura rechazada; se crea otra conservando el rechazo. Un estado incierto requiere conciliación antes de decidir otra emisión.
- **Actividades (punto 16):** opcionales, pertenecen a la empresa y pueden utilizarse con sus puntos; no se crea una relación obligatoria actividad/punto.
- **Condiciones de venta (punto 18):** se mantienen múltiples y se precargan desde los certificados; no se incorpora otra clasificación de medios de pago.
- **Límites actuales:** el circuito emite con CAE; no implementa contingencia CAEA, unidad WSFEX 99 ni otros regímenes especiales que requieran datos/circuitos adicionales. No se prometen como tipos emitibles desde esta pantalla.

No se ejecutaron consultas SQL ni emisiones reales al preparar esta actualización y este manual.

Referencias oficiales para contrastar reglas y habilitaciones: [WSFE v4.8](https://www.afip.gob.ar/fe/ayuda/documentos/wsfev1-RG-4291.pdf), [WSFEX](https://www.afip.gob.ar/ws/documentacion/manuales/WSFEX-Manualparaeldesarrollador_V3.1.1_ARCA.pdf), [WSFECRED](https://servicioscf.afip.gob.ar/facturadecreditoelectronica/documentos/Manual_Desarrollador_WSFECRED_v2.0.3.pdf) y [micrositio FCE](https://servicioscf.afip.gob.ar/facturadecreditoelectronica/default.asp).

Prueba simulada de equivalencias e importaciones (sin SQL real): `C:\xampp\php\php.exe -d xdebug.mode=off tests\tratamientoRegimenesFactura.php`.

## Reutilización de autorizaciones ARCA

Los tickets se guardan de forma persistente junto al certificado, en tickets/AMBIENTE/HUELLA_DEL_CERTIFICADO. Las empresas que utilizan el mismo certificado comparten el ticket de cada servicio; el CUIT representado sigue siendo el de la empresa que realiza la operación. Los ambientes y certificados distintos mantienen tickets separados. La carpeta debe estar fuera del acceso web y permitir escritura al usuario de PHP/Apache, como el directorio de certificados. No borrar tickets para intentar resolver una autenticación.

La extensión ClienteAutenticacionARCA.php serializa por archivo las renovaciones simultáneas y vuelve a leer el ticket dentro del bloqueo. La validez se comprueba con el vencimiento recibido; un margen de 60 segundos evita la renovación inmediata que podía producir el margen de diez minutos del cliente anterior. Si una renovación falla, solo se reutiliza un ticket que realmente siga vigente. No se oculta el rechazo de ARCA ni se inventa una autorización a partir del mensaje alreadyAuthenticated.

Si el ticket existente se perdió o fue solicitado desde otra instalación, ARCA aún puede rechazar una nueva solicitud durante su lapso preventivo. La verificación informa guardar temporalmente, esperar aproximadamente diez minutos en homologación o dos en producción y volver a verificar; esos plazos pueden variar. Si persiste, soporte debe revisar almacenamiento compartido y otras instalaciones del mismo certificado. El botón de emisión permanece bloqueado durante la consulta y ante un error, mientras Guardar Temporal sigue disponible. El botón de volver a verificar no emite comprobantes.

Prueba simulada: `C:\xampp\php\php.exe -d xdebug.mode=off tests\autenticacionArca.php`. Comprueba reutilización entre empresas, separación por servicio/certificado/ambiente, solicitudes simultáneas, renovación, liberación de bloqueos e instrucciones de error. No conecta a ARCA ni ejecuta SQL. Verificar finalmente desde Apache con el certificado real, sin emitir una factura para probar autenticación.
