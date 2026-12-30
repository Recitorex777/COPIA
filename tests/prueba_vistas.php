<?php
// Vistas por rol: administrador principal, nombres de etapas y avisos por Telegram a los administradores.
declare(strict_types=1);

prueba('40 · Administrador principal: solo él crea o cambia administradores y puede pasar su cargo', function () {
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (6, 'ADMIN DOS', 'admin2', 'x', 'admin', 1)");
    igual(1, admin_principal_id(), 'Sin ajuste, el principal es el admin más antiguo (no Integraciones)');
    afirmar(!es_admin_principal(6), 'El admin 6 no es principal');
    $admin2 = fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = 6');
    $principal = como('admin');
    $nuevo = fn(string $usr, string $rol) => ['nombre' => "CUENTA $usr", 'usuario' => $usr, 'rol' => $rol, 'pass' => 'contrasena-larga', 'activo' => '1'];

    falla(fn() => guardar_cuenta($nuevo('admin3', 'admin'), $admin2), 'Un admin no principal no crea administradores', 'administrador principal');
    $bod = guardar_cuenta($nuevo('bodega2', 'bodega'), $admin2);
    afirmar($bod > 0, 'Sí crea cuentas que no son de administrador');
    falla(fn() => guardar_cuenta(['id' => 1, 'nombre' => 'ADMIN PRUEBA', 'usuario' => 'admin', 'rol' => 'bodega', 'activo' => '1'], $admin2), 'No cambia a otro administrador', 'administrador principal');
    falla(fn() => guardar_cuenta(['id' => $bod, 'nombre' => 'X', 'usuario' => 'bodega2', 'rol' => 'admin', 'activo' => '1'], $admin2), 'No asciende a nadie a administrador', 'administrador principal');
    guardar_cuenta(['id' => 6, 'nombre' => 'ADMIN DOS PÉREZ', 'usuario' => 'admin2', 'rol' => 'admin', 'activo' => '1'], $admin2);
    igual('ADMIN DOS PÉREZ', valor('SELECT nombre FROM usuarios WHERE id = 6'), 'Cada admin edita sus propios datos');

    $id3 = guardar_cuenta($nuevo('admin3', 'admin'), $principal);
    igual('admin', valor('SELECT rol FROM usuarios WHERE id = ?', [$id3]), 'El principal sí crea administradores');
    falla(fn() => guardar_cuenta(['id' => 1, 'nombre' => 'ADMIN PRUEBA', 'usuario' => 'admin', 'rol' => 'compras', 'activo' => '1'], $principal), 'El principal no se quita el rol sin pasar el cargo', 'pasa ese cargo');
    falla(fn() => pasar_admin_principal(1, $admin2), 'Solo el principal pasa el cargo', 'Solo el administrador principal');
    pasar_admin_principal(6, $principal);
    olvidar_caches();
    afirmar(es_admin_principal(6) && !es_admin_principal(1), 'El cargo pasó al admin 6');
    igual('Administrador principal', nombre_rol(fila('SELECT id, rol FROM usuarios WHERE id = 6')), 'Se muestra como principal');
    falla(fn() => guardar_cuenta($nuevo('admin4', 'admin'), $principal), 'El anterior ya no crea administradores', 'administrador principal');
});

prueba('41 · Un solo juego de nombres para las etapas del pedido', function () {
    igual(['Por surtir', 'Por empacar', 'Por entregar', 'Entregado', 'Cancelado'], array_values(ESTADOS_VENTA), 'Nombres de las etapas');
    igual('Por empacar', etiqueta_estado_venta('surtida'), 'Surtida se muestra como Por empacar');
});

prueba('42 · Telegram: las alertas y avisos llegan solo a los administradores ligados; el token no se guarda', function () {
    $token = '123456789:' . str_repeat('A', 35);
    $GLOBALS['CONFIG']['telegram_bot_token'] = $token;
    $enviados = [];
    usar_transporte(function ($m, $url, $enc, $cuerpo) use (&$enviados) {
        $metodo = substr($url, strrpos($url, '/') + 1);
        $d = json_decode((string)$cuerpo, true) ?: [];
        if ($metodo === 'sendMessage') $enviados[] = $d;
        return ['http' => 200, 'cuerpo' => json_encode(['ok' => true, 'result' => ['username' => 'bot_prueba']])];
    });
    try {
        q("UPDATE usuarios SET telegram_chat_id = '555' WHERE id = 1");
        q("UPDATE usuarios SET telegram_chat_id = '999' WHERE id = 3");   // un usuario de bodega con chat: no recibe
        igual(['555'], chats_telegram_admins(), 'Solo administradores');

        $a = producto_prueba('TG1', 0);
        q("INSERT INTO reglas_alerta (nombre, tipo, roles, canales) VALUES ('AGOTADO TG', 'agotado', 'admin', 'telegram')");
        q('INSERT INTO alertas (regla_id, producto_id, mensaje) VALUES (?, ?, ?)', [(int)db()->lastInsertId(), $a, 'SE AGOTÓ']);
        $enviados = [];
        notificar_alertas_pendientes();
        igual(1, count($enviados), 'Un mensaje con las alertas nuevas');
        igual('555', (string)$enviados[0]['chat_id'], 'Al chat del administrador');
        afirmar(str_contains($enviados[0]['text'], 'SE AGOTÓ'), 'Con el texto de la alerta');

        $enviados = [];
        avisar_admins('CUENTA POR REAUTORIZAR', 'Vuelve a conectar la cuenta 3.');
        igual(1, count($enviados), 'Los avisos urgentes también llegan por Telegram');
        igual(0, (int)valor('SELECT COUNT(*) FROM bitacora WHERE detalle LIKE ?', ['%' . $token . '%']), 'El token no queda en la bitácora');
        igual(0, (int)valor('SELECT COUNT(*) FROM ajustes_app WHERE valor LIKE ?', ['%AAAAAAAAAA%']), 'Ni en los ajustes');
    } finally {
        unset($GLOBALS['CONFIG']['telegram_bot_token']);
        usar_transporte(null);
    }
});

prueba('43 · Menú de 5 botones por rol, etiqueta "Admin" y viñeta de actividad del principal', function () {
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (6, 'LUIS PÉREZ', 'luis', 'x', 'admin', 1)");
    $admin = como('admin');
    igual(['inicio', 'escanear', 'pedidos', 'productos', 'full', 'reportes'], array_keys(botones_menu()), 'El administrador ve todos los botones');
    igual('Admin', etiqueta_usuario($admin), 'El principal es "Admin"');
    igual('Admin LUIS', etiqueta_usuario(fila('SELECT id, nombre, rol FROM usuarios WHERE id = 6')), 'Los demás administradores: "Admin" y su nombre');
    igual(['entrada', 'salida', 'devolucion', 'danado', 'ajuste', 'chequeo', 'conteo'], array_column(modos_escanear(), 'clave'), 'Escanear: los 7 botones en orden');

    como('bodega');   // Inventarios
    igual(['inicio', 'escanear', 'pedidos', 'productos', 'reportes'], array_keys(botones_menu()), 'Inventarios: Pedidos solo por posventa; Reportes por su historial');
    igual(['entrada', 'salida', 'devolucion', 'danado', 'ajuste', 'chequeo', 'conteo'], array_column(modos_escanear(), 'clave'), 'Inventarios hace entradas, bajas, ajustes y conteos');
    afirmar(!puede('costos') && !puede('compras') && !puede('ventas_cancelar') && !puede('cuentas') && !puede('conteo_aprobar'), 'Inventarios no ve precios ni cancela, ni administra usuarios ni aprueba conteos');
    como('paqueteria');   // Paquetero
    igual(['inicio', 'pedidos', 'productos', 'reportes'], array_keys(botones_menu()), 'Paquetero: Pedidos, consulta de Productos y su propio historial; sin Escanear ni Full');
    afirmar(puede('ver') && !puede('exportar') && !puede('historial') && !puede('editar_producto') && !puede('full_preparar') && !puede('entrada') && !puede('costos') && !puede('ventas_registrar') && !puede('ventas_cancelar'), 'Paquetero consulta productos y existencias, sin descargar la lista ni ver movimientos ajenos; no toca existencias ni ventas');
    $titulos = array_column(botones_rol(['pendiente_surtir' => 0, 'surtida' => 2, 'empacada' => 1]), 0);
    igual(['Pedidos por surtir', 'Por empacar', 'Por entregar', 'Buscar producto', 'Mi historial'], $titulos, 'Inicio del paquetero: sus botones grandes');

    // Viñeta: lo que hacen los demás (no las entradas al sistema) cuenta hasta que el principal lo revisa.
    bitacora('acceso', 'BODEGA ENTRÓ', 'usuario', 3, 3);
    bitacora('venta_cancelada', 'BODEGA CANCELÓ ALGO', 'venta', 1, 3);
    bitacora('producto_cambio', 'LUIS CAMBIÓ UN PRODUCTO', 'producto', 1, 6);
    como('admin');
    bitacora('producto_cambio', 'EL PRINCIPAL CAMBIÓ ALGO', 'producto', 1, 1);
    $act = actividad_nueva();
    igual(2, $act['total'], 'Cuenta lo de bodega y del otro admin, no sus propias acciones ni las entradas');
    igual([3 => 1, 6 => 1], nuevas_por_usuario(), 'Por usuario');
    marcar_actividad_vista();
    igual(0, actividad_nueva()['total'], 'Al revisarlo queda en 0');
    bitacora('producto_cambio', 'OTRA', 'producto', 1, 6);
    igual(1, actividad_nueva()['total'], 'Lo nuevo vuelve a contar');
    como('bodega');
    igual(0, actividad_nueva()['total'], 'Solo el principal tiene viñeta');
});

