<?php
/**
 * Guía de inicio: bloques según lo que la persona puede hacer (sus permisos). Quien tiene varios roles ve
 * los bloques de todos. Administración ve la preparación del sistema y el día a día completo.
 */
$paso = function (string $titulo, string $texto, ?string $liga = null, ?string $boton = null) { ?>
  <li class="guia-paso"><strong><?= e($titulo) ?></strong> <span><?= $texto ?></span>
    <?php if ($liga): ?> <a class="btn btn-chico" href="<?= e($liga) ?>"><?= e($boton ?? 'Ir') ?></a><?php endif; ?></li>
<?php };
$admin = es_admin();
$solo_consulta = puede('resurtir') && !puede('entrada') && !puede('compras') && !$admin;   // Compras
$bajador = puede('salida') && !puede('entrada') && !$admin;                               // Bajador de inventario
$ve_pedidos = puede_alguno('ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar');
?>
<div class="encabezado">
  <div>
    <h1>Guía de inicio</h1>
    <p class="bajada">Lo básico de lo tuyo (<?= e(nombre_rol(usuario())) ?>). La vuelves a abrir cuando quieras desde <strong>Menú → Guía de inicio</strong>.</p>
  </div>
  <div class="acciones"><?php if (guia_visible()): ?>
    <form method="post" class="en-linea"><?= campo_csrf() ?><input type="hidden" name="accion" value="ocultar"><button class="btn">Ya la leí: quitar el aviso</button></form>
  <?php endif; ?></div>
</div>
<p>Arriba están los botones de lo que te toca (en el teléfono, abajo, para el pulgar). Solo ves lo que tu rol puede usar. Todo lo que haces queda registrado con tu nombre: <strong>nadie comparte usuario</strong>.</p>

<?php if ($ve_pedidos): ?>
<section class="tarjeta">
  <h2>Cómo se mueve un pedido</h2>
  <p><strong>Se registra</strong> (las piezas quedan apartadas: ya no se pueden vender a otro) → <strong>Por surtir</strong> (se escanea cada pieza) → <strong>Por empacar</strong> → <strong>Por entregar</strong> → <strong>Entregado</strong>. Una pieza se descuenta una sola vez: escanearla en el pedido solo confirma que salió.</p>
</section>
<?php endif; ?>

<?php if ($admin): ?>
<section class="tarjeta">
  <h2>Preparar el sistema (una sola vez)</h2>
  <ol class="guia">
    <?php $paso('Datos de la empresa.', 'Nombre, logo, colores y los datos que salen en la nota de venta.', '?p=configuracion', 'Configuración'); ?>
    <?php $paso('Listas.', 'Trabajadores (vendedores), canales de venta, cuentas de pago, teléfonos de venta, paqueterías y ubicaciones de la bodega.', '?p=listas', 'Listas'); ?>
    <?php $paso('Productos.', 'Súbelos de golpe con Importar o uno por uno en Productos. Ponle a cada uno su stock mínimo para que aparezca en Por resurtir.', '?p=importar', 'Importar'); ?>
    <?php $paso('Usuarios.', 'Una cuenta por persona, con su rol. Si alguien hace dos trabajos (por ejemplo Ventas e Inventarios), márcale también el rol adicional.' . (es_admin_principal() ? ' Solo tú, como administrador principal, creas cuentas de Administrador y de Admin CFO.' : ''), '?p=usuarios', 'Usuarios'); ?>
    <?php $paso('Integraciones.', 'Conecta las cuentas de Mercado Libre y la página para que las ventas entren solas.', '?p=integraciones', 'Integraciones'); ?>
    <?php $paso('Avisos por Telegram.', 'Liga tu Telegram para recibir las alertas en el celular.', '?p=cuenta#telegram', 'Mi cuenta'); ?>
  </ol>
</section>
<?php endif; ?>

