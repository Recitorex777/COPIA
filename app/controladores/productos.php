<?php
declare(strict_types=1);

/* ---------- Productos (lista) · ?p=inventario ---------- */

const FILTROS_RAPIDOS_PRODUCTOS = [
    '' => 'Todos',
    'minimo' => 'En mínimo',
    'agotado' => 'Agotados',
    'sin_upc' => 'Sin código',
    'sin_precio' => 'Sin precio',        // solo para quien ve precios
    'sin_medidas' => 'Sin peso o medidas',
    'kits' => 'Kits',
    'compartidos' => 'Códigos compartidos',
    'inactivos' => 'Desactivados',
];

function texto_get(string $clave, int $max = 100): string
{
    return is_scalar($_GET[$clave] ?? null) ? mb_substr(trim((string)$_GET[$clave]), 0, $max) : '';
}

/** WHERE de la lista de productos según la búsqueda, los filtros y el chip elegido. */
function filtros_inventario(): array
{
    $f = texto_get('f', 20);
    $where = [$f === 'inactivos' ? 'p.activo = 0' : 'p.activo = 1'];
    $par = [];
    $buscar = texto_get('q');
    if ($buscar !== '') {
        // Cada palabra debe aparecer en algún campo: "umarex brodax" encuentra marca + nombre.
        [$cond, $par_q] = condicion_palabras($buscar);
        $where[] = $cond;
        array_push($par, ...$par_q);
    }
    if (($piso = texto_get('piso', 40)) !== '') { $where[] = 'ub.piso = ?'; $par[] = $piso; }
    // Submarca: "sin" = productos de la marca elegida que no tienen submarca.
    if (texto_get('submarca', 10) === 'sin') $where[] = 'p.submarca_id IS NULL';
    foreach (['ubicacion' => 'p.ubicacion_id', 'marca' => 'p.marca_id', 'submarca' => 'p.submarca_id', 'color' => 'p.color_id', 'tipo' => 'p.tipo_id'] as $k => $col) {
        $v = entero($_GET[$k] ?? 0);
        if ($v > 0) { $where[] = "$col = ?"; $par[] = $v; }
    }
    switch ($f) {
        case 'minimo': $where[] = 'p.es_kit = 0 AND p.stock_min > 0 AND p.stock > 0 AND p.stock <= p.stock_min'; break;   // los que están en 0 salen en "Agotados"
        case 'sin_precio': if (puede('costos')) $where[] = 'p.precio IS NULL AND p.precio_usd IS NULL'; break;
        case 'sin_medidas': $where[] = '(p.peso_kg IS NULL OR p.largo_cm IS NULL)'; break;
        case 'agotado': $where[] = 'p.es_kit = 0 AND p.stock <= 0'; break;
        case 'sin_upc': $where[] = 'NOT EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id)'; break;
        case 'kits': $where[] = 'p.es_kit = 1'; break;
        case 'compartidos': $where[] = 'EXISTS (SELECT 1 FROM codigos c WHERE c.producto_id = p.id AND c.compartido = 1)'; break;
    }
    return [implode(' AND ', $where), $par];
}

function orden_inventario(): string
{
    $cols = ['nombre' => 'p.nombre', 'marca' => 'mc.valor, sm.valor', 'sku' => 'p.sku', 'stock' => 'p.stock', 'min' => 'p.stock_min', 'ubicacion' => 'ub.piso, ub.seccion'];
    if (puede('costos')) $cols['precio'] = 'p.precio';
    $o = texto_get('o', 20);
    $col = $cols[$o] ?? 'p.nombre';
    $dir = texto_get('d', 1) === 'd' ? 'DESC' : 'ASC';
    // Al buscar sin orden elegido, el SKU o código exacto va primero.
    $q = texto_get('q');
    $exacto = $q !== '' && $o === ''
        ? '(p.sku = ' . db()->quote($q) . ' OR EXISTS (SELECT 1 FROM codigos ce WHERE ce.producto_id = p.id AND ce.codigo = ' . db()->quote($q) . ')) DESC, '
        : '';
    if ($col === 'ub.piso, ub.seccion') return "{$exacto}ub.piso $dir, ub.seccion $dir, p.nombre ASC";
    if ($col === 'mc.valor, sm.valor') return "{$exacto}mc.valor $dir, sm.valor $dir, p.nombre ASC";
    return "$exacto$col $dir, p.nombre ASC";
}

