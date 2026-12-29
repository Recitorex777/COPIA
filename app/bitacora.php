<?php
declare(strict_types=1);

const ACCIONES_BITACORA = [
    'crear' => 'Creó', 'editar' => 'Editó', 'baja' => 'Dio de baja', 'reactivar' => 'Reactivó', 'borrar' => 'Borró',
    'clave' => 'Cambió contraseña', 'atender' => 'Atendió', 'importar' => 'Importó', 'exportar' => 'Exportó',
    'entrar' => 'Entró', 'bloqueo' => 'Acceso bloqueado',
];

const ENTIDADES_BITACORA = [
    'producto' => 'Producto', 'codigo' => 'Código', 'kit' => 'Kit', 'usuario' => 'Usuario', 'regla' => 'Regla de alerta',
    'alerta' => 'Alerta', 'ajustes' => 'Ajustes de cálculo', 'inventario' => 'Inventario', 'historial' => 'Historial', 'sesion' => 'Sesión',
];

/**
 * Anota un cambio. $antes y $despues son [campo => valor]; solo se guardan los campos que cambiaron.
 * Si se dan los dos y nada cambió, no anota. Debe llamarse en la misma transacción que el cambio.
 * Nunca se le pasan contraseñas.
 */
function bitacora(string $accion, string $entidad, ?int $entidad_id, string $descripcion, array $antes = [], array $despues = [], ?string $quien = null): void
{
    $cambios = [];
    foreach (array_keys($antes + $despues) as $campo) {
        $a = isset($antes[$campo]) ? (string)$antes[$campo] : null;
        $d = isset($despues[$campo]) ? (string)$despues[$campo] : null;
        if ($a !== $d) $cambios[$campo] = [$a, $d];
    }
    if ($antes && $despues && !$cambios) return;
    $u = $quien === null ? usuario() : null;
    q('INSERT INTO bitacora (usuario_id, usuario, accion, entidad, entidad_id, descripcion, cambios, ip) VALUES (?,?,?,?,?,?,?,?)', [
        $u['id'] ?? null, mb_substr($quien ?? ($u['usuario'] ?? ''), 0, 50), $accion, $entidad, $entidad_id,
        mb_substr(mb_scrub($descripcion), 0, 255), $cambios ? json_encode($cambios, JSON_UNESCAPED_UNICODE) : null, ip_cliente(),
    ]);
}
