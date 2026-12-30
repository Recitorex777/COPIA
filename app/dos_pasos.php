<?php
declare(strict_types=1);

/*
 * Verificación en 2 pasos (TOTP, RFC 6238): el código de 6 dígitos que cambia cada 30 segundos en una app
 * de autenticación. No usa internet ni correo: el celular y el servidor hacen la misma cuenta con la hora.
 * Es obligatoria para el rol Administrador.
 */

const TOTP_EMISOR = 'Inventario Xtremechiwas';
const TOTP_SEGUNDOS = 30;
const FALLOS_CODIGO = 8;          // códigos incorrectos permitidos en 15 minutos
const MINUTOS_VERIFICAR = 10;     // tiempo para escribir el código después de la contraseña
const CODIGOS_RESPALDO = 10;

/** Llave de config.php que cifra los secretos, o null si falta o es la del ejemplo. */
function llave_2fa(string $uso): ?string
{
    $l = (string)config('llave_2fa', '');
    if (strlen($l) < 32 || str_starts_with($l, 'CAMBIAR')) return null;
    return hash_hmac('sha256', $uso, $l, true);
}

/** El secreto se cifra atado al usuario: copiarlo a otra cuenta en la base no sirve. */
function cifrar_secreto(string $secreto, int $uid): string
{
    $iv = random_bytes(12);
    $c = openssl_encrypt($secreto, 'aes-256-gcm', llave_2fa('secreto'), OPENSSL_RAW_DATA, $iv, $sello, "usuario:$uid");
    return base64_encode($iv . $sello . $c);
}

function descifrar_secreto(string $guardado, int $uid): ?string
{
    $b = base64_decode($guardado, true);
    if ($b === false || strlen($b) < 29) return null;
    $s = openssl_decrypt(substr($b, 28), 'aes-256-gcm', llave_2fa('secreto'), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16), "usuario:$uid");
    return $s === false ? null : $s;
}

const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function a_base32(string $bytes): string
{
    $bits = '';
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    return implode('', array_map(fn($g) => BASE32[bindec(str_pad($g, 5, '0'))], str_split($bits, 5)));
}

