<?php
/** Verificación en dos pasos: activar (con la clave en texto y el enlace otpauth://) o cambiar de celular. */
?>
<div class="encabezado"><div><h1>Verificación en dos pasos</h1><?php if (!$sin_menu): ?><p><a class="link" href="?p=cuenta">‹ Mi cuenta</a></p><?php endif; ?>
  <p class="bajada">Además de la contraseña, al entrar se pide un código de 6 dígitos de una app del celular (Google Authenticator, Microsoft Authenticator…).</p></div></div>

<?php if ($codigos): ?>
<section class="tarjeta" style="max-width:640px">
  <h2>Tus códigos de respaldo</h2>
  <p>Guárdalos en un lugar seguro (no en este celular). Cada uno sirve <strong>una sola vez</strong> si pierdes el celular. No se vuelven a mostrar.</p>
  <ul class="lista-simple mono"><?php foreach ($codigos as $c): ?><li><?= e($c) ?></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>

<?php if ($activo && $clave === ''): ?>
<section class="tarjeta" style="max-width:640px">
  <h2>Activa</h2>
  <p>Al entrar se te pide el código de la app. Te quedan <strong><?= (int)$restantes ?></strong> códigos de respaldo sin usar.</p>
  <form method="post" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="cambiar">
    <?php parcial('reautenticar'); ?>
    <button class="btn">Cambiar de celular (y códigos de respaldo nuevos)</button>
  </form>
  <p class="sutil">¿Perdiste el celular y los códigos? El administrador principal puede quitarla desde Menú → Usuarios.</p>
</section>
<?php if (!$obligatorio): ?>
<section class="tarjeta" style="max-width:640px">
  <h2>Desactivar</h2>
  <p class="sutil">Al entrar ya solo se pedirá la contraseña. Para desactivarla escribe tu contraseña y un código de la app (o uno de respaldo).</p>
  <form method="post" class="form-grid" data-confirmar="¿Desactivar la verificación en dos pasos?" data-detalle="Tu cuenta queda protegida solo con la contraseña.">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="desactivar">
    <label>Tu contraseña <input type="password" name="confirmar_pass" required autocomplete="current-password"></label>
    <label>Código de la app o de respaldo <input name="codigo" required autocomplete="one-time-code" maxlength="11" placeholder="123456"></label>
    <div><button class="btn btn-peligro">Desactivar</button></div>
  </form>
</section>
<?php endif; ?>
<?php else: ?>
<section class="tarjeta form-grid" style="max-width:640px">
  <?php if ($obligatorio && !$activo): ?>
    <div class="aviso aviso-aviso" role="status">Tu cuenta es de administrador: antes de usar el sistema, activa la verificación en dos pasos.</div>
  <?php endif; ?>
  <h2>1. Agrega la cuenta en la app del celular</h2>
  <p>En el celular, toca este enlace (abre la app de códigos): <a class="mono" href="<?= e($uri) ?>">Agregar a la app</a></p>
  <p>O en la app elige "Escribir una clave" y escribe:</p>
  <p class="mono fuerte" style="font-size:1.2rem;letter-spacing:.1em"><?= e(trim(chunk_split($clave, 4, ' '))) ?></p>
  <p class="sutil">Tipo: basada en el tiempo · 6 dígitos · cada 30 segundos.</p>
  <h2>2. Escribe el código que muestra la app</h2>
  <form method="post" class="fila-form">
    <?= campo_csrf() ?><input type="hidden" name="accion" value="activar">
    <input name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required placeholder="123456" aria-label="Código de 6 dígitos">
    <button class="btn btn-primario">Activar</button>
  </form>
</section>
<?php endif; ?>
<?php if ($sin_menu): ?><form method="post" action="?p=salir"><?= campo_csrf() ?><button class="btn">Salir</button></form><?php endif; ?>
