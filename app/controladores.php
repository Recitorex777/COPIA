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
        $fallos = anotar_intento($usuario);
        if ($fallos === null) {
            $error = 'Demasiados intentos. Espera 15 minutos.';
        } else {
            $u = fila('SELECT id, pass_hash, sesion FROM usuarios WHERE usuario = ? AND activo = 1', [$usuario]);
            // Si el usuario no existe se hace el mismo trabajo: el tiempo de respuesta no debe delatarlo.
            if (!$u) password_hash($pass, PASSWORD_DEFAULT);
            if ($u && password_verify($pass, $u['pass_hash'])) {
                session_regenerate_id(true);
                $_SESSION['uid'] = (int)$u['id'];
                $_SESSION['sesion'] = (int)$u['sesion'];
                olvidar_intentos($usuario);
                if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                    q('UPDATE usuarios SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
                }
                q("INSERT INTO bitacora (usuario_id, usuario, accion, entidad, ip) VALUES (?, ?, 'entrar', 'sesion', ?)", [$u['id'], $usuario, ip_cliente()]);
                redirigir('?p=inicio');
            }
            if ($fallos === FALLOS_PERSONA) bitacora('bloqueo', 'sesion', null, FALLOS_PERSONA . ' contraseñas incorrectas seguidas', [], [], $usuario);
            $error = 'Usuario o contraseña incorrectos.';
        }
    }
    vista('login', ['error' => $error, 'titulo' => 'Entrar', 'sin_menu' => true]);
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
    }
    return [implode(' AND ', $where), $par];
}

function orden_inventario(): string
{
    $cols = ['marca' => 'p.marca', 'modelo' => 'p.modelo', 'sku' => 'p.sku', 'stock' => 'p.stock', 'min' => 'p.stock_min'];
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
        "SELECT p.id, p.marca, p.modelo, p.sku, p.stock, p.stock_min, p.es_kit,
                (SELECT GROUP_CONCAT(c.codigo ORDER BY c.tipo SEPARATOR ', ') FROM codigos c WHERE c.producto_id = p.id) upc
           FROM productos p WHERE $where ORDER BY " . orden_inventario() . " LIMIT $por_pagina OFFSET $offset",
        $par
    );
    $marcas = filas('SELECT marca, COUNT(*) n FROM productos WHERE activo = 1 AND marca <> "" GROUP BY marca ORDER BY marca');
    vista('inventario', compact('rows', 'total', 'pag', 'por_pagina', 'marcas') + ['titulo' => 'Inventario']);
}

