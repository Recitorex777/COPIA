<?php
// Precios en dos monedas, envíos, Excel, datos de la app de ML en pantalla y "Agregar perfil".
declare(strict_types=1);

/** Vista de una página GET, como la recibe el navegador. */
function pagina_html(callable $pagina, array $get = []): string
{
    $antes = $_GET;
    $_GET = $get;
    $_SERVER['REQUEST_METHOD'] ??= 'GET';
    ob_start();
    try { $pagina('GET'); } finally { $html = (string)ob_get_clean(); $_GET = $antes; }
    return $html;
}

prueba('200 · Precio en pesos o dólares: los pesos siempre quedan listos y siguen al tipo de cambio', function () {
    $u = como('admin');
    igual(['precio' => '1250.50', 'precio_usd' => null], leer_precio_producto(['precio' => '$1,250.50', 'moneda' => 'MXN'], null), 'Pesos');
    igual(['precio' => null, 'precio_usd' => '10.00'], leer_precio_producto(['precio' => '10', 'moneda' => 'USD'], null), 'Dólares sin tipo de cambio: se guardan sin pesos');
    falla(fn() => leer_precio_producto(['precio' => '10', 'moneda' => 'EUR'], null), 'Otra moneda', 'Moneda no válida');
    igual('0.00', leer_precio_producto(['precio' => '0', 'moneda' => 'MXN'], null)['precio'], '0 pesos vale (regalos)');
    falla(fn() => leer_precio_producto(['precio' => '0', 'moneda' => 'USD'], null), '0 dólares');
    foreach (['-5', 'abc', '1e5', '1.2.3', '99999999999'] as $malo) falla(fn() => leer_precio_producto(['precio' => $malo, 'moneda' => 'MXN'], null), "Precio $malo");

    $a = producto_prueba('USD-1'); $b = producto_prueba('MXN-1');
    q('UPDATE productos SET precio_usd = 10, precio = NULL WHERE id = ?', [$a]);
    igual(1, cambiar_tipo_cambio('18.5000', $u), 'Un producto en dólares');
    igual('185.00', valor('SELECT precio FROM productos WHERE id = ?', [$a]), 'Sus pesos se calcularon');
    igual('200.00', valor('SELECT precio FROM productos WHERE id = ?', [$b]), 'El que está en pesos no cambia');
    cambiar_tipo_cambio('20.0000', $u);
    igual('200.00', valor('SELECT precio FROM productos WHERE id = ?', [$a]), 'Y se recalculan');
    igual(['MXN' => 200.0, 'USD' => 10.0], en_monedas(fila('SELECT * FROM productos WHERE id = ?', [$b])), 'Equivalente en dólares');
    igual(2, (int)valor("SELECT COUNT(*) FROM bitacora WHERE tipo = 'precios' AND entidad = 'tipo_cambio'"), 'Queda en la bitácora');
    // La API no manda moneda: guardar lo mismo no borra los dólares; un precio nuevo sí los quita
    $p = fila('SELECT * FROM productos WHERE id = ?', [$a]);
    igual('10.00', leer_precio_producto(['precio' => '200.00'], $p)['precio_usd'], 'Mismo precio: sigue en dólares');
    igual(null, leer_precio_producto(['precio' => '250'], $p)['precio_usd'], 'Precio nuevo en pesos');
});

prueba('201 · Envío: peso real o volumétrico, zona, y 10% menos que al público', function () {
    igual(null, peso_envio(['peso_kg' => '1', 'largo_cm' => null, 'ancho_cm' => null, 'alto_cm' => null]), 'Sin medidas no hay cálculo');
    $w = peso_envio(leer_paquete(['peso_kg' => '2', 'largo_cm' => '50', 'ancho_cm' => '40', 'alto_cm' => '30']));
    igual(12.0, (float)$w['cobrable'], '50×40×30/5000 = 12 kg, más que los 2 reales');
    falla(fn() => leer_paquete(['peso_kg' => '1', 'largo_cm' => '10']), 'Medidas incompletas', 'tres medidas');
    foreach ([['DHL', '', 15, 300], ['DHL', 'Norte', 15, 250], ['Estafeta', '', 10, 100], ['Estafeta', '', 20, 280]] as $t) q('INSERT INTO tarifas_envio (paqueteria, zona, hasta_kg, precio) VALUES (?,?,?,?)', $t);
    tarifas_envio(true);
    $c = costos_envio(12.0, 'Norte');
    igual(['DHL', 'Estafeta'], array_column($c, 'paqueteria'), 'Del más barato al más caro');
    igual([225.0, 252.0], array_column($c, 'precio'), 'DHL a Norte 250 − 10%; Estafeta usa el renglón de 20 kg');
    igual([270.0], array_values(array_column(array_filter(costos_envio(12.0, ''), fn($x) => $x['paqueteria'] === 'DHL'), 'precio')), 'Sin zona: la tarifa general');
    igual([], costos_envio(25.0, 'Norte'), 'Más pesado que todas las tarifas: ninguna');
    guardar_ajuste('descuento_envio', '0'); olvidar_caches();
    igual(250.0, costos_envio(12.0, 'Norte')[0]['precio'], 'El descuento se puede quitar');
});

