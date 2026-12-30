<?php
declare(strict_types=1);

/* ---------- Reportes · ?p=reportes ("¿Cómo nos fue?") ----------
   Lo que antes estaba en la pestaña Reportes del Panel, en una sola pantalla con filtros:
   periodo (Hoy, Semana, Mes, Año) y Canal, Cuenta de ML y Vendedor.
   Los filtros aplican a todo lo que sale de ventas; lo que sale de movimientos (entradas, devoluciones,
   dañados) es de toda la bodega porque un movimiento no siempre tiene canal ni vendedor.
   Ventas de Mercado Libre: desde sus órdenes (ml_ordenes, 014), con historial y sin tocar inventario. */

/** Filtros de la pantalla, ya validados: ['canal' => id|0, 'cuenta' => id|0, 'vendedor' => id|0]. */
function filtros_reporte(): array
{
    return [
        'canal' => max(0, entero($_GET['canal'] ?? 0)),
        'cuenta' => max(0, entero($_GET['cuenta'] ?? 0)),
        'vendedor' => max(0, entero($_GET['vendedor'] ?? 0)),
    ];
}

/** Condición extra sobre ventas (alias v) según los filtros: [sql, parámetros]. */
function sql_filtro_ventas(array $f): array
{
    $sql = '';
    $par = [];
    if ($f['canal']) { $sql .= ' AND v.canal_id = ?'; $par[] = $f['canal']; }
    if ($f['cuenta']) { $sql .= ' AND v.cuenta_ml_id = ?'; $par[] = $f['cuenta']; }
    if ($f['vendedor']) { $sql .= ' AND v.vendedor_id = ?'; $par[] = $f['vendedor']; }
    return [$sql, $par];
}

/* ---------- Fuente de las ventas (014) ----------
   Ventas del canal propio (y cuentas de ML sin órdenes): tabla ventas, como siempre.
   Mercado Libre: sus órdenes (ml_ordenes + ml_ordenes_partidas), en sombra y en real, con historial.
   Sin doble conteo: una venta de la app ligada a una orden de ML (la que crea el modo real, o la capturada a
   mano y ligada por número) no se suma: ya cuenta desde ml_ordenes. Solo lectura: nada aquí escribe en la base. */

/** Precio y costo de un renglón vendido de la app: el guardado en la venta o, si no hay, el del producto. */
const SQL_PRECIO_VP = 'COALESCE(vp.precio_unitario, p.precio)';
const SQL_COSTO_VP = 'COALESCE(vp.costo_unitario, p.costo)';

/** Canal de Mercado Libre para las órdenes (subconsulta, para no fallar si no hay canal). */
const SQL_CANAL_ML = '(SELECT id FROM canales_venta WHERE pide_cuenta_ml = 1 ORDER BY activo DESC, id LIMIT 1)';

/** ¿Las órdenes de ML entran con estos filtros? (no tienen vendedor; con otro canal tampoco) */
function ml_entra_en_filtros(array $f): bool
{
    if ($f['vendedor']) return false;
    if ($f['canal'] && $f['canal'] !== (int)valor(SQL_CANAL_ML)) return false;
    return true;
}

/**
 * Renglones vendidos del periodo [ini, fin) con los filtros: [sql de una tabla derivada, parámetros].
 * Columnas: venta_key, fecha, hora, canal_id, cuenta_ml_id, vendedor_id, es_full, producto_id, cantidad,
 * precio, costo (unitarios), origen ('app' | 'ml'), comision y envio. Costo de ML: productos.costo, solo con producto ligado.
 * comision y envio: lo que le toca al renglón de la comisión y del envío de su venta u orden, repartidos
 * en proporción al importe (cantidad × precio). Así la utilidad neta solo descuenta lo de las piezas que cuenta.
 */