<?php if (puede('ventas_registrar') && !$admin): ?>
<section class="tarjeta">
  <h2>Ventas</h2>
  <ol class="guia">
    <?php $paso('Consulta lo disponible.', 'En Productos busca por nombre, SKU o escanea el código. "Disponible" es lo que puedes vender: lo apartado para otros pedidos ya no cuenta.', '?p=inventario', 'Productos'); ?>
    <?php $paso('Nueva nota de venta.', 'Elige o da de alta al cliente, agrega los productos con su precio, quién vendió y cómo pagó. Al guardarla las piezas se apartan solas. Si no alcanza el stock, la nota te avisa antes de guardar.', '?p=nota_nueva', 'Nueva nota'); ?>
    <?php $paso('Clientes.', 'Registra clientes nuevos y corrige sus datos (teléfono, RFC, dirección de envío).', '?p=clientes', 'Clientes'); ?>
    <?php $paso('Tus ventas.', 'En Pedidos y en Notas de venta ves <strong>solo las que tú registraste</strong>, en qué etapa van, y puedes imprimir su nota.', '?p=notas', 'Mis notas'); ?>
    <?php $paso('Cancelar.', 'Una venta confirmada solo la cancela un administrador: pídeselo con el folio y el motivo.'); ?>
  </ol>
</section>
<?php endif; ?>

<?php if (puede('ventas_validar') && !$admin): ?>
<section class="tarjeta">
  <h2>Paquetero: verificar, empacar y entregar</h2>
  <ol class="guia">
    <?php $paso('Pedidos por surtir.', 'Abre el pedido y toca <strong>Surtir (escanear)</strong>. Escanea cada pieza: suena y se pone en verde si es la correcta; en rojo si no va en esa venta o si ya escaneaste todas las que pedía. Abajo ves lo que falta.', '?p=salidas&estado=pendiente_surtir', 'Por surtir'); ?>
    <?php $paso('Confirmar.', 'Cuando están todas, toca <strong>Confirmar surtido</strong>. No se descuenta nada otra vez: esas piezas ya estaban apartadas desde la venta.'); ?>
    <?php if (puede('ventas_empacar_despachar')): ?>
    <?php $paso('Por empacar.', 'Empaca los pedidos verificados y márcalos con <strong>Marcar empacados</strong> (puedes elegir varios).', '?p=salidas&estado=surtida', 'Por empacar'); ?>
    <?php $paso('Por entregar.', 'Al dar el paquete, abre el pedido, elige la paquetería, escribe la guía y toca <strong>Marcar entregado</strong>.', '?p=salidas&estado=empacada', 'Por entregar'); ?>
    <?php endif; ?>
    <?php $paso('Mi historial.', 'Todo lo que tú verificaste y sacaste, por fecha.', '?p=historial', 'Mi historial'); ?>
  </ol>
  <p class="sutil">No puedes cambiar existencias ni crear, cambiar o cancelar ventas. Si una pieza no aparece o el pedido no cuadra, avisa a un administrador.</p>
</section>
<?php endif; ?>

<?php if ($bajador): ?>
<section class="tarjeta">
  <h2>Bajador de inventario: registrar bajas</h2>
  <ol class="guia">
    <?php $paso('Escribe el motivo.', 'En Escanear → Salida, primero escribe el motivo (merma, muestra, uso interno…). Se queda escrito para los siguientes escaneos; cámbialo cuando cambie el motivo.', '?p=escanear&modo=salida', 'Escanear'); ?>
    <?php $paso('Escanea.', 'Cada escaneo descuenta las piezas de la cantidad indicada. Verás el producto y su existencia antes y después. Si el código no existe, no alcanza el stock o lo escribiste a mano, la pantalla te avisa y te pide confirmar.'); ?>
    <?php $paso('Lo apartado no se baja.', 'Las piezas apartadas para un pedido ya se vendieron: salen cuando el paquetero surte ese pedido. Si intentas bajarlas, la app te dice cuántas sí están disponibles.'); ?>
    <?php $paso('Mi historial.', 'Todas tus bajas, con su motivo.', '?p=historial', 'Mi historial'); ?>
  </ol>
  <p class="sutil">Solo registras bajas: no puedes aumentar existencias, cambiar productos ni deshacer una baja. Si te equivocaste, avisa a un administrador.</p>
</section>
<?php endif; ?>