/** Un texto que parece código de barras o SKU (sin espacios). */
function parece_codigo(string $t): bool
{
    return (bool)preg_match('/^[A-Za-z0-9._\-\/]{4,64}$/', $t);
}

function pagina_inventario(string $metodo): void
{
    exigir('ver');
    $q = texto_get('q');
    // Si se escaneó o escribió un código que existe, se abre directo ese producto.
    if ($q !== '' && parece_codigo($q) && texto_get('f', 20) !== 'inactivos') {
        $exactos = buscar_por_codigo($q);
        if (count($exactos) === 1) redirigir('?p=producto&id=' . (int)$exactos[0]['id']);
    }
    [$where, $par] = filtros_inventario();
    $desde = ' FROM productos p' . SQL_PRODUCTO_UNIONES . " WHERE $where";
    $pg = paginar(
        'SELECT COUNT(*)' . $desde,
        'SELECT ' . SQL_PRODUCTO_CAMPOS . ', ' . SQL_CODIGO_PRINCIPAL . ' codigo_principal' . $desde . ' ORDER BY ' . orden_inventario(),
        $par,
        25
    );
    $codigo_nuevo = ($q !== '' && $pg['total'] === 0 && parece_codigo($q) && !buscar_por_codigo($q) && codigo_libre($q)) ? normalizar_upc($q) : '';
    vista('inventario', [
        'pg' => $pg,
        'rows' => $pg['filas'],
        'total_catalogo' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1'),
        'codigo_nuevo' => $codigo_nuevo,
        'opciones' => [
            'piso' => array_combine(pisos(), pisos()) ?: [],
            'ubicacion' => array_column(array_map(fn($u) => ['id' => $u['id'], 't' => texto_ubicacion($u['piso'], $u['seccion'])],
                filas('SELECT id, piso, seccion FROM ubicaciones ORDER BY piso, seccion')), 't', 'id'),
            'marca' => opciones_catalogo('marca', null, true),
            'submarca' => ['sin' => 'Sin submarca'] + opciones_catalogo('submarca', null, true),
            'color' => opciones_catalogo('color', null, true),
            'tipo' => opciones_catalogo('tipo', null, true),
        ],
        'marcas_submarcas' => marcas_de_submarcas(),
        'titulo' => 'Productos',
    ]);
}