function sql_renglones_vendidos(string $ini, string $fin, array $f): array
{
    // Importe de toda la venta / orden, para repartir su comisión y su envío entre los renglones.
    $imp_venta = "(SELECT SUM(vp2.cantidad * COALESCE(vp2.precio_unitario, p2.precio)) FROM venta_partidas vp2 LEFT JOIN productos p2 ON p2.id = vp2.producto_id WHERE vp2.venta_id = v.id)";
    $parte_app = "COALESCE(vp.cantidad * " . SQL_PRECIO_VP . " / NULLIF($imp_venta, 0), 0)";
    $imp_orden = "(SELECT SUM(op2.cantidad * op2.precio_unitario) FROM ml_ordenes_partidas op2 WHERE op2.cuenta_ml_id = o.cuenta_ml_id AND op2.order_id = o.order_id)";
    // El envío de ML solo lo tiene la venta de la app (modo real): se reparte entre las órdenes que la forman.
    $imp_venta_ml = "(SELECT SUM(op3.cantidad * op3.precio_unitario) FROM ml_ordenes o3 JOIN ml_ordenes_partidas op3 ON op3.cuenta_ml_id = o3.cuenta_ml_id AND op3.order_id = o3.order_id
                       WHERE o3.venta_id = o.venta_id AND o3.estado <> 'cancelled')";
    $partes = ["SELECT CONCAT('v', v.id) venta_key, v.fecha_venta fecha, HOUR(v.creado) hora, v.canal_id, v.cuenta_ml_id, v.vendedor_id, v.es_full,
                       vp.producto_id, vp.cantidad, " . SQL_PRECIO_VP . " precio, " . SQL_COSTO_VP . " costo, 'app' origen,
                       COALESCE(v.comision_ml, 0) * $parte_app comision, COALESCE(v.costo_envio_ml, 0) * $parte_app envio
                  FROM ventas v JOIN venta_partidas vp ON vp.venta_id = v.id LEFT JOIN productos p ON p.id = vp.producto_id
                 WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ?
                   AND NOT EXISTS (SELECT 1 FROM ml_ordenes mo WHERE mo.venta_id = v.id)"];
    $par = [$ini, $fin];
    if (ml_entra_en_filtros($f)) {
        $partes[] = "SELECT CONCAT('m', o.cuenta_ml_id, '-', o.order_id), DATE(o.fecha_venta), HOUR(o.fecha_venta), " . SQL_CANAL_ML . ", o.cuenta_ml_id, NULL, o.es_full,
                            op.producto_id, op.cantidad, op.precio_unitario, p.costo, 'ml',
                            o.comision * COALESCE(op.cantidad * op.precio_unitario / NULLIF($imp_orden, 0), 0),
                            CASE WHEN o.venta_id IS NULL THEN 0 ELSE COALESCE((SELECT vv.costo_envio_ml FROM ventas vv WHERE vv.id = o.venta_id), 0)
                                 * COALESCE(op.cantidad * op.precio_unitario / NULLIF($imp_venta_ml, 0), 0) END
                       FROM ml_ordenes o JOIN ml_ordenes_partidas op ON op.cuenta_ml_id = o.cuenta_ml_id AND op.order_id = o.order_id
                       LEFT JOIN productos p ON p.id = op.producto_id
                      WHERE o.estado <> 'cancelled' AND o.fecha_venta >= ? AND o.fecha_venta < ?";
        array_push($par, $ini, $fin);
    }
    $w = [];
    if ($f['canal']) { $w[] = 'r.canal_id = ?'; $par[] = $f['canal']; }
    if ($f['cuenta']) { $w[] = 'r.cuenta_ml_id = ?'; $par[] = $f['cuenta']; }
    if ($f['vendedor']) { $w[] = 'r.vendedor_id = ?'; $par[] = $f['vendedor']; }
    return ['(SELECT * FROM (' . implode(' UNION ALL ', $partes) . ') r' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ') r', $par];
}

/** Utilidad de un renglón de la tabla derivada r (solo con precio y costo). */
const SQL_UTILIDAD_R = 'CASE WHEN r.precio IS NOT NULL AND r.costo IS NOT NULL THEN r.cantidad * (r.precio - r.costo) END';
/** ¿El renglón entra en la utilidad neta? Con producto, precio y costo mayor a 0. */
const SQL_ENTRA_NETA_R = 'r.producto_id IS NOT NULL AND r.precio IS NOT NULL AND r.costo > 0';

/** Etiqueta de la fuente de ML para la pantalla: si entra, desde cuándo hay historial y si el vendedor la dejó fuera. */
function fuente_ml_reporte(array $f): array
{
    $w = $f['cuenta'] ? ' AND id = ' . (int)$f['cuenta'] : '';
    $hay = (bool)valor('SELECT 1 FROM ml_ordenes' . ($f['cuenta'] ? ' WHERE cuenta_ml_id = ' . (int)$f['cuenta'] : '') . ' LIMIT 1');   // solo lectura
    return [
        'hay' => $hay,
        'entra' => ml_entra_en_filtros($f),
        'por_vendedor' => (bool)$f['vendedor'],
        'desde' => valor("SELECT MIN(historial_desde) FROM cuentas_ml WHERE historial_desde IS NOT NULL$w"),
    ];
}

