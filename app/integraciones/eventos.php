<?php
declare(strict_types=1);

/* ---------- Bandeja de entrada (eventos_entrantes) ----------
   Todo lo que llega de afuera (notificaciones de ML, webhooks de Woo, órdenes que encuentra la
   reconciliación) se guarda tal cual y se responde de inmediato. procesar_eventos() lo toma después,
   con reintentos: 1 min, 5 min, 15 min, 1 h y 6 h; al sexto fallo queda en 'error' con botón Reintentar.
   La lógica de cada tema vive en su conector: se registra con registrar_procesador(). */

const ESPERAS_EVENTO_MIN = [1, 5, 15, 60, 360];

/**
 * Temas donde varios avisos del mismo recurso dicen lo mismo ("esta publicación cambió"): al procesar uno se
 * relee el recurso completo, así que los pendientes que llegaron antes ya quedan cubiertos. Nunca para órdenes,
 * envíos ni reclamos: cada aviso de esos puede traer un cambio de estado que importa.
 */
const TEMAS_QUE_SE_JUNTAN = ['items', 'user_products', 'user-products', 'user_products_families', 'user-products-families'];

/** Error que no se arregla reintentando: el evento pasa directo a 'error' (con su botón Reintentar). */
class EventoSinReintento extends RuntimeException {}
const MAX_INTENTOS_EVENTO = 6;
const HORAS_SIN_PROCESADOR = 24;                    // un tema sin procesador se descarta después de esto
const ERROR_SIN_PROCESADOR = 'Tema sin procesador: ';

/**
 * Guarda un evento. $clave_extra distingue envíos distintos del mismo recurso (fecha de envío de ML,
 * X-WC-Webhook-Delivery-ID de Woo). Regresa el id, o null si ya existía (no se duplica).
 */
function guardar_evento(string $origen, ?int $cuenta_ml_id, ?int $tienda_woo_id, string $tema, string $recurso, string $cuerpo, string $clave_extra = ''): ?int
{
    $clave = hash('sha256', implode('|', [$origen, (int)$cuenta_ml_id, (int)$tienda_woo_id, $tema, $recurso, $clave_extra]));
    $st = q('INSERT IGNORE INTO eventos_entrantes (origen, cuenta_ml_id, tienda_woo_id, tema, recurso, clave_unica, cuerpo) VALUES (?,?,?,?,?,?,?)',
        [$origen, $cuenta_ml_id, $tienda_woo_id, mb_substr($tema, 0, 40), mb_substr($recurso, 0, 120), $clave, $cuerpo]);
    return $st->rowCount() ? (int)db()->lastInsertId() : null;
}

/* ---------- Receptor de avisos de Mercado Libre (integraciones/ml_notificaciones.php) ----------
   El punto es público: cualquiera puede mandarle un POST. Por eso, antes de guardar nada:
   - el application_id tiene que ser el de nuestra app (ml_client_id); si no, 200 sin guardar (ML no reintenta)
     y se suma a un contador (ajustes_app.ml_avisos_app_ajena), no un renglón por aviso;
   - solo se aceptan temas con procesador; los demás se cuentan en ajustes_app.ml_temas_desconocidos (JSON tema → n);
   - más de ML_AVISOS_POR_MINUTO_IP avisos por minuto desde la misma IP → 429 (tabla ml_avisos_ip, 018);
   - del cuerpo se guardan solo los campos de ML_CAMPOS_AVISO;
   - si ya hay un pendiente de la misma cuenta, tema y recurso, no se guarda otro: al procesarse relee el recurso. */

const ML_AVISOS_POR_MINUTO_IP = 120;
const ML_CAMPOS_AVISO = ['topic', 'resource', 'user_id', 'application_id', 'sent', 'attempts'];

