<?php
declare(strict_types=1);

/* ---------- Stock publicado (7.7) ----------
   - encolar_stock(): "hay que avisar el disponible de estos productos". Se llama dentro de la MISMA
     transacción que el movimiento o el cambio de apartado. Incluye los kits que usan la pieza.
   - disponible_para(): lo que se publica en UNA publicación (valor final, nunca "resta 1").
   - sincronizar_stock(): el trabajador. Toma la cola, calcula, no llama si el valor es igual al
     último enviado, agrupa (un batch por tienda Woo; una llamada por publicación de ML con todas sus
     variaciones) y reintenta con espera creciente si falla.
   Los envíos reales los hacen enviar_stock_ml() y enviar_stock_woo(), que se programan en los
   conectores (etapas 12 y 13). Mientras no existan, nada se manda y la cola espera. */

const ESPERAS_STOCK_MIN = [1, 2, 5, 15, 60];

/* ---------- Freno de ceros y paro de emergencia ----------
   Freno de ceros: si en FRENO_CEROS_MINUTOS se van a mandar más de freno_ceros_limite (ajustes_app, 200 de
   fábrica) publicaciones que pasan de stock > 0 a 0, la sincronización se pausa sola ANTES de mandar ese lote
   y avisa (aviso urgente + administradores). Al reanudar hay una tregua de 5 minutos para mandar lo que quedó. Un error de cálculo o un conteo mal aprobado no debe vaciar las
   tiendas. Se reanuda a mano en Integraciones (con contraseña). Mientras está pausada la cola se conserva.
   Paro de emergencia: botón en Integraciones que apaga la sincronización de todas las cuentas y tiendas. */

const FRENO_CEROS_LIMITE = 200;
const FRENO_CEROS_MINUTOS = 5;

/** La pausa global de la sincronización (freno de ceros), o null si no hay. ['motivo', 'desde', 'detalle']. */
function stock_pausado(): ?array
{
    $v = ajuste_app_fresco('stock_pausa');
    if ($v === '') return null;
    $d = json_decode($v, true);
    return is_array($d) ? $d : ['motivo' => 'pausa', 'desde' => '', 'detalle' => $v];
}

function freno_ceros_limite(): int
{
    $v = ajuste_app_fresco('freno_ceros_limite');
    return $v !== '' && (int)$v > 0 ? (int)$v : FRENO_CEROS_LIMITE;
}

/** Suma $ceros a la ventana de 5 minutos. Regresa true si con ellos se rebasa el límite (no los suma). */
function freno_ceros_rebasa(int $ceros): bool
{
    if ($ceros <= 0) return false;
    // Recién reanudada a mano: lo que quedó en cola ya lo revisó un administrador; no vuelve a frenar enseguida.
    if ((int)ajuste_app_fresco('freno_ceros_tregua') > time()) return false;
    [$inicio, $n] = array_map('intval', explode('|', ajuste_app_fresco('freno_ceros_ventana') . '|0|0'));
    if ($inicio <= 0 || time() - $inicio >= FRENO_CEROS_MINUTOS * 60) { $inicio = time(); $n = 0; }
    if ($n + $ceros > freno_ceros_limite()) return true;
    guardar_ajuste('freno_ceros_ventana', $inicio . '|' . ($n + $ceros));
    return false;
}

/** Pausa toda la sincronización (la usa el freno de ceros) y avisa. */
function pausar_sincronizacion(string $motivo, string $detalle): void
{
    if (stock_pausado()) return;
    $desde = date('Y-m-d H:i:s');
    guardar_ajuste('stock_pausa', json_encode(['motivo' => $motivo, 'desde' => $desde, 'detalle' => mb_substr($detalle, 0, 150)], JSON_UNESCAPED_UNICODE));
    $msg = 'Sincronización de stock PAUSADA: ' . $detalle . ' Revisa qué pasó y reanúdala a mano en Integraciones → Resumen.';
    crear_aviso('stock_pausado', 'pausa:' . $desde, $msg, true);
    bitacora('integracion', $msg);
    try { avisar_admins('Sincronización de stock pausada', $msg); } catch (Throwable $ex) { error_log('Aviso de pausa de stock: ' . $ex->getMessage()); }
}

