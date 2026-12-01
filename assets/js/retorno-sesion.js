(function () {
  const rutaSistema = new URL('../..', document.currentScript.src).pathname;
  const clave = 'gruponh.retornoSesion:' + rutaSistema;
  const claveCierre = clave + ':cierreVoluntario';
  const canal = new BroadcastChannel('session-channel');

  window.retornoSesion = {
    canal: canal,
    guardar: function (pagina) {
      if (typeof pagina !== 'string' || pagina === '') {
        return false;
      }
      try {
        window.sessionStorage.setItem(clave, pagina);
        window.sessionStorage.removeItem(claveCierre);
        return true;
      } catch (error) {
        return false;
      }
    },
    obtener: function () {
      try {
        return window.sessionStorage.getItem(clave) || '';
      } catch (error) {
        return '';
      }
    },
    limpiar: function () {
      try {
        window.sessionStorage.removeItem(clave);
        window.sessionStorage.removeItem(claveCierre);
        return true;
      } catch (error) {
        return false;
      }
    },
    cerrar: function () {
      window.retornoSesion.limpiar();
      try {
        window.sessionStorage.setItem(claveCierre, '1');
        return true;
      } catch (error) {
        return false;
      }
    },
    esCierreVoluntario: function () {
      try {
        return window.sessionStorage.getItem(claveCierre) === '1';
      } catch (error) {
        return false;
      }
    }
  };

  const formulario = document.querySelector('form[data-retorno-sesion]');
  if (!formulario) {
    return;
  }

  const campo = formulario.elements.namedItem('retorno');
  const campoCierre = formulario.elements.namedItem('cierre_voluntario');
  if (formulario.dataset.cierreVoluntario === 'true' || window.retornoSesion.esCierreVoluntario()) {
    window.retornoSesion.cerrar();
    campo.value = '';
    campoCierre.value = '1';
  } else {
    const paginaGuardada = window.retornoSesion.obtener();
    if (paginaGuardada !== '') {
      campo.value = paginaGuardada;
    } else {
      window.retornoSesion.guardar(campo.value);
    }
  }

  // Limpiar también enlaces al login que hayan quedado abiertos con el formato anterior.
  const urlActual = new URL(window.location.href);
  if (urlActual.searchParams.has('retorno') || urlActual.searchParams.has('salida')) {
    window.history.replaceState(null, '', formulario.getAttribute('action'));
  }

})();
