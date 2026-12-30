<?php
declare(strict_types=1);

/* ---------- Verificación en dos pasos (TOTP, RFC 6238) ----------
   - Códigos de 6 dígitos que cambian cada 30 s, con HMAC-SHA1: los dan Google Authenticator, Microsoft
     Authenticator, 1Password, etc. En PHP puro, sin librerías.
   - El secreto (20 bytes) se guarda cifrado con cifrar() en usuarios.totp_secreto_cifrado (018). Mientras se
     activa, vive solo en la sesión; se guarda cuando el usuario escribe un código bueno.
   - 8 códigos de respaldo de un solo uso, guardados como hash (usuarios_codigos_respaldo).
   - OPCIONAL de fábrica (ajustes_app.dos_pasos_obligatorio = 0). Con el ajuste en 1, que solo cambia el
     administrador principal en Menú → Configuración, es obligatoria para Administrador y Admin CFO: sin
     activarla, al entrar solo pueden abrir ?p=dos_pasos. Quien ya la activó la sigue usando aunque el ajuste esté
     en 0: el login pide el código siempre que totp_secreto_cifrado no esté vacío.
   - Cualquiera puede activarla de forma voluntaria y desactivarla con su contraseña y un código.
   - Un código ya usado no vale otra vez (totp_ultimo_paso), y el segundo paso usa el mismo bloqueo por
     intentos que la contraseña (entrada_bloqueada / registrar_fallo_entrada). */

const TOTP_PERIODO = 30;
const TOTP_DIGITOS = 6;
const TOTP_VENTANA = 1;            // acepta el código anterior y el siguiente (relojes un poco desfasados)
const CODIGOS_RESPALDO = 8;
const ALFABETO_BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
const PAGINAS_SIN_DOS_PASOS = ['dos_pasos', 'salir'];

function base32_codificar(string $bin): string
{
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $grupo) $out .= ALFABETO_BASE32[bindec(str_pad($grupo, 5, '0'))];
    return $out;
}

