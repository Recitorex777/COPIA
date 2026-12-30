<?php
/**
 * Buscador con escaneo: acepta lector HID (código + Enter), teclado y cámara.
 * Opcionales:
 *   $nombre      nombre del campo GET (por defecto 'q')
 *   $placeholder texto de ayuda
 *   $conservar   claves GET que se mantienen al buscar (filtros activos)
 *   $id          id del input
 *   $autofocus   bool
 *   $sin_form    bool: solo el campo y la cámara, para pantallas que manejan el código con JS
 *   $vivo        id de la zona de resultados: se refresca mientras se escribe (app.js, form[data-vivo])
 * Al leer con la cámara se dispara el evento 'escaneo' en el input; si nadie lo cancela, se envía el formulario.
 */
$nombre = $nombre ?? 'q';
$id = $id ?? 'buscar-' . $nombre;
$conservar = $conservar ?? [];
$placeholder = $placeholder ?? 'Busca por nombre, marca o código';
$autofocus = !empty($autofocus);
$sin_form = !empty($sin_form);
$vivo = (string)($vivo ?? '');
$valor = is_scalar($_GET[$nombre] ?? null) ? (string)$_GET[$nombre] : '';
$campo = function () use ($nombre, $id, $valor, $placeholder, $autofocus, $sin_form) { ?>
  <span class="buscador-campo"><?= icono('buscar') ?><input type="search" id="<?= e($id) ?>" <?= $sin_form ? '' : 'name="' . e($nombre) . '"' ?> value="<?= e($valor) ?>"
         placeholder="<?= e($placeholder) ?>"
         autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="search" <?= $autofocus ? 'autofocus' : '' ?>><span class="buscando" hidden></span></span>
  <button type="button" class="btn btn-camara" data-escaner-camara="<?= e($id) ?>" aria-label="Escanear con la cámara" title="Escanear con la cámara"><?= icono('camara') ?></button>
<?php };
?>
<?php if ($sin_form): ?>
  <div class="buscador-escaneo"><?php $campo(); ?></div>
<?php else: ?>
  <form method="get" class="buscador-escaneo" role="search"<?= $vivo !== '' ? ' data-vivo="' . e($vivo) . '"' : '' ?>>
    <input type="hidden" name="p" value="<?= e(preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'))) ?>">
    <?php foreach ($conservar as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
      <input type="hidden" name="<?= e($k) ?>" value="<?= e($_GET[$k]) ?>">
    <?php endforeach; ?>
    <?php $campo(); ?>
    <button class="btn">Buscar</button>
  </form>
<?php endif; ?>
