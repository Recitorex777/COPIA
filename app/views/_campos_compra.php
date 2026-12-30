<?php
/**
 * Costo, precio y colchón del producto (alta y edición).
 *   $valores     el producto, o lo que se escribió: ['costo', 'precio', 'moneda', 'colchon_global']
 *   $dis         'disabled' o ''
 *   $precio_obligatorio  true en el alta
 * Costo y precio solo los ven y editan admin y compras (permiso 'costos').
 */
$dis = $dis ?? '';
?>
<?php if (puede('costos')): ?>
  <label>Costo <span class="sutil">(opcional)</span>
    <input name="costo" inputmode="decimal" maxlength="12" class="campo-dinero" placeholder="0.00" value="<?= e((string)($valores['costo'] ?? '')) ?>" <?= $dis ?>>
    <small class="ayuda">Lo que te cuesta cada pieza. Solo lo ven administración y compras.</small>
  </label>
  <?php /* El precio va en la moneda en que se captura; ventas y reportes usan siempre pesos (ver app/envios.php). */
    $moneda = (string)($valores['moneda'] ?? moneda_de($valores)); $tc = tipo_cambio();
    $monto = isset($valores['moneda']) ? ($valores['precio'] ?? '') : ($moneda === 'USD' ? $valores['precio_usd'] : ($valores['precio'] ?? ''));
    $otra = isset($valores['id']) ? en_monedas($valores)[$moneda === 'USD' ? 'MXN' : 'USD'] : null; ?>
  <label>Precio de venta<?php if (!empty($precio_obligatorio)): ?> <span class="rojo">*</span><?php endif; ?>
    <span class="precio-moneda">
      <input name="precio" inputmode="decimal" maxlength="14" autocomplete="off" class="campo-dinero" placeholder="0.00" value="<?= e((string)$monto) ?>" <?= !empty($precio_obligatorio) ? 'required' : '' ?> <?= $dis ?>>
      <select name="moneda" aria-label="Moneda del precio" <?= $dis ?>><?php foreach (['MXN' => 'Pesos', 'USD' => 'Dólares'] as $k => $t): ?><option value="<?= $k ?>" <?= $moneda === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
    </span>
    <small class="ayuda"><?php if ($otra !== null && $tc): ?>Equivale a <strong><?= e(dinero($otra, $moneda === 'USD' ? 'MXN' : 'USD')) ?></strong> con el dólar a <?= e(sin_ceros(number_format($tc, 4))) ?>.<?php elseif (!$tc): ?>Para usar dólares captura antes el <a href="?p=precios">tipo de cambio</a>.<?php else: ?>El dólar está a <?= e(sin_ceros(number_format($tc, 4))) ?> pesos. Se usa en ventas y reportes.<?php endif; ?></small>
  </label>
<?php endif; ?>
<label>Colchón para publicaciones <span class="sutil">(opcional)</span>
  <input name="colchon_global" type="number" min="0" max="100000" inputmode="numeric" placeholder="0" value="<?= (int)($valores['colchon_global'] ?? 0) ?: '' ?>" <?= $dis ?>>
  <small class="ayuda">Piezas que no se publican en Mercado Libre ni en la página. Con 1, la última pieza no se ofrece: protege contra vender dos veces la misma.</small>
</label>
