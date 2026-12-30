<?php
$f = is_scalar($_GET['f'] ?? null) ? (string)$_GET['f'] : '';
$orden = function (string $col, string $txt): string {
    $act = ($_GET['o'] ?? 'nombre') === $col;
    $d = $act && ($_GET['d'] ?? 'a') === 'a' ? 'd' : 'a';
    $flecha = $act ? (($_GET['d'] ?? 'a') === 'a' ? ' ↑' : ' ↓') : '';
    return '<a href="' . e(url_pagina(['o' => $col, 'd' => $d, 'pag' => null])) . '">' . e($txt) . $flecha . '</a>';
};
$puede_editar = puede('editar_producto');
$dinero = puede('costos');
$claves_filtro = ['piso', 'ubicacion', 'marca', 'submarca', 'color', 'tipo'];
?>
<div class="encabezado">
  <div><h1>Productos <span class="cuenta"><?= number_format($total_catalogo) ?></span></h1></div>
  <div class="acciones">
    <?php if (puede('exportar')): ?>
      <a class="btn" data-exportar href="<?= e(url_pagina(['p' => 'exportar', 'formato' => 'xlsx', 'pag' => null, 'por' => null])) ?>"><?= icono('descargar') ?> Excel</a>
      <a class="btn" data-exportar href="<?= e(url_pagina(['p' => 'exportar', 'pag' => null, 'por' => null])) ?>"><?= icono('descargar') ?> CSV</a>
    <?php endif; ?>
    <?php if ($puede_editar): ?><a class="btn btn-primario" href="?p=producto"><?= icono('mas') ?> Nuevo producto</a><?php endif; ?>
  </div>
</div>

<div class="barra-herramientas">
  <?php parcial('buscador_escaneo', ['conservar' => array_merge($claves_filtro, ['f', 'o', 'd']), 'placeholder' => 'Busca mientras escribes: nombre, marca, submarca o código', 'autofocus' => true, 'vivo' => 'resultados-inventario']); ?>
  <?php parcial('filtros', ['conservar' => ['q', 'f', 'o', 'd'], 'filtros' => [
      ['nombre' => 'piso', 'etiqueta' => 'Piso', 'opciones' => $opciones['piso']],
      ['nombre' => 'ubicacion', 'etiqueta' => 'Anaquel o sección', 'opciones' => $opciones['ubicacion']],
      ['nombre' => 'marca', 'etiqueta' => 'Marca', 'opciones' => $opciones['marca']],
      ['nombre' => 'submarca', 'etiqueta' => 'Submarca', 'opciones' => $opciones['submarca'], 'depende' => 'marca', 'padres' => $marcas_submarcas],
      ['nombre' => 'color', 'etiqueta' => 'Color', 'opciones' => $opciones['color']],
      ['nombre' => 'tipo', 'etiqueta' => 'Tipo', 'opciones' => $opciones['tipo']],
  ]]); ?>
</div>
<div id="resultados-inventario" aria-live="polite">
<div class="chips">
  <?php foreach (FILTROS_RAPIDOS_PRODUCTOS as $k => $t): if ($k === 'sin_precio' && !$dinero) continue; ?>
    <a class="chip <?= $f === $k ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['f' => $k, 'pag' => null])) ?>"><?= e($t) ?></a>
  <?php endforeach; ?>
</div>
<div class="leyenda" aria-label="Colores del stock">
  <span><span class="punto punto-rojo"></span>Agotado</span>
  <span><span class="punto punto-ambar"></span>En su stock mínimo o abajo</span>
</div>

<?php if ($f === 'compartidos' && $rows): ?>
  <div class="aviso aviso-aviso">Estos productos tienen un código que también tiene otro producto. Si son variantes del mismo artículo está bien: al escanear, la app pregunta cuál es. Si no, abre el producto y quita el código equivocado.</div>
<?php endif; ?>

<?php if ($codigo_nuevo !== ''): ?>
  <div class="tarjeta vacio">
    <strong>No hay ningún producto con el código <span class="mono"><?= e($codigo_nuevo) ?></span>.</strong>
    <?php if ($puede_editar): ?>
      <a class="btn btn-primario" href="?p=producto&amp;codigo=<?= urlencode($codigo_nuevo) ?>">Dar de alta con este código</a>
    <?php else: ?>
      <span>Avisa a Compras o a un administrador para darlo de alta.</span>
    <?php endif; ?>
  </div>
