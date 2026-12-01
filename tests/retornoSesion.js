const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const codigo = fs.readFileSync(path.join(__dirname, '../assets/js/retorno-sesion.js'), 'utf8');
const canales = new Set();

class CanalSimulado {
  constructor(nombre) {
    this.nombre = nombre;
    this.receptores = [];
    canales.add(this);
  }

  addEventListener(tipo, receptor) {
    if (tipo === 'message') {
      this.receptores.push(receptor);
    }
  }

  postMessage(datos) {
    for (const canal of canales) {
      if (canal !== this && canal.nombre === this.nombre) {
        for (const receptor of canal.receptores) {
          receptor({ data: datos });
        }
      }
    }
  }

  close() {
    canales.delete(this);
  }
}

function abrirPagina(almacen, opciones = {}) {
  const campo = { value: opciones.origen || '' };
  const campoCierre = { value: '0' };
  const resultado = { campo: campo, campoCierre: campoCierre, envios: 0, direccionLimpia: '' };
  let formulario = null;
  if (opciones.login) {
    formulario = {
      dataset: {
        cierreVoluntario: String(opciones.cierre === true),
        sesionActiva: String(opciones.activa === true)
      },
      elements: {
        namedItem: function (nombre) {
          if (nombre === 'cierre_voluntario') {
            return campoCierre;
          }
          return campo;
        }
      },
      getAttribute: () => opciones.action || 'login.php?sesion=1',
      submit: () => {
        resultado.envios++;
      }
    };
  }

  const ruta = opciones.ruta || '/gruponh/';
  const contexto = {
    URL: URL,
    BroadcastChannel: CanalSimulado,
    document: {
      currentScript: { src: 'http://localhost' + ruta + 'assets/js/retorno-sesion.js' },
      querySelector: function (selector) {
        if (selector.includes('input') && formulario) {
          return campo;
        }
        return formulario;
      }
    },
    window: {
      location: { href: 'http://localhost' + ruta + (opciones.url || 'login.php?sesion=1') },
      history: {
        replaceState: (estado, titulo, direccion) => {
          resultado.direccionLimpia = direccion;
        }
      },
      sessionStorage: {
        getItem: (clave) => almacen.get(clave),
        setItem: (clave, valor) => almacen.set(clave, valor),
        removeItem: (clave) => almacen.delete(clave)
      }
    }
  };
  if (opciones.bloquearAlmacen) {
    Object.defineProperty(contexto.window, 'sessionStorage', {
      get: function () {
        throw new Error('Almacen no disponible');
      }
    });
  }

  vm.runInNewContext(codigo, contexto);
  resultado.retorno = contexto.window.retornoSesion;
  return resultado;
}

function recordarPagina(pagina, almacen = new Map()) {
  const contexto = abrirPagina(almacen);
  assert.equal(contexto.retorno.guardar(pagina), true);
  contexto.retorno.canal.close();
  return almacen;
}

const almacenTareas = recordarPagina('listarTareas.php');
const almacenProyectos = recordarPagina('modificarProyecto.php?id=123');
const tareas = abrirPagina(almacenTareas, { login: true, origen: 'dashboard.php' });
const proyectos = abrirPagina(almacenProyectos, { login: true });
assert.equal(tareas.campo.value, 'listarTareas.php');
assert.equal(proyectos.campo.value, 'modificarProyecto.php?id=123');
assert.equal(tareas.direccionLimpia, '');

tareas.retorno.canal.close();
const reintento = abrirPagina(almacenTareas, { login: true });
assert.equal(reintento.campo.value, 'listarTareas.php');
reintento.retorno.canal.close();

const sesionRestablecida = abrirPagina(almacenTareas, { login: true, activa: true });
assert.equal(sesionRestablecida.envios, 0);
assert.equal(sesionRestablecida.campo.value, 'listarTareas.php');

const enlaceAntiguo = abrirPagina(recordarPagina('listarCuentas.php'), {
  login: true,
  url: 'login.php?retorno=listarCuentas.php&sesion=1'
});
assert.equal(enlaceAntiguo.direccionLimpia, 'login.php?sesion=1');

const sinAlmacen = abrirPagina(new Map(), { login: true, origen: 'listarSitios.php', bloquearAlmacen: true });
assert.equal(sinAlmacen.campo.value, 'listarSitios.php');
assert.equal(sinAlmacen.retorno.obtener(), '');

const otraInstalacion = abrirPagina(almacenTareas, { login: true, ruta: '/otro-sistema/' });
assert.equal(otraInstalacion.campo.value, '');

const cierre = abrirPagina(almacenTareas, { login: true, cierre: true, origen: 'listarTareas.php' });
assert.equal(cierre.campo.value, '');
assert.equal(cierre.campoCierre.value, '1');
assert.equal(cierre.retorno.obtener(), '');
assert.equal(proyectos.campo.value, 'modificarProyecto.php?id=123');
assert.equal(proyectos.retorno.obtener(), 'modificarProyecto.php?id=123');
assert.equal(sesionRestablecida.campo.value, 'listarTareas.php');

const recargaCierre = abrirPagina(almacenTareas, { login: true, origen: 'listarTareas.php' });
assert.equal(recargaCierre.campo.value, '');
assert.equal(recargaCierre.campoCierre.value, '1');

const paginas = ['listarTareas.php', 'listarComputos.php', 'listarCuentas.php', 'listarCuentas.php'];
const almacenes = paginas.map((pagina) => recordarPagina(pagina));
const cierreCuentas = abrirPagina(almacenes[3], {
  login: true,
  cierre: true,
  origen: 'listarCuentas.php',
  url: 'login.php?salida=1',
  action: 'login.php'
});
assert.equal(cierreCuentas.campo.value, '');
assert.equal(cierreCuentas.campoCierre.value, '1');
assert.equal(cierreCuentas.direccionLimpia, 'login.php');

for (let indice = 0; indice < 3; indice++) {
  const login = abrirPagina(almacenes[indice], { login: true, activa: true });
  assert.equal(login.campo.value, paginas[indice]);
  assert.equal(login.campoCierre.value, '0');
  assert.equal(login.envios, 0);
}

const ingresoNormal = abrirPagina(almacenes[3], { login: true, activa: true });
assert.equal(ingresoNormal.campo.value, '');
assert.equal(ingresoNormal.campoCierre.value, '1');
assert.equal(ingresoNormal.envios, 0);
ingresoNormal.retorno.guardar('dashboard.php');
assert.equal(ingresoNormal.retorno.esCierreVoluntario(), false);

console.log('Cuatro pestanas: destinos independientes, cierre local y ningun ingreso automatico con sesion activa.');
