<?php
// Pruebas 15 a 28 de la sección 8, con los simuladores de Mercado Libre y WooCommerce (nunca contra cuentas reales).
declare(strict_types=1);

/** Publicación en el simulador de ML y una orden pagada con un renglón. */
function orden_ml(int $id, string $item, ?string $sku, int $cantidad, array $extra = []): void
{
    if (!isset($GLOBALS['ml_falso']['items'][$item])) {
        ml_falso_item($item, ['seller_sku' => $sku, 'shipping' => ['logistic_type' => $extra['logistica'] ?? 'cross_docking']]);
    }
    $envio = $extra['envio'] ?? (900000 + $id);
    $GLOBALS['ml_falso']['envios'][(string)$envio] = ['id' => $envio, 'order_id' => $id, 'status' => 'ready_to_ship', 'substatus' => $extra['substatus'] ?? 'ready_to_print',
        'logistic_type' => $extra['logistica'] ?? 'cross_docking'];
    ml_falso_orden($id, ['status' => $extra['status'] ?? 'paid', 'pack_id' => $extra['pack'] ?? null, 'shipping' => ['id' => $envio],
        'order_items' => [['item' => ['id' => $item, 'variation_id' => null, 'seller_sku' => $sku, 'title' => "Publicación $item"], 'quantity' => $cantidad, 'unit_price' => 150.0]
                          + (isset($extra['sale_fee']) ? ['sale_fee' => $extra['sale_fee']] : [])]]);
}

/** Notificación de ML como la guarda ml_notificaciones.php. */
function notificar_ml(int $cuenta, string $tema, string $recurso, ?string $enviada = null): ?int
{
    return guardar_evento('ml', $cuenta, null, $tema, $recurso, json_encode(['resource' => $recurso, 'topic' => $tema]), $enviada ?? (string)microtime(true));
}

function llamadas_ml(string $metodo, string $ruta): array
{
    return array_values(array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['metodo'] === $metodo && $l['ruta'] === $ruta));
}

prueba('15 · La misma notificación de ML recibida 5 veces crea una sola venta', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    orden_ml(2001, 'MLM1', 'A1', 2);
    for ($i = 0; $i < 5; $i++) notificar_ml(1, 'orders_v2', '/orders/2001', $i < 3 ? 'misma' : "otra-$i");
    igual(3, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE tema = 'orders_v2'"), 'Las repetidas exactas no se guardan dos veces');
    correr_trabajadores();
    igual(1, (int)valor("SELECT COUNT(*) FROM ventas WHERE origen = 'api_ml'"), 'Una sola venta');
    igual(2, (int)stock_de($a)['reservado'], 'Aparta una sola vez');
});

prueba('16 · Un carrito (pack) con 3 órdenes crea una sola venta con todas sus partidas', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $ids = [producto_prueba('A1', 5), producto_prueba('B1', 5), producto_prueba('C1', 5)];
    foreach ([['A1', 'MLM1'], ['B1', 'MLM2'], ['C1', 'MLM3']] as $i => [$sku, $item]) orden_ml(3001 + $i, $item, $sku, 1, ['pack' => 7777, 'envio' => 99]);
    notificar_ml(1, 'orders_v2', '/orders/3001');
    notificar_ml(1, 'orders_v2', '/orders/3003');
    correr_trabajadores();
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una venta');
    $v = fila('SELECT * FROM ventas');
    igual('7777', (string)$v['ml_pack_id'], 'Con el número de carrito');
    igual(3, (int)valor('SELECT COUNT(*) FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Con las 3 partidas');
    foreach ($ids as $pid) igual(1, (int)stock_de($pid)['reservado'], 'Aparta cada producto');
});

prueba('17 · Cancelada en ML antes de surtir libera; después de surtir regresa el stock y avisa urgente', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    orden_ml(4001, 'MLM1', 'A1', 1);
    orden_ml(4002, 'MLM1', 'A1', 2);
    notificar_ml(1, 'orders_v2', '/orders/4001');
    notificar_ml(1, 'orders_v2', '/orders/4002');
    correr_trabajadores();
    igual(3, (int)stock_de($a)['reservado'], 'Las dos apartan');
    $v2 = (int)valor("SELECT id FROM ventas WHERE numero_venta = '4002'");
    escanear_todo($v2);
    confirmar_salida_venta($v2, como('admin'));
    igual(3, (int)stock_de($a)['stock'], 'Salieron 2');

    $GLOBALS['ml_falso']['ordenes'][4001]['status'] = 'cancelled';
    $GLOBALS['ml_falso']['ordenes'][4002]['status'] = 'cancelled';
    notificar_ml(1, 'orders_v2', '/orders/4001');
    notificar_ml(1, 'orders_v2', '/orders/4002');
    correr_trabajadores();
    igual(['stock' => 5, 'reservado' => 0], array_map('intval', stock_de($a)), 'Libera lo apartado y regresa lo surtido');
    igual(2, (int)valor("SELECT COUNT(*) FROM ventas WHERE estado = 'cancelada'"), 'Las dos canceladas');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'cancelada_armada' AND urgente = 1 AND venta_id = ?", [$v2]), 'Aviso urgente: detener el paquete');
});

prueba('18 · Una orden con un SKU sin ligar crea la venta con requiere_revision y no se pierde', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    orden_ml(5001, 'MLM9', 'NO-EXISTE', 1);
    notificar_ml(1, 'orders_v2', '/orders/5001');
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas');
    afirmar($v !== null, 'La venta existe');
    igual(1, (int)$v['requiere_revision'], 'Requiere revisión');
    igual(null, valor('SELECT producto_id FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Renglón sin producto');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'venta_sin_ligar'"), 'Con aviso');
    falla(fn() => confirmar_salida_venta((int)$v['id'], como('admin')), 'No se puede surtir sin decir qué producto es', 'renglones sin producto');
});

prueba('19 · Dos procesos renuevan el token al mismo tiempo: solo uno lo renueva y los dos usan el nuevo', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q('UPDATE cuentas_ml SET token_expira = NOW() - INTERVAL 1 HOUR WHERE id = 1');
    $t = (string)(microtime(true) + 1.0);
    $r = en_paralelo([['token', 1, $t], ['token', 1, $t]]);
    $partes = array_map(fn($x) => explode('|', $x, 2), $r);
    igual(1, (int)$partes[0][0] + (int)$partes[1][0], 'Renovaciones pedidas a ML (' . implode(' / ', $r) . ')');
    igual($partes[0][1] ?? null, $partes[1][1] ?? null, 'Los dos usan el mismo token');
    igual('conectada', valor('SELECT estado_conexion FROM cuentas_ml WHERE id = 1'), 'La cuenta sigue conectada');
});

prueba('20 · Un 429 de ML provoca reintento con espera sin perder el envío', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    ml_falso_item('MLM1', ['seller_sku' => 'A1', 'available_quantity' => 0]);
    $pub = publicacion_ligada('ml', 1, 'MLM1', '', $a);
    encolar_stock([$a], true);
    ml_falso_fallar('PUT', '/items/MLM1', 429, 2);
    correr_trabajadores();
    igual(5, (int)$GLOBALS['ml_falso']['items']['MLM1']['available_quantity'], 'ML tiene el valor correcto');
    igual(3, count(llamadas_ml('PUT', '/items/MLM1')), 'Dos 429 y el bueno');
    igual(['ultimo_enviado' => 5, 'error' => null], ['ultimo_enviado' => (int)valor('SELECT ultimo_enviado FROM publicaciones WHERE id = ?', [$pub]), 'error' => valor('SELECT error FROM publicaciones WHERE id = ?', [$pub])], 'Publicación al día');
});

prueba('21 · 30 movimientos del mismo producto en un minuto producen un solo envío con el valor final', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 0);
    ml_falso_item('MLM1', ['seller_sku' => 'A1']);
    publicacion_ligada('ml', 1, 'MLM1', '', $a);
    for ($i = 0; $i < 30; $i++) registrar_movimientos([['producto_id' => $a, 'tipo' => 'entrada', 'cantidad' => 1]], 1);
    igual(1, (int)valor('SELECT COUNT(*) FROM cola_stock'), 'Un solo renglón en la cola');
    $GLOBALS['ml_falso']['llamadas'] = [];
    correr_trabajadores();
    $puts = llamadas_ml('PUT', '/items/MLM1');
    igual(1, count($puts), 'Un solo envío');
    igual(30, (int)json_decode((string)$puts[0]['cuerpo'], true)['available_quantity'], 'Con el valor final');
});

prueba('22 · Un kit publicado se actualiza cuando se mueve cualquiera de sus piezas', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('PA', 10);
    $b = producto_prueba('PB', 4);
    $kit = producto_prueba('KIT', 0, ['piezas' => [$a => 1, $b => 2]]);
    ml_falso_item('MLK', ['seller_sku' => 'KIT']);
    publicacion_ligada('ml', 1, 'MLK', '', $kit);
    encolar_stock([$kit], true);
    correr_trabajadores();
    igual(2, (int)$GLOBALS['ml_falso']['items']['MLK']['available_quantity'], 'Kit: min(10/1, 4/2)');
    registrar_movimientos([['producto_id' => $b, 'tipo' => 'danado', 'cantidad' => 2, 'motivo' => 'Golpeado']], 1);
    correr_trabajadores();
    igual(1, (int)$GLOBALS['ml_falso']['items']['MLK']['available_quantity'], 'Bajó al moverse una pieza');
});

prueba('23 · Un webhook de Woo con firma inválida se rechaza (401) y no crea nada; uno válido crea la venta', function () {
    simuladores_limpios();
    $tienda = tienda_woo_prueba('secreto-bueno');
    $a = producto_prueba('A1', 5);
    $pedido = ['id' => 601, 'number' => '601', 'status' => 'processing', 'date_created_gmt' => gmdate('Y-m-d\TH:i:s'),
               'line_items' => [['product_id' => 88, 'variation_id' => 0, 'sku' => 'A1', 'quantity' => 2, 'total' => '300.00', 'total_tax' => '48.00']]];
    woo_falso_pedido(601, $pedido);
    [$cuerpo, $enc] = woo_falso_webhook('order.created', $pedido, 'secreto-malo');
    igual(401, woo_recibir_webhook($tienda, $cuerpo, $enc)[0], 'Firma mala: 401');
    igual(0, (int)valor('SELECT COUNT(*) FROM eventos_entrantes'), 'No guarda el evento');
    igual(1, (int)valor("SELECT COUNT(*) FROM bitacora WHERE tipo = 'integracion' AND detalle LIKE '%firma inválida%'"), 'Queda en la bitácora');
    igual([200, null], [woo_recibir_webhook($tienda, 'webhook_id=5', [])[0], null], 'El ping sin firma responde 200');

    [$cuerpo, $enc] = woo_falso_webhook('order.created', $pedido, 'secreto-bueno', 'entrega-1');
    igual(200, woo_recibir_webhook($tienda, $cuerpo, $enc)[0], 'Firma buena: 200');
    woo_recibir_webhook($tienda, $cuerpo, $enc);   // Woo reintenta la misma entrega
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas');
    afirmar($v !== null && $v['origen'] === 'woo', 'Crea la venta de la tienda');
    igual(1, (int)valor('SELECT COUNT(*) FROM ventas'), 'Una sola');
    igual(2, (int)stock_de($a)['reservado'], 'Aparta');
    igual(174.0, (float)valor('SELECT precio_unitario FROM venta_partidas WHERE venta_id = ?', [$v['id']]), 'Precio con impuesto por pieza');

    $GLOBALS['woo_falso']['pedidos'][601]['status'] = 'cancelled';
    [$cuerpo, $enc] = woo_falso_webhook('order.updated', $GLOBALS['woo_falso']['pedidos'][601], 'secreto-bueno', 'entrega-2');
    woo_recibir_webhook($tienda, $cuerpo, $enc);
    correr_trabajadores();
    igual('cancelada', valor('SELECT estado FROM ventas WHERE id = ?', [$v['id']]), 'Cancelado en Woo: venta cancelada');
    igual(0, (int)stock_de($a)['reservado'], 'Libera lo apartado');
});

prueba('24 · Una publicación Full nunca recibe stock y su venta no toca la bodega', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    ml_falso_item('MLF', ['seller_sku' => 'A1', 'shipping' => ['logistic_type' => 'fulfillment'], 'inventory_id' => 'INV1']);
    $pub = publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    igual(0, (int)valor('SELECT sincroniza FROM publicaciones WHERE id = ?', [$pub]), 'Full no sincroniza');
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'entrada', 'cantidad' => 3]], 1);
    encolar_stock([$a], true);
    correr_trabajadores();
    igual([], llamadas_ml('PUT', '/items/MLF'), 'Nunca se manda stock a Full');
    orden_ml(6001, 'MLF', 'A1', 2, ['logistica' => 'fulfillment']);
    notificar_ml(1, 'orders_v2', '/orders/6001');
    correr_trabajadores();
    $v = fila('SELECT * FROM ventas');
    igual([1, 'despachada'], [(int)$v['es_full'], $v['estado']], 'Venta Full despachada desde que entra');
    igual(['stock' => 8, 'reservado' => 0], array_map('intval', stock_de($a)), 'La bodega no se toca');
});

prueba('25 · La reconciliación crea la venta de una orden perdida y corrige el stock publicado', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 7);
    orden_ml(7001, 'MLM1', 'A1', 1);   // pagada, pero la notificación nunca llegó
    $r = ml_reconciliar_ordenes(20);
    igual(1, $r['encoladas'], 'La encuentra');
    correr_trabajadores();
    igual(1, (int)valor("SELECT COUNT(*) FROM ventas WHERE numero_venta = '7001'"), 'Crea la venta');

    $GLOBALS['ml_falso']['items']['MLM1']['available_quantity'] = 3;   // alguien lo cambió a mano en ML
    publicacion_ligada('ml', 1, 'MLM1', '', $a);
    q('DELETE FROM cola_stock');
    $s = ml_reconciliar_stock(20);
    igual(1, $s['diferentes'], 'Detecta la diferencia');
    correr_trabajadores();
    igual(6, (int)$GLOBALS['ml_falso']['items']['MLM1']['available_quantity'], 'Corrige: 7 − 1 apartada');
});

prueba('26 · Un envío a Full en preparación aparta y baja lo publicado; al salir descuenta una vez y queda en tránsito', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    cuenta_ml_prueba(2);
    $tienda = tienda_woo_prueba();
    $a = producto_prueba('A1', 10);
    ml_falso_item('MLF', ['seller_sku' => 'A1', 'shipping' => ['logistic_type' => 'fulfillment'], 'inventory_id' => 'INV1']);
    ml_falso_item('MLN', ['seller_sku' => 'A1']);
    ml_falso_item('MLKV2', ['seller_sku' => 'NO-EXISTE', 'tags' => ['kit_virtual']]);
    woo_falso_producto(500, ['sku' => 'A1']);
    publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    publicacion_ligada('ml', 2, 'MLN', '', $a);
    publicacion_ligada('woo', $tienda, '500', '', $a);
    $admin = como('admin');
    $envio = crear_envio_full(1, $admin);
    guardar_envio_full($envio, [$a => 4], [], $admin);
    preparar_envio_full($envio, $admin);
    igual(4, (int)stock_de($a)['reservado'], 'Aparta 4');
    correr_trabajadores();
    igual(6, (int)$GLOBALS['ml_falso']['items']['MLN']['available_quantity'], 'La otra cuenta publica 6');
    igual(6, (int)$GLOBALS['woo_falso']['productos'][500]['stock_quantity'], 'La tienda publica 6');
    for ($i = 0; $i < 4; $i++) escanear_envio_full($envio, 'A1');
    confirmar_salida_full($envio, $admin);
    igual(['stock' => 6, 'reservado' => 0], array_map('intval', stock_de($a)), 'Descuenta la bodega y libera');
    igual(1, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'envio_full' AND envio_full_id = ?", [$envio]), 'Un solo movimiento');
    igual(4, en_transito_full([$a])[$a] ?? 0, 'En tránsito');
    falla(fn() => confirmar_salida_full($envio, $admin), 'No se confirma dos veces');
    [$codigo, $texto] = verificar_existencias();
    igual(0, $codigo, "verificar_existencias.php:\n$texto");
});

