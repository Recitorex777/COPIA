<?php
declare(strict_types=1);

/* ---------- Acceso ---------- */

function pagina_primer_admin(string $metodo): void
{
    if ((int)valor('SELECT COUNT(*) FROM usuarios') > 0) redirigir('?p=login');
    $error = null;
    if ($metodo === 'POST') {
        $nombre = trim($_POST['nombre'] ?? '');
        $usuario = mb_strtolower(trim($_POST['usuario'] ?? ''));
        $pass = (string)($_POST['pass'] ?? '');
        if ($nombre === '' || !preg_match('/^[a-z0-9._-]{3,50}$/', $usuario)) $error = 'Escribe nombre y un usuario de 3 a 50 letras o números, sin espacios.';
        elseif ($problema = problema_clave($pass, $usuario)) $error = $problema;
        else {
            transaccion(function () use ($nombre, $usuario, $pass) {
                q('INSERT INTO usuarios (nombre, usuario, email, pass_hash, rol) VALUES (?,?,?,?,?)',
                    [$nombre, $usuario, trim($_POST['email'] ?? '') ?: null, password_hash($pass, PASSWORD_DEFAULT), 'admin']);
                bitacora('crear', 'usuario', (int)db()->lastInsertId(), $usuario . ' (primer administrador)', [], ['nombre' => $nombre, 'rol' => 'admin'], $usuario);
            });
            flash('Administrador creado. Ya puedes entrar.');
            redirigir('?p=login');
        }
    }
    vista('primer_admin', ['error' => $error, 'titulo' => 'Crear administrador', 'sin_menu' => true]);
}

function pagina_login(string $metodo): void
{
    if (usuario()) redirigir('?p=inicio');
    $error = null;
    if ($metodo === 'POST') {
        $usuario = mb_substr(mb_strtolower(trim((string)($_POST['usuario'] ?? ''))), 0, 50);
        $pass = (string)($_POST['pass'] ?? '');
        $usuario = strtr($usuario, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']); // el teclado del celular corrige "jose" a "José"
        // Lo que no puede ser un usuario se cuenta aparte: así nadie llena desde aquí el contador de los 2 pasos ("2p:1").
        if (!preg_match('/^[a-z0-9._-]{3,50}$/D', $usuario)) $usuario = '?';
        $fallos = anotar_intento($usuario);
        if ($fallos === null) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
        } else {
            $u = fila('SELECT id, usuario, pass_hash, rol, sesion FROM usuarios WHERE usuario = ? AND activo = 1', [$usuario]);
            // Si el usuario no existe se hace el mismo trabajo: el tiempo de respuesta no debe delatarlo.
            if (!$u) password_hash($pass, PASSWORD_DEFAULT);
            if ($u && password_verify($pass, $u['pass_hash'])) {
                olvidar_intentos($usuario);
                if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                    q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
                }
                if ($u['rol'] === 'admin') {
                    session_regenerate_id(true);
                    pedir_verificacion((int)$u['id'], (int)$u['sesion']);
                    redirigir('?p=verificar');
                }
                abrir_sesion($u, false);
                redirigir('?p=inicio');
            }
            if ($fallos === FALLOS_PERSONA) bitacora('bloqueo', 'sesion', null, FALLOS_PERSONA . ' contraseñas incorrectas seguidas', [], [], $usuario);
            $error = 'Usuario o contraseña incorrectos.';
        }
    }
    vista('login', ['error' => $error, 'titulo' => 'Entrar', 'sin_menu' => true]);
}

/** Segundo paso del acceso: pide el código o, la primera vez, enlaza la app de autenticación del celular. */
function pagina_verificar(string $metodo): void
{
    $u = usuario_por_verificar();
    if (!$u) {
        if (usuario()) redirigir('?p=inicio');
        flash('Escribe otra vez tu usuario y contraseña.', 'aviso');
        redirigir('?p=login');
    }
    if (llave_2fa('secreto') === null) {
        http_response_code(500);
        vista('error', ['titulo' => 'Falta configurar los 2 pasos', 'sin_menu' => true,
            'mensaje' => "Agrega 'llave_2fa' en config.php con al menos 32 caracteres al azar (viene explicada en config.example.php) y vuelve a entrar."]);
        return;
    }
    $uid = (int)$u['id'];
    $configurar = $_SESSION['verificar']['configurar'] || $u['totp_secreto'] === null;
    if ($configurar && empty($_SESSION['verificar']['secreto'])) $_SESSION['verificar']['secreto'] = base64_encode(random_bytes(20));
    $secreto = $configurar ? base64_decode($_SESSION['verificar']['secreto']) : '';
    $error = null;
    if ($metodo === 'POST') {
        $texto = mb_substr((string)($_POST['codigo'] ?? ''), 0, 40);
        $fallos = anotar_intento_codigo($uid);
        if ($fallos === null) {
            $error = 'Demasiados códigos incorrectos. Espera 15 minutos.';
        } elseif ($configurar) {
            $paso = paso_totp($secreto, preg_replace('/\s+/', '', $texto));
            if ($paso !== null) {
                $codigos = transaccion(function () use ($u, $uid, $secreto, $paso) {
                    // Si alguien más lo enlazó mientras tanto, "sesion" ya cambió y aquí no se guarda nada.
                    $ok = q('UPDATE usuarios SET totp_secreto = ?, totp_ultimo = ?, sesion = sesion + 1 WHERE id = ? AND sesion = ?', [cifrar_secreto($secreto, $uid), $paso, $uid, $u['sesion']])->rowCount();
                    if (!$ok) return null;
                    bitacora('activar_2p', 'usuario', $uid, $u['usuario'], [], [], $u['usuario']);
                    return nuevos_codigos_respaldo($uid);
                });
                if (!$codigos) redirigir('?p=login');
                q('DELETE FROM intentos_login WHERE usuario = ?', ["2p:$uid"]);
                abrir_sesion(['sesion' => $u['sesion'] + 1] + $u, true);
                $_SESSION['codigos_respaldo'] = $codigos;
                redirigir('?p=codigos_respaldo');
            }
            $error = 'Ese código no es correcto. Escribe el que se ve ahora en tu app; si acaba de cambiar, usa el nuevo.';
        } else {
            try {
                $con = gastar_codigo($uid, $texto);
            } catch (RuntimeException $ex) {
                vista('error', ['titulo' => 'No se puede verificar', 'mensaje' => $ex->getMessage(), 'sin_menu' => true]);
                return;
            }
            if ($con) {
                q('DELETE FROM intentos_login WHERE usuario = ?', ["2p:$uid"]);
                abrir_sesion($u, true);
                if ($con === 'respaldo') {
                    $quedan = (int)valor('SELECT COUNT(*) FROM codigos_respaldo WHERE usuario_id = ?', [$uid]);
                    bitacora('respaldo_2p', 'usuario', $uid, "{$u['usuario']} (quedan $quedan)", [], [], $u['usuario']);
                    $_SESSION['con_respaldo'] = time() + 600; // para enlazar otro celular sin gastar un segundo código
                    flash("Entraste con un código de respaldo; ya no sirve otra vez. Te quedan $quedan. Si cambiaste de celular, enlaza el nuevo aquí: en los próximos 10 minutos solo pide tu contraseña.", 'aviso');
                    redirigir('?p=cuenta');
                }
                redirigir('?p=inicio');
            }
            $error = 'Código incorrecto o ya usado. Espera a que cambie en tu app y escribe el nuevo.';
        }
        if ($fallos === FALLOS_CODIGO) bitacora('bloqueo', 'sesion', null, FALLOS_CODIGO . ' códigos de 2 pasos incorrectos seguidos', [], [], $u['usuario']);
    }
    header('Cache-Control: no-store');
    vista('verificar', ['titulo' => 'Verificación en 2 pasos', 'sin_menu' => true, 'error' => $error, 'configurar' => $configurar,
        'uri' => $configurar ? uri_totp($secreto, $u['usuario']) : '', 'clave' => $configurar ? a_base32($secreto) : '']);
}

/** Muestra los códigos de respaldo recién creados hasta que la persona dice que ya los guardó. */
function pagina_codigos_respaldo(string $metodo): void
{
    if ($metodo === 'POST' || empty($_SESSION['codigos_respaldo'])) {
        unset($_SESSION['codigos_respaldo']);
        redirigir('?p=inicio');
    }
    header('Cache-Control: no-store');
    vista('codigos_respaldo', ['titulo' => 'Códigos de respaldo', 'sin_menu' => true, 'codigos' => $_SESSION['codigos_respaldo']]);
}

function pagina_salir(string $metodo): void
{
    // Solo por POST (con token): un enlace en otra página no puede cerrar la sesión.
    if ($metodo !== 'POST') redirigir('?p=inicio');
    $_SESSION = [];
    session_destroy();
    redirigir('?p=login');
}

/* ---------- Inicio ---------- */

/** Condición SQL (alias r = reglas_alerta) para que cada rol vea y atienda solo sus alertas. */
function alertas_de_mi_rol(): array
{
    $rol = usuario()['rol'];
    if ($rol === 'admin') return ['1 = 1', []];
    return ["FIND_IN_SET(?, REPLACE(r.roles, ' ', ''))", [$rol]];
}

function pagina_inicio(string $metodo): void
{
    $u = usuario();
    [$w_rol, $par_rol] = alertas_de_mi_rol();
    if (in_array($u['rol'], ['paqueteria'], true)) redirigir('?p=escanear');
    $datos = [
        'titulo' => 'Inicio',
        'total' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND es_kit = 0'),
        'piezas' => (int)valor('SELECT COALESCE(SUM(stock),0) FROM productos WHERE activo = 1 AND es_kit = 0 AND stock > 0'),
        'bajo_min' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND es_kit = 0 AND stock_min > 0 AND stock > 0 AND stock <= stock_min'),
        'agotados' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND es_kit = 0 AND stock <= 0'),
        'hoy' => filas("SELECT tipo, COUNT(*) n, SUM(ABS(cantidad)) piezas FROM movimientos WHERE creado >= CURDATE() GROUP BY tipo"),
        'alertas' => puede('alertas') ? filas(
            "SELECT a.id, a.mensaje, a.creada, r.nombre regla, p.id pid, p.sku, p.marca, p.modelo
               FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
              WHERE a.estado = 'abierta' AND $w_rol ORDER BY a.creada DESC LIMIT 8", $par_rol) : [],
    ];
    vista('inicio', $datos);
}

/* ---------- Inventario ---------- */

function filtros_inventario(): array
{
    $where = [($_GET['f'] ?? '') === 'baja' ? 'p.activo = 0' : 'p.activo = 1'];
    $par = [];
    $buscar = trim((string)($_GET['q'] ?? ''));
    if ($buscar !== '') {
        // Cada palabra debe aparecer en algún campo: "umarex brodax" encuentra marca + modelo
        foreach (array_filter(preg_split('/\s+/', $buscar)) as $w) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $w) . '%';
            $where[] = '(p.sku LIKE ? OR p.modelo LIKE ? OR p.marca LIKE ? OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo LIKE ?))';
            array_push($par, $like, $like, $like, $like);
        }
    }
    $marca = trim((string)($_GET['marca'] ?? ''));
    if ($marca !== '') { $where[] = 'p.marca = ?'; $par[] = $marca; }
    switch ($_GET['f'] ?? '') {
        case 'minimo': $where[] = 'p.es_kit = 0 AND p.stock_min > 0 AND p.stock > 0 AND p.stock <= p.stock_min'; break;
        case 'agotado': $where[] = 'p.es_kit = 0 AND p.stock <= 0'; break;
        case 'sin_upc': $where[] = "NOT EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id)"; break;
        case 'kits': $where[] = 'p.es_kit = 1'; break;
        case 'sin_medidas': $where[] = '(p.peso_kg IS NULL OR p.largo_cm IS NULL)'; break;
        case 'sin_precio': if (puede('precios')) $where[] = 'p.precio IS NULL'; break;
    }
    return [implode(' AND ', $where), $par];
}