function pagina_exportar(string $metodo): void
{
    exigir('exportar');
    [$where, $par] = filtros_inventario();
    bitacora('exportar', 'inventario', null, 'CSV de inventario');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventario-' . date('Y-m-d-Hi') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fila_csv($out, ['Marca', 'Modelo', 'SKU', 'UPC', 'Stock', 'Stock minimo']);
    $st = q("SELECT p.marca, p.modelo, p.sku,
                (SELECT GROUP_CONCAT(c.codigo SEPARATOR ' ') FROM codigos c WHERE c.producto_id = p.id) upc,
                p.stock, p.stock_min
           FROM productos p WHERE $where ORDER BY " . orden_inventario(), $par);
    while ($r = $st->fetch()) fila_csv($out, array_values($r));
    exit;
}

/* ---------- Producto ---------- */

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
                    $sku = limpiar_codigo($_POST['sku'] ?? '');
                    if ($sku === '') throw new RuntimeException('El SKU es obligatorio.');
                    $dup = valor('SELECT id FROM productos WHERE sku = ? AND id <> ?', [$sku, $id]);
                    if ($dup) throw new RuntimeException('Ya existe otro producto con ese SKU.');
                    $kit = isset($_POST['es_kit']) ? 1 : 0;
                    if ($id && $kit && !$p['es_kit']) {
                        if ((int)$p['stock'] !== 0) throw new RuntimeException('Para convertirlo en kit su stock debe estar en 0 (tiene ' . (int)$p['stock'] . '). Haz un conteo en 0 primero.');
                        if (valor('SELECT 1 FROM kit_piezas WHERE pieza_id = ?', [$id])) throw new RuntimeException('Es pieza de otro kit; un kit no puede estar dentro de otro.');
                    }
                    if ($id && !$kit && $p['es_kit'] && valor('SELECT 1 FROM kit_piezas WHERE kit_id = ?', [$id])) {
                        throw new RuntimeException('Quita primero las piezas del kit para convertirlo en producto normal.');
                    }
                    $datos = [$sku, trim($_POST['marca'] ?? ''), trim($_POST['modelo'] ?? ''), max(0, entero($_POST['stock_min'] ?? 0)), $kit];
                    $nuevos = array_combine(['sku', 'marca', 'modelo', 'stock_min', 'es_kit'], $datos);
                    if ($id) {
                        bitacora('editar', 'producto', $id, "SKU {$p['sku']}", array_intersect_key($p, $nuevos), $nuevos);
                        q('UPDATE productos SET sku=?, marca=?, modelo=?, stock_min=?, es_kit=? WHERE id=?', array_merge($datos, [$id]));
                        flash('Producto guardado.');
                    } else {
                        q('INSERT INTO productos (sku, marca, modelo, stock_min, es_kit, activo) VALUES (?,?,?,?,?,1)', $datos);
                        $id = (int)db()->lastInsertId();
                        $upc = normalizar_upc($_POST['upc'] ?? '');
                        if ($upc !== '') q("INSERT IGNORE INTO codigos (producto_id, codigo, tipo) VALUES (?,?,'upc')", [$id, $upc]);
                        bitacora('crear', 'producto', $id, "SKU $sku", [], $nuevos + ($upc !== '' ? ['upc' => $upc] : []));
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
            if (!$id) {
                // Conserva lo que se escribió para no volver a capturarlo
                $_SESSION['viejo_producto'] = array_intersect_key($_POST, array_flip(['marca', 'modelo', 'sku', 'upc', 'stock_inicial', 'stock_min', 'es_kit']));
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
        $datos['viejo'] = $_SESSION['viejo_producto'] ?? [];
        unset($_SESSION['viejo_producto']);
    }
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

    $res = ['nuevos' => 0, 'actualizados' => 0, 'ajustes' => 0, 'omitidos' => 0, 'avisos' => []];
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

            $p = fila('SELECT id, sku, marca, modelo, stock_min FROM productos WHERE sku = ?', [$sku]);
            if ($p) {
                $sets = []; $par = [];
                if ($marca !== '') { $sets[] = 'marca = ?'; $par[] = $marca; }
                if ($modelo !== '') { $sets[] = 'modelo = ?'; $par[] = $modelo; }
                if ($min !== null) { $sets[] = 'stock_min = ?'; $par[] = $min; }
                if ($sets) {
                    q('UPDATE productos SET ' . implode(', ', $sets) . ' WHERE id = ?', array_merge($par, [$p['id']]));
                    $nuevos = array_filter(['marca' => $marca, 'modelo' => $modelo], fn($v) => $v !== '') + ($min !== null ? ['stock_min' => $min] : []);
                    bitacora('editar', 'producto', (int)$p['id'], "SKU {$p['sku']} (importación)", array_intersect_key($p, $nuevos), $nuevos);
                }
                $pid = (int)$p['id'];
                $res['actualizados']++;
            } else {
                q('INSERT INTO productos (sku, marca, modelo, stock_min) VALUES (?,?,?,?)', [$sku, $marca, $modelo, $min ?? 0]);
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
    $rows = filas('SELECT id, nombre, usuario, email, rol, activo, creado FROM usuarios ORDER BY activo DESC, nombre');
    vista('usuarios', compact('rows', 'editar') + ['titulo' => 'Usuarios']);
}

function pagina_cuenta(string $metodo): void
{
    $u = usuario();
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
    vista('cuenta', ['titulo' => 'Mi cuenta']);
}
