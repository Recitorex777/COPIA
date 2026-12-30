<?php
/** El Menú: todo lo que no es botón grande, por su nombre y en grupos (opciones_menu). Se abre con el botón "Menú" (app.js). */
$fila = function (string $url, string $texto, string $ico, string $nota = '', bool $activo = false, string $contador = '') use ($contadores, $num) {
    $n = $contador !== '' ? (int)($contadores[$contador] ?? 0) : 0; ?>
    <a href="<?= e($url) ?>" class="hoja-item<?= $activo ? ' activo' : '' ?>"<?= $activo ? ' aria-current="page"' : '' ?>>
      <?= icono($ico) ?><span><?= e($texto) ?><?php if ($nota !== ''): ?><small><?= e($nota) ?></small><?php endif; ?></span>
      <?php if ($contador !== ''): ?><b class="globo" data-contador="<?= e($contador) ?>"<?= $n ? '' : ' hidden' ?>><?= $n ? $num($n) : '' ?></b><?php endif; ?>
    </a>
<?php };
$grupos = opciones_menu(); ?>
<dialog class="hoja<?= count($grupos) < 2 ? ' hoja-chica' : '' ?>" id="menu-mas" aria-label="Menú">
  <div class="hoja-quien">
    <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(trim((string)$u['nombre']), 0, 1))) ?></span>
    <div><strong><?= e($u['nombre']) ?></strong><small><?= e(nombre_rol($u)) ?> · <?= e($u['usuario']) ?></small></div>
    <button type="button" class="icono-btn" data-cerrar-menu aria-label="Cerrar el menú"><?= icono('x') ?></button>
  </div>
  <?php if ($grupos): ?>
  <nav class="hoja-grupos" aria-label="Más opciones">
    <?php foreach ($grupos as $grupo => $ops): ?>
      <section>
        <h2><?= e($grupo) ?></h2>
        <div class="hoja-grupo">
          <?php foreach ($ops as $o) $fila($o['url'], $o['texto'], $o['icono'], $o['nota'], $o['texto'] === $opcion_menu, in_array($o['pagina'], ['alertas', 'integraciones'], true) ? $o['pagina'] : ''); ?>
        </div>
      </section>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <h2>Tu cuenta</h2>
  <div class="hoja-grupo hoja-cuenta">
    <?php $fila('?p=cuenta', 'Mi cuenta y contraseña', 'cuenta', '', $pagina === 'cuenta'); ?>
    <?php $fila('?p=guia', 'Guía de inicio', 'guia', '', $pagina === 'guia'); ?>
    <button type="button" class="hoja-item" data-tema-toggle><?= icono('luna', 'ico-luna') . icono('sol', 'ico-sol') ?><span data-tema-txt>Modo oscuro</span></button>
    <form method="post" action="?p=salir"><?= campo_csrf() ?><button class="hoja-item hoja-peligro"><?= icono('salir') ?><span>Cerrar sesión</span></button></form>
  </div>
  <a class="hoja-pie" href="?p=ajustes">Ver para qué sirve cada opción</a>
</dialog>