function base32_decodificar(string $txt): string
{
    $txt = strtoupper(preg_replace('/[\s=-]/', '', $txt));
    $bits = '';
    foreach (str_split($txt) as $c) {
        $v = strpos(ALFABETO_BASE32, $c);
        if ($v === false) throw new RuntimeException('Clave en base32 no válida.');
        $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

/** Código TOTP de $secreto (binario) para el paso $paso (= floor(tiempo / 30)). */
function totp_codigo(string $secreto, int $paso, int $digitos = TOTP_DIGITOS): string
{
    $hmac = hash_hmac('sha1', pack('N2', intdiv($paso, 4294967296), $paso % 4294967296), $secreto, true);
    $o = ord($hmac[19]) & 0x0F;
    $n = ((ord($hmac[$o]) & 0x7F) << 24) | (ord($hmac[$o + 1]) << 16) | (ord($hmac[$o + 2]) << 8) | ord($hmac[$o + 3]);
    return str_pad((string)($n % (10 ** $digitos)), $digitos, '0', STR_PAD_LEFT);
}

function totp_paso_actual(?int $ahora = null): int
{
    return intdiv($ahora ?? time(), TOTP_PERIODO);
}

/** Paso del código si es válido dentro de la ventana (y posterior a $ultimo_usado); null si no. */
function totp_verificar(string $secreto, string $codigo, ?int $ultimo_usado = null, ?int $ahora = null): ?int
{
    $codigo = preg_replace('/\D/', '', $codigo);
    if (strlen($codigo) !== TOTP_DIGITOS) return null;
    $actual = totp_paso_actual($ahora);
    for ($d = -TOTP_VENTANA; $d <= TOTP_VENTANA; $d++) {
        $paso = $actual + $d;
        if ($ultimo_usado !== null && $paso <= $ultimo_usado) continue;
        if (hash_equals(totp_codigo($secreto, $paso), $codigo)) return $paso;
    }
    return null;
}

/** otpauth:// para las apps de códigos (el celular lo abre directo). */
function totp_uri(string $secreto_b32, string $cuenta): string
{
    $emisor = sistema_nombre();
    return 'otpauth://totp/' . rawurlencode($emisor . ':' . $cuenta) . '?' . http_build_query(
        ['secret' => $secreto_b32, 'issuer' => $emisor, 'algorithm' => 'SHA1', 'digits' => TOTP_DIGITOS, 'period' => TOTP_PERIODO], '', '&', PHP_QUERY_RFC3986);
}

/* ---------- Estado por usuario ---------- */

/** ¿El usuario tiene la verificación en dos pasos activa? */
function dos_pasos_activo(int $usuario_id): bool
{
    try {
        return (string)valor('SELECT totp_secreto_cifrado FROM usuarios WHERE id = ?', [$usuario_id]) !== '';
    } catch (PDOException $ex) {
        if ($ex->getCode() === '42S22') return false;   // sin la migración 018
        throw $ex;
    }
}

/** ¿Está encendido "Exigir verificación en dos pasos a los administradores"? Apagado (0) de fábrica. */
function dos_pasos_exigida(): bool
{
    return (string)ajuste_app('dos_pasos_obligatorio', '0') === '1';
}

/** ¿Este usuario debe tenerla? Solo con el ajuste encendido, y solo Administrador y Admin CFO. */
function dos_pasos_obligatorio(array $u): bool
{
    return dos_pasos_exigida() && in_array((string)($u['rol'] ?? ''), ROLES_ADMIN, true) && !isset($u['permisos']);   // las llaves de API no
}

/** El principal enciende o apaga la obligación para administradores. Pide su contraseña; bitácora y Telegram. */
function cambiar_exigir_dos_pasos(bool $exigir, array $quien): bool
{
    if (!es_admin_principal((int)$quien['id'])) throw new RuntimeException('Solo el administrador principal puede cambiar si se exige la verificación en dos pasos.');
    if ($exigir === dos_pasos_exigida()) return false;
    exigir_reautenticacion($quien, ($exigir ? 'exigir' : 'dejar de exigir') . ' la verificación en dos pasos a los administradores');
    guardar_ajuste('dos_pasos_obligatorio', $exigir ? '1' : '0');
    $txt = $exigir ? 'encendió: ahora se exige la verificación en dos pasos a los administradores' : 'apagó la verificación en dos pasos obligatoria para administradores (quien ya la tiene la sigue usando)';
    bitacora('configuracion', $quien['nombre'] . ' ' . $txt, 'configuracion');
    avisar_alto_impacto($quien, $txt . '.');
    return true;
}

/** ¿Hay que mandarlo a activar la verificación antes de abrir $pagina? */
function debe_activar_dos_pasos(array $u, string $pagina): bool
{
    if (in_array($pagina, PAGINAS_SIN_DOS_PASOS, true) || !dos_pasos_obligatorio($u)) return false;
    if (!columna_existe('usuarios', 'totp_secreto_cifrado')) return false;   // sin la migración 018 no se exige
    return !dos_pasos_activo((int)$u['id']);
}

/** ¿Existe la columna? (para que el código funcione antes de correr una migración). Con caché por petición. */
function columna_existe(string $tabla, string $columna): bool
{
    $k = "$tabla.$columna";
    if (!isset($GLOBALS['__columnas'][$k])) {
        $GLOBALS['__columnas'][$k] = (bool)valor('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$tabla, $columna]);
    }
    return $GLOBALS['__columnas'][$k];
}

/* ---------- Activar ---------- */

/** Secreto nuevo (binario de 20 bytes) para empezar a activar. */
function totp_secreto_nuevo(): string
{
    return random_bytes(20);
}

/**
 * Activa la verificación: revisa el código contra el secreto propuesto, guarda el secreto cifrado y crea
 * códigos de respaldo nuevos. Regresa los 8 códigos de respaldo en claro (única vez que se ven).
 */
function activar_dos_pasos(int $usuario_id, string $secreto, string $codigo): array
{
    $paso = totp_verificar($secreto, $codigo);
    if ($paso === null) throw new RuntimeException('Ese código no coincide. Revisa que la hora del celular esté bien y escribe el código que se ve ahora.');
    $codigos = [];
    db()->beginTransaction();
    try {
        q('UPDATE usuarios SET totp_secreto_cifrado = ?, totp_ultimo_paso = ? WHERE id = ?', [cifrar($secreto), $paso, $usuario_id]);
        q('DELETE FROM usuarios_codigos_respaldo WHERE usuario_id = ?', [$usuario_id]);
        for ($i = 0; $i < CODIGOS_RESPALDO; $i++) {
            $c = strtoupper(substr(base32_codificar(random_bytes(10)), 0, 10));
            $codigos[] = substr($c, 0, 5) . '-' . substr($c, 5);
            q('INSERT INTO usuarios_codigos_respaldo (usuario_id, hash) VALUES (?, ?)', [$usuario_id, hash_codigo_respaldo($c)]);
        }
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }
    bitacora('usuario_cambio', usuario_nombre($usuario_id) . ' activó la verificación en dos pasos', 'usuario', $usuario_id);
    return $codigos;
}

/** El principal quita la verificación de otra cuenta (celular perdido). Si es obligatoria, al entrar tendrá que activarla de nuevo. */
function quitar_dos_pasos(int $usuario_id, array $quien): void
{
    if (!es_admin_principal((int)$quien['id'])) throw new RuntimeException('Solo el administrador principal puede quitar la verificación en dos pasos de una cuenta.');
    q('UPDATE usuarios SET totp_secreto_cifrado = NULL, totp_ultimo_paso = NULL WHERE id = ?', [$usuario_id]);
    q('DELETE FROM usuarios_codigos_respaldo WHERE usuario_id = ?', [$usuario_id]);
    cerrar_sesiones_de_usuario($usuario_id, (int)$quien['id']);
    bitacora('usuario_cambio', $quien['nombre'] . ' quitó la verificación en dos pasos de ' . usuario_nombre($usuario_id), 'usuario', $usuario_id);
}

/**
 * El propio usuario la desactiva: pide su contraseña (siempre, aunque la haya confirmado hace poco) y un código
 * válido de la app o uno de respaldo. Borra el secreto y los códigos de respaldo; queda en la bitácora.
 */
function desactivar_dos_pasos(array $u, string $pass, string $codigo, string $ip): void
{
    $uid = (int)$u['id'];
    if (!dos_pasos_activo($uid)) throw new RuntimeException('La verificación en dos pasos no está activa.');
    if (dos_pasos_obligatorio($u)) throw new RuntimeException('Es obligatoria para administradores: no se puede desactivar. Puedes cambiar de celular.');
    unset($_SESSION['reauth']);   // la contraseña se pide aquí siempre
    exigir_reautenticacion($u, 'desactivar la verificación en dos pasos', ['confirmar_pass' => $pass]);
    if (trim($codigo) === '') throw new RuntimeException('Escribe el código de la app (o uno de respaldo).');
    if ($error = verificar_segundo_paso($uid, $codigo, $ip)) throw new RuntimeException($error);
    q('UPDATE usuarios SET totp_secreto_cifrado = NULL, totp_ultimo_paso = NULL WHERE id = ?', [$uid]);
    q('DELETE FROM usuarios_codigos_respaldo WHERE usuario_id = ?', [$uid]);
    bitacora('usuario_cambio', usuario_nombre($uid) . ' desactivó su verificación en dos pasos', 'usuario', $uid);
    avisar_alto_impacto($u, 'desactivó su verificación en dos pasos.');
}

function hash_codigo_respaldo(string $codigo): string
{
    return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codigo)));
}

