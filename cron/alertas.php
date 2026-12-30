<?php
// Revisión de alertas y envío de correos. Correr cada hora.
//  - Con SSH / cron de Hostinger:  php /home/USUARIO/domains/.../inventario/cron/alertas.php
//  - Solo por línea de comandos (cron de Hostinger, tipo PHP); por URL responde 403.
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Los cron corren solo por línea de comandos.');
}

@set_time_limit(300);
$inicio = microtime(true);
$r = evaluar_todas_las_alertas();
$enviadas = notificar_alertas_pendientes();
// Una vez al día: pedidos entregados ayer sin las 6 fotos de evidencia (solo con el bot de Telegram configurado).
try { avisar_evidencia_incompleta(); } catch (Throwable $ex) { error_log('Aviso de evidencias: ' . $ex->getMessage()); }
q('DELETE FROM intentos_login WHERE creado < NOW() - INTERVAL 1 DAY');
printf("Alertas revisadas: %d · notificadas por correo: %d · %.1f s\n", $r['revisadas'], $enviadas, microtime(true) - $inicio);
