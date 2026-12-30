<?php
declare(strict_types=1);

/* ---------- Precio en pesos o dólares, tipo de cambio y costo de envío ----------
   Todo se captura a mano: nada se consulta en internet.
   productos.precio está SIEMPRE en pesos: lo usan las notas, los reportes y la API. Si el precio se capturó en
   dólares, queda en productos.precio_usd y los pesos salen del tipo de cambio (se recalculan al cambiarlo). */

const MONEDAS = ['MXN' => 'Pesos (MXN)', 'USD' => 'Dólares (USD)'];
const MEDIDAS = ['largo_cm' => 'Largo', 'ancho_cm' => 'Ancho', 'alto_cm' => 'Alto'];
const CAMPOS_PAQUETE = ['peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm'];
const FALTA_PAQUETE = 'Escribe el peso y las tres medidas del producto ya empacado para ver el envío.';
const DIVISOR_DEFECTO = 5000;
const DESCUENTO_ENVIO_DEFECTO = 10; // % que se le baja al precio de envío al público

/**
 * Lee un número escrito a mano ("$1,234.50", "12,5") y lo regresa con $dec decimales, como lo guarda la base.
 * Vacío = null. Lanza un error que se puede mostrar si no es número, es 0 (salvo $cero) o se pasa del máximo.
 */
function leer_decimal($txt, string $nombre, float $max, int $dec, bool $cero = false): ?string
{
    $t = preg_replace('/^\$|[\s\x{00A0}]+/u', '', trim(mb_scrub(is_scalar($txt) ? (string)$txt : '')));
    if ($t === '') return null;
    if (preg_match('/^[1-9]\d{0,2}(,\d{3})+(\.\d+)?$/D', $t)) $t = str_replace(',', '', $t);   // 1,234.50
    elseif (preg_match('/^\d+,\d{1,2}$/D', $t)) $t = str_replace(',', '.', $t);                 // 12,5
    if (!preg_match('/^(\d{1,12}(\.\d*)?|\.\d+)$/D', $t)) throw new RuntimeException("$nombre: escribe solo un número, por ejemplo 125.50.");
    $n = round((float)$t, $dec);
    if ($n <= 0 && !($cero && $n == 0)) throw new RuntimeException("$nombre: debe ser mayor que 0.");
    if ($n > $max) throw new RuntimeException("$nombre: el máximo es " . number_format($max, $max == floor($max) ? 0 : $dec) . '.');
    return number_format($n, $dec, '.', '');
}

/**
 * El precio del formulario: ['precio' => pesos, 'precio_usd' => dólares o null].
 * $actual = el producto, para no perder los dólares cuando quien guarda (la API) no manda la moneda ni cambia el precio.
 */
function leer_precio_producto(array $post, ?array $actual): array
{
    $monto = leer_decimal($post['precio'] ?? '', 'Precio', 9999999.99, 2, ($post['moneda'] ?? 'MXN') === 'MXN');   // 0 pesos vale (regalos, muestras)
    if (!isset($post['moneda'])) {
        $igual = $actual && !empty($actual['precio_usd']) && (string)$monto === (string)($actual['precio'] ?? '');
        return ['precio' => $monto, 'precio_usd' => $igual ? $actual['precio_usd'] : null];
    }
    if (!is_string($post['moneda']) || !isset(MONEDAS[$post['moneda']])) throw new RuntimeException('Moneda no válida.');
    if ($monto === null || $post['moneda'] === 'MXN') return ['precio' => $monto, 'precio_usd' => null];
    return ['precio' => pesos_de($monto), 'precio_usd' => $monto];
}

/** Dólares a pesos con el tipo de cambio de hoy, como los guarda la base. null si falta el tipo de cambio. */
function pesos_de($usd): ?string
{
    $tc = tipo_cambio();
    if ($usd === null || !$tc) return null;
    $n = round((float)$usd * $tc, 2);
    if ($n > 99999999.99) throw new RuntimeException('Con ese tipo de cambio, el precio en pesos es demasiado grande. Revisa los dos números.');
    return number_format($n, 2, '.', '');
}

