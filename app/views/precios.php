<?php $tc = tipo_cambio(); $val = fn($k) => is_scalar($_GET[$k] ?? null) ? (string)$_GET[$k] : ''; ?>
<div class="encabezado"><div><h1>Precios y envíos</h1><p class="bajada">Todo se captura a mano: la app no consulta el dólar ni las tarifas en internet.</p></div></div>
<?php if ($sin_precio || $sin_medidas): ?>
<div class="chips">
  <?php if ($sin_precio): ?><a class="chip" href="?p=inventario&amp;f=sin_precio"><?= number_format($sin_precio) ?> sin precio</a><?php endif; ?>
  <?php if ($sin_medidas): ?><a class="chip" href="?p=inventario&amp;f=sin_medidas"><?= number_format($sin_medidas) ?> sin peso o medidas</a><?php endif; ?>
</div>
<?php endif; ?>
<div class="dos-col">
<section class="tarjeta" id="tipo-cambio">
  <h2>Tipo de cambio</h2>
  <?php if ($tc): ?>
    <div class="stock-hero"><b>$<?= e(number_format($tc, 2) == $tc ? number_format($tc, 2) : sin_ceros(number_format($tc, 4))) ?></b><span class="sutil">pesos por dólar</span></div>
    <p class="ayuda" style="margin:.6rem 0 1.2rem">Lo capturó <?= e(ajuste_app('tipo_cambio_por')) ?> el <?= e(fecha_corta(ajuste_app('tipo_cambio_fecha'))) ?>. No cambia hasta que alguien lo actualice.<?php if ($en_dolares): ?> Al cambiarlo se actualizan los pesos de <?= number_format($en_dolares) ?> <?= $en_dolares === 1 ? 'producto' : 'productos' ?> con precio en dólares.<?php endif; ?></p>
  <?php else: ?>
    <p class="ayuda" style="margin-bottom:1rem">Todavía no hay tipo de cambio. Mientras falte, los precios en dólares no se pueden usar en ventas ni reportes, que van en pesos.</p>
  <?php endif; ?>
  <form method="post" action="?p=precios" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="tipo_cambio">
    <input name="tipo_cambio" inputmode="decimal" autocomplete="off" required placeholder="Ej. 18.50" aria-label="Pesos por dólar">
    <button class="btn btn-primario">Guardar</button>
  </form>
  <?php if ($cambios): ?>
    <h3>Últimos cambios</h3>
    <ul class="datos"><?php foreach ($cambios as $c): ?>
      <li><span class="sutil"><?= e(fecha_corta($c['creado'])) ?></span><span><?= e($c['detalle']) ?></span></li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
</section>

<section class="tarjeta" id="calculadora">
  <h2>Calcular un envío</h2>
  <form method="get" action="#calculadora" class="form-grid">
    <input type="hidden" name="p" value="precios">
    <?php parcial('paquete', ['val' => $val, 'bloqueado' => false]); ?>
    <div data-envio aria-live="polite"><?php if ($calculo): parcial('costos_envio', ['w' => $calculo]); else: ?><p class="ayuda<?= $error_calculo ? ' ayuda-error' : '' ?>"><?= e($error_calculo ?? FALTA_PAQUETE) ?></p><?php endif; ?></div>
    <noscript><button class="btn btn-oscuro">Calcular</button></noscript>
  </form>
</section>
</div>

