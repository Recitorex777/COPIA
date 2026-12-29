<?php
declare(strict_types=1);

// Fallos permitidos en 15 minutos. El primero cuenta por persona Y conexión: así, quien se equivoca
// no deja fuera a los demás que comparten el internet de la bodega. Los otros dos frenan ataques
// repartidos entre muchas conexiones o muchos usuarios.
const FALLOS_PERSONA = 8;
const FALLOS_USUARIO = 40;
const FALLOS_CONEXION = 60;

/**
 * Anota un intento ANTES de revisar la contraseña (así no se saltan el límite mandando muchos a la vez).
 * Regresa cuántos lleva esa persona, o null si está bloqueada.
 */
function anotar_intento(string $usuario): ?int
{
    $ip = ip_cliente();
    q('INSERT INTO intentos_login (ip, usuario) VALUES (?,?)', [$ip, $usuario]);
    $id = (int)db()->lastInsertId();
    $n = fila(
        'SELECT SUM(ip = ? AND usuario = ?) persona, SUM(usuario = ?) usuario, SUM(ip = ?) conexion
           FROM intentos_login WHERE (ip = ? OR usuario = ?) AND creado > NOW() - INTERVAL 15 MINUTE',
        [$ip, $usuario, $usuario, $ip, $ip, $usuario]
    );
    if ($n['persona'] > FALLOS_PERSONA || $n['usuario'] > FALLOS_USUARIO || $n['conexion'] > FALLOS_CONEXION) {
        q('DELETE FROM intentos_login WHERE id = ?', [$id]); // insistir no alarga el bloqueo
        return null;
    }
    return (int)$n['persona'];
}

function olvidar_intentos(string $usuario): void
{
    q('DELETE FROM intentos_login WHERE ip = ? AND usuario = ?', [ip_cliente(), $usuario]);
}

/** Regresa por qué no sirve la contraseña, o null si está bien. */
function problema_clave(string $clave, string $usuario): ?string
{
    if (mb_strlen($clave) < 10) return 'La contraseña debe tener al menos 10 caracteres.';
    if (strlen($clave) > 72) return 'La contraseña es demasiado larga (máximo 72 caracteres).'; // tope de bcrypt
    if (ctype_digit($clave)) return 'La contraseña no puede ser solo números.';
    $c = mb_strtolower($clave);
    if (count(array_unique(mb_str_split($c))) < 5) return 'La contraseña repite muy pocos caracteres. Usa una más variada.';
    if (mb_strlen($usuario) >= 4 && str_contains($c, mb_strtolower($usuario))) return 'La contraseña no puede incluir el usuario.';
    if (preg_match('/^(contrase(ñ|n)a|password|passw0rd|qwerty|qwertyuiop|asdfghjkl|abcdefghij|administrador|admin|inventario|xtremechiwas|xtreme|chiwas|bienvenido|iloveyou|welcome|letmein)[\d\W_]*$/u', $c)) {
        return 'Esa contraseña es muy común y fácil de adivinar. Usa otra.';
    }
    return null;
}
