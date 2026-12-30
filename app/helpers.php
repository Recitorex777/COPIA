<?php
declare(strict_types=1);

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirigir(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function vista(string $nombre, array $datos = []): void
{
    extract($datos, EXTR_SKIP);
    $vista = APP_DIR . "/views/$nombre.php";
    ob_start();
    require $vista;
    $contenido = ob_get_clean();
    if (!empty($sin_plantilla)) {
        echo $contenido;
        return;
    }
    require APP_DIR . '/views/_plantilla.php';
}

/**
 * Vista parcial reutilizable (app/views/_<nombre>.php). No usa la plantilla.
 * Ejemplo: parcial('paginacion', ['pg' => $pg]);
 */
function parcial(string $nombre, array $datos = []): void
{
    extract($datos, EXTR_SKIP);
    require APP_DIR . '/views/_' . preg_replace('/[^a-z_]/', '', $nombre) . '.php';
}

// Fecha AAAA-MM-DD válida o el valor por defecto (para filtros que llegan por GET).
function fecha_get(string $clave, string $defecto): string
{
    return fecha_valida(is_string($_GET[$clave] ?? null) ? $_GET[$clave] : '', $defecto);
}

/** Lo mismo, de un formulario (POST). */
function fecha_get_post(string $clave, string $defecto): string
{
    return fecha_valida(is_string($_POST[$clave] ?? null) ? $_POST[$clave] : '', $defecto);
}

/** 'Y-m-d' válida o el valor por defecto. */
function fecha_valida(string $v, string $defecto): string
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        [$a, $m, $d] = array_map('intval', explode('-', $v));
        if (checkdate($m, $d, $a)) return $v;
    }
    return $defecto;
}

function token_csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function campo_csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . e(token_csrf()) . '">';
}

function validar_csrf(): void
{
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($t) || !hash_equals(token_csrf(), $t)) {
        $msg = 'La sesión expiró o la página llevaba mucho tiempo abierta. Recarga e intenta de nuevo; no se guardó nada.';
        // Las llamadas por fetch reciben JSON; si la sesión ya no existe, app.js manda a la entrada.
        if (str_starts_with((string)($_GET['p'] ?? ''), 'api_') || isset($_SERVER['HTTP_X_CSRF'])) {
            json_respuesta(['error' => $msg] + (usuario() ? [] : ['sesion' => 'cerrada']), 419);
        }
        http_response_code(419);
        vista('error', ['titulo' => 'No se guardó', 'mensaje' => $msg, 'sin_menu' => true]);
        exit;
    }
}

function json_respuesta(array $datos, int $codigo = 200): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function flash(?string $mensaje = null, string $tipo = 'ok')
{
    if ($mensaje !== null) {
        $_SESSION['flash'][] = [$tipo, $mensaje];
        return null;
    }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function entero($v, int $defecto = 0): int
{
    if ($v === null || $v === '') return $defecto;
    $v = str_replace([',', ' '], '', (string)$v);
    return is_numeric($v) ? (int)round((float)$v) : $defecto;
}

// Limpia un código escaneado o capturado: quita espacios y caracteres invisibles.
function limpiar_codigo(?string $c): string
{
    $c = (string)$c;
    $c = preg_replace('/[\x00-\x1F\x7F]/u', '', $c);
    $c = trim($c, " \t\n\r\0\x0B/");
    return mb_substr($c, 0, 64);
}

// UPC/EAN: solo dígitos. Un UPC de 11 dígitos perdió el cero inicial al pasar por una hoja de cálculo.
function normalizar_upc(?string $c): string
{
    $c = limpiar_codigo($c);
    if ($c === '') return '';
    if (preg_match('/^[0-9\s\-]+$/', $c)) {
        $c = preg_replace('/\D/', '', $c);
        if (strlen($c) === 11) $c = '0' . $c;
    }
    return $c;
}

function fecha_corta(?string $f): string
{
    if (!$f) return '';
    return date('d/m/y H:i', strtotime($f));
}

function url_pagina(array $cambios = []): string
{
    $q = array_merge($_GET, $cambios);
    foreach ($q as $k => $v) if ($v === null || $v === '') unset($q[$k]);
    return '?' . http_build_query($q);
}

/**
 * IP del usuario. Si REMOTE_ADDR es de un CDN de confianza (cdn_ips en config.php: IPs o rangos CIDR; vacía de
 * fábrica), se toma la primera IP válida de X-Forwarded-For; si no, REMOTE_ADDR como siempre. Así nadie puede
 * falsear su IP mandando X-Forwarded-For directo al servidor.
 */
function ip_cliente(): string
{
    $remota = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (ip_en_lista($remota, (array)config('cdn_ips', []))) {
        $primera = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if (filter_var($primera, FILTER_VALIDATE_IP)) return substr($primera, 0, 45);
    }
    return substr($remota, 0, 45);
}

/** ¿$ip está en la lista? Cada elemento es una IP exacta o un rango CIDR (203.0.113.0/24, 2001:db8::/32). */
function ip_en_lista(string $ip, array $lista): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    foreach ($lista as $r) {
        $r = trim((string)$r);
        if ($r === '') continue;
        [$red, $bits] = array_pad(explode('/', $r, 2), 2, null);
        $red_bin = @inet_pton($red);
        if ($red_bin === false || strlen($red_bin) !== strlen($bin)) continue;
        $bits = $bits === null ? strlen($bin) * 8 : max(0, min(strlen($bin) * 8, (int)$bits));
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($red_bin, 0, $bytes)) continue;
        $resto = $bits % 8;
        if ($resto && ((ord($bin[$bytes]) ^ ord($red_bin[$bytes])) & (0xFF << (8 - $resto)) & 0xFF)) continue;
        return true;
    }
    return false;
}