/** Atiende un aviso de ML. Regresa [código HTTP, id del evento guardado o null]. */
function ml_recibir_aviso(string $crudo, string $ip): array
{
    if (!ml_aviso_ip_permitido($ip)) return [429, null];
    $n = json_decode($crudo, true);
    if (!is_array($n) || empty($n['user_id']) || empty($n['topic']) || empty($n['resource']) || !is_scalar($n['topic']) || !is_scalar($n['resource'])) return [200, null];
    $app = ml_client_id();
    if ($app === '' || !is_scalar($n['application_id'] ?? null) || (string)$n['application_id'] !== $app) {
        sumar_ajuste('ml_avisos_app_ajena');
        return [200, null];
    }
    $tema = mb_substr((string)$n['topic'], 0, 40);
    if (!procesador_de('ml', $tema)) {
        ml_contar_tema_desconocido($tema);
        return [200, null];
    }
    $cuenta = fila('SELECT id FROM cuentas_ml WHERE ml_user_id = ?', [(string)$n['user_id']]);
    if (!$cuenta) return [200, null];
    $cuenta_id = (int)$cuenta['id'];
    $recurso = mb_substr((string)$n['resource'], 0, 120);
    $id = null;
    if (!valor("SELECT 1 FROM eventos_entrantes WHERE estado = 'pendiente' AND tema = ? AND origen = 'ml' AND cuenta_ml_id = ? AND recurso = ? LIMIT 1", [$tema, $cuenta_id, $recurso])) {
        $cuerpo = json_encode(array_intersect_key($n, array_flip(ML_CAMPOS_AVISO)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // La misma orden puede notificarse varias veces con cambios reales: "sent" distingue cada aviso;
        // si ML reintenta el MISMO aviso, sent es igual y no se duplica.
        $id = guardar_evento('ml', $cuenta_id, null, $tema, $recurso, (string)$cuerpo, is_scalar($n['sent'] ?? null) ? (string)$n['sent'] : '');
    }
    q('UPDATE cuentas_ml SET ultima_notificacion = NOW() WHERE id = ?', [$cuenta_id]);
    return [200, $id];
}

/** Cuenta un aviso de esta IP en el minuto en curso. false si ya pasó del límite. Sin la tabla (018), deja pasar. */
function ml_aviso_ip_permitido(string $ip): bool
{
    try {
        q('INSERT INTO ml_avisos_ip (minuto, ip, n) VALUES (?, ?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE n = LAST_INSERT_ID(n + 1)',
            [intdiv(time(), 60), mb_substr($ip, 0, 45)]);
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '42S02') throw $ex;
        return true;
    }
    return (int)valor('SELECT LAST_INSERT_ID()') <= ML_AVISOS_POR_MINUTO_IP;
}

/** Borra el conteo por IP de más de 1 hora (cron/purgar_logs.php). */
function purgar_avisos_ip(): int
{
    try {
        return q('DELETE FROM ml_avisos_ip WHERE minuto < ?', [intdiv(time(), 60) - 60])->rowCount();
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '42S02') throw $ex;
        return 0;
    }
}

/**
 * Borra de eventos_entrantes lo que quedó hecho o ignorado hace más de retencion_eventos_dias (14 de fábrica),
 * por lotes de 5,000 y hasta $segundos. Nunca toca pendientes, en proceso ni con error. Regresa cuántos borró.
 */
function purgar_eventos_viejos(float $segundos = 30.0): int
{
    $dias = max(1, (int)ajuste_app('retencion_eventos_dias', 14));
    $limite = microtime(true) + $segundos;
    $n = 0;
    do {
        $borrados = q("DELETE FROM eventos_entrantes WHERE estado IN ('hecho','ignorado') AND procesado < NOW() - INTERVAL ? DAY LIMIT 5000", [$dias])->rowCount();
        $n += $borrados;
    } while ($borrados > 0 && microtime(true) < $limite);
    return $n;
}

/** Suma 1 a un contador de ajustes_app (lo crea en 1). */
function sumar_ajuste(string $clave): void
{
    q("INSERT INTO ajustes_app (clave, valor) VALUES (?, '1') ON DUPLICATE KEY UPDATE valor = CAST(valor AS UNSIGNED) + 1", [$clave]);
    unset($GLOBALS['__cache_ajustes'][$clave]);
}