prueba('27 · Una recepción de ML menor a lo enviado deja el envío con diferencias y alerta, después del plazo', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    $admin = como('admin');
    $envio = crear_envio_full(1, $admin);
    guardar_envio_full($envio, [$a => 4], [], $admin);
    preparar_envio_full($envio, $admin);
    for ($i = 0; $i < 4; $i++) escanear_envio_full($envio, 'A1');
    confirmar_salida_full($envio, $admin);
    igual(0, asignar_recepcion_full(1, 'INV1', 3, 0, null), 'Las 3 recibidas caben en el envío');
    igual('recibido_parcial', valor('SELECT estado FROM envios_full WHERE id = ?', [$envio]), 'Recibido en parte');
    igual(0, revisar_diferencias_full(), 'Antes del plazo no hay diferencia');
    q('UPDATE envios_full SET enviado = NOW() - INTERVAL 20 DAY WHERE id = ?', [$envio]);
    igual(1, revisar_diferencias_full(), 'Después del plazo sí');
    igual('con_diferencias', valor('SELECT estado FROM envios_full WHERE id = ?', [$envio]), 'Con diferencias');
    igual(1, (int)valor("SELECT COUNT(*) FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE r.tipo = 'full_diferencia_recepcion' AND a.producto_id = ? AND a.estado = 'abierta'", [$a]), 'Alerta abierta');
    igual(1, en_transito_full([$a])[$a] ?? 0, 'Falta 1 en tránsito');
});

prueba('28 · Full con 5 días de cobertura y 10 de reabasto alerta; el sugerido no pasa del disponible en bodega', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 12);
    $pub = publicacion_ligada('ml', 1, 'MLF', '', $a, ['logistica' => 'fulfillment', 'inventory_id' => 'INV1']);
    q("INSERT INTO stock_full (publicacion_id, cuenta_ml_id, producto_id, inventory_id, disponible, actualizado) VALUES (?, 1, ?, 'INV1', 5, NOW())", [$pub, $a]);
    // 7 piezas vendidas en Full en la última semana = 1 por día → le alcanza para 5 días.
    registrar_venta_externa(['origen' => 'api_ml', 'canal_id' => canal_ml_id(), 'cuenta_ml_id' => 1, 'tienda_woo_id' => null, 'numero_venta' => 'F-1',
                             'fecha_venta' => date('Y-m-d', strtotime('-2 days')), 'es_full' => true],
        [['producto_id' => $a, 'publicacion_id' => $pub, 'sku_externo' => 'A1', 'cantidad' => 7, 'precio_unitario' => 100.0]]);
    $c = cobertura_full(1)[0];
    igual(5, (int)round((float)$c['dias']), 'Cobertura de 5 días');
    afirmar(in_array('cobertura', $c['alertas'], true), 'Con alerta de cobertura');
    igual(25, (int)$c['falta'], 'Faltan 1 × 30 − 5');
    evaluar_alertas_full();
    igual(1, (int)valor("SELECT COUNT(*) FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE r.tipo = 'full_cobertura_baja' AND a.producto_id = ? AND a.estado = 'abierta'", [$a]), 'Alerta full_cobertura_baja');
    $s = armar_sugerido_full(1);
    igual(12, $s['cantidades'][$a] ?? 0, 'Sugerido: 25 que faltan, con tope en las 12 de bodega');
});

/* ---------- Fase A: Mercado Libre al día con la documentación vigente (009) ---------- */

prueba('47 · El modo de stock sale de las etiquetas de la cuenta en ML', function () {
    igual('items', ml_modo_stock_de(['tags' => ['normal', 'mshops']]), 'Sin etiquetas especiales: por publicación');
    igual('user_products', ml_modo_stock_de(['tags' => ['user_product_seller']]), 'user_product_seller: User Products');
    igual('multiorigen', ml_modo_stock_de(['tags' => ['user_product_seller', 'multiwarehouse']]), 'multiwarehouse: multiorigen');
    igual('multiorigen', ml_modo_stock_de(['tags' => ['warehouse_management']]), 'warehouse_management: multiorigen');
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $GLOBALS['ml_falso']['tags'] = ['user_product_seller'];
    igual('user_products', ml_detectar_modo(1), 'Volver a detectar lee /users/me');
    igual('user_product_seller', (string)valor('SELECT tags_ml FROM cuentas_ml WHERE id = 1'), 'Guarda las etiquetas');
});

prueba('48 · Multiorigen: un solo envío por User Product a seller_warehouse, con el menor valor y reintento ante 409', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("UPDATE cuentas_ml SET modo_stock = 'multiorigen' WHERE id = 1");
    $a = producto_prueba('A1', 7);
    $p1 = publicacion_ligada('ml', 1, 'MLM10', '', $a, ['up' => 'UP1']);
    $p2 = publicacion_ligada('ml', 1, 'MLM11', '', $a, ['up' => 'UP1']);
    q('UPDATE publicaciones SET colchon = 2 WHERE id = ?', [$p2]);
    igual(5, disponible_para(fila('SELECT * FROM publicaciones WHERE id = ?', [$p1])), 'Las del mismo UP reciben el menor (7 − colchón 2)');

    encolar_stock([$a], true);
    correr_trabajadores();
    afirmar(str_contains((string)valor('SELECT error FROM publicaciones WHERE id = ?', [$p1]), 'depósito'), 'Sin depósito elegido no manda y lo dice');
    igual(0, count(llamadas_ml('PUT', '/user-products/UP1/stock/type/seller_warehouse')), 'Ninguna llamada sin depósito');

    q("UPDATE cuentas_ml SET ml_store_id = 'S1', ml_network_node_id = 'N1', ml_deposito = 'Bodega' WHERE id = 1");
    ml_falso_fallar('PUT', '/user-products/UP1/stock/type/seller_warehouse', 409, 1);
    reenviar_stock_cuenta_ml(1);
    correr_trabajadores();
    igual(5, (int)$GLOBALS['ml_falso']['stock_up']['UP1'], 'ML tiene 5 en el depósito de la bodega');
    igual(2, count(llamadas_ml('PUT', '/user-products/UP1/stock/type/seller_warehouse')), 'Un 409 y el bueno: una sola vez por UP, no una por publicación');
    igual(0, count(llamadas_ml('PUT', '/user-products/UP1/stock/type/selling_address')), 'Nunca usa selling_address (solo AR y CL)');
    igual([null, null], [valor('SELECT error FROM publicaciones WHERE id = ?', [$p1]), valor('SELECT error FROM publicaciones WHERE id = ?', [$p2])], 'Las dos al día');

    $GLOBALS['ml_falso']['stock_up']['UP1'] = 9;   // alguien lo cambió a mano
    q('UPDATE publicaciones SET revisado = NULL');
    q('DELETE FROM cola_stock');
    $r = ml_reconciliar_stock(20);
    igual(1, $r['diferentes'], 'La reconciliación lee seller_warehouse (no suma lo que está en Full)');
    correr_trabajadores();
    igual(5, (int)$GLOBALS['ml_falso']['stock_up']['UP1'], 'Y lo corrige');
});

prueba('49 · User Products sin multiorigen: una sola llamada a PUT /items por User Product', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("UPDATE cuentas_ml SET modo_stock = 'user_products' WHERE id = 1");
    $a = producto_prueba('A1', 6);
    ml_falso_item('MLM20', ['seller_sku' => 'A1', 'user_product_id' => 'UP2']);
    ml_falso_item('MLM21', ['seller_sku' => 'A1', 'user_product_id' => 'UP2']);
    publicacion_ligada('ml', 1, 'MLM20', '', $a, ['up' => 'UP2']);
    $p = publicacion_ligada('ml', 1, 'MLM21', '', $a, ['up' => 'UP2']);
    q('UPDATE publicaciones SET tope = 4 WHERE id = ?', [$p]);
    encolar_stock([$a], true);
    $GLOBALS['ml_falso']['llamadas'] = [];
    correr_trabajadores();
    $puts = array_merge(llamadas_ml('PUT', '/items/MLM20'), llamadas_ml('PUT', '/items/MLM21'));
    igual(1, count($puts), 'Una sola llamada (ML copia el stock a las demás del mismo UP)');
    igual(4, (int)json_decode((string)$puts[0]['cuerpo'], true)['available_quantity'], 'Con el tope más estricto del grupo');
});

prueba('50 · /shipments lleva x-format-new y la fecha límite sale de /sla (expected_date)', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('A1', 5);
    orden_ml(8001, 'MLM1', 'A1', 1, ['envio' => 555001]);
    $GLOBALS['ml_falso']['sla']['555001'] = '2026-12-08T20:00:00.000-00:00';
    notificar_ml(1, 'orders_v2', '/orders/8001');
    correr_trabajadores();
    $esperada = (new DateTimeImmutable('2026-12-08T20:00:00Z'))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    igual($esperada, (string)valor("SELECT fecha_limite_despacho FROM ventas WHERE numero_venta = '8001'"), 'Fecha límite = expected_date en hora local');
    $envios = array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => str_starts_with($l['ruta'], '/shipments'));
    afirmar(count($envios) >= 2, 'Consultó el envío y su SLA');
    foreach ($envios as $l) afirmar(in_array('x-format-new: true', $l['enc'], true), 'Toda llamada a /shipments lleva x-format-new: true (' . $l['ruta'] . ')');
    igual('cross_docking', (string)valor("SELECT logistica FROM ventas WHERE numero_venta = '8001'"), 'Lee la logística del envío');
});

prueba('51 · Un kit virtual de ML se importa sin sincronizar y nunca recibe stock', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    ml_falso_item('MLKV', ['seller_sku' => 'A1', 'tags' => ['kit']]);
    ml_falso_item('MLN', ['seller_sku' => 'A1']);
    ml_falso_item('MLKV2', ['seller_sku' => 'NO-EXISTE', 'tags' => ['kit_virtual']]);
    ml_iniciar_importacion(1);
    correr_trabajadores();
    $kit = fila("SELECT * FROM publicaciones WHERE externo_id = 'MLKV'");
    igual(['kit_ml' => 1, 'sincroniza' => 0], ['kit_ml' => (int)$kit['kit_ml'], 'sincroniza' => (int)$kit['sincroniza']], 'Marcado como kit de ML, sin sincronizar');
    igual(null, disponible_para($kit), 'No se le calcula stock');
    igual(0, count(llamadas_ml('PUT', '/items/MLKV')), 'No se le manda stock');
    igual(5, (int)$GLOBALS['ml_falso']['items']['MLN']['available_quantity'], 'La publicación normal sí lo recibe');
    igual(0, sin_ligar_activas('ml', 1), 'El kit no bloquea encender la sincronización');
});

/* ---------- Fases B a F: despacho, posventa, dinero, métricas y robustez (010) ---------- */

prueba('52 · Imprimir guías: una sola llamada por cuenta de hasta 50, ZIP con varias cuentas y "solo sin imprimir"', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    cuenta_ml_prueba(2);
    producto_prueba('A1', 10);
    orden_ml(9101, 'MLM1', 'A1', 1, ['envio' => 700001]);
    orden_ml(9102, 'MLM1', 'A1', 1, ['envio' => 700002]);
    notificar_ml(1, 'orders_v2', '/orders/9101');
    notificar_ml(1, 'orders_v2', '/orders/9102');
    correr_trabajadores();
    $lista = ventas_con_guia(['cuenta' => 1, 'solo_nuevas' => true]);
    igual(2, count($lista), 'Las dos ventas tienen guía lista');
    $GLOBALS['ml_falso']['llamadas'] = [];
    $r = ml_descargar_guias($lista, 'pdf');
    igual(1, count(llamadas_ml('GET', '/shipment_labels')), 'Una sola llamada para las dos');
    afirmar(str_starts_with((string)$r['contenido'], '%PDF'), 'Regresa el PDF');
    afirmar(str_contains((string)$r['contenido'], '700001,700002'), 'Con los dos envíos');
    marcar_guias_impresas($r['impresas'], usuario_integraciones());
    igual(0, count(ventas_con_guia(['cuenta' => 1, 'solo_nuevas' => true])), 'Ya no salen en "solo sin imprimir"');
    igual(2, count(ventas_con_guia(['cuenta' => 1, 'solo_nuevas' => false])), 'Pero sí para reimprimir');
    if (class_exists('ZipArchive')) {
        orden_ml(9201, 'MLM2', 'A1', 1, ['envio' => 700003]);
        notificar_ml(2, 'orders_v2', '/orders/9201');
        correr_trabajadores();
        $z = ml_descargar_guias(ventas_con_guia([]), 'zpl2');
        igual('application/zip', $z['tipo'], 'Dos cuentas: un ZIP');
        igual(3, count($z['impresas']), 'Con las tres guías');
    }
});

prueba('53 · Despacho: aviso antes de la hora, atraso leído de /delays y texto "Sale hoy"', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('A1', 10);
    orden_ml(9301, 'MLM1', 'A1', 1, ['envio' => 710001]);
    orden_ml(9302, 'MLM1', 'A1', 1, ['envio' => 710002]);
    notificar_ml(1, 'orders_v2', '/orders/9301');
    notificar_ml(1, 'orders_v2', '/orders/9302');
    correr_trabajadores();
    q("UPDATE ventas SET fecha_limite_despacho = NOW() + INTERVAL 30 MINUTE WHERE numero_venta = '9301'");
    q("UPDATE ventas SET fecha_limite_despacho = NOW() - INTERVAL 2 HOUR WHERE numero_venta = '9302'");
    $r = ml_revisar_atrasos(10);
    igual(['por_vencer' => 1, 'atrasados' => 1], $r, 'Un aviso de cada tipo');
    afirmar(str_contains((string)valor("SELECT ml_atraso FROM ventas WHERE numero_venta = '9302'"), 'handling delayed'), 'Anota lo que dice ML del atraso');
    igual(['por_vencer' => 0, 'atrasados' => 0], ml_revisar_atrasos(10), 'No repite los avisos');
    afirmar(str_starts_with((string)texto_despacho(date('Y-m-d H:i:s', strtotime('+1 hour'))), 'Sale hoy') || date('H') === '23', 'Sale hoy HH:MM');
    afirmar(str_starts_with((string)texto_despacho(date('Y-m-d H:i:s', strtotime('-1 hour'))), 'Atrasado'), 'Atrasado');
});

