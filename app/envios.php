<?php
declare(strict_types=1);

/* Precios, tipo de cambio y costo de envío. Todo se captura a mano: nada se consulta en internet. */

const MONEDAS = ['MXN' => 'Pesos (MXN)', 'USD' => 'Dólares (USD)'];
const MEDIDAS = ['largo_cm' => 'Largo', 'ancho_cm' => 'Ancho', 'alto_cm' => 'Alto'];
const FALTA_PAQUETE = 'Escribe el peso y las tres medidas del producto ya empacado para ver el envío.';
const DIVISOR_DEFECTO = 5000;
const DESCUENTO_ENVIO_DEFECTO = 10; // % que se le baja al precio de envío al público

/**
 * Lee un número escrito a mano ("$1,234.50", "12,5") y lo regresa con $dec decimales, como lo guarda la base.
 * Vacío = null. Lanza un error que se puede mostrar si no es número, es 0 o se pasa del máximo.
 */
function leer_decimal($txt, string $nombre, float $max, int $dec): ?string
{
    $t = preg_replace('/^\$|[\s\x{00A0}]+/u', '', trim(mb_scrub((string)$txt)));
    if ($t === '') return null;
    if (preg_match('/^[1-9]\d{0,2}(,\d{3})+(\.\d+)?$/D', $t)) $t = str_replace(',', '', $t);   // 1,234.50
    elseif (preg_match('/^\d+,\d{1,2}$/D', $t)) $t = str_replace(',', '.', $t);                 // 12,5
    if (!preg_match('/^(\d{1,12}(\.\d*)?|\.\d+)$/D', $t)) throw new RuntimeException("$nombre: escribe solo un número, por ejemplo 125.50.");
    $n = round((float)$t, $dec);
    if ($n <= 0) throw new RuntimeException("$nombre: debe ser mayor que 0.");
    if ($n > $max) throw new RuntimeException("$nombre: el máximo es " . number_format($max, $max == floor($max) ? 0 : $dec) . '.');
    return number_format($n, $dec, '.', '');
}

function leer_precio($txt): ?string { return leer_decimal($txt, 'Precio', 9999999.99, 2); }

/** Peso y medidas del paquete. Las tres medidas van juntas o ninguna. */
function leer_paquete(array $datos): array
{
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
function en_monedas($precio, string $moneda): array
{
    if ($precio === null) return ['MXN' => null, 'USD' => null];
    $p = (float)$precio;
    $tc = tipo_cambio();
    return $moneda === 'USD'
        ? ['MXN' => $tc ? round($p * $tc, 2) : null, 'USD' => $p]
        : ['MXN' => $p, 'USD' => $tc ? round($p / $tc, 2) : null];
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
    q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', ['zona_envio', $v]);
    bitacora('editar', 'envio', null, 'Zona habitual de envío', ['zona' => $guardada], ['zona' => $v]);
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
    return trim(preg_replace('/\s+/u', ' ', mb_scrub((string)$txt)));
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
    static $por_zona = [];
    $por_zona["z$zona"] ??= array_merge(
        $zona === '' ? [] : array_filter(tarifas_envio(), fn($t) => $t['zona'] === $zona),
        array_filter(tarifas_envio(), fn($t) => $t['zona'] === '')
    );
    $r = [];
    foreach ($por_zona["z$zona"] as $t) {
        if (isset($r[$t['paqueteria']]) || round((float)$t['hasta_kg'], 3) < round($kg, 3)) continue;
        $r[$t['paqueteria']] = ['paqueteria' => $t['paqueteria'], 'hasta_kg' => (float)$t['hasta_kg'], 'publico' => (float)$t['precio'], 'precio' => con_descuento_envio($t['precio'])];
    }
    usort($r, fn($a, $b) => $a['precio'] <=> $b['precio']);
    return $r;
}