/** Suma un aviso de un tema sin procesador al JSON ml_temas_desconocidos (cabe en 255: se quedan los más frecuentes). */
function ml_contar_tema_desconocido(string $tema): void
{
    $m = temas_desconocidos_ml();
    $m[$tema] = ($m[$tema] ?? 0) + 1;
    arsort($m);
    $json = fn($x) => json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    while (strlen($json($m)) > 255 && count($m) > 1) array_pop($m);
    guardar_ajuste('ml_temas_desconocidos', strlen($json($m)) <= 255 ? $json($m) : '{}');
}

/** [tema => avisos] de los temas que ML mandó y no tienen procesador. */
function temas_desconocidos_ml(): array
{
    $m = json_decode(ajuste_app_fresco('ml_temas_desconocidos') ?: '{}', true);
    return is_array($m) ? array_map('intval', $m) : [];
}

/**
 * Registra quién procesa un tema: $fn(array $evento) regresa 'hecho' o 'ignorado', o lanza una
 * excepción para reintentar. $origen 'ml' | 'woo'; $tema exacto o '*' para todos los de ese origen.
 */
function registrar_procesador(string $origen, string $tema, callable $fn): void
{
    $GLOBALS['__procesadores'][$origen][$tema] = $fn;
}

function procesador_de(string $origen, string $tema): ?callable
{
    $p = $GLOBALS['__procesadores'][$origen] ?? [];
    return $p[$tema] ?? $p['*'] ?? null;
}

/**
 * Procesa hasta $max eventos que ya tocan, uno por uno, hasta $segundos de tiempo.
 * Los que no tienen procesador se quedan pendientes sin contar intento durante 24 horas (por si llega
 * un despliegue con el procesador nuevo); después se marcan ignorados con "Tema sin procesador: <tema>",
 * para que un tema que ML manda con otro nombre no se junte sin fin. Integraciones → Resumen los lista.
 * Regresa ['hechos', 'ignorados', 'errores', 'sin_procesador'].
 */