prueba('202 · Alta y edición guardan moneda y paquete; una edición sobre datos viejos se detecta', function () {
    cambiar_tipo_cambio('18.0000', como('admin'));
    $base = ['nombre' => 'rifle', 'sku' => 'pq-1', 'precio' => '100', 'moneda' => 'USD', 'peso_kg' => '1.5', 'largo_cm' => '100', 'ancho_cm' => '20', 'alto_cm' => '10'];
    $id = alta_producto(datos_producto_de_formulario($base, null), ['upc' => '', 'otros' => [], 'interno' => false, 'compartir' => false]);
    $p = fila('SELECT * FROM productos WHERE id = ?', [$id]);
    igual(['1800.00', '100.00', '1.500', '100.0', '20.0', '10.0'], [$p['precio'], $p['precio_usd'], $p['peso_kg'], $p['largo_cm'], $p['ancho_cm'], $p['alto_cm']], 'Todo guardado');
    $h = huella_producto($p);
    igual($h, huella_producto(fila('SELECT * FROM productos WHERE id = ?', [$id])), 'Sin cambios, la huella es la misma');
    q('UPDATE productos SET stock = stock + 5 WHERE id = ?', [$id]);
    igual($h, huella_producto(fila('SELECT * FROM productos WHERE id = ?', [$id])), 'Mover existencia no estorba a quien edita');
    q('UPDATE productos SET precio_usd = 90 WHERE id = ?', [$id]);
    afirmar($h !== huella_producto(fila('SELECT * FROM productos WHERE id = ?', [$id])), 'Un cambio de datos sí');
    // Alguien guarda con datos leídos antes de otro cambio: no se pisa, y los pesos siguen al dólar
    $viejo = fila('SELECT * FROM productos WHERE id = ?', [$id]);
    cambiar_tipo_cambio('20.0000', como('admin'));
    editar_producto($viejo, ['nombre' => 'OTRO NOMBRE'] + datos_producto_de_formulario(['nombre' => 'otro nombre', 'sku' => 'pq-1', 'precio' => '90', 'moneda' => 'USD'], $viejo));
    igual('1800.00', valor('SELECT precio FROM productos WHERE id = ?', [$id]), 'Con el dólar a 20, 90 dólares son 1,800');
    falla(fn() => editar_producto($viejo, datos_producto_de_formulario(['nombre' => 'pisado', 'sku' => 'pq-1', 'precio' => '90', 'moneda' => 'USD'], $viejo)), 'Edición sobre datos viejos', 'Alguien más');
    // Quien no ve precios edita sin borrarlos
    como('bodega');
    $d = datos_producto_de_formulario(['nombre' => 'rifle b', 'sku' => 'pq-1', 'precio' => '1'], fila('SELECT * FROM productos WHERE id = ?', [$id]));
    igual(['1800.00', '90.00', '1.500'], [$d['precio'], $d['precio_usd'], $d['peso_kg']], 'Precio y paquete se conservan');
});

