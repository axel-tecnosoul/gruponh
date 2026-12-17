<?php
if (empty($usarDisenoFacturaAlternativo)) {
    return;
} ?>
<style>
  #distribucionAlternativaFactura > hr {
    border-top-width: 2px;
  }
</style>
<template id="plantillaDistribucionFactura">
  <div id="distribucionAlternativaFactura">
    <div class="row">
      <div class="col-md-6" id="camposEmisorFactura"></div>
      <div class="col-md-6" id="proyectoReceptorFactura"></div>
    </div>
    <div class="row">
      <div class="col-md-6" id="campoClienteFactura"></div>
      <div class="col-md-6">
        <div class="form-group row">
          <span class="col-sm-4 col-form-label">Condición IVA</span>
          <div class="col-sm-8">
            <p class="form-control-plaintext" id="condicionReceptorFactura"></p>
          </div>
        </div>
      </div>
    </div>
    <div class="row">
      <div class="col-md-6" id="identificacionLocalReceptorFactura">
        <div class="form-group row">
          <span class="col-sm-4 col-form-label" id="etiquetaDocumentoReceptorFactura">CUIT / documento</span>
          <div class="col-sm-8">
            <p class="form-control-plaintext" id="documentoReceptorFactura"></p>
            <small class="text-danger" id="errorDocumentoReceptorFactura" role="alert" hidden>Complete la identificación tributaria del cliente en la configuración de su cuenta antes de crear la factura de exportación.</small>
          </div>
        </div>
      </div>
      <div id="identificacionExteriorReceptorFactura" class="col-md-6 invisible"></div>
    </div>
    <hr>
    <div class="row">
      <div class="col-md-6" id="puntoVentaComprobanteFactura"></div>
      <div class="col-md-6" id="fechaComprobanteFactura"></div>
    </div>
    <div class="row">
      <div class="col-md-6" id="tipoComprobanteFactura"></div>
      <div class="col-md-6" id="monedaComprobanteFactura"></div>
    </div>
    <div id="estadoComprobanteFactura"></div>
    <div class="row">
      <div class="col-md-6" id="actividadComprobanteFactura"></div>
      <div class="col-md-6" id="cotizacionComprobanteFactura"></div>
    </div>
    <hr>
    <div class="row">
      <div class="col-md-6" id="conceptoComprobanteFactura"></div>
      <div class="col-md-6" id="vencimientoComprobanteFactura"></div>
    </div>
    <div id="periodoComprobanteFactura"></div>
    <div id="operacionExteriorFactura"></div>
    <hr>
    <div id="documentosRelacionadosFactura" class="mt-3">
      <div class="row">
        <div class="col-md-6" id="pagoComprobanteFactura"></div>
        <div class="col-md-6">
          <div class="form-group row" id="remitoOpcionalFactura">
            <label for="remito_numero" class="col-sm-4 col-form-label">Remito R (opcional)</label>
            <div class="col-sm-8">
              <div class="form-row">
                <div class="col-4" id="puntoRemitoFactura"></div>
                <div class="col-8" id="numeroRemitoFactura"></div>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div id="certificadosRelacionadosFactura"></div>
    </div>
    <template id="plantillaFechasServicioFactura">
      <div class="col-md-6">
        <div class="form-group row">
          <label for="fecha_servicio_desde" class="col-sm-4 col-form-label">Servicio desde(*)</label>
          <div class="col-sm-8" data-fecha-servicio="desde"></div>
        </div>
      </div>
      <div class="col-md-6">
        <div class="form-group row">
          <label for="fecha_servicio_hasta" class="col-sm-4 col-form-label">Servicio hasta(*)</label>
          <div class="col-sm-8" data-fecha-servicio="hasta"></div>
        </div>
      </div>
    </template>
    <template id="plantillaDistribucionExportacionFactura">
      <div class="row">
        <div class="col-md-6" data-campo-exportacion="tipo"></div>
        <div class="col-md-6" data-campo-exportacion="pais"></div>
      </div>
      <div class="row">
        <div class="col-md-6" data-campo-exportacion="forma_pago"></div>
      </div>
      <div class="row">
        <div class="col-md-6" data-campo-exportacion="incoterm"></div>
        <div class="col-md-6" data-campo-exportacion="fecha_pago"></div>
      </div>
      <div class="row">
        <div class="col-md-6" data-campo-exportacion="incoterm_detalle"></div>
      </div>
    </template>
  </div>
