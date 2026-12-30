<?php
// Receptor de notificaciones de Mercado Libre (7.5). Punto público, mínimo, sin lógica de negocio:
//   la lógica está en ml_recibir_aviso() (app/integraciones/eventos.php): revisa que el aviso sea de nuestra
//   app (application_id), que el tema tenga procesador y el límite por IP; guarda solo los campos útiles.
// ML exige responder en menos de 500 ms. Si algo falla ANTES de guardar, responde 500 para que ML reintente.
// Sin sesión ni CSRF. Nunca se confía en el contenido: el procesador vuelve a consultar el recurso.
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(200); exit('ok'); }

$crudo = (string)file_get_contents('php://input', false, null, 0, 65536);
try {
    [$http, $id_evento] = ml_recibir_aviso($crudo, ip_cliente());
} catch (Throwable $ex) {
    error_log('ml_notificaciones: ' . $ex->getMessage());
    http_response_code(500);
    exit('error');
}

http_response_code($http);
echo $http === 429 ? 'demasiados avisos' : 'ok';
// Respuesta enviada: ahora, si se puede, se procesa al momento. El cron lo hace de todos modos si falla.
if ($id_evento && function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
    procesar_al_recibir();
}
