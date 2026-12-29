<div class="encabezado">
  <div><h1>Bitácora</h1><p class="bajada">Quién cambió qué y cuándo. No se puede editar. Las piezas que entran y salen están en <a href="?p=historial">Historial</a>.</p></div>
</div>
<form class="filtros" method="get" data-vivo="resultados-bitacora">
  <input type="hidden" name="p" value="bitacora">
  <label>Desde <input type="date" name="desde" value="<?= e($desde) ?>"></label>
  <label>Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>"></label>
  <select name="entidad" aria-label="Qué cambió">
    <option value="">Todo</option>
    <?php foreach (ENTIDADES_BITACORA as $k => $t): ?><option value="<?= $k ?>" <?= ($_GET['entidad'] ?? '') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
  </select>
  <select name="usuario" aria-label="Persona">
    <option value="">Todas las personas</option>
    <?php foreach ($usuarios as $u): ?><option value="<?= (int)$u['id'] ?>" <?= ($_GET['usuario'] ?? '') == $u['id'] ? 'selected' : '' ?>><?= e($u['nombre']) ?></option><?php endforeach; ?>
  </select>
  <div class="buscador"><?= icono('buscar') ?><input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="SKU, nombre o valor" aria-label="Buscar"></div>
  <button class="btn btn-oscuro">Filtrar</button>
</form>
<div id="resultados-bitacora" aria-live="polite">
<div class="tabla-scroll">
<table class="tabla">
  <thead><tr><th>Fecha</th><th>Quién</th><th>Acción</th><th>Qué</th><th>Detalle</th><th>Antes → Después</th><th>IP</th></tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="7" class="vacio">Sin cambios en ese periodo.</td></tr><?php endif; ?>
  <?php foreach ($rows as $b): ?>
    <tr>
      <td class="fecha"><?= e(fecha_corta($b['creado'])) ?></td>
      <td class="mono"><?= e($b['usuario']) ?></td>
      <td><?= e(ACCIONES_BITACORA[$b['accion']] ?? $b['accion']) ?></td>
      <td><?= e(ENTIDADES_BITACORA[$b['entidad']] ?? $b['entidad']) ?></td>
      <td><?= e($b['descripcion']) ?></td>
      <td class="sutil"><?php foreach ((array)json_decode((string)$b['cambios'], true) as $campo => [$a, $d]): ?>
        <div><strong><?= e($campo) ?>:</strong> <?= e($a ?? '—') ?> → <?= e($d ?? '—') ?></div>
      <?php endforeach; ?></td>
      <td class="mono sutil"><?= e($b['ip']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (count($rows) === 500): ?><p class="sutil">Se muestran los 500 más recientes. Acorta las fechas para ver los demás.</p><?php endif; ?>
</div>
