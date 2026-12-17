var DetalleFacturaCompra = (function() {
  function numero(valor) {
    var resultado = Number(valor);
    if (!Number.isFinite(resultado)) {
      return 0;
    }
    return resultado;
  }

  function formato(valor) {
    return numero(valor).toLocaleString('es-AR', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    });
  }

  function crearFila(detalle, indice, opciones) {
    var fila = document.getElementById('plantilla-detalle-factura-compra').content.firstElementChild.cloneNode(true);
    var imputaciones = detalle.imputaciones_data || [];
    var moneda = opciones.moneda || '$';
    var precio = 0;
    fila.querySelector('.detalle-numero').textContent = indice + 1;
    fila.querySelector('.detalle-concepto').textContent = detalle.concepto_text || '';
    fila.querySelector('.detalle-descripcion').textContent = detalle.descripcion || '';

    if (imputaciones.length) {
      var tabla = document.getElementById('plantilla-imputaciones-factura-compra').content.firstElementChild.cloneNode(true);
      var cuerpo = tabla.querySelector('tbody');
      imputaciones.forEach(function(imputacion) {
        var filaImputacion = document.getElementById('plantilla-imputacion-factura-compra').content.firstElementChild.cloneNode(true);
        var cantidad = numero(imputacion.cantidad);
        var precioUnitario = numero(imputacion.precio);
        var subtotal = cantidad * precioUnitario;
        var concepto = imputacion.concepto_text || '';
        if (imputacion.nro_oc) {
          concepto = 'OC #' + imputacion.nro_oc + ' - ' + concepto;
        }
        precio += subtotal;
        filaImputacion.querySelector('.imputacion-concepto').textContent = concepto;
        filaImputacion.querySelector('.imputacion-cantidad').textContent = formato(cantidad);
        filaImputacion.querySelector('.imputacion-precio').textContent = moneda + ' ' + formato(precioUnitario);
        filaImputacion.querySelector('.imputacion-subtotal').textContent = moneda + ' ' + formato(subtotal);
        cuerpo.appendChild(filaImputacion);
      });
      fila.querySelector('.detalle-imputaciones').appendChild(tabla);
    } else if (Array.isArray(detalle.imputaciones_text)) {
      fila.querySelector('.detalle-imputaciones').textContent = detalle.imputaciones_text.join(', ');
    }

    fila.querySelector('.detalle-precio').textContent = moneda + ' ' + formato(precio);
    fila.querySelector('.detalle-descuento').textContent = formato(detalle.porcentaje_descuento) + '%';
    fila.querySelector('.subtotal-detalle').textContent = moneda + ' ' + formato(detalle.subtotal);
    if (opciones.editar && opciones.quitar) {
      fila.querySelector('.detalle-editar').addEventListener('click', function(evento) {
        evento.preventDefault();
        opciones.editar(indice);
      });
      fila.querySelector('.detalle-quitar').addEventListener('click', function(evento) {
        evento.preventDefault();
        opciones.quitar(indice);
      });
    } else {
      fila.querySelector('.detalle-acciones').remove();
    }
    return fila;
  }

  return { crearFila: crearFila };
})();
