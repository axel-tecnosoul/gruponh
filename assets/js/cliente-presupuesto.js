$(function() {
    const nombre = document.getElementById('cliente_origen');
    if (!nombre) {
        return;
    }

    const cuenta = $('#id_cuenta');
    const adjudicado = $('#adjudicado');
    const aviso = document.getElementById('aviso_adjudicacion');
    let nombrePotencial = nombre.value;

    function actualizarCliente() {
        const sinCuenta = !cuenta.val();
        if (!sinCuenta && !nombre.disabled) {
            nombrePotencial = nombre.value;
            nombre.value = '';
        } else if (sinCuenta && nombre.disabled) {
            nombre.value = nombrePotencial;
        }
        const historico = nombre.dataset.historico === '1' && nombre.value.trim() === nombre.defaultValue.trim();
        const faltaCuenta = sinCuenta && adjudicado.val() === '1' && !historico;
        const invalida = cuenta.find('option:selected').attr('data-invalida') === '1';
        $('#origen_vinculado').toggle(!sinCuenta);
        nombre.disabled = !sinCuenta;
        nombre.required = sinCuenta && !faltaCuenta;
        nombre.setCustomValidity('');
        if (sinCuenta && !faltaCuenta && !nombre.value.trim()) {
            nombre.setCustomValidity(nombre.dataset.aviso);
        }
        aviso.hidden = !faltaCuenta && !invalida;
        $('#cliente_sin_cuenta').toggle(sinCuenta && aviso.hidden && !historico);
    }

    cuenta.add(adjudicado).on('change', actualizarCliente);
    nombre.addEventListener('input', actualizarCliente);
    nombre.form.addEventListener('submit', function(evento) {
        actualizarCliente();
        if (!aviso.hidden) {
            evento.preventDefault();
            aviso.scrollIntoView({block: 'center'});
            cuenta.trigger('focus');
        }
    });
    actualizarCliente();
});