function procesar_eventos(int $max = 50, float $segundos = 40.0): array
{
    $r = ['hechos' => 0, 'ignorados' => 0, 'errores' => 0, 'sin_procesador' => 0, 'duplicados' => 0];
    $limite = microtime(true) + $segundos;
    // Un evento que se quedó "procesando" más de 10 minutos (el proceso murió) vuelve a la fila.
    q("UPDATE eventos_entrantes SET estado = 'pendiente' WHERE estado = 'procesando' AND siguiente_intento < NOW() - INTERVAL 10 MINUTE");
    $vistos = [];
    while (count($vistos) < $max && microtime(true) < $limite) {
        $e = tomar_evento(array_keys($vistos));
        if (!$e) break;
        $vistos[(int)$e['id']] = true;
        $fn = procesador_de($e['origen'], $e['tema']);
        if (!$fn) {
            if (strtotime((string)$e['recibido']) < time() - HORAS_SIN_PROCESADOR * 3600) {
                q("UPDATE eventos_entrantes SET estado = 'ignorado', procesado = NOW(), error = ? WHERE id = ?",
                    [mb_substr(ERROR_SIN_PROCESADOR . $e['tema'], 0, 500), $e['id']]);
                $r['ignorados']++;
                continue;
            }
            q("UPDATE eventos_entrantes SET estado = 'pendiente', intentos = GREATEST(0, intentos - 1), siguiente_intento = NOW() + INTERVAL 5 MINUTE,
                                                  error = 'Todavía no hay procesador para este tema' WHERE id = ?", [$e['id']]);
            $r['sin_procesador']++;
            continue;
        }
        try {
            $inicio = (string)valor('SELECT NOW()');   // hora de la base: la misma con la que se guardó recibido
            $res = $fn($e);
            $estado = $res === 'ignorado' ? 'ignorado' : 'hecho';
            q('UPDATE eventos_entrantes SET estado = ?, procesado = NOW(), error = NULL WHERE id = ?', [$estado, $e['id']]);
            $r[$estado === 'hecho' ? 'hechos' : 'ignorados']++;
            if (in_array($e['tema'], TEMAS_QUE_SE_JUNTAN, true)) $r['duplicados'] += juntar_repetidos($e, $inicio);   // terminó bien (hecho o ignorado)
        } catch (Throwable $ex) {
            if (db()->inTransaction()) db()->rollBack();
            if ($ex instanceof EventoSinReintento) $e['intentos'] = MAX_INTENTOS_EVENTO;   // directo a 'error'
            fallo_evento($e, $ex instanceof PDOException ? 'Error de base de datos' : $ex->getMessage());
            if ($ex instanceof PDOException) error_log('Evento #' . $e['id'] . ': ' . $ex->getMessage());
            $r['errores']++;
        }
    }
    return $r;
}

/**
 * Para Integraciones → Resumen: los temas con más pendientes y, de lo urgente (prioridad 0 y 1), cuántos
 * esperan y hace cuántos segundos llegó el más viejo. Nada debe esperar en silencio.
 */
function resumen_cola_eventos(): array
{
    $temas = filas("SELECT origen, tema, COUNT(*) n FROM eventos_entrantes WHERE estado = 'pendiente' GROUP BY origen, tema ORDER BY n DESC LIMIT 5");
    $urgente = [0 => ['n' => 0, 'segundos' => null], 1 => ['n' => 0, 'segundos' => null]];
    foreach ([0, 1] as $p) {
        $x = fila("SELECT COUNT(*) n, TIMESTAMPDIFF(SECOND, MIN(recibido), NOW()) segundos FROM eventos_entrantes
                    WHERE estado IN ('pendiente','procesando') AND " . PRIORIDAD_EVENTOS[$p]);
        $urgente[$p] = ['n' => (int)$x['n'], 'segundos' => $x['segundos'] === null ? null : (int)$x['segundos']];
    }
    return ['temas' => $temas, 'urgente' => $urgente];
}

/** "hace 40 s", "hace 12 min", "hace 3 h". */
function hace_segundos(int $s): string
{
    if ($s < 90) return "hace $s s";
    if ($s < 5400) return 'hace ' . (int)round($s / 60) . ' min';
    return 'hace ' . (int)round($s / 3600) . ' h';
}

/** Minutos que puede esperar una orden o un envío antes de que el Resumen lo marque en rojo. */
const MINUTOS_ALERTA_COLA = 10;

/**
 * Ya se procesó $e: los otros pendientes del mismo recurso (mismo origen, cuenta, tema y recurso) que llegaron
 * antes de empezar quedan ignorados con "Duplicado: ya se procesó el evento #ID". Los que llegan después se
 * procesan normal (pueden traer un cambio nuevo). Regresa cuántos se juntaron.
 */
function juntar_repetidos(array $e, string $inicio): int
{
    return q("UPDATE eventos_entrantes SET estado = 'ignorado', procesado = NOW(), error = ?
               WHERE estado = 'pendiente' AND id <> ? AND origen = ? AND cuenta_ml_id <=> ? AND tienda_woo_id <=> ? AND tema = ? AND recurso = ? AND recibido <= ?",
        ['Duplicado: ya se procesó el evento #' . (int)$e['id'], (int)$e['id'], $e['origen'], $e['cuenta_ml_id'], $e['tienda_woo_id'], $e['tema'], $e['recurso'], $inicio])->rowCount();
}

/**
 * Prioridad de cada tema en la cola (0 primero). Órdenes y envíos (y pedidos de la página) antes que todo:
 * en modo real apartan stock y sacan guías del día. Luego reclamos y preguntas. Las importaciones (páginas
 * largas) al final, para que una ráfaga de avisos de publicaciones o una importación no frene a Pedidos.
 * Cada grupo es una condición sobre (origen, tema); el orden de la lista es la prioridad.
 */
const PRIORIDAD_EVENTOS = [
    0 => "((origen = 'ml' AND tema IN ('orders_v2','shipments')) OR (origen = 'woo' AND tema LIKE 'order.%'))",
    1 => "(origen = 'ml' AND tema IN ('post_purchase','claims','claims_actions','questions'))",
    2 => "tema NOT IN ('importar_publicaciones','importar_ordenes','importar_productos')",
    3 => '1',
];
/** La misma prioridad como expresión SQL (para el desglose de Integraciones). */
const SQL_PRIORIDAD_EVENTO = "CASE WHEN " . PRIORIDAD_EVENTOS[0] . " THEN 0 WHEN " . PRIORIDAD_EVENTOS[1] . " THEN 1 WHEN " . PRIORIDAD_EVENTOS[2] . " THEN 2 ELSE 3 END";

/**
 * Toma el siguiente evento pendiente (por prioridad, luego como llegó) y lo marca 'procesando' sin que otro
 * proceso lo tome.
 * - Una consulta por grupo de prioridad: un ORDER BY con CASE recorría toda la tabla (medido: 2 ms con 4,000
 *   pendientes, y crece con el historial). Los grupos 0 y 1 (por tema) usan el índice estado_tema_intento
 *   (migración 015) y el resto estado_intento. Sin FORCE INDEX: si el código llega antes que la 015, sigue
 *   funcionando (solo más lento).
 * - Elegir sin candado y bloquear solo esa fila por id: con miles de pendientes nunca se bloquea toda la cola
 *   (los avisos que van llegando se siguen guardando). Si otro proceso la tomó en medio, se elige otra.
 */
function tomar_evento(array $excluir): ?array
{
    $pdo = db();
    $no = $excluir ? ' AND id NOT IN (' . implode(',', array_map('intval', $excluir)) . ')' : '';
    for ($intento = 0; $intento < 5; $intento++) {
        $id = null;
        foreach (PRIORIDAD_EVENTOS as $cond) {
            $id = valor("SELECT id FROM eventos_entrantes
                          WHERE estado = 'pendiente' AND siguiente_intento <= NOW() AND $cond$no
                          ORDER BY siguiente_intento, id LIMIT 1");
            if ($id) break;
        }
        if (!$id) return null;
        $pdo->beginTransaction();
        try {
            $e = fila("SELECT * FROM eventos_entrantes WHERE id = ? AND estado = 'pendiente' FOR UPDATE", [(int)$id]);
            if ($e) q("UPDATE eventos_entrantes SET estado = 'procesando', intentos = intentos + 1, siguiente_intento = NOW() WHERE id = ?", [$e['id']]);
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        if ($e) {
            $e['intentos'] = (int)$e['intentos'] + 1;
            return $e;
        }
    }
    return null;
}

/** Programa el siguiente intento, o lo deja en 'error' al sexto. */
function fallo_evento(array $e, string $mensaje): void
{
    $n = (int)$e['intentos'];
    if ($n >= MAX_INTENTOS_EVENTO) {
        q("UPDATE eventos_entrantes SET estado = 'error', error = ? WHERE id = ?", [mb_substr($mensaje, 0, 500), $e['id']]);
        return;
    }
    $min = ESPERAS_EVENTO_MIN[min($n - 1, count(ESPERAS_EVENTO_MIN) - 1)];
    q("UPDATE eventos_entrantes SET estado = 'pendiente', error = ?, siguiente_intento = NOW() + INTERVAL ? MINUTE WHERE id = ?",
        [mb_substr($mensaje, 0, 500), $min, $e['id']]);
}

/** Botón "Reintentar" de Integraciones: vuelve a la fila con los intentos en cero. */
function reintentar_evento(int $id): bool
{
    return q("UPDATE eventos_entrantes SET estado = 'pendiente', intentos = 0, siguiente_intento = NOW() WHERE id = ? AND estado IN ('error','ignorado')", [$id])->rowCount() > 0;
}

/**
 * Lo llaman los receptores DESPUÉS de responder 200 (fastcgi_finish_request): procesa en ese momento
 * para que la venta entre en segundos. Usa el mismo candado que el cron; si el cron está corriendo,
 * no hace nada (el cron lo tomará en su vuelta).
 */
function procesar_al_recibir(): void
{
    try {
        if ((int)valor("SELECT GET_LOCK('inventario_cron_procesar_eventos', 0)") !== 1) return;
        try {
            procesar_eventos(5, 20.0);
            if (function_exists('sincronizar_stock')) sincronizar_stock((int)ajuste_app('stock_lote', 50), 15.0);
        } finally {
            valor("SELECT RELEASE_LOCK('inventario_cron_procesar_eventos')");
        }
    } catch (Throwable $ex) {
        error_log('procesar_al_recibir: ' . $ex->getMessage());
    }
}