prueba('203 · Pantallas: precios y envíos, producto con paquete, y nada de dinero para quien no lo ve', function () {
    $id = producto_prueba('VISTA-1', 3, ['stock_min' => 5]);
    q('UPDATE productos SET peso_kg = 2, largo_cm = 50, ancho_cm = 40, alto_cm = 30 WHERE id = ?', [$id]);
    q("INSERT INTO tarifas_envio (paqueteria, zona, hasta_kg, precio) VALUES ('DHL', '', 15, 377)");
    tarifas_envio(true);
    como('admin');
    $h = pagina_html('pagina_precios', ['p' => 'precios']);
    foreach (['Tipo de cambio', 'DHL', '377'] as $x) afirmar(str_contains($h, $x), "Precios y envíos muestra $x");
    $h = pagina_html('pagina_producto', ['p' => 'producto', 'id' => $id]);
    foreach (['name="moneda"', 'name="peso_kg"', 'data-envio', '339.30', 'name="huella"', 'id="kardex"'] as $x) afirmar(str_contains($h, $x), "Producto muestra $x");
    afirmar((bool)preg_match('/name="precio"[^>]*required/', pagina_html('pagina_producto', ['p' => 'producto'])), 'El alta pide precio');
    $h = pagina_html('pagina_inventario', ['p' => 'inventario', 'f' => 'minimo']);
    foreach (['VISTA-1', 'formato=xlsx', '$200.00 MXN'] as $x) afirmar(str_contains($h, $x), "La lista muestra $x");
    $_SESSION['producto_form'] = ['id' => $id, 'datos' => ['nombre' => 'A medio "escribir"', 'sku' => 'VISTA-1', 'precio' => '77', 'moneda' => 'USD', 'peso_kg' => '9', 'largo_cm' => '50', 'ancho_cm' => '', 'activo' => '1']];
    $h = pagina_html('pagina_producto', ['p' => 'producto', 'id' => $id]);
    foreach (['A medio &quot;escribir&quot;', 'value="77"', 'value="USD" selected', 'value="9"'] as $x) afirmar(str_contains($h, $x), "Tras un error el formulario conserva $x");
    afirmar(!str_contains(pagina_html('pagina_producto', ['p' => 'producto', 'id' => $id]), 'value="77"'), 'Solo la primera vez');
    foreach (['bodega', 'paqueteria'] as $rol) {
        como($rol);
        $h = pagina_html('pagina_producto', ['p' => 'producto', 'id' => $id]) . pagina_html('pagina_inventario', ['p' => 'inventario']);
        foreach (['377', '339.30', '200.00', 'name="precio"'] as $x) afirmar(!str_contains($h, $x), "$rol no ve $x");
        igual($rol === 'bodega', str_contains($h, 'id="kardex"'), "$rol y los movimientos del producto");
        igual($rol === 'bodega', str_contains($h, '?p=exportar'), "$rol y los botones de descarga");
    }
});

prueba('204 · Client ID y clave en pantalla: cifrada, nunca se muestra, y manda sobre config.php', function () {
    $u = como('admin');
    $clave = 'ClaveDePrueba0123456789abcdef';
    falla(fn() => ml_guardar_credenciales('abc', $clave, $u), 'Client ID con letras', 'solo números');
    falla(fn() => ml_guardar_credenciales('9876543210', '', $u), 'Client ID nuevo sin clave', 'clave secreta');
    falla(fn() => ml_guardar_credenciales('9876543210', 'corta', $u), 'Clave incompleta', 'completa');
    cuenta_ml_prueba(1);
    ml_guardar_credenciales('9876543210', $clave, $u);
    olvidar_caches();
    igual(['9876543210', $clave], [ml_config()['id'], ml_config()['secreto']], 'Se usa la de la pantalla');
    igual('pantalla', ml_origen_credenciales(), 'Origen');
    $guardado = (string)valor("SELECT valor FROM ajustes_app WHERE clave = 'ml_client_secret_cifrado'");
    afirmar($guardado !== '' && !str_contains($guardado, $clave), 'En la base queda cifrada');
    igual(0, (int)valor('SELECT COUNT(*) FROM bitacora WHERE detalle LIKE ?', ["%$clave%"]), 'La clave no va a la bitácora');
    igual(['reautorizar', 0], array_values(fila('SELECT estado_conexion, sincronizar_stock FROM cuentas_ml WHERE id = 1')), 'Con otra app, la cuenta queda por reconectar y sin mandar stock');
    $h = pagina_html('pagina_integraciones', ['p' => 'integraciones']);
    afirmar(str_contains($h, '9876543210') && str_contains($h, 'Agregar perfil'), 'La pantalla muestra el Client ID y el botón');
    afirmar(!str_contains($h, $clave) && !str_contains($h, $guardado), 'Nunca muestra la clave');
    // Misma app, clave vacía: no cambia nada
    q("UPDATE cuentas_ml SET estado_conexion = 'conectada' WHERE id = 1");
    ml_guardar_credenciales('9876543210', '', $u); olvidar_caches();
    igual($clave, ml_config()['secreto'], 'La clave vacía conserva la guardada');
    igual('conectada', valor('SELECT estado_conexion FROM cuentas_ml WHERE id = 1'), 'Y no desconecta cuentas');
    // Avisos de ML: solo de esta app
    igual(null, ml_recibir_aviso(json_encode(['user_id' => 111, 'topic' => 'items', 'resource' => '/items/MLM1', 'application_id' => 1]), '10.0.0.1')[1], 'Aviso de otra app: no entra');
    afirmar(ml_recibir_aviso(json_encode(['user_id' => 111, 'topic' => 'items', 'resource' => '/items/MLM1', 'application_id' => 9876543210]), '10.0.0.1')[1] !== null, 'Aviso de esta app: entra');
    $_SESSION['reauth'] = 0;
    falla(fn() => ml_guardar_credenciales('9876543211', $clave, $u), 'Sin confirmar la contraseña', 'contraseña');
});

