<?php
// Manifiesto de despliegue: manifiesto.json con la ruta y el sha256 de cada archivo del commit actual.
// En Ajustes → Seguridad → Archivos, el administrador principal ve los archivos del servidor que no están
// en el manifiesto (sobrantes de versiones viejas) o que no coinciden (cambiados a mano o subidos a medias).
//
//   php herramientas/manifiesto.php          escribe manifiesto.json en la raíz
//   php herramientas/manifiesto.php --zip    además arma inventario-<commit>.zip (git archive + manifiesto.json)
//
// Pide el árbol limpio (sin cambios sin commit): el manifiesto describe un commit, no lo que haya a medias.
// Para probar sin commit: --permitir-cambios.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo por línea de comandos.'); }

$base = dirname(__DIR__);
$args = array_slice($argv, 1);
$git = fn(string $cmd) => trim((string)shell_exec('git -C ' . escapeshellarg($base) . " $cmd 2>/dev/null"));

$commit = $git('rev-parse HEAD');
if (!preg_match('/^[0-9a-f]{40}$/', $commit)) { fwrite(STDERR, "No es un repositorio de git (o git no está instalado).\n"); exit(1); }
if ($git('status --porcelain --untracked-files=no') !== '' && !in_array('--permitir-cambios', $args, true)) {
    fwrite(STDERR, "Hay cambios sin commit. Haz commit primero (o usa --permitir-cambios para probar).\n");
    exit(1);
}

$lista = array_filter(explode("\0", (string)shell_exec('git -C ' . escapeshellarg($base) . ' ls-files -z')), 'strlen');
$archivos = [];
foreach ($lista as $ruta) {
    if ($ruta === 'manifiesto.json') continue;
    $f = "$base/$ruta";
    if (!is_file($f) || is_link($f)) continue;   // borrado en el árbol o enlace: no va
    $archivos[$ruta] = hash_file('sha256', $f);
}
ksort($archivos, SORT_STRING);
$manifiesto = ['commit' => $commit, 'generado' => date('c'), 'archivos' => $archivos];
file_put_contents("$base/manifiesto.json", json_encode($manifiesto, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
printf("manifiesto.json: %d archivos del commit %s\n", count($archivos), substr($commit, 0, 7));

if (in_array('--zip', $args, true)) {
    $zip = "$base/inventario-" . substr($commit, 0, 7) . '.zip';
    @unlink($zip);
    shell_exec('git -C ' . escapeshellarg($base) . ' archive --format=zip -o ' . escapeshellarg($zip) . ' HEAD');
    if (!is_file($zip)) { fwrite(STDERR, "No se pudo armar el zip con git archive.\n"); exit(1); }
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($zip) !== true) { fwrite(STDERR, "No se pudo abrir el zip.\n"); exit(1); }
        $z->addFile("$base/manifiesto.json", 'manifiesto.json');
        $z->close();
    } else {
        shell_exec('cd ' . escapeshellarg($base) . ' && zip -q ' . escapeshellarg($zip) . ' manifiesto.json');
    }
    echo "Zip listo: $zip (súbelo y descomprímelo en la carpeta de la app; incluye manifiesto.json)\n";
}