prueba('44 · Reportes: cifras con filtros, margen, top con utilidad y periodo de un año', function () {
    como('admin');
    $a = producto_prueba('R1', 20, ['costo' => 60.0, 'precio' => 100.0]);
    $b = producto_prueba('R2', 20, ['costo' => 150.0, 'precio' => 200.0]);
    venta_prueba([$a => 3]);                       // WhatsApp (canal 2)
    venta_prueba([$b => 1], ['canal_id' => 3, 'numero_venta' => 'W-1']);
    $hoy = date('Y-m-d');
    $man = date('Y-m-d', strtotime('+1 day'));
    $todo = ['canal' => 0, 'cuenta' => 0, 'vendedor' => 0];
    $c = cifras_reporte($hoy, $man, $todo);
    igual([2, 4, 500.0, 170.0], [$c['ventas'], $c['piezas'], $c['dinero'], $c['utilidad']], 'Ventas, piezas, dinero y utilidad');
    igual(34.0, round($c['margen'], 1), 'Margen = utilidad / ventas');
    $w = cifras_reporte($hoy, $man, ['canal' => 2] + $todo);
    igual([1, 3, 120.0], [$w['ventas'], $w['piezas'], $w['utilidad']], 'Filtrado por canal');
    $top = top_reporte($hoy, $man, $todo);
    igual([$a, 3, 120.0], [(int)$top[0]['id'], (int)$top[0]['piezas'], (float)$top[0]['utilidad']], 'Top con piezas y utilidad');
    $canales = canales_reporte($hoy, $man, $todo);
    igual(100.0, round(array_sum(array_column($canales, 'pct')), 1), 'Los porcentajes por canal suman 100');
    igual('+50% vs nov', str_replace('▲ ', '', comparar_reporte(150, 100, 'nov')['texto']), 'Comparación corta');
    igual('baja', comparar_reporte(10, 5, 'nov', 'pct', true)['tono'], 'Más devoluciones es malo');
    igual('+2.5 pts vs nov', comparar_reporte(32.5, 30.0, 'nov', 'pts')['texto'], 'Margen en puntos');
    $r = rango_periodo('anio', $hoy);
    igual([date('Y') . '-01-01', (date('Y') + 1) . '-01-01'], [$r['inicio'], $r['fin']], 'El año va de enero a enero');
    igual(12, count(serie_reporte($r, $todo)), 'La gráfica del año va por mes');
    igual(4, array_sum(array_column(serie_reporte($r, $todo), 'vendidas')), 'Con lo vendido');
    $sm = sin_movimiento_reporte(60);
    igual(2, $sm['productos'], 'Sin salidas en 60 días (vender no es surtir: aún no sale de bodega)');
});

prueba('45 · Por resurtir: ritmo de venta en bloque igual al de cada producto', function () {
    como('admin');
    $a = producto_prueba('RS1', 30, ['stock_min' => 50]);
    registrar_movimientos([['producto_id' => $a, 'tipo' => 'salida', 'cantidad' => 12]], 1);
    $uno = ritmo_venta($a);
    $bloque = ritmos_venta([$a])[$a];
    $reab = max(1, (int)ajuste_app('dias_reabasto', 30));
    igual($uno['sugerido'], (int)ceil($bloque['prom'] * $reab * 1.2), 'El mínimo sugerido sale igual');
    igual([], ritmos_venta([]), 'Sin productos, sin consulta');
});