/**
 * Empieza una descarga CSV para Excel: UTF-8 con BOM y separador de coma (5.16).
 * Regresa el recurso para fputcsv(); quien llama termina con exit.
 */
function csv_descarga(string $nombre_archivo, array $encabezados)
{
    $nombre_archivo = preg_replace('/[^A-Za-z0-9._-]/', '-', $nombre_archivo);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombre_archivo . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $encabezados);
    return $out;
}

/** Celda segura para CSV: evita que Excel interprete =, +, -, @ al inicio como fórmula. */
function celda_csv($v): string
{
    $v = (string)$v;
    return ($v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v)) ? "'" . $v : $v;
}

/** UUID v4 para formularios sin JS (id_cliente: un doble envío no duplica). */
function uuid_v4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/* ---------- Mayúsculas ----------
   Todo lo que se escribe a mano se guarda en mayúsculas, para que "Rojo", "rojo" y "ROJO" sean lo mismo.
   Se aplica al recibir el formulario (index.php) y el cuerpo de la API (api_cuerpo), solo a estos campos
   de texto libre. Nunca a correos, usuarios de acceso, contraseñas, llaves, URLs ni a los valores de los
   selects que el código compara (estado, tipo, accion…). Lo ya guardado lo convirtió la migración 007. */
const CAMPOS_MAYUSCULAS = [
    'nombre', 'sku', 'valor', 'piso', 'seccion', 'nota', 'notas', 'motivo', 'motivo_forzar', 'detalle', 'referencia',
    'guia', 'numero_venta', 'codigo', 'upc', 'otros', 'codigos', 'pieza', 'alias', 'inbound_ml', 'alcance_valor',
    'contacto', 'rfc', 'direccion', 'direccion_envio', 'condiciones', 'envio_via',
    'empresa_direccion', 'empresa_telefono', 'empresa_rfc', 'nota_leyenda',
    'cliente',   // cliente nuevo desde la nota: cliente[nombre], cliente[rfc]… (el correo lo vuelve a minúsculas su validación)
];

function mayus(?string $t): ?string
{
    return $t === null ? null : mb_strtoupper($t, 'UTF-8');
}

/** Pasa a mayúsculas los campos de CAMPOS_MAYUSCULAS (también dentro de listas, como otros[] o codigos{upc, otros[]}). */
function normalizar_mayusculas(array $datos): array
{
    $todo = function ($v) use (&$todo) {
        if (is_string($v)) return mayus($v);
        if (is_array($v)) return array_map($todo, $v);
        return $v;
    };
    foreach ($datos as $k => $v) {
        if (is_string($k) && in_array($k, CAMPOS_MAYUSCULAS, true)) $datos[$k] = $todo($v);
    }
    return $datos;
}

/**
 * Una PDOException que llegó hasta arriba en una pantalla (index.php): se anota en error_log la pantalla y el
 * SQLSTATE (con el código del motor, p. ej. 1205 espera de bloqueo, 1213 interbloqueo, 1040/1203 demasiadas
 * conexiones, 2006 se cayó la conexión) y se muestra "Intenta de nuevo" con 503, en lugar de un 500 en blanco.
 */
function manejar_error_bd(PDOException $ex, string $pantalla, bool $es_api, int $nivel_buffer = 0): void
{
    $estado = (string)($ex->errorInfo[0] ?? $ex->getCode());
    $codigo = (string)($ex->errorInfo[1] ?? '');
    error_log(sprintf('Pantalla %s (%s): SQLSTATE %s%s · %s', $pantalla, $_SERVER['REQUEST_METHOD'] ?? 'CLI', $estado, $codigo !== '' ? " [$codigo]" : '',
        mb_substr($ex->getMessage(), 0, 300)));
    try { if (db()->inTransaction()) db()->rollBack(); } catch (Throwable $e) {}
    while (ob_get_level() > $nivel_buffer) ob_end_clean();   // lo que la vista alcanzó a escribir no sirve
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 5');
    }
    $msg = 'La base de datos no respondió a tiempo. Intenta de nuevo en unos segundos.';
    if ($es_api) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
        return;
    }
    try {
        ob_start();
        vista('error', ['titulo' => 'Intenta de nuevo', 'mensaje' => $msg]);
        ob_end_flush();
    } catch (Throwable $e) {
        // Sin base no hay plantilla (menú, contadores): una página mínima.
        while (ob_get_level() > $nivel_buffer) ob_end_clean();
        echo '<!DOCTYPE html><html lang="es"><meta charset="utf-8"><title>Intenta de nuevo</title><body style="font-family:system-ui;padding:2rem">'
           . '<h1>Intenta de nuevo</h1><p>' . e($msg) . '</p><p><a href="">Volver a cargar</a></p></body></html>';
    }
}