/** Descarga de la lista tal como se está viendo: ?p=exportar (CSV) o &formato=xlsx (Excel). */
function pagina_exportar(string $metodo): void
{
    exigir('exportar');
    [$where, $par] = filtros_inventario();
    $dinero = puede('costos');
    $excel = ($_GET['formato'] ?? '') === 'xlsx';
    $orden = orden_inventario();
    $quien = usuario()['nombre'];
    @set_time_limit(300);
    // El resultado se lee del servidor poco a poco para no llenar la memoria. Mientras se lee no se puede hacer otra
    // consulta: lo que necesitan los cálculos (ajustes y tarifas) se carga antes y queda guardado.
    tipo_cambio();
    $zona = $dinero ? zona_habitual() : '';
    db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $st = q('SELECT p.nombre, mc.valor marca, sm.valor submarca, co.valor color, ti.valor tipo_producto, p.sku,
                    (SELECT GROUP_CONCAT(c.codigo SEPARATOR \' \') FROM codigos c WHERE c.producto_id = p.id) codigos,
                    ub.piso, ub.seccion, p.stock, p.reservado, p.stock_min, p.es_kit, p.activo, p.costo, p.precio, p.precio_usd,
                    p.peso_kg, p.largo_cm, p.ancho_cm, p.alto_cm
               FROM productos p' . SQL_PRODUCTO_UNIONES . " WHERE $where ORDER BY $orden", $par);
    $nombre = 'productos-' . date('Y-m-d-Hi');
    if ($excel) exportar_excel($st, $dinero, $zona, $nombre, $quien);
    // Primero a un temporal: si la base falla a la mitad sale un error y no un archivo incompleto que parece bueno.
    $out = tmpfile();
    if (!$out) throw new RuntimeException('El servidor no dejó crear un archivo temporal para el CSV.');
    fwrite($out, "\xEF\xBB\xBF");
    $enc = ['Nombre', 'Marca', 'Submarca', 'Color', 'Tipo', 'SKU', 'Codigos', 'Ubicacion', 'Existencia', 'Apartado', 'Disponible', 'Minimo', 'Kit', 'Activo'];
    if ($dinero) array_push($enc, 'Costo', 'Precio', 'Precio USD');
    fputcsv($out, array_merge($enc, ['Peso kg', 'Largo cm', 'Ancho cm', 'Alto cm']));
    while ($r = $st->fetch()) {
        $fila = [$r['nombre'], $r['marca'], $r['submarca'], $r['color'], $r['tipo_producto'], $r['sku'], $r['codigos'],
            texto_ubicacion($r['piso'], $r['seccion']), $r['es_kit'] ? '' : $r['stock'], $r['es_kit'] ? '' : $r['reservado'],
            $r['es_kit'] ? '' : (int)$r['stock'] - (int)$r['reservado'], $r['stock_min'] ?: '',
            $r['es_kit'] ? 'Si' : 'No', $r['activo'] ? 'Si' : 'No'];
        if ($dinero) array_push($fila, $r['costo'] ?? '', $r['precio'] ?? '', $r['precio_usd'] ?? '');
        fputcsv($out, array_map('celda_csv', array_merge($fila, [$r['peso_kg'], $r['largo_cm'], $r['ancho_cm'], $r['alto_cm']])));
    }
    $st->closeCursor();
    db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    bitacora('exportacion', "$quien descargó el CSV de productos");
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"$nombre.csv\"");
    header('Cache-Control: no-store');
    header('Content-Length: ' . fstat($out)['size']);
    rewind($out);
    fpassthru($out);
    exit;
}

/** El mismo listado en Excel (.xlsx), con envío y valor de la existencia, y una hoja de resumen. */
function exportar_excel(PDOStatement $st, bool $dinero, string $zona, string $nombre, string $quien): void
{
    $columnas = array_merge(
        [['Producto', 'texto', 38], ['Marca', 'texto', 18], ['Submarca', 'texto', 18], ['Color', 'texto', 12], ['Tipo', 'texto', 16], ['SKU', 'texto', 20], ['Códigos', 'texto', 18], ['Ubicación', 'texto', 16],
         ['Kit', 'texto', 7], ['Existencia', 'entero', 12], ['Apartado', 'entero', 11], ['Disponible', 'entero', 12], ['Mínimo', 'entero', 10]],
        $dinero ? [['Costo (pesos)', 'dinero', 14], ['Precio (pesos)', 'dinero', 15], ['Precio (dólares)', 'dinero', 16], ['Capturado en', 'texto', 13], ['Valor de la existencia (pesos)', 'dinero', 28]] : [],
        [['Peso (kg)', 'kilos', 11], ['Largo (cm)', 'medida', 11], ['Ancho (cm)', 'medida', 12], ['Alto (cm)', 'medida', 11], ['Peso volumétrico (kg)', 'kilos', 21], ['Peso que se cobra (kg)', 'kilos', 22]],
        $dinero ? [['Envío más barato (pesos)', 'dinero', 24], ['Paquetería', 'texto', 16], ['Envío al público (pesos)', 'dinero', 24]] : []
    );
    $t = ['productos' => 0, 'piezas' => 0, 'valor' => 0.0, 'sin_precio' => 0, 'sin_convertir' => 0, 'sin_medidas' => 0];
    $renglones = (function () use ($st, $dinero, $zona, &$t) {
        while ($r = $st->fetch()) {
            $kit = (bool)$r['es_kit'];
            $m = en_monedas($r);
            $w = peso_envio($r);
            $envio = $w && $dinero ? (costos_envio($w['cobrable'], $zona)[0] ?? null) : null;
            $valor = $kit || $m['MXN'] === null ? null : round($m['MXN'] * max(0, (int)$r['stock']), 2);
            $t['productos']++;
            if (!$kit) $t['piezas'] += max(0, (int)$r['stock']);
            $t['valor'] += $valor ?? 0;
            if ($m['MXN'] === null) $t[$m['USD'] === null ? 'sin_precio' : 'sin_convertir']++;
            if (!$w) $t['sin_medidas']++;
            yield array_merge(
                [$r['nombre'], $r['marca'], $r['submarca'], $r['color'], $r['tipo_producto'], $r['sku'], $r['codigos'], texto_ubicacion($r['piso'], $r['seccion']), $kit ? 'Sí' : null,
                 $kit ? null : (int)$r['stock'], $kit ? null : (int)$r['reservado'], $kit ? null : (int)$r['stock'] - (int)$r['reservado'], $kit || !$r['stock_min'] ? null : (int)$r['stock_min']],
                $dinero ? [$r['costo'], $m['MXN'], $m['USD'], $m['MXN'] === null && $m['USD'] === null ? null : ($r['precio_usd'] !== null ? 'Dólares' : 'Pesos'), $valor] : [],
                [$r['peso_kg'], $r['largo_cm'], $r['ancho_cm'], $r['alto_cm'], $w['volumetrico'] ?? null, $w['cobrable'] ?? null],
                $dinero ? [$envio['precio'] ?? null, $envio['paqueteria'] ?? null, $envio['publico'] ?? null] : []
            );
        }
    })();
    $hoja = hoja_xlsx($columnas, $renglones);
    $st->closeCursor();
    db()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $tc = tipo_cambio();
    $resumen = [['Generado', date('d/m/Y H:i')], ['Productos', [$t['productos'], 'entero']], ['Piezas en existencia', [$t['piezas'], 'entero']], ['Sin peso o medidas', [$t['sin_medidas'], 'entero']]];
    if ($dinero) {
        array_push($resumen, ['Valor de la existencia (pesos)', [round($t['valor'], 2), 'dinero']], ['Valor de la existencia (dólares)', $tc ? [round($t['valor'] / $tc, 2), 'dinero'] : 'Falta el tipo de cambio'],
            ['Productos sin precio', [$t['sin_precio'], 'entero']],
            ['Pesos por dólar', $tc ? [$tc, 'cambio'] : 'Sin capturar'], ['Tipo de cambio capturado', $tc ? fecha_corta(ajuste_app('tipo_cambio_fecha')) : null]);
        if ($t['sin_convertir']) $resumen[] = ['En dólares, no sumados por falta de tipo de cambio', [$t['sin_convertir'], 'entero']];
        if (destinos_envio()) $resumen[] = ['Envío calculado a la zona', nombre_destino($zona)];
        $resumen[] = ['Descuento sobre el envío al público (%)', [descuento_envio(), 'porcentaje']];
    }
    $resumen[] = ['Divisor del peso volumétrico', [divisor_volumetrico(), 'entero']];
    $resumen = hoja_xlsx([['Dato', 'texto', 46], ['Valor', 'texto', 24]], $resumen);
    bitacora('exportacion', "$quien descargó el Excel de productos ({$t['productos']})");
    enviar_xlsx(['Productos' => $hoja, 'Resumen' => $resumen], function (int $bytes) use ($nombre) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"$nombre.xlsx\"");
        header("Content-Length: $bytes");
        header('Cache-Control: no-store');
    });
    exit;
}