prueba('46 · Full: rol propio y análisis por modelo (SKU) con mínimos por cuenta', function () {
    q("INSERT INTO usuarios (id, nombre, usuario, pass_hash, rol, activo) VALUES (7, 'ANA FULL', 'anafull', 'x', 'full', 1)");
    $GLOBALS['__usuario_api'] = fila('SELECT id, nombre, usuario, email, rol FROM usuarios WHERE id = 7');
    igual(['inicio', 'escanear', 'productos', 'full'], array_keys(botones_menu()), 'Full: su sección, chequeo y buscar productos');
    afirmar(!puede('costos') && !puede('ventas_validar') && !puede('ajuste') && puede('full_planear'), 'Full no ve precios, pedidos ni ajustes');

    $admin = como('admin');
    q("INSERT INTO cuentas_ml (id, alias) VALUES (21, 'CUENTA A'), (22, 'CUENTA B')");
    $a = producto_prueba('FS1', 50);
    q("INSERT INTO publicaciones (origen, cuenta_ml_id, externo_id, producto_id, logistica, inventory_id, titulo)
       VALUES ('ml', 21, 'MLM1', ?, 'fulfillment', 'INV1', 'X'), ('ml', 22, 'MLM2', ?, 'drop_off', NULL, 'Y')", [$a, $a]);
    $pub = (int)valor("SELECT id FROM publicaciones WHERE externo_id = 'MLM1'");
    q("INSERT INTO stock_full (publicacion_id, cuenta_ml_id, producto_id, inventory_id, disponible, actualizado) VALUES (?, 21, ?, 'INV1', 6, NOW())", [$pub, $a]);
    $v = venta_prueba([$a => 30], ['canal_id' => 1, 'cuenta_ml_id' => 21, 'numero_venta' => 'ML-1']);
    q('UPDATE ventas SET es_full = 1 WHERE id = ?', [$v]);
    venta_prueba([$a => 3], ['canal_id' => 1, 'cuenta_ml_id' => 22, 'numero_venta' => 'ML-2']);

    $p = fila('SELECT ' . SQL_PRODUCTO_CAMPOS . ' FROM productos p' . SQL_PRODUCTO_UNIONES . ' WHERE p.id = ?', [$a]);
    $c = array_column(analisis_modelo($p)['cuentas'], null, 'id');
    igual([6, 30, 30], [$c[21]['full'], $c[21]['v30'], $c[21]['f30']], 'Cuenta A: en Full y vendidas');
    igual(56, $c[21]['minimo_sugerido'], 'Mínimo sugerido = venta diaria en Full × (10 + 3)');
    igual(123, $c[21]['enviar'], 'Enviar = 30 días de venta − lo que hay');
    afirmar($c[21]['alerta'], 'Le alcanza para menos de 13 días: alerta');
    igual([false, 3, null], [$c[22]['es_full'], $c[22]['v30'], $c[22]['minimo_sugerido']], 'Cuenta B sin Full: solo ventas');
    igual(1, aplicar_minimos_full($p, $admin), 'Se aplica el mínimo a la publicación Full');
    igual(56, (int)valor('SELECT minimo_full FROM stock_full WHERE publicacion_id = ?', [$pub]), 'Queda guardado');
    igual(0, aplicar_minimos_full($p, $admin), 'Repetirlo no cambia nada');
    igual($a, (int)modelo_por_codigo('mlm1')[0]['id'], 'Se encuentra por número de publicación');
});

prueba('87 · Roles del documento: Ventas, Compras (solo consulta), Bajador e Inventarios; el Bajador da motivo y no baja lo apartado', function () {
    como('ventas');
    afirmar(puede('ver') && puede('ventas_registrar'), 'Ventas consulta el inventario y crea notas y clientes');
    afirmar(!puede('costos') && !puede('ventas_cancelar') && !puede('entrada') && !puede('salida') && !puede('ajuste') && !puede('editar_producto') && !puede('dashboard'),
        'Ventas: sin costos ni utilidad, no cancela, no toca existencias ni productos');
    igual([], modos_escanear(), 'Ventas no escanea movimientos');

    como('compras');
    afirmar(puede('ver') && puede('resurtir') && puede('alertas'), 'Compras consulta inventario, faltantes y alertas');
    afirmar(!puede('entrada') && !puede('salida') && !puede('ajuste') && !puede('editar_producto') && !puede('ventas_registrar') && !puede('costos') && !puede('compras'),
        'Compras es solo consulta');

    como('bajador');
    igual(['salida'], array_column(modos_escanear(), 'clave'), 'El Bajador solo hace bajas');
    afirmar(!puede('ver') && !puede('entrada') && !puede('deshacer') && !puede('ventas_registrar') && !puede('costos') && !puede('historial') && puede('historial_propio'),
        'Bajador: sin inventario general, sin aumentar, sin revertir, sin notas ni dinero; solo su historial');

    como('admin');
    $a = producto_prueba('BJ1', 5);
    venta_prueba([$a => 3]);   // aparta 3: quedan 2 disponibles
    // Por la pantalla: sin motivo no se registra nada.
    [$sin, $con, $demas] = array_values(en_paralelo([
        ['pagina', 'bajador', 'api_mover', 'POST', 'tipo=salida', "producto_id=$a", 'cantidad=1'],
        ['pagina', 'bajador', 'api_mover', 'POST', 'tipo=salida', "producto_id=$a", 'cantidad=1', 'motivo=MERMA'],
        ['pagina', 'bajador', 'api_mover', 'POST', 'tipo=entrada', "producto_id=$a", 'cantidad=1'],
    ]));
    afirmar(str_contains($sin, 'HTTP:422'), "Salida sin motivo: 422 ($sin)");
    afirmar(str_contains($con, 'HTTP:200'), "Salida con motivo: se registra ($con)");
    afirmar(str_contains($demas, 'HTTP:403'), "El Bajador no puede hacer entradas ($demas)");
    igual('MERMA', valor("SELECT motivo FROM movimientos WHERE producto_id = ? AND tipo = 'salida' AND usuario_id = 23", [$a]), 'El motivo queda en el movimiento');
    // Quedan 4 físicas, 3 apartadas: solo 1 se puede bajar a mano; las apartadas salen al surtir su pedido.
    falla(fn() => registrar_movimiento($a, 'salida', 2, null, null, 23, ['motivo' => 'MERMA']), 'No baja lo apartado', 'apartadas para pedidos');
    registrar_movimiento($a, 'salida', 1, null, null, 23, ['motivo' => 'MERMA']);
    igual(['stock' => 3, 'reservado' => 3], array_map('intval', stock_de($a)), 'Lo apartado quedó intacto');
});

prueba('88 · Admin CFO: todo como administrador, pero solo el principal crea o cambia cuentas de Administrador o Admin CFO', function () {
    $cfo = como('admin_cfo');
    afirmar(es_admin() && puede('costos') && puede('ventas_cancelar') && puede('cuentas') && puede('conteo_aprobar'), 'El Admin CFO hace todo lo operativo y financiero');
    igual('Admin CFO', NOMBRES_ROL['admin_cfo'], 'Nombre del rol');
    igual('Administrador', NOMBRES_ROL['admin'], 'El Administrador conserva su nombre');
    afirmar(!es_admin_principal(), 'El Admin CFO no es el principal');
    $base = ['nombre' => 'NUEVO', 'email' => '', 'telefono' => '', 'activo' => '1', 'pass' => 'contrasena-larga-1'];
    falla(fn() => guardar_cuenta($base + ['usuario' => 'nuevo_cfo', 'rol' => 'admin_cfo'], $cfo), 'El CFO no crea otro Admin CFO', 'Solo el administrador principal');
    falla(fn() => guardar_cuenta($base + ['usuario' => 'nuevo_admin', 'rol' => 'admin'], $cfo), 'El CFO no crea administradores', 'Solo el administrador principal');
    $id = guardar_cuenta($base + ['usuario' => 'nueva_venta', 'rol' => 'ventas'], $cfo);
    igual('ventas', valor('SELECT rol FROM usuarios WHERE id = ?', [$id]), 'El CFO sí crea cuentas de otros roles');
    $principal = como('admin');
    $id2 = guardar_cuenta($base + ['usuario' => 'otro_cfo', 'rol' => 'admin_cfo'], $principal);
    igual('admin_cfo', valor('SELECT rol FROM usuarios WHERE id = ?', [$id2]), 'El principal sí crea Admin CFO');
    igual(1, admin_principal_id(), 'Un Admin CFO nunca se vuelve el principal');
});

prueba('89 · Auditoría: el principal ve en una línea de tiempo lo que hacen los Admin CFO y los demás; nadie más la abre', function () {
    como('admin');
    $a = producto_prueba('AU1', 10);
    como('admin_cfo');
    registrar_movimiento($a, 'ajuste', 8, null, null, 21, ['motivo' => 'CONTEO CFO']);
    bitacora('venta_cancelada', 'CFO PRUEBA CANCELÓ LA VENTA V-9', 'venta', 9, 21);
    como('bajador');
    registrar_movimiento($a, 'salida', 1, null, null, 23, ['motivo' => 'MERMA']);
    q("INSERT INTO chequeos (codigo, producto_id, resultado, usuario_id) VALUES ('AU1', ?, 'ok', 4)", [$a]);

    como('admin');
    $_GET = ['p' => 'auditoria'];
    [$sql, $par] = consulta_auditoria();
    $filas = filas($sql . ' ORDER BY t.fecha DESC, t.id DESC', $par);
    $de = fn(int $uid, string $clase) => array_values(array_filter($filas, fn($r) => (int)$r['usuario_id'] === $uid && $r['clase'] === $clase));
    igual('admin_cfo', $de(21, 'movimiento')[0]['rol'] ?? null, 'El ajuste del CFO aparece con su rol');
    igual('CONTEO CFO', $de(21, 'movimiento')[0]['motivo'] ?? null, 'Con su motivo');
    igual(['stock_antes' => 10, 'stock_despues' => 8], ['stock_antes' => (int)$de(21, 'movimiento')[0]['stock_antes'], 'stock_despues' => (int)$de(21, 'movimiento')[0]['stock_despues']], 'Existencia antes y después');
    afirmar((bool)$de(21, 'accion'), 'La cancelación del CFO aparece como acción');
    afirmar((bool)$de(23, 'movimiento') && (bool)$de(4, 'verificacion'), 'También el Bajador y la verificación del Paquetero');
    afirmar(!$de(1, 'movimiento'), 'Por omisión no muestra lo del propio principal');
    $_GET = ['p' => 'auditoria', 'rol' => 'admin_cfo'];
    [$sql, $par] = consulta_auditoria();
    igual([21], array_values(array_unique(array_map('intval', array_column(filas($sql, $par), 'usuario_id')))), 'Filtro por rol: solo los Admin CFO');
    $_GET = [];

    $r = en_paralelo([['pagina', 'admin', 'auditoria', 'GET'], ['pagina', 'admin_cfo', 'auditoria', 'GET'], ['pagina', 'bodega', 'auditoria', 'GET']]);
    afirmar(!str_contains($r[0], 'HTTP:403'), 'El principal abre Auditoría: ' . mb_substr($r[0], -60));
    afirmar(str_contains($r[1], 'HTTP:403') && str_contains($r[2], 'HTTP:403'), 'El Admin CFO y los demás no');
});

prueba('90 · Varios roles por persona: los permisos se suman, ve las alertas de sus roles y un administrador no lleva adicionales', function () {
    $admin = como('admin');
    $base = ['nombre' => 'DOBLE', 'email' => '', 'telefono' => '', 'activo' => '1', 'pass' => 'contrasena-larga-1'];
    $id = guardar_cuenta($base + ['usuario' => 'doble', 'rol' => 'ventas', 'roles_extra' => ['bodega', 'ventas', 'admin_cfo', 'inventado']], $admin);
    igual('bodega', valor('SELECT roles_extra FROM usuarios WHERE id = ?', [$id]), 'Se guardan solo roles adicionales válidos, sin repetir el principal ni roles de administración');
    $u = $GLOBALS['__usuario_api'] = fila('SELECT id, nombre, usuario, email, rol, roles_extra FROM usuarios WHERE id = ?', [$id]);
    igual(['ventas', 'bodega'], roles_de($u), 'Sus roles');
    afirmar(puede('ventas_registrar') && puede('entrada') && puede('editar_producto'), 'Tiene lo de Ventas y lo de Inventarios');
    afirmar(!puede('costos') && !puede('ventas_cancelar') && !es_admin(), 'Pero nada de administración');
    igual('Ventas + Inventarios', nombre_rol($u), 'Así se muestra su rol');
    afirmar(str_contains((string)valor("SELECT detalle FROM bitacora WHERE tipo = 'usuario_alta' AND entidad_id = ?", [$id]), 'Ventas + Inventarios'), 'La bitácora registra los dos roles');

    // Una alerta para Inventarios le llega aunque su rol principal sea Ventas.
    q("INSERT INTO reglas_alerta (id, nombre, tipo, umbral, alcance, roles, activa) VALUES (50, 'SOLO INVENTARIOS', 'agotado', NULL, 'todos', 'bodega', 1)");
    $p = producto_prueba('MR1', 0);
    q("INSERT INTO alertas (regla_id, producto_id, mensaje, estado) VALUES (50, ?, 'AGOTADO', 'abierta')", [$p]);
    igual(1, contar_alertas_abiertas(), 'Ve la alerta de su rol adicional');
    como('compras');
    igual(0, contar_alertas_abiertas(), 'Compras no la ve');

    $id2 = guardar_cuenta($base + ['usuario' => 'jefe2', 'rol' => 'admin', 'roles_extra' => ['ventas']], $admin);
    igual('', valor('SELECT roles_extra FROM usuarios WHERE id = ?', [$id2]), 'Un administrador no lleva roles adicionales');
});

prueba('91 · Ventas ve solo las ventas que registró; los administradores ven todas', function () {
    como('admin');
    $a = producto_prueba('VS1', 10);
    $d = ['vendedor_id' => 1, 'surtidor_id' => null, 'fecha_venta' => date('Y-m-d'), 'canal_id' => 2, 'cuenta_ml_id' => null,
          'numero_venta' => null, 'telefono' => '6141234567', 'cuenta_pago_id' => null, 'nota' => null];
    $mia = registrar_venta($d, [$a => 1], 22);    // la registró Ventas
    $otra = registrar_venta($d, [$a => 1], 1);    // la registró el administrador

    como('ventas');
    afirmar(solo_mis_ventas(), 'Ventas solo ve las suyas');
    [$w, $par] = filtros_ventas('pendiente_surtir');
    igual([$mia], array_map('intval', array_column(filas("SELECT v.id FROM ventas v WHERE $w", $par), 'id')), 'Pedidos: solo su venta');
    como('admin_cfo');
    afirmar(!solo_mis_ventas(), 'El Admin CFO ve todas');
    [$w, $par] = filtros_ventas('pendiente_surtir');
    igual(2, count(filas("SELECT v.id FROM ventas v WHERE $w", $par)), 'Admin CFO: las dos');
    como('paqueteria');
    afirmar(!solo_mis_ventas(), 'El paquetero ve todos los pedidos que surte');

    $r = en_paralelo([['pagina', 'ventas', 'venta', 'GET', "id=$mia"], ['pagina', 'ventas', 'venta', 'GET', "id=$otra"],
                      ['pagina', 'ventas', 'nota_venta', 'GET', "id=$otra"], ['pagina', 'admin', 'venta', 'GET', "id=$mia"]]);
    afirmar(!str_contains($r[0], 'HTTP:404'), 'Abre su propia venta: ' . mb_substr($r[0], -40));
    afirmar(str_contains($r[1], 'HTTP:404') && str_contains($r[2], 'HTTP:404'), 'La venta de otro no existe para él (ni su nota impresa)');
    afirmar(!str_contains($r[3], 'HTTP:404'), 'El administrador abre cualquiera');
});

prueba('92 · Guía de inicio: cada rol ve sus pasos y quien tiene varios roles ve los de todos', function () {
    $ver = function (string $rol): string {
        como($rol);
        ob_start();
        include APP_DIR . '/views/guia.php';
        return (string)ob_get_clean();
    };
    $g = $ver('ventas');
    afirmar(str_contains($g, '<h2>Ventas</h2>') && str_contains($g, 'solo las que tú registraste') && !str_contains($g, 'Preparar el sistema'), 'Ventas: su bloque, sin lo de administración');
    $g = $ver('bajador');
    afirmar(str_contains($g, 'Bajador de inventario') && str_contains($g, 'escribe el motivo') && !str_contains($g, '<h2>Ventas</h2>') && !str_contains($g, 'Cómo se mueve un pedido'), 'Bajador: su bloque');
    $g = $ver('paqueteria');
    afirmar(str_contains($g, 'Paquetero: verificar, empacar y entregar') && !str_contains($g, 'Bajador de inventario'), 'Paquetero: su bloque');
    $g = $ver('compras');
    afirmar(str_contains($g, 'Compras: qué hay que reponer') && !str_contains($g, '<h2>Inventarios</h2>'), 'Compras: consulta');
    $g = $ver('bodega');
    afirmar(str_contains($g, '<h2>Inventarios</h2>') && !str_contains($g, 'Bajador de inventario') && !str_contains($g, 'Compras: qué hay que reponer'), 'Inventarios: su bloque');
    $g = $ver('admin_cfo');
    afirmar(str_contains($g, 'Preparar el sistema') && !str_contains($g, 'Auditoría.'), 'Admin CFO: administración, sin Auditoría');
    $g = $ver('admin');
    afirmar(str_contains($g, 'Auditoría.'), 'El principal ve Auditoría');
    q("UPDATE usuarios SET roles_extra = 'bajador' WHERE id = 22");
    $g = $ver('ventas');
    afirmar(str_contains($g, '<h2>Ventas</h2>') && str_contains($g, 'Bajador de inventario'), 'Ventas + Bajador: los dos bloques');
});

/** Pide una ruta al servidor integrado de PHP (con expose_php encendido, como Hostinger). Regresa [código, encabezados en minúsculas]. */
function pedir_servidor_local(string $ruta, ?string $config = null, ?string &$cuerpo = null): array
{
    $puerto = 18000 + random_int(0, 999);
    $cmd = sprintf('INVENTARIO_CONFIG=%s exec %s -d expose_php=1 -d display_errors=0 -d log_errors=1 -d error_log=/dev/null -S 127.0.0.1:%d -t %s',
        escapeshellarg($config ?? (string)getenv('INVENTARIO_CONFIG')), escapeshellarg(PHP_BINARY), $puerto, escapeshellarg(BASE_DIR));
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubos);
    try {
        $respuesta = false;
        for ($i = 0; $i < 50 && $respuesta === false; $i++) {
            usleep(100000);
            $respuesta = @file_get_contents("http://127.0.0.1:$puerto$ruta", false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]]));
        }
        $cuerpo = $respuesta === false ? null : $respuesta;
        $enc = [];
        foreach ($http_response_header ?? [] as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $enc[strtolower(trim($k))] = trim($v); }
        preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
        return [(int)($m[1] ?? 0), $enc];
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
}

