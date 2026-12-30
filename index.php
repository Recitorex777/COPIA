<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$p = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'inicio'));

// Cualquier PDOException que llegue hasta aquí: error_log con la pantalla y el SQLSTATE, y "Intenta de nuevo" (503).
$nivel_buffer = ob_get_level();
set_exception_handler(function (Throwable $ex) use ($p, $nivel_buffer) {
    if ($ex instanceof PDOException) { manejar_error_bd($ex, $p, str_starts_with($p, 'api_'), $nivel_buffer); return; }
    error_log('Pantalla ' . $p . ': ' . get_class($ex) . ' · ' . $ex->getMessage() . ' en ' . $ex->getFile() . ':' . $ex->getLine());
    while (ob_get_level() > $nivel_buffer) ob_end_clean();
    if (!headers_sent()) http_response_code(500);
    echo 'Ocurrió un error. Intenta de nuevo.';
});

// Reportes de la política de contenido: los manda el navegador solo, sin sesión ni token.
if ($p === 'api_csp') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') recibir_reporte_csp((string)file_get_contents('php://input', false, null, 0, 16384));
    http_response_code(204);
    exit;
}

// Cabeceras de seguridad
enviar_csp();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Permissions-Policy: camera=(self)");
$es_api = str_starts_with($p, 'api_');

// El fetch periódico de contadores no cuenta como uso de la pantalla (si no, nunca se cerraría por inactividad).
iniciar_sesion($p !== 'api_contadores');

$metodo = $_SERVER['REQUEST_METHOD'];
if ($metodo === 'POST') {
    validar_csrf();
    $_POST = normalizar_mayusculas($_POST);   // todo el texto libre se guarda en mayúsculas (helpers.php)
}

// Primera vez: si no hay usuarios (y config.php trae llave_instalacion), se crea el administrador.
if ($p !== 'primer_admin' && primer_admin_disponible()) redirigir('?p=primer_admin');

$publicas = ['login', 'primer_admin'];
if (!in_array($p, $publicas, true) && !usuario()) {
    // Las pantallas que llaman por fetch reciben JSON y mandan a la entrada (app.js).
    if ($es_api) json_respuesta(['sesion' => 'cerrada', 'error' => 'Tu sesión se cerró. Vuelve a entrar.'], 401);
    redirigir('?p=login');
}

// Administrador y Admin CFO sin verificación en dos pasos: solo pueden abrir la pantalla para activarla.
if (($u_actual = usuario()) && debe_activar_dos_pasos($u_actual, $p)) {
    if ($es_api) json_respuesta(['error' => 'Activa la verificación en dos pasos.'], 403);
    redirigir('?p=dos_pasos');
}

require APP_DIR . '/controladores.php';

$fn = 'pagina_' . $p;
if (!function_exists($fn)) {
    http_response_code(404);
    vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Esa página no existe.']);
    exit;
}
$fn($metodo);
