<?php
// Pruebas 81 a 84 y 123 a 125: freno de llamadas a Mercado Libre compartido entre procesos (012) y por familia (017). Con reloj virtual:
// dormir() en pruebas no duerme, adelanta ml_ahora().
declare(strict_types=1);

/** Otra conexión a la base, como la de otro proceso (otro cron corriendo al mismo tiempo). */
function otra_conexion_prueba(): PDO
{
    $c = config('db');
    return new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
}

prueba('81 · Freno compartido: dos procesos (dos conexiones) no pasan juntos de N llamadas en el mismo segundo', function () {
    guardar_ajuste('ml_llamadas_por_segundo', '5');
    olvidar_caches();
    $procesos = [db(), otra_conexion_prueba()];
    $por_segundo = [];
    for ($i = 0; $i < 24; $i++) {
        ml_esperar_turno($procesos[$i % 2]);   // se turnan, como dos crons a la vez
        $s = (int)floor(ml_ahora());
        $por_segundo[$s] = ($por_segundo[$s] ?? 0) + 1;
    }
    afirmar(max($por_segundo) <= 5, 'Nunca más de 5 en un segundo (' . json_encode(array_values($por_segundo)) . ')');
    igual(24, array_sum($por_segundo), 'Todas pasaron, ninguna se perdió');
    afirmar(count($por_segundo) >= 5, 'Repartidas en al menos 5 segundos');
    afirmar((int)valor('SELECT MAX(llamadas) FROM ml_cupo_llamadas') >= 5, 'El conteo vive en la base (los dos procesos suman en la misma fila)');
});

prueba('82 · Un 429 con Retry-After: 3 pausa a su familia en toda la app: el siguiente intento de OTRO proceso a esa familia espera', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("DELETE FROM ajustes_app WHERE clave LIKE 'ml_pausa_hasta%' OR clave LIKE 'ml_429:%'");
    ml_falso_fallar('GET', '/users/me', 429, 1, 0, '3');
    $t0 = ml_ahora();
    $r = ml_llamar(1, 'GET', '/users/me', null, 'APP_USR-prueba');
    igual(429, $r['http'], 'ML respondió 429');
    afirmar(abs(ml_pausa_hasta(null, 'users') - ($t0 + 3)) < 0.5, 'Pausa de la familia users guardada en ajustes_app (ahora + 3 s)');
    igual(0.0, ml_pausa_hasta(), 'Un solo 429 no pausa a toda la app');
    $otro = otra_conexion_prueba();
    $antes = ml_ahora();
    ml_esperar_turno($otro, 'users');
    afirmar(ml_ahora() >= $t0 + 3, 'El otro proceso esperó a que pasara la pausa (' . round(ml_ahora() - $antes, 2) . ' s)');
    igual(1, (int)$otro->query("SELECT COUNT(*) FROM ajustes_app WHERE clave = 'ml_pausa_hasta:users'")->fetchColumn(), 'Una sola clave de pausa por familia');
    // Una pausa más corta no acorta la que ya hay (global o de familia).
    ml_pausar(30.0);
    $larga = ml_pausa_hasta();
    ml_pausar(1.0);
    igual($larga, ml_pausa_hasta(), 'La pausa global más larga se respeta');
    ml_pausar(30.0, null, 'items');
    $larga = ml_pausa_hasta(null, 'items');
    ml_pausar(1.0, null, 'items');
    igual($larga, ml_pausa_hasta(null, 'items'), 'La pausa de familia más larga se respeta');
    // El backoff y los 5 reintentos siguen: con el 429 pasajero, ml_api llega a la respuesta buena.
    q("UPDATE ajustes_app SET valor = '0' WHERE clave LIKE 'ml_pausa_hasta%'");
    ml_falso_fallar('GET', '/users/me', 429, 2, 0, '2');
    $r = ml_api(1, 'GET', '/users/me');
    igual(200, $r['http'], 'Reintenta y responde');
    igual(3, count(llamadas_ml('GET', '/users/me')) - 1, 'Dos 429 y la buena');
});

prueba('83 · La limpieza borra el cupo de más de 1 hora y deja el reciente', function () {
    $ahora = (int)floor(ml_ahora());
    q('INSERT INTO ml_cupo_llamadas (segundo, llamadas) VALUES (?, 3), (?, 2), (?, 1)', [$ahora - 7200, $ahora - 3601, $ahora - 10]);
    igual(2, ml_purgar_cupo(), 'Borra las dos viejas');
    igual([$ahora - 10], array_map('intval', array_column(filas('SELECT segundo FROM ml_cupo_llamadas'), 'segundo')), 'Queda la reciente');
});

prueba('84 · Con 1 llamada por segundo, cada llamada cae en su propio segundo; el ajuste se limita a 1–20', function () {
    guardar_ajuste('ml_llamadas_por_segundo', '1');
    olvidar_caches();
    $segundos = [];
    for ($i = 0; $i < 4; $i++) { ml_esperar_turno(); $segundos[] = (int)floor(ml_ahora()); }
    igual(4, count(array_unique($segundos)), 'Cuatro llamadas, cuatro segundos distintos');
    igual([1, 1, 1], array_map(fn($a, $b) => $b - $a, array_slice($segundos, 0, 3), array_slice($segundos, 1)), 'Espaciadas un segundo');
    foreach (['0' => 1, '50' => 20, '7' => 7] as $v => $esperado) {
        guardar_ajuste('ml_llamadas_por_segundo', (string)$v);
        olvidar_caches();
        igual($esperado, ml_llamadas_por_segundo(), "Ajuste $v → $esperado");
    }
});

