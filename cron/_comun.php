<?php
// Arranque común de los cron de integraciones (7.10).
//  - Corren SOLO por línea de comandos (cron de Hostinger, tipo PHP). Por URL responden 403: una llave en la URL
//    queda en registros del CDN y del servidor. Si algún día hace falta por URL, que sea con el encabezado
//    X-Cron-Llave, nunca con ?llave=.
//  - Toman un candado (GET_LOCK) para no encimarse con otra ejecución del mismo cron.
//  - Escriben un "latido" en ajustes_app (cron_<nombre>_ultimo): Integraciones avisa si se detiene.
//  - Terminan antes de 50 segundos para no traslaparse con la siguiente vuelta.
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

/** Prepara el cron. Regresa los segundos que le quedan para trabajar. */
function iniciar_cron(string $nombre, bool $requiere_integraciones = true): float
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Los cron corren solo por línea de comandos.');
    }
    @set_time_limit(58);
    $GLOBALS['__cron_inicio'] = microtime(true);
    if ($requiere_integraciones && ($p = problemas_integraciones())) {
        // Sin requisitos no se trabaja, pero sí se late: Integraciones muestra el problema.
        guardar_ajuste("cron_{$nombre}_ultimo", date('Y-m-d H:i:s'));
        exit('No corre: ' . implode(' ', $p) . "\n");
    }
    if ((int)valor('SELECT GET_LOCK(?, 0)', ["inventario_cron_$nombre"]) !== 1) exit("Otro $nombre sigue corriendo.\n");
    register_shutdown_function(function () use ($nombre) {
        try { valor('SELECT RELEASE_LOCK(?)', ["inventario_cron_$nombre"]); } catch (Throwable $ex) {}
    });
    guardar_ajuste("cron_{$nombre}_ultimo", date('Y-m-d H:i:s'));
    return 50.0;
}

/** Segundos que le quedan al cron (de 50). */
function tiempo_cron(): float
{
    return max(0.0, 50.0 - (microtime(true) - ($GLOBALS['__cron_inicio'] ?? microtime(true))));
}
