<?php /* Resultado de un envío. $w = peso_envio(); los costos solo salen para quien ve precios. */
$zona = puede('precios') ? zona_elegida() : '';
$costos = puede('precios') ? costos_envio($w['cobrable'], $zona) : [];
$descuento = descuento_envio(); ?>
<ul class="datos">
  <li><span>Peso real</span><strong><?= e(sin_ceros(number_format($w['real'], 3))) ?> kg</strong></li>
  <li><span>Peso volumétrico</span><strong><?= e(sin_ceros(number_format($w['volumetrico'], 3))) ?> kg</strong></li>
  <li><span>Peso que se cobra (el mayor)</span><strong><?= e(sin_ceros(number_format($w['cobrable'], 3))) ?> kg</strong></li>
</ul>
<?php if ($costos): ?>
<ul class="datos envios">
  <?php foreach ($costos as $c): ?>
    <li><span><?= e($c['paqueteria']) ?> <small class="sutil">hasta <?= e(sin_ceros(number_format($c['hasta_kg'], 3))) ?> kg</small></span>
      <span class="envio-precio"><?php if ($c['publico'] != $c['precio']): ?><small class="sutil">Público <?= e(dinero($c['publico'])) ?></small> <?php endif; ?><strong><?= e(dinero($c['precio'])) ?></strong></span></li>
  <?php endforeach; ?>
</ul>
<?php if ($descuento > 0 || zonas_envio()): ?><p class="ayuda"><?= $descuento > 0 ? 'Precio al público menos ' . e(sin_ceros(number_format($descuento, 2))) . '%' : 'Precio al público' ?><?= $zona !== '' ? ', enviando a <strong>' . e($zona) . '</strong>' : (zonas_envio() ? ', con las tarifas sin zona' : '') ?>.</p><?php endif; ?>
<?php elseif (puede('precios')): ?>
  <p class="ayuda"><?= tarifas_envio() ? 'Ninguna tarifa' . ($zona !== '' ? ' para ' . e($zona) : (zonas_envio() ? ' sin zona' : '')) . ' llega a ese peso. Agrega una' : 'Todavía no hay tarifas. Captúralas' ?> en <a href="?p=precios#tarifas">Precios y envíos</a>.</p>
<?php endif; ?>