/** Cambia el tipo de cambio y vuelve a calcular los pesos de todo lo que está en dólares. Regresa cuántos productos. */
function cambiar_tipo_cambio(string $v, array $quien): int
{
    $antes = ajuste_app('tipo_cambio');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $mayor = (float)valor('SELECT MAX(precio_usd) FROM productos');
        if ($mayor * (float)$v > 99999999.99) throw new RuntimeException('Con ese tipo de cambio, un precio en pesos sería demasiado grande. Revisa el número.');
        foreach (['tipo_cambio' => $v, 'tipo_cambio_fecha' => date('Y-m-d H:i:s'), 'tipo_cambio_por' => (string)$quien['nombre']] as $k => $x) guardar_ajuste($k, $x);
        q('UPDATE productos SET precio = ROUND(precio_usd * ?, 2) WHERE precio_usd IS NOT NULL', [$v]);
        $n = (int)valor('SELECT COUNT(*) FROM productos WHERE precio_usd IS NOT NULL');
        bitacora('precios', $quien['nombre'] . ' cambió el tipo de cambio ' . antes_despues($antes === null ? 'sin capturar' : sin_ceros($antes), sin_ceros($v)) . ' pesos por dólar', 'tipo_cambio');
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        olvidar_caches();
        throw $ex;
    }
    return $n;
}

/** Peso y medidas del paquete. Las tres medidas van juntas o ninguna. */
function leer_paquete(array $datos): array
{
    foreach (['peso_kg', ...array_keys(MEDIDAS)] as $k) if (!is_scalar($datos[$k] ?? '')) $datos[$k] = '';
    $r = ['peso_kg' => leer_decimal($datos['peso_kg'] ?? '', 'Peso', 1000, 3)];
    foreach (MEDIDAS as $k => $t) $r[$k] = leer_decimal($datos[$k] ?? '', $t, 1000, 1);
    $faltan = array_filter(MEDIDAS, fn($k) => $r[$k] === null, ARRAY_FILTER_USE_KEY);
    if ($faltan && count($faltan) < 3) throw new RuntimeException('Escribe las tres medidas (largo, ancho y alto) o deja las tres vacías.');
    return $r;
}

/* ---------- Tipo de cambio (manual) ---------- */

/** Pesos por dólar, o null si nadie lo ha capturado. */
function tipo_cambio(): ?float
{
    $v = ajuste_app('tipo_cambio');
    return $v !== null && (float)$v > 0 ? (float)$v : null;
}

/** Precio en las dos monedas. La que no se puede calcular (sin tipo de cambio) queda en null. */
function en_monedas(array $p): array
{
    if (!empty($p['precio_usd'])) return ['MXN' => $p['precio'] !== null ? (float)$p['precio'] : null, 'USD' => (float)$p['precio_usd']];
    if (($p['precio'] ?? null) === null) return ['MXN' => null, 'USD' => null];
    $tc = tipo_cambio();
    return ['MXN' => (float)$p['precio'], 'USD' => $tc ? round((float)$p['precio'] / $tc, 2) : null];
}

/** En qué moneda se capturó el precio del producto. */
function moneda_de(array $p): string
{
    return empty($p['precio_usd']) ? 'MXN' : 'USD';
}

function dinero($n, string $moneda = 'MXN'): string
{
    return $n === null ? '—' : '$' . number_format((float)$n, 2) . ' ' . $moneda;
}

/** 1.250 → 1.25 */
function sin_ceros($n): string
{
    $n = (string)$n;
    return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
}

/* ---------- Envío ---------- */

function divisor_volumetrico(): int
{
    return max(1, (int)ajuste_app('divisor_volumetrico', DIVISOR_DEFECTO));
}

/**
 * La paquetería cobra lo que resulte mayor: el peso real o el volumétrico (largo × ancho × alto ÷ divisor).
 * Regresa null si falta el peso o alguna medida: con datos a medias el cobro saldría más bajo de lo real.
 */
function peso_envio(array $p): ?array
{
    foreach (['peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm'] as $k) if (!isset($p[$k]) || (float)$p[$k] <= 0) return null;
    $vol = round((float)$p['largo_cm'] * (float)$p['ancho_cm'] * (float)$p['alto_cm'] / divisor_volumetrico(), 3);
    return ['real' => (float)$p['peso_kg'], 'volumetrico' => $vol, 'cobrable' => max((float)$p['peso_kg'], $vol)];
}

/** Todas las tarifas. Se leen una vez por página; $releer = true después de cambiarlas. */
function tarifas_envio(bool $releer = false): array
{
    static $t = null;
    if ($releer) $t = null;
    return $t ??= filas('SELECT id, paqueteria, zona, hasta_kg, precio FROM tarifas_envio ORDER BY paqueteria, zona, hasta_kg');
}

