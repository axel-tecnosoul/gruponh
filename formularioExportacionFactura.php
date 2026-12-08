<?php
if (!isset($vista) || $vista !== 'venta') {
    return;
}
$camposExportacion = [
    'pais' => ['País de destino', 'select', 'paises'],
    'forma_pago' => ['Forma de pago para ARCA', 'text', 50],
    'incoterm' => ['Incoterm', 'select', 'incoterms'],
    'incoterm_detalle' => ['Detalle del Incoterm', 'text', 20],
    'fecha_pago' => ['Fecha de pago', 'date', 10],
];
$permisosExportacion = $datosExportacionFormulario['permisos'] ?? [];
if (!is_array($permisosExportacion)) {
    $permisosExportacion = [];
}
$permisosExportacion = array_values(array_filter($permisosExportacion, 'is_array'));
$formatoPermisoEmbarque = FacturacionExportacionARCA::formatoPermisoEmbarque(); ?>
<div id="datosExportacion" style="display:none;">
  <h6>
    Exportación
    <button type="button" id="cargarCatalogosExportacion" class="btn btn-primary btn-sm py-0 px-2" title="Actualizar países, unidades e Incoterms desde ARCA" aria-label="Actualizar países, unidades e Incoterms desde ARCA" aria-busy="false">
      <i class="fa fa-refresh mr-1" aria-hidden="true"></i>
      Actualizar catálogos
    </button>
    <span id="estadoCatalogosExportacion" role="status" aria-live="polite"></span>
  </h6>
  <fieldset id="identificacionExportacion" class="form-group border rounded p-3">
    <legend class="col-form-label w-auto px-2">Identificación del comprador: complete al menos uno de los dos(*)</legend>
    <div class="form-row align-items-center">
      <div class="col-md form-group mb-md-0">
        <label for="exportacion_id_impositivo">Identificación tributaria extranjera</label>
        <input id="exportacion_id_impositivo" name="exportacion[id_impositivo]" type="text" maxlength="50" class="form-control" value="<?=escaparHtml((string)($datosExportacionFormulario['id_impositivo'] ?? ''))?>">
      </div>
      <div class="col-md-auto text-center px-3 mb-2 mb-md-0">y/o</div>
      <div class="col-md form-group mb-md-0">
        <label for="exportacion_cuit_pais">CUIT del país del comprador</label>
        <select id="exportacion_cuit_pais" name="exportacion[cuit_pais]" class="form-control" data-catalogo-exportacion="cuits_paises">
          <option value="">Seleccione...</option><?php
          if (!empty($datosExportacionFormulario['cuit_pais'])) { ?>
            <option value="<?=escaparHtml((string)$datosExportacionFormulario['cuit_pais'])?>" selected><?=escaparHtml((string)$datosExportacionFormulario['cuit_pais'])?></option><?php
          } ?>
        </select>
      </div>
    </div>
  </fieldset>
  <div class="row">
    <div class="col-md-6 form-group" id="campoExportacion_tipo">
      <label for="exportacion_tipo" data-etiqueta-base="Tipo de exportación">Tipo de exportación</label>
      <select id="exportacion_tipo" name="exportacion[tipo]" class="form-control">
        <option value="">Seleccione...</option><?php
        foreach (FacturacionExportacionARCA::tiposExportacion() as $codigo => $descripcion) { ?>
          <option value="<?=$codigo?>"<?php
            if ((int)($datosExportacionFormulario['tipo'] ?? 0) === $codigo) { ?> selected<?php
            } ?>><?=escaparHtml($descripcion)?></option><?php
        } ?>
      </select>
    </div><?php
    foreach ($camposExportacion as $campo => [$etiqueta, $tipo, $atributo]) {
      $valor = $datosExportacionFormulario[$campo] ?? ''; ?>
      <div class="col-md-6 form-group" id="campoExportacion_<?=escaparHtml($campo)?>">
        <label for="exportacion_<?=escaparHtml($campo)?>" data-etiqueta-base="<?=escaparHtml($etiqueta)?>"><?=escaparHtml($etiqueta)?></label><?php
        if ($tipo === 'select') { ?>
          <select id="exportacion_<?=escaparHtml($campo)?>" name="exportacion[<?=escaparHtml($campo)?>]" class="form-control" data-catalogo-exportacion="<?=escaparHtml($atributo)?>">
            <option value="">Seleccione...</option><?php
            if ($valor !== '') { ?>
              <option value="<?=escaparHtml((string)$valor)?>" selected><?=escaparHtml((string)$valor)?></option><?php
            } ?>
          </select><?php
        } else { ?>
          <input id="exportacion_<?=escaparHtml($campo)?>" name="exportacion[<?=escaparHtml($campo)?>]" type="<?=escaparHtml($tipo)?>" maxlength="<?=(int)$atributo?>" class="form-control" value="<?=escaparHtml((string)$valor)?>"<?php
            if ($campo === 'cuit_pais') { ?> inputmode="numeric" pattern="[0-9]{11}"<?php
            } ?>><?php
        } ?>
      </div><?php
    } ?>
  </div>
  <fieldset id="campoExportacion_permiso_existente" class="form-group border rounded p-3">
    <legend class="col-form-label w-auto px-2">Permisos de embarque</legend>
    <div class="custom-control custom-checkbox">
      <input type="hidden" id="exportacion_permiso_predeterminado" name="exportacion[permiso_existente]" value="N">
      <input type="checkbox" id="exportacion_permiso_existente" name="exportacion[permiso_existente]" value="S" class="custom-control-input"<?php
        if (($datosExportacionFormulario['permiso_existente'] ?? '') === 'S') { ?> checked<?php
        } ?>>
      <label for="exportacion_permiso_existente" class="custom-control-label">Dispone de permisos de embarque</label>
    </div>
    <div id="detallePermisosExportacion" class="mt-3">
      <div id="permisosExportacion"></div>
      <button type="button" id="agregarPermisoExportacion" class="btn btn-primary btn-sm" title="Agregar permiso de embarque">
        <i class="fa fa-plus"></i>
      </button>
    </div>
  </fieldset>
  <template id="plantillaPermisoExportacion">
    <div class="mb-2 permiso-exportacion">
      <div class="form-row align-items-end">
        <div class="col-md-5">
          <label data-etiqueta="numero">Permiso de embarque</label>
          <input type="text" class="form-control" maxlength="<?=(int)$formatoPermisoEmbarque['longitud']?>" pattern="<?=escaparHtml($formatoPermisoEmbarque['patron'])?>" placeholder="Ej.: <?=escaparHtml($formatoPermisoEmbarque['ejemplo'])?>" data-campo="numero">
        </div>
        <div class="col-md-7">
          <label data-etiqueta="pais">País de destino de la mercadería</label>
          <div class="input-group">
            <select class="form-control" data-campo="pais" data-catalogo-exportacion="paises">
              <option value="">Seleccione...</option>
            </select>
            <div class="input-group-append ml-3">
              <button type="button" class="btn btn-danger quitar-permiso-exportacion" title="Quitar permiso de embarque" aria-label="Quitar permiso de embarque">
                <i class="fa fa-trash" aria-hidden="true"></i>
              </button>
            </div>
          </div>
        </div>
      </div>
      <div class="form-row">
        <div class="col-md-5">
          <small class="form-text text-muted" data-ayuda="numero"><?=escaparHtml($formatoPermisoEmbarque['ayuda'])?></small>
        </div>
      </div>
    </div>
  </template>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
  var bloque = document.getElementById('datosExportacion');
  var botonCatalogos = document.getElementById('cargarCatalogosExportacion');
  var estadoCatalogos = document.getElementById('estadoCatalogosExportacion');
  var reglas = <?=json_encode(FacturacionExportacionARCA::reglasFormulario(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
  var catalogos = {};
  var indicePermiso = 0;
  var consultandoCatalogos = false;
  var empresaIntentadaCatalogos = '';
  var formaPago = document.getElementById('exportacion_forma_pago');
  var formaPagoManual = Boolean(formaPago.value);
  var identificacionesClientes = <?=json_encode($identificacionesExtranjerasClientes ?? [], JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
  var paisesClientes = <?=json_encode($paisesClientesExportacion ?? [], JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
  var paisComprador = document.getElementById('exportacion_pais');
  var paisManual = Boolean(paisComprador.value) || <?=json_encode(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')?>;
  var identificacionFiscal = document.getElementById('exportacion_id_impositivo');
  var cuitPaisCliente = document.getElementById('exportacion_cuit_pais');
  var clienteIdentificacion = document.getElementById('id_cuenta_destino').value;
  var identificacionManual = Boolean(identificacionFiscal.value || cuitPaisCliente.value)
    || <?=json_encode(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')?>;

  function precargarIdentificacion() {
    var idCliente = document.getElementById('id_cuenta_destino').value;
    if (idCliente !== clienteIdentificacion) {
      identificacionFiscal.value = '';
      cuitPaisCliente.value = '';
      identificacionManual = false;
      clienteIdentificacion = idCliente;
      paisComprador.value = '';
      paisManual = false;
    }
    precargarPais(idCliente);
    if (document.getElementById('id_tipo_comprobante').value !== '19' || identificacionManual
        || identificacionFiscal.value.trim() || cuitPaisCliente.value.trim()) {
      return;
    }
    if (identificacionesClientes[idCliente]) {
      identificacionFiscal.value = identificacionesClientes[idCliente];
    }
  }

  function precargarPais(idCliente) {
    if (paisManual || paisComprador.value || !paisesClientes[idCliente] || !catalogos.paises
        || typeof Intl.DisplayNames !== 'function') {
      return;
    }
    var nombre = new Intl.DisplayNames(['es'], {type: 'region'}).of(paisesClientes[idCliente]);
    var normalizar = function(texto) {
      return texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toUpperCase();
    };
    var coincidencias = catalogos.paises.filter(function(pais) {
      return normalizar(String(pais.descripcion)) === normalizar(nombre);
    });
    if (coincidencias.length === 1) {
      paisComprador.value = String(coincidencias[0].codigo);
    }
  }
  paisComprador.addEventListener('change', function() {
    paisManual = true;
  });

  function sugerirFormaPago() {
    if (formaPagoManual) {
      return;
    }
    var condiciones = Array.from(document.getElementById('condiciones_venta').selectedOptions).map(function(opcion) {
      return opcion.textContent.trim();
    }).join(', ');
    formaPago.value = '';
    if (Array.from(condiciones).length <= formaPago.maxLength) {
      formaPago.value = condiciones;
    }
  }

  function actualizarCampo(nombre, visible, obligatorio) {
    var control = document.getElementById('exportacion_' + nombre);
    var contenedor = document.getElementById('campoExportacion_' + nombre);
    var etiqueta = contenedor.querySelector('label');
    contenedor.classList.toggle('d-none', !visible);
    control.disabled = !visible;
    control.required = visible && obligatorio;
    etiqueta.textContent = etiqueta.dataset.etiquetaBase;
    if (visible && obligatorio) {
      etiqueta.textContent += '(*)';
    } else if (visible) {
      etiqueta.textContent += ' (opcional)';
    }
  }

  function actualizarFormulario() {
    var esExportacion = document.getElementById('id_tipo_comprobante').value === '19';
    var tipo = document.getElementById('exportacion_tipo').value;
    var reglasTipo = reglas.tipos[tipo];
    var tipoSeleccionado = esExportacion && Boolean(reglasTipo);
    var admitePermisos = tipoSeleccionado && reglasTipo.permisos;
    var tienePermisos = admitePermisos && document.getElementById('exportacion_permiso_existente').checked;
    reglas.comunes.forEach(function(campo) {
      actualizarCampo(campo, esExportacion, true);
    });
    var idImpositivo = document.getElementById('exportacion_id_impositivo');
    var cuitPais = document.getElementById('exportacion_cuit_pais');
    idImpositivo.disabled = !esExportacion;
    cuitPais.disabled = !esExportacion;
    idImpositivo.required = esExportacion && !cuitPais.value.trim();
    cuitPais.required = esExportacion && !idImpositivo.value.trim();
    document.getElementById('identificacionExportacion').classList.toggle('d-none', !esExportacion);
    actualizarCampo('incoterm', tipoSeleccionado, tipoSeleccionado && reglasTipo.incoterm_obligatorio);
    actualizarCampo('incoterm_detalle', tipoSeleccionado && Boolean(document.getElementById('exportacion_incoterm').value), false);
    actualizarCampo('fecha_pago', tipoSeleccionado, tipoSeleccionado && reglasTipo.fecha_pago_obligatoria);
    document.getElementById('campoExportacion_permiso_existente').classList.toggle('d-none', !admitePermisos);
    document.getElementById('exportacion_permiso_existente').disabled = !admitePermisos;
    document.getElementById('exportacion_permiso_predeterminado').disabled = !admitePermisos;
    var unidadItem = document.getElementById('det_unidad_exportacion');
    unidadItem.disabled = !esExportacion;
    document.getElementById('campoUnidadExportacionItem').classList.toggle('d-none', !esExportacion);
    document.getElementById('exportacion_fecha_pago').min = document.getElementById('fecha_emitida').value;
    document.getElementById('detallePermisosExportacion').classList.toggle('d-none', !tienePermisos);
    if (tienePermisos && !document.querySelector('#permisosExportacion .permiso-exportacion')) {
      agregarPermiso({});
    }
    document.querySelectorAll('#permisosExportacion [data-campo]').forEach(function(campo) {
      campo.disabled = !tienePermisos;
      campo.required = tienePermisos;
    });
    document.querySelectorAll('#detallePermisosExportacion button').forEach(function(boton) {
      boton.disabled = !tienePermisos;
    });
    botonCatalogos.disabled = !esExportacion || consultandoCatalogos;
  }

  function completarCatalogo(select) {
    var filas = catalogos[select.dataset.catalogoExportacion];
    if (!filas) {
      return;
    }
    var previo = select.value;
    select.replaceChildren(new Option('Seleccione...', ''));
    var ordenAlfabetico = new Intl.Collator('es', {sensitivity: 'base', numeric: true});
    filas.slice().sort(function(a, b) {
      return ordenAlfabetico.compare(a.descripcion, b.descripcion);
    }).forEach(function(fila) {
      select.add(new Option(fila.descripcion, fila.codigo));
    });
    select.value = previo;
    prepararSelectorCatalogo(select);
  }
  function prepararSelectorCatalogo(select) {
    if (!window.jQuery || !jQuery.fn.select2 || !document.documentElement.contains(select)) {
      return;
    }
    var selector = jQuery(select);
    if (!selector.hasClass('select2-hidden-accessible')) {
      selector.select2({width: '100%', minimumResultsForSearch: 10});
      selector.on('select2:select.catalogoExportacion select2:clear.catalogoExportacion', function() {
        select.dispatchEvent(new Event('change', {bubbles: true}));
      });
    }
    selector.trigger('change.select2');
  }
  function agregarPermiso(datos) {
    var fila = document.getElementById('plantillaPermisoExportacion').content.cloneNode(true);
    fila.querySelectorAll('[data-campo]').forEach(function(campo) {
      var nombre = campo.dataset.campo;
      campo.id = 'permiso_exportacion_' + indicePermiso + '_' + nombre;
      campo.name = 'exportacion[permisos][' + indicePermiso + '][' + nombre + ']';
      fila.querySelector('[data-etiqueta="' + nombre + '"]').htmlFor = campo.id;
      var ayuda = fila.querySelector('[data-ayuda="' + nombre + '"]');
      if (ayuda) {
        ayuda.id = campo.id + '_ayuda';
        campo.setAttribute('aria-describedby', ayuda.id);
      }
      if (campo.tagName === 'SELECT' && datos[nombre]) {
        campo.add(new Option(String(datos[nombre]), String(datos[nombre])));
      }
      campo.value = datos[nombre] || '';
      completarCatalogo(campo);
    });
    document.getElementById('permisosExportacion').appendChild(fila);
    document.querySelectorAll('#permisosExportacion select').forEach(prepararSelectorCatalogo);
    indicePermiso++;
  }
  var permisos = <?=json_encode($permisosExportacion, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
  permisos.forEach(function(permiso) {
    agregarPermiso(permiso);
  });
  document.getElementById('agregarPermisoExportacion').addEventListener('click', function() {
    agregarPermiso({});
    actualizarFormulario();
  });
  document.getElementById('permisosExportacion').addEventListener('click', function(evento) {
    var boton = evento.target.closest('.quitar-permiso-exportacion');
    if (boton) {
      boton.closest('.permiso-exportacion').remove();
      actualizarFormulario();
    }
  });
  bloque.addEventListener('actualizar-exportacion', function() {
    precargarIdentificacion();
    actualizarFormulario();
    cargarCatalogos(false);
  });
  bloque.addEventListener('sugerir-forma-pago-exportacion', sugerirFormaPago);
  document.getElementById('formFactura').addEventListener('change', actualizarFormulario);
  document.getElementById('formFactura').addEventListener('input', actualizarFormulario);
  document.getElementById('fecha_emitida').addEventListener('change', actualizarFormulario);
  formaPago.addEventListener('input', function() {
    formaPagoManual = true;
  });
  [identificacionFiscal, cuitPaisCliente].forEach(function(campo) {
    campo.addEventListener('change', function() {
      identificacionManual = true;
    });
    campo.addEventListener('input', function() {
      identificacionManual = true;
    });
  });
  sugerirFormaPago();
  precargarIdentificacion();
  actualizarFormulario();
  cargarCatalogos(false);

  async function cargarCatalogos(actualizar) {
    if (consultandoCatalogos) {
      return;
    }
    var idEmpresa = document.getElementById('id_empresa').value;
    var empresaConsultada = idEmpresa;
    if (!idEmpresa || document.getElementById('id_tipo_comprobante').value !== '19') {
      return;
    }
    if (!actualizar && empresaIntentadaCatalogos === idEmpresa) {
      return;
    }
    empresaIntentadaCatalogos = idEmpresa;
    consultandoCatalogos = true;
    botonCatalogos.setAttribute('aria-busy', 'true');
    botonCatalogos.querySelector('i').classList.add('fa-spin');
    estadoCatalogos.className = 'text-info';
    estadoCatalogos.textContent = 'Cargando países, unidades e Incoterms...';
    if (actualizar) {
      estadoCatalogos.textContent = 'Actualizando países, unidades e Incoterms desde ARCA...';
    }
    actualizarFormulario();
    try {
      var parametros = new URLSearchParams({id_empresa: idEmpresa, csrf_token: document.querySelector('[name="csrf_token"]').value, actualizar: String(Number(actualizar))});
      var respuesta = await fetch('consultarCatalogosExportacionARCA.php', {
        method: 'POST',
        headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
        body: parametros
      });
      var datos;
      try {
        datos = await respuesta.json();
      } catch (errorFormato) {
        throw new Error('El servidor no devolvió una respuesta JSON válida al consultar ARCA. Revise el registro de errores de PHP.');
      }
      if (!datos || typeof datos !== 'object' || Array.isArray(datos)) {
        throw new Error('El servidor devolvió un formato inesperado al consultar los catálogos de ARCA.');
      }
      if (respuesta.status === 401 || datos.error === 'session_expired') {
        throw new Error('La sesión expiró. Vuelva a iniciar sesión.');
      }
      if (!respuesta.ok || !datos.ok) {
        throw new Error(datos.error || 'No se pudieron consultar los catálogos WSFEX.');
      }
      if (document.getElementById('id_empresa').value === empresaConsultada) {
        catalogos = datos;
        document.querySelectorAll('[data-catalogo-exportacion]').forEach(completarCatalogo);
        precargarIdentificacion();
        document.dispatchEvent(new Event('catalogos-exportacion-actualizados'));
        estadoCatalogos.className = 'text-success';
        estadoCatalogos.textContent = 'Países, unidades e Incoterms actualizados desde ARCA.';
        if (datos.cache) {
          estadoCatalogos.textContent = 'Catálogos de exportación disponibles.';
        }
      } else {
        estadoCatalogos.className = 'text-warning';
        estadoCatalogos.textContent = 'La empresa cambió durante la consulta. Vuelva a consultar para la empresa elegida.';
      }
    } catch (error) {
      estadoCatalogos.className = 'text-danger';
      estadoCatalogos.textContent = error.message;
    } finally {
      consultandoCatalogos = false;
      botonCatalogos.setAttribute('aria-busy', 'false');
      botonCatalogos.querySelector('i').classList.remove('fa-spin');
      actualizarFormulario();
      cargarCatalogos(false);
    }
  }
  botonCatalogos.addEventListener('click', function() {
    cargarCatalogos(true);
  });
});
</script>
