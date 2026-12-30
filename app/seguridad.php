<?php
declare(strict_types=1);

/**
 * Seguridad (5.11): bitácora, sesiones registradas y lectura del navegador.
 *
 * Cómo funciona una sesión:
 *   - Al entrar, abrir_sesion_registrada() guarda en $_SESSION un token aleatorio y en `sesiones`
 *     solo su hash SHA-256 (con la base sola no se puede suplantar a nadie).
 *   - En cada petición, validar_sesion_registrada() revisa que el renglón exista, que no esté cerrado
 *     y que no haya pasado la inactividad ni el máximo de horas. Si algo falla, la sesión de PHP se vacía.
 *   - ultimo_uso se actualiza como máximo una vez por minuto, y nunca por el fetch de contadores
 *     (si no, una pestaña abierta nunca se cerraría por inactividad).
 */

/** Tipos de registro de la bitácora, con su nombre visible (filtro de Seguridad). */
const TIPOS_BITACORA = [
    'acceso' => 'Entrada',
    'acceso_fallido' => 'Entrada fallida',
    'salida' => 'Salida',
    'sesion_expirada' => 'Sesión expirada',
    'sesion_cerrada_remota' => 'Sesión cerrada desde Seguridad',
    'usuario_alta' => 'Cuenta nueva',
    'usuario_cambio' => 'Cambio de cuenta',
    'producto_alta' => 'Producto nuevo',
    'producto_cambio' => 'Cambio de producto',
    'venta_alta' => 'Venta nueva',
    'nota_pago' => 'Pago de nota',
    'venta_cambio' => 'Cambio de venta',
    'venta_surtida' => 'Pedido surtido',
    'venta_forzada' => 'Surtido con faltantes',
    'venta_estado' => 'Pedido empacado o entregado',
    'venta_cancelada' => 'Venta cancelada',
    'correccion' => 'Ajuste de existencia',
    'configuracion' => 'Configuración',
    'listas' => 'Listas',
    'compra' => 'Orden de compra',
    'conteo' => 'Contar anaquel',
    'full' => 'Envío a Full',
    'publicacion' => 'Liga de publicación',
    'integracion' => 'Integraciones',
    'precios' => 'Precios y envíos',
    'exportacion' => 'Archivo descargado',
];

/**
 * Registra un evento en la bitácora (solo INSERT). Nunca guarda contraseñas ni secretos.
 * $detalle es texto legible: "Victoria cambió el mínimo de Audífonos de 5 a 10".
 */
function bitacora(string $tipo, string $detalle, ?string $entidad = null, ?int $entidad_id = null, ?int $usuario_id = null): void
{
    q('INSERT INTO bitacora (tipo, usuario_id, ip, entidad, entidad_id, detalle) VALUES (?,?,?,?,?,?)', [
        mb_substr($tipo, 0, 40),
        $usuario_id ?? (usuario()['id'] ?? null),
        PHP_SAPI === 'cli' ? null : ip_cliente(),
        $entidad !== null ? mb_substr($entidad, 0, 30) : null,
        $entidad_id,
        mb_substr($detalle, 0, 500),
    ]);
}

/* ---------- Bitácora a prueba de cambios (018) ----------
   Cada renglón lleva hash = sha256(hash del renglón anterior | sus campos). Si alguien cambia o borra un
   renglón en la base, la cadena se rompe desde ahí y herramientas/verificar_bitacora.php lo dice.
   El sello no se pone al insertar (dentro de una transacción el renglón anterior puede no estar confirmado
   todavía): sellar_bitacora() sella en orden los renglones de más de 2 minutos; la corre el cron de cada minuto. */

/** Campos de un renglón en el orden en que entran al hash. */
function hash_renglon_bitacora(string $anterior, array $r): string
{
    return hash('sha256', implode('|', [$anterior, $r['id'], $r['creado'], $r['tipo'], (string)$r['usuario_id'], (string)$r['ip'],
        (string)$r['entidad'], (string)$r['entidad_id'], $r['detalle']]));
}

