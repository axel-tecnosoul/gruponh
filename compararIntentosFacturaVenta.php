<?php
if (empty($revision) || empty($puedeRecuperar)) {
  return;
} ?>
<div class="modal fade" id="modalResolverCAE" tabindex="-1" role="dialog" aria-labelledby="tituloResolverCAE" aria-hidden="true">
  <div class="modal-dialog modal-xl" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="tituloResolverCAE">Asignar CAE <?=escaparHtml($revision['cae'])?></h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar"><span aria-hidden="true">×</span></button>
      </div>
      <form method="post" action="reintentarFacturaVentaARCA.php">
        <div class="modal-body">
          <p>Asigne el comprobante autorizado a una sola factura. Si la venta emitida requiere una corrección, podrá generar la nota de crédito desde el circuito habitual.</p>
          <input type="hidden" name="csrf_token" value="<?=escaparHtml($_SESSION['csrf_factura_arca'])?>">
          <input type="hidden" name="id_factura" value="<?=$id?>">
          <input type="hidden" name="huella" value="<?=escaparHtml($revision['huella'])?>">
          <div class="table-responsive">
            <table class="display table table-sm" id="tablaCompararIntentos">
              <thead>
                <tr>
                  <th scope="col">Dato</th><?php
                  foreach ($revision['filas'] as $fila) { ?>
                    <th scope="col">Factura <a href="verFacturaVenta.php?id=<?=(int)$fila['factura']?>" target="_blank" rel="noopener">#<?=(int)$fila['factura']?></a></th><?php
                  } ?>
                </tr>
              </thead>
              <tbody><?php
                foreach (['proyecto' => 'Proyecto', 'certificados' => 'Certificados', 'descripcion' => 'Descripción', 'usuario' => 'Usuario', 'fecha' => 'Fecha de carga', 'total' => 'Total'] as $clave => $etiqueta) { ?>
                  <tr>
                    <th scope="row"><?=escaparHtml($etiqueta)?></th><?php
                    foreach ($revision['filas'] as $fila) {
                      if ($clave === 'total') { ?>
                        <td class="text-right"><?=escaparHtml($fila['moneda'])?> <?=number_format((float)$fila['total'], 2, ',', '.')?></td><?php
                      } elseif ($clave === 'fecha') { ?>
                        <td><?=date('d/m/Y H:i:s', strtotime($fila['fecha']))?></td><?php
                      } else { ?>
                        <td><?=escaparHtml($fila[$clave] ?? '—')?></td><?php
                      }
                    } ?>
                  </tr><?php
                } ?>
                <tr>
                  <th scope="row">Decisión</th><?php
                  foreach ($revision['filas'] as $intento => $fila) { ?>
                    <td>
                      <label class="sr-only" for="decisionIntento<?=(int)$intento?>">Acción para la factura <?=(int)$fila['factura']?></label>
                      <select required class="form-control" id="decisionIntento<?=(int)$intento?>" name="acciones[<?=(int)$intento?>]">
                        <option value="">Seleccionar</option>
                        <option value="asignar">Asignar el CAE existente</option>
                        <option value="emitir">Emitir con otro número</option>
                        <option value="descartar">Descartar este intento</option>
                      </select>
                    </td><?php
                  } ?>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-dismiss="modal">Dejar pendiente</button>
          <button type="submit" class="btn btn-primary">Aplicar decisiones</button>
        </div>
      </form>
    </div>
  </div>
</div>