prueba('129 · index.php no anuncia la versión de PHP (X-Powered-By) y manda sus encabezados de seguridad', function () {
    [$http, $enc] = pedir_servidor_local('/index.php?p=login');
    igual(200, $http, 'La entrada responde');
    afirmar(!isset($enc['x-powered-by']), 'Sin X-Powered-By (' . ($enc['x-powered-by'] ?? '') . ')');
    igual(['DENY', 'nosniff'], [$enc['x-frame-options'] ?? null, $enc['x-content-type-options'] ?? null], 'Con X-Frame-Options y nosniff');
    $ht = (string)file_get_contents(BASE_DIR . '/.htaccess');
    foreach (['X-Content-Type-Options "nosniff"', 'X-Frame-Options "DENY"', 'Referrer-Policy "same-origin"', 'Header always unset X-Powered-By'] as $regla) {
        afirmar(str_contains($ht, $regla), ".htaccess: $regla");
    }
});

/** Pone una contraseña conocida a un usuario de prueba. */
function contrasena_prueba(int $id, string $pass): void
{
    q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
}

prueba('130 · Entrada: 8 fallos del mismo usuario desde la misma IP bloquean esa combinación; 30 de una IP bloquean la IP; la IP real se toma del CDN solo si es de confianza', function () {
    contrasena_prueba(3, 'bodega-secreta-1');
    for ($i = 0; $i < 8; $i++) igual('Usuario o contraseña incorrectos.', intentar_entrar('bodega', 'mal', '10.1.1.1')['error'], "Fallo $i");
    igual('Demasiados intentos. Espera 15 minutos.', intentar_entrar('bodega', 'bodega-secreta-1', '10.1.1.1')['error'], 'Desde esa IP ya no entra ni con la contraseña buena');
    igual(3, intentar_entrar('bodega', 'bodega-secreta-1', '10.1.1.2')['uid'], 'Desde otra IP sí entra');
    igual(null, entrada_bloqueada('compras', '10.1.1.1'), 'La misma IP con otro usuario sigue pudiendo (solo 8 fallos)');
    for ($i = 0; $i < 22; $i++) intentar_entrar('usuario' . $i, 'mal', '10.1.1.1');
    afirmar(entrada_bloqueada('compras', '10.1.1.1') !== null, '30 fallos de una IP con cualquier usuario: la IP queda bloqueada');

    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.20, 203.0.113.7';
    igual('203.0.113.7', ip_cliente(), 'Sin cdn_ips: se usa REMOTE_ADDR (nadie falsea su IP con X-Forwarded-For)');
    $GLOBALS['CONFIG']['cdn_ips'] = ['203.0.113.0/24'];
    igual('198.51.100.20', ip_cliente(), 'REMOTE_ADDR del CDN de confianza: la primera IP de X-Forwarded-For');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = 'no-es-ip';
    igual('203.0.113.7', ip_cliente(), 'X-Forwarded-For inválido: REMOTE_ADDR');
    afirmar(ip_en_lista('2001:db8::5', ['2001:db8::/32']) && !ip_en_lista('2001:db9::5', ['2001:db8::/32']), 'Rangos IPv6');
    unset($GLOBALS['CONFIG']['cdn_ips'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
});

prueba('131 · Un intruso desde otras IPs no deja fuera al administrador: no se bloquea, cada intento espera más y se avisa a los administradores', function () {
    contrasena_prueba(1, 'admin-secreta-123');
    $GLOBALS['CONFIG']['telegram_bot_token'] = '123456789:' . str_repeat('A', 35);
    $enviados = [];
    usar_transporte(function ($m, $url, $enc, $cuerpo) use (&$enviados) {
        if (str_ends_with($url, '/sendMessage')) $enviados[] = json_decode((string)$cuerpo, true)['text'] ?? '';
        return ['http' => 200, 'cuerpo' => json_encode(['ok' => true, 'result' => []])];
    });
    try {
        q("UPDATE usuarios SET telegram_chat_id = '555' WHERE id = 1");
        $t0 = ml_ahora();
        for ($i = 0; $i < 12; $i++) intentar_entrar('admin', 'adivinando' . $i, '10.9.' . ($i % 4) . '.1');
        afirmar(ml_ahora() - $t0 >= 10, 'Los intentos esperan más cada vez (' . round(ml_ahora() - $t0, 1) . ' s en total, hasta 5 por intento)');
        igual(1, (int)valor("SELECT COUNT(*) FROM ajustes_app WHERE clave LIKE 'aviso\\_ataque\\_%'"), 'Se avisó una vez');
        afirmar((bool)array_filter($enviados, fn($t) => str_contains($t, 'Intentos de entrar con la cuenta "admin"')), 'El aviso llega por Telegram a los administradores');
        $r = intentar_entrar('admin', 'admin-secreta-123', '10.50.0.1');
        igual(1, $r['uid'], 'El administrador entra desde su propia IP: no quedó bloqueado');
    } finally {
        usar_transporte(null);
        unset($GLOBALS['CONFIG']['telegram_bot_token']);
    }
});

prueba('132 · Acciones de alto impacto piden la contraseña si no se confirmó en 10 minutos', function () {
    simuladores_limpios();
    cuenta_ml_prueba(1);
    q("UPDATE cuentas_ml SET modo_ventas = 'sombra' WHERE id = 1");
    contrasena_prueba(1, 'admin-secreta-123');
    $admin = como('admin');
    unset($_SESSION['reauth']);
    $_POST = [];
    falla(fn() => cambiar_modo_ventas_ml(1, 'real', $admin), 'Pasar a modo real sin contraseña', 'escribe otra vez tu contraseña');
    falla(fn() => cambiar_sincronizacion('ml', 1, false, $admin), 'Pausar la sincronización sin contraseña', 'escribe otra vez tu contraseña');
    falla(fn() => preparar_conexion_ml(1, $admin), 'Reconectar una cuenta conectada sin contraseña', 'escribe otra vez tu contraseña');
    falla(fn() => crear_llave_api('Sistema X', ['consultar'], $admin), 'Crear una llave de API sin contraseña', 'escribe otra vez tu contraseña');
    $base = ['id' => 3, 'nombre' => 'BODEGA PRUEBA', 'usuario' => 'bodega', 'activo' => '1'];
    falla(fn() => guardar_cuenta($base + ['rol' => 'compras'], $admin), 'Cambiar el rol sin contraseña', 'escribe otra vez tu contraseña');
    guardar_cuenta(['nombre' => 'BODEGA RENOMBRADA'] + $base + ['rol' => 'bodega'], $admin);
    igual('BODEGA RENOMBRADA', valor('SELECT nombre FROM usuarios WHERE id = 3'), 'Editar sin cambiar el rol no la pide');
    igual('sombra', valor('SELECT modo_ventas FROM cuentas_ml WHERE id = 1'), 'Nada cambió');

    $_POST = ['confirmar_pass' => 'equivocada'];
    falla(fn() => cambiar_modo_ventas_ml(1, 'real', $admin), 'Con la contraseña mal', 'Contraseña incorrecta');
    igual(1, (int)valor("SELECT COUNT(*) FROM intentos_login WHERE usuario = 'admin'"), 'El fallo cuenta para el bloqueo');
    $_POST = ['confirmar_pass' => 'admin-secreta-123'];
    cambiar_modo_ventas_ml(1, 'real', $admin);
    igual('real', valor('SELECT modo_ventas FROM cuentas_ml WHERE id = 1'), 'Con la contraseña buena se hace');
    $_POST = [];
    crear_llave_api('Sistema X', ['consultar'], $admin);
    guardar_cuenta($base + ['rol' => 'compras'], $admin);
    igual('compras', valor('SELECT rol FROM usuarios WHERE id = 3'), 'Durante 10 minutos ya no la vuelve a pedir');
    $_SESSION['reauth'] = time() - 11 * 60;
    falla(fn() => revocar_llave_api((int)valor('SELECT id FROM llaves_api'), $admin), 'A los 11 minutos la vuelve a pedir', 'escribe otra vez tu contraseña');
    $_SESSION['reauth'] = time();
});

prueba('133 · primer_admin solo existe con llave_instalacion en config.php y sin usuarios', function () {
    unset($GLOBALS['CONFIG']['llave_instalacion']);
    igual(false, primer_admin_disponible(0), 'Sin llave: no aparece aunque la tabla de usuarios esté vacía');
    $GLOBALS['CONFIG']['llave_instalacion'] = 'llave-de-instalacion-prueba';
    igual(true, primer_admin_disponible(0), 'Con llave y sin usuarios: aparece');
    igual(false, primer_admin_disponible(), 'Con usuarios: no aparece');
    unset($GLOBALS['CONFIG']['llave_instalacion']);
    ob_start();
    pagina_primer_admin('GET');
    $html = (string)ob_get_clean();
    afirmar(str_contains($html, 'Esa página no existe') && !str_contains($html, 'name="pass"'), 'Responde la página de no encontrado (404), sin formulario');
});

prueba('134 · Dos pasos (TOTP): el código válido entra, el vencido no y uno ya usado tampoco', function () {
    igual('287082', totp_codigo('12345678901234567890', intdiv(59, 30)), 'Vector del RFC 6238 (T = 59 s, SHA-1)');
    igual('081804', totp_codigo('12345678901234567890', intdiv(1111111109, 30)), 'Vector del RFC 6238 (T = 1111111109)');
    igual('12345678901234567890', base32_decodificar(base32_codificar('12345678901234567890')), 'Base32 ida y vuelta');
    $sec = totp_secreto_nuevo();
    falla(fn() => activar_dos_pasos(1, $sec, '000000' === totp_codigo($sec, totp_paso_actual()) ? '111111' : '000000'), 'No se activa con un código malo', 'no coincide');
    $codigos = activar_dos_pasos(1, $sec, totp_codigo($sec, totp_paso_actual()));
    igual(8, count($codigos), '8 códigos de respaldo');
    afirmar(str_starts_with((string)valor('SELECT totp_secreto_cifrado FROM usuarios WHERE id = 1'), 'v1:'), 'El secreto se guarda cifrado');
    igual('Ese código no es correcto o ya se usó.', verificar_segundo_paso(1, totp_codigo($sec, totp_paso_actual()), '10.2.0.1'), 'El código con el que se activó ya no vale otra vez');
    igual('Ese código no es correcto o ya se usó.', verificar_segundo_paso(1, totp_codigo($sec, totp_paso_actual() - 3), '10.2.0.1'), 'Un código de hace 90 s (vencido) no entra');
    q('UPDATE usuarios SET totp_ultimo_paso = totp_ultimo_paso - 5 WHERE id = 1');   // como si el último uso fuera de hace minutos
    igual(null, verificar_segundo_paso(1, totp_codigo($sec, totp_paso_actual()), '10.2.0.1'), 'El código vigente entra');
    igual(2, (int)valor("SELECT COUNT(*) FROM intentos_login WHERE usuario = 'admin'"), 'Los códigos malos cuentan para el mismo bloqueo que la contraseña');
    for ($i = 0; $i < 6; $i++) verificar_segundo_paso(1, '000001', '10.2.0.1');
    igual('Demasiados intentos. Espera 15 minutos.', verificar_segundo_paso(1, totp_codigo($sec, totp_paso_actual() + 1), '10.2.0.1'), 'Con 8 fallos se bloquea igual que la contraseña');
});

prueba('135 · Dos pasos: un código de respaldo sirve una sola vez', function () {
    $sec = totp_secreto_nuevo();
    $codigos = activar_dos_pasos(1, $sec, totp_codigo($sec, totp_paso_actual()));
    igual(0, (int)valor("SELECT COUNT(*) FROM usuarios_codigos_respaldo WHERE hash = ?", [$codigos[0]]), 'Se guardan como hash, no en claro');
    igual(null, verificar_segundo_paso(1, strtolower($codigos[0]), '10.3.0.1'), 'El código de respaldo entra (sin importar mayúsculas)');
    igual('Ese código no es correcto o ya se usó.', verificar_segundo_paso(1, $codigos[0], '10.3.0.1'), 'La segunda vez ya no');
    igual(7, codigos_respaldo_restantes(1), 'Quedan 7');
    igual(null, verificar_segundo_paso(1, str_replace('-', '', $codigos[1]), '10.3.0.1'), 'Otro sí entra (con o sin guion)');
});

prueba('136 · Con el ajuste encendido, un administrador sin dos pasos solo puede abrir la pantalla de activarlos', function () {
    guardar_ajuste('dos_pasos_obligatorio', '1');
    $admin = como('admin');
    igual(true, debe_activar_dos_pasos($admin, 'inicio'), 'Admin sin TOTP: a Inicio no');
    igual(true, debe_activar_dos_pasos($admin, 'integraciones'), 'Ni a Integraciones');
    igual(false, debe_activar_dos_pasos($admin, 'dos_pasos'), 'A la de activarlos sí');
    igual(false, debe_activar_dos_pasos($admin, 'salir'), 'Y puede salir');
    igual(true, debe_activar_dos_pasos(como('admin_cfo'), 'reportes'), 'Admin CFO igual');
    igual(false, debe_activar_dos_pasos(como('bodega'), 'inicio'), 'Los demás roles no están obligados');
    $admin = como('admin');
    $_SESSION['totp_nuevo'] = null;
    ob_start();
    pagina_dos_pasos('GET');
    $html = (string)ob_get_clean();
    afirmar(str_contains($html, 'antes de usar el sistema, activa la verificación') && str_contains($html, 'otpauth://totp/'), 'La pantalla pide activarla y da la clave y el enlace');
    $sec = base32_decodificar((string)$_SESSION['totp_nuevo']);
    activar_dos_pasos(1, $sec, totp_codigo($sec, totp_paso_actual()));
    igual(false, debe_activar_dos_pasos($admin, 'inicio'), 'Ya activa: entra a todo');
});

prueba('137 · Política de contenido en reporte: nonce en cada script en línea, sin onclick en el HTML y reportes con límite por hora', function () {
    foreach (glob(APP_DIR . '/views/*.php') as $f) {
        $s = (string)file_get_contents($f);
        preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>/', $s, $m);
        foreach ($m[0] as $tag) afirmar(str_contains($tag, 'nonce='), basename($f) . ": script en línea sin nonce ($tag)");
        afirmar(!preg_match('/\son(click|change|submit|input|load|error|key\w+)=/i', $s), basename($f) . ': manejador en línea (onclick…)');
    }
    afirmar(str_contains(politica_csp(), "script-src 'self' 'nonce-" . csp_nonce() . "'") && str_contains(politica_csp(), 'report-uri ?p=api_csp'), 'La política lleva el nonce de la petición y el report-uri');
    igual('reporte', csp_modo(), 'De fábrica: solo reporte');
    $rep = json_encode(['csp-report' => ['document-uri' => 'https://x/index.php?p=inicio', 'violated-directive' => 'script-src', 'blocked-uri' => 'inline', 'source-file' => 'https://x/index.php', 'line-number' => 12]]);
    igual(true, recibir_reporte_csp($rep), 'Guarda un reporte');
    igual(['script-src inline', 'en https://x/index.php?p=inicio · https://x/index.php:12'], array_values(fila("SELECT ruta, error FROM log_integracion WHERE origen = 'csp'")), 'Con directiva, recurso y dónde');
    igual(false, recibir_reporte_csp('no es json'), 'Lo que no es reporte no se guarda');
    for ($i = 0; $i < 105; $i++) recibir_reporte_csp($rep);
    igual(100, (int)valor("SELECT COUNT(*) FROM log_integracion WHERE origen = 'csp'"), 'Máximo 100 por hora');

    [$http, $enc] = pedir_servidor_local('/index.php?p=login');
    afirmar(isset($enc['content-security-policy-report-only']) && !isset($enc['content-security-policy']), 'La entrada manda la política en modo reporte');
    preg_match("/'nonce-([^']+)'/", $enc['content-security-policy-report-only'] ?? '', $n);
    afirmar(!empty($n[1]) && strlen($n[1]) >= 20, 'Con un nonce');
    igual(204, pedir_servidor_local('/index.php?p=api_csp')[0], 'El receptor de reportes responde 204 sin sesión');
});

prueba('138 · config.php fuera de la carpeta pública y evidencias fuera de la app', function () {
    $tmp = sys_get_temp_dir() . '/inv-cfg-' . bin2hex(random_bytes(4));
    mkdir("$tmp/public_html", 0700, true);
    try {
        igual("$tmp/public_html/config.php", archivo_configuracion("$tmp/public_html", 'litespeed', false), 'Sin archivo afuera: el config.php de siempre');
        file_put_contents("$tmp/inventario-config.php", "<?php return [];\n");
        igual("$tmp/inventario-config.php", archivo_configuracion("$tmp/public_html", 'litespeed', false), 'Con inventario-config.php un nivel arriba: ese gana');
        igual("$tmp/public_html/config.pruebas.php", archivo_configuracion("$tmp/public_html", 'cli', 'config.pruebas.php'), 'INVENTARIO_CONFIG solo en línea de comandos');
        igual("$tmp/inventario-config.php", archivo_configuracion("$tmp/public_html", 'litespeed', 'config.pruebas.php'), 'En el servidor web INVENTARIO_CONFIG no cuenta');
    } finally {
        @unlink("$tmp/inventario-config.php");
        @rmdir("$tmp/public_html");
        @rmdir($tmp);
    }
    igual(BASE_DIR . '/datos/evidencias/a.jpg', archivo_evidencia('datos/evidencias/a.jpg'), 'Evidencias: datos/evidencias de fábrica');
    $GLOBALS['CONFIG']['carpeta_evidencias'] = '/home/usuario/evidencias/';
    igual('/home/usuario/evidencias/a.jpg', archivo_evidencia('datos/evidencias/a.jpg'), 'Con carpeta_evidencias absoluta afuera: la misma ruta guardada apunta allá');
    $GLOBALS['CONFIG']['carpeta_evidencias'] = BASE_DIR . '/assets/subidas';
    igual(BASE_DIR . '/datos/evidencias/a.jpg', archivo_evidencia('datos/evidencias/a.jpg'), 'Una carpeta dentro de la app no se acepta');
    unset($GLOBALS['CONFIG']['carpeta_evidencias']);
    igual(null, archivo_evidencia('datos/evidencias/../../config.php'), 'Sin escaparse con ..');
    igual(null, archivo_evidencia('config.php'), 'Solo rutas de evidencias');
});

prueba('139 · Bitácora encadenada: un renglón cambiado o borrado se detecta desde ahí', function () {
    for ($i = 1; $i <= 6; $i++) bitacora('configuracion', "Cambio $i de prueba");
    q('UPDATE bitacora SET creado = NOW() - INTERVAL 5 MINUTE');
    igual(6, sellar_bitacora(2), 'Sella los 6 (de más de 2 minutos)');
    bitacora('configuracion', 'Recién hecho');
    igual(0, sellar_bitacora(2), 'El recién hecho espera');
    $v = verificar_cadena_bitacora();
    igual([7, 6, 1, null], [$v['revisados'], $v['sellados'], $v['sin_sellar'], $v['roto_en']], 'Cadena íntegra; el último, por sellar');
    $ids = array_map('intval', array_column(filas('SELECT id FROM bitacora ORDER BY id'), 'id'));
    q("UPDATE bitacora SET detalle = 'Cambio maquillado' WHERE id = ?", [$ids[2]]);
    igual($ids[2], verificar_cadena_bitacora()['roto_en'], 'Un detalle cambiado rompe la cadena en ese renglón');
    q("UPDATE bitacora SET detalle = 'Cambio 3 de prueba' WHERE id = ?", [$ids[2]]);
    igual(null, verificar_cadena_bitacora()['roto_en'], 'Restaurado: vuelve a cuadrar');
    q('DELETE FROM bitacora WHERE id = ?', [$ids[3]]);
    igual($ids[4], verificar_cadena_bitacora()['roto_en'], 'Un renglón borrado rompe la cadena en el siguiente');
});

prueba('140 · Rotar la llave de cifrado: con la anterior en config todo sigue abriendo y rotar_secretos lo pasa a la nueva', function () {
    $vieja = (string)config('llave_cifrado');
    $nueva = base64_encode(random_bytes(32));
    cuenta_ml_prueba(1);
    q('UPDATE cuentas_ml SET access_token_cifrado = ?, refresh_token_cifrado = ? WHERE id = 1', [cifrar('APP_USR-acceso'), cifrar('TG-refresco')]);
    try {
        $GLOBALS['CONFIG']['llave_cifrado'] = $nueva;
        falla(fn() => descifrar((string)valor('SELECT access_token_cifrado FROM cuentas_ml WHERE id = 1')), 'Sin la anterior, lo viejo no abre', 'llave_cifrado_anterior');
        $GLOBALS['CONFIG']['llave_cifrado_anterior'] = $vieja;
        igual('APP_USR-acceso', descifrar((string)valor('SELECT access_token_cifrado FROM cuentas_ml WHERE id = 1')), 'Con la anterior en config, abre');
        igual(['cambiados' => 2, 'ya_nuevos' => 0, 'errores' => 0], rotar_secretos(), 'Cifra de nuevo los 2 secretos');
        igual(['cambiados' => 0, 'ya_nuevos' => 2, 'errores' => 0], rotar_secretos(), 'La segunda vez ya están con la nueva');
        unset($GLOBALS['CONFIG']['llave_cifrado_anterior']);
        igual(['APP_USR-acceso', 'TG-refresco'], [descifrar((string)valor('SELECT access_token_cifrado FROM cuentas_ml WHERE id = 1')), descifrar((string)valor('SELECT refresh_token_cifrado FROM cuentas_ml WHERE id = 1'))],
            'Sin la anterior, todo abre con la nueva');
    } finally {
        $GLOBALS['CONFIG']['llave_cifrado'] = $vieja;
        unset($GLOBALS['CONFIG']['llave_cifrado_anterior']);
    }
});

prueba('141 · Retención de la cola: se borran hechos e ignorados de más de 14 días; los pendientes y los errores se quedan', function () {
    $ins = fn(string $estado, int $dias, string $r) => q("INSERT INTO eventos_entrantes (origen, tema, recurso, clave_unica, cuerpo, estado, recibido, procesado)
        VALUES ('ml', 'items', ?, ?, '{}', ?, NOW() - INTERVAL ? DAY, IF(? IN ('hecho','ignorado','error'), NOW() - INTERVAL ? DAY, NULL))", [$r, hash('sha256', $r), $estado, $dias, $estado, $dias]);
    $ins('hecho', 20, 'a'); $ins('ignorado', 15, 'b'); $ins('hecho', 3, 'c');
    $ins('pendiente', 30, 'd'); $ins('error', 30, 'e'); $ins('procesando', 30, 'f');
    igual(2, purgar_eventos_viejos(), 'Borra el hecho de 20 días y el ignorado de 15');
    igual(['c', 'd', 'e', 'f'], array_column(filas('SELECT recurso FROM eventos_entrantes ORDER BY recurso'), 'recurso'), 'Se quedan el reciente, el pendiente, el de error y el que se procesa');
    guardar_ajuste('retencion_eventos_dias', '2');
    igual(1, purgar_eventos_viejos(), 'Con 2 días de retención, también el de 3 días');
});

prueba('142 · Woo: una entrega repetida (mismo X-WC-Webhook-Delivery-ID) no crea otro evento, aunque cambie el cuerpo', function () {
    simuladores_limpios();
    $tienda = tienda_woo_prueba('secreto-bueno');
    $pedido = ['id' => 701, 'number' => '701', 'status' => 'processing', 'line_items' => []];
    [$cuerpo, $enc] = woo_falso_webhook('order.created', $pedido, 'secreto-bueno', 'entrega-77');
    [$h1, $id1] = woo_recibir_webhook($tienda, $cuerpo, $enc);
    igual(200, $h1, 'La primera entrega se acepta');
    afirmar($id1 !== null, 'Crea el evento');
    // Woo reintenta la misma entrega; su cuerpo puede traer otra fecha de modificación.
    [$cuerpo2, $enc2] = woo_falso_webhook('order.created', $pedido + ['date_modified_gmt' => '2026-12-29T10:00:00'], 'secreto-bueno', 'entrega-77');
    [$h2, $id2] = woo_recibir_webhook($tienda, $cuerpo2, $enc2);
    igual([200, null], [$h2, $id2], 'El reintento responde 200 sin crear evento');
    igual(1, (int)valor("SELECT COUNT(*) FROM eventos_entrantes WHERE origen = 'woo'"), 'Un solo evento');
    [$cuerpo3, $enc3] = woo_falso_webhook('order.created', $pedido, 'secreto-bueno', 'entrega-78');
    afirmar(woo_recibir_webhook($tienda, $cuerpo3, $enc3)[1] !== null, 'Otra entrega (otro id) sí se guarda');
});

prueba('143 · Los cron no corren por URL (403), ni con ?llave=', function () {
    [$http] = pedir_servidor_local('/cron/procesar_eventos.php?llave=' . rawurlencode((string)config('cron_llave', 'x')));
    igual(403, $http, 'procesar_eventos por URL');
    [$http] = pedir_servidor_local('/cron/alertas.php?llave=' . rawurlencode((string)config('cron_llave', 'x')));
    igual(403, $http, 'alertas por URL');
    afirmar(!str_contains((string)file_get_contents(BASE_DIR . '/cron/_comun.php'), "\$_GET['llave']"), '_comun.php ya no lee ?llave=');
});

prueba('148 · Listas → Submarcas filtrada por una marca con submarcas abre bien; un error de la base en una pantalla da "Intenta de nuevo" (503) y queda en error_log con el SQLSTATE', function () {
    como('admin');
    $marca = agregar_a_catalogo('marca', 'Umarex')['id'];
    agregar_a_catalogo('submarca', 'Walther', $marca);
    agregar_a_catalogo('submarca', 'Glock', $marca);
    $antes = $_GET;
    $_GET = ['p' => 'listas', 'tab' => 'submarca', 'marca' => (string)$marca];
    ob_start();
    try { pagina_listas('GET'); } finally { $html = (string)ob_get_clean(); $_GET = $antes; }
    afirmar(str_contains($html, 'WALTHER') && str_contains($html, 'GLOCK'), 'Muestra las submarcas de la marca');

    // Manejador directo: anota pantalla y SQLSTATE, y responde con la página de "Intenta de nuevo".
    $log = tempnam(sys_get_temp_dir(), 'log');
    $previo = ini_set('error_log', $log);
    $ex = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
    $ex->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
    ob_start();
    $nivel = ob_get_level();
    ob_start();
    echo 'medio renglón de la vista que falló';
    manejar_error_bd($ex, 'listas', false, $nivel);
    $salida = (string)ob_get_clean();   // el manejador cerró el buffer de la "vista"; este es el de captura
    ini_set('error_log', (string)$previo);
    $escrito = (string)file_get_contents($log);
    @unlink($log);
    afirmar(str_contains($salida, 'Intenta de nuevo') && !str_contains($salida, 'medio renglón'), 'Página de "Intenta de nuevo", sin lo que la vista alcanzó a escribir');
    afirmar(str_contains($escrito, 'Pantalla listas') && str_contains($escrito, 'SQLSTATE HY000 [1205]'), "error_log con pantalla y SQLSTATE ($escrito)");

    // De punta a punta: con la base inalcanzable, index.php responde 503 con "Intenta de nuevo", no un 500 en blanco.
    $cfg = tempnam(sys_get_temp_dir(), 'cfg') . '.php';
    file_put_contents($cfg, '<?php $c = require ' . var_export(realpath((string)getenv('INVENTARIO_CONFIG')) ?: BASE_DIR . '/' . getenv('INVENTARIO_CONFIG'), true) . "; \$c['db']['name'] = 'no_existe_inventario'; return \$c;");
    [$http, $enc] = pedir_servidor_local('/index.php?p=listas&tab=submarca&marca=' . $marca, $cfg, $cuerpo);
    @unlink($cfg);
    igual(503, $http, 'Responde 503');
    afirmar(str_contains((string)$cuerpo, 'Intenta de nuevo'), 'Con el mensaje');
    igual('5', $enc['retry-after'] ?? null, 'Retry-After');
});

prueba('149 · Manifiesto: la herramienta lista cada archivo del commit con su sha256, y Seguridad → Archivos encuentra sobrantes y distintos (solo el principal)', function () {
    // La herramienta, sobre el repositorio real.
    $salida = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_DIR . '/herramientas/manifiesto.php') . ' --permitir-cambios 2>&1');
    $m = json_decode((string)@file_get_contents(BASE_DIR . '/manifiesto.json'), true);
    @unlink(BASE_DIR . '/manifiesto.json');
    afirmar(is_array($m) && preg_match('/^[0-9a-f]{40}$/', (string)($m['commit'] ?? '')), "Manifiesto con commit ($salida)");
    igual(hash_file('sha256', BASE_DIR . '/index.php'), $m['archivos']['index.php'] ?? null, 'index.php con su sha256');
    afirmar(!isset($m['archivos']['config.php']) && !isset($m['archivos']['manifiesto.json']), 'Sin config.php ni el propio manifiesto');

    // La comparación, sobre una carpeta de juguete.
    $d = sys_get_temp_dir() . '/manifiesto_' . bin2hex(random_bytes(4));
    foreach (['app', 'datos/evidencias', '.git', 'assets/subidas'] as $c) mkdir("$d/$c", 0777, true);
    file_put_contents("$d/index.php", 'hola');
    file_put_contents("$d/app/a.php", 'original');
    file_put_contents("$d/app/borrado.php", 'x');
    file_put_contents("$d/assets/subidas/.htaccess", 'deny');
    $hashes = [];
    foreach (['index.php', 'app/a.php', 'app/borrado.php', 'assets/subidas/.htaccess'] as $f) $hashes[$f] = hash_file('sha256', "$d/$f");
    file_put_contents("$d/manifiesto.json", json_encode(['commit' => str_repeat('a', 40), 'generado' => date('c'), 'archivos' => $hashes + ['tests/x.php' => 'f']]));
    unlink("$d/app/borrado.php");
    file_put_contents("$d/app/a.php", 'cambiado a mano');
    file_put_contents("$d/app/viejo.php", 'de la versión anterior');
    foreach (['config.php', 'error_log', 'datos/evidencias/f.jpg', '.git/HEAD', 'assets/subidas/logo.png', 'app/.user.ini'] as $f) file_put_contents("$d/$f", 'no se revisa');
    $r = archivos_contra_manifiesto($d);
    shell_exec('rm -rf ' . escapeshellarg($d));
    afirmar($r['manifiesto'], 'Lee el manifiesto');
    igual(['app/viejo.php'], $r['sobrantes'], 'Sobrante: el de la versión anterior (no config, datos, .git, subidas ni error_log)');
    igual(['app/a.php'], $r['distintos'], 'Distinto: el cambiado a mano');
    igual(['app/borrado.php', 'tests/x.php'], $r['faltan'], 'Faltan');
    igual(false, archivos_contra_manifiesto(sys_get_temp_dir() . '/no_existe_' . bin2hex(random_bytes(3)))['manifiesto'], 'Sin manifiesto lo dice');

    // La pestaña: el principal la ve; un Admin CFO no.
    $ver = function (string $rol) {
        como($rol);
        $antes = $_GET;
        $_GET = ['p' => 'seguridad', 'pestana' => 'archivos'];
        ob_start();
        try { pagina_seguridad('GET'); } finally { $html = (string)ob_get_clean(); $_GET = $antes; }
        return $html;
    };
    afirmar(str_contains($ver('admin'), 'Revisar archivos ahora'), 'El principal ve la pestaña');
    afirmar(!str_contains($ver('admin_cfo'), 'Revisar archivos ahora'), 'Un Admin CFO no');
    como('admin');
});

/**
 * Entra por el servidor local como lo haría el navegador (cookie + CSRF) y regresa lo que pasó:
 * ['login' => [código, Location, html], 'inicio' => [código, Location, html]].
 */
function entrar_por_servidor(string $usuario, string $pass): array
{
    $puerto = 19000 + random_int(0, 999);
    $cmd = sprintf('INVENTARIO_CONFIG=%s exec %s -d display_errors=0 -d log_errors=0 -S 127.0.0.1:%d -t %s',
        escapeshellarg((string)getenv('INVENTARIO_CONFIG')), escapeshellarg(PHP_BINARY), $puerto, escapeshellarg(BASE_DIR));
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubos);
    $cookie = '';
    $pedir = function (string $metodo, string $ruta, array $post = []) use ($puerto, &$cookie) {
        $op = ['method' => $metodo, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
               'header' => ($cookie !== '' ? "Cookie: $cookie\r\n" : '') . ($post ? "Content-Type: application/x-www-form-urlencoded\r\n" : '')];
        if ($post) $op['content'] = http_build_query($post);
        $html = @file_get_contents("http://127.0.0.1:$puerto$ruta", false, stream_context_create(['http' => $op]));
        $codigo = 0; $ubicacion = '';
        foreach ($http_response_header ?? [] as $l) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $l, $m)) $codigo = (int)$m[1];
            if (stripos($l, 'Location:') === 0) $ubicacion = trim(substr($l, 9));
            if (stripos($l, 'Set-Cookie:') === 0) $cookie = explode(';', trim(substr($l, 11)))[0];
        }
        return [$codigo, $ubicacion, (string)$html];
    };
    try {
        for ($i = 0; $i < 50; $i++) { usleep(100000); [$c, , $html] = $pedir('GET', '/index.php?p=login'); if ($c) break; }
        preg_match('/name="csrf" value="([^"]+)"/', $html, $m);
        $login = $pedir('POST', '/index.php?p=login', ['csrf' => $m[1] ?? '', 'usuario' => $usuario, 'pass' => $pass]);
        $inicio = $pedir('GET', '/index.php?p=inicio');
        return ['login' => $login, 'inicio' => $inicio];
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
}