/* ---------- Producto: alta, edición y kardex · ?p=producto ---------- */

/** Datos para los selects del formulario de producto. */
function opciones_formulario_producto(?array $p): array
{
    return [
        'marca' => opciones_catalogo('marca', $p ? (int)$p['marca_id'] : null),
        'submarca' => opciones_catalogo('submarca', $p && !empty($p['submarca_id']) ? (int)$p['submarca_id'] : null),
        'marca_de_submarca' => marcas_de_submarcas(),
        'color' => opciones_catalogo('color', $p ? (int)$p['color_id'] : null),
        'tipo' => opciones_catalogo('tipo', $p ? (int)$p['tipo_id'] : null),
        'ubicaciones' => lista_ubicaciones($p ? (int)$p['ubicacion_id'] : null),
    ];
}

function pagina_producto(string $metodo): void
{
    exigir('ver');
    $id = entero($_GET['id'] ?? 0);
    $p = $id ? producto($id) : null;
    if ($id && !$p) { http_response_code(404); vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }

    // Alta: si hay error se vuelve a mostrar el formulario con lo que se escribió.
    if (!$p) {
        $error = null;
        // Si el alta viene de Entradas, Devoluciones o Dañados, al guardar se regresa ahí con el producto ya elegido.
        $volver = (string)($_POST['volver'] ?? $_GET['volver'] ?? '');
        if (!isset(PANTALLAS_MOVIMIENTO[$volver])) $volver = '';
        $form = ['nuevo_codigo' => normalizar_upc((string)($_GET['codigo'] ?? '')), 'ubicacion_id' => (int)($_SESSION['ultima_ubicacion'] ?? 0)];
        // Desde "Publicaciones sin ligar": el alta llega con el SKU y el título de la publicación, y al guardar se liga.
        $publicacion = puede('ligar_publicaciones') ? entero($_POST['publicacion'] ?? $_GET['publicacion'] ?? 0) : 0;
        $pub = $publicacion ? fila('SELECT id, sku_externo, titulo FROM publicaciones WHERE id = ? AND producto_id IS NULL', [$publicacion]) : null;
        if ($pub) $form += ['sku' => (string)$pub['sku_externo'], 'nombre' => (string)$pub['titulo']];
        else $publicacion = 0;
        if ($metodo === 'POST') {
            exigir('editar_producto');
            $form = $_POST;
            try {
                $d = datos_producto_de_formulario($_POST, null);
                // El alta lleva precio (lo escribe quien puede ver precios; los demás lo dejan pendiente).
                if (puede('costos') && $d['precio'] === null && $d['precio_usd'] === null) throw new RuntimeException('Escribe el precio de venta.');
                $otros = array_map('strval', array_filter((array)($_POST['otros'] ?? []), 'is_scalar'));
                $nuevo = alta_producto($d, [
                    'upc' => (string)($_POST['upc'] ?? ''),
                    'otros' => $otros,
                    'interno' => !empty($_POST['interno']),
                    'compartir' => !empty($_POST['compartir']),
                ]);
                if ($d['ubicacion_id']) $_SESSION['ultima_ubicacion'] = $d['ubicacion_id'];
                $tiene_interno = (bool)valor("SELECT 1 FROM codigos WHERE producto_id = ? AND tipo = 'interno'", [$nuevo]);
                if ($publicacion) {
                    ligar_publicacion($publicacion, $nuevo, usuario());
                    flash('Producto dado de alta y ligado a la publicación. La existencia entra con una Entrada.');
                    redirigir('?p=integraciones&tab=sin_ligar');
                }
                flash('Producto dado de alta con existencia 0. La existencia entra con una Entrada.'
                    . ($tiene_interno ? ' Se generó su código interno: imprime la etiqueta y pégala al producto.' : ''));
                redirigir($volver !== '' ? '?p=' . $volver . '&producto=' . $nuevo : '?p=producto&id=' . $nuevo);
            } catch (Throwable $ex) {
                $error = $ex instanceof PDOException ? 'No se pudo guardar. Revisa los datos e intenta de nuevo.' : $ex->getMessage();
                if ($ex instanceof PDOException) error_log('Alta de producto: ' . $ex->getMessage());
            }
        }
        vista('producto_nuevo', [
            'titulo' => 'Nuevo producto',
            'error' => $error,
            'form' => $form,
            'opciones' => opciones_formulario_producto(null),
            'volver' => $volver,
            'publicacion' => $publicacion,
            'es_admin' => es_admin(),
        ]);
        return;
    }

    if ($metodo === 'POST') {
        exigir('editar_producto');
        $accion = (string)($_POST['accion'] ?? 'guardar');
        $quien = usuario()['nombre'];
        try {
            switch ($accion) {
                case 'guardar':
                    $vieja = isset($_POST['huella']) && $_POST['huella'] !== huella_producto($p);
                    try {
                        $d = datos_producto_de_formulario($_POST, $p);
                    } catch (RuntimeException $ex) {
                        throw $vieja ? new RuntimeException(PRODUCTO_CAMBIO) : $ex;
                    }
                    // Con doble clic llega dos veces lo mismo: si ya quedó como se pidió, no es un choque.
                    if ($vieja && array_filter($d, fn($v, $k) => (string)$v !== (string)($p[$k] ?? ''), ARRAY_FILTER_USE_BOTH)) throw new RuntimeException(PRODUCTO_CAMBIO);
                    editar_producto($p, $d);
                    if ($d['ubicacion_id']) $_SESSION['ultima_ubicacion'] = $d['ubicacion_id'];
                    flash('Producto guardado.');
                    break;
                case 'reactivar':
                    if (!$p['activo']) {
                        q('UPDATE productos SET activo = 1 WHERE id = ?', [$id]);
                        encolar_stock([$id]);
                        bitacora('producto_cambio', "$quien reactivó \"{$p['nombre']}\"", 'producto', $id);
                    }
                    flash('Producto reactivado.');
                    break;
                case 'agregar_codigo':
                    $tipo = in_array($_POST['tipo'] ?? '', ['upc', 'otro'], true) ? $_POST['tipo'] : 'upc';
                    $c = agregar_codigo($id, (string)($_POST['codigo'] ?? ''), $tipo, !empty($_POST['compartir']));
                    $compartido = (bool)valor('SELECT compartido FROM codigos WHERE producto_id = ? AND codigo = ?', [$id, $c]);
                    bitacora('producto_cambio', "$quien agregó el código $c a \"{$p['nombre']}\"" . ($compartido ? ' (compartido entre variantes)' : ''), 'producto', $id);
                    flash($compartido ? "Código $c agregado como compartido: al escanearlo la app preguntará cuál variante es." : "Código $c agregado.", $compartido ? 'aviso' : 'ok');
                    break;
                case 'quitar_codigo':
                    $c = quitar_codigo($id, entero($_POST['codigo_id'] ?? 0));
                    if ($c !== null) {
                        bitacora('producto_cambio', "$quien quitó el código $c de \"{$p['nombre']}\"", 'producto', $id);
                        flash("Código $c quitado.");
                    }
                    break;
                case 'codigo_interno':
                    $c = asignar_codigo_interno($id);
                    bitacora('producto_cambio', "$quien generó el código interno $c para \"{$p['nombre']}\"", 'producto', $id);
                    flash("Código interno $c asignado. Imprime la etiqueta y pégala al producto.");
                    break;
                case 'agregar_pieza':
                    if (!$p['es_kit']) throw new RuntimeException('Este producto no es kit.');
                    $encontrados = buscar_por_codigo((string)($_POST['pieza'] ?? ''));
                    if (count($encontrados) !== 1) throw new RuntimeException(count($encontrados) ? 'Ese código es de varios productos; usa el SKU exacto.' : 'No encontré esa pieza.');
                    $pz = $encontrados[0];
                    if ((int)$pz['id'] === $id || $pz['es_kit']) throw new RuntimeException('Una pieza no puede ser el mismo kit ni otro kit.');
                    $cant = max(1, min(1000, entero($_POST['cantidad'] ?? 1, 1)));
                    q('INSERT INTO kit_piezas (kit_id, pieza_id, cantidad) VALUES (?,?,?) ON DUPLICATE KEY UPDATE cantidad = VALUES(cantidad)', [$id, $pz['id'], $cant]);
                    bitacora('producto_cambio', "$quien puso $cant × \"{$pz['nombre']}\" en el kit \"{$p['nombre']}\"", 'producto', $id);
                    encolar_stock([$id]);
                    flash('Pieza agregada al kit.');
                    break;
                case 'quitar_pieza':
                    $pieza_id = entero($_POST['pieza_id'] ?? 0);
                    $nom = valor('SELECT nombre FROM productos WHERE id = ?', [$pieza_id]);
                    q('DELETE FROM kit_piezas WHERE kit_id = ? AND pieza_id = ?', [$id, $pieza_id]);
                    if ($nom !== null) bitacora('producto_cambio', "$quien quitó \"$nom\" del kit \"{$p['nombre']}\"", 'producto', $id);
                    encolar_stock([$id]);
                    flash('Pieza quitada.');
                    break;
            }
        } catch (Throwable $ex) {
            if ($ex instanceof PDOException) error_log('Producto: ' . $ex->getMessage());
            flash($ex instanceof PDOException ? 'No se pudo guardar. Intenta de nuevo.' : $ex->getMessage(), 'error');
            // Lo escrito no se pierde, salvo que alguien más haya cambiado el producto: ahí hay que ver los datos de ahora.
            if ($accion === 'guardar' && $ex->getMessage() !== PRODUCTO_CAMBIO) $_SESSION['producto_form'] = ['id' => $id, 'datos' => array_map(fn($v) => mb_substr(mb_scrub((string)$v), 0, 300), array_filter($_POST, 'is_scalar'))];
        }
        redirigir('?p=producto&id=' . $id);
    }

    // Si la edición no se pudo guardar, el formulario vuelve con lo que se escribió.
    $escrito = $_SESSION['producto_form'] ?? null;
    unset($_SESSION['producto_form']);
    $f = $p;
    if ($escrito && (int)$escrito['id'] === $id) {
        foreach (['nombre', 'sku', 'marca_id', 'submarca_id', 'color_id', 'tipo_id', 'ubicacion_id', 'stock_min', 'costo', 'precio', 'moneda', 'colchon_global', ...CAMPOS_PAQUETE] as $k) if (isset($escrito['datos'][$k])) $f[$k] = $escrito['datos'][$k];
        foreach (['es_kit', 'activo'] as $k) $f[$k] = empty($escrito['datos'][$k]) ? 0 : 1;
        $f['piso'] = valor('SELECT piso FROM ubicaciones WHERE id = ?', [(int)$f['ubicacion_id']]) ?? '';
    } else $escrito = null;

    // Kardex: todos los movimientos del producto, paginados.
    $pg_movs = paginar(
        'SELECT COUNT(*) FROM movimientos m WHERE m.producto_id = ?',
        sql_movimientos() . ' WHERE m.producto_id = ? ORDER BY m.id DESC',
        [$id],
        15
    );
    vista('producto', [
        'titulo' => $p['nombre'],
        'pg_movs' => $pg_movs,
        'p' => $p,
        'f' => $f,
        'escrito' => $escrito !== null,
        'opciones' => opciones_formulario_producto($p),
        'es_admin' => es_admin(),
        'codigos' => codigos_de($id),
        'piezas' => $p['es_kit'] ? piezas_kit($id) : [],
        'en_kits' => filas('SELECT k.kit_id, p.nombre FROM kit_piezas k JOIN productos p ON p.id = k.kit_id WHERE k.pieza_id = ?', [$id]),
        'ritmo' => $p['es_kit'] || !ve_movimientos_producto() ? null : ritmo_venta($id, (int)$p['stock']),
        'bolsas' => bolsas_producto($p),
        'movs' => marcar_revertidos($pg_movs['filas']),
        'ver_movimientos' => ve_movimientos_producto(),
        'alertas' => !ve_movimientos_producto() ? [] : filas("SELECT a.mensaje, a.creada, r.nombre regla FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id WHERE a.producto_id = ? AND a.estado = 'abierta'", [$id]),
    ]);
}

