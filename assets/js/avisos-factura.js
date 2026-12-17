(function($) {
  var pendientes = [];
  var mostrando = false;

  function siguiente() {
    if (mostrando || pendientes.length === 0) {
      return;
    }
    mostrando = true;
    var aviso = pendientes.shift();
    var modal = $('#modalAvisoFactura');
    var aceptado = false;
    $('#mensajeAvisoFactura').text(aviso.mensaje);
    $('#importesAvisoFactura').toggleClass('d-none', !aviso.importes);
    if (aviso.importes) {
      $('#importeAvisoSubtotal').text(aviso.importes.subtotal);
      $('#importeAvisoIva').text(aviso.importes.iva);
      $('#importeAvisoOtros').text(aviso.importes.otros);
      $('#importeAvisoTotal').text(aviso.importes.total);
      $('#cierreAvisoFactura').text(aviso.importes.cierre);
    }
    $('#cancelarAvisoFactura').toggleClass('d-none', !aviso.confirmacion);
    $('#aceptarAvisoFactura').off('click.avisoFactura').on('click.avisoFactura', function() {
      aceptado = true;
    });
    modal.one('hidden.bs.modal', function() {
      mostrando = false;
      if (typeof aviso.alCerrar === 'function') {
        aviso.alCerrar(aceptado);
      }
      siguiente();
    });
    modal.modal('show');
  }

  window.mostrarAvisoFactura = function(mensaje, alCerrar, importes) {
    pendientes.push({ mensaje: String(mensaje), alCerrar: alCerrar, confirmacion: false, importes: importes });
    siguiente();
  };

  window.confirmarAvisoFactura = function(mensaje, alCerrar) {
    pendientes.push({ mensaje: String(mensaje), alCerrar: alCerrar, confirmacion: true });
    siguiente();
  };
})(jQuery);
