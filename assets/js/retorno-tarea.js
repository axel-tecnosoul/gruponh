function cargarEstadoAlVolver(settings) {
    if (!new URLSearchParams(window.location.search).has('volver_tarea')) {
        return null;
    }
    try {
        const clave = 'DataTables_' + settings.sInstance + '_' + location.pathname;
        return JSON.parse(sessionStorage.getItem(clave));
    } catch (error) {
        console.warn('No se pudo recuperar el listado.', error);
        return null;
    }
}

function restaurarListadoTarea() {
    const tabla = this.api();
    if (!new URLSearchParams(window.location.search).has('volver_tarea')) {
        return;
    }
    tabla.columns().every(function() {
        const pie = this.footer();
        if (pie) {
            $('input', pie).val(this.search());
        }
    });
    const seleccionado = sessionStorage.getItem('seleccion_tarea_' + location.pathname);
    if (seleccionado) {
        tabla.rows().every(function() {
            const datos = this.data();
            const indice = Number(location.pathname.endsWith('listarProyectos.php') || location.pathname.endsWith('listarProyectosBasico.php'));
            if (String(datos[indice]) === seleccionado) {
                $(this.node()).find('td').first().trigger('click');
            }
        });
    }
}

$(document).on('click', '#link_ver_tarea', function() {
    const fila = $('#dataTables-example666 tbody tr.selected');
    if (fila.length === 1) {
        const datos = $('#dataTables-example666').DataTable().row(fila).data();
        const proyecto = location.pathname.includes('listarProyectos');
        const indice = Number(proyecto);
        sessionStorage.setItem('seleccion_tarea_' + location.pathname, String(datos[indice]));
    }
});
