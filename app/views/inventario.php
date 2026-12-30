<?php
$f = $_GET['f'] ?? '';
$precios = puede('precios');
$orden = function (string $col, string $txt): string {
    $act = ($_GET['o'] ?? 'marca') === $col;
    $d = $act && ($_GET['d'] ?? 'a') === 'a' ? 'd' : 'a';
    $flecha = $act ? (($_GET['d'] ?? 'a') === 'a' ? ' ↑' : ' ↓') : '';
    return '<a href="' . e(url_pagina(['o' => $col, 'd' => $d, 'pag' => null])) . '">' . e($txt) . $flecha . '</a>';
};
$paginas = max(1, (int)ceil($total / $por_pagina));
?>
<div class="encabezado">
  <div>
    <h1>Inventario <span class="cuenta"><?= number_format($total) ?></span></h1>
  </div>
  <div class="acciones">
    <?php if (puede('exportar')): ?><a class="btn" data-exportar href="<?= e(url_pagina(['p' => 'exportar', 'formato' => 'xlsx', 'pag' => null])) ?>"><?= icono('descargar') ?> Excel</a><a class="btn" data-exportar href="<?= e(url_pagina(['p' => 'exportar', 'pag' => null])) ?>"><?= icono('descargar') ?> CSV</a><?php endif; ?>
    <?php if (puede('editar_producto')): ?><a class="btn btn-primario" href="?p=producto"><?= icono('mas') ?> Nuevo producto</a><?php endif; ?>
  </div>
</div>

<form class="filtros" method="get" role="search" id="form-buscar">
  <input type="hidden" name="p" value="inventario">
  <?php if ($f !== ''): ?><input type="hidden" name="f" value="<?= e($f) ?>"><?php endif; ?>
  <div class="buscador"><?= icono('buscar') ?><input type="search" name="q" id="q-inventario" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Busca mientras escribes: SKU, código, modelo o marca" aria-label="Buscar" autocomplete="off" spellcheck="false"><span class="buscando" id="buscando" hidden></span></div>
  <select name="marca" data-auto aria-label="Marca">
    <option value="">Todas las marcas</option>
    <?php foreach ($marcas as $m): ?>
      <option value="<?= e($m['marca']) ?>" <?= ($_GET['marca'] ?? '') === $m['marca'] ? 'selected' : '' ?>><?= e($m['marca']) ?> (<?= (int)$m['n'] ?>)</option>
    <?php endforeach; ?>
  </select>
</form>
<div class="chips">
  <?php foreach (['' => 'Todos', 'minimo' => 'En stock mínimo', 'agotado' => 'Agotados', 'sin_upc' => 'Sin código de barras'] + ($precios ? ['sin_precio' => 'Sin precio'] : []) + ['sin_medidas' => 'Sin peso o medidas', 'kits' => 'Kits', 'baja' => 'Dados de baja'] as $k => $t): ?>
    <a class="chip <?= $f === $k ? 'chip-activo' : '' ?>" href="<?= e(url_pagina(['f' => $k, 'pag' => null])) ?>"><?= e($t) ?></a>
  <?php endforeach; ?>
</div>
<div class="leyenda" aria-label="Colores del stock">
  <span><span class="punto punto-rojo"></span>Agotado o negativo</span>
  <span><span class="punto punto-ambar"></span>En su stock mínimo o abajo</span>
</div>