prueba('205 · Agregar perfil: crea la cuenta al regresar de Mercado Libre, sin repetirla y sin mandar stock', function () {
    $u = como('admin');
    $entrar = function (int $quien, string $nick, string $alias = '') use ($u): array {
        ml_falso_iniciar($quien);
        $GLOBALS['ml_falso']['nickname'] = $nick;
        parse_str((string)parse_url(ml_url_autorizacion(0, $alias), PHP_URL_QUERY), $qs);
        igual(0, (int)valor("SELECT COUNT(*) FROM cuentas_ml WHERE ml_user_id = ?", [$quien]) > 1 ? 1 : 0, 'Una sola fila por usuario de ML');
        return ml_completar_conexion($qs['state'], 'CODIGO', $u);
    };
    $c = $entrar(501, 'tienda_uno');
    igual(['TIENDA_UNO', 'conectada', 0, 'sombra', 1], [$c['alias'], $c['estado_conexion'], (int)$c['sincronizar_stock'], $c['modo_ventas'], (int)$c['activo']], 'Cuenta nueva, conectada y sin tocar nada');
    igual('TIENDA_UNO 2', $entrar(502, 'otra', 'Tienda_uno')['alias'], 'Un nombre repetido lleva número');
    $antes = (int)valor('SELECT COUNT(*) FROM cuentas_ml');
    q("UPDATE cuentas_ml SET activo = 0, sincronizar_stock = 1, modo_ventas = 'real' WHERE id = ?", [$c['id']]);   // desactivada en Listas con todo encendido
    $r = $entrar(501, 'tienda_uno', 'otro nombre');
    igual([(int)$c['id'], 'conectada', 1, $antes], [(int)$r['id'], $r['estado_conexion'], (int)$r['activo'], (int)valor('SELECT COUNT(*) FROM cuentas_ml')], 'La que ya estaba se reconecta, no se duplica');
    igual([0, 'sombra'], [(int)$r['sincronizar_stock'], $r['modo_ventas']], 'Y vuelve sin mandar stock ni registrar ventas');
    q("INSERT INTO cuentas_ml (alias) VALUES ('BODEGA NORTE')");
    $previa = (int)db()->lastInsertId();
    igual($previa, (int)$entrar(503, 'x', 'bodega norte')['id'], 'Se usa la que ya estaba en Listas sin conectar');
    // Mercado Libre rechaza: no queda una cuenta a medias
    $antes = (int)valor('SELECT COUNT(*) FROM cuentas_ml');
    $_SESSION['ml_oauth'] = [];
    falla(fn() => ml_completar_conexion('inventado', 'CODIGO', $u), 'State ajeno', 'expiró');
    igual($antes, (int)valor('SELECT COUNT(*) FROM cuentas_ml'), 'No se creó nada');
    afirmar(ml_problema_direccion() === '' || str_contains(ml_problema_direccion(), 'https'), 'Avisa si la dirección no sirve');
    como('admin');
    $_SESSION['reauth'] = 0;
    afirmar(str_contains(pagina_html('pagina_integraciones', ['p' => 'integraciones']), 'confirmar_pass'), 'Agregar perfil pide la contraseña');
    como('ventas');
    afirmar(!puede('integraciones'), 'Ventas no entra a Integraciones');
});

prueba('206 · La migración 019 deja la base igual que schema.sql', function () {
    $ver = fn() => filas("SELECT table_name t, column_name c, column_type y, is_nullable n, column_default d FROM information_schema.columns
                           WHERE table_schema = DATABASE() AND (table_name = 'tarifas_envio' OR (table_name = 'productos' AND column_name IN ('precio_usd','peso_kg','largo_cm','ancho_cm','alto_cm'))) ORDER BY 1, 2");
    $indices = fn() => filas("SELECT index_name i, column_name c, non_unique u, seq_in_index s FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'tarifas_envio' ORDER BY 1, 4");
    $antes = [$ver(), $indices()];
    db()->exec('DROP TABLE tarifas_envio');
    db()->exec('ALTER TABLE productos DROP COLUMN precio_usd, DROP COLUMN peso_kg, DROP COLUMN largo_cm, DROP COLUMN ancho_cm, DROP COLUMN alto_cm');
    $sql = preg_replace('/--[^\n]*/', '', (string)file_get_contents(BASE_DIR . '/sql/migraciones/019_precios_y_envios.sql'));
    foreach ([1, 2] as $vez) foreach (explode(';', $sql) as $st) if (trim($st) !== '') db()->exec($st);   // dos veces: no daña nada
    igual($antes, [$ver(), $indices()], 'Mismas columnas e índices');
});
