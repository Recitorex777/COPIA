<div class="encabezado"><div><h1>Mi cuenta</h1><p class="bajada"><?= e(usuario()['nombre']) ?> · <?= e(NOMBRES_ROL[usuario()['rol']]) ?></p></div></div>
<div class="dos-col">
<form method="post" class="tarjeta form-grid">
  <h2>Cambiar contraseña</h2>
  <?= campo_csrf() ?>
  <label>Contraseña actual <input name="actual" type="password" required autocomplete="current-password"></label>
  <label>Nueva contraseña <input name="nueva" type="password" minlength="10" required autocomplete="new-password"></label>
  <p class="ayuda">Mínimo 10 caracteres. Evita claves comunes, solo números o tu propio usuario.</p>
  <div><button class="btn btn-primario">Cambiar contraseña</button></div>
</form>
<?php if ($respaldos !== null): ?>
<form method="post" class="tarjeta form-grid" id="dos-pasos">
  <h2>Verificación en 2 pasos</h2>
  <?= campo_csrf() ?>
  <p style="margin:0"><span class="chip chip-mini chip-ok">Activa</span> Te quedan <strong><?= $respaldos ?></strong> códigos de respaldo.</p>
  <label>Contraseña actual <input name="actual" type="password" required autocomplete="current-password"></label>
  <?php $sin_codigo = entro_con_respaldo(); ?>
  <label>Código de tu app (o uno de respaldo) <input name="codigo" class="mono" maxlength="14"<?= $sin_codigo ? '' : ' required' ?> autocomplete="one-time-code" spellcheck="false"></label>
  <?php if ($sin_codigo): ?><p class="ayuda">Como entraste con un código de respaldo, para enlazar otro celular puedes dejar el código vacío.</p><?php endif; ?>
  <div class="acciones">
    <button class="btn" name="accion" value="cambiar_celular">Enlazar otro celular</button>
    <button class="btn" name="accion" value="nuevos_codigos">Crear códigos nuevos</button>
  </div>
  <p class="ayuda">El celular anterior deja de servir cuando el nuevo quede enlazado. Al crear códigos nuevos, los anteriores dejan de servir.</p>
</form>
<?php endif; ?>
</div>
