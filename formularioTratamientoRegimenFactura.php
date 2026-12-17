<?php
$claseCampoTributo = 'form-group row d-none';
$claseEtiquetaTributo = 'col-sm-3 col-form-label';
$claseControlTributo = 'col-sm-9';
if (!empty($tratamientoRegimenEnFila)) {
    $claseCampoTributo = 'col-md-6 col-xl-3 mb-2 d-none';
    $claseEtiquetaTributo = 'col-form-label';
    $claseControlTributo = '';
} ?>
<div class="<?=escaparHtml($claseCampoTributo)?>" id="campoTipoTributoRegimen">
  <label class="<?=escaparHtml($claseEtiquetaTributo)?>" for="tipoTributoRegimen">Tipo de tributo ARCA(*)</label>
  <div class="<?=escaparHtml($claseControlTributo)?>">
    <select id="tipoTributoRegimen" name="codigo_tributo_arca" class="form-control" disabled>
      <option value="">Seleccione...</option><?php
      foreach ($tiposTributoRegimenFactura as $codigo => $descripcion) {
        if ($codigo !== 0) { ?>
          <option value="<?=$codigo?>"><?=escaparHtml($descripcion)?></option><?php
        }
      } ?>
    </select>
    <input type="hidden" id="huellaTipoTributoRegimen" name="huella_clasificacion" disabled>
  </div>
</div>
<script>
window.tratamientoRegimenFactura = (function() {
  var datos = <?=json_encode($datosRegimenesFormularioArca, JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
  var elecciones = {};
  function selector() {
    return document.getElementById('ret_regimen') || document.getElementById('id_regimen');
  }
  function mostrar() {
    var control = selector();
    var dato = datos[control.value];
    var pendiente = Boolean(dato && dato.codigo === null);
    var tipo = document.getElementById('tipoTributoRegimen');
    document.getElementById('campoTipoTributoRegimen').classList.toggle('d-none', !pendiente);
    tipo.disabled = !pendiente;
    tipo.required = pendiente && control.name === 'id_regimen';
    tipo.value = '';
    if (pendiente) {
      var propuesto = elecciones[control.value];
      if (propuesto === undefined) {
        propuesto = dato.sugerido;
      }
      if (propuesto !== null && Number(propuesto) > 0) {
        tipo.value = String(propuesto);
      }
    }
    var huella = document.getElementById('huellaTipoTributoRegimen');
    huella.disabled = !pendiente;
    huella.value = '';
    if (dato) {
      huella.value = dato.huella;
    }
  }
  function leer(id) {
    var dato = datos[id];
    if (!dato) {
      throw new Error('El régimen ya no está disponible. Actualice la factura.');
    }
    var codigo = dato.codigo;
    if (codigo === null) {
      codigo = document.getElementById('tipoTributoRegimen').value;
      if (!codigo) {
        throw new Error('Seleccione el tipo de tributo ARCA de la percepción.');
      }
      elecciones[id] = codigo;
    }
    return {codigo_tributo_arca: codigo, huella_clasificacion: dato.huella};
  }
  document.addEventListener('DOMContentLoaded', function() {
    jQuery(selector()).on('change.tratamientoRegimen', mostrar);
    mostrar();
  });
  return {leer: leer};
})();
</script>