prueba('54 · Comisión de ML y costo del envío por venta; utilidad neta en Reportes', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('A1', 10, ['costo' => 100.0]);
    $GLOBALS['ml_falso']['costos']['720001'] = 80.0;
    orden_ml(9401, 'MLM1', 'A1', 2, ['envio' => 720001, 'sale_fee' => 25.0]);
    notificar_ml(1, 'orders_v2', '/orders/9401');
    correr_trabajadores();
    $v = fila("SELECT comision_ml, costo_envio_ml, ml_envio_estado, ml_envio_subestado FROM ventas WHERE numero_venta = '9401'");
    igual([50.0, 80.0, 'ready_to_ship', 'ready_to_print'], [(float)$v['comision_ml'], (float)$v['costo_envio_ml'], $v['ml_envio_estado'], $v['ml_envio_subestado']], 'Comisión 25 × 2, envío 80 y estado del envío');
    $c = cifras_reporte(date('Y-m-d'), date('Y-m-d', strtotime('+1 day')), ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0]);
    igual(100.0, $c['utilidad'], 'Utilidad: 2 × (150 − 100)');
    igual(-30.0, $c['utilidad_neta'], 'Neta: 100 − 50 − 80');
});

prueba('55 · Reclamo y devolución: llegan solos; revisada OK vuelve al stock y con falla queda como merma', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    orden_ml(9501, 'MLM1', 'A1', 2, ['envio' => 730001]);
    notificar_ml(1, 'orders_v2', '/orders/9501');
    correr_trabajadores();
    $vid = (int)valor("SELECT id FROM ventas WHERE numero_venta = '9501'");
    $GLOBALS['ml_falso']['reclamos']['5001'] = ['id' => 5001, 'resource' => 'order', 'resource_id' => 9501, 'type' => 'mediations', 'stage' => 'claim',
        'status' => 'opened', 'reason_id' => 'PDD9939', 'related_entities' => ['return'],
        'players' => [['role' => 'respondent', 'type' => 'seller', 'available_actions' => [['action' => 'send_message_to_complainant']]]],
        'date_created' => gmdate('c'), 'last_updated' => gmdate('c')];
    $GLOBALS['ml_falso']['devoluciones']['5001'] = ['id' => 6001, 'status' => 'shipped', 'shipments' => [['status' => 'shipped', 'tracking_number' => 'RET123']]];
    notificar_ml(1, 'claims', '/post-purchase/v1/claims/5001');
    correr_trabajadores();
    $r = fila('SELECT * FROM reclamos_ml WHERE claim_id = 5001');
    igual([$vid, 'opened', 'send_message_to_complainant'], [(int)$r['venta_id'], $r['estado'], $r['accion_pendiente']], 'Reclamo ligado a su venta, con lo que espera ML');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'reclamo_ml'"), 'Avisa del reclamo');
    $d = fila('SELECT * FROM devoluciones_ml WHERE return_id = 6001');
    igual([$vid, 'RET123', 99.5, 'pendiente'], [(int)$d['venta_id'], $d['guia'], (float)$d['costo'], $d['revision']], 'Devolución con guía, costo y por revisar');

    q("UPDATE ventas SET estado = 'despachada' WHERE id = ?", [$vid]);
    q('UPDATE productos SET stock = stock - 2, reservado = GREATEST(0, reservado - 2) WHERE id = ?', [$a]);   // como si se hubiera surtido
    $antes = (int)stock_de($a)['stock'];
    igual(1, registrar_bodega_devolucion((int)$d['id'], 'reingreso', [$a => 1], 'Caja bien', usuario_integraciones()), 'Un movimiento de devolución');
    igual($antes + 1, (int)stock_de($a)['stock'], 'Vuelve al stock: 1 pieza');
    falla(fn() => registrar_bodega_devolucion((int)$d['id'], 'reingreso', [$a => 1], '', usuario_integraciones()), 'La bodega no registra dos veces', 'ya registró');

    q("INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, venta_id) VALUES (1, 6002, 5001, ?)", [$vid]);
    $d2 = (int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6002');
    $antes = (int)stock_de($a)['stock'];
    registrar_bodega_devolucion($d2, 'merma', [$a => 1], 'Golpeado', usuario_integraciones());
    igual($antes, (int)stock_de($a)['stock'], 'Merma: entra y sale como dañada');
    igual('merma', (string)valor('SELECT decision FROM devoluciones_ml WHERE id = ?', [$d2]), 'Queda como merma');
    igual(1, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'danado' AND motivo LIKE 'DEVOLUCIÓN ML: GOLPEADO%'"), 'El dañado lleva la nota como motivo');
});

/** Venta despachada de ML con un reclamo y su devolución por revisar. Regresa [venta_id, devolucion_id, producto_id]. */
function devolucion_prueba(array $acciones, array $extra = []): array
{
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    foreach ($extra['ordenes'] ?? [9601] as $o) orden_ml($o, 'MLM1', 'A1', 1, ['envio' => 740001, 'pack' => isset($extra['ordenes']) ? 8801 : null]);
    notificar_ml(1, 'orders_v2', '/orders/' . ($extra['ordenes'] ?? [9601])[0]);
    correr_trabajadores();
    $vid = (int)valor('SELECT id FROM ventas ORDER BY id DESC LIMIT 1');
    q("UPDATE ventas SET estado = 'despachada' WHERE id = ?", [$vid]);
    $GLOBALS['ml_falso']['reclamos']['5101'] = ['id' => 5101, 'resource' => 'order', 'resource_id' => ($extra['ordenes'] ?? [9601])[0], 'type' => 'returns',
        'stage' => 'claim', 'status' => 'opened', 'reason_id' => 'PDD9939', 'related_entities' => ['return'],
        'players' => [['role' => 'respondent', 'type' => 'seller', 'available_actions' => array_map(fn($x) => ['action' => $x], $acciones)]],
        'date_created' => gmdate('c'), 'last_updated' => gmdate('c')];
    $GLOBALS['ml_falso']['devoluciones']['5101'] = ['id' => 6101, 'status' => 'delivered', 'subtype' => 'return_total', 'status_money' => 'retained',
        'related_entities' => ['reviews'], 'shipments' => [['status' => 'delivered', 'tracking_number' => 'RET9']]] + (isset($extra['ordenes']) ? ['orders' => array_map(fn($o) => ['order_id' => $o], $extra['ordenes'])] : []);
    $GLOBALS['ml_falso']['triage']['6101'] = [['resource_reviews' => [['product_condition' => 'damaged', 'benefited' => 'buyer', 'seller_status' => 'pending']]]];
    $GLOBALS['ml_falso']['motivos']['5101'] = [
        ['id' => 'R4', 'name' => 'SRF4', 'detail' => 'Llegó incompleto', 'position' => 2, 'apply' => $extra['apply'] ?? 'package'],
        ['id' => 'R2', 'name' => 'SRF2', 'detail' => 'Llegó dañado', 'position' => 1, 'apply' => $extra['apply'] ?? 'package'],
        ['id' => 'R7', 'name' => 'SRF7', 'detail' => 'Es otro producto', 'position' => 3, 'apply' => $extra['apply'] ?? 'package'],
    ];
    notificar_ml(1, 'claims', '/post-purchase/v1/claims/5101');
    correr_trabajadores();
    return [$vid, (int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6101'), $a];
}

/** Foto de evidencia en datos/evidencias, como si se hubiera subido en la ficha. */
function foto_evidencia_prueba(string $nombre): array
{
    $ruta = CARPETA_EVIDENCIAS . '/prueba-' . $nombre;
    if (!is_dir(BASE_DIR . '/' . CARPETA_EVIDENCIAS)) mkdir(BASE_DIR . '/' . CARPETA_EVIDENCIAS, 0750, true);
    file_put_contents(BASE_DIR . '/' . $ruta, "\xFF\xD8\xFF\xE0 foto $nombre");
    $GLOBALS['__fotos_prueba'][] = BASE_DIR . '/' . $ruta;
    return ['tipo' => 'foto', 'ruta' => $ruta];
}

function borrar_fotos_prueba(): void
{
    foreach ($GLOBALS['__fotos_prueba'] ?? [] as $f) @unlink($f);
    $GLOBALS['__fotos_prueba'] = [];
}

prueba('59 · Devolución: datos de ML y triage; revisión OK sin cuerpo; si ML no la permite, la bodega sí registra', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba([]);
    $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
    igual(['return_total', 'retained', 'reviews', 'damaged'], [$d['subtipo'], $d['estado_dinero'], $d['entidades'], json_decode($d['triage'], true)['product_condition']],
        'Guarda subtipo, dinero, entidades y lo que dijo la revisión de ML');
    $err = revision_ml_devolucion($id, 'ok', '', '', [], usuario_integraciones());
    afirmar(str_contains((string)$err, 'no permite revisar'), 'Sin return_review_ok no se manda: ' . $err);
    igual(0, count($GLOBALS['ml_falso']['revisiones']['6101'] ?? []), 'No llamó a return-review');
    igual(1, registrar_bodega_devolucion($id, 'reingreso', [$a => 1], '', usuario_integraciones()), 'La bodega sí registra');

    $GLOBALS['ml_falso']['reclamos']['5101']['players'][0]['available_actions'] = [['action' => 'return_review_ok'], ['action' => 'return_review_fail']];
    igual(null, enviar_revision_ml($id), 'Al reintentar, ML ya la permite');
    igual([['cuerpo' => null]], $GLOBALS['ml_falso']['revisiones']['6101'], 'OK: una llamada sin cuerpo');
    afirmar(valor('SELECT revisado_ml FROM devoluciones_ml WHERE id = ?', [$id]) !== null, 'Queda como aceptada por ML');
    igual(['R2', 'R4', 'R7'], array_column(ml_motivos_falla(fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id])), 'id'), 'Motivos de ML ordenados por position');
});

prueba('60 · Falla con motivo SRF2: sin fotos da error claro; con fotos las sube y manda reason, message y attachments', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_ok', 'return_review_fail']);
    try {
        falla(fn() => revision_ml_devolucion($id, 'falla', 'R2', 'Golpeado', [], usuario_integraciones()), 'SRF2 sin fotos', 'pide fotos');
        falla(fn() => revision_ml_devolucion($id, 'falla', 'NOEXISTE', '', [], usuario_integraciones()), 'Motivo que no es de ML', 'lista de Mercado Libre');
        falla(fn() => revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R2', 'inventario' => 'merma', 'cantidades' => [$a => 1]], [], usuario_integraciones()),
            'Desde la ficha también valida antes de mover', 'pide fotos');
        igual(0, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'devolucion'"), 'No movió el inventario');
        igual(0, count($GLOBALS['ml_falso']['revisiones']['6101'] ?? []), 'No llamó a ML');

        $fotos = [foto_evidencia_prueba('uno.jpg'), foto_evidencia_prueba('dos.jpg')];
        igual(null, revision_ml_devolucion($id, 'falla', 'R2', 'Golpeado en una esquina', $fotos, usuario_integraciones()), 'ML la aceptó');
        igual(2, count(llamadas_ml('POST', '/post-purchase/v1/claims/5101/returns/attachments')), 'Subió las 2 fotos (form-data)');
        igual([['cuerpo' => ['reason' => 'R2', 'message' => 'Golpeado en una esquina', 'attachments' => ['ml-1-prueba-uno.jpg', 'ml-2-prueba-dos.jpg']]]],
            $GLOBALS['ml_falso']['revisiones']['6101'], 'Manda el id del motivo, el mensaje y los file_name');
        $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
        igual(['R2', 'SRF2', 'falla'], [$d['motivo_ml_id'], $d['motivo_ml_nombre'], $d['revision']], 'Guarda el motivo de ML');
        igual(['ml-1-prueba-uno.jpg', 'ml-2-prueba-dos.jpg'], json_decode($d['attachments_ml'], true), 'Guarda los attachments');
        falla(fn() => revision_ml_devolucion($id, 'ok', '', '', [], usuario_integraciones()), 'No se manda dos veces', 'ya tiene la revisión');
        igual(null, revision_ml_devolucion_sin_fotos_ok($id), 'Un motivo sin fotos (SRF7) no las pide');
    } finally {
        borrar_fotos_prueba();
    }
});