function orden_inventario(): string
{
    $cols = ['marca' => 'p.marca', 'modelo' => 'p.modelo', 'sku' => 'p.sku', 'stock' => 'p.stock', 'min' => 'p.stock_min'];
    if (puede('precios')) $cols['precio'] = "p.precio * IF(p.moneda = 'USD', " . number_format(tipo_cambio() ?? 1, 4, '.', '') . ', 1)';
    $o = $_GET['o'] ?? 'marca';
    $col = $cols[$o] ?? 'p.marca';
    $dir = ($_GET['d'] ?? 'a') === 'd' ? 'DESC' : 'ASC';
    // Al buscar, el SKU o código exacto va primero
    $q = trim((string)($_GET['q'] ?? ''));
    $exacto = $q !== '' && !isset($_GET['o'])
        ? '(p.sku = ' . db()->quote($q) . ' OR EXISTS (SELECT 1 FROM codigos ce WHERE ce.producto_id = p.id AND ce.codigo = ' . db()->quote($q) . ')) DESC, '
        : '';
    return "$exacto$col $dir, p.modelo ASC";
}

function pagina_inventario(string $metodo): void
{
    exigir('ver');
    [$where, $par] = filtros_inventario();
    $por_pagina = 50;
    $pag = max(1, entero($_GET['pag'] ?? 1, 1));
    $total = (int)valor("SELECT COUNT(*) FROM productos p WHERE $where", $par);
    $offset = ($pag - 1) * $por_pagina;
    $rows = filas(
        "SELECT p.id, p.marca, p.modelo, p.sku, p.stock, p.stock_min, p.es_kit, p.precio, p.moneda,
                (SELECT GROUP_CONCAT(c.codigo ORDER BY c.tipo SEPARATOR ', ') FROM codigos c WHERE c.producto_id = p.id) upc
           FROM productos p WHERE $where ORDER BY " . orden_inventario() . " LIMIT $por_pagina OFFSET $offset",
        $par
    );
    $marcas = filas('SELECT marca, COUNT(*) n FROM productos WHERE activo = 1 AND marca <> "" GROUP BY marca ORDER BY marca');
    vista('inventario', compact('rows', 'total', 'pag', 'por_pagina', 'marcas') + ['titulo' => 'Inventario']);
}

/** Descarga el inventario que se está viendo (con sus filtros) en Excel o CSV. Los precios solo salen para quien puede verlos. */
function pagina_exportar(string $metodo): void
{
    exigir('exportar');
    [$where, $par] = filtros_inventario();
    $precios = puede('precios');
    $excel = ($_GET['formato'] ?? '') === 'xlsx';
    @set_time_limit(300);
    // El resultado se lee del servidor poco a poco para no llenar la memoria. Mientras se lee no se puede hacer
    // otra consulta: lo que necesitan los cálculos (ajustes y tarifas) se carga antes y queda guardado.
    tipo_cambio();
    $zona = $precios ? zona_habitual() : '';
    db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $st = q("SELECT p.*, (SELECT GROUP_CONCAT(c.codigo SEPARATOR ' ') FROM codigos c WHERE c.producto_id = p.id) upc
               FROM productos p WHERE $where ORDER BY " . orden_inventario(), $par);
    $nombre = 'inventario-' . date('Y-m-d-Hi');
    if (!$excel) {
        // Primero a un temporal: si la base falla a la mitad sale un error y no un archivo incompleto que parece bueno.
        $out = tmpfile();
        if (!$out) throw new RuntimeException('El servidor no dejó crear un archivo temporal para el CSV.');
        fwrite($out, "\xEF\xBB\xBF");
        fila_csv($out, array_merge(['Marca', 'Modelo', 'SKU', 'UPC', 'Stock', 'Stock minimo'], $precios ? ['Precio', 'Moneda'] : [], ['Peso kg', 'Largo cm', 'Ancho cm', 'Alto cm']));
        while ($r = $st->fetch()) {
            fila_csv($out, array_merge([$r['marca'], $r['modelo'], $r['sku'], $r['upc'], $r['stock'], $r['stock_min']],
                $precios ? [$r['precio'], $r['precio'] === null ? '' : $r['moneda']] : [], [$r['peso_kg'], $r['largo_cm'], $r['ancho_cm'], $r['alto_cm']]));
        }
        $st->closeCursor();
        db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        bitacora('exportar', 'inventario', null, 'CSV de inventario');
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"$nombre.csv\"");
        header('Content-Length: ' . fstat($out)['size']);
        rewind($out);
        fpassthru($out);
        exit;
    }
    $columnas = array_merge(
        [['Marca', 'texto', 18], ['Modelo', 'texto', 38], ['SKU', 'texto', 20], ['Código de barras', 'texto', 18], ['Tipo', 'texto', 10], ['Stock', 'entero', 9], ['Stock mínimo', 'entero', 14]],
        $precios ? [['Precio', 'dinero', 13], ['Moneda', 'texto', 10], ['Precio en pesos', 'dinero', 16], ['Precio en dólares', 'dinero', 18], ['Valor del stock (pesos)', 'dinero', 22]] : [],
        [['Peso (kg)', 'kilos', 11], ['Largo (cm)', 'medida', 11], ['Ancho (cm)', 'medida', 12], ['Alto (cm)', 'medida', 11], ['Peso volumétrico (kg)', 'kilos', 21], ['Peso que se cobra (kg)', 'kilos', 22]],
        $precios ? [['Envío más barato (pesos)', 'dinero', 24], ['Paquetería', 'texto', 16], ['Envío al público (pesos)', 'dinero', 24]] : []
    );
    $t = ['productos' => 0, 'piezas' => 0, 'valor' => 0.0, 'sin_precio' => 0, 'sin_convertir' => 0, 'sin_medidas' => 0];
    $renglones = (function () use ($st, $precios, $zona, &$t) {
        while ($r = $st->fetch()) {
            $kit = (bool)$r['es_kit'];
            $m = en_monedas($r['precio'], $r['moneda']);
            $w = peso_envio($r);
            $envio = $w && $precios ? (costos_envio($w['cobrable'], $zona)[0] ?? null) : null;
            $valor = $kit || $m['MXN'] === null ? null : round($m['MXN'] * max(0, (int)$r['stock']), 2);
            $t['productos']++;
            if (!$kit) $t['piezas'] += max(0, (int)$r['stock']);
            $t['valor'] += $valor ?? 0;
            if ($r['precio'] === null) $t['sin_precio']++;
            elseif ($m['MXN'] === null) $t['sin_convertir']++;
            if (!$w) $t['sin_medidas']++;
            yield array_merge(
                [$r['marca'], $r['modelo'], $r['sku'], $r['upc'], $kit ? 'Kit' : 'Producto', $kit ? null : (int)$r['stock'], $kit ? null : (int)$r['stock_min']],
                $precios ? [$r['precio'], $r['precio'] === null ? null : $r['moneda'], $m['MXN'], $m['USD'], $valor] : [],
                [$r['peso_kg'], $r['largo_cm'], $r['ancho_cm'], $r['alto_cm'], $w['volumetrico'] ?? null, $w['cobrable'] ?? null],
                $precios ? [$envio['precio'] ?? null, $envio['paqueteria'] ?? null, $envio['publico'] ?? null] : []
            );
        }
    })();
    $hoja = hoja_xlsx($columnas, $renglones);
    $st->closeCursor();
    db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $tc = tipo_cambio();
    $resumen = [['Generado', date('d/m/Y H:i')], ['Productos', [$t['productos'], 'entero']], ['Piezas en stock', [$t['piezas'], 'entero']], ['Sin peso o medidas', [$t['sin_medidas'], 'entero']]];
    if ($precios) {
        array_push($resumen, ['Valor del stock (pesos)', [round($t['valor'], 2), 'dinero']], ['Valor del stock (dólares)', $tc ? [round($t['valor'] / $tc, 2), 'dinero'] : 'Falta el tipo de cambio'],
            ['Productos sin precio', [$t['sin_precio'], 'entero']],
            ['Pesos por dólar', $tc ? [$tc, 'cambio'] : 'Sin capturar'], ['Tipo de cambio capturado', $tc ? fecha_corta(ajuste_app('tipo_cambio_fecha')) : null]);
        if ($t['sin_convertir']) $resumen[] = ['En dólares, no sumados por falta de tipo de cambio', [$t['sin_convertir'], 'entero']];
    }
    if ($precios && destinos_envio()) $resumen[] = ['Envío calculado a la zona', nombre_destino($zona)];
    if ($precios) $resumen[] = ['Descuento sobre el envío al público (%)', [descuento_envio(), 'porcentaje']];
    $resumen[] = ['Divisor del peso volumétrico', [divisor_volumetrico(), 'entero']];
    $resumen = hoja_xlsx([['Dato', 'texto', 46], ['Valor', 'texto', 24]], $resumen);
    bitacora('exportar', 'inventario', null, "Excel de inventario ({$t['productos']} productos)");
    enviar_xlsx(['Inventario' => $hoja, 'Resumen' => $resumen], function (int $bytes) use ($nombre) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"$nombre.xlsx\"");
        header("Content-Length: $bytes");
        header('Cache-Control: no-store');
    });
    exit;
}

/* ---------- Producto ---------- */

/** Campos del formulario de producto que se revisan juntos. El precio solo cuenta para quien lo ve. */
function grupos_producto(): array
{
    $g = ['SKU' => ['sku'], 'marca' => ['marca'], 'modelo' => ['modelo'], 'stock mínimo' => ['stock_min'], 'tipo (kit)' => ['es_kit'],
          'precio' => ['precio', 'moneda'], 'peso' => ['peso_kg'], 'medidas' => array_keys(MEDIDAS)];
    if (!puede('precios')) unset($g['precio']);
    return $g;
}

