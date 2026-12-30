<?php
declare(strict_types=1);

/* ---------- Mercado Libre: órdenes para métricas (014) ----------
   Cada orden que la app ve (notificación orders_v2, reconciliación cada 15 min o "Traer historial de ventas")
   se guarda en ml_ordenes + ml_ordenes_partidas, en sombra y en real. Solo las leen los Reportes.
   NUNCA tocan productos.stock, reservado, movimientos ni apartados: el inventario se sigue moviendo solo con
   las ventas reales (modo real), como siempre. Una falla aquí nunca frena el procesamiento de la orden. */

/** Fecha de ML → DATETIME local; sin fecha, ahora. */
function ml_fecha_orden(array $o): string
{
    return ml_fecha_local((string)($o['date_created'] ?? $o['date_closed'] ?? '')) ?? date('Y-m-d H:i:s');
}

/**
 * Guarda o actualiza una orden de ML (y sus partidas). $es_full: si se sabe por el envío; si no, se
 * deduce de las publicaciones (todas en Full). $venta_id: la venta de la app que le corresponde, si hay.
 */
function ml_guardar_orden_metricas(int $cuenta_id, array $o, ?bool $es_full = null, ?int $venta_id = null): void
{
    $oid = (string)($o['id'] ?? '');
    if (!ctype_digit($oid)) return;
    $partidas = [];
    $comision = 0.0;
    $todas_full = true;
    foreach ((array)($o['order_items'] ?? []) as $oi) {
        $r = ml_ligar_renglon($cuenta_id, $oi);
        $item = (string)($oi['item']['id'] ?? '');
        if ($item === '') continue;
        $var = isset($oi['item']['variation_id']) && $oi['item']['variation_id'] !== null ? (string)$oi['item']['variation_id'] : '';
        $comision += (float)($oi['sale_fee'] ?? 0) * $r['cantidad'];
        $todas_full = $todas_full && $r['full'];
        $k = "$item|$var";
        if (isset($partidas[$k])) { $partidas[$k]['cantidad'] += $r['cantidad']; continue; }
        $partidas[$k] = ['item' => $item, 'var' => $var, 'sku' => mb_substr((string)($oi['item']['seller_sku'] ?? ''), 0, 120) ?: null,
                         'titulo' => mb_substr($r['titulo'], 0, 255) ?: null, 'cantidad' => $r['cantidad'],
                         'precio' => $r['precio_unitario'], 'producto_id' => $r['producto_id']];
    }
    $total = isset($o['total_amount']) ? (float)$o['total_amount']
        : array_sum(array_map(fn($p) => $p['cantidad'] * (float)($p['precio'] ?? 0), $partidas));
    $full = $es_full ?? ($partidas && $todas_full);
    $pack = !empty($o['pack_id']) && ctype_digit((string)$o['pack_id']) ? (string)$o['pack_id'] : null;
    q('INSERT INTO ml_ordenes (cuenta_ml_id, order_id, pack_id, fecha_venta, estado, total, comision, es_full, venta_id, actualizado)
       VALUES (?,?,?,?,?,?,?,?,?,NOW())
       ON DUPLICATE KEY UPDATE pack_id = VALUES(pack_id), fecha_venta = VALUES(fecha_venta), estado = VALUES(estado), total = VALUES(total),
                               comision = VALUES(comision), es_full = VALUES(es_full), venta_id = COALESCE(VALUES(venta_id), venta_id), actualizado = NOW()',
        [$cuenta_id, $oid, $pack, ml_fecha_orden($o), mb_substr((string)($o['status'] ?? ''), 0, 30), round($total, 2), round($comision, 2), $full ? 1 : 0, $venta_id]);
    if ($partidas) {
        q('DELETE FROM ml_ordenes_partidas WHERE cuenta_ml_id = ? AND order_id = ?', [$cuenta_id, $oid]);
        foreach ($partidas as $p) {
            q('INSERT INTO ml_ordenes_partidas (cuenta_ml_id, order_id, item_id, variacion_id, sku, titulo, cantidad, precio_unitario, producto_id) VALUES (?,?,?,?,?,?,?,?,?)',
                [$cuenta_id, $oid, $p['item'], $p['var'], $p['sku'], $p['titulo'], $p['cantidad'], $p['precio'], $p['producto_id']]);
        }
    }
}

/** Igual que ml_guardar_orden_metricas(), pero una falla solo se anota: nunca frena ventas ni inventario. */
function ml_guardar_orden_segura(int $cuenta_id, array $o, ?bool $es_full = null, ?int $venta_id = null): void
{
    try {
        ml_guardar_orden_metricas($cuenta_id, $o, $es_full, $venta_id);
    } catch (Throwable $ex) {
        error_log('ml_ordenes ' . ($o['id'] ?? '?') . ': ' . $ex->getMessage());
    }
}

