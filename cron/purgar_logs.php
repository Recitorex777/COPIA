<?php
// Limpieza nocturna: borra el registro de llamadas de más de 30 días, el conteo por minuto de la API de más de 1 día y el cupo de llamadas a ML de más de 1 hora. Cada noche (2:00 a.m. Chihuahua = 8:00 UTC).
// Eventos recibidos: se borran los hechos o ignorados de más de retencion_eventos_dias (14 de fábrica); los
// pendientes y los que tienen error se quedan. Las ventas ya quedaron en su tabla.
//   Hostinger (tipo PHP): domains/inventario.xtremechiwas.com/public_html/cron/purgar_logs.php
declare(strict_types=1);
require __DIR__ . '/_comun.php';

iniciar_cron('purgar_logs', false);
$n = 0;
do {
    $borrados = q('DELETE FROM log_integracion WHERE creado < NOW() - INTERVAL 30 DAY LIMIT 5000')->rowCount();
    $n += $borrados;
} while ($borrados > 0 && tiempo_cron() > 3);
printf("Registro de llamadas: %d renglones borrados\n", $n);
printf("Eventos viejos (hechos o ignorados): %d borrados\n", purgar_eventos_viejos(max(1.0, min(20.0, tiempo_cron() - 15))));
printf("Bitácora: %d renglones sellados\n", sellar_bitacora(2, max(1.0, min(5.0, tiempo_cron() - 10))));
// Conteo por minuto de la API: solo sirve para el límite de 60 por minuto.
$m = q('DELETE FROM api_uso WHERE minuto < NOW() - INTERVAL 1 DAY')->rowCount();
printf("Uso de la API: %d renglones borrados\n", $m);
// Freno de llamadas a ML (012): solo cuenta el segundo en curso; lo de más de 1 hora sobra.
printf("Cupo de llamadas a ML: %d renglones borrados\n", ml_purgar_cupo());
// Conteo de avisos de ML por IP (018): solo sirve para el límite por minuto.
printf("Avisos de ML por IP: %d renglones borrados\n", purgar_avisos_ip());
// Copias locales de las fotos de evidencia de más de N días (Ajustes → Telegram), códigos y sesiones vencidas del bot.
printf("Copias locales de evidencias borradas: %d\n", purgar_copias_evidencias());
// Llaves de API que vencen en 15 días o menos (018): aviso en Integraciones → Avisos.
printf("Avisos de llaves de API por vencer: %d\n", avisar_llaves_por_vencer());
