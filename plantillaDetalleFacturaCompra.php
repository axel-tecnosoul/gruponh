<template id="plantilla-detalle-factura-compra">
  <tr>
    <td class="detalle-numero"></td>
    <td class="detalle-concepto"></td>
    <td class="detalle-descripcion"></td>
    <td class="detalle-imputaciones"></td>
    <td class="detalle-precio text-right"></td>
    <td class="detalle-descuento text-right"></td>
    <td class="subtotal-detalle text-right"></td>
    <td class="detalle-acciones">
      <a href="#" class="detalle-editar" title="Modificar"><img src="img/icon_modificar.png" width="24" height="25" alt="Modificar"></a>
      <a href="#" class="detalle-quitar" title="Eliminar"><img src="img/icon_baja.png" width="24" height="25" alt="Eliminar"></a>
    </td>
  </tr>
</template>
<template id="plantilla-imputaciones-factura-compra">
  <table class="table table-sm table-borderless mb-0 imputaciones-factura-compra">
    <colgroup>
      <col class="imputacion-concepto-col">
      <col class="imputacion-cantidad-col">
      <col class="imputacion-precio-col">
      <col class="imputacion-subtotal-col">
    </colgroup>
    <thead>
      <tr>
        <th>Concepto</th>
        <th class="text-right">Cant.</th>
        <th class="text-right">Precio</th>
        <th class="text-right">Subtotal</th>
      </tr>
    </thead>
    <tbody></tbody>
  </table>
</template>
<template id="plantilla-imputacion-factura-compra">
  <tr>
    <td class="imputacion-concepto"></td>
    <td class="imputacion-cantidad text-right"></td>
    <td class="imputacion-precio text-right"></td>
    <td class="imputacion-subtotal text-right"></td>
  </tr>
</template>