/** La venta de la app que corresponde a estas órdenes (modo real, o la capturada a mano en sombra). */
function ml_ordenes_ligar_venta(int $cuenta_id, array $order_ids, int $venta_id): void
{
    $ids = array_values(array_filter(array_map('strval', $order_ids), 'ctype_digit'));
    if (!$ids || $venta_id <= 0) return;
    try {
        q('UPDATE ml_ordenes SET venta_id = ? WHERE cuenta_ml_id = ? AND order_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge([$venta_id, $cuenta_id], $ids));
    } catch (Throwable $ex) {
        error_log('ml_ordenes venta ' . $venta_id . ': ' . $ex->getMessage());
    }
}

/**
 * Al ligar (o desligar) una publicación de ML: sus partidas toman el producto, para que la utilidad de las
 * órdenes pasadas se complete sola. Al desligar se quita solo donde tenía el producto anterior.
 */
function ml_ordenes_completar_producto(int $publicacion_id, ?int $antes = null): void
{
    try {
        $pub = fila("SELECT origen, cuenta_ml_id, externo_id, variacion_id, producto_id FROM publicaciones WHERE id = ?", [$publicacion_id]);
        if (!$pub || $pub['origen'] !== 'ml') return;
        $par = [(int)$pub['cuenta_ml_id'], (string)$pub['externo_id'], (string)$pub['variacion_id']];
        if ($pub['producto_id']) {
            q('UPDATE ml_ordenes_partidas SET producto_id = ? WHERE cuenta_ml_id = ? AND item_id = ? AND variacion_id = ?', array_merge([(int)$pub['producto_id']], $par));
        } elseif ($antes) {
            q('UPDATE ml_ordenes_partidas SET producto_id = NULL WHERE cuenta_ml_id = ? AND item_id = ? AND variacion_id = ? AND producto_id = ?', array_merge($par, [$antes]));
        }
    } catch (Throwable $ex) {
        error_log('ml_ordenes ligar: ' . $ex->getMessage());
    }
}

/* ---------- Historial: "Traer historial de ventas" ----------
   Por eventos (tema importar_ordenes), de lo más reciente hacia atrás, en tramos de 7 días:
   GET /orders/search?seller=…&order.date_created.from=…&order.date_created.to=…&sort=date_asc&limit=50&offset=…
   - Si un tramo trae más órdenes de las que se pueden paginar con offset, se parte a la mitad (sin perder ninguna).
   - 401, 429, 5xx o sin conexión: el evento se reintenta (el freno compartido lo pone ml_api).
   - Cualquier otro error en un tramo (ML no da órdenes tan viejas): el historial se detiene ahí y lo dice.
   No inventa el límite de antigüedad de ML: lo descubre. Las órdenes nuevas entran por notificación y reconciliación. */

const ML_HISTORIAL_TRAMO_DIAS = 7;

/** Cuántas órdenes se pueden recorrer con offset en una búsqueda (ajustable en ajustes_app). */
function ml_max_offset_ordenes(): int
{
    return max(100, (int)ajuste_app('ml_ordenes_max_offset', 1000));
}

/** Timestamp → fecha ISO con zona para los filtros de /orders/search. */
function ml_iso(int $ts): string
{
    return date('Y-m-d\TH:i:s.000P', $ts);
}

/** Empieza a traer el historial de órdenes desde $desde (Y-m-d). Regresa el id del evento o null si ya hay uno en curso. */
function ml_iniciar_historial(int $cuenta_id, string $desde): ?int
{
    if (valor("SELECT id FROM eventos_entrantes WHERE origen = 'ml' AND cuenta_ml_id = ? AND tema = 'importar_ordenes' AND estado IN ('pendiente','procesando') LIMIT 1", [$cuenta_id])) return null;
    $limite = strtotime($desde . ' 00:00:00');
    if (!$limite || $limite > time()) throw new RuntimeException('Elige una fecha de inicio que ya haya pasado.');
    $corrida = date('YmdHis') . '-' . bin2hex(random_bytes(3));   // única aunque otra corrida haya empezado en el mismo segundo
    q("UPDATE cuentas_ml SET historial_estado = 'en curso' WHERE id = ?", [$cuenta_id]);
    $hasta = strtotime('tomorrow');   // el fin de cada tramo es exclusivo
    $estado = ['corrida' => $corrida, 'n' => 1, 'limite' => $limite, 'cursor' => $hasta, 'tramos' => [], 'offset' => 0];
    $estado = ml_historial_siguiente_ventana($estado);
    return guardar_evento('ml', $cuenta_id, null, 'importar_ordenes', 'historial:1', json_encode($estado), "$corrida:1");
}

/** Agrega a la cola la siguiente ventana de 7 días hacia atrás (si aún no se llega a la fecha de inicio). */
function ml_historial_siguiente_ventana(array $estado): array
{
    if ($estado['cursor'] <= $estado['limite']) return $estado;
    $desde = max($estado['limite'], strtotime('-' . ML_HISTORIAL_TRAMO_DIAS . ' days', $estado['cursor']));
    $estado['tramos'][] = [$desde, $estado['cursor']];
    $estado['cursor'] = $desde;
    return $estado;
}

/** Procesador de una página del historial. */
function ml_procesar_historial(array $e): string
{
    $cuenta_id = (int)$e['cuenta_ml_id'];
    $estado = json_decode((string)$e['cuerpo'], true) ?: [];
    $c = ml_cuenta_para_procesar($cuenta_id);
    if (!$c['ml_user_id'] || empty($estado['tramos'])) return 'ignorado';
    [$desde, $hasta] = $estado['tramos'][0];
    $offset = (int)($estado['offset'] ?? 0);

    $res = ml_api($cuenta_id, 'GET', '/orders/search?' . http_build_query([
        'seller' => $c['ml_user_id'], 'order.date_created.from' => ml_iso((int)$desde), 'order.date_created.to' => ml_iso((int)$hasta - 1),
        'sort' => 'date_asc', 'limit' => 50, 'offset' => $offset]));
    if (in_array($res['http'], [0, 401, 429], true) || $res['http'] >= 500) {
        throw new RuntimeException('Mercado Libre no respondió el historial (HTTP ' . $res['http'] . '). Se reintenta más tarde.');
    }
    if ($res['http'] !== 200 || !is_array($res['datos'])) {
        // ML no da órdenes de este tramo: aquí termina lo que se puede traer.
        q('UPDATE cuentas_ml SET historial_estado = ?, historial_desde = (SELECT DATE(MIN(fecha_venta)) FROM ml_ordenes WHERE cuenta_ml_id = ?) WHERE id = ?',
            ['ML no da órdenes antes de ' . date('d/m/Y', (int)$hasta), $cuenta_id, $cuenta_id]);
        return 'hecho';
    }
    $datos = $res['datos'];
    $total = (int)($datos['paging']['total'] ?? 0);
    $lista = (array)($datos['results'] ?? []);

    if ($offset === 0 && $total > ml_max_offset_ordenes() && ($hasta - $desde) > 120) {
        // Más órdenes de las que deja paginar: el tramo se parte a la mitad y se pide cada mitad.
        $medio = (int)(($desde + $hasta) / 2);
        array_splice($estado['tramos'], 0, 1, [[$desde, $medio], [$medio, $hasta]]);
    } else {
        foreach ($lista as $o) if (is_array($o)) ml_guardar_orden_metricas($cuenta_id, $o);
        if (count($lista) === 50 && $offset + 50 < min($total, ml_max_offset_ordenes())) {
            $estado['offset'] = $offset + 50;
        } else {
            array_shift($estado['tramos']);
            $estado['offset'] = 0;
            if (!$estado['tramos']) $estado = ml_historial_siguiente_ventana($estado);
        }
    }
    q('UPDATE cuentas_ml SET historial_desde = (SELECT DATE(MIN(fecha_venta)) FROM ml_ordenes WHERE cuenta_ml_id = ?) WHERE id = ?', [$cuenta_id, $cuenta_id]);
    if (!$estado['tramos']) {
        q("UPDATE cuentas_ml SET historial_estado = 'terminado' WHERE id = ?", [$cuenta_id]);
        return 'hecho';
    }
    $estado['n'] = (int)$estado['n'] + 1;
    guardar_evento('ml', $cuenta_id, null, 'importar_ordenes', 'historial:' . $estado['n'], json_encode($estado), $estado['corrida'] . ':' . $estado['n']);
    return 'hecho';
}

/** Para la tarjeta de la cuenta: órdenes guardadas, desde cuándo y en qué va el historial. */
function ml_resumen_historial(array $c): array
{
    return [
        'ordenes' => (int)valor('SELECT COUNT(*) FROM ml_ordenes WHERE cuenta_ml_id = ?', [(int)$c['id']]),
        'desde' => $c['historial_desde'] ?? null,
        'estado' => $c['historial_estado'] ?? null,
        'en_curso' => (bool)valor("SELECT 1 FROM eventos_entrantes WHERE origen = 'ml' AND cuenta_ml_id = ? AND tema = 'importar_ordenes' AND estado IN ('pendiente','procesando') LIMIT 1", [(int)$c['id']]),
        'error' => valor("SELECT error FROM eventos_entrantes WHERE origen = 'ml' AND cuenta_ml_id = ? AND tema = 'importar_ordenes' AND estado = 'error' ORDER BY id DESC LIMIT 1", [(int)$c['id']]),
    ];
}

registrar_procesador('ml', 'importar_ordenes', 'ml_procesar_historial');