/* ---------- Segundo paso al entrar ---------- */

/**
 * Revisa el código del segundo paso (de la app o de respaldo). Usa el mismo bloqueo que la contraseña.
 * Regresa null si es bueno, o el mensaje de error.
 */
function verificar_segundo_paso(int $usuario_id, string $codigo, string $ip): ?string
{
    $u = fila('SELECT usuario, totp_secreto_cifrado, totp_ultimo_paso FROM usuarios WHERE id = ? AND activo = 1', [$usuario_id]);
    if (!$u || (string)$u['totp_secreto_cifrado'] === '') return 'Vuelve a entrar.';
    if ($bloqueo = entrada_bloqueada((string)$u['usuario'], $ip)) return $bloqueo;
    $limpio = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codigo));
    if (preg_match('/^\d{6}$/', $limpio)) {
        $paso = totp_verificar(descifrar((string)$u['totp_secreto_cifrado']), $limpio, $u['totp_ultimo_paso'] !== null ? (int)$u['totp_ultimo_paso'] : null);
        if ($paso !== null) {
            q('UPDATE usuarios SET totp_ultimo_paso = ? WHERE id = ?', [$paso, $usuario_id]);
            return null;
        }
    } elseif (strlen($limpio) === 10) {
        $usado = q('UPDATE usuarios_codigos_respaldo SET usado = NOW() WHERE usuario_id = ? AND hash = ? AND usado IS NULL',
            [$usuario_id, hash_codigo_respaldo($limpio)])->rowCount();
        if ($usado) {
            $quedan = (int)valor('SELECT COUNT(*) FROM usuarios_codigos_respaldo WHERE usuario_id = ? AND usado IS NULL', [$usuario_id]);
            bitacora('acceso', usuario_nombre($usuario_id) . " entró con un código de respaldo (le quedan $quedan)", 'usuario', $usuario_id, $usuario_id);
            return null;
        }
    }
    registrar_fallo_entrada((string)$u['usuario'], $ip);
    bitacora('acceso_fallido', 'Código de verificación incorrecto para ' . usuario_nombre($usuario_id), 'usuario', $usuario_id, null);
    return 'Ese código no es correcto o ya se usó.';
}

function codigos_respaldo_restantes(int $usuario_id): int
{
    return (int)valor('SELECT COUNT(*) FROM usuarios_codigos_respaldo WHERE usuario_id = ? AND usado IS NULL', [$usuario_id]);
}
