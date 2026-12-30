<?php /* Campos de peso y medidas. $val($campo) da el valor; $bloqueado agrega disabled. */ ?>
<div class="form-grid form-4">
  <label>Peso (kg) <input name="peso_kg" inputmode="decimal" autocomplete="off" placeholder="1.25" value="<?= e($val('peso_kg')) ?>"<?= $bloqueado ? ' disabled' : '' ?>></label>
  <?php foreach (MEDIDAS as $k => $t): ?>
    <label><?= $t ?> (cm) <input name="<?= $k ?>" inputmode="decimal" autocomplete="off" value="<?= e($val($k)) ?>"<?= $bloqueado ? ' disabled' : '' ?>></label>
  <?php endforeach; ?>
</div>
<?php if (!$bloqueado && puede('precios') && ($destinos = destinos_envio())): $elegida = zona_elegida(); ?>
<label>Enviar a <span class="sutil">(solo para calcular, no se guarda)</span>
  <select name="zona_envio" autocomplete="off"><?php foreach ($destinos as $z): ?><option value="<?= e($z) ?>" <?= $z === $elegida ? 'selected' : '' ?>><?= e(nombre_destino($z)) ?></option><?php endforeach; ?></select></label>
<?php endif; ?>