/** Reanuda la sincronización pausada por el freno de ceros. Pide la contraseña. */
function reanudar_sincronizacion(array $u): void
{
    $p = stock_pausado();
    if (!$p) throw new RuntimeException('La sincronización no está pausada.');
    exigir_reautenticacion($u, 'reanudar la sincronización de stock');
    guardar_ajuste('stock_pausa', '');
    guardar_ajuste('freno_ceros_ventana', '');
    guardar_ajuste('freno_ceros_tregua', (string)(time() + FRENO_CEROS_MINUTOS * 60));
    bitacora('integracion', $u['nombre'] . ' reanudó la sincronización de stock (estaba pausada desde ' . ($p['desde'] ?? '?') . ': ' . ($p['detalle'] ?? '') . ')');
    avisar_alto_impacto($u, 'reanudó la sincronización de stock.');
}

/** Paro de emergencia: apaga la sincronización de stock de todas las cuentas de ML y tiendas Woo. Regresa cuántas apagó. */
function paro_emergencia_stock(array $u): int
{
    exigir_reautenticacion($u, 'apagar la sincronización de stock de todas las cuentas y tiendas');
    $n = q('UPDATE cuentas_ml SET sincronizar_stock = 0 WHERE sincronizar_stock = 1')->rowCount()
       + q('UPDATE tiendas_woo SET sincronizar_stock = 0 WHERE sincronizar_stock = 1')->rowCount();
    $msg = 'PARO DE EMERGENCIA: ' . $u['nombre'] . " apagó la sincronización de stock de todas las cuentas y tiendas ($n estaban encendidas). Las ventas siguen entrando; el stock ya no se manda. Para volver, enciende cada cuenta en Integraciones.";
    crear_aviso('paro_emergencia', 'paro:' . date('Y-m-d H:i:s'), $msg, true);
    bitacora('integracion', $msg);
    avisar_alto_impacto($u, "apagó la sincronización de stock de todas las cuentas y tiendas ($n).");
    return $n;
}

/** ¿Hay alguna publicación ligada? Si no, encolar no hace nada (la app sin integraciones no paga el costo). */
function hay_publicaciones_ligadas(): bool
{
    // En cuanto hay una, ya no se vuelve a preguntar en esta petición.
    if (empty($GLOBALS['__cache_hay_ligadas'])) $GLOBALS['__cache_hay_ligadas'] = (bool)valor('SELECT 1 FROM publicaciones WHERE producto_id IS NOT NULL LIMIT 1');
    return $GLOBALS['__cache_hay_ligadas'];
}

/**
 * Encola productos para avisar su disponible (y los kits que usan esas piezas).
 * Prioridad 1 si el disponible llegó a 0: se manda primero (contra sobreventa).
 */
function encolar_stock(array $producto_ids, bool $forzar = false): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $producto_ids))));
    if (!$ids || (!$forzar && !hay_publicaciones_ligadas())) return;
    $lista = implode(',', $ids);
    foreach (filas("SELECT DISTINCT kit_id FROM kit_piezas WHERE pieza_id IN ($lista)") as $k) $ids[] = (int)$k['kit_id'];
    $ids = array_values(array_unique($ids));
    sort($ids);
    foreach (filas('SELECT id, stock, reservado, colchon_global, es_kit FROM productos WHERE id IN (' . implode(',', $ids) . ')') as $p) {
        $prioridad = disponible_producto($p) - (int)$p['colchon_global'] <= 0 ? 1 : 0;
        q('INSERT INTO cola_stock (producto_id, prioridad, solicitado, siguiente_intento) VALUES (?, ?, NOW(6), NOW())
           ON DUPLICATE KEY UPDATE solicitado = NOW(6), prioridad = VALUES(prioridad),
                                   siguiente_intento = IF(intentos = 0, NOW(), siguiente_intento)',
            [(int)$p['id'], $prioridad]);
    }
}