/** SRF7 no exige fotos: se valida sin adjuntos en otra devolución del mismo reclamo. */
function revision_ml_devolucion_sin_fotos_ok(int $id): ?string
{
    q('INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, venta_id) SELECT cuenta_ml_id, 6102, claim_id, venta_id FROM devoluciones_ml WHERE id = ?', [$id]);
    return revision_ml_devolucion((int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6102'), 'falla', 'R7', 'Otro modelo', [], usuario_integraciones());
}

prueba('61 · Carrito con motivo por orden (apply: order): una revisión por orden con order_id', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_fail'], ['ordenes' => [9701, 9702], 'apply' => 'order']);
    igual('9701,9702', (string)valor('SELECT ordenes_ml FROM devoluciones_ml WHERE id = ?', [$id]), 'Guarda las órdenes de la devolución');
    igual(null, revision_ml_devolucion($id, 'falla', 'R7', 'No es el modelo', [], usuario_integraciones()), 'ML aceptó');
    igual([9701, 9702], array_map(fn($r) => $r['cuerpo']['order_id'], $GLOBALS['ml_falso']['revisiones']['6101']), 'Una llamada por orden');
    afirmar(!isset($GLOBALS['ml_falso']['revisiones']['6101'][0]['cuerpo']['attachments']), 'Sin fotos no manda attachments');
});

prueba('62 · Si ML rechaza la revisión queda el error; Reintentar no repite movimientos ni lo que ya aceptó', function () {
    simuladores_limpios();
    [$vid, $id, $a] = devolucion_prueba(['return_review_ok', 'return_review_fail'], ['ordenes' => [9801, 9802], 'apply' => 'order']);
    falla(fn() => revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R4', 'inventario' => 'merma', 'cantidades' => [$a => 1]], [], usuario_integraciones()),
        'SRF4 sin fotos', 'pide fotos');
    try {
        ml_falso_fallar('POST', '/post-purchase/v1/returns/6101/return-review', 400, 1, 1);   // la 1.ª orden pasa; la 2.ª responde 400
        $id_foto = foto_evidencia_prueba('cuatro.jpg');
        q('UPDATE devoluciones_ml SET fotos = ? WHERE id = ?', [json_encode([$id_foto['ruta']]), $id]);   // foto ya subida en la ficha
        $err = revisar_devolucion_ml($id, ['resultado' => 'falla', 'motivo_ml' => 'R4', 'mensaje' => 'Faltan piezas', 'inventario' => 'merma', 'cantidades' => [$a => 1]], [], usuario_integraciones());
        afirmar(str_contains((string)$err, '400'), 'ML respondió error: ' . $err);
        $d = fila('SELECT * FROM devoluciones_ml WHERE id = ?', [$id]);
        igual(['merma', '9801', null], [$d['decision'], $d['ordenes_revisadas'], $d['revisado_ml']], 'La bodega quedó; ML aceptó solo la primera orden');
        $movs = (int)valor('SELECT COUNT(*) FROM movimientos');
        igual(null, enviar_revision_ml($id), 'Al reintentar ML acepta');
        igual($movs, (int)valor('SELECT COUNT(*) FROM movimientos'), 'Reintentar no repite movimientos');
        igual([9801, 9802], array_map(fn($r) => $r['cuerpo']['order_id'], $GLOBALS['ml_falso']['revisiones']['6101']), 'No repite la orden que ya aceptó');
        igual(1, count(llamadas_ml('POST', '/post-purchase/v1/claims/5101/returns/attachments')), 'No vuelve a subir la foto');
        igual(null, valor('SELECT error_ml FROM devoluciones_ml WHERE id = ?', [$id]), 'Se borra el error');
    } finally {
        borrar_fotos_prueba();
    }
});

prueba('56 · Preguntas: llegan solas, se responden desde la app y la reconciliación cierra las respondidas en ML', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $GLOBALS['ml_falso']['preguntas']['801'] = ['id' => 801, 'item_id' => 'MLM1', 'text' => '¿Tienes en negro?', 'status' => 'UNANSWERED', 'date_created' => gmdate('c')];
    $GLOBALS['ml_falso']['preguntas']['802'] = ['id' => 802, 'item_id' => 'MLM1', 'text' => '¿Envío a Juárez?', 'status' => 'UNANSWERED', 'date_created' => gmdate('c')];
    notificar_ml(1, 'questions', '/questions/801');
    correr_trabajadores();
    igual(1, (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'"), 'Llegó por notificación');
    ml_reconciliar_preguntas(10);
    igual(2, (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'"), 'La reconciliación trae la que no se notificó');
    responder_pregunta_ml((int)valor('SELECT id FROM preguntas_ml WHERE question_id = 801'), 'Sí, en negro', usuario_integraciones());
    igual('Sí, en negro', $GLOBALS['ml_falso']['respuestas']['801'], 'Se publicó en ML');
    $GLOBALS['ml_falso']['preguntas']['802']['status'] = 'ANSWERED';   // la respondieron directo en ML
    ml_reconciliar_preguntas(10);
    igual(0, (int)valor("SELECT COUNT(*) FROM preguntas_ml WHERE estado = 'UNANSWERED'"), 'Ya no quedan sin responder');
});

prueba('57 · Tablero por cuenta, visitas y conversión, y la reposición de Full que sugiere ML', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 10);
    $GLOBALS['ml_falso']['reputacion'] = ['level_id' => '4_light_green', 'power_seller_status' => 'gold',
        'metrics' => ['claims' => ['rate' => 0.012], 'delayed_handling_time' => ['rate' => 0.05], 'cancellations' => ['rate' => 0.0], 'sales' => ['completed' => 340]]];
    ml_leer_metricas_cuentas(10, true);
    $t = tablero_cuentas_ml()[0];
    igual(['4_light_green', 1.2, 5.0, 340, 45], [$t['nivel'], $t['reclamos'], $t['atrasos'], $t['ventas_60d'], $t['respuesta_min']], 'Reputación, tasas, ventas y tiempo de respuesta');

    $p = publicacion_ligada('ml', 1, 'MLM1', '', $a, ['up' => 'UPF1']);
    $GLOBALS['ml_falso']['visitas']['MLM1'] = 200;
    orden_ml(9701, 'MLM1', 'A1', 3);
    notificar_ml(1, 'orders_v2', '/orders/9701');
    correr_trabajadores();
    ml_leer_visitas(10);
    igual(200, (int)valor('SELECT visitas_30d FROM publicaciones WHERE id = ?', [$p]), 'Guarda las visitas de 30 días');
    $c = conversion_publicaciones()[0];
    igual([200, 3, 1.5], [$c['visitas'], $c['vendidas'], $c['conversion']], 'Conversión: 3 ÷ 200');

    $GLOBALS['ml_falso']['reposicion'] = [['user_product_id' => 'UPF1', 'quantity' => 12, 'urgency' => 'URGENT']];
    ml_leer_reposicion_full(10);
    igual(['cantidad' => 12, 'urgencia' => 'URGENT'], array_intersect_key((array)sugerencia_full_ml(1, $a), ['cantidad' => 1, 'urgencia' => 1]), 'Sugerencia de ML por modelo y cuenta');
});

prueba('58 · Notificaciones perdidas entran a la bandeja una sola vez; stock-locations reencola el producto', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('A1', 5);
    publicacion_ligada('ml', 1, 'MLM1', '', $a, ['up' => 'UPS1']);
    q('DELETE FROM cola_stock');
    q("UPDATE ajustes_app SET valor = 'APP123' WHERE clave = 'ml_app_id'");
    olvidar_caches();
    $GLOBALS['ml_falso']['perdidas'] = [
        ['_id' => 'a1', 'user_id' => 111, 'topic' => 'orders_v2', 'resource' => '/orders/9801', 'sent' => '2026-12-07T10:00:00.000Z'],
        ['_id' => 'a2', 'user_id' => 111, 'topic' => 'stock-locations', 'resource' => '/user-products/UPS1/stock', 'sent' => '2026-12-07T10:01:00.000Z'],
        ['_id' => 'a3', 'user_id' => 999, 'topic' => 'orders_v2', 'resource' => '/orders/1', 'sent' => '2026-12-07T10:02:00.000Z'],
    ];
    $r = ml_leer_notificaciones_perdidas(10);
    igual(2, $r['nuevas'], 'Dos de cuentas conocidas (la de otro usuario se ignora)');
    igual(0, ml_leer_notificaciones_perdidas(10)['nuevas'], 'Leerlas otra vez no duplica');
    afirmar((bool)array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['ruta'] === '/missed_feeds' && ($l['query']['app_id'] ?? '') === 'APP123'), 'Usa el app_id');
    procesar_eventos(50, 10);
    igual(1, (int)valor('SELECT COUNT(*) FROM cola_stock WHERE producto_id = ?', [$a]), 'stock-locations encoló el producto para revisarlo');
});

prueba('85 · PKCE (S256): la URL lleva el challenge del verifier guardado en sesión; el intercambio manda code_verifier y la renovación no', function () {
    simuladores_limpios();
    // Vector del RFC 7636 (apéndice B)
    igual('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', ml_base64url(hash('sha256', 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', true)), 'Vector conocido del RFC 7636');

    q("INSERT INTO cuentas_ml (id, alias) VALUES (1, 'Cuenta 1')");
    $_SESSION = [];
    $url = ml_url_autorizacion(1);
    parse_str((string)parse_url($url, PHP_URL_QUERY), $qs);
    igual('S256', $qs['code_challenge_method'] ?? null, 'Método S256');
    afirmar((bool)preg_match('/^[A-Za-z0-9_-]{43}$/', (string)($qs['code_challenge'] ?? '')), 'code_challenge de 43 caracteres base64url: ' . ($qs['code_challenge'] ?? ''));
    $verificador = (string)($_SESSION['ml_oauth'][$qs['state']]['verificador'] ?? '');
    afirmar((bool)preg_match('/^[A-Za-z0-9_-]{43,128}$/', $verificador), 'El verifier vive en la sesión junto al state');
    igual(ml_base64url(hash('sha256', $verificador, true)), $qs['code_challenge'], 'challenge = base64url(sha256(verifier))');
    afirmar(!str_contains($url, $verificador), 'El verifier no viaja en la URL');

    // Intercambio del código: manda code_verifier y lo gasta
    ml_completar_conexion($qs['state'], 'CODIGO-PRUEBA', como('admin'));
    $tok = array_values(array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['ruta'] === '/oauth/token'));
    parse_str((string)$tok[0]['cuerpo'], $form);
    igual('authorization_code', $form['grant_type'] ?? null, 'Primero el cambio del código');
    igual($verificador, $form['code_verifier'] ?? null, 'Manda el code_verifier guardado');
    igual('conectada', valor('SELECT estado_conexion FROM cuentas_ml WHERE id = 1'), 'La cuenta quedó conectada');
    afirmar(!isset($_SESSION['ml_oauth'][$qs['state']]), 'El state y su verifier se usan una sola vez');
    igual(0, (int)valor('SELECT COUNT(*) FROM log_integracion WHERE ruta LIKE ? OR error LIKE ?', ["%$verificador%", "%$verificador%"]), 'El verifier no va al log');
    igual(0, (int)valor('SELECT COUNT(*) FROM bitacora WHERE detalle LIKE ?', ["%$verificador%"]), 'El verifier no va a la bitácora');

    // Una sesión que no tiene el verifier (otra ventana, o abierta antes del cambio): error claro y nada sale a ML
    $_SESSION['ml_oauth']['state-viejo'] = ['cuenta' => 1, 't' => time()];
    $antes = count($GLOBALS['ml_falso']['llamadas']);
    falla(fn() => ml_completar_conexion('state-viejo', 'CODIGO-2', como('admin')), 'Sin verifier en la sesión', 'La conexión expiró o se abrió en otra ventana. Vuelve a dar clic en Conectar.');
    igual($antes, count($GLOBALS['ml_falso']['llamadas']), 'Sin verifier no se llama a ML');

    // La renovación con refresh_token no lleva PKCE
    q('UPDATE cuentas_ml SET token_expira = NOW() - INTERVAL 1 HOUR WHERE id = 1');
    ml_token(1);
    $tok = array_values(array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['ruta'] === '/oauth/token'));
    parse_str((string)end($tok)['cuerpo'], $form);
    igual('refresh_token', $form['grant_type'] ?? null, 'La última es la renovación');
    afirmar(!isset($form['code_verifier']), 'La renovación no manda code_verifier');
    $_SESSION = [];
});


prueba('86 · Temas de ML: messages se ignora, user_products_families llega a user products y un tema sin procesador se descarta a las 24 h', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $msg = notificar_ml(1, 'messages', '/messages/abc');
    $fam = notificar_ml(1, 'user_products_families', '/user-products-families/MLMF1');
    $viejo = notificar_ml(1, 'tema_inventado', '/algo/1');
    $nuevo = notificar_ml(1, 'tema_inventado', '/algo/2');
    q('UPDATE eventos_entrantes SET recibido = NOW() - INTERVAL 25 HOUR WHERE id = ?', [$viejo]);
    q('UPDATE eventos_entrantes SET recibido = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$nuevo]);
    procesar_eventos();
    $ev = fn(int $id) => fila('SELECT estado, error FROM eventos_entrantes WHERE id = ?', [$id]);

    igual('ignorado', $ev($msg)['estado'], 'messages queda ignorado');
    igual(null, $ev($msg)['error'], 'messages se ignora sin error');
    igual('ignorado', $ev($fam)['estado'], 'user_products_families pasa por el procesador de user products (sin User Product en el recurso: se ignora)');
    afirmar(!valor("SELECT 1 FROM eventos_entrantes WHERE tema = 'importar_publicaciones' AND cuenta_ml_id = 1"), 'y nunca lanza la importación completa');
    igual(['estado' => 'ignorado', 'error' => 'Tema sin procesador: tema_inventado'], $ev($viejo), 'Tema sin procesador de 25 h: ignorado con el mensaje');
    igual('pendiente', $ev($nuevo)['estado'], 'Tema sin procesador de 1 h: sigue pendiente');

    $d = datos_resumen_integraciones();
    igual([['tema_inventado', 1]], array_map(fn($t) => [$t['tema'], (int)$t['n']], $d['temas_sin_procesador']), 'Integraciones → Resumen lista el tema descartado');
});

prueba('93 · Importación con /items/bulk: 3 publicaciones terminan con "leídas = 3" y nunca se llama a /items?ids= (410)', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    foreach (['MLM71' => 'B1', 'MLM72' => 'B2', 'MLM73' => 'B3'] as $id => $sku) ml_falso_item($id, ['seller_sku' => $sku, 'available_quantity' => 4]);
    afirmar(ml_iniciar_importacion(1) !== null, 'Arranca la importación');
    for ($i = 0; $i < 5; $i++) procesar_eventos();
    igual('3', (string)ajuste_app_fresco('ml_importacion_1_cuenta'), 'Leídas = 3');
    afirmar(ajuste_app_fresco('ml_importacion_1_fin') !== '', 'La importación terminó');
    igual(3, (int)valor("SELECT COUNT(*) FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = 1"), 'Las 3 publicaciones quedaron guardadas');
    igual([], llamadas_ml('GET', '/items'), 'Ninguna llamada al multiget retirado');
    $bulk = llamadas_ml('GET', '/items/bulk');
    igual(1, count($bulk), 'Una sola llamada a /items/bulk para las 3');
    igual('MLM71,MLM72,MLM73', $bulk[0]['query']['ids'] ?? null, 'Con los 3 ids');
    afirmar(!isset($bulk[0]['query']['attributes']), 'La importación pide el item completo');
    igual('all', $bulk[0]['query']['include_attributes'] ?? null, 'Con los atributos de las variaciones');
    igual(0, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE tema = 'importar_publicaciones' AND estado <> 'hecho'"), 'Ningún evento quedó reintentándose');
});

prueba('94 · La revisión de stock lee las publicaciones con /items/bulk y attributes=body.…', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    ml_falso_item('MLM81', ['seller_sku' => 'S1', 'available_quantity' => 7]);
    ml_falso_item('MLM82', ['seller_sku' => 'S2', 'available_quantity' => 2]);
    ml_iniciar_importacion(1);
    procesar_eventos();
    $GLOBALS['ml_falso']['llamadas'] = [];
    $pubs = filas("SELECT * FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = 1 ORDER BY externo_id");
    $leido = ml_stock_publicado_items(1, $pubs);
    igual([7, 2], array_map(fn($p) => $leido[(int)$p['id']] ?? null, $pubs), 'Cantidad publicada de cada una');
    $bulk = llamadas_ml('GET', '/items/bulk');
    igual(1, count($bulk), 'Una llamada a /items/bulk');
    igual('body.id,body.status,body.sub_status,body.available_quantity,body.variations', $bulk[0]['query']['attributes'] ?? null, 'attributes con el prefijo body.');
    igual([], llamadas_ml('GET', '/items'), 'Sin /items?ids=');
    igual(['code' => 200, 'body' => ['id' => 'X', 'title' => 'T'], 'id' => 'X'], ml_normalizar_bulk(['results' => [['id' => 'X', 'title' => 'T']]])[0], 'Otra envoltura de bulk se normaliza a code/body/id');
    igual(['code' => 200, 'body' => ['status' => 'active', 'id' => 'Y'], 'id' => 'Y'], ml_normalizar_bulk(['Y' => ['body' => '{"status":"active"}']])[0], 'Mapa por id con body en texto JSON');
});

