<?php /* La entrada no muestra nada de la empresa (nombre, logo ni iniciales): solo la plataforma. */ ?>
<div class="acceso">
  <div class="acceso-marca">
    <span class="marca-sello" aria-hidden="true"><?= icono('codigo') ?></span>
    <h1><?= e(sistema_nombre()) ?></h1>
    <p>Entra con tu usuario y contraseña.</p>
  </div>
  <?php if (!empty($segundo_paso)): ?>
  <form method="post" class="tarjeta form-grid">
    <?= campo_csrf() ?>
    <?php if ($error): ?><div class="aviso aviso-error" role="alert"><?= icono('aviso') ?><span><?= e($error) ?></span></div><?php endif; ?>
    <label>Código de verificación <input name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required autofocus
      placeholder="6 dígitos de la app"></label>
    <p class="ayuda">Ábrelo en la app de códigos del celular. Si no la tienes a la mano, usa uno de tus códigos de respaldo (sirve una sola vez).</p>
    <button class="btn btn-primario btn-grande">Entrar</button>
    <button class="btn" name="cancelar" value="1" formnovalidate>Entrar con otra cuenta</button>
  </form>
  <?php else: ?>
  <form method="post" class="tarjeta form-grid">
    <?= campo_csrf() ?>
    <?php if ($error): ?><div class="aviso aviso-error" role="alert"><?= icono('aviso') ?><span><?= e($error) ?></span></div><?php endif; ?>
    <label>Usuario <input name="usuario" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></label>
    <label>Contraseña <input name="pass" type="password" autocomplete="current-password" required></label>
    <button class="btn btn-primario btn-grande">Entrar</button>
  </form>
  <?php endif; ?>
</div>
