<div class="form-group mb-0">
    <label for="id_empresa" class="mr-2">Empresa</label>
    <select name="id_empresa" id="id_empresa" class="js-example-basic-single form-control">
        <option value="">Todas</option><?php
        foreach ($empresasFiltro as $empresaFiltro) { ?>
            <option value="<?=(int)$empresaFiltro['id']?>"<?php
            if ($empresaSeleccionada === (int)$empresaFiltro['id']) { ?> selected<?php
            } ?>><?=escaparHtml($empresaFiltro['empresa'])?></option><?php
        } ?>
    </select>
</div>
