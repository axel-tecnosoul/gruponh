(function($) {
  $(function() {
    var estado = $('#estadoConsultaFce');
    var boton = $('#reintentarConsultaFce');
    var avisoImporte = $('#avisoImporteFce');
    var indicadorCliente = $('#indicadorClienteFce');
    var tiposFce = $('#consultaFce').data('tipos-fce');
    var editandoBorrador = $('#consultaFce').data('edicion') === 1;
    var solicitud = null;
    var version = 0;
    var espera = null;
    var resultadoActual = null;
    var propuestaRealizada = editandoBorrador;
    var contextoConsulta = null;
    var puntoActual = '';
    var puntoHabilitado = false;
    var propuestaPendiente = null;
    var cambioEnCurso = false;
    var tipoComunAnterior = '';
    var decisionManual = false;

    function avisarCambio(propuesta, continuar) {
      var versionCambio = version;
      var prevision = obtenerPrevisionTotalFacturaVenta();
      var umbral = Number(resultadoActual.monto_desde);
      var tipoOrigen = String($('#id_tipo_comprobante').val() || '');
      cambioEnCurso = true;
      propuestaRealizada = true;
      var importes = {
        subtotal: formatearImporteFactura(prevision.subtotal, '$'),
        iva: formatearImporteFactura(prevision.iva, '$'),
        otros: formatearImporteFactura(prevision.otros, '$'),
        total: formatearImporteFactura(prevision.total, '$'),
        cierre: 'Se cambiará el tipo de comprobante a Factura de Crédito MiPyME. Podrá modificarlo si corresponde.'
      };
      var mensaje = 'El total previsto alcanza el monto informado por ARCA ($' + formatNumber(umbral) + ').';
      if (propuesta.aComun) {
        mensaje = 'El total previsto quedó por debajo del monto informado por ARCA ($' + formatNumber(umbral) + ').';
        importes.cierre = 'Se cambiará el tipo de comprobante a la factura común correspondiente. Podrá modificarlo si corresponde.';
      }
      mostrarAvisoFactura(mensaje, function() {
        cambioEnCurso = false;
        var controlTipo = $('#id_tipo_comprobante');
        var opcion = controlTipo.find('option[value="' + propuesta.tipo + '"]');
        if (versionCambio === version && resultadoActual && resultadoActual.obligado && !decisionManual
            && String(controlTipo.val() || '') === tipoOrigen && opcion.length && !opcion.prop('disabled')) {
          if (propuesta.aComun) {
            tipoComunAnterior = '';
            propuestaRealizada = false;
          } else {
            tipoComunAnterior = tipoOrigen;
          }
          controlTipo.val(propuesta.tipo).trigger('change');
        }
        if (typeof continuar === 'function') {
          continuar();
        }
      }, importes);
    }

    function buscarTipoComun(letra) {
      var control = document.getElementById('id_tipo_comprobante');
      if (!control) {
        return '';
      }
      var opciones = Array.from(control.options);
      var validas = opciones.filter(function(opcion) {
        return opcion.value && !opcion.disabled && !tiposFce[opcion.value]
          && opcion.value !== '19' && String(opcion.dataset.letra || '').toUpperCase() === letra;
      });
      var anterior = validas.find(function(opcion) {
        return opcion.value === tipoComunAnterior;
      });
      if (anterior) {
        return anterior.value;
      }
      if (validas.length === 1) {
        return validas[0].value;
      }
      return '';
    }

    function actualizarAviso() {
      avisoImporte.addClass('d-none').text('');
      propuestaPendiente = null;
      if (!resultadoActual || !resultadoActual.obligado) {
        return;
      }
      var controlMoneda = $('#id_moneda');
      var moneda = controlMoneda.find('option:selected').text().trim();
      if (controlMoneda.is('input')) {
        moneda = String(controlMoneda.attr('data-moneda') || '').trim();
      }
      if (!/^(\$|ARS|PES|PESO|PESOS)$/i.test(moneda)) {
        return;
      }
      var prevision = obtenerPrevisionTotalFacturaVenta();
      var total = Number(prevision.total);
      var monto = Number(resultadoActual.monto_desde);
      var tipo = Number($('#id_tipo_comprobante').val());
      if (!prevision.completo || !Number.isFinite(total) || total < 0 || !Number.isFinite(monto)) {
        return;
      }
      if (total === 0 && !prevision.incluyePendiente) {
        return;
      }
      if (tipo === 19) {
        return;
      }
      if (Math.round(total * 100) < Math.round(monto * 100) && tiposFce[String(tipo)] && !decisionManual) {
        if (editandoBorrador && !prevision.incluyePendiente && !tipoComunAnterior) {
          return;
        }
        var tipoComun = buscarTipoComun(tiposFce[String(tipo)]);
        if (!tipoComun) {
          avisoImporte.removeClass('d-none').text('El total quedó por debajo del monto informado por ARCA. Revise la disponibilidad de la factura común en este punto de venta.');
          return;
        }
        var propuestaComun = { tipo: tipoComun, aComun: true };
        if (!cambioEnCurso) {
          if (prevision.incluyePendiente) {
            propuestaPendiente = propuestaComun;
            avisoImporte.removeClass('d-none').text('Al modificar el ítem se cambiará el tipo de comprobante a la factura común, porque el total quedó por debajo del monto informado por ARCA.');
          } else {
            avisarCambio(propuestaComun);
          }
        }
        return;
      }
      if (Math.round(total * 100) >= Math.round(monto * 100)) {
        var controlTipo = $('#id_tipo_comprobante');
        var letra = String(controlTipo.find('option:selected').data('letra') || '').toUpperCase();
        var tipoFce = Object.keys(tiposFce).find(function(codigo) {
          return tiposFce[codigo] === letra;
        });
        if (tipoFce && String(tipo) === tipoFce) {
          propuestaRealizada = true;
          return;
        }
        if (!propuestaRealizada && !decisionManual && tipoFce) {
          var opcionFce = controlTipo.find('option[value="' + tipoFce + '"]');
          if (opcionFce.length && !opcionFce.prop('disabled') && !cambioEnCurso) {
            if (prevision.incluyePendiente) {
              propuestaPendiente = { tipo: tipoFce, aComun: false };
            } else {
              avisarCambio({ tipo: tipoFce, aComun: false });
            }
          }
        }
        var mensaje = 'El total alcanza el monto informado por ARCA. Revise si corresponde una factura de crédito MiPyME.';
        if (prevision.incluyePendiente) {
          mensaje = 'El total, incluido el ítem en carga, alcanza el monto informado por ARCA. Revise si corresponde una factura de crédito MiPyME.';
          if (propuestaPendiente) {
            mensaje = 'Al agregar el ítem se cambiará el tipo de comprobante a Factura de Crédito MiPyME por el monto informado por ARCA.';
          }
        }
        if (!tipoFce || !controlTipo.find('option[value="' + tipoFce + '"]').length) {
          mensaje += ' Revise que el punto de venta tenga habilitada la FCE correspondiente.';
        }
        if (resultadoActual.observaciones && resultadoActual.observaciones.length) {
          mensaje += ' Observaciones de ARCA: ' + resultadoActual.observaciones.join(' | ');
        }
        avisoImporte.removeClass('d-none').text(mensaje);
      }
    }

    function consultar() {
      version += 1;
      var versionActual = version;
      if (solicitud) {
        solicitud.abort();
        solicitud = null;
      }
      clearTimeout(espera);
      resultadoActual = null;
      actualizarAviso();
      indicadorCliente.addClass('d-none').removeClass('badge-warning badge-secondary').text('').attr('title', '').attr('aria-label', '');
      boton.addClass('d-none');
      var empresa = $('#id_empresa').val();
      var cliente = $('#id_cuenta_destino').val();
      var fecha = $('#fecha_emitida').val();
      var contextoActual = [empresa, cliente, fecha, puntoActual].join('|');
      if (contextoConsulta !== null && contextoConsulta !== contextoActual) {
        propuestaRealizada = false;
        decisionManual = false;
        tipoComunAnterior = '';
      }
      contextoConsulta = contextoActual;
      if (!empresa || !cliente || !fecha || !puntoActual || !puntoHabilitado) {
        estado.attr('class', 'd-none').text('');
        return;
      }
      estado.attr('class', 'd-none').text('');
      espera = setTimeout(function() {
        solicitud = $.ajax({
          url: 'consultarReceptorFacturaCreditoARCA.php',
          method: 'POST',
          dataType: 'json',
          timeout: 45000,
          data: {
            csrf_token: $('#formFactura input[name="csrf_token"]').val(),
            id_empresa: empresa,
            id_cliente: cliente,
            punto_venta: puntoActual,
            fecha_emision: fecha
          }
        }).done(function(respuesta) {
          if (versionActual !== version) {
            return;
          }
          if (!respuesta.ok || !respuesta.resultado) {
            estado.attr('class', 'alert alert-warning p-2 mt-1 mb-0').text('WSFECRED no devolvió una respuesta válida. Puede continuar y volver a intentarlo.');
            boton.removeClass('d-none');
            return;
          }
          var resultado = respuesta.resultado;
          resultadoActual = resultado;
          if (resultado.obligado) {
            var montoTexto = Number(resultado.monto_desde).toLocaleString('es-AR', {
              minimumFractionDigits: 2,
              maximumFractionDigits: 2
            });
            var ayuda = 'ARCA informa que el receptor está obligado a recibir FCE desde $ ' + montoTexto + ', inclusive.';
            indicadorCliente.text('FCE: obligado').attr('title', ayuda).attr('aria-label', ayuda).addClass('badge-warning').removeClass('d-none');
          } else {
            var ayudaSinObligacion = 'ARCA informa que el receptor no está obligado a recibir FCE para la fecha consultada.';
            indicadorCliente.text('FCE: no obligado').attr('title', ayudaSinObligacion).attr('aria-label', ayudaSinObligacion).addClass('badge-secondary').removeClass('d-none');
          }
          estado.attr('class', 'd-none').text('');
          actualizarAviso();
        }).fail(function(respuesta, causa) {
          if (versionActual !== version || causa === 'abort') {
            return;
          }
          var mensaje = 'No se pudo consultar WSFECRED. Puede continuar y volver a intentarlo.';
          if (respuesta.responseJSON && respuesta.responseJSON.error) {
            mensaje = respuesta.responseJSON.error;
          }
          estado.attr('class', 'alert alert-warning p-2 mt-1 mb-0').text(mensaje);
          boton.removeClass('d-none');
        });
      }, 350);
    }

    $('#id_empresa, #id_cuenta_destino, #fecha_emitida').on('change', consultar);
    function registrarDecisionManual(tipo) {
      if (propuestaRealizada || tiposFce[String(tipo)]) {
        decisionManual = true;
      }
    }
    $('#id_tipo_comprobante').on('select2:selecting', function(evento) {
      if (evento.params && evento.params.args && evento.params.args.data) {
        registrarDecisionManual(evento.params.args.data.id);
      }
    });
    $('#id_tipo_comprobante').on('change', function(evento) {
      if (evento.originalEvent) {
        registrarDecisionManual(this.value);
      }
      actualizarAviso();
    });
    $('#id_moneda').on('change', actualizarAviso);
    $('#det_concepto, #det_imputaciones, #det_descuento').on('input change', actualizarAviso);
    $('#imp-sub-lines').on('input change', '.imp-sub-cant, .imp-sub-prec', actualizarAviso);
    document.addEventListener('total-factura-venta-actualizado', actualizarAviso);
    function actualizarPunto(datos) {
      var punto = String(datos.punto || '');
      var tipos = [];
      if (Array.isArray(datos.tipos)) {
        tipos = datos.tipos.map(String);
      }
      var habilitado = Object.keys(tiposFce).some(function(tipo) {
        return tipos.indexOf(tipo) !== -1;
      });
      if (punto === puntoActual && habilitado === puntoHabilitado) {
        return;
      }
      puntoActual = punto;
      puntoHabilitado = habilitado;
      consultar();
    }
    document.addEventListener('punto-venta-factura-actualizado', function(evento) {
      actualizarPunto(evento.detail || {});
    });
    boton.on('click', consultar);
    window.facturaCreditoConsulta = {
      alAgregarDetalle: function(continuar) {
        actualizarAviso();
        if (propuestaPendiente) {
          avisarCambio(propuestaPendiente, continuar);
        } else {
          continuar();
        }
      }
    };
    actualizarPunto({
      punto: $('#punto_venta').val(),
      tipos: $('#punto_venta').data('tipos-factura')
    });
  });
})(jQuery);