prueba('150 · Dos pasos opcional: apagada de fábrica el administrador entra directo; encendida se le manda a activarla; quien ya la tiene sigue con el segundo paso', function () {
    contrasena_prueba(1, 'clave-de-prueba-150');
    igual(false, dos_pasos_exigida(), 'Apagada de fábrica');
    igual(false, debe_activar_dos_pasos(como('admin'), 'inicio'), 'Sin el ajuste no se exige');
    $r = entrar_por_servidor('admin', 'clave-de-prueba-150');
    igual([302, '?p=inicio'], [$r['login'][0], $r['login'][1]], 'Entra con la contraseña');
    igual(200, $r['inicio'][0], 'Y abre Inicio directo, sin pasar por ?p=dos_pasos');

    guardar_ajuste('dos_pasos_obligatorio', '1');
    q('DELETE FROM intentos_login');
    $r = entrar_por_servidor('admin', 'clave-de-prueba-150');
    igual([302, '?p=dos_pasos'], [$r['inicio'][0], $r['inicio'][1]], 'Con el ajuste en 1 se le manda a activarla');

    guardar_ajuste('dos_pasos_obligatorio', '0');
    $sec = totp_secreto_nuevo();
    activar_dos_pasos(1, $sec, totp_codigo($sec, totp_paso_actual()));
    $r = entrar_por_servidor('admin', 'clave-de-prueba-150');
    igual(200, $r['login'][0], 'Con TOTP activo, la contraseña no basta para entrar');
    afirmar(str_contains($r['login'][2], 'name="codigo"'), 'Pide el código aunque el ajuste esté en 0');
    igual([302, '?p=login'], [$r['inicio'][0], $r['inicio'][1]], 'Sin el código no abre Inicio');
});