function pagina_etiquetas(string $metodo): void
{
    exigir('ver');
    $id = entero($_GET['id'] ?? 0);
    $p = producto($id);
    if (!$p) { vista('error', ['titulo' => 'No encontrado', 'mensaje' => 'Ese producto no existe.']); return; }
    $codigo = (string)($_GET['codigo'] ?? '');
    $cods = array_column(codigos_de($id), 'codigo');
    if (!in_array($codigo, $cods, true)) $codigo = $cods[0] ?? (string)$p['sku'];
    if ($codigo === '') {
        vista('error', ['titulo' => 'Sin código', 'mensaje' => 'Este producto no tiene código ni SKU. Genera su código interno desde la pantalla del producto.']);
        return;
    }
    vista('etiquetas', ['p' => $p, 'codigo' => $codigo, 'cantidad' => min(200, max(1, entero($_GET['n'] ?? 1, 1))), 'sin_plantilla' => true]);
}

/* ---------- API para el formulario de producto ---------- */

/** "Agregar nueva…" en los selects de marca, color y tipo. */
function pagina_api_catalogo(string $metodo): void
{
    if ($metodo !== 'POST') json_respuesta(['error' => 'Método no permitido'], 405);
    if (!puede('listas')) json_respuesta(['error' => 'Tu rol no puede agregar valores a las listas.'], 403);
    $grupo = (string)($_POST['grupo'] ?? '');
    if (!isset(GRUPOS_CATALOGO[$grupo])) json_respuesta(['error' => 'Lista no válida.'], 400);
    try {
        json_respuesta(['ok' => true] + agregar_a_catalogo($grupo, (string)($_POST['valor'] ?? ''), entero($_POST['padre'] ?? 0) ?: null));
    } catch (Throwable $ex) {
        json_respuesta(['error' => $ex instanceof PDOException ? 'No se pudo guardar.' : $ex->getMessage()], 422);
    }
}

/** Revisa en vivo si un código o SKU ya lo tiene otro producto (para avisar antes de guardar). */
function pagina_api_codigo_libre(string $metodo): void
{
    exigir('editar_producto');
    $codigo = (string)($_GET['codigo'] ?? '');
    $duenos = duenos_de_codigo($codigo, entero($_GET['ignorar'] ?? 0) ?: null);
    json_respuesta([
        'libre' => !$duenos,
        'duenos' => array_map(fn($d) => ['id' => (int)$d['id'], 'nombre' => $d['nombre'], 'sku' => $d['sku'], 'como' => $d['como']], $duenos),
    ]);
}