prueba('123 · Un 429 en /post-purchase/… no frena una llamada a /orders/…: cada familia lleva su propia pausa', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("DELETE FROM ajustes_app WHERE clave LIKE 'ml_pausa_hasta%' OR clave LIKE 'ml_429:%'");
    igual(['post-purchase', 'orders', 'shipments', 'items', 'items', 'users', 'otros', 'otros'],
        array_map('ml_familia', ['/post-purchase/v2/claims/1/returns', '/orders/search?seller=1', '/shipments/9/sla', '/items/bulk?ids=MLM1', '/items',
                                 '/users/me', '/questions/search?item=MLM1', '/orders_v2']), 'Familia de cada ruta');
    ml_falso_fallar('GET', '/post-purchase/v1/claims/77', 429, 1, 0, '30');
    $t0 = ml_ahora();
    igual(429, ml_llamar(1, 'GET', '/post-purchase/v1/claims/77', null, 'APP_USR-prueba')['http'], 'Posventa recibe 429');
    $otro = otra_conexion_prueba();
    $t = ml_ahora();
    ml_esperar_turno($otro, 'orders');
    afirmar(ml_ahora() - $t < 1.5, 'Órdenes pasa sin esperar la pausa de posventa (' . round(ml_ahora() - $t, 2) . ' s)');
    afirmar(!in_array(ml_llamar(1, 'GET', '/orders/search?seller=111', null, 'APP_USR-prueba')['http'], [0, 429], true), 'Y la llamada a órdenes sale');
    ml_esperar_turno($otro, 'post-purchase');
    afirmar(ml_ahora() >= $t0 + 30, 'Posventa sí espera su pausa');
});

prueba('124 · Tres familias con 429 en 10 s pausan a toda la app; dos, o tres repartidas en más tiempo, no', function () {
    q("DELETE FROM ajustes_app WHERE clave LIKE 'ml_pausa_hasta%' OR clave LIKE 'ml_429:%'");
    ml_registrar_429('orders', 5.0);
    ml_registrar_429('items', 5.0);
    igual(0.0, ml_pausa_hasta(), 'Dos familias: sin pausa global');
    dormir(11.0);
    ml_registrar_429('shipments', 5.0);
    igual(0.0, ml_pausa_hasta(), 'La tercera llega después de 10 s de la primera: sin pausa global');
    ml_registrar_429('users', 5.0);
    igual(0.0, ml_pausa_hasta(), 'Las de hace 11 s ya no cuentan: solo shipments y users');
    ml_registrar_429('post-purchase', 5.0);
    afirmar(ml_pausa_hasta() > ml_ahora(), 'Tres familias en 10 s (shipments, users, post-purchase): toda la app en pausa');
    $t = ml_ahora();
    ml_esperar_turno(null, 'otros');
    afirmar(ml_ahora() >= $t + 4.5, 'Con pausa global, hasta "otros" espera');
});

prueba('125 · El cupo propio de post-purchase (1 de fábrica) se respeta aunque el global sea mayor; un ajuste lo cambia o lo quita', function () {
    q("DELETE FROM ajustes_app WHERE clave LIKE 'ml_pausa_hasta%' OR clave LIKE 'ml_429:%' OR clave LIKE 'ml_llamadas_por_segundo:%'");
    guardar_ajuste('ml_llamadas_por_segundo', '5');
    olvidar_caches();
    igual(1, ml_llamadas_por_segundo_familia('post-purchase'), 'Posventa trae 1 por segundo de fábrica');
    igual(null, ml_llamadas_por_segundo_familia('orders'), 'Órdenes no tiene cupo propio');
    $segundos = function (string $familia, int $n) {
        $s = [];
        for ($i = 0; $i < $n; $i++) { ml_esperar_turno(null, $familia); $s[] = (int)floor(ml_ahora()); }
        return $s;
    };
    igual(4, count(array_unique($segundos('post-purchase', 4))), 'Cuatro de posventa: cuatro segundos distintos');
    dormir(1.0);
    afirmar(count(array_unique($segundos('orders', 5))) <= 2, 'Cinco de órdenes caben en el mismo segundo (o dos)');
    guardar_ajuste('ml_llamadas_por_segundo:post-purchase', '2');
    olvidar_caches();
    dormir(1.0);
    $s = $segundos('post-purchase', 4);
    afirmar(max(array_count_values($s)) <= 2 && count(array_unique($s)) >= 2, 'Con ajuste 2: nunca más de 2 por segundo (' . json_encode($s) . ')');
    guardar_ajuste('ml_llamadas_por_segundo:post-purchase', '0');
    olvidar_caches();
    igual(null, ml_llamadas_por_segundo_familia('post-purchase'), 'Con 0 se queda solo con el cupo global');
    q("DELETE FROM ajustes_app WHERE clave LIKE 'ml_llamadas_por_segundo:%'");
    olvidar_caches();
});
