<div class="encabezado"><div><h1>Importar</h1><p class="bajada">Carga o actualiza muchos productos a la vez desde un CSV.</p></div></div>
<div class="dos-col">
<section class="tarjeta">
  <h2>Subir CSV</h2>
  <p>La primera fila debe tener los encabezados. La app reconoce estos nombres (en cualquier orden):</p>
  <ul>
    <li><strong>Marca</strong> · <strong>Modelo</strong> · <strong>SKU</strong> · <strong>UPC</strong> (o "Código de barras")</li>
    <li><strong>Precio</strong> · <strong>Moneda</strong> (MXN o USD; sin ella se toma MXN) · <strong>Peso kg</strong> · <strong>Largo cm</strong> · <strong>Ancho cm</strong> · <strong>Alto cm</strong></li>
    <li><strong>Stock</strong> (o "Cantidad", "Unid", "Existencias") · <strong>Stock mínimo</strong> (o "Mínimo")</li>
  </ul>
  <p class="sutil">Si un SKU ya existe, se actualizan sus datos. Si falta el SKU, el UPC se usa como SKU. Un UPC de 11 dígitos recupera su cero inicial.</p>
  <form method="post" enctype="multipart/form-data" class="form-grid">
    <?= campo_csrf() ?>
    <label>Archivo CSV <input type="file" name="archivo" accept=".csv,text/csv" required></label>
    <label class="check"><input type="checkbox" name="actualizar_stock" checked> Actualizar el stock con la columna Stock (queda registrado como ajuste "Importación")</label>
    <div><button class="btn btn-primario btn-grande" data-ocupado="Importando… no cierres la página"><?= icono('importar') ?> Importar</button></div>
  </form>
</section>
<section class="tarjeta">
  <h2>De Google Sheets a la app</h2>
  <ol>
    <li>En la hoja "Índice Inventarios XtremeChiwas", corre el script <em>consolidar-inventarios.gs</em> (viene en la carpeta <code>herramientas</code>). Crea la pestaña <strong>CONSOLIDADO</strong> con todos los inventarios juntos.</li>
    <li>Revisa la columna <strong>Aviso</strong> de esa pestaña: SKUs repetidos, stock que no es número, filas sin código.</li>
    <li>Descarga la pestaña: Archivo → Descargar → Valores separados por comas (.csv).</li>
    <li>Súbelo aquí.</li>
  </ol>
  <p class="sutil">Después de importar, la hoja de Google deja de editarse. A partir de ahí todo cambio de stock se hace en la app.</p>
</section>
</div>

<?php if ($resultado): ?>
<section class="tarjeta">
  <h2>Resultado</h2>
  <div class="cifras cifras-chicas">
    <div class="cifra"><span class="num"><?= $resultado['nuevos'] ?></span><span>productos nuevos</span></div>
    <div class="cifra"><span class="num"><?= $resultado['actualizados'] ?></span><span>actualizados</span></div>
    <div class="cifra"><span class="num"><?= $resultado['ajustes'] ?></span><span>stocks ajustados</span></div>
    <div class="cifra"><span class="num"><?= $resultado['omitidos'] ?></span><span>filas sin SKU ni UPC</span></div>
  </div>
  <?php if ($resultado['sin_precio']): ?><p class="sutil"><?= $resultado['sin_precio'] ?> productos nuevos quedaron sin precio. <a href="?p=inventario&f=sin_precio">Ver cuáles</a></p><?php endif; ?>
  <?php if ($resultado['avisos']): ?>
    <h3>Revisar</h3>
    <ul class="sutil"><?php foreach ($resultado['avisos'] as $a): ?><li><?= e($a) ?></li><?php endforeach; ?></ul>
  <?php else: ?>
    <p class="sutil" style="margin-top:1rem">Sin avisos: todas las filas se leyeron bien.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