prueba('95 · Visitas: una llamada por publicación; si una falla, las demás sí se guardan', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    foreach (['MLM91' => 120, 'MLM92' => 0, 'MLM93' => 45] as $id => $v) {
        ml_falso_item($id, ['seller_sku' => "V$id"]);
        $GLOBALS['ml_falso']['visitas'][$id] = $v;
    }
    $GLOBALS['ml_falso']['visitas_fallan'] = ['MLM92'];
    ml_iniciar_importacion(1);
    procesar_eventos();
    $GLOBALS['ml_falso']['llamadas'] = [];
    $r = ml_leer_visitas(10);
    $llamadas = llamadas_ml('GET', '/items/visits');
    igual(3, count($llamadas), 'Una llamada por publicación');
    igual(['MLM91', 'MLM92', 'MLM93'], array_map(fn($l) => $l['query']['ids'], $llamadas), 'Cada una con un solo id');
    igual(['items' => 2, 'errores' => 1], $r, 'Dos guardadas y una con error');
    $v = fn(string $id) => fila("SELECT visitas_30d, visitas_actualizadas FROM publicaciones WHERE externo_id = ?", [$id]);
    igual([120, 45], [(int)$v('MLM91')['visitas_30d'], (int)$v('MLM93')['visitas_30d']], 'Las que respondieron guardan sus visitas');
    igual(null, $v('MLM92')['visitas_30d'], 'La que falló queda sin visitas');
    afirmar($v('MLM92')['visitas_actualizadas'] !== null, 'pero marcada, para no reintentarla hasta mañana');
    $GLOBALS['ml_falso']['llamadas'] = [];
    ml_leer_visitas(10);
    igual([], llamadas_ml('GET', '/items/visits'), 'En la siguiente vuelta no se vuelve a pedir nada');
});

/** Importa 3 publicaciones con la forma de /items/bulk elegida; regresa los contadores de la corrida. */
function importar_tres_con_forma(string $forma, array $sin_lectura = []): array
{
    reiniciar_bd();   // cada corrida desde cero (dos importaciones en el mismo segundo serían el mismo evento)
    simuladores_limpios();
    cuenta_ml_prueba(1);
    foreach (['MLM61' => 'F1', 'MLM62' => 'F2', 'MLM63' => 'F3'] as $id => $sku) ml_falso_item($id, ['seller_sku' => $sku, 'available_quantity' => 3]);
    $GLOBALS['ml_falso']['forma_bulk'] = $forma;
    $GLOBALS['ml_falso']['sin_lectura'] = $sin_lectura;
    ml_iniciar_importacion(1);
    for ($i = 0; $i < 4; $i++) procesar_eventos();
    return [
        'leidas' => (int)ajuste_app_fresco('ml_importacion_1_cuenta'),
        'guardadas' => (int)ajuste_app_fresco('ml_importacion_1_guardadas'),
        'errores' => (int)ajuste_app_fresco('ml_importacion_1_errores'),
        'en_tabla' => (int)valor("SELECT COUNT(*) FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = 1"),
        'uno_por_uno' => count(array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['metodo'] === 'GET' && preg_match('#^/items/MLM6\d$#', $l['ruta']))),
    ];
}

prueba('96 · /items/bulk en sus tres formas ([{code, body}], [{id, body}] y [{id, body sin id}]): 3 publicaciones, 3 guardadas', function () {
    foreach (['a', 'b', 'c'] as $forma) {
        $r = importar_tres_con_forma($forma);
        igual(['leidas' => 3, 'guardadas' => 3, 'errores' => 0, 'en_tabla' => 3, 'uno_por_uno' => 0], $r, "Forma $forma");
        igual(['MLM61', 'MLM62', 'MLM63'], array_column(filas("SELECT externo_id FROM publicaciones WHERE cuenta_ml_id = 1 ORDER BY externo_id"), 'externo_id'), "Forma $forma: cada una con su id");
    }
    // La revisión de stock hereda la corrección: lee available_quantity aunque el id venga en la raíz.
    $GLOBALS['ml_falso']['forma_bulk'] = 'c';
    $pubs = filas("SELECT * FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = 1 ORDER BY externo_id");
    igual([3, 3, 3], array_values(ml_stock_publicado_items(1, $pubs)), 'Stock leído con la forma c');
});

prueba('97 · Si /items/bulk responde algo ilegible, cada publicación se pide sola con GET /items/{id} y se guarda igual', function () {
    $r = importar_tres_con_forma('ilegible');
    igual(['leidas' => 3, 'guardadas' => 3, 'errores' => 0, 'en_tabla' => 3, 'uno_por_uno' => 3], $r, 'Respaldo uno por uno');
    $uno = llamadas_ml('GET', '/items/MLM61');
    igual('all', $uno[0]['query']['include_attributes'] ?? null, 'El respaldo de la importación también pide los atributos de las variaciones');
    // Uno que tampoco se puede leer solo: se cuenta como error y no frena a los demás.
    $r = importar_tres_con_forma('ilegible', ['MLM62']);
    igual(['leidas' => 3, 'guardadas' => 2, 'errores' => 1, 'en_tabla' => 2], array_diff_key($r, ['uno_por_uno' => 1]), 'Dos guardadas y una con error');
});

prueba('98 · Si ninguna publicación se puede leer, el evento queda en error con el mensaje claro (no en "hecho")', function () {
    $r = importar_tres_con_forma('ilegible', ['MLM61', 'MLM62', 'MLM63']);
    igual(0, $r['en_tabla'], 'Nada guardado');
    $e = fila("SELECT estado, error FROM eventos_entrantes WHERE tema = 'importar_publicaciones' ORDER BY id DESC LIMIT 1");
    igual('error', $e['estado'], 'El evento queda en error, sin reintentos que no lo arreglan');
    igual('Mercado Libre respondió la página pero ninguna publicación se pudo leer (formato de /items/bulk)', $e['error'], 'Con el mensaje claro');
    igual('', ajuste_app_fresco('ml_importacion_1_fin'), 'La importación no se da por terminada');
    $d = datos_resumen_integraciones();
    $c = array_values(array_filter($d['cuentas'], fn($x) => (int)$x['id'] === 1))[0];
    igual($e['error'], $c['importacion']['error'], 'La tarjeta de la cuenta muestra el error');
});

prueba('99 · ml_bulk_muestra guarda solo las llaves de la respuesta, nunca los valores', function () {
    importar_tres_con_forma('b');
    $m = ajuste_app_fresco('ml_bulk_muestra');
    afirmar(str_starts_with($m, 'raiz: id,body · body: id,title,'), "Llaves de la raíz y del body: $m");
    foreach (['MLM61', 'F1', 'Publicación'] as $valor) afirmar(!str_contains($m, $valor), "No guarda valores ($valor)");
});

/** Orden de ML con fecha (para el historial): un renglón de la publicación $item. */
function orden_ml_fecha(int $id, string $item, string $fecha, string $estado = 'paid', int $cantidad = 1, float $precio = 100.0): void
{
    if (!isset($GLOBALS['ml_falso']['items'][$item])) ml_falso_item($item, ['seller_sku' => "SKU-$item"]);
    ml_falso_orden($id, ['status' => $estado, 'date_created' => date('Y-m-d\TH:i:s.000P', strtotime($fecha)), 'total_amount' => $cantidad * $precio,
        'order_items' => [['item' => ['id' => $item, 'variation_id' => null, 'seller_sku' => "SKU-$item", 'title' => "Publicación $item"],
                           'quantity' => $cantidad, 'unit_price' => $precio, 'sale_fee' => 12.5]]]);
}

/** Procesa la bandeja hasta que no quede nada pendiente (o 200 vueltas). */
function vaciar_bandeja(): void
{
    for ($i = 0; $i < 200; $i++) {
        $r = procesar_eventos(100, 30.0);
        if (!$r['hechos'] && !$r['ignorados'] && !$r['errores']) break;
    }
}

prueba('100 · Cada orden de ML queda en ml_ordenes (sombra y real) sin tocar inventario; en real lleva su venta_id', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    $a = producto_prueba('MO1', 10);
    orden_ml(3001, 'MLM301', 'MO1', 2, ['sale_fee' => 30.0]);
    orden_ml(3002, 'MLM301', 'MO1', 1, ['status' => 'cancelled']);
    $antes = ['stock' => stock_de($a), 'movs' => (int)valor('SELECT COUNT(*) FROM movimientos'), 'ventas' => (int)valor('SELECT COUNT(*) FROM ventas')];
    notificar_ml(1, 'orders_v2', '/orders/3001');
    notificar_ml(1, 'orders_v2', '/orders/3002');
    procesar_eventos();
    igual(['3001' => 'paid', '3002' => 'cancelled'], array_column(filas('SELECT order_id, estado FROM ml_ordenes WHERE cuenta_ml_id = 1 ORDER BY order_id'), 'estado', 'order_id'), 'Las dos órdenes, con su estado');
    igual(['total' => '300.00', 'comision' => '60.00', 'venta_id' => null], fila('SELECT total, comision, venta_id FROM ml_ordenes WHERE order_id = 3001'), 'Total y comisión (sale_fee × cantidad)');
    igual(['cantidad' => 2, 'producto_id' => $a], array_map('intval', fila('SELECT cantidad, producto_id FROM ml_ordenes_partidas WHERE order_id = 3001')), 'Su partida, ligada al producto');
    igual($antes, ['stock' => stock_de($a), 'movs' => (int)valor('SELECT COUNT(*) FROM movimientos'), 'ventas' => (int)valor('SELECT COUNT(*) FROM ventas')], 'En sombra no se mueve nada');

    q("UPDATE cuentas_ml SET modo_ventas = 'real' WHERE id = 1");
    orden_ml(3003, 'MLM301', 'MO1', 1);
    notificar_ml(1, 'orders_v2', '/orders/3003');
    procesar_eventos();
    $v = (int)valor("SELECT id FROM ventas WHERE numero_venta = '3003'");
    afirmar($v > 0, 'En real la orden crea su venta (como siempre)');
    igual($v, (int)valor('SELECT venta_id FROM ml_ordenes WHERE order_id = 3003'), 'Y ml_ordenes guarda su venta_id');

    // La reconciliación también actualiza el estado (una cancelación).
    $GLOBALS['ml_falso']['ordenes'][3001]['status'] = 'cancelled';
    ml_reconciliar_ordenes(10);
    igual('cancelled', valor('SELECT estado FROM ml_ordenes WHERE order_id = 3001'), 'La reconciliación actualiza el estado');
});

prueba('101 · Historial por tramos de 7 días: un tramo con más órdenes que el límite de offset se parte y no pierde ninguna', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    guardar_ajuste('ml_ordenes_max_offset', '100');
    $GLOBALS['ml_falso']['max_offset'] = 100;
    for ($i = 0; $i < 130; $i++) orden_ml_fecha(5000 + $i, 'MLM501', date('Y-m-d H:i:s', strtotime('-3 days') + $i * 60));
    orden_ml_fecha(6001, 'MLM502', '-20 days');
    orden_ml_fecha(6002, 'MLM502', '-40 days');
    orden_ml_fecha(6003, 'MLM502', '-90 days');   // antes de la fecha pedida: no se trae
    afirmar(ml_iniciar_historial(1, date('Y-m-d', strtotime('-60 days'))) !== null, 'Arranca el historial');
    igual(null, ml_iniciar_historial(1, date('Y-m-d', strtotime('-60 days'))), 'No se arranca dos veces');
    vaciar_bandeja();
    igual(132, (int)valor('SELECT COUNT(*) FROM ml_ordenes WHERE cuenta_ml_id = 1'), 'Las 130 del tramo partido + las 2 del periodo, sin la de 90 días');
    $c = fila('SELECT historial_estado, historial_desde FROM cuentas_ml WHERE id = 1');
    igual(['historial_estado' => 'terminado', 'historial_desde' => date('Y-m-d', strtotime('-40 days'))], $c, 'Terminado, desde la orden más vieja');
    igual(0, (int)valor('SELECT COUNT(*) FROM movimientos') - (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo = 'entrada'"), 'El historial no mueve inventario');
    afirmar(!(int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE tema = 'importar_ordenes' AND estado <> 'hecho'"), 'Ningún evento quedó con error');
});

prueba('102 · Historial: un tramo que ML rechaza detiene el historial ahí, con historial_desde y el mensaje', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    $GLOBALS['ml_falso']['historial_desde'] = date('Y-m-d', strtotime('-10 days'));
    orden_ml_fecha(7001, 'MLM701', '-2 days');
    orden_ml_fecha(7002, 'MLM701', '-6 days');
    orden_ml_fecha(7003, 'MLM701', '-30 days');   // ML ya no la da
    ml_iniciar_historial(1, date('Y-m-d', strtotime('-12 months')));
    vaciar_bandeja();
    $c = fila('SELECT historial_estado, historial_desde FROM cuentas_ml WHERE id = 1');
    igual(date('Y-m-d', strtotime('-6 days')), $c['historial_desde'], 'historial_desde = la orden más vieja que sí llegó');
    afirmar(str_starts_with((string)$c['historial_estado'], 'ML no da órdenes antes de '), 'Mensaje: ' . $c['historial_estado']);
    igual(2, (int)valor('SELECT COUNT(*) FROM ml_ordenes WHERE cuenta_ml_id = 1'), 'Lo que sí dio ML');
    $h = ml_resumen_historial(fila('SELECT * FROM cuentas_ml WHERE id = 1'));
    afirmar(!$h['en_curso'] && $h['ordenes'] === 2, 'La tarjeta: 2 órdenes, ya no en curso');
});

prueba('103 · Ligar la publicación después completa el producto de sus órdenes pasadas', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    orden_ml_fecha(8001, 'MLM801', '-1 day', 'paid', 3, 200.0);   // SKU que no existe en productos
    ml_iniciar_importacion(1);
    procesar_eventos();
    ml_iniciar_historial(1, date('Y-m-d', strtotime('-7 days')));
    vaciar_bandeja();
    igual(null, valor('SELECT producto_id FROM ml_ordenes_partidas WHERE order_id = 8001'), 'Sin producto ligado');
    $p = producto_prueba('LIG1', 0, ['costo' => 120.0]);
    $pub = (int)valor("SELECT id FROM publicaciones WHERE externo_id = 'MLM801'");
    ligar_publicacion($pub, $p, como('admin'));
    igual($p, (int)valor('SELECT producto_id FROM ml_ordenes_partidas WHERE order_id = 8001'), 'Al ligarla, su partida toma el producto');
    ligar_publicacion($pub, null, como('admin'));
    igual(null, valor('SELECT producto_id FROM ml_ordenes_partidas WHERE order_id = 8001'), 'Al desligarla se quita');
});

/** Cifras del mes en curso con filtros. */
function cifras_mes(array $f = []): array
{
    $r = rango_periodo('mes', date('Y-m-d'));
    return cifras_reporte($r['inicio'], $r['fin'], $f + ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0]);
}

prueba('104 · Reportes: una cuenta en sombra con 3 órdenes pagadas y 1 cancelada cuenta 3 ventas, sin mover inventario', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    $a = producto_prueba('RP1', 10, ['costo' => 100.0]);
    orden_ml(4001, 'MLM401', 'RP1', 2);
    orden_ml(4002, 'MLM401', 'RP1', 1);
    orden_ml(4003, 'MLM401', 'RP1', 3);
    orden_ml(4004, 'MLM401', 'RP1', 5, ['status' => 'cancelled']);
    foreach ([4001, 4002, 4003, 4004] as $o) notificar_ml(1, 'orders_v2', "/orders/$o");
    procesar_eventos();
    $c = cifras_mes(['cuenta' => 1]);
    igual(['ventas' => 3, 'piezas' => 6, 'dinero' => 900.0, 'utilidad' => 300.0], array_intersect_key($c, array_flip(['ventas', 'piezas', 'dinero', 'utilidad'])), 'Cuenta ADICANO: 3 ventas, 6 piezas, $900');
    $canal_ml = (int)valor(SQL_CANAL_ML);
    igual(3, cifras_mes(['canal' => $canal_ml])['ventas'], 'Con Canal = Mercado Libre también');
    igual(['stock' => 10, 'reservado' => 0], array_map('intval', stock_de($a)), 'El stock no cambió');
    igual(0, (int)valor("SELECT COUNT(*) FROM movimientos WHERE tipo <> 'entrada'"), 'Ningún movimiento');
    igual(0, (int)valor('SELECT COUNT(*) FROM ventas'), 'Ninguna venta en la app (sombra)');
    $cuentas = cuentas_ml_reporte(rango_periodo('mes', date('Y-m-d'))['inicio'], rango_periodo('mes', date('Y-m-d'))['fin'], ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0]);
    igual([1, 3, 6], [(int)$cuentas[0]['id'], (int)$cuentas[0]['ventas'], (int)$cuentas[0]['piezas']], 'Ranking por cuenta');
});