<?php if (puede('entrada') && !$admin): ?>
<section class="tarjeta">
  <h2>Inventarios</h2>
  <ol class="guia">
    <?php $paso('Escanear.', 'Un botón por movimiento: <strong>Entrada</strong> (llega mercancía), <strong>Salida</strong> (baja con motivo), <strong>Devolución</strong>, <strong>Dañado</strong> (defectuoso o extraviado), <strong>Ajuste</strong> (cuántas hay de verdad, con motivo) y <strong>Chequeo</strong>.', '?p=escanear', 'Escanear'); ?>
    <?php $paso('Contar anaquel.', 'Elige el anaquel, escanea lo que hay y envíalo. Un administrador revisa las diferencias y las aprueba.', '?p=conteo', 'Contar anaquel'); ?>
    <?php $paso('Productos.', 'Da de alta productos, corrige sus datos, asigna códigos de barras y SKU, y su ubicación. El costo y el precio no los cambias tú.', '?p=inventario', 'Productos'); ?>
    <?php $paso('Ubicaciones.', 'Pisos y secciones de la bodega en Listas.', '?p=listas&tab=ubicacion', 'Ubicaciones'); ?>
    <?php $paso('Historial y faltantes.', 'Todas las entradas, salidas y ajustes (con CSV), y lo que llegó a su mínimo en Por resurtir.', '?p=historial', 'Historial'); ?>
  </ol>
  <p class="sutil">No cancelas ventas ni administras usuarios. Un producto con movimientos no se borra: se desactiva.</p>
</section>
<?php endif; ?>

<?php if ($solo_consulta): ?>
<section class="tarjeta">
  <h2>Compras: qué hay que reponer</h2>
  <ol class="guia">
    <?php $paso('Por resurtir.', 'Los agotados y los que llegaron a su mínimo, con lo que se vende al día, cuántos días alcanza y la cantidad sugerida para comprar.', '?p=resurtir', 'Por resurtir'); ?>
    <?php $paso('Filtra y exporta.', 'Por marca, submarca, tipo, ubicación o disponibilidad; descarga el CSV de faltantes para armar el pedido al proveedor.', '?p=resurtir', 'Por resurtir'); ?>
    <?php $paso('Inventario general.', 'Las existencias de cada producto, con los mismos filtros.', '?p=inventario', 'Productos'); ?>
    <?php $paso('Alertas.', 'La campanita avisa cuando algo necesita reposición.', '?p=alertas', 'Alertas'); ?>
  </ol>
  <p class="sutil">Tu acceso es de consulta: no cambias existencias, productos ni ventas.</p>
</section>
<?php endif; ?>

<?php if (puede_alguno('full_planear', 'full_preparar') && !$admin): ?>
<section class="tarjeta">
  <h2>Full de Mercado Libre</h2>
  <ol class="guia">
    <?php $paso('Por modelo.', 'Escanea un SKU y ve, cuenta por cuenta, cuánto hay en Full, cuánto va en camino, cuánto se vende, el mínimo sugerido y cuánto enviar.', '?p=full_sku', 'Por modelo'); ?>
    <?php $paso('Envíos a Full.', 'Arma el envío con lo sugerido, prepáralo escaneando lo que va en cada caja y confirma la salida.', '?p=full', 'Envíos a Full'); ?>
  </ol>
</section>
<?php endif; ?>

<?php if ($admin): ?>
<section class="tarjeta">
  <h2>El día a día</h2>
  <ol class="guia">
    <?php $paso('Inicio.', 'Pendientes de hoy: pedidos por surtir, por empacar y por entregar, y productos por resurtir.', '?p=inicio', 'Inicio'); ?>
    <?php $paso('Reportes.', 'Ventas, utilidad, margen, la gráfica y los rankings por canal, cuenta de Mercado Libre y producto.', '?p=reportes', 'Reportes'); ?>
    <?php $paso('Autorizar.', 'Tú cancelas ventas, apruebas conteos, deshaces movimientos de otros y cambias costos y precios.', '?p=salidas', 'Pedidos'); ?>
    <?php $paso('Por resurtir.', 'Lo que llegó a su mínimo, con el mínimo sugerido; palomea lo que vas a comprar y arma la orden de compra.', '?p=resurtir', 'Por resurtir'); ?>
    <?php $paso('Seguridad.', 'Quién está conectado y la bitácora completa.', '?p=seguridad', 'Seguridad'); ?>
    <?php if (es_admin_principal()): ?>
      <?php $paso('Auditoría.', 'Todo lo que hace cada persona, Admin CFO incluidos: movimientos con existencia antes y después, acciones y verificaciones, con filtros y CSV. La viñeta junto a la campanita cuenta lo nuevo desde tu última revisión.', '?p=auditoria', 'Auditoría'); ?>
    <?php endif; ?>
  </ol>
</section>
<?php endif; ?>