prueba('151 · Desactivar pide la contraseña y un código; solo el administrador principal cambia el interruptor', function () {
    $admin = como('admin');
    contrasena_prueba(1, 'clave-de-prueba-151');
    $sec = totp_secreto_nuevo();
    $codigos = activar_dos_pasos(1, $sec, totp_codigo($sec, totp_paso_actual()));
    falla(fn() => desactivar_dos_pasos($admin, '', 'X', '10.5.0.1'), 'Sin contraseña', 'escribe otra vez tu contraseña');
    falla(fn() => desactivar_dos_pasos($admin, 'mala-mala-mala', $codigos[0], '10.5.0.1'), 'Contraseña mala', 'Contraseña incorrecta');
    falla(fn() => desactivar_dos_pasos($admin, 'clave-de-prueba-151', '', '10.5.0.1'), 'Sin código', 'Escribe el código');
    falla(fn() => desactivar_dos_pasos($admin, 'clave-de-prueba-151', '000000' === totp_codigo($sec, totp_paso_actual()) ? '111111' : '000000', '10.5.0.1'), 'Código malo', 'no es correcto');
    afirmar(dos_pasos_activo(1), 'Sigue activa tras los intentos fallidos');
    desactivar_dos_pasos($admin, 'clave-de-prueba-151', $codigos[0], '10.5.0.1');
    afirmar(!dos_pasos_activo(1), 'Con contraseña y código de respaldo se desactiva');
    igual(0, (int)valor('SELECT COUNT(*) FROM usuarios_codigos_respaldo WHERE usuario_id = 1'), 'Se borran los códigos de respaldo');
    afirmar((bool)valor("SELECT 1 FROM bitacora WHERE detalle LIKE '%desactivó su verificación en dos pasos%'"), 'Queda en la bitácora');

    // Con el ajuste encendido, un administrador no la puede desactivar.
    $sec = totp_secreto_nuevo();
    activar_dos_pasos(1, $sec, totp_codigo($sec, totp_paso_actual()));
    guardar_ajuste('dos_pasos_obligatorio', '1');
    falla(fn() => desactivar_dos_pasos($admin, 'clave-de-prueba-151', 'X', '10.5.0.1'), 'Obligatoria: no se desactiva', 'Es obligatoria');
    guardar_ajuste('dos_pasos_obligatorio', '0');

    // El interruptor: solo el principal, con contraseña, y queda en la bitácora.
    falla(fn() => cambiar_exigir_dos_pasos(true, como('admin_cfo')), 'Un Admin CFO no lo cambia', 'Solo el administrador principal');
    $_SESSION['reauth'] = 0;
    falla(fn() => cambiar_exigir_dos_pasos(true, $admin), 'El principal sin contraseña reciente', 'contraseña');
    igual(false, dos_pasos_exigida(), 'Sigue apagado');
    $_SESSION['reauth'] = time();
    igual(true, cambiar_exigir_dos_pasos(true, $admin), 'El principal lo enciende');
    igual(true, dos_pasos_exigida(), 'Encendido');
    igual(false, cambiar_exigir_dos_pasos(true, $admin), 'Sin cambio, nada');
    igual(true, cambiar_exigir_dos_pasos(false, $admin), 'Y lo apaga');
    igual(2, (int)valor("SELECT COUNT(*) FROM bitacora WHERE tipo = 'configuracion' AND detalle LIKE '%verificación en dos pasos%'"), 'Los dos cambios en la bitácora');

    // Pantallas: el principal ve el interruptor; un Admin CFO solo el estado.
    $ver = function (string $rol) {
        como($rol);
        ob_start();
        try { pagina_configuracion('GET'); } finally { $html = (string)ob_get_clean(); }
        return $html;
    };
    afirmar(str_contains($ver('admin'), 'name="exigir"'), 'El principal ve el interruptor');
    $cfo = $ver('admin_cfo');
    afirmar(!str_contains($cfo, 'name="exigir"') && str_contains($cfo, 'Solo el administrador principal lo cambia'), 'Un Admin CFO solo ve el estado');
    como('admin');
});

