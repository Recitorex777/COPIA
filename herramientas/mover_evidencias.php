<?php
// Mueve las fotos de evidencia de datos/evidencias a la carpeta de config.php ('carpeta_evidencias'),
// que debe ser una ruta absoluta FUERA de la carpeta pública (p. ej. /home/USUARIO/evidencias).
// Solo desde la línea de comandos:   php herramientas/mover_evidencias.php
// Las rutas guardadas en la base son lógicas (datos/evidencias/…) y no cambian: la app las traduce a la
// carpeta configurada. Al final revisa que cada foto registrada en la base exista en la carpeta nueva.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

$vieja = BASE_DIR . '/' . CARPETA_EVIDENCIAS;
$nueva = carpeta_evidencias_fisica();
if ($nueva === $vieja) {
    echo "Pon en config.php 'carpeta_evidencias' => '/ruta/absoluta/fuera/de/public_html' y vuelve a correrlo.\n";
    exit(1);
}
preparar_carpeta_evidencias();
$movidas = $ya = $errores = 0;
foreach (is_dir($vieja) ? scandir($vieja) : [] as $f) {
    if ($f === '.' || $f === '..' || $f === '.htaccess' || !is_file("$vieja/$f")) continue;
    if (is_file("$nueva/$f")) { $ya++; @unlink("$vieja/$f"); continue; }
    if (@rename("$vieja/$f", "$nueva/$f") || (@copy("$vieja/$f", "$nueva/$f") && @unlink("$vieja/$f"))) $movidas++;
    else { $errores++; fwrite(STDERR, "No se pudo mover $f\n"); }
}
printf("Fotos movidas: %d · ya estaban: %d · con error: %d\n", $movidas, $ya, $errores);

// Revisión: cada ruta registrada en la base debe existir en la carpeta nueva.
$faltan = 0;
$rutas = array_column(filas('SELECT ruta_local r FROM evidencias WHERE ruta_local IS NOT NULL'), 'r');
foreach (filas("SELECT fotos FROM devoluciones_ml WHERE fotos IS NOT NULL AND fotos <> ''") as $d) $rutas = array_merge($rutas, (array)(json_decode((string)$d['fotos'], true) ?: []));
foreach ($rutas as $r) {
    $a = archivo_evidencia((string)$r);
    if ($a === null || !is_file($a)) { $faltan++; if ($faltan <= 10) fwrite(STDERR, "Falta: $r\n"); }
}
printf("Rutas en la base: %d · sin archivo: %d\n", count($rutas), $faltan);
exit($errores || $faltan ? 1 : 0);
