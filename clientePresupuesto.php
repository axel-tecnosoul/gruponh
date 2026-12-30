<?php
$idCliente = (int)($data['id_cuenta'] ?? 0);
$nombreOrigen = trim((string)($data['cliente_origen'] ?? ''));
$cuentaNoDisponible = $idCliente > 0 && !isset($clientes[$idCliente]);
$nombreCuenta = $clientes[$idCliente] ?? '';
if ($cuentaNoDisponible) {
    $nombreCuenta = 'Cuenta #' . $idCliente . ' · No disponible como cliente activo';
}
if (!$clienteEditable) {
    $nombreCliente = $nombreCuenta;
    if ($nombreCliente === '') {
        $nombreCliente = $nombreOrigen;
    }
    if ($nombreCliente === '') {
        $nombreCliente = 'Sin cuenta';
    } ?>
    <div class="form-group row">
        <span class="col-sm-3 col-form-label">Cliente</span>
        <div class="col-sm-9">
            <p class="form-control-plaintext mb-0"><?=escaparHtml($nombreCliente)?></p><?php
            if ($nombreOrigen !== '' && $nombreOrigen !== $nombreCliente) { ?>
                <small class="form-text text-muted">Cliente de origen · <?=escaparHtml($nombreOrigen)?></small><?php
            } ?>
        </div>
    </div><?php
} else { ?>
    <div class="form-group row">
        <label class="col-sm-3 col-form-label" for="id_cuenta">Cliente(*)</label>
        <div class="col-sm-9">
            <div class="row no-gutters align-items-center">
                <div class="col-md">
                    <select name="id_cuenta" id="id_cuenta" class="js-example-basic-single" style="width: 100%">
                        <option value="">Buscar cliente existente...</option><?php
                        if ($cuentaNoDisponible) { ?>
                            <option value="<?=$idCliente?>" selected data-invalida="1"><?=escaparHtml($nombreCuenta)?></option><?php
                        }
                        foreach ($clientes as $idOpcion => $nombreOpcion) { ?>
                            <option value="<?=(int)$idOpcion?>"<?php
                            if ((int)$idOpcion === $idCliente) { ?> selected<?php
                            } ?>><?=escaparHtml($nombreOpcion)?></option><?php
                        } ?>
                    </select>
                </div>
                <span class="col-md-auto px-2 text-center">o</span>
                <div class="col-md">
                    <label class="sr-only" for="cliente_origen">Nombre del cliente potencial</label>
                    <input class="form-control" type="text" id="cliente_origen" name="cliente_origen" value="<?=escaparHtml($nombreOrigen)?>" placeholder="Nombre del cliente potencial" data-historico="<?=(int)$conservarAdjudicacion?>" data-aviso="<?=escaparHtml(AVISO_NOMBRE_CLIENTE)?>">
                </div>
            </div><?php
            if ($nombreOrigen !== '') { ?>
                <small id="origen_vinculado" class="form-text text-muted">Cliente de origen · <?=escaparHtml($nombreOrigen)?></small><?php
            } ?>
            <small id="cliente_sin_cuenta" class="form-text text-muted">El nombre se guarda solo en el presupuesto. Para adjudicar, seleccioná una cuenta de cliente activa.</small>
            <small id="aviso_adjudicacion" class="form-text text-danger" role="alert" hidden><?=escaparHtml(AVISO_ADJUDICAR_CLIENTE)?></small>
        </div>
    </div><?php
}