</template>
<script>
(function() {
  var tarjeta = document.getElementById('datosFacturaCard');
  var cuerpo = tarjeta.querySelector('.card-body');
  var filaOriginal = document.getElementById('datosFacturaColumnaIzquierda').parentElement;
  var distribucion = document.getElementById('plantillaDistribucionFactura').content.cloneNode(true);
  cuerpo.prepend(distribucion);

  var columnaUnidad = document.getElementById('campoUnidadExportacionItem');
  columnaUnidad.classList.remove('mt-2');
  columnaUnidad.classList.add('col-md-6', 'col-xl-2', 'mb-2');
  document.getElementById('det_imputaciones').closest('.mb-2').after(columnaUnidad);

  // Los campos cortos tienen ancho acotado; los textos aprovechan el espacio restante.
  ['det_ncm', 'det_concepto', 'det_descripcion', 'det_imputaciones', 'det_descuento'].forEach(function(id) {
    var control = document.getElementById(id);
    var columna = control.closest('.mb-2');
    columna.className = 'col-md-6 col-xl mb-2';
    var etiqueta = columna.querySelector('label');
    if (etiqueta) {
      etiqueta.htmlFor = id;
    }
    if (id === 'det_ncm' || id === 'det_descuento') {
      columna.classList.replace('col-xl', 'col-xl-auto');
      columna.style.width = '135px';
    } else if (id === 'det_concepto') {
      columna.classList.replace('col-xl', 'col-xl-2');
    }
  });

  function moverFila(selector, destino) {
    var control = document.querySelector(selector);
    if (!control) {
      return;
    }
    if (!control.id && control.name === 'id_proyecto') {
      control.id = 'id_proyecto';
    }
    var fila = control.closest('.form-group');
    var etiqueta = fila.querySelector('label');
    if (etiqueta && control.id) {
      etiqueta.htmlFor = control.id;
    }
    document.getElementById(destino).appendChild(fila);
  }

  moverFila('#id_empresa', 'camposEmisorFactura');
  moverFila('#id_cuenta_destino', 'campoClienteFactura');
  moverFila('[name="id_proyecto"]', 'proyectoReceptorFactura');
  moverFila('#fecha_emitida', 'fechaComprobanteFactura');
  moverFila('#punto_venta', 'puntoVentaComprobanteFactura');
  moverFila('#id_tipo_comprobante', 'tipoComprobanteFactura');
  moverFila('#actividad_arca_id', 'actividadComprobanteFactura');
  document.getElementById('estadoComprobanteFactura').appendChild(document.getElementById('estadoConfiguracionArca'));
  moverFila('#id_moneda', 'monedaComprobanteFactura');
  moverFila('#cotizacion', 'cotizacionComprobanteFactura');
  var tipoDolar = document.getElementById('tipo_dolar');
  var grupoCotizacion = document.getElementById('cotizacion').closest('.input-group');
  tipoDolar.classList.remove('mb-2');
  tipoDolar.setAttribute('aria-label', 'Tipo de dólar');
  var filaCotizacion = document.createElement('div');
  filaCotizacion.className = 'd-flex align-items-start';
  grupoCotizacion.before(filaCotizacion);
  tipoDolar.classList.add('mr-2');
  tipoDolar.style.flex = '0 1 40%';
  tipoDolar.style.minWidth = '0';
  grupoCotizacion.style.flex = '1 1 60%';
  grupoCotizacion.style.minWidth = '0';
  filaCotizacion.appendChild(tipoDolar);
  filaCotizacion.appendChild(grupoCotizacion);
  var estadoDolar = document.getElementById('estadoDolar');
  estadoDolar.style.removeProperty('min-width');
  moverFila('#concepto_arca', 'conceptoComprobanteFactura');
  document.getElementById('periodoComprobanteFactura').appendChild(document.getElementById('arcaPeriodoServicio'));
  moverFila('#condiciones_venta', 'pagoComprobanteFactura');
  document.querySelector('#pagoComprobanteFactura a[href="configurarPlazosPago.php"]').hidden = true;

  var identificacionExterior = document.getElementById('identificacionExteriorReceptorFactura');
  var identificacionFiscal = document.getElementById('exportacion_id_impositivo');
  identificacionFiscal.type = 'hidden';
  document.getElementById('identificacionLocalReceptorFactura').appendChild(identificacionFiscal);
  var campoCuitPais = document.getElementById('exportacion_cuit_pais').closest('.form-group');
  campoCuitPais.classList.remove('col-md', 'mb-md-0');
  identificacionExterior.appendChild(campoCuitPais);
  presentarCampoHorizontal(campoCuitPais);
  document.getElementById('identificacionExportacion').hidden = true;
  document.getElementById('operacionExteriorFactura').appendChild(document.getElementById('datosExportacion'));
  document.querySelector('#datosExportacion > h6').classList.add('mb-4');
  document.getElementById('campoExportacion_permiso_existente').classList.add('mb-4');

  // Se conservan los controles originales y sus eventos; solo cambia su distribución.
  function presentarCampoHorizontal(campo) {
    var etiqueta = campo.querySelector('label');
    var control = campo.querySelector('input, select, .input-group');
    if (!etiqueta || !control) {
      return;
    }
    var fila = document.createElement('div');
    fila.className = 'row';
    etiqueta.classList.add('col-sm-4', 'col-form-label');
    var contenido = document.createElement('div');
    contenido.className = 'col-sm-8';
    fila.appendChild(etiqueta);
    while (campo.firstChild) {
      contenido.appendChild(campo.firstChild);
    }
    fila.appendChild(contenido);
    campo.appendChild(fila);
  }

  document.querySelectorAll('#datosExportacion > .row > .form-group').forEach(presentarCampoHorizontal);
  var filasExportacion = document.getElementById('plantillaDistribucionExportacionFactura').content.cloneNode(true);
  filasExportacion.querySelectorAll('[data-campo-exportacion]').forEach(function(destino) {
    var campo = document.getElementById('campoExportacion_' + destino.dataset.campoExportacion);
    campo.classList.remove('col-md-6');
    campo.classList.add('mb-4');
    destino.appendChild(campo);
  });
  var camposExportacion = document.querySelector('#datosExportacion > .row');
  camposExportacion.classList.remove('row');
  camposExportacion.replaceChildren(filasExportacion);

  var plantillaPermiso = document.getElementById('plantillaPermisoExportacion').content;
  var filaPermiso = plantillaPermiso.querySelector('.form-row');
  filaPermiso.classList.replace('align-items-end', 'align-items-start');
  Array.from(filaPermiso.children).forEach(function(campo) {
    campo.className = 'col-md-6';
    presentarCampoHorizontal(campo);
  });
  plantillaPermiso.querySelector('[data-ayuda="numero"]').parentElement.className = 'col-md-6';

  document.querySelectorAll('#distribucionAlternativaFactura .form-group.row').forEach(function(fila) {
    Array.from(fila.children).forEach(function(elemento) {
      if (elemento.classList.contains('col-sm-3') && elemento.tagName === 'LABEL') {
        elemento.classList.replace('col-sm-3', 'col-sm-4');
      } else if (elemento.classList.contains('col-sm-9')) {
        elemento.classList.replace('col-sm-9', 'col-sm-8');
        elemento.classList.remove('col-md-3');
      }
    });
  });
  var filaServicio = document.getElementById('arcaFechasServicio');
  var fechasServicio = document.getElementById('plantillaFechasServicioFactura').content.cloneNode(true);
  ['desde', 'hasta'].forEach(function(limite) {
    fechasServicio.querySelector('[data-fecha-servicio="' + limite + '"]').appendChild(document.getElementById('fecha_servicio_' + limite));
  });
  filaServicio.className = 'row';
  filaServicio.replaceChildren(fechasServicio);
  var vencimiento = document.getElementById('fceVencimientoRow');
  document.getElementById('vencimientoComprobanteFactura').appendChild(vencimiento);

  var remito = document.getElementById('remitoRelacionadoFactura');
  ['punto_venta', 'numero'].forEach(function(nombre) {
    var control = remito.querySelector('[name="remito_' + nombre + '"]');
    control.id = 'remito_' + nombre;
    var destino = 'numeroRemitoFactura';
    if (nombre === 'punto_venta') {
      destino = 'puntoRemitoFactura';
      control.placeholder = 'P. venta';
      control.setAttribute('aria-label', 'Punto de venta del remito');
    }
    document.getElementById(destino).appendChild(control);
  });
  if (remito.previousElementSibling && remito.previousElementSibling.tagName === 'HR') {
    remito.previousElementSibling.remove();
  }
  remito.remove();
  var certificados = document.getElementById('certificadosVinculadosFactura');
  if (certificados) {
    document.getElementById('certificadosRelacionadosFactura').appendChild(certificados);
  }
  if (!filaOriginal.querySelector('input, select, textarea')) {
    filaOriginal.remove();
  }
  document.getElementById('datosArcaCard').remove();

  var ordenAlfabetico = new Intl.Collator('es', {sensitivity: 'base', numeric: true});
  document.querySelectorAll('#formFactura select').forEach(function(control) {
    var opciones = Array.from(control.options);
    opciones.sort(function(a, b) {
      if (a.value === '' && b.value === '') {
        return 0;
      }
      if (a.value === '') {
        return -1;
      }
      if (b.value === '') {
        return 1;
      }
      return ordenAlfabetico.compare(a.text, b.text);
    });
    opciones.forEach(function(opcion) {
      control.appendChild(opcion);
    });
  });

  function actualizarReceptor() {
    var cliente = documentosClientesFactura[document.getElementById('id_cuenta_destino').value];
    var esExportacion = document.getElementById('id_tipo_comprobante').value === '19';
    document.getElementById('vencimientoComprobanteFactura').hidden = esExportacion;
    identificacionExterior.classList.toggle('invisible', !esExportacion);
    document.getElementById('documentoReceptorFactura').textContent = 'Sin informar';
    document.getElementById('condicionReceptorFactura').textContent = 'Sin informar';
    if (cliente) {
      document.getElementById('documentoReceptorFactura').textContent = cliente.numero || 'Sin informar';
      document.getElementById('condicionReceptorFactura').textContent = cliente.condicion_iva_texto || 'Sin informar';
    }
    var identificacion = '';
    if (cliente) {
      identificacion = (cliente.numero || '').trim();
    }
    identificacionFiscal.value = identificacion;
    var faltaIdentificacion = esExportacion && (!identificacion || /^0+$/.test(identificacion));
    document.getElementById('errorDocumentoReceptorFactura').hidden = !faltaIdentificacion;
    document.getElementById('remitoOpcionalFactura').hidden = esExportacion;
    document.querySelectorAll('#remitoOpcionalFactura input').forEach(function(control) {
      control.disabled = esExportacion;
    });
  }
  jQuery('#id_cuenta_destino, #id_tipo_comprobante').on('change.distribucionFactura', actualizarReceptor);
  document.getElementById('formFactura').addEventListener('submit', function(evento) {
    actualizarReceptor();
    if (!document.getElementById('errorDocumentoReceptorFactura').hidden) {
      evento.preventDefault();
      evento.stopImmediatePropagation();
      document.getElementById('errorDocumentoReceptorFactura').scrollIntoView({block: 'center'});
    }
  }, true);
  actualizarReceptor();
})();
</script>