/** Los campos del formulario tal como se muestran al editar. */
function valores_producto(array $p): array
{
    $v = ['es_kit' => (string)(int)$p['es_kit']];
    foreach (['sku', 'marca', 'modelo', 'stock_min', 'precio', 'moneda'] as $k) $v[$k] = (string)$p[$k];
    foreach (['peso_kg', ...array_keys(MEDIDAS)] as $k) $v[$k] = sin_ceros($p[$k]);
    return $v;
}

/** Lo que la persona veía al abrir la página, para saber qué cambió. Va en un campo oculto, sin el precio si no puede verlo. */
function original_producto(array $p): string
{
    return json_encode(array_intersect_key(valores_producto($p), array_flip(array_merge(...array_values(grupos_producto())))), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** El valor de un campo como quedaría guardado, para que "130" y "130.00" cuenten como lo mismo. */
function campo_comparable(string $k, $v): string
{
    $v = trim((string)$v);
    try {
        if ($k === 'sku') return limpiar_codigo($v);
        if ($k === 'stock_min') return (string)max(0, entero($v));
        if ($k === 'precio') return (string)leer_precio($v);
        if ($k === 'peso_kg') return sin_ceros(leer_decimal($v, 'Peso', 1000, 3));
        if (isset(MEDIDAS[$k])) return sin_ceros(leer_decimal($v, MEDIDAS[$k], 1000, 1));
    } catch (RuntimeException) { /* mal escrito: se compara tal cual y el guardado avisa */ }
    return $v;
}

/** [campos que la persona no tocó, nombres de los que tocó y alguien más cambió a otra cosa]. Sin "original" válido todo cuenta como tocado. */
function comparar_producto(array $post, ?array $p = null): array
{
    $original = json_decode((string)($post['original'] ?? ''), true);
    $grupos = grupos_producto();
    if (!is_array($original) || array_diff(array_merge(...array_values($grupos)), array_keys(array_filter($original, 'is_string')))) return [[], []];
    $escrito = ['es_kit' => isset($post['es_kit']) ? '1' : '0'] + $post;
    $ahora = $p ? valores_producto($p) : $original;
    $igual = $choques = [];
    foreach ($grupos as $nombre => $campos) {
        $de = fn(array $x) => array_map(fn($k) => campo_comparable($k, $x[$k] ?? ''), $campos);
        if ($de($escrito) === $de($original)) array_push($igual, ...$campos);
        elseif ($de($ahora) !== $de($original) && $de($ahora) !== $de($escrito)) $choques[] = $nombre . ' (ahora: ' . (implode(' ', array_filter($de($ahora), 'strlen')) ?: 'vacío') . ')';
    }
    return [$igual, $choques];
}

function pagina_producto(string $metodo): void
{
    exigir('ver');
    $id = entero($_GET['id'] ?? 0);
    $p = $id ? producto($id) : null;
    if ($id && !$p) { vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }

    if ($metodo === 'POST') {
        exigir('editar_producto');
        $accion = $_POST['accion'] ?? 'guardar';
        $id_url = $id;
        $creado = false;
        $ini = 0;
        try {
            if (!$id && $accion !== 'guardar') throw new RuntimeException('Producto no encontrado.');
            db()->beginTransaction(); // el cambio y su anotación en la bitácora se guardan juntos
            switch ($accion) {
                case 'guardar':
                    if ($id) $p = fila('SELECT * FROM productos WHERE id = ? FOR UPDATE', [$id]);
                    // Solo se guarda lo que la persona cambió: así una página abierta desde hace rato no regresa valores viejos.
                    [$igual, $choques] = $id ? comparar_producto($_POST, $p) : [[], []];
                    if ($choques) throw new RuntimeException('Alguien más cambió este producto mientras lo editabas: ' . implode(', ', $choques) . '. No se guardó nada. Si quieres dejar lo que escribiste, guarda otra vez.');
                    $nuevos = [];
                    if (!in_array('sku', $igual, true)) {
                        $nuevos['sku'] = limpiar_codigo($_POST['sku'] ?? '');
                        if ($nuevos['sku'] === '') throw new RuntimeException('El SKU es obligatorio.');
                        if (valor('SELECT id FROM productos WHERE sku = ? AND id <> ?', [$nuevos['sku'], $id])) throw new RuntimeException('Ya existe otro producto con ese SKU.');
                    }
                    foreach (['marca', 'modelo'] as $k) if (!in_array($k, $igual, true)) $nuevos[$k] = trim($_POST[$k] ?? '');
                    if (!in_array('stock_min', $igual, true)) $nuevos['stock_min'] = max(0, entero($_POST['stock_min'] ?? 0));
                    $kit = in_array('es_kit', $igual, true) ? (int)$p['es_kit'] : (isset($_POST['es_kit']) ? 1 : 0);
                    if (!in_array('es_kit', $igual, true)) $nuevos['es_kit'] = $kit;
                    if ($id && $kit && !$p['es_kit']) {
                        if ((int)$p['stock'] !== 0) throw new RuntimeException('Para convertirlo en kit su stock debe estar en 0 (tiene ' . (int)$p['stock'] . '). Haz un conteo en 0 primero.');
                        if (valor('SELECT 1 FROM kit_piezas WHERE pieza_id = ?', [$id])) throw new RuntimeException('Es pieza de otro kit; un kit no puede estar dentro de otro.');
                    }
                    if ($id && !$kit && $p['es_kit'] && valor('SELECT 1 FROM kit_piezas WHERE kit_id = ?', [$id])) {
                        throw new RuntimeException('Quita primero las piezas del kit para convertirlo en producto normal.');
                    }
                    if (!$id || isset($_POST['peso_kg'])) $nuevos += array_diff_key(leer_paquete($_POST), array_flip($igual));
                    if (puede('precios') && (!$id || isset($_POST['precio'])) && !in_array('precio', $igual, true)) {
                        $precio = leer_precio($_POST['precio'] ?? '');
                        if ($precio === null && (!$id || $p['precio'] !== null)) throw new RuntimeException('Escribe el precio.');
                        $moneda = (string)($_POST['moneda'] ?? 'MXN');
                        if (!isset(MONEDAS[$moneda])) throw new RuntimeException('Moneda no válida.');
                        $nuevos += ['precio' => $precio, 'moneda' => $moneda];
                    }
                    $campos = array_keys($nuevos); // nombres fijos escritos aquí arriba, nunca del formulario
                    if ($id) {
                        if ($nuevos) {
                            bitacora('editar', 'producto', $id, "SKU {$p['sku']}", array_intersect_key($p, $nuevos), $nuevos);
                            q('UPDATE productos SET ' . implode(' = ?, ', $campos) . ' = ? WHERE id = ?', array_merge(array_values($nuevos), [$id]));
                        }
                        flash('Producto guardado.');
                    } else {
                        q('INSERT INTO productos (' . implode(', ', $campos) . ', activo) VALUES (' . str_repeat('?,', count($campos)) . '1)', array_values($nuevos));
                        $id = (int)db()->lastInsertId();
                        $upc = normalizar_upc($_POST['upc'] ?? '');
                        if ($upc !== '') q("INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,'upc')", [$id, $upc]);
                        bitacora('crear', 'producto', $id, "SKU {$nuevos['sku']}", [], $nuevos + ($upc !== '' ? ['upc' => $upc] : []));
                        $creado = true;
                        if (!$kit) $ini = entero($_POST['stock_inicial'] ?? 0);
                    }
                    break;
                case 'baja':
                    $kits = filas('SELECT k.sku FROM kit_piezas kp JOIN productos k ON k.id = kp.kit_id WHERE kp.pieza_id = ? AND k.activo = 1', [$id]);
                    if ($kits) throw new RuntimeException('No se puede dar de baja: es pieza del kit ' . implode(', ', array_column($kits, 'sku')) . '. Quítalo del kit primero.');
                    q('UPDATE productos SET activo = 0 WHERE id = ?', [$id]);
                    if ($p['activo']) bitacora('baja', 'producto', $id, "SKU {$p['sku']}");
                    q("UPDATE alertas SET estado = 'resuelta', resuelta = NOW(), resuelta_por = ? WHERE producto_id = ? AND estado = 'abierta'", [usuario()['id'], $id]);
                    flash('Producto dado de baja. Ya no aparece en el inventario ni se puede escanear. Lo encuentras en el filtro "Dados de baja".');
                    break;
                case 'reactivar':
                    q('UPDATE productos SET activo = 1 WHERE id = ?', [$id]);
                    if (!$p['activo']) bitacora('reactivar', 'producto', $id, "SKU {$p['sku']}");
                    flash('Producto reactivado.');
                    break;
                case 'agregar_codigo':
                    $c = normalizar_upc($_POST['codigo'] ?? '');
                    if ($c === '') throw new RuntimeException('Escribe o escanea el código.');
                    if (valor('SELECT id FROM codigos WHERE codigo = ? AND producto_id = ?', [$c, $id]) || valor('SELECT id FROM productos WHERE id = ? AND sku = ?', [$id, $c])) {
                        throw new RuntimeException('Este producto ya tiene ese código.');
                    }
                    $otros = filas('SELECT p.sku FROM codigos c JOIN productos p ON p.id = c.producto_id WHERE c.codigo = ? AND c.producto_id <> ?', [$c, $id]);
                    q('INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,?)', [$id, $c, in_array($_POST['tipo'] ?? '', ['upc', 'otro'], true) ? $_POST['tipo'] : 'upc']);
                    bitacora('crear', 'codigo', $id, "SKU {$p['sku']}", [], ['codigo' => $c]);
                    flash($otros ? 'Código agregado. Ojo: también lo tiene ' . implode(', ', array_column($otros, 'sku')) . '; al escanearlo la app preguntará cuál es.' : 'Código agregado.', $otros ? 'aviso' : 'ok');
                    break;
                case 'quitar_codigo':
                    $viejo = fila('SELECT id, codigo FROM codigos WHERE id = ? AND producto_id = ?', [entero($_POST['codigo_id'] ?? 0), $id]);
                    if (!$viejo) throw new RuntimeException('Ese código ya no existe.');
                    q('DELETE FROM codigos WHERE id = ?', [$viejo['id']]);
                    bitacora('borrar', 'codigo', $id, "SKU {$p['sku']}", ['codigo' => $viejo['codigo']]);
                    flash('Código quitado.');
                    break;
                case 'codigo_interno':
                    $tenia = array_column(codigos_de($id), 'codigo');
                    $c = asignar_codigo_interno($id);
                    if (!in_array($c, $tenia, true)) bitacora('crear', 'codigo', $id, "SKU {$p['sku']}", [], ['codigo' => $c]);
                    flash("Código interno $c asignado. Imprime la etiqueta y pégala al producto.");
                    break;
                case 'agregar_pieza':
                    $encontrados = buscar_por_codigo($_POST['pieza'] ?? '');
                    if (count($encontrados) !== 1) throw new RuntimeException(count($encontrados) ? 'Ese código es de varios productos; usa el SKU exacto.' : 'No encontré esa pieza.');
                    $pz = $encontrados[0];
                    if ((int)$pz['id'] === $id || $pz['es_kit']) throw new RuntimeException('Una pieza no puede ser el mismo kit ni otro kit.');
                    $cant = max(1, entero($_POST['cantidad'] ?? 1, 1));
                    $habia = valor('SELECT cantidad FROM kit_piezas WHERE kit_id = ? AND pieza_id = ?', [$id, $pz['id']]);
                    q('INSERT INTO kit_piezas (kit_id, pieza_id, cantidad) VALUES (?,?,?) ON DUPLICATE KEY UPDATE cantidad = VALUES(cantidad)', [$id, $pz['id'], $cant]);
                    bitacora('editar', 'kit', $id, "SKU {$p['sku']}", $habia === null ? [] : ["pieza {$pz['sku']}" => $habia], ["pieza {$pz['sku']}" => $cant]);
                    flash('Pieza agregada al kit.');
                    break;
                case 'quitar_pieza':
                    $pz = fila('SELECT k.pieza_id, k.cantidad, p.sku FROM kit_piezas k JOIN productos p ON p.id = k.pieza_id WHERE k.kit_id = ? AND k.pieza_id = ?', [$id, entero($_POST['pieza_id'] ?? 0)]);
                    if (!$pz) throw new RuntimeException('Esa pieza ya no está en el kit.');
                    q('DELETE FROM kit_piezas WHERE kit_id = ? AND pieza_id = ?', [$id, $pz['pieza_id']]);
                    bitacora('editar', 'kit', $id, "SKU {$p['sku']}", ["pieza {$pz['sku']}" => $pz['cantidad']]);
                    flash('Pieza quitada.');
                    break;
            }
            db()->commit();
            if ($creado) {
                if ($ini > 0) registrar_movimiento($id, 'entrada', $ini, null, 'Stock inicial al crear el producto', usuario()['id']);
                flash('Producto creado.');
            }
        } catch (Throwable $ex) {
            if (db()->inTransaction()) { db()->rollBack(); $id = $id_url; }
            if ($ex instanceof PDOException) { error_log('producto: ' . $ex->getMessage()); $msg = 'No se pudo guardar. Revisa los datos e intenta otra vez.'; }
            else $msg = $ex->getMessage();
            flash($msg, 'error');
            if ($accion === 'guardar') {
                // Conserva lo que se escribió para no volver a capturarlo
                $escrito = array_intersect_key($_POST, array_flip(['marca', 'modelo', 'sku', 'upc', 'stock_inicial', 'stock_min', 'es_kit',
                    'precio', 'moneda', 'peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm']));
                if ($id) {
                    // Al editar, solo lo que sí cambió: lo demás se muestra como está ahora en la base.
                    $escrito['es_kit'] = isset($_POST['es_kit']) ? '1' : '0';
                    $escrito = array_diff_key($escrito, array_flip(comparar_producto($_POST)[0]));
                }
                $_SESSION['viejo_producto'] = ['id' => $id] + $escrito;
            }
        }
        redirigir($id ? '?p=producto&id=' . $id : '?p=producto');
    }

    $datos = ['titulo' => $p ? ($p['marca'] . ' ' . $p['modelo']) : 'Nuevo producto', 'p' => $p];
    if ($p) {
        $datos['codigos'] = codigos_de($id);
        $datos['piezas'] = $p['es_kit'] ? piezas_kit($id) : [];
        $datos['en_kits'] = filas('SELECT k.kit_id, p.sku, p.modelo FROM kit_piezas k JOIN productos p ON p.id = k.kit_id WHERE k.pieza_id = ?', [$id]);
        $datos['ritmo'] = $p['es_kit'] ? null : ritmo_venta($id, (int)$p['stock']);
        $datos['movs'] = !puede('historial') ? null : filas(
            'SELECT m.*, u.nombre usuario FROM movimientos m LEFT JOIN usuarios u ON u.id = m.usuario_id
              WHERE m.producto_id = ? ORDER BY m.id DESC LIMIT 30', [$id]);
        [$w_rol, $par_rol] = alertas_de_mi_rol();
        $datos['alertas'] = filas("SELECT a.mensaje, a.creada, r.nombre regla FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE a.producto_id = ? AND a.estado = 'abierta' AND $w_rol", array_merge([$id], $par_rol));
    } else {
        $datos['nuevo_codigo'] = normalizar_upc($_GET['codigo'] ?? '');
    }
    $viejo = $_SESSION['viejo_producto'] ?? null;
    $datos['viejo'] = $viejo && $viejo['id'] === $id ? $viejo : [];
    unset($_SESSION['viejo_producto']);
    vista('producto', $datos);
}

function pagina_etiquetas(string $metodo): void
{
    exigir('ver');
    $id = entero($_GET['id'] ?? 0);
    $p = producto($id);
    if (!$p) { vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }
    $codigo = (string)($_GET['codigo'] ?? '');
    $cods = array_column(codigos_de($id), 'codigo');
    if (!in_array($codigo, $cods, true)) $codigo = $cods[0] ?? $p['sku'];
    vista('etiquetas', ['p' => $p, 'codigo' => $codigo, 'cantidad' => min(200, max(1, entero($_GET['n'] ?? 1, 1))), 'sin_plantilla' => true]);
}

/* ---------- Escanear ---------- */

function pagina_escanear(string $metodo): void
{
    exigir('ver');
    $modos = array_values(array_filter(['entrada', 'salida', 'devolucion', 'ajuste', 'chequeo'], 'puede'));
    if (!$modos) { vista('error', ['titulo' => 'Sin permiso', 'mensaje' => 'Tu rol no puede escanear.']); return; }
    vista('escanear', ['titulo' => 'Escanear', 'modos' => $modos]);
}

function api_producto(array $p): array
{
    return [
        'id' => (int)$p['id'], 'sku' => $p['sku'], 'marca' => $p['marca'], 'modelo' => $p['modelo'],
        'stock' => (int)$p['stock'], 'stock_min' => (int)$p['stock_min'], 'es_kit' => (bool)$p['es_kit'],
    ];
}

function pagina_api_buscar(string $metodo): void
{
    exigir('ver');
    $codigo = (string)($_GET['codigo'] ?? '');
    $res = buscar_por_codigo($codigo);
    $inactivos = $res ? [] : array_map('api_producto', buscar_por_codigo($codigo, false));
    json_respuesta(['productos' => array_map('api_producto', $res), 'dados_de_baja' => $inactivos]);
}

/**
 * Sugerencias mientras se escribe: primero coincidencias exactas de SKU o código,
 * luego los que empiezan igual y al final por modelo o marca.
 */
function pagina_api_sugerir(string $metodo): void
{
    exigir('ver');
    $q = limpiar_codigo((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 1) json_respuesta(['productos' => []]);
    $esc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $palabras = array_values(array_filter(preg_split('/\s+/', $esc)));
    $cond = []; $par = [];
    foreach ($palabras as $w) {
        $cond[] = '(p.modelo LIKE ? OR p.marca LIKE ? OR p.sku LIKE ? OR EXISTS (SELECT 1 FROM codigos c2 WHERE c2.producto_id = p.id AND c2.codigo LIKE ?))';
        array_push($par, "%$w%", "%$w%", "$w%", "$w%");
    }
    $rows = filas(
        "SELECT p.id, p.sku, p.marca, p.modelo, p.stock, p.stock_min, p.es_kit,
                (p.sku = ? OR EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.codigo = ?)) exacto,
                (p.sku LIKE ?) empieza
           FROM productos p
          WHERE p.activo = 1 AND " . implode(' AND ', $cond) . "
          ORDER BY exacto DESC, empieza DESC, p.marca, p.modelo
          LIMIT 8",
        array_merge([$q, $q, "$esc%"], $par)
    );
    json_respuesta(['productos' => array_map(fn($r) => api_producto($r) + ['exacto' => (bool)$r['exacto']], $rows)]);
}

function pagina_api_mover(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    $tipo = (string)($_POST['tipo'] ?? '');
    if (!isset(TIPOS_MOVIMIENTO[$tipo]) || !puede($tipo)) json_respuesta(['error' => 'Tu rol no puede hacer este movimiento.'], 403);
    $confirmado = ($_POST['confirmar_sin_stock'] ?? '') === '1';
    $nota = mb_substr(trim((string)($_POST['nota'] ?? '')), 0, 255);
    if ($confirmado) $nota = trim('Salida sin stock suficiente, confirmada. ' . $nota);
    try {
        $movs = registrar_movimiento(
            entero($_POST['producto_id'] ?? 0), $tipo, entero($_POST['cantidad'] ?? 1, 1),
            mb_substr(trim((string)($_POST['referencia'] ?? '')), 0, 120),
            $nota, (int)usuario()['id'], $confirmado
        );
        $out = [];
        foreach ($movs as $m) {
            $p = producto($m['producto_id']);
            $out[] = $m + ['producto' => api_producto($p)];
        }
        json_respuesta(['ok' => true, 'movimientos' => $out]);
    } catch (StockInsuficiente $ex) {
        json_respuesta(['error' => $ex->getMessage(), 'confirmar' => true, 'faltantes' => $ex->faltantes], 409);
    } catch (PDOException $ex) {
        error_log('api_mover: ' . $ex->getMessage());
        json_respuesta(['error' => 'No se pudo guardar el movimiento. Revisa la cantidad e intenta otra vez.'], 500);
    } catch (Throwable $ex) {
        json_respuesta(['error' => $ex->getMessage()], 422);
    }
}

function pagina_api_chequeo(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    exigir('chequeo');
    $codigo = limpiar_codigo($_POST['codigo'] ?? '');
    $esperado = entero($_POST['esperado_id'] ?? 0) ?: null;
    $elegido = entero($_POST['producto_id'] ?? 0) ?: null;
    $res = buscar_por_codigo($codigo);
    if ($elegido) $res = array_values(array_filter($res, fn($r) => (int)$r['id'] === $elegido));
    if (!$res) {
        $resultado = 'no_encontrado';
        $pid = null;
    } elseif ($esperado) {
        $ids = array_map(fn($r) => (int)$r['id'], $res);
        $resultado = in_array($esperado, $ids, true) ? 'ok' : 'no_coincide';
        $pid = in_array($esperado, $ids, true) ? $esperado : (int)$res[0]['id'];
    } else {
        $resultado = 'ok';
        $pid = (int)$res[0]['id'];
    }
    q('INSERT INTO chequeos (codigo, producto_id, esperado_id, resultado, referencia, usuario_id) VALUES (?,?,?,?,?,?)',
        [$codigo, $pid, $esperado, $resultado, mb_substr(trim((string)($_POST['referencia'] ?? '')), 0, 120) ?: null, usuario()['id']]);
    json_respuesta([
        'resultado' => $resultado,
        'productos' => array_map('api_producto', $res),
        'esperado' => $esperado ? api_producto(producto($esperado)) : null,
    ]);
}

function pagina_api_deshacer(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    exigir('deshacer');
    try {
        $r = deshacer_movimiento(entero($_POST['id'] ?? 0), usuario());
        json_respuesta(['ok' => true] + $r);
    } catch (PDOException $ex) {
        error_log('api_deshacer: ' . $ex->getMessage());
        json_respuesta(['error' => 'No se pudo deshacer. Intenta otra vez.'], 500);
    } catch (Throwable $ex) {
        json_respuesta(['error' => $ex->getMessage()], 422);
    }
}

function pagina_api_alertas(string $metodo): void
{
    json_respuesta(['abiertas' => contar_alertas_abiertas()]);
}

/* ---------- Alertas ---------- */

function pagina_alertas(string $metodo): void
{
    exigir('alertas');
    if ($metodo === 'POST') {
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        if ($ids) {
            $n = transaccion(function () use ($ids) {
                [$w_rol, $par_rol] = alertas_de_mi_rol();
                $mias = filas("SELECT a.id, r.nombre regla, p.sku FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
                                WHERE a.estado = 'abierta' AND $w_rol AND a.id IN (" . implode(',', $ids) . ') FOR UPDATE', $par_rol);
                foreach ($mias as $a) {
                    q("UPDATE alertas SET estado = 'resuelta', resuelta = NOW(), resuelta_por = ? WHERE id = ?", [usuario()['id'], $a['id']]);
                    bitacora('atender', 'alerta', (int)$a['id'], "{$a['regla']} · SKU {$a['sku']}");
                }
                return count($mias);
            });
            flash($n . ' alerta(s) marcadas como atendidas.');
        }
        redirigir(url_pagina());
    }
    $estado = ($_GET['estado'] ?? 'abierta') === 'resuelta' ? 'resuelta' : 'abierta';
    $where = ['a.estado = ?'];
    $par = [$estado];
    [$w_rol, $par_rol] = alertas_de_mi_rol();
    $where[] = $w_rol;
    $par = array_merge($par, $par_rol);
    if (!empty($_GET['regla'])) { $where[] = 'r.id = ?'; $par[] = entero($_GET['regla']); }
    $rows = filas(
        'SELECT a.*, r.nombre regla, r.tipo, p.id pid, p.sku, p.marca, p.modelo, p.stock, p.stock_min
           FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
          WHERE ' . implode(' AND ', $where) . ' ORDER BY a.creada DESC LIMIT 500', $par);
    $reglas = filas("SELECT r.id, r.nombre FROM reglas_alerta r WHERE $w_rol AND (r.borrada = 0 OR EXISTS (SELECT 1 FROM alertas a WHERE a.regla_id = r.id)) ORDER BY r.nombre", $par_rol);
    vista('alertas', compact('rows', 'estado', 'reglas') + ['titulo' => 'Alertas']);
}

function pagina_reglas(string $metodo): void
{
    exigir('reglas');
    if ($metodo === 'POST') {
        $accion = $_POST['accion'] ?? '';
        try {
            if ($accion === 'guardar') {
                $tipo = (string)($_POST['tipo'] ?? '');
                if (!isset(TIPOS_ALERTA[$tipo])) throw new RuntimeException('Tipo de alerta no válido.');
                $alcance = in_array($_POST['alcance'] ?? '', ['todos', 'marca', 'sku'], true) ? $_POST['alcance'] : 'todos';
                $valor = trim((string)($_POST['alcance_valor'] ?? ''));
                if ($alcance !== 'todos' && $valor === '') throw new RuntimeException('Escribe la marca o el SKU al que aplica.');
                $umbral = trim((string)($_POST['umbral'] ?? ''));
                if (in_array($tipo, ['stock_menor_a', 'ajuste_grande', 'sin_movimiento'], true) && !is_numeric($umbral)) throw new RuntimeException('Esta alerta necesita un número.');
                $correos = array_values(array_filter(preg_split('/[\s,;]+/', trim((string)($_POST['correos'] ?? '')))));
                $malos = array_filter($correos, fn($c) => !filter_var($c, FILTER_VALIDATE_EMAIL));
                if ($malos) throw new RuntimeException('Revisa estos correos: ' . implode(', ', $malos) . '. Sepáralos con coma.');
                $_POST['correos'] = implode(', ', $correos);
                $roles = array_intersect((array)($_POST['roles'] ?? []), array_keys(NOMBRES_ROL));
                if (!$roles) $roles = ['admin'];
                $nombre = trim((string)($_POST['nombre'] ?? '')) ?: TIPOS_ALERTA[$tipo][0];
                $datos = [$nombre, $tipo, $alcance, $alcance === 'todos' ? null : $valor, is_numeric($umbral) ? $umbral : null,
                          implode(',', $roles), trim((string)($_POST['correos'] ?? '')) ?: null, isset($_POST['activa']) ? 1 : 0];
                $id = entero($_POST['id'] ?? 0);
                $nuevos = array_combine(['nombre', 'tipo', 'alcance', 'alcance_valor', 'umbral', 'roles', 'correos', 'activa'], $datos);
                if ($nuevos['umbral'] !== null) $nuevos['umbral'] = number_format((float)$umbral, 2, '.', '');
                transaccion(function () use ($id, $datos, $nuevos, $nombre) {
                    if ($id) {
                        $antes = fila('SELECT * FROM reglas_alerta WHERE id = ? AND borrada = 0 FOR UPDATE', [$id]);
                        if (!$antes) throw new RuntimeException('Esa regla ya no existe.');
                        q('UPDATE reglas_alerta SET nombre=?, tipo=?, alcance=?, alcance_valor=?, umbral=?, roles=?, correos=?, activa=? WHERE id=?', array_merge($datos, [$id]));
                        bitacora('editar', 'regla', $id, $antes['nombre'], array_intersect_key($antes, $nuevos), $nuevos);
                    } else {
                        q('INSERT INTO reglas_alerta (nombre, tipo, alcance, alcance_valor, umbral, roles, correos, activa, creado_por) VALUES (?,?,?,?,?,?,?,?,?)', array_merge($datos, [usuario()['id']]));
                        bitacora('crear', 'regla', (int)db()->lastInsertId(), $nombre, [], $nuevos);
                    }
                });
                evaluar_todas_las_alertas();
                flash('Alerta guardada y revisada contra todo el inventario. Después se revisa en cada movimiento y cada hora.');
            } elseif ($accion === 'borrar') {
                // Se oculta en vez de borrarse: así no se pierde el historial de sus alertas.
                transaccion(function () {
                    $x = fila('SELECT id, nombre FROM reglas_alerta WHERE id = ? AND borrada = 0 FOR UPDATE', [entero($_POST['id'] ?? 0)]);
                    if (!$x) throw new RuntimeException('Esa regla ya no existe.');
                    q('UPDATE reglas_alerta SET borrada = 1, activa = 0 WHERE id = ?', [$x['id']]);
                    q("UPDATE alertas SET estado = 'resuelta', resuelta = NOW(), resuelta_por = ? WHERE regla_id = ? AND estado = 'abierta'", [usuario()['id'], $x['id']]);
                    bitacora('borrar', 'regla', (int)$x['id'], $x['nombre']);
                });
                flash('Alerta borrada.');
            } elseif ($accion === 'ajustes' && usuario()['rol'] === 'admin') {
                $antes = $nuevos = [];
                foreach (['dias_reabasto' => [1, 365], 'dias_historial' => [14, 365], 'factor_acelerada' => [1, 20], 'min_piezas_acelerada' => [1, 1000]] as $k => [$mn, $mx]) {
                    $v = (float)($_POST[$k] ?? 0);
                    if ($v < $mn || $v > $mx) throw new RuntimeException("Valor fuera de rango en $k.");
                    $antes[$k] = (string)ajuste_app($k, '');
                    $nuevos[$k] = (string)$v;
                }
                transaccion(function () use ($antes, $nuevos) {
                    foreach ($nuevos as $k => $v) q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', [$k, $v]);
                    bitacora('editar', 'ajustes', null, 'Ajustes de cálculo', $antes, $nuevos);
                });
                flash('Ajustes guardados.');
            } elseif ($accion === 'revisar_ahora') {
                evaluar_todas_las_alertas();
                flash('Revisión completa terminada.');
            }
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        redirigir('?p=reglas');
    }
    $editar = !empty($_GET['id']) ? fila('SELECT * FROM reglas_alerta WHERE id = ? AND borrada = 0', [entero($_GET['id'])]) : null;
    $reglas = filas("SELECT r.*, (SELECT COUNT(*) FROM alertas a WHERE a.regla_id = r.id AND a.estado = 'abierta') abiertas FROM reglas_alerta r WHERE r.borrada = 0 ORDER BY r.activa DESC, r.nombre");
    vista('reglas', compact('reglas', 'editar') + ['titulo' => 'Crear y editar alertas']);
}

/* ---------- Stock mínimo sugerido ---------- */

function pagina_sugeridos(string $metodo): void
{
    exigir('sugeridos');
    $dias = max(14, (int)ajuste_app('dias_historial', 60));
    if ($metodo === 'POST') {
        $n = transaccion(function () {
            $n = 0;
            foreach ((array)($_POST['aplicar'] ?? []) as $pid => $valor) {
                $x = fila('SELECT id, sku, stock_min FROM productos WHERE id = ? FOR UPDATE', [entero($pid)]);
                if (!$x) continue;
                $min = max(0, entero($valor));
                q('UPDATE productos SET stock_min = ? WHERE id = ?', [$min, $x['id']]);
                bitacora('editar', 'producto', (int)$x['id'], "SKU {$x['sku']} (mínimo sugerido)", ['stock_min' => $x['stock_min']], ['stock_min' => $min]);
                $n++;
            }
            return $n;
        });
        flash("Stock mínimo actualizado en $n producto(s).");
        redirigir('?p=sugeridos');
    }
    $base = filas(
        "SELECT p.id, p.marca, p.modelo, p.sku, p.stock, p.stock_min, -SUM(m.cantidad) vendidas,
                (SELECT MIN(m2.creado) FROM movimientos m2 WHERE m2.producto_id = p.id) primer
           FROM movimientos m JOIN productos p ON p.id = m.producto_id
          WHERE m.tipo IN ('salida','devolucion') AND m.creado >= NOW() - INTERVAL ? DAY AND p.activo = 1 AND p.es_kit = 0
          GROUP BY p.id HAVING vendidas > 0 ORDER BY vendidas DESC LIMIT 1000",
        [$dias]
    );
    $reab = (int)ajuste_app('dias_reabasto', 30);
    $rows = [];
    foreach ($base as $r) {
        $vida = $r['primer'] ? (int)ceil((time() - strtotime($r['primer'])) / 86400) : $dias;
        $prom = $r['vendidas'] / max(7, min($dias, $vida));
        $sug = (int)ceil($prom * $reab * 1.2);
        if ($sug === (int)$r['stock_min']) continue;
        $r['prom'] = $prom;
        $r['sugerido'] = $sug;
        $r['dias_alcanza'] = $prom > 0 && $r['stock'] > 0 ? $r['stock'] / $prom : ($r['stock'] <= 0 ? 0 : null);
        $rows[] = $r;
    }
    vista('sugeridos', compact('rows', 'dias', 'reab') + ['titulo' => 'Stock mínimo sugerido']);
}

/* ---------- Historial ---------- */

function filtros_historial(): array
{
    $w = ['1=1'];
    $par = [];
    $desde = fecha_get('desde', date('Y-m-d', strtotime('-7 days')));
    $hasta = fecha_get('hasta', date('Y-m-d'));
    $w[] = 'm.creado >= ?'; $par[] = $desde . ' 00:00:00';
    $w[] = 'm.creado <= ?'; $par[] = $hasta . ' 23:59:59';
    if (!empty($_GET['tipo']) && isset(TIPOS_MOVIMIENTO[$_GET['tipo']])) { $w[] = 'm.tipo = ?'; $par[] = $_GET['tipo']; }
    if (!empty($_GET['usuario'])) { $w[] = 'm.usuario_id = ?'; $par[] = entero($_GET['usuario']); }
    if (!empty($_GET['q'])) {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], trim((string)$_GET['q'])) . '%';
        $w[] = '(p.sku LIKE ? OR p.modelo LIKE ? OR p.marca LIKE ? OR m.referencia LIKE ?)';
        array_push($par, $like, $like, $like, $like);
    }
    return [implode(' AND ', $w), $par, $desde, $hasta];
}

function pagina_historial(string $metodo): void
{
    exigir('historial');
    [$w, $par, $desde, $hasta] = filtros_historial();
    $sql = "SELECT m.*, p.sku, p.marca, p.modelo, u.nombre usuario, k.sku kit_sku
              FROM movimientos m JOIN productos p ON p.id = m.producto_id
              LEFT JOIN usuarios u ON u.id = m.usuario_id LEFT JOIN productos k ON k.id = m.kit_id
             WHERE $w ORDER BY m.id DESC";
    if (($_GET['csv'] ?? '') === '1') {
        bitacora('exportar', 'historial', null, "CSV de movimientos del $desde al $hasta");
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="movimientos-' . $desde . '-a-' . $hasta . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fila_csv($out, ['Fecha', 'Tipo', 'SKU', 'Marca', 'Modelo', 'Cantidad', 'Stock antes', 'Stock despues', 'Referencia', 'Nota', 'Kit', 'Usuario']);
        $st = q($sql, $par);
        while ($r = $st->fetch()) fila_csv($out, [$r['creado'], $r['tipo'], $r['sku'], $r['marca'], $r['modelo'], $r['cantidad'], $r['stock_antes'], $r['stock_despues'], $r['referencia'], $r['nota'], $r['kit_sku'], $r['usuario']]);
        exit;
    }
    $rows = filas($sql . ' LIMIT 500', $par);
    $usuarios = filas('SELECT id, nombre FROM usuarios ORDER BY nombre');
    $chequeos = filas(
        "SELECT resultado, COUNT(*) n FROM chequeos WHERE creado >= ? AND creado <= ? GROUP BY resultado",
        [$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    vista('historial', compact('rows', 'usuarios', 'desde', 'hasta', 'chequeos') + ['titulo' => 'Historial de movimientos']);
}

/* ---------- Precios y envíos ---------- */

function pagina_precios(string $metodo): void
{
    exigir('precios');
    if ($metodo === 'POST') {
        try {
            transaccion(function () {
                switch ($_POST['accion'] ?? '') {
                    case 'tipo_cambio':
                        $v = leer_decimal($_POST['tipo_cambio'] ?? '', 'Tipo de cambio', 1000, 4);
                        if ($v === null || (float)$v < 1) throw new RuntimeException('Escribe cuántos pesos cuesta un dólar, por ejemplo 18.50.');
                        $antes = ajuste_app('tipo_cambio');
                        foreach (['tipo_cambio' => $v, 'tipo_cambio_fecha' => date('Y-m-d H:i:s'), 'tipo_cambio_por' => usuario()['nombre']] as $k => $x) q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', [$k, $x]);
                        bitacora('editar', 'tipo_cambio', null, 'Pesos por dólar', ['tipo_cambio' => $antes], ['tipo_cambio' => $v]);
                        flash('Tipo de cambio guardado: 1 dólar = ' . sin_ceros($v) . ' pesos.');
                        break;
                    case 'divisor':
                        $v = entero($_POST['divisor'] ?? 0);
                        if ($v < 1000 || $v > 10000) throw new RuntimeException('El divisor debe estar entre 1,000 y 10,000. Lo más común es 5,000.');
                        $antes = divisor_volumetrico();
                        q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', ['divisor_volumetrico', $v]);
                        bitacora('editar', 'envio', null, 'Divisor del peso volumétrico', ['divisor' => $antes], ['divisor' => $v]);
                        flash('Divisor guardado.');
                        break;
                    case 'descuento':
                        $t = str_replace(',', '.', trim((string)($_POST['descuento'] ?? ''), " \t%"));
                        if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/D', $t) || (float)$t > 90) throw new RuntimeException('El descuento debe ser un número entre 0 y 90.');
                        $v = number_format((float)$t, 2, '.', '');
                        $antes = number_format(descuento_envio(), 2, '.', '');
                        q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', ['descuento_envio', $v]);
                        bitacora('editar', 'envio', null, 'Descuento sobre el envío al público (%)', ['descuento' => $antes], ['descuento' => $v]);
                        flash('Descuento guardado: ' . sin_ceros($v) . '% menos que al público.');
                        break;
                    case 'tarifa':
                        $paq = limpiar_nombre($_POST['paqueteria'] ?? '');
                        $zona = limpiar_nombre($_POST['zona'] ?? '');
                        if ($paq === '' || mb_strlen($paq) > 60) throw new RuntimeException('Escribe el nombre de la paquetería (máximo 60 letras).');
                        if (mb_strlen($zona) > 60) throw new RuntimeException('El nombre de la zona puede tener máximo 60 letras.');
                        if (in_array(mb_strtolower($zona), ['todas', 'todas las zonas'], true)) $zona = '';
                        $kg = leer_decimal($_POST['hasta_kg'] ?? '', 'Hasta cuántos kilos', 1000, 3);
                        $precio = leer_decimal($_POST['costo'] ?? '', 'Precio al público', 999999.99, 2);
                        if ($kg === null || $precio === null) throw new RuntimeException('Escribe hasta cuántos kilos y el precio al público.');
                        // "dhl" y "DHL" son la misma, y "norte" y "Norte" también: se usa el nombre como ya estaba escrito
                        $paq = valor('SELECT paqueteria FROM tarifas_envio WHERE paqueteria = ? LIMIT 1', [$paq]) ?? $paq;
                        if ($zona !== '') $zona = valor('SELECT zona FROM tarifas_envio WHERE zona = ? LIMIT 1', [$zona]) ?? $zona;
                        $en_uso = zona_habitual();
                        $habia = valor('SELECT precio FROM tarifas_envio WHERE paqueteria = ? AND zona = ? AND hasta_kg = ? FOR UPDATE', [$paq, $zona, $kg]);
                        q('INSERT INTO tarifas_envio (paqueteria, zona, hasta_kg, precio) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE precio = VALUES(precio)', [$paq, $zona, $kg, $precio]);
                        $nombre = nombre_tarifa($paq, $zona) . ' hasta ' . sin_ceros($kg) . ' kg';
                        bitacora($habia === null ? 'crear' : 'editar', 'envio', null, $nombre, $habia === null ? [] : ['precio' => $habia], ['precio' => $precio]);
                        // La paquetería y la zona se quedan puestas para capturar el siguiente peso
                        $_SESSION['tarifa_form'] = ['ok' => true, 'paqueteria' => $paq, 'zona' => $zona,
                            'mensaje' => ($habia === null ? 'Tarifa agregada: ' : 'Tarifa actualizada, ya había una: ') . "$nombre, " . dinero($precio) . ' al público.' . fijar_zona_habitual($en_uso)];
                        break;
                    case 'zona_habitual':
                        $v = $_POST['zona'] ?? null;
                        if (!in_array($v, destinos_envio(), true)) throw new RuntimeException('Esa zona ya no tiene tarifas. Elige otra.');
                        $antes = zona_habitual();
                        q('REPLACE INTO ajustes_app (clave, valor) VALUES (?,?)', ['zona_envio', $v]);
                        bitacora('editar', 'envio', null, 'Zona habitual de envío', ['zona' => $antes], ['zona' => $v]);
                        flash('Zona habitual guardada: ' . nombre_destino($v) . '.');
                        break;
                    case 'quitar_tarifa':
                        $t = fila('SELECT * FROM tarifas_envio WHERE id = ? FOR UPDATE', [entero($_POST['id'] ?? 0)]);
                        if (!$t) throw new RuntimeException('Esa tarifa ya no existe.');
                        $en_uso = zona_habitual();
                        q('DELETE FROM tarifas_envio WHERE id = ?', [$t['id']]);
                        bitacora('borrar', 'envio', null, nombre_tarifa($t['paqueteria'], $t['zona']) . ' hasta ' . sin_ceros($t['hasta_kg']) . ' kg', ['precio' => $t['precio']]);
                        flash('Tarifa quitada.' . fijar_zona_habitual($en_uso));
                        break;
                }
            });
        } catch (Throwable $ex) {
            if ($ex instanceof PDOException) error_log('precios: ' . $ex->getMessage());
            $msg = $ex instanceof PDOException ? 'No se pudo guardar. Revisa los datos e intenta otra vez.' : $ex->getMessage();
            if (($_POST['accion'] ?? '') === 'tarifa') {
                $_SESSION['tarifa_form'] = ['ok' => false, 'mensaje' => $msg]; // junto al formulario y con lo que se había escrito
                foreach (['paqueteria', 'zona', 'hasta_kg', 'costo'] as $k) $_SESSION['tarifa_form'][$k] = mb_substr(mb_scrub((string)($_POST[$k] ?? '')), 0, 100);
            } else flash($msg, 'error');
        }
        redirigir('?p=precios' . (($_POST['accion'] ?? '') === 'tarifa' ? '#tarifas' : ''));
    }
    $tarifa_form = $_SESSION['tarifa_form'] ?? null;
    unset($_SESSION['tarifa_form']);
    // Calculadora: va por GET, no guarda nada
    $calculo = $error_calculo = null;
    if (isset($_GET['peso_kg'])) {
        try {
            $paquete = leer_paquete($_GET);
            $calculo = peso_envio($paquete);
            if (!$calculo) throw new RuntimeException('Escribe el peso y las tres medidas.');
        } catch (RuntimeException $ex) {
            $error_calculo = $ex->getMessage();
        }
    }
    vista('precios', ['titulo' => 'Precios y envíos', 'tarifas' => tarifas_envio(), 'tarifa_form' => $tarifa_form, 'calculo' => $calculo, 'error_calculo' => $error_calculo,
        'sin_precio' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND precio IS NULL'),
        'sin_medidas' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND (peso_kg IS NULL OR largo_cm IS NULL)'),
        'cambios' => filas("SELECT usuario, cambios, creado FROM bitacora WHERE entidad = 'tipo_cambio' ORDER BY id DESC LIMIT 5")]);
}

/** Envío al instante: el formulario lo pide mientras se escriben el peso y las medidas. No guarda nada. */
function pagina_api_envio(string $metodo): void
{
    exigir('ver');
    $datos = [];
    foreach (['peso_kg', ...array_keys(MEDIDAS)] as $k) $datos[$k] = trim((string)($_GET[$k] ?? ''));
    header('Cache-Control: no-store');
    try {
        // Primero cada campo por separado: un dato mal escrito se avisa aunque falten los demás.
        foreach ($datos as $k => $v) {
            if (preg_match('/^0*[.,]?0*$/D', $v)) $datos[$k] = ''; // va empezando a escribir "0.5"
            else leer_decimal($v, MEDIDAS[$k] ?? 'Peso', 1000, $k === 'peso_kg' ? 3 : 1);
        }
        if (in_array('', $datos, true)) json_respuesta(['html' => '<p class="ayuda">' . FALTA_PAQUETE . '</p>']);
        $w = peso_envio(leer_paquete($datos));
        // La página pudo quedarse abierta con una zona que alguien ya quitó: mejor avisar que dar el precio de otra.
        if (puede('precios') && isset($_GET['zona_envio']) && zona_elegida() !== $_GET['zona_envio']) throw new RuntimeException('Esa zona ya no tiene tarifas. Recarga la página para elegir otra.');
    } catch (RuntimeException $ex) {
        json_respuesta(['html' => '<p class="ayuda ayuda-error">' . e($ex->getMessage()) . '</p>']);
    }
    ob_start();
    require APP_DIR . '/views/_costos.php';
    json_respuesta(['html' => ob_get_clean()]);
}

/* ---------- Bitácora ---------- */

function pagina_bitacora(string $metodo): void
{
    exigir('bitacora');
    $desde = fecha_get('desde', date('Y-m-d', strtotime('-7 days')));
    $hasta = fecha_get('hasta', date('Y-m-d'));
    $w = ['creado >= ?', 'creado <= ?'];
    $par = [$desde . ' 00:00:00', $hasta . ' 23:59:59'];
    if (isset(ENTIDADES_BITACORA[$_GET['entidad'] ?? ''])) { $w[] = 'entidad = ?'; $par[] = $_GET['entidad']; }
    if (!empty($_GET['usuario'])) { $w[] = 'usuario_id = ?'; $par[] = entero($_GET['usuario']); }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q) . '%';
        $w[] = '(descripcion LIKE ? OR usuario LIKE ? OR cambios LIKE ?)';
        array_push($par, $like, $like, $like);
    }
    $rows = filas('SELECT * FROM bitacora WHERE ' . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT 500', $par);
    $usuarios = filas('SELECT id, nombre FROM usuarios ORDER BY nombre');
    vista('bitacora', compact('rows', 'usuarios', 'desde', 'hasta') + ['titulo' => 'Bitácora']);
}

/* ---------- Importar ---------- */

const ALIAS_COLUMNAS = [
    'marca' => ['marca', 'brand', 'fabricante'],
    'modelo' => ['modelo', 'model', 'descripcion', 'descripción', 'producto', 'nombre'],
    'sku' => ['sku', 'clave'],
    'upc' => ['upc', 'codigo de barras', 'código de barras', 'codigo barras', 'ean', 'barcode'],
    'stock' => ['stock', 'existencia', 'existencias', 'cantidad', 'unid', 'unidades', 'piezas'],
    'stock_min' => ['stock minimo', 'stock mínimo', 'minimo', 'mínimo', 'minimo exis', 'minimo existencias', 'stock_min'],
    'precio' => ['precio', 'precio de venta', 'price'],
    'moneda' => ['moneda', 'currency'],
    'peso_kg' => ['peso', 'peso kg', 'peso (kg)', 'peso_kg'],
    'largo_cm' => ['largo', 'largo cm', 'largo (cm)', 'largo_cm'],
    'ancho_cm' => ['ancho', 'ancho cm', 'ancho (cm)', 'ancho_cm'],
    'alto_cm' => ['alto', 'alto cm', 'alto (cm)', 'alto_cm'],
];

function detectar_columnas(array $encabezados): array
{
    $mapa = [];
    foreach ($encabezados as $i => $h) {
        $h = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$h)));
        $h = trim($h, " :\t");
        foreach (ALIAS_COLUMNAS as $campo => $alias) {
            if (!isset($mapa[$campo]) && in_array($h, $alias, true)) { $mapa[$campo] = $i; break; }
        }
    }
    return $mapa;
}

/** Precio, moneda, peso y medidas de un renglón. Lo que no se entiende se avisa y no se cambia; una celda vacía tampoco borra nada. */
function extras_csv(callable $get, callable $avisar): array
{
    $r = [];
    try {
        $moneda = mb_strtolower($get('moneda'));
        $usd = in_array($moneda, ['usd', 'us$', 'dolar', 'dólar', 'dolares', 'dólares', 'dlls'], true);
        if ($moneda !== '' && !$usd && !in_array($moneda, ['mxn', 'mx$', '$', 'peso', 'pesos', 'mn', 'm.n.'], true)) throw new RuntimeException("la moneda \"$moneda\" no es MXN ni USD.");
        $precio = leer_precio($get('precio'));
        if ($precio !== null) $r = ['precio' => $precio, 'moneda' => $usd ? 'USD' : 'MXN']; // sin moneda = pesos, como dice la pantalla
    } catch (RuntimeException $ex) {
        $avisar($ex->getMessage() . ' No se cambió el precio.');
    }
    try {
        $r += array_filter(leer_paquete(['peso_kg' => $get('peso_kg'), 'largo_cm' => $get('largo_cm'), 'ancho_cm' => $get('ancho_cm'), 'alto_cm' => $get('alto_cm')]), fn($v) => $v !== null);
    } catch (RuntimeException $ex) {
        $avisar($ex->getMessage() . ' No se cambiaron el peso ni las medidas.');
    }
    return $r;
}

function importar_csv(string $archivo, bool $actualizar_stock, int $usuario_id): array
{
    $fh = fopen($archivo, 'r');
    if (!$fh) throw new RuntimeException('No pude abrir el archivo.');
    $primera = fgets($fh);
    $sep = substr_count((string)$primera, ';') > substr_count((string)$primera, ',') ? ';' : ',';
    rewind($fh);
    $enc = fgetcsv($fh, 0, $sep, '"', '\\');
    if (!$enc) throw new RuntimeException('El archivo está vacío.');
    $enc[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$enc[0]);
    $mapa = detectar_columnas($enc);
    if (!isset($mapa['sku']) && !isset($mapa['upc'])) throw new RuntimeException('No encontré la columna SKU ni UPC en la primera fila.');

    $res = ['nuevos' => 0, 'actualizados' => 0, 'ajustes' => 0, 'omitidos' => 0, 'sin_precio' => 0, 'avisos' => []];
    $pdo = db();
    $pdo->beginTransaction();
    $fila_n = 1;
    $en_lote = 0;
    try {
        while (($r = fgetcsv($fh, 0, $sep, '"', '\\')) !== false) {
            $fila_n++;
            $get = fn($c) => isset($mapa[$c]) ? preg_replace("/^'(?=[=+\\-@])/", '', trim((string)($r[$mapa[$c]] ?? ''))) : ''; // quita el ' que agrega fila_csv()
            $sku = limpiar_codigo($get('sku'));
            $upc = normalizar_upc($get('upc'));
            if (preg_match('/^\d+(\.\d+)?e\+?\d+$/i', $upc)) {
                if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n: el UPC \"$upc\" viene en notación científica (Excel lo recortó); no se guardó. Da formato de texto a esa columna y vuelve a exportar.";
                $upc = '';
            }
            if ($sku === '' && $upc === '') { $res['omitidos']++; continue; }
            if ($sku === '') $sku = $upc; // complemento sin SKU: su UPC funciona como SKU
            $marca = mb_substr($get('marca'), 0, 100);
            $modelo = mb_substr($get('modelo'), 0, 255);
            $min = isset($mapa['stock_min']) ? max(0, entero($get('stock_min'))) : null;
            $stock_txt = $get('stock');
            $extras = extras_csv($get, function (string $m) use (&$res, $fila_n, $sku) { if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n ($sku): $m"; });

            $p = fila('SELECT * FROM productos WHERE sku = ?', [$sku]);
            if ($p) {
                $sets = []; $par = [];
                if ($marca !== '') { $sets[] = 'marca = ?'; $par[] = $marca; }
                if ($modelo !== '') { $sets[] = 'modelo = ?'; $par[] = $modelo; }
                if ($min !== null) { $sets[] = 'stock_min = ?'; $par[] = $min; }
                foreach ($extras as $k => $v) { $sets[] = "$k = ?"; $par[] = $v; }
                if ($sets) {
                    q('UPDATE productos SET ' . implode(', ', $sets) . ' WHERE id = ?', array_merge($par, [$p['id']]));
                    $nuevos = array_filter(['marca' => $marca, 'modelo' => $modelo], fn($v) => $v !== '') + ($min !== null ? ['stock_min' => $min] : []) + $extras;
                    bitacora('editar', 'producto', (int)$p['id'], "SKU {$p['sku']} (importación)", array_intersect_key($p, $nuevos), $nuevos);
                }
                $pid = (int)$p['id'];
                $res['actualizados']++;
            } else {
                $nuevo_p = ['sku' => $sku, 'marca' => $marca, 'modelo' => $modelo, 'stock_min' => $min ?? 0] + $extras;
                q('INSERT INTO productos (' . implode(', ', array_keys($nuevo_p)) . ') VALUES (' . rtrim(str_repeat('?,', count($nuevo_p)), ',') . ')', array_values($nuevo_p));
                if (!isset($extras['precio'])) $res['sin_precio']++;
                $pid = (int)$pdo->lastInsertId();
                $res['nuevos']++;
            }
            if ($upc !== '' && $upc !== $sku) q("INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,'upc')", [$pid, $upc]);

            if ($actualizar_stock && $stock_txt !== '') {
                if (!is_numeric(str_replace(',', '', $stock_txt))) {
                    if (count($res['avisos']) < 200) $res['avisos'][] = "Fila $fila_n ($sku): stock \"$stock_txt\" no es número; no se cambió.";
                } else {
                    $nuevo = entero($stock_txt);
                    // Stock real en este momento, con el producto bloqueado: pudo haber una venta durante la importación.
                    $actual = (int)valor('SELECT stock FROM productos WHERE id = ? FOR UPDATE', [$pid]);
                    if ($nuevo !== $actual) {
                        q('UPDATE productos SET stock = ? WHERE id = ?', [$nuevo, $pid]);
                        q("INSERT INTO movimientos (producto_id, tipo, cantidad, stock_antes, stock_despues, nota, usuario_id) VALUES (?, 'ajuste', ?, ?, ?, 'Importación', ?)",
                            [$pid, $nuevo - $actual, $actual, $nuevo, $usuario_id]);
                        $res['ajustes']++;
                    }
                }
            }
            if (++$en_lote >= 1000) { $pdo->commit(); $pdo->beginTransaction(); $en_lote = 0; }
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        error_log('importar: ' . $ex->getMessage());
        throw new RuntimeException("No se pudo importar: la fila $fila_n tiene un dato que no cabe o no es válido. No se guardó nada de este archivo.");
    }
    fclose($fh);
    return $res;
}

function pagina_importar(string $metodo): void
{
    exigir('importar');
    $resultado = null;
    if ($metodo === 'POST') {
        @set_time_limit(600);
        try {
            if (empty($_FILES['archivo']['tmp_name']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Sube un archivo CSV.');
            $_SESSION['resultado_importar'] = importar_csv($_FILES['archivo']['tmp_name'], isset($_POST['actualizar_stock']), (int)usuario()['id']);
            $r = $_SESSION['resultado_importar'];
            bitacora('importar', 'inventario', null, "{$r['nuevos']} nuevos, {$r['actualizados']} actualizados, {$r['ajustes']} stocks ajustados · " . (string)$_FILES['archivo']['name']);
            evaluar_todas_las_alertas();
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        // Redirige para que recargar la página no vuelva a importar el archivo
        redirigir('?p=importar');
    }
    $resultado = $_SESSION['resultado_importar'] ?? null;
    unset($_SESSION['resultado_importar']);
    vista('importar', ['titulo' => 'Importar inventario', 'resultado' => $resultado]);
}

/* ---------- Usuarios ---------- */

/** Cambia la contraseña y cierra todas las sesiones abiertas de esa persona (menos la propia, si es ella). */
function guardar_clave(int $id, string $clave, string $usuario): void
{
    q('UPDATE usuarios SET pass_hash = ?, sesion = sesion + 1 WHERE id = ?', [password_hash($clave, PASSWORD_DEFAULT), $id]);
    bitacora('clave', 'usuario', $id, $usuario);
    if ($id === (int)usuario()['id']) $_SESSION['sesion'] = (int)valor('SELECT sesion FROM usuarios WHERE id = ?', [$id]);
}

function pagina_usuarios(string $metodo): void
{
    exigir('usuarios');
    if ($metodo === 'POST') {
        try {
            $id = entero($_POST['id'] ?? 0);
            if (($_POST['accion'] ?? '') === 'restablecer_2p') {
                if ($id === (int)usuario()['id']) throw new RuntimeException('Para cambiar tu propio celular entra a Mi cuenta.');
                transaccion(function () use ($id) {
                    $x = fila('SELECT usuario FROM usuarios WHERE id = ? AND totp_secreto IS NOT NULL FOR UPDATE', [$id]);
                    if (!$x) throw new RuntimeException('Ese usuario no tiene la verificación en 2 pasos activada.');
                    q('UPDATE usuarios SET totp_secreto = NULL, sesion = sesion + 1 WHERE id = ?', [$id]);
                    q('DELETE FROM codigos_respaldo WHERE usuario_id = ?', [$id]);
                    bitacora('quitar_2p', 'usuario', $id, $x['usuario']);
                });
                flash('Listo. La próxima vez que entre va a enlazar su celular de nuevo.');
                redirigir('?p=usuarios');
            }
            $nombre = trim((string)($_POST['nombre'] ?? ''));
            $usr = mb_strtolower(trim((string)($_POST['usuario'] ?? '')));
            $rol = (string)($_POST['rol'] ?? '');
            $email = trim((string)($_POST['email'] ?? ''));
            $pass = (string)($_POST['pass'] ?? '');
            if ($nombre === '' || !preg_match('/^[a-z0-9._-]{3,50}$/', $usr)) throw new RuntimeException('Nombre y usuario (3 a 50 letras o números, sin espacios) son obligatorios.');
            if (!isset(NOMBRES_ROL[$rol])) throw new RuntimeException('Rol no válido.');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Correo no válido.');
            if (valor('SELECT id FROM usuarios WHERE usuario = ? AND id <> ?', [$usr, $id])) throw new RuntimeException('Ese usuario ya existe.');
            $activo = isset($_POST['activo']) ? 1 : 0;
            if ($id === (int)usuario()['id'] && (!$activo || $rol !== 'admin')) throw new RuntimeException('No puedes quitarte a ti mismo el rol de administrador ni desactivarte.');
            if (!$id || $pass !== '') {
                if ($problema = problema_clave($pass, $usr)) throw new RuntimeException($problema);
            }
            $nuevos = ['nombre' => $nombre, 'usuario' => $usr, 'email' => $email ?: null, 'rol' => $rol, 'activo' => $activo];
            transaccion(function () use ($id, $nuevos, $pass, $usr) {
                if (!$id) {
                    q('INSERT INTO usuarios (nombre, usuario, email, rol, activo, pass_hash) VALUES (?,?,?,?,?,?)', array_merge(array_values($nuevos), [password_hash($pass, PASSWORD_DEFAULT)]));
                    bitacora('crear', 'usuario', (int)db()->lastInsertId(), $usr, [], $nuevos);
                    return;
                }
                $antes = fila('SELECT nombre, usuario, email, rol, activo FROM usuarios WHERE id = ? FOR UPDATE', [$id]);
                if (!$antes) throw new RuntimeException('Ese usuario ya no existe.');
                q('UPDATE usuarios SET nombre=?, usuario=?, email=?, rol=?, activo=? WHERE id=?', array_merge(array_values($nuevos), [$id]));
                bitacora('editar', 'usuario', $id, $antes['usuario'], $antes, $nuevos);
                if ($pass !== '') guardar_clave($id, $pass, $usr);
                elseif ($antes['activo'] && !$nuevos['activo']) q('UPDATE usuarios SET sesion = sesion + 1 WHERE id = ?', [$id]);
            });
            flash($id ? 'Usuario guardado.' : 'Usuario creado.');
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        redirigir('?p=usuarios');
    }
    $editar = !empty($_GET['id']) ? fila('SELECT * FROM usuarios WHERE id = ?', [entero($_GET['id'])]) : null;
    $rows = filas('SELECT id, nombre, usuario, email, rol, activo, creado, totp_secreto IS NOT NULL dos_pasos FROM usuarios ORDER BY activo DESC, nombre');
    vista('usuarios', compact('rows', 'editar') + ['titulo' => 'Usuarios']);
}

/** Enlazar otro celular o crear códigos de respaldo: pide otra vez la contraseña y un código. */
function cuenta_dos_pasos(array $u, string $accion): void
{
    $uid = (int)$u['id'];
    $yo = fila('SELECT pass_hash, sesion FROM usuarios WHERE id = ?', [$uid]);
    try {
        if (anotar_intento_codigo($uid) === null) throw new RuntimeException('Demasiados intentos. Espera 15 minutos.');
        // Primero la contraseña: un código correcto con la contraseña mal no se gasta.
        $sin_codigo = $accion === 'cambiar_celular' && entro_con_respaldo();
        if (!password_verify((string)($_POST['actual'] ?? ''), $yo['pass_hash']) || (!$sin_codigo && !gastar_codigo($uid, mb_substr((string)($_POST['codigo'] ?? ''), 0, 40)))) {
            throw new RuntimeException('La contraseña o el código no son correctos. Si acabas de usar ese código, espera el siguiente.');
        }
    } catch (RuntimeException $ex) {
        flash($ex->getMessage(), 'error');
        redirigir('?p=cuenta');
    }
    q('DELETE FROM intentos_login WHERE usuario = ?', ["2p:$uid"]);
    if ($accion === 'cambiar_celular') {
        // El celular anterior sigue sirviendo hasta que el nuevo quede enlazado.
        pedir_verificacion($uid, (int)$yo['sesion'], true);
        redirigir('?p=verificar');
    }
    $_SESSION['codigos_respaldo'] = transaccion(function () use ($uid, $u) {
        bitacora('codigos_2p', 'usuario', $uid, $u['usuario']);
        return nuevos_codigos_respaldo($uid);
    });
    redirigir('?p=codigos_respaldo');
}

function pagina_cuenta(string $metodo): void
{
    $u = usuario();
    if ($metodo === 'POST' && in_array($_POST['accion'] ?? '', ['cambiar_celular', 'nuevos_codigos'], true)) {
        if ($u['rol'] !== 'admin') redirigir('?p=cuenta');
        cuenta_dos_pasos($u, $_POST['accion']);
    }
    if ($metodo === 'POST') {
        $h = valor('SELECT pass_hash FROM usuarios WHERE id = ?', [$u['id']]);
        $nueva = (string)($_POST['nueva'] ?? '');
        if (anotar_intento($u['usuario']) === null) flash('Demasiados intentos. Espera 15 minutos.', 'error');
        elseif (!password_verify((string)($_POST['actual'] ?? ''), $h)) flash('La contraseña actual no es correcta.', 'error');
        else {
            olvidar_intentos($u['usuario']);
            if ($problema = problema_clave($nueva, $u['usuario'])) flash($problema, 'error');
            else {
                transaccion(fn() => guardar_clave((int)$u['id'], $nueva, $u['usuario']));
                session_regenerate_id(true);
                flash('Contraseña cambiada. Se cerraron tus otras sesiones abiertas.');
            }
        }
        redirigir('?p=cuenta');
    }
    vista('cuenta', ['titulo' => 'Mi cuenta', 'respaldos' => $u['rol'] === 'admin' ? (int)valor('SELECT COUNT(*) FROM codigos_respaldo WHERE usuario_id = ?', [$u['id']]) : null]);
}