<?php else: ?>
<div class="tabla-scroll">
<table class="tabla tabla-inventario tabla-responsiva">
  <thead><tr>
    <th><?= $orden('nombre', 'Producto') ?></th>
    <th><?= $orden('marca', 'Marca · Submarca') ?></th>
    <th>Código</th>
    <th><?= $orden('ubicacion', 'Ubicación') ?></th>
    <?php if ($dinero): ?><th class="num"><?= $orden('precio', 'Precio') ?></th><?php endif; ?>
    <th class="num"><?= $orden('stock', 'Existencia') ?></th>
    <th class="num"><?= $orden('min', 'Mínimo') ?></th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr class="fila-vacia"><td colspan="<?= $dinero ? 8 : 7 ?>"><?php parcial('vacio', ['titulo' => 'No hay productos con ese filtro.', 'texto' => 'Prueba con otra búsqueda o quita los filtros.']); ?></td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $r):
      $min = (int)$r['stock_min'];
      $en_min = !$r['es_kit'] && $min > 0 && (int)$r['stock'] <= $min;
      $agotado = !$r['es_kit'] && (int)$r['stock'] <= 0;
      $desc = implode(' · ', array_filter([$r['color'], $r['tipo_producto']], fn($x) => $x !== null && $x !== ''));
      $ubic = texto_ubicacion($r['piso'], $r['seccion']); ?>
    <tr class="<?= $agotado ? 'fila-rojo' : ($en_min ? 'fila-aviso' : '') ?>" data-href="?p=producto&amp;id=<?= (int)$r['id'] ?>">
      <td data-etiqueta="Producto" class="celda-principal">
        <a href="?p=producto&amp;id=<?= (int)$r['id'] ?>"><strong><?= e($r['nombre']) ?></strong></a>
        <?= $r['es_kit'] ? ' <span class="chip chip-mini">Kit</span>' : '' ?><?= $r['activo'] ? '' : ' <span class="chip chip-mini">Desactivado</span>' ?>
        <?php if ($desc !== ''): ?><div class="mov-sub"><?= e($desc) ?></div><?php endif; ?>
      </td>
      <td data-etiqueta="Marca · Submarca"><?= ($ms = texto_marca($r['marca'], $r['submarca'])) !== '' ? e($ms) : '<span class="sutil">—</span>' ?></td>
      <td data-etiqueta="Código" class="mono"><?= $r['codigo_principal'] !== null ? e($r['codigo_principal']) : ($r['sku'] ? e($r['sku']) . ' <span class="sutil">(SKU)</span>' : '<span class="sutil">Sin código</span>') ?></td>
      <td data-etiqueta="Ubicación"><?= $ubic !== '' ? e($ubic) : '<span class="sutil">—</span>' ?></td>
      <?php if ($dinero): ?><td data-etiqueta="Precio" class="num"><?= $r['precio_usd'] !== null ? e(dinero($r['precio_usd'], 'USD')) : ($r['precio'] !== null ? e(dinero($r['precio'])) : '<span class="sutil">Sin precio</span>') ?></td><?php endif; ?>
      <td data-etiqueta="Existencia" class="num"><?php if ($r['es_kit']): ?>—<?php else: ?><span class="stock <?= $agotado ? 'stock-rojo' : ($en_min ? 'stock-ambar' : '') ?>"><?= number_format((int)$r['stock']) ?></span><?php endif; ?></td>
      <td data-etiqueta="Mínimo" class="num <?= $en_min ? 'rojo fuerte' : '' ?>"><?= $r['es_kit'] || $min <= 0 ? '<span class="sutil">Sin aviso</span>' : $min ?></td>
      <td class="der celda-accion"><a class="btn btn-chico" href="?p=producto&amp;id=<?= (int)$r['id'] ?>"><?= $puede_editar ? 'Editar' : 'Ver' ?></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php parcial('paginacion', ['pg' => $pg]); ?>
<?php endif; ?>
</div>
</div>
