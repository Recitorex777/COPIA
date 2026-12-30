<?php
// Revisa la cadena de la bitácora (018): cada renglón lleva sha256(hash anterior | sus campos).
// Solo desde la línea de comandos:   php herramientas/verificar_bitacora.php
// Primero sella lo pendiente de más de 2 minutos; luego recorre todo y dice desde qué renglón se rompe la cadena.
// Sale con código 1 si está rota. NUNCA corrige nada.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo desde la línea de comandos.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

if (!columna_existe('bitacora', 'hash')) {
    fwrite(STDERR, "Falta la migración 018 (columna bitacora.hash).\n");
    exit(2);
}
$sellados = 0;
do { $n = sellar_bitacora(2, 20.0); $sellados += $n; } while ($n > 0 && $n % 1000 === 0);
$r = verificar_cadena_bitacora();
printf("Sellados ahora: %d · revisados: %d · con sello: %d · por sellar (los más nuevos): %d\n", $sellados, $r['revisados'], $r['sellados'], $r['sin_sellar']);
if ($r['roto_en'] !== null) {
    $f = fila('SELECT creado, tipo, detalle FROM bitacora WHERE id = ?', [$r['roto_en']]);
    printf("CADENA ROTA desde el renglón %d%s\n", $r['roto_en'], $f ? " ({$f['creado']} · {$f['tipo']}: " . mb_substr($f['detalle'], 0, 80) . ')' : ' (ya no existe: alguien lo borró)');
    echo "Ese renglón o el anterior se cambió o se borró en la base. Compara con el último CSV de Auditoría → Bitácora con hash.\n";
    exit(1);
}
echo "Cadena íntegra.\n";