<div id="resultados-inventario" aria-live="polite">
<?php if ($f === 'baja'): ?><div class="aviso aviso-aviso"><?= icono('aviso') ?><span>Productos dados de baja: no aparecen en el inventario ni se pueden escanear. Entra a uno para reactivarlo.</span></div><?php endif; ?>
<div class="tabla-scroll">
<table class="tabla tabla-clic tabla-lista">
  <thead><tr>
    <th><?= $orden('modelo', 'Producto') ?></th>
    <th><?= $orden('sku', 'SKU') ?></th>
    <th>Código de barras</th>
    <?php if ($precios): ?><th class="num"><?= $orden('precio', 'Precio') ?></th><?php endif; ?>
    <th class="num"><?= $orden('min', 'Mínimo') ?></th>
    <th class="num"><?= $orden('stock', 'Stock') ?></th>
  </tr></thead>
  <tbody>
  <?php if (!$rows): ?><tr><td colspan="<?= $precios ? 6 : 5 ?>" class="vacio"><?= ($_GET['q'] ?? '') !== '' ? 'No encontré productos con «' . e($_GET['q']) . '».' : 'No hay productos con ese filtro.' ?></td></tr><?php endif; ?>
  <?php foreach ($rows as $r):
      $st = (int)$r['stock'];
      $clase = $r['es_kit'] ? '' : ($st <= 0 ? 'stock-rojo' : (((int)$r['stock_min'] > 0 && $st <= (int)$r['stock_min']) ? 'stock-ambar' : '')); ?>
    <tr data-href="?p=producto&id=<?= (int)$r['id'] ?>">
      <td data-col="producto"><span class="producto-celda"><a href="?p=producto&id=<?= (int)$r['id'] ?>"><strong><?= e($r['modelo']) ?></strong></a><span class="sutil"><?= e($r['marca']) ?><?= $r['es_kit'] ? ' · Kit' : '' ?></span></span></td>
      <td data-col="sku" class="mono"><?= e($r['sku']) ?></td>
      <td data-col="extra" class="mono sutil"><?= e($r['upc']) ?></td>
      <?php if ($precios): ?><td data-col="precio" class="num"><?= $r['precio'] === null ? '<span class="sutil">Sin precio</span>' : e(dinero($r['precio'], $r['moneda'])) ?></td><?php endif; ?>
      <td data-col="extra" class="num sutil"><?= $r['es_kit'] ? '—' : (int)$r['stock_min'] ?></td>
      <td data-col="stock" class="num"><?php if ($r['es_kit']): ?><span class="chip chip-mini">Kit</span><?php else: ?><span class="stock <?= $clase ?>" aria-label="Stock <?= $st ?>"><?= number_format($st) ?></span><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<?php if ($paginas > 1): ?>
<nav class="paginas" aria-label="Páginas">
  <?php if ($pag > 1): ?><a class="btn" href="<?= e(url_pagina(['pag' => $pag - 1])) ?>"><?= icono('atras') ?> Anterior</a><?php endif; ?>
  <span>Página <?= $pag ?> de <?= $paginas ?></span>
  <?php if ($pag < $paginas): ?><a class="btn" href="<?= e(url_pagina(['pag' => $pag + 1])) ?>">Siguiente <?= icono('flecha') ?></a><?php endif; ?>
</nav>
<?php endif; ?>
</div>
<script nonce="<?= nonce() ?>">
// Búsqueda en vivo: filtra mientras escribes, sin tener que dar Enter
(function () {
  var q = document.getElementById('q-inventario'), f = document.getElementById('form-buscar');
  var zona = document.getElementById('resultados-inventario'), cuenta = document.querySelector('.encabezado .cuenta');
  var reloj = null, ultimo = q.value, pedido = 0;
  function buscar() {
    var params = new URLSearchParams(new FormData(f));
    params.delete('pag');
    if (!q.value.trim()) params.delete('q');
    var url = '?' + params.toString();
    var n = ++pedido;
    document.getElementById('buscando').hidden = false;
    fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
      if (n !== pedido) return; // llegó una respuesta vieja
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var nueva = doc.getElementById('resultados-inventario');
      if (!nueva) return;
      zona.innerHTML = nueva.innerHTML;
      var c = doc.querySelector('.encabezado .cuenta'); if (c && cuenta) cuenta.textContent = c.textContent;
      zona.querySelectorAll('tr[data-href]').forEach(function (tr) {
        tr.addEventListener('click', function (ev) { if (!ev.target.closest('a, button, input')) location.href = tr.dataset.href; });
      });
      history.replaceState(null, '', url);
      // Excel y CSV descargan justo lo que se está viendo
      doc.querySelectorAll('[data-exportar]').forEach(function (a, i) { document.querySelectorAll('[data-exportar]')[i].href = a.getAttribute('href'); });
    }).catch(function () {}).then(function () { if (n === pedido) document.getElementById('buscando').hidden = true; });
  }
  q.addEventListener('input', function () {
    if (q.value === ultimo) return;
    ultimo = q.value;
    clearTimeout(reloj);
    reloj = setTimeout(buscar, 220);
  });
  f.addEventListener('submit', function (ev) { ev.preventDefault(); clearTimeout(reloj); buscar(); });
  // Mantiene el texto al cambiar de filtro
  document.querySelectorAll('.chips a').forEach(function (a) {
    a.addEventListener('click', function () {
      var u = new URL(a.href, location.href);
      if (q.value.trim()) u.searchParams.set('q', q.value.trim()); else u.searchParams.delete('q');
      a.href = u.toString();
    });
  });
})();
</script>
