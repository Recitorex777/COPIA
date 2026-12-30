<?php
// Cambia la llave de cifrado de los secretos (tokens de ML, llaves de Woo, verificación en dos pasos).
// Solo desde la línea de comandos. Pasos:
//   1. Genera la llave nueva:      php -r "echo base64_encode(random_bytes(32));"
//   2. En config.php: pon la actual como 'llave_cifrado_anterior' y la nueva como 'llave_cifrado'.
//      (Mientras tanto todo sigue funcionando: descifrar() prueba la nueva y luego la anterior.)
//   3. Corre:                       php herramientas/rotar_llave.php
//   4. Si dice 0 errores, quita 'llave_cifrado_anterior' de config.php. Guarda la llave nueva fuera del servidor.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

llave_cifrado();   // falla claro si la llave nueva falta o está mal
if (llave_cifrado_anterior() === null) echo "Aviso: no hay llave_cifrado_anterior en config.php; solo se revisa que todo abra con la nueva.\n";
$r = rotar_secretos();
printf("Secretos cifrados de nuevo con la llave nueva: %d · ya estaban con la nueva: %d · no abren con ninguna: %d\n", $r['cambiados'], $r['ya_nuevos'], $r['errores']);
if ($r['errores']) {
    echo "Hay secretos que no abren: esas cuentas o tiendas hay que volver a conectarlas. No quites la llave anterior todavía.\n";
    exit(1);
}
echo "Listo. Ya puedes quitar 'llave_cifrado_anterior' de config.php.\n";
if ($r['cambiados']) bitacora('configuracion', "Se cambió la llave de cifrado: {$r['cambiados']} secretos cifrados de nuevo (herramientas/rotar_llave.php)", 'configuracion');