/** Sella en orden los renglones sin hash de más de $minutos. Regresa cuántos selló. Sin la columna (018), 0. */
function sellar_bitacora(int $minutos = 2, float $segundos = 5.0): int
{
    if (!columna_existe('bitacora', 'hash')) return 0;
    if ((int)valor("SELECT GET_LOCK('inventario_bitacora', 5)") !== 1) return 0;
    $n = 0;
    $limite = microtime(true) + $segundos;
    try {
        $ult = fila('SELECT id, hash FROM bitacora WHERE hash IS NOT NULL ORDER BY id DESC LIMIT 1');
        $anterior = $ult ? (string)$ult['hash'] : '';
        $desde = $ult ? (int)$ult['id'] : 0;
        do {
            $filas = filas('SELECT id, creado, tipo, usuario_id, ip, entidad, entidad_id, detalle FROM bitacora
                             WHERE id > ? AND creado < NOW() - INTERVAL ? MINUTE ORDER BY id LIMIT 1000', [$desde, $minutos]);
            foreach ($filas as $r) {
                $anterior = hash_renglon_bitacora($anterior, $r);
                q('UPDATE bitacora SET hash = ? WHERE id = ? AND hash IS NULL', [$anterior, (int)$r['id']]);
                $desde = (int)$r['id'];
                $n++;
            }
        } while (count($filas) === 1000 && microtime(true) < $limite);
    } finally {
        valor("SELECT RELEASE_LOCK('inventario_bitacora')");
    }
    return $n;
}

/**
 * Recorre la bitácora en orden y revisa la cadena. Regresa ['revisados', 'sellados', 'sin_sellar', 'roto_en'
 * (id del primer renglón que no cuadra, o null)]. Los últimos renglones sin sello (los más nuevos) no son error.
 */
function verificar_cadena_bitacora(): array
{
    $r = ['revisados' => 0, 'sellados' => 0, 'sin_sellar' => 0, 'roto_en' => null];
    $anterior = '';
    $desde = 0;
    $hueco = null;   // primer renglón sin sello: si después hay uno sellado, ahí se rompió
    do {
        $filas = filas('SELECT id, creado, tipo, usuario_id, ip, entidad, entidad_id, detalle, hash FROM bitacora WHERE id > ? ORDER BY id LIMIT 5000', [$desde]);
        foreach ($filas as $f) {
            $r['revisados']++;
            $desde = (int)$f['id'];
            if ($f['hash'] === null) { $r['sin_sellar']++; $hueco = $hueco ?? (int)$f['id']; continue; }
            if ($hueco !== null || !hash_equals(hash_renglon_bitacora($anterior, $f), (string)$f['hash'])) {
                $r['roto_en'] = $hueco ?? (int)$f['id'];
                return $r;
            }
            $anterior = (string)$f['hash'];
            $r['sellados']++;
        }
    } while (count($filas) === 5000);
    return $r;
}

/** "de X a Y" para el detalle de la bitácora; vacío se muestra como "(vacío)". */
function antes_despues($antes, $despues): string
{
    $f = fn($v) => ($v === null || $v === '') ? '(vacío)' : '"' . $v . '"';
    return 'de ' . $f($antes) . ' a ' . $f($despues);
}

/* ---------- Duración de la sesión ---------- */

/** Minutos sin usar la pantalla antes de cerrar la sesión (mínimo 5). 60 de fábrica; el valor guardado se respeta. */
function sesion_inactividad_min(): int
{
    return max(5, (int)ajuste_app('sesion_inactividad_min', '60'));
}

/** Inactividad aparte para administradores y Admin CFO (30 de fábrica). */
function sesion_inactividad_admin_min(): int
{
    return max(5, (int)ajuste_app('sesion_inactividad_admin_min', '30'));
}

/** Inactividad que aplica a un usuario: la de administradores si lo es. */
function sesion_inactividad_de(int $usuario_id): int
{
    $rol = (string)valor('SELECT rol FROM usuarios WHERE id = ?', [$usuario_id]);
    return in_array($rol, ROLES_ADMIN, true) ? sesion_inactividad_admin_min() : sesion_inactividad_min();
}

/** Horas máximas desde que se entró, aunque se esté usando. 0 = sin máximo. 12 de fábrica. */
function sesion_max_horas(): int
{
    return max(0, (int)ajuste_app('sesion_max_horas', '12'));
}

/** Texto de la regla para la pantalla Seguridad. */
function texto_duracion_sesion(): string
{
    $min = sesion_inactividad_min();
    $inact = $min % 60 === 0 ? ($min / 60) . ($min === 60 ? ' hora' : ' horas') : "$min minutos";
    $max = sesion_max_horas();
    $txt = "Cada sesión se cierra sola tras $inact sin usar la pantalla (" . sesion_inactividad_admin_min() . ' minutos la de administradores)';
    $txt .= $max ? ", y a las $max " . ($max === 1 ? 'hora' : 'horas') . ' de haber entrado aunque se esté usando.' : '.';
    return $txt . ' Al cerrar una sesión desde aquí, esa pantalla regresa a la entrada en unos segundos.';
}

/* ---------- Sesiones registradas ---------- */

function hash_token_sesion(string $token): string
{
    return hash('sha256', $token);
}

/** Hash de la sesión actual, o null si no hay. */
function sesion_actual_id(): ?string
{
    $t = $_SESSION['tok'] ?? null;
    return is_string($t) && $t !== '' ? hash_token_sesion($t) : null;
}

/** Al entrar: regenera el ID de PHP, crea el token y el renglón en `sesiones`. */
function abrir_sesion_registrada(int $usuario_id): void
{
    session_regenerate_id(true);
    $token = bin2hex(random_bytes(32));
    unset($_SESSION['csrf']); // token CSRF nuevo después de entrar
    $_SESSION['uid'] = $usuario_id;
    $_SESSION['tok'] = $token;
    q('INSERT INTO sesiones (id, usuario_id, ip, agente, creada, ultimo_uso) VALUES (?,?,?,?,NOW(),NOW())', [
        hash_token_sesion($token), $usuario_id, ip_cliente(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ]);
    q('UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?', [$usuario_id]);
}

/** Vacía la sesión de PHP sin destruir la cookie (para poder mostrar el aviso en la entrada). */
function vaciar_sesion_php(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

/**
 * Revisa la sesión registrada en cada petición. $cuenta_como_uso = false para el fetch de contadores.
 * Si la sesión ya no vale, vacía la de PHP y deja un aviso para la pantalla de entrada.
 */
function validar_sesion_registrada(bool $cuenta_como_uso): void
{
    $uid = (int)($_SESSION['uid'] ?? 0);
    if (!$uid) return;
    $id = sesion_actual_id();
    $s = $id ? fila('SELECT usuario_id, cerrada, cerrada_por, TIMESTAMPDIFF(SECOND, ultimo_uso, NOW()) AS inactiva,
                            TIMESTAMPDIFF(SECOND, creada, NOW()) AS edad
                     FROM sesiones WHERE id = ?', [$id]) : null;

    if (!$s || (int)$s['usuario_id'] !== $uid) {
        // Sesión de antes de la etapa 7 o token desconocido: hay que volver a entrar.
        vaciar_sesion_php();
        flash('Vuelve a entrar, por favor.', 'error');
        return;
    }
    if ($s['cerrada'] !== null) {
        vaciar_sesion_php();
        flash($s['cerrada_por'] ? 'Un administrador cerró tu sesión. Vuelve a entrar.' : 'Tu sesión se cerró. Vuelve a entrar.', 'error');
        return;
    }
    $inact_min = sesion_inactividad_de($uid);
    $inact = $inact_min * 60;
    $max = sesion_max_horas() * 3600;
    $motivo = null;
    if ((int)$s['inactiva'] > $inact) $motivo = 'por ' . $inact_min . ' minutos sin uso';
    elseif ($max && (int)$s['edad'] > $max) $motivo = 'al llegar a ' . sesion_max_horas() . ' horas';
    if ($motivo) {
        q('UPDATE sesiones SET cerrada = NOW() WHERE id = ? AND cerrada IS NULL', [$id]);
        vaciar_sesion_php();
        bitacora('sesion_expirada', 'La sesión de ' . usuario_nombre($uid) . " se cerró sola $motivo", 'usuario', $uid, $uid);
        flash("Tu sesión se cerró $motivo. Vuelve a entrar.", 'error');
        return;
    }
    if ($cuenta_como_uso && (int)$s['inactiva'] >= 60) {
        q('UPDATE sesiones SET ultimo_uso = NOW() WHERE id = ?', [$id]);
    }
}

/** Cierra una sesión registrada. Regresa true si estaba abierta. */
function cerrar_sesion_registrada(string $id, ?int $cerrada_por = null): bool
{
    return q('UPDATE sesiones SET cerrada = NOW(), cerrada_por = ? WHERE id = ? AND cerrada IS NULL', [$cerrada_por, $id])->rowCount() > 0;
}

/** Cierra todas las sesiones abiertas de una cuenta (al desactivarla). Regresa cuántas cerró. */
function cerrar_sesiones_de_usuario(int $usuario_id, ?int $cerrada_por = null): int
{
    return q('UPDATE sesiones SET cerrada = NOW(), cerrada_por = ? WHERE usuario_id = ? AND cerrada IS NULL', [$cerrada_por, $usuario_id])->rowCount();
}

/** Condición SQL (alias s) de una sesión que sigue viva: no cerrada y dentro de los límites. */
function sql_sesion_viva(): string
{
    $sql = 's.cerrada IS NULL AND s.ultimo_uso > NOW() - INTERVAL ' . sesion_inactividad_min() . ' MINUTE';
    if (sesion_max_horas()) $sql .= ' AND s.creada > NOW() - INTERVAL ' . sesion_max_horas() . ' HOUR';
    return $sql;
}

/* ---------- Bloqueo de la entrada por intentos fallidos ----------
   - 8 fallos del mismo usuario desde la misma IP en 15 minutos bloquean esa combinación;
   - 30 fallos de una IP (con cualquier usuario) bloquean la IP;
   - un usuario con fallos desde muchas IPs NO se bloquea (así un intruso no deja fuera al dueño de la cuenta),
     pero cada intento fallido espera 1 segundo más, hasta 5, y se avisa urgente a los administradores.
   Lo usan la contraseña, el segundo paso y la reautenticación. */

const FALLOS_USUARIO_IP = 8;
const FALLOS_IP = 30;
const MINUTOS_BLOQUEO = 15;

/** Mensaje si la entrada está bloqueada para este usuario desde esta IP; null si puede intentar. */
function entrada_bloqueada(string $usuario, string $ip): ?string
{
    $f = fila('SELECT COALESCE(SUM(usuario = ?), 0) combinacion, COUNT(*) ip FROM intentos_login WHERE ip = ? AND creado > NOW() - INTERVAL ' . MINUTOS_BLOQUEO . ' MINUTE',
        [$usuario, $ip]);
    if ((int)$f['combinacion'] >= FALLOS_USUARIO_IP || (int)$f['ip'] >= FALLOS_IP) return 'Demasiados intentos. Espera ' . MINUTOS_BLOQUEO . ' minutos.';
    return null;
}

/**
 * Anota un intento fallido. Si el usuario ya junta muchos fallos desde varias IPs, espera (1 s más por cada uno,
 * hasta 5) y avisa a los administradores una vez por ventana de 15 minutos.
 */
function registrar_fallo_entrada(string $usuario, string $ip): void
{
    q('INSERT INTO intentos_login (ip, usuario) VALUES (?,?)', [mb_substr($ip, 0, 45), mb_substr($usuario, 0, 50)]);
    $f = fila('SELECT COUNT(*) n, COUNT(DISTINCT ip) ips FROM intentos_login WHERE usuario = ? AND creado > NOW() - INTERVAL ' . MINUTOS_BLOQUEO . ' MINUTE', [$usuario]);
    if ((int)$f['ips'] < 2 || (int)$f['n'] < FALLOS_USUARIO_IP) return;
    dormir((float)min(5, (int)$f['n'] - FALLOS_USUARIO_IP + 1));
    $clave = 'aviso_ataque_' . substr(hash('sha256', $usuario), 0, 16);
    if (ajuste_app_fresco($clave) < date('Y-m-d H:i:s', strtotime('-' . MINUTOS_BLOQUEO . ' minutes'))) {
        guardar_ajuste($clave, date('Y-m-d H:i:s'));
        avisar_admins('Intentos de entrar con la cuenta "' . $usuario . '"',
            "Hubo {$f['n']} intentos fallidos con el usuario \"$usuario\" desde {$f['ips']} IPs distintas en " . MINUTOS_BLOQUEO . " minutos.\n"
            . 'La cuenta no se bloquea (para no dejar fuera a su dueño), pero cada intento ahora espera más. Revisa Seguridad → Bitácora.', '?p=seguridad&pestana=bitacora');
    }
}

/**
 * Intenta entrar con usuario y contraseña (sin abrir sesión). Regresa ['uid' => int|null, 'error' => string|null].
 * Registra en la bitácora; nunca guarda la contraseña.
 */
function intentar_entrar(string $usuario, string $pass, string $ip): array
{
    if ($bloqueo = entrada_bloqueada($usuario, $ip)) {
        bitacora('acceso_fallido', "Entrada bloqueada por demasiados intentos con el usuario \"$usuario\" (IP $ip)", 'usuario', null, null);
        return ['uid' => null, 'error' => $bloqueo];
    }
    $u = fila('SELECT id, nombre, pass_hash FROM usuarios WHERE usuario = ? AND activo = 1', [$usuario]);
    if ($u && password_verify($pass, $u['pass_hash'])) {
        q('DELETE FROM intentos_login WHERE usuario = ? AND ip = ?', [$usuario, $ip]);
        if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), (int)$u['id']]);
        return ['uid' => (int)$u['id'], 'error' => null];
    }
    registrar_fallo_entrada($usuario, $ip);
    // Se registra el usuario intentado y la IP; nunca la contraseña.
    $existe = valor('SELECT id FROM usuarios WHERE usuario = ?', [$usuario]);
    bitacora('acceso_fallido', "Contraseña o usuario incorrectos con el usuario \"$usuario\"", 'usuario', $existe ? (int)$existe : null, null);
    return ['uid' => null, 'error' => 'Usuario o contraseña incorrectos.'];
}

/* ---------- Reautenticación para acciones de alto impacto ----------
   Pasar una cuenta de ML a modo real, encender o apagar la sincronización de stock, reconectar una cuenta,
   crear o revocar llaves de API y cambiar el rol de un usuario piden la contraseña otra vez si no se confirmó
   en los últimos 10 minutos (campo confirmar_pass del formulario). Cada una avisa por Telegram a los admins. */

const REAUTENTICACION_MIN = 10;

function reautenticado_reciente(): bool
{
    return (int)($_SESSION['reauth'] ?? 0) > time() - REAUTENTICACION_MIN * 60;
}

/** Exige la contraseña de $u si no se confirmó hace poco. $que: "pasar la cuenta a modo real". Lanza excepción si falta o falla. */
function exigir_reautenticacion(array $u, string $que, ?array $post = null): void
{
    if (reautenticado_reciente()) return;
    $pass = (string)(($post ?? $_POST)['confirmar_pass'] ?? '');
    if ($pass === '') throw new RuntimeException("Para $que escribe otra vez tu contraseña.");
    $usuario = (string)valor('SELECT usuario FROM usuarios WHERE id = ?', [(int)$u['id']]);
    $ip = PHP_SAPI === 'cli' ? '0.0.0.0' : ip_cliente();
    if ($bloqueo = entrada_bloqueada($usuario, $ip)) throw new RuntimeException($bloqueo);
    $hash = (string)valor('SELECT pass_hash FROM usuarios WHERE id = ? AND activo = 1', [(int)$u['id']]);
    if ($hash === '' || !password_verify($pass, $hash)) {
        registrar_fallo_entrada($usuario, $ip);
        bitacora('acceso_fallido', ($u['nombre'] ?? $usuario) . " escribió mal su contraseña al confirmar: $que", 'usuario', (int)$u['id']);
        throw new RuntimeException("Contraseña incorrecta: no se hizo el cambio ($que).");
    }
    $_SESSION['reauth'] = time();
}

/** Aviso por Telegram a los administradores de una acción de alto impacto (después de hacerla). */
function avisar_alto_impacto(array $u, string $texto): void
{
    try {
        foreach (chats_telegram_admins() as $chat) enviar_telegram($chat, '🔐 ' . ($u['nombre'] ?? 'Alguien') . ' ' . $texto);
    } catch (Throwable $ex) {
        error_log('avisar_alto_impacto: ' . $ex->getMessage());
    }
}

/* ---------- Política de contenido (CSP) ----------
   Primero solo en reporte (Content-Security-Policy-Report-Only): el navegador no bloquea nada, solo avisa a
   ?p=api_csp lo que bloquearía; se guarda en log_integracion (origen csp), máximo 100 por hora. Después de una
   semana sin reportes se cambia el ajuste csp_modo a "bloquear" (Menú → Configuración) y se manda la
   política de verdad. Los <script> en línea llevan nonce; los onclick/onchange se pasaron a app.js. */

const CSP_REPORTES_POR_HORA = 100;

function csp_nonce(): string
{
    return CSP_NONCE;
}

function csp_modo(): string
{
    return ajuste_app('csp_modo', 'reporte') === 'bloquear' ? 'bloquear' : 'reporte';
}

/** La política, con el nonce de esta petición. */
function politica_csp(): string
{
    return "default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; "
         . "connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self' https://auth.mercadolibre.com.mx; report-uri ?p=api_csp";
}

/** Manda el encabezado según csp_modo (reporte o bloquear). */
function enviar_csp(): void
{
    header((csp_modo() === 'bloquear' ? 'Content-Security-Policy: ' : 'Content-Security-Policy-Report-Only: ') . politica_csp());
}

/**
 * Guarda un reporte de violación de la CSP (formato report-uri: {"csp-report": {...}}, o el de Reporting API: [{type, body}]).
 * Máximo CSP_REPORTES_POR_HORA por hora para que nadie llene la tabla. Regresa true si lo guardó.
 */
function recibir_reporte_csp(string $crudo): bool
{
    $d = json_decode($crudo, true);
    if (!is_array($d)) return false;
    $r = $d['csp-report'] ?? ($d[0]['body'] ?? null);
    if (!is_array($r)) return false;
    try {
        if ((int)valor("SELECT COUNT(*) FROM log_integracion WHERE origen = 'csp' AND creado > NOW() - INTERVAL 1 HOUR") >= CSP_REPORTES_POR_HORA) return false;
        $txt = fn($k1, $k2 = null) => mb_substr((string)($r[$k1] ?? ($k2 ? ($r[$k2] ?? '') : '')), 0, 200);
        $directiva = $txt('violated-directive', 'effectiveDirective') ?: $txt('effective-directive');
        $bloqueado = $txt('blocked-uri', 'blockedURL');
        $donde = $txt('document-uri', 'documentURL');
        $fuente = $txt('source-file', 'sourceFile');
        $linea = (string)($r['line-number'] ?? $r['lineNumber'] ?? '');
        q("INSERT INTO log_integracion (origen, metodo, ruta, http, error) VALUES ('csp', 'CSP', ?, NULL, ?)",
            [mb_substr(trim("$directiva $bloqueado"), 0, 255) ?: 'csp', mb_substr(trim("en $donde" . ($fuente !== '' ? " · $fuente:$linea" : '')), 0, 500)]);
        return true;
    } catch (PDOException $ex) {
        return false;   // sin la migración 018 (origen 'csp' no existe todavía)
    }
}

/* ---------- Primer administrador ---------- */

/** La pantalla de crear el primer administrador solo existe si no hay usuarios Y config.php trae llave_instalacion. */
function primer_admin_disponible(?int $usuarios = null): bool
{
    $llave = trim((string)config('llave_instalacion', ''));
    if ($llave === '' || str_starts_with($llave, 'CAMBIAR')) return false;
    return ($usuarios ?? (int)valor('SELECT COUNT(*) FROM usuarios')) === 0;
}

/* ---------- Lectura del navegador ---------- */

/** "Safari en iPhone", "Chrome en Windows"… a partir del user agent. */
function describir_agente(string $agente): string
{
    $a = $agente;
    $nav = 'Navegador desconocido';
    foreach ([
        'Edg/' => 'Edge', 'EdgA/' => 'Edge', 'EdgiOS/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser/' => 'Samsung Internet',
        'CriOS/' => 'Chrome', 'FxiOS/' => 'Firefox', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome',
    ] as $marca => $nombre) {
        if (stripos($a, $marca) !== false) { $nav = $nombre; break; }
    }
    if ($nav === 'Navegador desconocido' && stripos($a, 'Safari/') !== false) $nav = 'Safari';

    $so = '';
    if (stripos($a, 'iPhone') !== false) $so = 'iPhone';
    elseif (stripos($a, 'iPad') !== false) $so = 'iPad';
    elseif (stripos($a, 'Android') !== false) $so = 'Android';
    elseif (stripos($a, 'Windows') !== false) $so = 'Windows';
    elseif (stripos($a, 'CrOS') !== false) $so = 'Chromebook';
    elseif (stripos($a, 'Macintosh') !== false || stripos($a, 'Mac OS X') !== false) $so = 'Mac';
    elseif (stripos($a, 'Linux') !== false) $so = 'Linux';
    return $so !== '' ? "$nav en $so" : $nav;
}

/** "hace un momento", "hace 5 min", "hace 2 h" o la fecha. */
function hace_tiempo(?string $fecha): string
{
    if (!$fecha) return '';
    $s = time() - strtotime($fecha);
    if ($s < 60) return 'hace un momento';
    if ($s < 3600) return 'hace ' . intdiv($s, 60) . ' min';
    if ($s < 86400) return 'hace ' . intdiv($s, 3600) . ' h';
    return fecha_corta($fecha);
}

/* ---------- Archivos del servidor contra el manifiesto (herramientas/manifiesto.php) ----------
   Lo que el servidor tiene de más (sobrantes de versiones viejas) o distinto al commit que se subió. */

/** Rutas del servidor que nunca están en el manifiesto y no son sobrantes (datos, configuración, Hostinger). */
const ARCHIVOS_FUERA_DEL_MANIFIESTO = [
    '#^\.git/#', '#^datos/#', '#^assets/subidas/(?!\.htaccess$)#', '#^\.well-known/#',
    '#^(config|config\.pruebas|inventario-config)\.php$#', '#^manifiesto\.json$#', '#^inventario-[0-9a-f]+\.zip$#',
    '#(^|/)error_log$#', '#(^|/)\.user\.ini$#', '#(^|/)\.DS_Store$#', '#\.log$#',
];

/**
 * Compara los archivos de $base con su manifiesto.json. Regresa ['manifiesto' => bool, 'commit', 'generado',
 * 'revisados', 'sobrantes' => [rutas], 'distintos' => [rutas], 'faltan' => [rutas]] (cada lista, hasta 200).
 */
function archivos_contra_manifiesto(string $base = BASE_DIR, int $max_archivos = 20000): array
{
    $r = ['manifiesto' => false, 'commit' => '', 'generado' => '', 'revisados' => 0, 'sobrantes' => [], 'distintos' => [], 'faltan' => [], 'incompleto' => false];
    $m = is_file("$base/manifiesto.json") ? json_decode((string)file_get_contents("$base/manifiesto.json"), true) : null;
    if (!is_array($m) || !is_array($m['archivos'] ?? null)) return $r;
    $r['manifiesto'] = true;
    $r['commit'] = (string)($m['commit'] ?? '');
    $r['generado'] = (string)($m['generado'] ?? '');
    $esperados = $m['archivos'];
    $vistos = [];
    $largo = strlen($base) + 1;
    // Carpetas que no se revisan (.git, datos, .well-known): ni se recorren.
    $filtro = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        fn(SplFileInfo $f) => !$f->isDir() || !preg_match('#^(\.git|datos|\.well-known)$#', str_replace('\\', '/', substr($f->getPathname(), $largo))));
    foreach (new RecursiveIteratorIterator($filtro) as $f) {
        $ruta = str_replace('\\', '/', substr($f->getPathname(), $largo));
        foreach (ARCHIVOS_FUERA_DEL_MANIFIESTO as $patron) if (preg_match($patron, $ruta)) continue 2;
        if (++$r['revisados'] > $max_archivos) { $r['incompleto'] = true; break; }
        $vistos[$ruta] = true;
        if (!isset($esperados[$ruta])) { if (count($r['sobrantes']) < 200) $r['sobrantes'][] = $ruta; }
        elseif (!hash_equals((string)$esperados[$ruta], (string)hash_file('sha256', $f->getPathname()))) { if (count($r['distintos']) < 200) $r['distintos'][] = $ruta; }
    }
    foreach ($esperados as $ruta => $_) if (!isset($vistos[$ruta]) && count($r['faltan']) < 200) $r['faltan'][] = (string)$ruta;
    sort($r['sobrantes']); sort($r['distintos']); sort($r['faltan']);
    return $r;
}