/** Las cifras de arriba de un periodo [ini, fin). */
function cifras_reporte(string $ini, string $fin, array $f): array
{
    [$r_sql, $par] = sql_renglones_vendidos($ini, $fin, $f);
    $v = fila("SELECT COUNT(DISTINCT r.venta_key) ventas, COALESCE(SUM(r.cantidad), 0) piezas,
                      COALESCE(SUM(r.cantidad * r.precio), 0) dinero,
                      COALESCE(SUM(" . SQL_UTILIDAD_R . "), 0) utilidad,
                      COALESCE(SUM(CASE WHEN r.precio IS NOT NULL AND r.costo IS NOT NULL THEN r.cantidad * r.precio END), 0) dinero_con_costo,
                      COALESCE(SUM(CASE WHEN r.precio IS NULL THEN r.cantidad END), 0) sin_precio,
                      COALESCE(SUM(CASE WHEN r.precio IS NOT NULL AND r.costo IS NULL AND NOT (r.origen = 'ml' AND r.producto_id IS NULL) THEN r.cantidad END), 0) sin_costo,
                      COALESCE(SUM(CASE WHEN r.origen = 'ml' AND r.producto_id IS NULL THEN r.cantidad END), 0) sin_ligar,
                      COALESCE(SUM(CASE WHEN r.origen = 'ml' THEN r.cantidad END), 0) piezas_ml,
                      COUNT(CASE WHEN " . SQL_ENTRA_NETA_R . " THEN 1 END) renglones_neta,
                      COALESCE(SUM(CASE WHEN " . SQL_ENTRA_NETA_R . " THEN r.cantidad * (r.precio - r.costo) - r.comision - r.envio END), 0) neta,
                      COALESCE(SUM(CASE WHEN " . SQL_ENTRA_NETA_R . " THEN r.cantidad * r.precio END), 0) dinero_neta
                 FROM $r_sql", $par);
    $m = fila("SELECT COALESCE(SUM(CASE WHEN tipo = 'entrada' THEN cantidad END), 0) entraron,
                      COALESCE(SUM(CASE WHEN tipo = 'devolucion' AND por_cancelacion = 0 THEN cantidad END), 0) devoluciones,
                      COALESCE(SUM(CASE WHEN tipo = 'danado' THEN -cantidad END), 0) danados
                 FROM movimientos WHERE tipo IN ('entrada','devolucion','danado') AND creado >= ? AND creado < ?", [$ini, $fin]);
    $dinero_con_costo = (float)$v['dinero_con_costo'];
    // Lo que se llevó Mercado Libre: la comisión sale de sus órdenes (014) y, de las ventas de la app que no son
    // de una orden de ML, de la venta (010). El costo del envío solo lo tiene la venta (modo real): se toma de
    // todas, una vez por venta.
    [$w, $par_v] = sql_filtro_ventas($f);
    $app = fila("SELECT COALESCE(SUM(CASE WHEN mo.venta_id IS NULL THEN v.comision_ml END), 0) comision, COALESCE(SUM(v.costo_envio_ml), 0) envio,
                        COUNT(CASE WHEN mo.venta_id IS NULL AND v.cuenta_ml_id IS NOT NULL AND v.comision_ml IS NULL THEN 1 END) sin_dato
                   FROM ventas v LEFT JOIN (SELECT DISTINCT venta_id FROM ml_ordenes WHERE venta_id IS NOT NULL) mo ON mo.venta_id = v.id
                  WHERE v.estado <> 'cancelada' AND v.fecha_venta >= ? AND v.fecha_venta < ? $w", array_merge([$ini, $fin], $par_v));
    $com_ml = 0.0;
    if (ml_entra_en_filtros($f)) {
        $com_ml = (float)valor("SELECT COALESCE(SUM(o.comision), 0) FROM ml_ordenes o WHERE o.estado <> 'cancelled' AND o.fecha_venta >= ? AND o.fecha_venta < ?"
            . ($f['cuenta'] ? ' AND o.cuenta_ml_id = ?' : ''), array_merge([$ini, $fin], $f['cuenta'] ? [$f['cuenta']] : []));
    }
    $comision = (float)$app['comision'] + $com_ml;
    // Utilidad neta: solo de los renglones que entran en la utilidad (con producto y costo), cada uno con su
    // parte de la comisión y del envío. Sin ninguno con costo: null ("—"), nunca un negativo por la comisión.
    // Las tarjetas de comisión y envío siguen mostrando el total del periodo.
    $neta = (int)$v['renglones_neta'] > 0 ? (float)$v['neta'] : null;
    return [
        'comision_ml' => $comision, 'envio_ml' => (float)$app['envio'], 'utilidad_neta' => $neta,
        'margen_neto' => $neta !== null && (float)$v['dinero_neta'] > 0 ? $neta * 100 / (float)$v['dinero_neta'] : null, 'ml_sin_dato' => (int)$app['sin_dato'],
        'ventas' => (int)$v['ventas'], 'piezas' => (int)$v['piezas'],
        'dinero' => (float)$v['dinero'], 'utilidad' => (float)$v['utilidad'],
        // Margen sobre lo que sí tiene costo (si no, las piezas sin costo lo inflarían).
        'margen' => $dinero_con_costo > 0 ? (float)$v['utilidad'] * 100 / $dinero_con_costo : null,
        'sin_precio' => (int)$v['sin_precio'], 'sin_costo' => (int)$v['sin_costo'],
        'sin_ligar' => (int)$v['sin_ligar'], 'piezas_ml' => (int)$v['piezas_ml'],
        'entraron' => (int)$m['entraron'], 'devoluciones' => (int)$m['devoluciones'], 'danados' => (int)$m['danados'],
    ];
}

/**
 * Comparación corta contra el periodo anterior: "+12% vs nov", "−3 pts vs nov" (margen), "sin datos en nov".
 * $modo: 'pct' (cambio porcentual) o 'pts' (diferencia en puntos, para el margen).
 */
function comparar_reporte(?float $act, ?float $ant, string $corto, string $modo = 'pct', bool $menos_es_mejor = false): array
{
    if ($act === null || $ant === null) return ['texto' => "sin datos en $corto", 'tono' => ''];
    if ($modo === 'pts') {
        $d = round($act - $ant, 1);
        if (abs($d) < 0.05) return ['texto' => "igual que $corto", 'tono' => ''];
        $bueno = (($d > 0) xor $menos_es_mejor);
        return ['texto' => ($d > 0 ? '+' : '−') . number_format(abs($d), 1) . " pts vs $corto", 'tono' => $bueno ? 'sube' : 'baja'];
    }
    if (abs($ant) < 0.005) return ['texto' => abs($act) < 0.005 ? "igual que $corto" : "sin datos en $corto", 'tono' => ''];
    $pct = (int)round(($act - $ant) * 100 / abs($ant));
    if ($pct === 0) return ['texto' => "igual que $corto", 'tono' => ''];
    $bueno = (($pct > 0) xor $menos_es_mejor);
    return ['texto' => ($pct > 0 ? '▲ +' : '▼ −') . abs($pct) . "% vs $corto", 'tono' => $bueno ? 'sube' : 'baja'];
}

/** Nombre corto del periodo anterior para las comparaciones: "nov", "ayer", "sem. ant.", "2025". */
function corto_anterior(array $r): string
{
    $ant = new DateTimeImmutable($r['ant_inicio']);
    switch ($r['periodo']) {
        case 'dia': return $r['ant_inicio'] === date('Y-m-d', strtotime('-1 day')) ? 'ayer' : (int)$ant->format('j') . ' ' . MESES_CORTOS[(int)$ant->format('n') - 1];
        case 'semana': return 'sem. anterior';
        case 'anio': return $ant->format('Y');
        default: return MESES_CORTOS[(int)$ant->format('n') - 1];
    }
}

/**
 * Serie "Movimiento: piezas por día" (por hora en Hoy, por mes en Año).
 * Vendidas respeta los filtros; Entraron es de toda la bodega.
 */
function serie_reporte(array $r, array $f): array
{
    $puntos = [];
    if ($r['periodo'] === 'dia') {
        for ($h = 0; $h < 24; $h++) $puntos[$h] = ['etiqueta' => sprintf('%02d:00', $h), 'vendidas' => 0, 'entraron' => 0];
        $kv = 'r.hora'; $km = 'HOUR(creado)';
    } elseif ($r['periodo'] === 'anio') {
        for ($m = 1; $m <= 12; $m++) $puntos[$m] = ['etiqueta' => MESES_CORTOS[$m - 1], 'vendidas' => 0, 'entraron' => 0];
        $kv = 'MONTH(r.fecha)'; $km = 'MONTH(creado)';
    } else {
        foreach ($r['dias'] as $d) $puntos[$d] = ['etiqueta' => (int)substr($d, 8, 2) . ' ' . MESES_CORTOS[(int)substr($d, 5, 2) - 1], 'vendidas' => 0, 'entraron' => 0];
        $kv = 'r.fecha'; $km = 'DATE(creado)';
    }
    [$r_sql, $par] = sql_renglones_vendidos($r['inicio'], $r['fin'], $f);
    foreach (filas("SELECT $kv k, SUM(r.cantidad) n FROM $r_sql GROUP BY k", $par) as $x) {
        $k = is_numeric($x['k']) ? (int)$x['k'] : $x['k'];
        if (isset($puntos[$k])) $puntos[$k]['vendidas'] = (int)$x['n'];
    }
    foreach (filas("SELECT $km k, SUM(cantidad) n FROM movimientos WHERE tipo = 'entrada' AND creado >= ? AND creado < ? GROUP BY k",
        [$r['inicio'], $r['fin']]) as $x) {
        $k = is_numeric($x['k']) ? (int)$x['k'] : $x['k'];
        if (isset($puntos[$k])) $puntos[$k]['entraron'] = (int)$x['n'];
    }
    return array_values($puntos);
}

/** Ventas por canal: piezas, dinero y % de las piezas. */
function canales_reporte(string $ini, string $fin, array $f): array
{
    [$r_sql, $par] = sql_renglones_vendidos($ini, $fin, $f);
    $rows = filas("SELECT c.id, c.nombre, COUNT(DISTINCT r.venta_key) ventas, COALESCE(SUM(r.cantidad), 0) piezas,
                          COALESCE(SUM(r.cantidad * r.precio), 0) dinero
                     FROM $r_sql JOIN canales_venta c ON c.id = r.canal_id
                    GROUP BY c.id, c.nombre ORDER BY dinero DESC, piezas DESC", $par);
    return con_porcentaje($rows, 'dinero', 'piezas');
}

/** Ranking de las cuentas de Mercado Libre (todas; la pantalla enseña 5 y "ver las 11"). */
function cuentas_ml_reporte(string $ini, string $fin, array $f): array
{
    [$r_sql, $par] = sql_renglones_vendidos($ini, $fin, $f);
    $rows = filas("SELECT cm.id, cm.alias, COUNT(DISTINCT r.venta_key) ventas, COALESCE(SUM(r.cantidad), 0) piezas,
                          COALESCE(SUM(r.cantidad * r.precio), 0) dinero,
                          COALESCE(SUM(CASE WHEN r.es_full = 1 THEN r.cantidad END), 0) piezas_full
                     FROM $r_sql JOIN cuentas_ml cm ON cm.id = r.cuenta_ml_id
                    GROUP BY cm.id, cm.alias ORDER BY dinero DESC, piezas DESC", $par);
    return con_porcentaje($rows, 'dinero', 'piezas');
}

/** Agrega 'pct' (participación) a cada renglón según $clave; si todo es 0, usa $respaldo. */
function con_porcentaje(array $rows, string $clave, string $respaldo): array
{
    $total = array_sum(array_map(fn($x) => (float)$x[$clave], $rows));
    if ($total <= 0) { $clave = $respaldo; $total = array_sum(array_map(fn($x) => (float)$x[$clave], $rows)); }
    foreach ($rows as &$x) $x['pct'] = $total > 0 ? (float)$x[$clave] * 100 / $total : 0.0;
    unset($x);
    return $rows;
}

/** Top de productos más vendidos con su stock y su utilidad. $cuenta_ml: solo esa cuenta (0 = todas). */
function top_reporte(string $ini, string $fin, array $f, int $limite = 5, int $cuenta_ml = 0): array
{
    if ($cuenta_ml) $f['cuenta'] = $cuenta_ml;
    [$r_sql, $par] = sql_renglones_vendidos($ini, $fin, $f);
    return filas("SELECT p.id, p.nombre, p.sku, p.stock, SUM(r.cantidad) piezas,
                         COALESCE(SUM(r.cantidad * r.precio), 0) dinero,
                         SUM(" . SQL_UTILIDAD_R . ") utilidad
                    FROM $r_sql JOIN productos p ON p.id = r.producto_id
                   GROUP BY p.id, p.nombre, p.sku, p.stock ORDER BY piezas DESC, dinero DESC LIMIT " . max(1, min(100, $limite)), $par);
}

/** Devoluciones de clientes por motivo (las que regresaron dañadas llevan el motivo del dañado). */
function devoluciones_por_motivo(string $ini, string $fin): array
{
    $rows = filas("SELECT COALESCE(NULLIF(TRIM(SUBSTRING_INDEX(dn.motivo, ':', 1)), ''), 'BUENO: VOLVIÓ AL STOCK') motivo, SUM(m.cantidad) piezas
                     FROM movimientos m
                     LEFT JOIN movimientos dn ON dn.origen_id = m.id AND dn.tipo = 'danado'
                    WHERE m.tipo = 'devolucion' AND m.por_cancelacion = 0 AND m.revierte_id IS NULL AND m.creado >= ? AND m.creado < ?
                    GROUP BY motivo ORDER BY piezas DESC", [$ini, $fin]);
    return con_porcentaje($rows, 'piezas', 'piezas');
}

/** Envíos a Full del periodo: enviados, en camino (aún sin recibir completo) y con diferencias. */
function full_reporte(string $ini, string $fin): array
{
    $r = fila("SELECT COUNT(*) enviados,
                      COALESCE(SUM(estado IN ('enviado','recibido_parcial')), 0) en_camino,
                      COALESCE(SUM(estado = 'con_diferencias'), 0) diferencias
                 FROM envios_full WHERE enviado IS NOT NULL AND enviado >= ? AND enviado < ?", [$ini, $fin]);
    return array_map('intval', $r ?: ['enviados' => 0, 'en_camino' => 0, 'diferencias' => 0]);
}

/** Productos con stock que no se han vendido en $dias días: cuántos y cuánto dinero hay parado (a costo). */
const SQL_SIN_MOVIMIENTO = "p.activo = 1 AND p.es_kit = 0 AND p.stock > 0
    AND NOT EXISTS (SELECT 1 FROM movimientos m WHERE m.producto_id = p.id AND m.tipo IN ('salida','envio_full') AND m.creado >= NOW() - INTERVAL ? DAY)";

function sin_movimiento_reporte(int $dias = 60): array
{
    $r = fila('SELECT COUNT(*) productos, COALESCE(SUM(p.stock), 0) piezas, COALESCE(SUM(p.stock * p.costo), 0) valor,
                      COALESCE(SUM(p.costo IS NULL), 0) sin_costo
                 FROM productos p WHERE ' . SQL_SIN_MOVIMIENTO, [$dias]);
    return ['productos' => (int)$r['productos'], 'piezas' => (int)$r['piezas'], 'valor' => (float)$r['valor'], 'sin_costo' => (int)$r['sin_costo'], 'dias' => $dias];
}

function lista_sin_movimiento(int $dias = 60): array
{
    return filas('SELECT p.id, p.nombre, p.sku, p.stock, p.costo, p.precio, p.stock * p.costo valor,
                         (SELECT MAX(m.creado) FROM movimientos m WHERE m.producto_id = p.id AND m.tipo = \'salida\') ultima_venta
                    FROM productos p WHERE ' . SQL_SIN_MOVIMIENTO . ' ORDER BY valor DESC, p.stock DESC LIMIT 1000', [$dias]);
}

/** Opciones de los filtros de arriba. */
function opciones_filtros_reporte(): array
{
    return [
        'canales' => array_column(filas('SELECT id, nombre FROM canales_venta WHERE activo = 1 ORDER BY orden, nombre'), 'nombre', 'id'),
        'cuentas' => array_column(filas('SELECT id, alias FROM cuentas_ml WHERE activo = 1 ORDER BY alias'), 'alias', 'id'),
        'vendedores' => array_column(filas('SELECT id, nombre FROM trabajadores WHERE activo = 1 ORDER BY nombre'), 'nombre', 'id'),
    ];
}
