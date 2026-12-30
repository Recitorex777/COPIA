<?php
/** Auditoría (solo el administrador principal): todo lo que hace cada persona, en una sola línea de tiempo. */
$opciones_usuario = [];
foreach ($usuarios as $u) $opciones_usuario[(int)$u['id']] = $u['nombre'] . ' · ' . (NOMBRES_ROL[$u['rol']] ?? $u['rol']);
$chip_rol = function (?string $rol): string {
    if ($rol === null) return '';
    $clase = $rol === 'admin_cfo' ? 'chip-aviso' : (in_array($rol, ROLES_ADMIN, true) ? 'chip-activo' : '');
    return '<span class="chip chip-mini ' . $clase . '">' . e(NOMBRES_ROL[$rol] ?? $rol) . '</span>';
};
$icono_clase = ['movimiento' => 'ajuste', 'accion' => 'actividad', 'verificacion' => 'chequeo'];
?>
<div class="encabezado">
  <div>
    <h1>Auditoría</h1>
    <p class="bajada">Todo lo que hizo cada persona del <?= e(date('d/m/Y', strtotime($desde))) ?> al <?= e(date('d/m/Y', strtotime($hasta))) ?>: movimientos de inventario, acciones y verificaciones. Nadie puede borrar ni editar este historial.</p>
  </div>
  <div class="acciones"><a class="btn" href="<?= e(url_pagina(['csv' => '1', 'pag' => null])) ?>"><?= icono('descargar') ?> CSV</a>
    <a class="btn" href="?p=auditoria&amp;csv=bitacora" title="Toda la bitácora con su cadena de hashes, para comprobar que nadie la cambió"><?= icono('descargar') ?> Bitácora con hash</a></div>
</div>

<div class="barra-herramientas">
  <form method="get" class="buscador-escaneo" role="search">
    <input type="hidden" name="p" value="auditoria">
    <?php foreach (['desde', 'hasta', 'usuario', 'rol', 'clase', 'mias'] as $k): if (!is_scalar($_GET[$k] ?? null) || (string)$_GET[$k] === '') continue; ?>
      <input type="hidden" name="<?= $k ?>" value="<?= e((string)$_GET[$k]) ?>">
    <?php endforeach; ?>
    <span class="buscador-campo"><?= icono('buscar') ?><input type="search" name="q" value="<?= e(is_scalar($_GET['q'] ?? null) ? (string)$_GET['q'] : '') ?>" placeholder="Busca en el detalle, producto, motivo o folio" autocomplete="off"></span>
    <button class="btn">Buscar</button>
  </form>
  <?php parcial('filtros', ['conservar' => ['q'], 'filtros' => [
      ['nombre' => 'desde', 'etiqueta' => 'Desde', 'tipo' => 'fecha', 'valor' => $desde],
      ['nombre' => 'hasta', 'etiqueta' => 'Hasta', 'tipo' => 'fecha', 'valor' => $hasta],
      ['nombre' => 'usuario', 'etiqueta' => 'Persona', 'opciones' => $opciones_usuario],
      ['nombre' => 'rol', 'etiqueta' => 'Rol', 'opciones' => NOMBRES_ROL],
      ['nombre' => 'clase', 'etiqueta' => 'Qué', 'opciones' => CLASES_AUDITORIA],
      ['nombre' => 'mias', 'etiqueta' => 'Lo mío', 'opciones' => ['1' => 'Incluir lo que hice yo']],
  ]]); ?>
</div>

<?php if ($resumen): ?>
<section class="tarjeta">
  <h2>Por persona</h2>
  <div class="tabla-scroll"><table class="tabla tabla-responsiva">
    <thead><tr><th>Persona</th><th class="num">Movimientos</th><th class="num">Acciones</th><th class="num">Verificaciones</th><th>Último registro</th></tr></thead>
    <tbody>
    <?php foreach ($resumen as $r): ?>
      <tr class="<?= $r['rol'] === 'admin_cfo' ? 'fila-aviso' : '' ?>">
        <td class="celda-principal"><a href="<?= e(url_pagina(['usuario' => (string)$r['usuario_id'], 'pag' => null])) ?>"><?= e($r['usuario'] ?? '—') ?></a> <?= $chip_rol($r['rol']) ?></td>
        <td data-etiqueta="Movimientos" class="num"><?= number_format((int)$r['movimientos']) ?></td>
        <td data-etiqueta="Acciones" class="num"><?= number_format((int)$r['acciones']) ?></td>
        <td data-etiqueta="Verificaciones" class="num"><?= number_format((int)$r['verificaciones']) ?></td>
        <td data-etiqueta="Último registro"><?= e(hace_tiempo($r['ultimo'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>

<div class="tabla-scroll">
<table class="tabla tabla-responsiva">
  <thead><tr><th>Fecha y hora</th><th>Quién</th><th>Qué</th><th>Detalle</th><th>Motivo o referencia</th></tr></thead>
  <tbody>
  <?php if (!$pg['filas']): ?>
    <tr class="fila-vacia"><td colspan="5"><?php parcial('vacio', ['titulo' => 'Sin registros con esos filtros.', 'texto' => 'Cambia las fechas, la persona o quita los filtros.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($pg['filas'] as $r):
      $que = $r['clase'] === 'accion' ? (TIPOS_BITACORA[$r['subtipo']] ?? $r['subtipo']) : CLASES_AUDITORIA[$r['clase']];
      $liga = $r['clase'] === 'accion' ? liga_entidad_bitacora($r['entidad'], $r['producto_id'])
          : ($r['venta_id'] ? '?p=venta&id=' . (int)$r['venta_id'] : ($r['producto_id'] ? '?p=producto&id=' . (int)$r['producto_id'] : null));
      $mal = $r['clase'] === 'verificacion' && $r['subtipo'] !== 'ok'; ?>
    <tr class="<?= $r['rol'] === 'admin_cfo' ? 'fila-aviso' : ($mal ? 'fila-rojo' : '') ?>">
      <td class="celda-principal mono"><?= e(date('d/m/y H:i:s', strtotime($r['fecha']))) ?></td>
      <td data-etiqueta="Quién"><a href="<?= e(url_pagina(['usuario' => (string)$r['usuario_id'], 'pag' => null])) ?>" title="Ver solo lo de esta persona"><?= e($r['usuario'] ?? '—') ?></a> <?= $chip_rol($r['rol']) ?></td>
      <td data-etiqueta="Qué"><span class="con-punto"><?= icono($icono_clase[$r['clase']]) ?><?= e($que) ?></span></td>
      <td data-etiqueta="Detalle" class="bitacora-detalle"><?= e(texto_auditoria($r)) ?><?php if ($r['folio']): ?> <span class="sutil">· venta <?= e($r['folio']) ?></span><?php endif; ?><?php if ($liga): ?> <a href="<?= e($liga) ?>" class="link">Ver</a><?php endif; ?></td>
      <td data-etiqueta="Motivo"><?= $r['motivo'] !== null && $r['motivo'] !== '' ? e($r['motivo']) : '<span class="sutil">—</span>' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
