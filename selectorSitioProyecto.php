<div class="form-group row"><?php
    if ($bloqueoSitio !== '') { ?>
        <span class="col-sm-3 col-form-label">Sitio</span>
        <div class="col-sm-9">
            <input type="hidden" name="id_sitio" value="<?=$idSeleccionado?>">
            <span class="form-control-plaintext"><?=escaparHtml($sitioFijo)?></span>
            <small class="form-text text-muted"><?=escaparHtml($ayudaSitio)?></small>
        </div><?php
    } else { ?>
        <label class="col-sm-3 col-form-label" for="id_sitio">Sitio(*)</label>
        <div class="col-sm-9">
            <select name="id_sitio" id="id_sitio" class="js-example-basic-single col-sm-12" autofocus required>
                <option value="">Seleccione...</option><?php
                foreach ($sitiosDisponibles as $opcion) { ?>
                    <option value="<?=(int)$opcion['id']?>"<?php
                    if ((int)$opcion['id'] === $idSeleccionado) { ?> selected<?php
                    } ?>><?=escaparHtml(descripcionSitioProyecto($opcion))?></option><?php
                } ?>
            </select>
            <small class="form-text text-muted"><?=escaparHtml($ayudaSitio)?></small>
        </div><?php
    } ?>
</div>
