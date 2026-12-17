(function ($) {
  const formularios = 'form[action="conciliarFacturaVentaARCA.php"], form[action="reintentarFacturaVentaARCA.php"]';
  const modal = $('#confirmarRecuperacion');
  let pendiente = null;
  let enviando = false;
  let volver = false;

  const aceptar = $('#aceptarRecuperacion');
  const cerrar = modal.find('[data-dismiss="modal"]');
  let siguiente = null;
  let recargar = false;

  function mostrarResultado(texto, selector, etiqueta) {
    $('#tituloConfirmarRecuperacion').text('Resultado de la operación');
    modal.find('.modal-body').text(texto);
    cerrar.prop('disabled', false).text('Cerrar');
    aceptar.toggle(Boolean(selector)).prop('disabled', false).text(etiqueta);
    siguiente = selector;
  }

  $(document).on('submit', formularios, function (evento) {
    evento.preventDefault();
    if (enviando || modal.hasClass('show')) {
      return;
    }
    siguiente = null;
    aceptar.show().prop('disabled', false).text('Continuar');
    cerrar.prop('disabled', false).text('Cancelar');
    $('#tituloConfirmarRecuperacion').text('Confirmar operación');
    pendiente = $(this);
    volver = pendiente.closest('#modalResolverCAE').length > 0;
    let texto = 'Se verificará si ARCA autorizó esta factura. Si ya está autorizada, se recuperará el CAE. Si el número sigue libre, podrá decidir si reintentar. Si ya corresponde a otra venta, se emitirá con el próximo disponible.';
    if (volver) {
      texto = 'Se asignará el CAE a la factura elegida y se emitirán o descartarán los demás intentos según sus selecciones.';
    } else if (this.id === 'reintentoSeguro') {
      texto = 'ARCA informó que el número estaba disponible. ¿Desea enviar la factura con ese número si sigue libre? Si cambió la numeración, se le informará antes de emitir con otro número.';
    }
    if (!texto.includes('¿')) {
      texto += ' ¿Está seguro de continuar?';
    }
    modal.find('.modal-body').text(texto);
    if (volver) {
      $('#modalResolverCAE').one('hidden.bs.modal', function () {
        modal.modal('show');
      }).modal('hide');
    } else {
      modal.modal('show');
    }
  });

  modal.on('hidden.bs.modal', function () {
    if (recargar) {
      window.location.reload();
    } else if (volver) {
      $('#modalResolverCAE').modal('show');
    }
  });

  $('#aceptarRecuperacion').on('click', function () {
    if (siguiente && !enviando) {
      const destino = siguiente;
      siguiente = null;
      modal.one('hidden.bs.modal', function () {
        $(destino).trigger('click');
      }).modal('hide');
      return;
    }
    if (!pendiente || enviando) {
      return;
    }
    volver = false;
    enviando = true;
    const formulario = pendiente;
    pendiente = null;
    aceptar.prop('disabled', true);
    cerrar.prop('disabled', true);
    $(formularios).find(':submit').prop('disabled', true);
    modal.find('.modal-body').text('Consultando a ARCA…');
    $.ajax({url: formulario.attr('action'), method: 'POST', data: formulario.serialize(), dataType: 'json'})
      .done(function (resultado) {
        recargar = resultado.recargar;
        let texto = resultado.mensaje;
        let destino = '#consultaSegura :submit';
        let etiqueta = 'Consultar y recuperar';
        if (recargar) {
          destino = null;
          texto += ' Al cerrar verá el estado actualizado.';
        } else if (resultado.comparacion) {
          destino = '#compararRecuperacion';
          etiqueta = 'Comparar facturas';
          texto += ' Compare los intentos para decidir a cuál corresponde el CAE.';
        } else if (resultado.accion === 'reintentar') {
          destino = '#reintentoSeguro :submit';
          etiqueta = 'Reintentar con el mismo número';
        } else {
          texto += ' La factura sigue pendiente. Puede consultar el número nuevamente o cerrar y volver más tarde.';
        }
        mostrarResultado(texto, destino, etiqueta);
        $('#consultaSegura').prop('hidden', resultado.accion === 'reintentar');
        $('#reintentoSeguro').prop('hidden', resultado.accion !== 'reintentar');
        $('#modalResolverCAE').remove();
        $('#compararRecuperacion').prop('hidden', !resultado.comparacion);
        if (resultado.comparacion) {
          $('body').append(resultado.comparacion);
        }
      }).fail(function () {
        mostrarResultado('La conexión no permitió confirmar el resultado. Puede consultar el comprobante antes de volver a enviarlo.', '#consultaSegura :submit', 'Consultar y recuperar');
      }).always(function () {
        enviando = false;
        $(formularios).find(':submit').prop('disabled', false);
      });
  });
})(jQuery);
