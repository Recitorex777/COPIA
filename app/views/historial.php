<?php
$opciones_usuario = [];
foreach ($usuarios as $u) $opciones_usuario[(int)$u['id']] = $u['nombre'];
?>
<div class="titulo-fila">
  <h1><?= !empty($solo_mio) ? 'Mi historial' : 'Historial de movimientos' ?></h1>
  <div class="acciones"><a class="btn" href="<?= e(url_pagina(['csv' => '1', 'pag' => null])) ?>">Descargar CSV</a></div>
</div>
<?php if (!empty($solo_mio)): ?><p class="sutil">Solo lo que tú registraste. Los movimientos no se borran ni se editan.</p><?php else: ?>
<p class="sutil">Quién sacó qué, cuándo y para qué venta. Los movimientos no se borran. Del <?= e(date('d/m/Y', strtotime($desde))) ?> al <?= e(date('d/m/Y', strtotime($hasta))) ?>.</p><?php endif; ?>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => ['desde', 'hasta', 'tipo', 'usuario', 'canal', 'vendedor'], 'placeholder' => 'Todos — escanea o busca (producto, folio o referencia)']); ?>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => [
      ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => $desde],
      ['nombre' => 'hasta', 'etiqueta' => 'Hasta', 'tipo' => 'fecha', 'valor' => $hasta],
      ['nombre' => 'tipo', 'etiqueta' => 'Movimiento', 'opciones' => array_map(fn($x) => $x[0], FILTRO_MOVIMIENTO_HISTORIAL)],
      ['nombre' => 'canal', 'etiqueta' => 'Canal', 'opciones' => todos_lista('canal')],
      ['nombre' => 'vendedor', 'etiqueta' => 'Vendedor', 'opciones' => todos_lista('trabajador')],
      ...(!empty($solo_mio) ? [] : [['nombre' => 'usuario', 'etiqueta' => 'Quién sacó o registró', 'opciones' => $opciones_usuario]]),
  ]]); ?>
</div>

<?php if ($chequeos): ?>
  <div class="chips"><span class="sutil" style="align-self:center">Verificaciones en el periodo:</span>
  <?php foreach ($chequeos as $c): ?>
    <span class="chip <?= $c['resultado'] === 'ok' ? 'chip-ok' : 'chip-rojo' ?>"><?= e(['ok' => 'Correctas', 'no_coincide' => 'No coincidieron', 'no_encontrado' => 'Códigos no registrados'][$c['resultado']]) ?>: <?= (int)$c['n'] ?></span>
  <?php endforeach; ?></div>
<?php endif; ?>

<?php parcial('tabla_movimientos', ['movimientos' => $rows, 'vacio_titulo' => 'Sin movimientos.', 'vacio_texto' => 'No hay registros en ese periodo con esos filtros.']); ?>
<?php parcial('paginacion', ['pg' => $pg]); ?>