prueba('105 · Reportes: en modo real la orden crea su venta y se cuenta una sola vez; la del canal propio se suma en "todos"', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'real']);
    $a = producto_prueba('RP2', 10, ['costo' => 50.0]);
    orden_ml(4101, 'MLM411', 'RP2', 2);
    notificar_ml(1, 'orders_v2', '/orders/4101');
    procesar_eventos();
    afirmar((bool)valor('SELECT venta_id FROM ml_ordenes WHERE order_id = 4101'), 'La orden tiene su venta');
    igual(['ventas' => 1, 'piezas' => 2], array_intersect_key(cifras_mes(), array_flip(['ventas', 'piezas'])), 'Una sola vez (no la orden + su venta)');
    // Venta del canal propio capturada a mano (WhatsApp): cuenta como hoy, junto con la de ML.
    venta_prueba([$a => 1]);
    igual(['ventas' => 2, 'piezas' => 3], array_intersect_key(cifras_mes(), array_flip(['ventas', 'piezas'])), 'Todos los canales: la de ML + la del canal propio');
    igual(['ventas' => 1, 'piezas' => 1], array_intersect_key(cifras_mes(['canal' => 2]), array_flip(['ventas', 'piezas'])), 'Solo el canal propio');
    igual(['ventas' => 1, 'piezas' => 1], array_intersect_key(cifras_mes(['vendedor' => 1]), array_flip(['ventas', 'piezas'])), 'Con vendedor, ML queda fuera');
    afirmar(!fuente_ml_reporte(['canal' => 0, 'cuenta' => 0, 'vendedor' => 1])['entra'], 'y la nota lo dice');
});

prueba('106 · Ninguna consulta de Reportes modifica productos, movimientos, ventas ni órdenes', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    $a = producto_prueba('RP3', 10, ['costo' => 10.0]);
    orden_ml(4201, 'MLM421', 'RP3', 1);
    notificar_ml(1, 'orders_v2', '/orders/4201');
    procesar_eventos();
    venta_prueba([$a => 2]);
    $foto = fn() => [valor('SELECT CONCAT(COUNT(*), SUM(stock), SUM(reservado)) FROM productos'), valor('SELECT COUNT(*) FROM movimientos'),
                    valor('SELECT CONCAT(COUNT(*), MAX(id)) FROM ventas'), valor('SELECT COUNT(*) FROM venta_partidas'),
                    valor('SELECT CONCAT(COUNT(*), COALESCE(SUM(venta_id), 0)) FROM ml_ordenes'), valor('SELECT COUNT(*) FROM ml_ordenes_partidas')];
    $antes = $foto();
    foreach (['dia', 'semana', 'mes', 'anio'] as $per) {
        $r = rango_periodo($per, date('Y-m-d'));
        foreach ([['canal' => 0, 'cuenta' => 0, 'vendedor' => 0], ['canal' => 0, 'cuenta' => 1, 'vendedor' => 0], ['canal' => 2, 'cuenta' => 0, 'vendedor' => 1]] as $f) {
            cifras_reporte($r['inicio'], $r['fin'], $f); serie_reporte($r, $f); canales_reporte($r['inicio'], $r['fin'], $f);
            cuentas_ml_reporte($r['inicio'], $r['fin'], $f); top_reporte($r['inicio'], $r['fin'], $f, 10); top_reporte($r['inicio'], $r['fin'], $f, 5, 1); fuente_ml_reporte($f);
        }
    }
    igual($antes, $foto(), 'Los conteos son los mismos antes y después');
    $r = en_paralelo([['pagina', 'admin', 'reportes', 'GET', 'periodo=mes'], ['pagina', 'admin', 'reportes', 'GET', 'periodo=anio', 'cuenta=1']]);
    afirmar(!str_contains($r[0] . $r[1], 'HTTP:500') && !str_contains($r[0] . $r[1], 'stderr'), 'La pantalla de Reportes abre: ' . mb_substr($r[0], -60));
    igual($antes, $foto(), 'Abrir la pantalla tampoco escribe');
});

prueba('107 · Utilidad: una partida sin producto cuenta en piezas y no en utilidad (nota "sin N piezas"); al ligarla se completa', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    $a = producto_prueba('RP4', 5, ['costo' => 60.0]);
    orden_ml(4301, 'MLM431', 'RP4', 1);           // ligada por SKU: utilidad 150 - 60 = 90
    orden_ml(4302, 'MLM432', 'NO-EXISTE', 2);     // sin producto
    notificar_ml(1, 'orders_v2', '/orders/4301');
    notificar_ml(1, 'orders_v2', '/orders/4302');
    procesar_eventos();
    $c = cifras_mes();
    igual(['piezas' => 3, 'dinero' => 450.0, 'utilidad' => 90.0, 'sin_costo' => 0, 'sin_ligar' => 2], array_intersect_key($c, array_flip(['piezas', 'dinero', 'utilidad', 'sin_ligar', 'sin_costo'])),
        'Las 2 sin ligar cuentan en piezas y dinero, no en utilidad');
    ml_iniciar_importacion(1);
    procesar_eventos();
    $pub = (int)valor("SELECT id FROM publicaciones WHERE externo_id = 'MLM432'");
    ligar_publicacion($pub, $a, como('admin'));
    $c = cifras_mes();
    igual(['utilidad' => 270.0, 'sin_ligar' => 0], array_intersect_key($c, array_flip(['utilidad', 'sin_ligar'])), 'Al ligarla, la utilidad pasada se completa: 90 + 2 × 90');
});

/** Cuenta con 3 publicaciones importadas: dos del User Product MLMU1 y una de MLMU2. */
function cuenta_con_user_products(): void
{
    simuladores_limpios();
    cuenta_ml_prueba(1);
    ml_falso_item('MLM111', ['seller_sku' => 'U1', 'user_product_id' => 'MLMU1']);
    ml_falso_item('MLM112', ['seller_sku' => 'U2', 'user_product_id' => 'MLMU1']);
    ml_falso_item('MLM113', ['seller_sku' => 'U3', 'user_product_id' => 'MLMU2']);
    ml_iniciar_importacion(1, true, 'boton');
    vaciar_bandeja();
    $GLOBALS['ml_falso']['llamadas'] = [];
}

/** Eventos de importación completa de la cuenta 1. */
function importaciones_completas(): int
{
    return (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE tema = 'importar_publicaciones' AND cuenta_ml_id = 1");
}

prueba('108 · Un aviso de un User Product conocido relee solo sus publicaciones (≤ 2 llamadas) y no lanza la importación completa', function () {
    cuenta_con_user_products();
    $antes = importaciones_completas();
    foreach (['MLM111', 'MLM112', 'MLM113'] as $id) $GLOBALS['ml_falso']['items'][$id]['title'] = "NUEVO $id";
    notificar_ml(1, 'user-products', '/user-products/MLMU1');
    vaciar_bandeja();
    afirmar(count($GLOBALS['ml_falso']['llamadas']) <= 2, 'A lo más 2 llamadas: ' . count($GLOBALS['ml_falso']['llamadas']));
    igual(['MLM111' => 'NUEVO MLM111', 'MLM112' => 'NUEVO MLM112', 'MLM113' => 'Publicación MLM113'],
        array_column(filas("SELECT externo_id, titulo FROM publicaciones WHERE cuenta_ml_id = 1 ORDER BY externo_id"), 'titulo', 'externo_id'), 'Solo las del User Product MLMU1');
    igual($antes, importaciones_completas(), 'Ningún evento de importación completa');
    // Un item del UP que ya no existe en ML queda cerrado, sin borrarlo.
    unset($GLOBALS['ml_falso']['items']['MLM112']);
    notificar_ml(1, 'user-products', '/user-products/MLMU1', 'otro');
    vaciar_bandeja();
    igual('closed', valor("SELECT estado_externo FROM publicaciones WHERE externo_id = 'MLM112'"), 'El que ya no existe queda cerrado');
    igual(3, (int)valor('SELECT COUNT(*) FROM publicaciones WHERE cuenta_ml_id = 1'), 'Sin borrar nada');
});

prueba('109 · Un User Product desconocido: se buscan sus items; si ML no acepta la búsqueda queda pendiente, sin importación completa', function () {
    cuenta_con_user_products();
    $antes = importaciones_completas();
    ml_falso_item('MLM114', ['seller_sku' => 'U4', 'user_product_id' => 'MLMU9']);   // nuevo en ML (UPtin), la app no lo conoce
    notificar_ml(1, 'user-products', '/user-products/MLMU9');
    vaciar_bandeja();
    igual('MLMU9', llamadas_ml('GET', '/users/111/items/search')[0]['query']['user_product_id'] ?? null, 'Busca los items de ese User Product');
    igual(1, (int)valor("SELECT COUNT(*) FROM publicaciones WHERE externo_id = 'MLM114'"), 'Y los guarda');
    $GLOBALS['ml_falso']['rechaza_busqueda_up'] = true;
    notificar_ml(1, 'user-products', '/user-products/MLMU7');
    notificar_ml(1, 'user-products', '/user-products/MLMU7', 'repetido');
    vaciar_bandeja();
    igual('MLMU7', ajuste_app_fresco('ml_up_pendientes_1'), 'Rechazada: queda anotado una vez para la nocturna');
    igual($antes, importaciones_completas(), 'Tampoco lanza la importación completa');
    igual('ignorado', (function () { return ml_procesar_user_product(['cuenta_ml_id' => 1, 'recurso' => '/user-products-families/MLMF1']); })(), 'Un aviso sin User Product se ignora');
    // La importación completa (forzada) vacía los pendientes.
    ml_iniciar_importacion(1, true, 'boton');
    vaciar_bandeja();
    igual('', ajuste_app_fresco('ml_up_pendientes_1'), 'Al terminar la importación completa se vacían');
});

prueba('110 · 10 avisos seguidos de User Products no crean ninguna importación completa', function () {
    cuenta_con_user_products();
    $antes = importaciones_completas();
    for ($i = 0; $i < 10; $i++) notificar_ml(1, $i % 2 ? 'user_products' : 'user-products', '/user-products/MLMU' . ($i % 3 ? 1 : 2), "aviso$i");
    vaciar_bandeja();
    igual($antes, importaciones_completas(), 'Ninguna');
    igual([], llamadas_ml('GET', '/users/111/items/search'), 'Sin recorrer la cuenta completa');
});

prueba('111 · Candado de 6 h: el botón importa aunque haya terminado una hace 1 hora; la nocturna no', function () {
    cuenta_con_user_products();
    guardar_ajuste('ml_importacion_1_fin', date('Y-m-d H:i:s', strtotime('-1 hour')));
    igual(null, ml_iniciar_importacion(1, false, 'nocturna'), 'La nocturna (sin forzar) no importa');
    afirmar(ml_iniciar_importacion(1, true, 'boton') !== null, 'El botón (forzado) sí');
    igual('boton', ajuste_app_fresco('ml_importacion_1_origen'), 'Queda quién la inició');
    igual(null, ml_iniciar_importacion(1, true, 'boton'), 'Nunca dos a la vez, ni forzando');
    vaciar_bandeja();
    guardar_ajuste('ml_importacion_1_fin', date('Y-m-d H:i:s', strtotime('-7 hours')));
    afirmar(ml_iniciar_importacion(1, false, 'nocturna') !== null, 'Después de 6 h la nocturna sí importa');
});

prueba('112 · La tarjeta dice "En curso" mientras haya un evento de importación pendiente o procesando', function () {
    cuenta_con_user_products();   // ya terminó una: tiene fin
    ml_iniciar_importacion(1, true, 'boton');
    $datos = ['titulo' => 'Integraciones', 'tab' => 'resumen', 'admin' => true, 'pestanas' => PESTANAS_INTEGRACIONES] + datos_resumen_integraciones();
    $c = array_values(array_filter($datos['cuentas'], fn($x) => (int)$x['id'] === 1))[0];
    afirmar($c['importacion']['en_curso'] && $c['importacion']['fin'] !== '', 'Hay una en curso aunque la anterior tenga fin');
    extract($datos);
    ob_start();
    include APP_DIR . '/views/integraciones.php';
    $html = (string)ob_get_clean();
    afirmar(str_contains($html, 'En curso · por el botón'), 'La tarjeta dice En curso (y quién la inició)');
    afirmar(!str_contains($html, 'Terminada ·'), 'y no "Terminada"');
});

prueba('113 · Utilidad neta: solo descuenta la comisión de las piezas con costo; la tarjeta de comisión muestra todas', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    producto_prueba('UN1', 5, ['costo' => 100.0]);
    orden_ml(4401, 'MLM441', 'UN1', 1, ['sale_fee' => 30.0]);        // con costo: 150 − 100 = 50, comisión 30
    orden_ml(4402, 'MLM442', 'SIN-PRODUCTO', 1, ['sale_fee' => 20.0]); // sin producto: no entra en la utilidad
    notificar_ml(1, 'orders_v2', '/orders/4401');
    notificar_ml(1, 'orders_v2', '/orders/4402');
    procesar_eventos();
    $c = cifras_mes();
    igual(50.0, $c['comision_ml'], 'La tarjeta de comisión: las dos órdenes');
    igual(20.0, $c['utilidad_neta'], 'Neta: 50 − 30 (solo la comisión de la que tiene costo)');
    igual(round(20 * 100 / 150, 4), round($c['margen_neto'], 4), 'Margen neto sobre lo que sí entra');
});

prueba('114 · Utilidad neta: sin ninguna pieza con costo queda en "—", nunca negativa por la comisión', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    producto_prueba('UN2', 5);   // ligada, pero sin costo
    q('UPDATE productos SET costo = NULL');
    orden_ml(4501, 'MLM451', 'UN2', 2, ['sale_fee' => 40.0]);
    orden_ml(4502, 'MLM452', 'SIN-PRODUCTO', 1, ['sale_fee' => 25.0]);
    notificar_ml(1, 'orders_v2', '/orders/4501');
    notificar_ml(1, 'orders_v2', '/orders/4502');
    procesar_eventos();
    $c = cifras_mes();
    igual([105.0, null, null], [$c['comision_ml'], $c['utilidad_neta'], $c['margen_neto']], 'Comisión total y neta/margen en "—"');
    $r = rango_periodo('mes', date('Y-m-d'));
    igual('sin datos en ' . corto_anterior($r), comparar_reporte($c['utilidad_neta'], 1.0, corto_anterior($r))['texto'], 'El comparativo no inventa un cambio');
    como('admin');
    $_GET = ['p' => 'reportes', 'periodo' => 'mes'];
    ob_start();
    pagina_reportes('GET');
    $html = (string)ob_get_clean();
    $_GET = [];
    afirmar(str_contains($html, 'Sin costos capturados') && !str_contains($html, '$-') && str_contains($html, 'La utilidad neta solo descuenta la comisión de las piezas que sí tienen costo.'), 'La pantalla dice "Sin costos capturados", la nota nueva y ningún negativo');
});