/** Reencola todos los productos ligados a una cuenta de ML o a una tienda (al encender o reanudar). */
function reencolar_destino(string $origen, int $id): int
{
    $col = $origen === 'ml' ? 'cuenta_ml_id' : 'tienda_woo_id';
    $ids = array_map('intval', array_column(filas("SELECT DISTINCT producto_id FROM publicaciones WHERE origen = ? AND $col = ? AND producto_id IS NOT NULL", [$origen, $id]), 'producto_id'));
    foreach (array_chunk($ids, 500) as $parte) encolar_stock($parte, true);
    return count($ids);
}

/** Cambió a dónde se manda el stock de una cuenta de ML (modo o depósito): se vuelve a mandar todo. */
function reenviar_stock_cuenta_ml(int $cuenta_id): int
{
    q("UPDATE publicaciones SET ultimo_enviado = NULL WHERE origen = 'ml' AND cuenta_ml_id = ?", [$cuenta_id]);
    return reencolar_destino('ml', $cuenta_id);
}

/**
 * Lo que se publica en una publicación, o null si no se manda:
 * sin ligar, sincroniza = 0, Full, kit virtual de ML o producto desactivado.
 *   normal: max(0, stock − reservado − colchón de la publicación − colchón global), con el tope
 *   kit:    min(floor(disponible de cada pieza / cantidad por kit)), cada pieza con su colchón global
 * User Products (009): en cuentas con User Products, las publicaciones del mismo UP comparten stock en ML
 * (el último envío gana). Por eso todas reciben el MENOR valor del grupo: el colchón y el tope más estrictos.
 */
function disponible_para(array $pub): ?int
{
    $n = disponible_propio($pub);
    if ($n === null || ($pub['origen'] ?? '') !== 'ml' || (string)($pub['user_product_id'] ?? '') === '') return $n;
    if (modo_stock_ml((int)$pub['cuenta_ml_id']) === 'items') return $n;
    foreach (filas("SELECT * FROM publicaciones WHERE origen = 'ml' AND cuenta_ml_id = ? AND user_product_id = ? AND id <> ?",
                   [(int)$pub['cuenta_ml_id'], (string)$pub['user_product_id'], (int)$pub['id']]) as $hermana) {
        $m = disponible_propio($hermana);
        if ($m !== null) $n = min($n, $m);
    }
    return $n;
}

/** 'items', 'user_products' o 'multiorigen' (ver ml_modo_stock_de). */
function modo_stock_ml(int $cuenta_id): string
{
    return (string)(valor('SELECT modo_stock FROM cuentas_ml WHERE id = ?', [$cuenta_id]) ?: 'items');
}

/** Lo que le toca a la publicación por sí sola (sin ver las demás de su User Product). */
function disponible_propio(array $pub): ?int
{
    if (empty($pub['producto_id']) || !(int)$pub['sincroniza'] || !empty($pub['kit_ml']) || ($pub['logistica'] ?? '') === 'fulfillment') return null;
    // Pausada a mano, cerrada o en revisión en la plataforma: no se toca (sí la pausada por falta de stock).
    if (in_array((string)($pub['estado_externo'] ?? ''), ['paused', 'closed', 'under_review', 'inactive', 'trash'], true)) return null;
    $p = fila('SELECT id, stock, reservado, colchon_global, es_kit, activo FROM productos WHERE id = ?', [(int)$pub['producto_id']]);
    if (!$p || !$p['activo']) return null;
    if ($p['es_kit']) {
        $base = null;
        foreach (filas('SELECT k.cantidad, p.stock, p.reservado, p.colchon_global FROM kit_piezas k JOIN productos p ON p.id = k.pieza_id WHERE k.kit_id = ?', [(int)$p['id']]) as $k) {
            $n = intdiv(max(0, (int)$k['stock'] - (int)$k['reservado'] - (int)$k['colchon_global']), max(1, (int)$k['cantidad']));
            $base = $base === null ? $n : min($base, $n);
        }
        $base = (int)$base;
    } else {
        $base = (int)$p['stock'] - (int)$p['reservado'];
    }
    $n = max(0, $base - (int)$p['colchon_global'] - (int)$pub['colchon']);
    if ($pub['tope'] !== null && $pub['tope'] !== '') $n = min($n, max(0, (int)$pub['tope']));
    return $n;
}

