<?php
/** Campo de contraseña para acciones de alto impacto: solo aparece si no se confirmó en los últimos 10 minutos. Opcional: $opcional (no obligatorio). */
if (!reautenticado_reciente()): ?>
<input type="password" name="confirmar_pass" <?= empty($opcional) ? 'required' : '' ?> autocomplete="current-password" maxlength="200"
  placeholder="<?= empty($opcional) ? 'Tu contraseña para confirmar' : 'Tu contraseña (solo si cambias el rol)' ?>" aria-label="Tu contraseña para confirmar" class="campo-reauth">
<?php endif;