/** Zonas con tarifas, para sugerirlas al capturar. */
function zonas_envio(): array
{
    $z = array_values(array_unique(array_filter(array_column(tarifas_envio(), 'zona'), 'strlen')));
    usort($z, 'strnatcasecmp'); // "Zona 2" antes que "Zona 10"
    return $z;
}

/**
 * Destinos que se pueden elegir. '' es "otro destino": usa las tarifas sin zona, y solo sale si hay alguna.
 * Si nadie usa zonas la lista queda vacía y no hay nada que elegir.
 */
function destinos_envio(): array
{
    $z = zonas_envio();
    return $z && in_array('', array_column(tarifas_envio(), 'zona'), true) ? ['', ...$z] : $z;
}

function nombre_destino(string $zona): string
{
    return $zona === '' ? 'Otro destino (tarifas sin zona)' : $zona;
}

/** El destino que se usa si nadie elige otro, y el del Excel. */
function zona_habitual(): string
{
    $d = destinos_envio();
    $v = ajuste_app('zona_envio');
    return in_array($v, $d, true) ? $v : ($d[0] ?? '');
}

/**
 * Se llama al agregar o quitar tarifas. Deja guardada la zona habitual para que no cambie sola cuando aparezca otra zona.
 * $en_uso = la que se usaba antes del cambio. Regresa un aviso si quedó otra, o ''.
 */
function fijar_zona_habitual(string $en_uso): string
{
    $guardada = ajuste_app('zona_envio');
    if (!tarifas_envio(true)) return '';
    $d = destinos_envio();
    if (!$d) {
        if ($guardada === null) return ''; // nunca se han usado zonas
        $d = [''];
    }
    if (in_array($guardada, $d, true)) return '';
    $v = in_array($en_uso, $d, true) ? $en_uso : $d[0];
    guardar_ajuste('zona_envio', $v);
    bitacora('precios', 'La zona habitual de envío cambió ' . antes_despues($guardada ?? 'sin elegir', nombre_destino($v)), 'envio');
    return ' La zona habitual ahora es: ' . nombre_destino($v) . '.';
}

/** El destino elegido en la calculadora o, si no hay o ya no existe, el habitual. */
function zona_elegida(): string
{
    $v = $_GET['zona_envio'] ?? null;
    return in_array($v, destinos_envio(), true) ? $v : zona_habitual();
}

/** "DHL a Norte", o solo "DHL" si la tarifa vale para todas las zonas. */
function nombre_tarifa(string $paqueteria, string $zona): string
{
    return $zona === '' ? $paqueteria : "$paqueteria a $zona";
}

/** Nombre de paquetería o de zona escrito a mano: sin espacios de más. */
function limpiar_nombre($txt): string
{
    return trim(preg_replace('/\s+/u', ' ', mb_scrub(is_scalar($txt) ? (string)$txt : '')));
}

/** Porcentaje que se le baja al precio al público (0 = se cobra igual que al público). */
function descuento_envio(): float
{
    return min(90.0, max(0.0, (float)ajuste_app('descuento_envio', DESCUENTO_ENVIO_DEFECTO)));
}

/** Precio de envío con el descuento aplicado. Se calcula en centavos para que el redondeo sea exacto. */
function con_descuento_envio($publico): float
{
    $centavos = (int)round((float)$publico * 100);
    $puntos = 10000 - (int)round(descuento_envio() * 100); // 10% = 9000 de 10000
    return intdiv($centavos * $puntos + 5000, 10000) / 100;
}

/**
 * Costo por paquetería para ese peso y esa zona, del más barato al más caro. Sin renglón que lo cubra, esa paquetería no aparece.
 * Primero se buscan las tarifas de la zona; si ninguna alcanza, las que valen para todas las zonas.
 * 'publico' es la tarifa capturada y 'precio' es la que se usa, ya con el descuento.
 */
function costos_envio(float $kg, string $zona): array
{
    $sirven = array_merge(
        $zona === '' ? [] : array_filter(tarifas_envio(), fn($t) => $t['zona'] === $zona),
        array_filter(tarifas_envio(), fn($t) => $t['zona'] === '')
    );
    $r = [];
    foreach ($sirven as $t) {
        if (isset($r[$t['paqueteria']]) || round((float)$t['hasta_kg'], 3) < round($kg, 3)) continue;
        $r[$t['paqueteria']] = ['paqueteria' => $t['paqueteria'], 'hasta_kg' => (float)$t['hasta_kg'], 'publico' => (float)$t['precio'], 'precio' => con_descuento_envio($t['precio'])];
    }
    usort($r, fn($a, $b) => $a['precio'] <=> $b['precio']);
    return $r;
}