prueba('115 · Utilidad neta: en una orden con 2 partidas (una con costo y otra sin) la comisión se reparte por importe', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1, ['modo_ventas' => 'sombra']);
    producto_prueba('UN3', 5, ['costo' => 100.0]);
    ml_falso_item('MLM461', ['seller_sku' => 'UN3']);
    ml_falso_item('MLM462', ['seller_sku' => 'SIN-PRODUCTO']);
    ml_falso_orden(4601, ['order_items' => [
        ['item' => ['id' => 'MLM461', 'variation_id' => null, 'seller_sku' => 'UN3', 'title' => 'Con costo'], 'quantity' => 1, 'unit_price' => 150.0, 'sale_fee' => 10.0],
        ['item' => ['id' => 'MLM462', 'variation_id' => null, 'seller_sku' => 'SIN-PRODUCTO', 'title' => 'Sin costo'], 'quantity' => 1, 'unit_price' => 50.0, 'sale_fee' => 30.0],
    ]]);
    notificar_ml(1, 'orders_v2', '/orders/4601');
    procesar_eventos();
    $c = cifras_mes();
    igual(40.0, $c['comision_ml'], 'Comisión de la orden: 10 + 30');
    igual(20.0, $c['utilidad_neta'], 'A la partida con costo le toca 40 × 150/200 = 30: neta 50 − 30');
});

prueba('116 · Reclamos por el tema post_purchase: crean el reclamo y su aviso; actions-history actualiza el mismo; sin claims/ se ignora', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    producto_prueba('PP1', 10);
    orden_ml(9701, 'MLM97', 'PP1', 1);
    notificar_ml(1, 'orders_v2', '/orders/9701');
    procesar_eventos();
    $GLOBALS['ml_falso']['reclamos']['5201'] = ['id' => 5201, 'resource' => 'order', 'resource_id' => 9701, 'type' => 'mediations', 'stage' => 'claim',
        'status' => 'opened', 'reason_id' => 'PDD9939', 'related_entities' => [],
        'players' => [['role' => 'respondent', 'type' => 'seller', 'available_actions' => [['action' => 'send_message_to_complainant']]]],
        'date_created' => gmdate('c'), 'last_updated' => gmdate('c')];
    $e1 = notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5201');
    procesar_eventos();
    igual('hecho', valor('SELECT estado FROM eventos_entrantes WHERE id = ?', [$e1]), 'El aviso post_purchase se procesa');
    igual(['opened', 'claim'], array_values(fila('SELECT estado, etapa FROM reclamos_ml WHERE claim_id = 5201')), 'Crea el reclamo');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'reclamo_ml' AND urgente = 1"), 'Y su aviso urgente, igual que con claims');

    $GLOBALS['ml_falso']['reclamos']['5201']['stage'] = 'dispute';
    $e2 = notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5201/actions-history');
    procesar_eventos();
    igual('hecho', valor('SELECT estado FROM eventos_entrantes WHERE id = ?', [$e2]), 'actions-history también se procesa');
    igual([1, 'dispute'], [(int)valor('SELECT COUNT(*) FROM reclamos_ml WHERE claim_id = 5201'), valor('SELECT etapa FROM reclamos_ml WHERE claim_id = 5201')], 'Actualiza el mismo reclamo');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'reclamo_ml'"), 'Sin duplicar el aviso');

    $e3 = notificar_ml(1, 'post_purchase', '/post-purchase/v2/returns/8801');
    procesar_eventos();
    igual(['ignorado', null], array_values(fila('SELECT estado, error FROM eventos_entrantes WHERE id = ?', [$e3])), 'Sin claims/ queda ignorado, sin error');
});

prueba('117 · Prioridad en la cola: órdenes y envíos, luego reclamos y preguntas, luego lo demás y las importaciones al final', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $ins = function (string $origen, string $tema, string $recurso, int $hace) {
        q("INSERT INTO eventos_entrantes (origen, cuenta_ml_id, tienda_woo_id, tema, recurso, clave_unica, cuerpo, recibido, siguiente_intento)
           VALUES (?, ?, NULL, ?, ?, ?, '{}', NOW() - INTERVAL ? SECOND, NOW() - INTERVAL ? SECOND)",
            [$origen, $origen === 'ml' ? 1 : null, $tema, $recurso, hash('sha256', "$tema$recurso"), $hace, $hace]);
    };
    // Una ráfaga vieja de avisos de publicaciones y una importación; las órdenes y reclamos llegan después.
    for ($i = 0; $i < 6; $i++) $ins('ml', $i % 2 ? 'user_products' : 'items', "/items/MLM$i", 600 - $i);
    $ins('ml', 'importar_publicaciones', 'pagina:1', 700);
    $ins('ml', 'questions', '/questions/1', 30);
    $ins('ml', 'post_purchase', '/post-purchase/v1/claims/9', 20);
    $ins('woo', 'order.created', '55', 15);
    $ins('ml', 'shipments', '/shipments/7', 10);
    $ins('ml', 'orders_v2', '/orders/7', 5);
    $orden = [];
    $tomados = [];
    while ($e = tomar_evento($tomados)) { $orden[] = $e['tema']; $tomados[] = (int)$e['id']; }
    igual(['order.created', 'shipments', 'orders_v2', 'questions', 'post_purchase', 'items', 'user_products', 'items', 'user_products', 'items', 'user_products', 'importar_publicaciones'],
        $orden, 'Primero órdenes y envíos (los más viejos primero), luego reclamos y preguntas, luego la ráfaga, la importación al final');
    igual(12, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE estado = 'procesando'"), 'Cada uno quedó tomado una sola vez');
});

prueba('118 · Avisos repetidos del mismo recurso: 3 avisos items del mismo MLM llaman a ML una vez; las órdenes nunca se juntan', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    ml_falso_item('MLM991', ['seller_sku' => 'DUP1']);
    $ids = [notificar_ml(1, 'items', '/items/MLM991', 'a'), notificar_ml(1, 'items', '/items/MLM991', 'b'), notificar_ml(1, 'items', '/items/MLM991', 'c')];
    $otro = notificar_ml(1, 'items', '/items/MLM992', 'd');   // otro recurso: no se junta
    procesar_eventos();
    igual(1, count(llamadas_ml('GET', '/items/MLM991')), 'Una sola llamada a ML por los 3 avisos');
    $estados = array_column(filas('SELECT id, estado, error FROM eventos_entrantes WHERE id IN (' . implode(',', $ids) . ') ORDER BY id'), null, 'id');
    igual('hecho', $estados[$ids[0]]['estado'], 'El primero se procesa');
    foreach ([$ids[1], $ids[2]] as $id) {
        igual(['ignorado', 'Duplicado: ya se procesó el evento #' . $ids[0]], [$estados[$id]['estado'], $estados[$id]['error']], "El #$id queda como duplicado");
    }
    afirmar(valor('SELECT estado FROM eventos_entrantes WHERE id = ?', [$otro]) !== 'pendiente' && !str_starts_with((string)valor('SELECT error FROM eventos_entrantes WHERE id = ?', [$otro]), 'Duplicado'), 'Otro recurso se procesa aparte');

    // Órdenes: cada aviso se procesa (puede traer un cambio de estado).
    producto_prueba('DUP2', 5);
    orden_ml(9901, 'MLM993', 'DUP2', 1);
    $o1 = notificar_ml(1, 'orders_v2', '/orders/9901', 'x');
    $o2 = notificar_ml(1, 'orders_v2', '/orders/9901', 'y');
    procesar_eventos();
    igual(['hecho', 'hecho'], array_column(filas("SELECT estado FROM eventos_entrantes WHERE id IN ($o1, $o2) ORDER BY id"), 'estado'), 'Las dos órdenes se procesan');
});

/** Pinta Integraciones → Resumen y regresa el HTML. */
function html_resumen_integraciones(): string
{
    $datos = ['titulo' => 'Integraciones', 'tab' => 'resumen', 'admin' => true, 'pestanas' => PESTANAS_INTEGRACIONES] + datos_resumen_integraciones();
    extract($datos);
    ob_start();
    include APP_DIR . '/views/integraciones.php';
    return (string)ob_get_clean();
}

prueba('119 · Integraciones muestra los pendientes por tema y cuánto lleva esperando lo urgente; en rojo si una orden pasa de 10 min', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $ins = fn(string $tema, string $recurso, int $hace) => q("INSERT INTO eventos_entrantes (origen, cuenta_ml_id, tema, recurso, clave_unica, cuerpo, recibido, siguiente_intento)
        VALUES ('ml', 1, ?, ?, ?, '{}', NOW() - INTERVAL ? SECOND, NOW())", [$tema, $recurso, hash('sha256', "$tema$recurso"), $hace, ]);
    for ($i = 0; $i < 7; $i++) $ins('user_products', "/user-products/MLMU$i", 100);
    for ($i = 0; $i < 3; $i++) $ins('items', "/items/MLM$i", 100);
    $ins('orders_v2', '/orders/1', 40);
    $ins('post_purchase', '/post-purchase/v1/claims/1', 20);
    $c = resumen_cola_eventos();
    igual(['user_products', 7], [$c['temas'][0]['tema'], (int)$c['temas'][0]['n']], 'El tema con más pendientes primero');
    igual(1, $c['urgente'][0]['n'], 'Una orden pendiente');
    afirmar($c['urgente'][0]['segundos'] >= 40 && $c['urgente'][0]['segundos'] < 60, 'La más vieja hace ~40 s');
    $html = html_resumen_integraciones();
    afirmar((bool)preg_match('/Órdenes y envíos: 1 pendientes · el más viejo hace 4\d s/u', $html), 'Dice cuántas órdenes esperan y hace cuánto');
    afirmar(str_contains($html, 'Reclamos y preguntas: 1 pendientes') && str_contains($html, 'user_products (ML) 7'), 'Reclamos y el desglose por tema');
    afirmar(!str_contains($html, 'esperan más de 10 min'), 'Todavía no en rojo');
    $ins('shipments', '/shipments/1', 11 * 60);
    $html = html_resumen_integraciones();
    afirmar(str_contains($html, 'esperan más de 10 min') && (bool)preg_match('/class="rojo fuerte"[^>]*>Órdenes y envíos: 2 pendientes · el más viejo hace 11 min/u', $html), 'Con una de más de 10 min, en rojo');
});

/** Reclamo de prueba en el simulador (abierto, con o sin devolución). */
function reclamo_falso(string $claim, int $orden, bool $con_devolucion = false): void
{
    $GLOBALS['ml_falso']['reclamos'][$claim] = ['id' => (int)$claim, 'resource' => 'order', 'resource_id' => $orden, 'type' => $con_devolucion ? 'returns' : 'mediations',
        'stage' => 'claim', 'status' => 'opened', 'reason_id' => 'PDD9939', 'related_entities' => $con_devolucion ? ['return'] : [],
        'players' => [['role' => 'respondent', 'type' => 'seller', 'available_actions' => []]], 'date_created' => gmdate('c'), 'last_updated' => gmdate('c')];
}

/** Aviso de $tipo y $clave: [atendido (bool), atendido_por, nota, mensaje] o null si no existe. */
function aviso_de(string $tipo, string $clave): ?array
{
    $a = fila('SELECT atendido, atendido_por, nota, mensaje FROM avisos_integracion WHERE clave = ?', [hash('sha256', "$tipo|$clave")]);
    return $a ? [$a['atendido'] !== null, $a['atendido_por'], $a['nota'], $a['mensaje']] : null;
}

/** Corre un archivo de migración como lo haría phpMyAdmin (sentencia por sentencia). */
function correr_migracion(string $archivo): void
{
    $sql = preg_replace('/^--.*$/m', '', (string)file_get_contents(BASE_DIR . '/sql/migraciones/' . $archivo));
    foreach (array_filter(array_map('trim', explode(";\n", $sql . "\n"))) as $s) db()->exec($s);
}

prueba('120 · Avisos de reclamos: se cierran solos cuando el reclamo se cierra en ML (por aviso, por el barrido de cada hora y al migrar)', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    reclamo_falso('5301', 9801);
    notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5301');
    procesar_eventos();
    igual([false, null], array_slice(aviso_de('reclamo_ml', 'claim:1:5301'), 0, 2), 'Reclamo abierto: aviso por atender');

    $GLOBALS['ml_falso']['reclamos']['5301']['status'] = 'closed';
    notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5301/actions-history');
    procesar_eventos();
    igual([true, null, 'Cerrado solo: el reclamo se cerró en ML'], array_slice(aviso_de('reclamo_ml', 'claim:1:5301'), 0, 3), 'Se cerró en ML: el aviso se cierra solo, sin usuario');
    igual(0, contar_avisos_pendientes(), 'Nada por atender');

    // Uno que se cerró en ML sin que llegara aviso: el barrido lo relee y cierra su aviso.
    reclamo_falso('5302', 9802);
    reclamo_falso('5303', 9803);
    ml_reconciliar_reclamos();
    igual(2, contar_avisos_pendientes(), 'El barrido encuentra dos abiertos');
    $GLOBALS['ml_falso']['reclamos']['5302']['status'] = 'closed';
    $r = ml_reconciliar_reclamos();
    igual(1, $r['releidos'], 'Relee el que ya no viene como abierto (y al guardarlo cerrado, su aviso se cierra)');
    igual(true, aviso_de('reclamo_ml', 'claim:1:5302')[0], 'El de 5302 quedó cerrado');
    // Si aquí ya consta cerrado pero su aviso siguió abierto, el barrido lo cierra con lo guardado, sin llamar a ML.
    crear_aviso('reclamo_ml', 'claim:1:5309', 'Reclamo viejo', true, null, 1);
    q("INSERT INTO reclamos_ml (cuenta_ml_id, claim_id, estado) VALUES (1, 5309, 'closed')");
    igual(1, ml_reconciliar_reclamos()['avisos_cerrados'], 'Cierra el aviso del reclamo que ya consta cerrado');
    igual(false, aviso_de('reclamo_ml', 'claim:1:5303')[0], 'El que sigue abierto no se toca');

    // Avisos que se juntaron antes de este cambio: la migración 016 cierra los de reclamos cerrados.
    q("UPDATE reclamos_ml SET estado = 'closed' WHERE claim_id = 5303");
    correr_migracion('016_avisos_posventa_cerrados.sql');
    igual([true, 'Cerrado al migrar'], [aviso_de('reclamo_ml', 'claim:1:5303')[0], aviso_de('reclamo_ml', 'claim:1:5303')[2]], 'La migración cierra el aviso del reclamo cerrado');
    correr_migracion('016_avisos_posventa_cerrados.sql');   // se puede correr dos veces
    igual(0, contar_avisos_pendientes(), 'La segunda vez no encuentra nada');
});