/** Publicaciones de un producto que hoy se sincronizan (cuenta conectada y encendida, tienda activa y encendida). */
function publicaciones_que_sincronizan(int $producto_id): array
{
    return filas(
        "SELECT pu.*, c.modo_stock AS modo_stock_ml FROM publicaciones pu
           LEFT JOIN cuentas_ml c ON pu.origen = 'ml' AND c.id = pu.cuenta_ml_id
           LEFT JOIN tiendas_woo t ON pu.origen = 'woo' AND t.id = pu.tienda_woo_id
          WHERE pu.producto_id = ? AND pu.sincroniza = 1 AND pu.kit_ml = 0 AND COALESCE(pu.logistica, '') <> 'fulfillment'
            AND ((pu.origen = 'ml' AND c.activo = 1 AND c.estado_conexion = 'conectada' AND c.sincronizar_stock = 1)
              OR (pu.origen = 'woo' AND t.activo = 1 AND t.sincronizar_stock = 1))",
        [$producto_id]
    );
}

/**
 * El trabajador de stock. Toma hasta $lote productos de la cola (primero los de prioridad alta) y
 * manda lo que cambió. Regresa ['productos', 'enviadas', 'sin_cambio', 'errores'].
 */
function sincronizar_stock(int $lote = 50, float $segundos = 40.0): array
{
    $r = ['productos' => 0, 'enviadas' => 0, 'sin_cambio' => 0, 'errores' => 0];
    if (stock_pausado()) return $r + ['pausada' => true];
    $limite = microtime(true) + $segundos;
    $cola = filas('SELECT producto_id, solicitado, intentos FROM cola_stock WHERE siguiente_intento <= NOW() ORDER BY prioridad DESC, solicitado LIMIT ' . max(1, min(500, $lote)));
    if (!$cola) return $r;

    // 1. Calcular el valor de cada publicación; solo se manda lo que cambió.
    $por_ml = [];   // "cuenta|item" => [[pub, valor], …] (las variaciones de un item van juntas)
                    // "cuenta|up:UP" en cuentas con User Products: un solo envío por User Product
    $por_woo = [];  // tienda => [[pub, valor], …]
    $fallas = [];   // producto_id => error
    foreach ($cola as $c) {
        $r['productos']++;
        foreach (publicaciones_que_sincronizan((int)$c['producto_id']) as $pub) {
            $valor = disponible_para($pub);
            if ($valor === null) continue;
            if ($pub['ultimo_enviado'] !== null && (int)$pub['ultimo_enviado'] === $valor && $pub['error'] === null) { $r['sin_cambio']++; continue; }
            if ($pub['origen'] === 'ml') {
                $up = (string)($pub['user_product_id'] ?? '');
                $clave = $up !== '' && ($pub['modo_stock_ml'] ?? 'items') !== 'items' ? "up:$up" : (string)$pub['externo_id'];
                $por_ml[$pub['cuenta_ml_id'] . '|' . $clave][] = [$pub, $valor];
            }
            else $por_woo[(int)$pub['tienda_woo_id']][] = [$pub, $valor];
        }
    }

    // Freno de ceros: publicaciones que pasarían de stock > 0 a 0 en este lote.
    $ceros = 0;
    foreach (array_merge(array_merge([], ...array_values($por_woo)), array_merge([], ...array_values($por_ml))) as [$pub, $valor]) {
        if ($valor === 0 && $pub['ultimo_enviado'] !== null && (int)$pub['ultimo_enviado'] > 0) $ceros++;
    }
    if (freno_ceros_rebasa($ceros)) {
        pausar_sincronizacion('freno_ceros', "más de " . freno_ceros_limite() . ' publicaciones iban a quedar en 0 en ' . FRENO_CEROS_MINUTOS . " minutos (este lote: $ceros).");
        return $r + ['pausada' => true];
    }

    // 2. Mandar: un batch por tienda y una llamada por publicación de ML.
    $resultados = []; // pub_id => null (bien) | texto de error
    foreach ($por_woo as $tienda => $lista) {
        if (microtime(true) > $limite) break;
        $resultados += enviar_lote('woo', fn() => function_exists('enviar_stock_woo') ? enviar_stock_woo((int)$tienda, $lista) : null, $lista);
    }
    foreach ($por_ml as $clave => $lista) {
        if (microtime(true) > $limite) break;
        [$cuenta, $destino] = explode('|', $clave, 2);
        $resultados += enviar_lote('ml', fn() => function_exists('enviar_stock_ml') ? enviar_stock_ml((int)$cuenta, $destino, $lista) : null, $lista);
    }

    // 3. Guardar lo enviado y resolver la cola por producto.
    foreach (array_merge(array_merge([], ...array_values($por_woo)), array_merge([], ...array_values($por_ml))) as [$pub, $valor]) {
        if (!array_key_exists((int)$pub['id'], $resultados)) { $fallas[(int)$pub['producto_id']] ??= 'Se acabó el tiempo de esta vuelta'; continue; }
        $err = $resultados[(int)$pub['id']];
        if ($err === null) {
            q('UPDATE publicaciones SET ultimo_enviado = ?, ultimo_envio = NOW(), error = NULL WHERE id = ?', [$valor, $pub['id']]);
            $r['enviadas']++;
        } else {
            q('UPDATE publicaciones SET error = ? WHERE id = ?', [mb_substr($err, 0, 500), $pub['id']]);
            $fallas[(int)$pub['producto_id']] = $err;
            $r['errores']++;
        }
    }
    foreach ($cola as $c) {
        $pid = (int)$c['producto_id'];
        if (isset($fallas[$pid])) {
            $n = (int)$c['intentos'] + 1;
            $min = ESPERAS_STOCK_MIN[min($n - 1, count(ESPERAS_STOCK_MIN) - 1)];
            q('UPDATE cola_stock SET intentos = ?, siguiente_intento = NOW() + INTERVAL ? MINUTE, error = ? WHERE producto_id = ?',
                [min(255, $n), $min, mb_substr($fallas[$pid], 0, 500), $pid]);
        } else {
            // Solo se borra si nadie lo volvió a encolar mientras se mandaba.
            q('DELETE FROM cola_stock WHERE producto_id = ? AND solicitado = ?', [$pid, $c['solicitado']]);
        }
    }
    return $r;
}

/**
 * Llama al enviador y normaliza: regresa [pub_id => null | error]. Si el conector todavía no existe
 * (función no programada) o lanza una excepción, todas las publicaciones del lote quedan con error.
 */
function enviar_lote(string $origen, callable $enviar, array $lista): array
{
    $out = [];
    try {
        $res = $enviar();
        if ($res === null) {
            foreach ($lista as [$pub]) $out[(int)$pub['id']] = 'El conector de ' . ($origen === 'ml' ? 'Mercado Libre' : 'WooCommerce') . ' todavía no está programado.';
            return $out;
        }
        foreach ($lista as [$pub]) $out[(int)$pub['id']] = array_key_exists((int)$pub['id'], $res) ? $res[(int)$pub['id']] : 'Sin respuesta para esta publicación';
    } catch (Throwable $ex) {
        foreach ($lista as [$pub]) $out[(int)$pub['id']] = $ex->getMessage();
    }
    return $out;
}