prueba('207 · Menú con nombres: no falta ninguna opción de Ajustes en ningún rol, ni se ofrece lo que no puede abrir', function () {
    $abrir = function (string $rol): array {
        if ($rol !== 'full') como($rol);
        else {   // no tiene usuario de prueba fijo
            q("INSERT INTO usuarios (nombre, usuario, pass_hash, rol, activo) VALUES ('MENU FULL', 'menu_full', 'x', 'full', 1)");
            $GLOBALS['__usuario_api'] = fila("SELECT id, nombre, usuario, email, rol, roles_extra FROM usuarios WHERE usuario = 'menu_full'");
        }
        $_GET = ['p' => 'inicio'];
        ob_start();
        try { vista('ajustes', ['titulo' => 'Ajustes', 'opciones' => opciones_ajustes(), 'contadores' => contadores_menu()]); } finally { $html = (string)ob_get_clean(); }
        $i = (int)strpos($html, '<dialog class="hoja');
        return [$html, substr($html, $i, (int)strpos($html, '</dialog>', $i) - $i)];
    };
    $admin = ['Precios y envíos', 'Mínimos sugeridos', 'Listas', 'Importar', 'Integraciones', 'Telegram', 'Alertas', 'Historial', 'Usuarios', 'Bitácora', 'Seguridad', 'Auditoría', 'Configuración'];
    $esperado = ['admin' => $admin, 'admin_cfo' => array_values(array_diff($admin, ['Auditoría'])), 'paqueteria' => ['Historial'], 'ventas' => [], 'compras' => ['Alertas'],
        'bajador' => ['Historial'], 'bodega' => ['Listas', 'Alertas', 'Historial'], 'full' => ['Integraciones', 'Alertas']];
    foreach (array_keys(NOMBRES_ROL) as $rol) {
        [$html, $menu] = $abrir($rol);
        $paginas = array_merge(['cuenta', 'guia', 'ajustes'], ...array_map(fn($g) => array_map(fn($o) => substr($o['url'], 3), $g), array_values(opciones_menu())));
        igual([], array_values(array_diff(array_column(opciones_ajustes(), 0), $paginas)), "$rol: todo lo de Ajustes está en el Menú");
        igual([], array_values(array_diff(array_column(pestanas_visibles('ajustes'), 0), $paginas)), "$rol: y todas las pestañas de Ajustes");
        igual([], array_values(array_diff($paginas, ['guia', 'ajustes'], array_column(opciones_ajustes(), 0))), "$rol: cada opción del Menú tiene su explicación");
        // Lista exacta por rol: cada una se abrió con su cuenta y respondió 200. Si cambias un permiso, vuelve a comprobarlo.
        igual($esperado[$rol], array_merge([], ...array_map(fn($g) => array_column($g, 'texto'), array_values(opciones_menu()))), "$rol: ve exactamente lo que puede abrir");
        foreach (opciones_menu() as $ops) foreach ($ops as $o) {
            afirmar(str_contains($menu, 'href="' . e($o['url']) . '"') && str_contains($menu, e($o['texto'])), "$rol: se ve {$o['texto']}");
            afirmar(str_contains(icono($o['icono']), '<path') || str_contains(icono($o['icono']), '<circle'), "{$o['texto']} tiene ícono");
        }
        foreach (['?p=cuenta', '?p=guia', '?p=salir', '?p=ajustes', 'data-tema-toggle'] as $x) afirmar(str_contains($menu, $x), "$rol: $x está en el Menú");
        igual(1, substr_count($html, 'data-abrir-menu'), "$rol: un solo botón Menú");
        afirmar(!str_contains($html, 'ajustes-btn'), "$rol: ya no hay un segundo ícono parecido al sol");
    }
    [, $menu] = $abrir('paqueteria');
    foreach (['p=precios', 'p=integraciones', 'p=usuarios', 'p=seguridad', 'p=listas', 'p=importar', 'p=alertas', 'p=configuracion'] as $x) afirmar(!str_contains($menu, $x), "Paquetería no ve $x");

    como('admin');
    foreach ([['precios', [], 'Precios y envíos'], ['reglas', [], 'Alertas'], ['seguridad', [], 'Seguridad'], ['seguridad', ['pestana' => 'bitacora'], 'Bitácora'],
              ['resurtir', ['ver' => 'sugeridos'], 'Mínimos sugeridos'], ['resurtir', [], ''], ['inicio', [], '']] as [$p, $get, $texto]) {
        $_GET = ['p' => $p] + $get;
        igual($texto, opcion_menu_actual($p), "Se marca dónde estás: $p");
    }
    como('compras');
    $_GET = ['p' => 'resurtir', 'ver' => 'sugeridos'];
    igual('', opcion_menu_actual('resurtir'), 'No se marca una opción que el rol no tiene');
    $_GET = [];
});