prueba('121 · Avisos de devoluciones según su estado: activa avisa, cancelada o vencida cierra sola, entregada queda abierta hasta recibirla en bodega', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $a = producto_prueba('DV1', 5);
    orden_ml(9811, 'MLM1', 'DV1', 1, ['envio' => 750001]);
    notificar_ml(1, 'orders_v2', '/orders/9811');
    procesar_eventos();
    reclamo_falso('5311', 9811, true);
    $dev = fn(string $estado) => $GLOBALS['ml_falso']['devoluciones']['5311'] = ['id' => 6311, 'status' => $estado, 'shipments' => [['status' => $estado, 'tracking_number' => 'R1']]];
    $avisar = function () { notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5311/actions-history'); procesar_eventos(); };

    $dev('cancelled');
    $avisar();
    igual(null, aviso_de('devolucion_ml', 'return:1:6311'), 'Llega ya cancelada: no se crea aviso');
    $dev('label_generated');
    $avisar();
    igual(false, aviso_de('devolucion_ml', 'return:1:6311')[0], 'Se reactiva (guía generada): ahora sí avisa');
    $dev('shipped');
    $avisar();
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'devolucion_ml'"), 'En camino: el mismo aviso, sin duplicar');
    $dev('delivered');
    $avisar();
    $av = aviso_de('devolucion_ml', 'return:1:6311');
    igual(false, $av[0], 'Entregada: el aviso sigue abierto');
    afirmar(str_contains($av[3], 'La devolución ya llegó') && str_contains($av[3], 'recíbela en bodega'), 'Y dice que ya llegó (' . $av[3] . ')');
    $d = (int)valor('SELECT id FROM devoluciones_ml WHERE return_id = 6311');
    registrar_bodega_devolucion($d, 'reingreso', [$a => 1], 'Llegó bien', usuario_integraciones());
    igual([true, null, 'Cerrado solo: la bodega recibió la devolución'], array_slice(aviso_de('devolucion_ml', 'return:1:6311'), 0, 3), 'Recibirla en bodega cierra el aviso');

    // Otra que vence: el aviso que ya existía se cierra solo.
    reclamo_falso('5312', 9811, true);
    $GLOBALS['ml_falso']['devoluciones']['5312'] = ['id' => 6312, 'status' => 'shipped'];
    notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5312');
    procesar_eventos();
    igual(false, aviso_de('devolucion_ml', 'return:1:6312')[0], 'En camino: avisa');
    $GLOBALS['ml_falso']['devoluciones']['5312']['status'] = 'expired';
    notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5312/actions-history');
    procesar_eventos();
    igual([true, 'Cerrado solo: la devolución venció en ML'], [aviso_de('devolucion_ml', 'return:1:6312')[0], aviso_de('devolucion_ml', 'return:1:6312')[2]], 'Vencida: se cierra sola');

    // Migración 016: cierra canceladas y vencidas, no las entregadas.
    foreach (['6401' => 'cancelled', '6402' => 'expired', '6403' => 'delivered'] as $rid => $estado) {
        q('INSERT INTO devoluciones_ml (cuenta_ml_id, return_id, claim_id, estado) VALUES (1, ?, 5311, ?)', [$rid, $estado]);
        crear_aviso('devolucion_ml', "return:1:$rid", "Devolución $rid", false, null, 1);
    }
    correr_migracion('016_avisos_posventa_cerrados.sql');
    igual([true, true, false], [aviso_de('devolucion_ml', 'return:1:6401')[0], aviso_de('devolucion_ml', 'return:1:6402')[0], aviso_de('devolucion_ml', 'return:1:6403')[0]],
        'Migración: cancelada y vencida cerradas; la entregada sigue por recibir');
});

prueba('122 · Integraciones → Avisos: casillas para atender varios, filtro por cuenta y por tipo, y los cerrados solos dicen que los cerró la app', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    cuenta_ml_prueba(2);
    crear_aviso('reclamo_ml', 'claim:1:1', 'Reclamo de la cuenta 1', true, null, 1);
    crear_aviso('devolucion_ml', 'return:1:2', 'Devolución de la cuenta 1', false, null, 1);
    crear_aviso('reclamo_ml', 'claim:2:3', 'Reclamo de la cuenta 2', true, null, 2);
    $html = function (array $get) {
        $_GET = $get + ['tab' => 'avisos'];
        $datos = ['titulo' => 'Integraciones', 'tab' => 'avisos', 'admin' => true, 'pestanas' => PESTANAS_INTEGRACIONES] + datos_avisos();
        extract($datos);
        ob_start();
        include APP_DIR . '/views/integraciones.php';
        $_GET = [];
        return (string)ob_get_clean();
    };
    $h = $html([]);
    afirmar(str_contains($h, 'Atender seleccionados') && substr_count($h, 'form="form-avisos"') === 3, 'Botón y una casilla por aviso pendiente');
    afirmar(str_contains($h, 'Reclamo de Mercado Libre') && str_contains($h, 'name="cuenta"') && str_contains($h, 'name="tipo"'), 'Con nombre del tipo y filtros de cuenta y tipo');
    $h = $html(['cuenta' => '1']);
    afirmar(str_contains($h, 'Reclamo de la cuenta 1') && str_contains($h, 'Devolución de la cuenta 1') && !str_contains($h, 'Reclamo de la cuenta 2'), 'Filtro por cuenta');
    $h = $html(['cuenta' => '1', 'tipo' => 'reclamo_ml']);
    afirmar(str_contains($h, 'Reclamo de la cuenta 1') && !str_contains($h, 'Devolución de la cuenta 1'), 'Filtro por cuenta y tipo');
    $h = $html(['tipo' => 'no_existe']);
    igual(3, substr_count($h, 'form="form-avisos"'), 'Un tipo inventado no filtra (ni truena)');

    cerrar_aviso_auto('reclamo_ml', 'claim:2:3', 'Cerrado solo: el reclamo se cerró en ML');
    $h = $html(['ver' => 'atendidos']);
    afirmar(str_contains($h, 'Lo cerró la app') && !str_contains($h, 'Atender seleccionados'), 'Atendidos: sin casillas; el cerrado solo dice que lo cerró la app');
});

prueba('126 · La tarjeta de la cuenta muestra el historial de ventas terminado (no "sin traer")', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("UPDATE cuentas_ml SET historial_desde = '2026-01-14', historial_estado = 'terminado' WHERE id = 1");
    $html = html_resumen_integraciones();
    afirmar(!str_contains($html, 'sin traer'), 'No dice "sin traer"');
    afirmar(str_contains($html, 'terminado') && str_contains($html, '14/01/2026'), 'Dice terminado y desde cuándo');
    q('UPDATE cuentas_ml SET historial_desde = NULL, historial_estado = NULL WHERE id = 1');
    afirmar(str_contains(html_resumen_integraciones(), 'sin traer'), 'Sin historial sí dice "sin traer"');
});

/** Aviso de ML tal como llega al webhook (JSON crudo). */
function aviso_ml_crudo(array $cambios = []): string
{
    return json_encode($cambios + ['_id' => 'x1', 'topic' => 'orders_v2', 'resource' => '/orders/9901', 'user_id' => 111, 'application_id' => 'APP_PRUEBA',
        'sent' => '2026-12-29T10:00:00.000Z', 'attempts' => 1, 'received' => '2026-12-29T10:00:00.000Z', 'extra' => str_repeat('x', 500)]);
}

prueba('127 · Webhook de ML: rechaza avisos de otra aplicación y temas sin procesador sin guardarlos, guarda solo los campos útiles y no repite pendientes', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    $eventos = fn() => (int)valor('SELECT COUNT(*) FROM eventos_entrantes');
    igual([200, null], ml_recibir_aviso(aviso_ml_crudo(['application_id' => '999']), '10.0.0.1'), 'application_id ajeno: 200 sin guardar');
    igual([200, null], ml_recibir_aviso(aviso_ml_crudo(['application_id' => null]), '10.0.0.1'), 'Sin application_id: tampoco');
    igual(0, $eventos(), 'Ningún evento');
    igual('2', ajuste_app_fresco('ml_avisos_app_ajena'), 'Se cuentan en un contador, no un renglón por aviso');

    ml_recibir_aviso(aviso_ml_crudo(['topic' => 'tema_raro']), '10.0.0.1');
    ml_recibir_aviso(aviso_ml_crudo(['topic' => 'tema_raro', 'sent' => 'otro']), '10.0.0.1');
    igual(0, $eventos(), 'Tema sin procesador: no se guarda');
    igual(['tema_raro' => 2], temas_desconocidos_ml(), 'Suma al contador de temas desconocidos');
    afirmar(str_contains(html_resumen_integraciones(), 'tema_raro'), 'Integraciones lo muestra en el recuadro');

    [$http, $id] = ml_recibir_aviso(aviso_ml_crudo(), '10.0.0.1');
    afirmar($http === 200 && $id > 0, 'Un aviso bueno se guarda');
    $claves = array_keys(json_decode((string)valor('SELECT cuerpo FROM eventos_entrantes WHERE id = ?', [$id]), true));
    sort($claves);
    igual(['application_id', 'attempts', 'resource', 'sent', 'topic', 'user_id'], $claves, 'Cuerpo con solo los campos útiles (sin _id, received ni extra)');
    igual([200, null], ml_recibir_aviso(aviso_ml_crudo(['sent' => '2026-12-29T10:00:05.000Z']), '10.0.0.1'), 'Otro aviso del mismo recurso con uno pendiente: no se guarda');
    q("UPDATE eventos_entrantes SET estado = 'hecho' WHERE id = ?", [$id]);
    afirmar(ml_recibir_aviso(aviso_ml_crudo(['sent' => '2026-12-29T10:00:09.000Z']), '10.0.0.1')[1] > 0, 'Ya procesado el anterior: el nuevo sí se guarda');
});

prueba('128 · Webhook de ML: el aviso 121 de la misma IP en un minuto recibe 429; otra IP sigue pasando', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    for ($i = 1; $i <= 120; $i++) $ultimo = ml_recibir_aviso(aviso_ml_crudo(['application_id' => 'otra']), '10.0.0.9')[0];
    igual(200, $ultimo, 'Los primeros 120 pasan');
    igual(429, ml_recibir_aviso(aviso_ml_crudo(), '10.0.0.9')[0], 'El 121 recibe 429');
    igual(200, ml_recibir_aviso(aviso_ml_crudo(), '10.0.0.10')[0], 'Otra IP pasa');
    q('UPDATE ml_avisos_ip SET minuto = minuto - 120');
    igual(2, purgar_avisos_ip(), 'La limpieza borra el conteo viejo');
});

prueba('145 · Freno de ceros: más publicaciones de las permitidas pasando a 0 en 5 min pausan la sincronización antes de mandar; se reanuda a mano', function () {
    simuladores_limpios();
    $admin = como('admin');
    cuenta_ml_prueba(1);
    guardar_ajuste('freno_ceros_limite', '2');
    $ids = [];
    foreach (['Z1', 'Z2', 'Z3'] as $i => $sku) {
        $ids[$sku] = producto_prueba($sku, 5);
        ml_falso_item("MLZ$i", ['seller_sku' => $sku]);
        publicacion_ligada('ml', 1, "MLZ$i", '', $ids[$sku]);
    }
    encolar_stock(array_values($ids), true);
    correr_trabajadores();
    igual(3, (int)valor('SELECT COUNT(*) FROM publicaciones WHERE ultimo_enviado = 5'), 'Primero se mandan 5 de cada uno');

    foreach ($ids as $pid) registrar_movimientos([['producto_id' => $pid, 'tipo' => 'danado', 'cantidad' => 5, 'motivo' => 'Golpeado']], 1);
    $GLOBALS['ml_falso']['llamadas'] = [];
    $r = sincronizar_stock(500, 60);
    afirmar(!empty($r['pausada']), 'La vuelta se detiene');
    igual(0, count(array_filter($GLOBALS['ml_falso']['llamadas'], fn($l) => $l['metodo'] === 'PUT')), 'No manda ningún cero');
    igual(3, (int)valor('SELECT COUNT(*) FROM cola_stock'), 'La cola se conserva');
    afirmar(stock_pausado() !== null, 'Queda pausada');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'stock_pausado' AND urgente = 1 AND atendido IS NULL"), 'Aviso urgente');
    afirmar(str_contains(html_resumen_integraciones(), 'Reanudar sincronización'), 'Integraciones muestra la pausa y el botón');
    correr_trabajadores();
    igual(3, (int)valor('SELECT COUNT(*) FROM publicaciones WHERE ultimo_enviado = 5'), 'Pausada, nada sale en la siguiente vuelta');

    reanudar_sincronizacion($admin);
    correr_trabajadores();
    igual(3, (int)valor('SELECT COUNT(*) FROM publicaciones WHERE ultimo_enviado = 0'), 'Reanudada a mano: salen los ceros');
    igual(0, (int)$GLOBALS['ml_falso']['items']['MLZ0']['available_quantity'], 'ML recibe el 0');
    falla(fn() => reanudar_sincronizacion($admin), 'Reanudar sin pausa', 'no está pausada');
});

prueba('146 · Freno de ceros: dentro del límite no frena, y la ventana de 5 minutos vuelve a empezar', function () {
    simuladores_limpios();
    como('admin');
    guardar_ajuste('freno_ceros_limite', '3');
    afirmar(!freno_ceros_rebasa(2), '2 de 3');
    afirmar(!freno_ceros_rebasa(1), '3 de 3');
    afirmar(freno_ceros_rebasa(1), 'El 4.º en la misma ventana rebasa');
    guardar_ajuste('freno_ceros_ventana', (time() - 301) . '|3');
    afirmar(!freno_ceros_rebasa(3), 'Pasados 5 minutos vuelve a contar desde 0');
    afirmar(!freno_ceros_rebasa(0), 'Sin ceros nunca frena');
});

prueba('147 · Paro de emergencia: solo con contraseña reciente, apaga todas las cuentas y tiendas y deja un aviso urgente', function () {
    simuladores_limpios();
    $admin = como('admin');
    cuenta_ml_prueba(1);
    cuenta_ml_prueba(2);
    tienda_woo_prueba('s', ['sincronizar_stock' => 1]);
    q('UPDATE tiendas_woo SET sincronizar_stock = 1');
    afirmar(str_contains(html_resumen_integraciones(), 'Apagar toda la sincronización'), 'El botón está en el resumen');
    $_SESSION['reauth'] = 0;
    falla(fn() => paro_emergencia_stock($admin), 'Sin contraseña reciente', 'contraseña');
    igual(3, (int)valor('SELECT (SELECT SUM(sincronizar_stock) FROM cuentas_ml) + (SELECT SUM(sincronizar_stock) FROM tiendas_woo)'), 'Sigue todo encendido');
    $_SESSION['reauth'] = time();
    igual(3, paro_emergencia_stock($admin), 'Apaga las 3');
    igual(0, (int)valor('SELECT (SELECT SUM(sincronizar_stock) FROM cuentas_ml) + (SELECT SUM(sincronizar_stock) FROM tiendas_woo)'), 'Todo apagado');
    igual(1, (int)valor("SELECT COUNT(*) FROM avisos_integracion WHERE tipo = 'paro_emergencia' AND urgente = 1"), 'Aviso urgente');
    afirmar((bool)valor("SELECT 1 FROM bitacora WHERE detalle LIKE 'PARO DE EMERGENCIA%'"), 'Queda en la bitácora');
});