<section class="tarjeta" id="tarifas">
  <h2>Tarifas de envío</h2>
  <p class="ayuda">Captura el precio <strong>al público</strong> de cada paquetería, en pesos. La app le baja el <?= e(sin_ceros(number_format(descuento_envio(), 2))) ?>% y usa el primer renglón que alcance para el peso que se cobra. Pon el total, con IVA y combustible.</p>
  <p class="ayuda">Si el precio cambia según el destino, escribe la zona con el nombre que quieras (<em>Norte</em>, <em>CDMX</em>) y usa el mismo en todas las paqueterías para compararlas. Sin zona, la tarifa vale para los destinos que no tengan la suya.</p>
  <?php $f = $tarifa_form ?? []; if ($f): ?><div class="aviso <?= $f['ok'] ? 'aviso-ok' : 'aviso-error' ?>" role="<?= $f['ok'] ? 'status' : 'alert' ?>"><?= icono($f['ok'] ? 'ok' : 'aviso') ?><span><?= e($f['mensaje']) ?></span></div><?php endif; ?>
  <form method="post" action="?p=precios" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="tarifa">
    <input name="paqueteria" list="paqueterias" maxlength="60" required placeholder="Paquetería" aria-label="Paquetería" value="<?= e($f['paqueteria'] ?? '') ?>">
    <datalist id="paqueterias"><?php foreach ($paqueterias as $x): ?><option value="<?= e($x) ?>"><?php endforeach; ?></datalist>
    <input name="zona" list="zonas" maxlength="60" autocomplete="off" placeholder="Zona (opcional)" aria-label="Zona de destino; vacío vale para todas" value="<?= e($f['zona'] ?? '') ?>">
    <datalist id="zonas"><?php foreach (zonas_envio() as $x): ?><option value="<?= e($x) ?>"><?php endforeach; ?></datalist>
    <input name="hasta_kg" value="<?= e($f['hasta_kg'] ?? '') ?>"<?= $f ? ' data-enfocar' : '' ?> inputmode="decimal" autocomplete="off" required placeholder="Hasta (kg)" aria-label="Hasta cuántos kilos">
    <input name="costo" value="<?= e($f['costo'] ?? '') ?>" inputmode="decimal" autocomplete="off" required placeholder="Precio al público" aria-label="Precio al público en pesos">
    <button class="btn btn-primario">Agregar</button>
  </form>
  <div class="tabla-scroll"><table class="tabla">
    <thead><tr><th>Paquetería</th><th class="num">Hasta</th><th class="num">Tu precio</th><th></th></tr></thead>
    <tbody>
    <?php if (!$tarifas): ?><tr><td colspan="4" class="vacio">Sin tarifas todavía. Ejemplo: Estafeta, hasta 1 kg, y su precio al público.</td></tr><?php endif; ?>
    <?php foreach ($tarifas as $t): $kg = sin_ceros($t['hasta_kg']); ?>
      <tr><td><?= e($t['paqueteria']) ?><small class="sutil bloque"><?= $t['zona'] === '' ? 'Todas las zonas' : e($t['zona']) ?></small></td><td class="num"><?= e($kg) ?> kg</td><td class="num"><strong>$<?= e(number_format(con_descuento_envio($t['precio']), 2)) ?></strong><small class="sutil bloque">Público $<?= e(number_format((float)$t['precio'], 2)) ?></small></td>
        <td class="der"><form method="post" action="?p=precios" class="en-linea" data-confirmar="¿Quitar <?= e(nombre_tarifa($t['paqueteria'], $t['zona'])) ?> hasta <?= e($kg) ?> kg?" data-si="Quitar"><?= campo_csrf() ?><input type="hidden" name="accion" value="quitar_tarifa"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="link-rojo">Quitar</button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($destinos = destinos_envio()): ?>
  <h3>Zona habitual</h3>
  <p class="ayuda">Es la que sale elegida al calcular un envío y la que usa el Excel. Ponle la zona a la que más envías.</p>
  <form method="post" action="?p=precios" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="zona_habitual">
    <select name="zona" autocomplete="off" aria-label="Zona habitual" style="max-width:16em"><?php foreach ($destinos as $z): ?><option value="<?= e($z) ?>" <?= $z === zona_habitual() ? 'selected' : '' ?>><?= e(nombre_destino($z)) ?></option><?php endforeach; ?></select>
    <button class="btn">Guardar zona</button>
  </form>
  <?php endif; ?>
  <h3>Descuento sobre el precio al público</h3>
  <p class="ayuda">Se aplica a todas las paqueterías. Con 0 se usa el precio al público tal cual.</p>
  <form method="post" action="?p=precios" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="descuento">
    <input name="descuento" inputmode="decimal" autocomplete="off" required value="<?= e(sin_ceros(number_format(descuento_envio(), 2))) ?>" aria-label="Descuento en porcentaje" style="max-width:9em">
    <button class="btn">Guardar %</button>
  </form>
  <h3>Peso volumétrico</h3>
  <p class="ayuda">Largo × ancho × alto (cm) ÷ divisor. Lo más común es 5,000; confírmalo en tu contrato.</p>
  <form method="post" action="?p=precios" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="divisor">
    <input name="divisor" type="number" min="1000" max="10000" required value="<?= divisor_volumetrico() ?>" aria-label="Divisor" style="max-width:9em">
    <button class="btn">Guardar divisor</button>
  </form>
</section>