function codigo_totp(string $secreto, int $paso): string
{
    $h = hash_hmac('sha1', pack('J', $paso), $secreto, true);
    $i = ord($h[19]) & 15;
    return str_pad((string)((unpack('N', substr($h, $i, 4))[1] & 0x7FFFFFFF) % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Regresa el paso de tiempo al que corresponde el código (acepta 30 s de diferencia de reloj), o null si no es válido. */
function paso_totp(string $secreto, string $codigo, int $ultimo = 0): ?int
{
    $ahora = intdiv(time(), TOTP_SEGUNDOS);
    $bueno = null;
    foreach ([0, -1, 1] as $d) if (hash_equals(codigo_totp($secreto, $ahora + $d), $codigo) && $ahora + $d > $ultimo) $bueno ??= $ahora + $d;
    return $bueno;
}

/** Dirección que lee la app de autenticación (va en el QR). */
function uri_totp(string $secreto, string $usuario): string
{
    return 'otpauth://totp/' . rawurlencode(TOTP_EMISOR) . ':' . rawurlencode($usuario) . '?' .
        http_build_query(['secret' => a_base32($secreto), 'issuer' => TOTP_EMISOR, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => TOTP_SEGUNDOS], '', '&', PHP_QUERY_RFC3986);
}

/**
 * Anota un intento ANTES de revisar el código. Cuenta por usuario desde cualquier conexión: quien llega aquí
 * ya sabe la contraseña, así que lo que hay que frenar es que adivine. Regresa null si está bloqueado.
 */
function anotar_intento_codigo(int $uid): ?int
{
    q('INSERT INTO intentos_login (ip, usuario) VALUES (?,?)', [ip_cliente(), "2p:$uid"]);
    $id = (int)db()->lastInsertId();
    $n = (int)valor('SELECT COUNT(*) FROM intentos_login WHERE usuario = ? AND creado > NOW() - INTERVAL 15 MINUTE', ["2p:$uid"]);
    if ($n > FALLOS_CODIGO) {
        q('DELETE FROM intentos_login WHERE id = ?', [$id]);
        return null;
    }
    return $n;
}

function huella_respaldo(string $codigo): string
{
    return hash_hmac('sha256', $codigo, llave_2fa('respaldo'));
}

/** Crea códigos nuevos (los anteriores dejan de servir) y los regresa para mostrarlos una sola vez. */
function nuevos_codigos_respaldo(int $uid): array
{
    q('DELETE FROM codigos_respaldo WHERE usuario_id = ?', [$uid]);
    $r = [];
    while (count($r) < CODIGOS_RESPALDO) {
        $c = substr(a_base32(random_bytes(7)), 0, 10);
        if (isset($r[$c])) continue;
        q('INSERT INTO codigos_respaldo (usuario_id, huella) VALUES (?,?)', [$uid, huella_respaldo($c)]);
        $r[$c] = substr($c, 0, 5) . '-' . substr($c, 5);
    }
    return array_values($r);
}

/**
 * Revisa el código de la app o uno de respaldo y lo gasta: ninguno sirve dos veces.
 * Regresa 'app', 'respaldo' o null si no es válido.
 */
function gastar_codigo(int $uid, string $texto): ?string
{
    $c = strtoupper(preg_replace('/[\s\-]+/', '', $texto));
    if (preg_match('/^\d{6}$/D', $c)) {
        $u = fila('SELECT totp_secreto, totp_ultimo FROM usuarios WHERE id = ?', [$uid]);
        if (!$u || $u['totp_secreto'] === null) return null;
        $secreto = descifrar_secreto($u['totp_secreto'], $uid);
        if ($secreto === null) throw new RuntimeException('No se puede leer la verificación en 2 pasos: la llave_2fa de config.php cambió. Vuelve a poner la anterior.');
        $paso = paso_totp($secreto, $c, (int)$u['totp_ultimo']);
        // Dos peticiones al mismo tiempo con el mismo código: solo una gana.
        return $paso !== null && q('UPDATE usuarios SET totp_ultimo = ? WHERE id = ? AND totp_ultimo < ?', [$paso, $uid, $paso])->rowCount() === 1 ? 'app' : null;
    }
    if (preg_match('/^[A-Z2-7]{10}$/D', $c)) {
        return q('DELETE FROM codigos_respaldo WHERE usuario_id = ? AND huella = ?', [$uid, huella_respaldo($c)])->rowCount() === 1 ? 'respaldo' : null;
    }
    return null;
}

/** Abre la sesión. $dos_pasos = la persona ya comprobó su código (sin eso un administrador no entra: ver usuario()). */
function abrir_sesion(array $u, bool $dos_pasos): void
{
    session_regenerate_id(true);
    $_SESSION = ['ultimo_uso' => time()]; // nada de quien usó antes este navegador
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['sesion'] = (int)$u['sesion'];
    $_SESSION['dos_pasos'] = $dos_pasos;
    q("INSERT INTO bitacora (usuario_id, usuario, accion, entidad, ip) VALUES (?, ?, 'entrar', 'sesion', ?)", [$u['id'], $u['usuario'], ip_cliente()]);
}

/** Acaba de entrar con un código de respaldo (dura 10 minutos). */
function entro_con_respaldo(): bool
{
    return ($_SESSION['con_respaldo'] ?? 0) > time();
}

/** Quién está a media verificación (ya puso su contraseña), o null si no hay nadie o tardó demasiado. */
function usuario_por_verificar(): ?array
{
    $v = $_SESSION['verificar'] ?? null;
    if (!$v || time() > $v['hasta']) { unset($_SESSION['verificar']); return null; }
    return fila('SELECT id, nombre, usuario, rol, sesion, totp_secreto FROM usuarios WHERE id = ? AND activo = 1 AND sesion = ?', [$v['uid'], $v['sesion']]);
}

/** $configurar = enlazar un celular aunque ya tenga uno. */
function pedir_verificacion(int $uid, int $sesion, bool $configurar = false): void
{
    $_SESSION['verificar'] = ['uid' => $uid, 'sesion' => $sesion, 'hasta' => time() + MINUTOS_VERIFICAR * 60, 'configurar' => $configurar];
}
