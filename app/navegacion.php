<?php
declare(strict_types=1);

/* ---------- Navegación: botones grandes arriba + campanita + Menú (opciones_menu) ----------
   Cada pantalla (?p=…) pertenece a una sección. La sección muestra sus pestañas debajo del título.
   Pestaña: [página, texto, permisos (basta uno), parámetros extra de la URL]. */

// Pseudo-permiso de navegación: solo el administrador principal (Auditoría). No es un permiso de rol.
const PERMISO_PRINCIPAL = '__principal';

const SECCIONES = [
    'inicio' => ['texto' => 'Inicio', 'paginas' => ['inicio', 'guia', 'cuenta'], 'pestanas' => []],
    'escanear' => ['texto' => 'Escanear', 'paginas' => ['escanear', 'entradas', 'devoluciones', 'danados', 'conteo'],
        'pestanas' => []], // Escanear usa su propia barra de botones grandes (_modos_escanear.php)
    'pedidos' => ['texto' => 'Pedidos',
        'paginas' => ['salidas', 'venta', 'venta_nueva', 'venta_editar', 'venta_validar', 'nota_venta', 'notas', 'nota_nueva', 'nota_editar', 'clientes',
                      'guias', 'posventa', 'evidencia', 'preguntas', 'factura_ml', 'evidencia_tg', 'evidencia_enlace'],
        'pestanas' => [
            ['salidas', 'Pedidos', ['ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar']],
            ['notas', 'Notas de venta', ['ventas_registrar']],
            ['posventa', 'Reclamos y devoluciones', ['posventa']],
            ['preguntas', 'Preguntas', ['preguntas']],
        ]],
    // Mercado Libre Full: otra área de la empresa, con su propia persona (rol "Full").
    'full' => ['texto' => 'Full', 'paginas' => ['full_sku', 'full'],
        'pestanas' => [
            ['full_sku', 'Por modelo (SKU)', ['full_planear', 'full_preparar']],
            ['full', 'Envíos y cobertura', ['full_planear', 'full_preparar']],
        ]],
    'productos' => ['texto' => 'Productos',
        'paginas' => ['inventario', 'producto', 'etiquetas', 'resurtir', 'sugeridos', 'compras', 'precios'],
        'pestanas' => [
            ['inventario', 'Productos', ['ver']],
            ['resurtir', 'Por resurtir', ['resurtir']],
            ['sugeridos', 'Mínimos sugeridos', ['sugeridos']],   // abre Por resurtir con ese filtro
            ['compras', 'Órdenes de compra', ['compras']],
            ['precios', 'Precios y envíos', ['costos']],
        ]],
    'reportes' => ['texto' => 'Reportes', 'paginas' => ['reportes', 'historial', 'cuentas_ml', 'conversion'],
        'pestanas' => [
            ['reportes', 'Reportes', ['dashboard']],
            ['cuentas_ml', 'Cuentas ML', ['dashboard']],
            ['conversion', 'Conversión', ['dashboard']],
            ['historial', 'Historial', ['historial', 'historial_propio']],
        ]],
    'ajustes' => ['texto' => 'Ajustes',
        'paginas' => ['ajustes', 'integraciones', 'telegram', 'listas', 'importar', 'usuarios', 'seguridad', 'auditoria', 'configuracion', 'alertas', 'reglas'],
        'pestanas' => [
            ['ajustes', 'Todo', []],
            ['alertas', 'Alertas', ['alertas']],
            ['integraciones', 'Integraciones', ['integraciones', 'ligar_publicaciones']],
            ['listas', 'Listas', ['listas']],
            ['importar', 'Importar', ['importar']],
            ['usuarios', 'Usuarios', ['cuentas']],
            ['seguridad', 'Seguridad', ['seguridad']],
            ['auditoria', 'Auditoría', [PERMISO_PRINCIPAL]],
            ['configuracion', 'Configuración', ['configuracion']],
        ]],
];

/** ¿Puede abrir algo que pide alguno de estos permisos? (incluye el pseudo-permiso del principal) */
function puede_navegar(array $permisos): bool
{
    if (in_array(PERMISO_PRINCIPAL, $permisos, true)) return es_admin_principal();
    return puede_alguno(...$permisos);
}

/** Sección a la que pertenece una página. */
function seccion_de_pagina(string $p): string
{
    foreach (SECCIONES as $k => $s) if (in_array($p, $s['paginas'], true)) return $k;
    return 'inicio';
}

/** Pestañas de una sección que el usuario puede abrir: [[pagina, texto], …]. */
function pestanas_visibles(string $seccion): array
{
    $r = [];
    foreach (SECCIONES[$seccion]['pestanas'] ?? [] as [$p, $texto, $permisos]) {
        if ($p === 'ajustes' ? !opciones_ajustes() : ($permisos && !puede_navegar($permisos))) continue;
        $r[] = [$p, $texto];
    }
    return $r;
}

/**
 * Los botones grandes de arriba: [clave => [texto, url, contador]]. Solo los que el rol puede abrir.
 * Inicio siempre; Escanear con cualquier modo; Pedidos, Productos y Reportes con su primera pestaña visible.
 */
function botones_menu(): array
{
    $b = ['inicio' => ['Inicio', '?p=inicio', null]];
    if (modos_escanear()) $b['escanear'] = ['Escanear', '?p=' . modos_escanear()[0]['url'], null];
    foreach (['pedidos' => 'salidas', 'productos' => 'resurtir', 'full' => null, 'reportes' => null] as $sec => $contador) {
        $vis = pestanas_visibles($sec);
        if (!$vis) continue;
        $b[$sec] = [SECCIONES[$sec]['texto'], '?p=' . $vis[0][0], $contador];
    }
    return $b;
}

/** Tarjetas de Ajustes ("Ver para qué sirve cada opción") que el usuario puede abrir: [pagina, texto, descripción]. */
function opciones_ajustes(): array
{
    $todas = [
        ['precios', 'Precios y envíos', 'Tipo de cambio del dólar, tarifas por zona y cuánto cuesta un envío.', ['costos']],
        ['sugeridos', 'Mínimos sugeridos', 'Cuánto conviene tener de cada producto según lo que se vende.', ['sugeridos']],
        ['historial', 'Historial', puede('historial') ? 'Cada entrada, salida y ajuste: qué, cuánto, cuándo y quién.' : 'Tus propios movimientos.', ['historial', 'historial_propio']],
        ['alertas', 'Alertas', 'Todas las alertas y las reglas que las disparan.', ['alertas']],
        ['integraciones', 'Integraciones', 'Mercado Libre, WooCommerce y llaves de la API.', ['integraciones', 'ligar_publicaciones']],
        ['telegram', 'Telegram', telegram_activo() ? 'Bot, webhook y fotos de evidencia de los pedidos.' : 'Sin configurar.', ['integraciones']],
        ['listas', 'Listas', 'Marcas, colores, canales, trabajadores, paqueterías…', ['listas']],
        ['importar', 'Importar', 'Subir productos desde un CSV o Google Sheets.', ['importar']],
        ['usuarios', 'Usuarios', 'Quién entra al sistema y con qué rol.', ['cuentas']],
        ['seguridad', 'Seguridad', 'Quién tiene el sistema abierto y desde dónde; cerrar sesiones.', ['seguridad']],
        ['seguridad&pestana=bitacora', 'Bitácora', 'El registro de accesos y cambios: qué se hizo, cuándo y quién.', ['seguridad']],
        ['auditoria', 'Auditoría', 'Todo lo que hace cada persona, Admin CFO incluidos: movimientos, acciones y verificaciones.', [PERMISO_PRINCIPAL]],
        ['configuracion', 'Configuración', 'Nombre, logo, colores y reglas del negocio.', ['configuracion']],
        ['cuenta', 'Mi cuenta', 'Tu contraseña y tu Telegram.', []],
    ];
    return array_values(array_filter($todas, fn($o) => !$o[3] || puede_navegar($o[3])));
}

/**
 * El botón "Menú" de arriba: cada opción por su nombre, en grupos cortos y solo las que el rol puede abrir.
 * [grupo => [[página, texto, ícono, aclaración, permisos (basta uno), parámetros extra], …]]
 * Todo lo de opciones_ajustes() debe estar aquí (prueba 207): si agregas una pantalla allá, agrégala también acá.
 */
function opciones_menu(): array
{
    $todas = [
        'Inventario' => [
            ['precios', 'Precios y envíos', 'precios', '', ['costos'], ''],
            ['sugeridos', 'Mínimos sugeridos', 'reportes', '', ['sugeridos'], ''],
            ['listas', 'Listas', 'listas', 'Marcas, colores, canales, trabajadores…', ['listas'], ''],
            ['importar', 'Importar', 'importar', '', ['importar'], ''],
        ],
        'Conexiones' => [
            ['integraciones', 'Integraciones', 'integraciones', 'Mercado Libre, WooCommerce y API', ['integraciones', 'ligar_publicaciones'], ''],
            ['telegram', 'Telegram', 'telegram', '', ['integraciones'], ''],
        ],
        'Control' => [
            ['alertas', 'Alertas', 'campana', '', ['alertas'], ''],
            ['historial', 'Historial', 'historial', '', ['historial', 'historial_propio'], ''],
            ['usuarios', 'Usuarios', 'usuarios', '', ['cuentas'], ''],
            ['seguridad', 'Bitácora', 'bitacora', '', ['seguridad'], '&pestana=bitacora'],
            ['seguridad', 'Seguridad', 'seguridad', '', ['seguridad'], ''],
            ['auditoria', 'Auditoría', 'actividad', '', [PERMISO_PRINCIPAL], ''],
            ['configuracion', 'Configuración', 'ajustes', '', ['configuracion'], ''],
        ],
    ];
    $r = [];
    foreach ($todas as $grupo => $ops) {
        foreach ($ops as [$p, $texto, $ico, $nota, $permisos, $extra]) {
            if (puede_navegar($permisos)) $r[$grupo][] = ['pagina' => $p, 'texto' => $texto, 'icono' => $ico, 'nota' => $nota, 'url' => "?p=$p$extra"];
        }
    }
    return $r;
}

/** Texto de la opción del Menú que corresponde a la pantalla abierta ('' si ninguna). */
function opcion_menu_actual(string $pagina): string
{
    $texto = match (true) {
        $pagina === 'reglas' => 'Alertas',
        $pagina === 'resurtir' && ($_GET['ver'] ?? '') === 'sugeridos' => 'Mínimos sugeridos',
        $pagina === 'seguridad' && ($_GET['pestana'] ?? '') === 'bitacora' => 'Bitácora',
        $pagina === 'seguridad' => 'Seguridad',
        default => null,
    };
    foreach (opciones_menu() as $ops) foreach ($ops as $o) {
        if ($texto !== null ? $o['texto'] === $texto : $o['pagina'] === $pagina) return $o['texto'];
    }
    return '';
}

/**
 * Botones grandes de Escanear (idea 2): cada uno con su subtítulo, en el orden del diseño.
 * url: la pantalla que hace ese movimiento (las de captura con formulario o el escáner rápido).
 */
function modos_escanear(): array
{
    $todos = [
        ['entrada', 'Entrada', 'llega mercancía', 'entradas', 'entrada'],
        ['salida', 'Salida', 'sale por venta', 'escanear&modo=salida', 'salida'],
        ['devolucion', 'Devolución', 'regresa un cliente', 'devoluciones', 'devolucion'],
        ['danado', 'Dañado', 'se aparta', 'danados', 'danado'],
        ['ajuste', 'Ajuste', 'corrige el stock', 'escanear&modo=ajuste', 'ajuste'],
        ['chequeo', 'Chequeo', 'solo verificar', 'escanear&modo=chequeo', 'chequeo'],
        ['conteo', 'Contar anaquel', 'conteo físico', 'conteo', 'conteo'],
    ];
    $out = [];
    foreach ($todos as [$k, $t, $sub, $url, $permiso]) {
        if (puede($permiso)) $out[] = ['clave' => $k, 'texto' => $t, 'sub' => $sub, 'url' => $url];
    }
    return $out;
}

/** Clave del botón de Escanear que corresponde a la pantalla actual. */
function modo_escanear_actual(): string
{
    $p = (string)($_GET['p'] ?? '');
    $mapa = ['entradas' => 'entrada', 'devoluciones' => 'devolucion', 'danados' => 'danado', 'conteo' => 'conteo'];
    if (isset($mapa[$p])) return $mapa[$p];
    $m = is_string($_GET['modo'] ?? null) ? $_GET['modo'] : '';
    return in_array($m, ['salida', 'ajuste', 'chequeo'], true) ? $m : 'salida';
}

/* ---------- Campanita: las últimas alertas, cada una con liga a donde se resuelve ---------- */

function alertas_campana(int $limite = 5): array
{
    $u = usuario();
    if (!$u || !puede('alertas')) return [];
    $where = "a.estado = 'abierta'";
    $par = [];
    if (!es_admin($u)) { [$cond, $par] = sql_regla_para_roles($u); $where .= " AND $cond"; }
    $rows = filas("SELECT a.id, a.mensaje, a.creada, r.tipo, p.id pid, p.nombre, p.stock
                     FROM alertas a JOIN reglas_alerta r ON r.id = a.regla_id JOIN productos p ON p.id = a.producto_id
                    WHERE $where ORDER BY a.creada DESC LIMIT " . max(1, min(20, $limite)), $par);
    foreach ($rows as &$x) $x += ligar_alerta($x);
    unset($x);
    return $rows;
}

/** A dónde lleva una alerta y de qué color se pinta: ['url', 'accion', 'tono']. */
function ligar_alerta(array $a): array
{
    $pid = (int)$a['pid'];
    switch ($a['tipo']) {
        case 'agotado':
        case 'stock_minimo':
        case 'stock_menor_a':
            return ['url' => '?p=resurtir&q=' . rawurlencode((string)$a['nombre']), 'accion' => 'Resurtir', 'tono' => (int)$a['stock'] <= 0 ? 'rojo' : 'aviso'];
        case 'baja_acelerada':
            return ['url' => '?p=resurtir&ver=sugeridos&q=' . rawurlencode((string)$a['nombre']), 'accion' => 'Revisar mínimo', 'tono' => 'aviso'];
        case 'full_cobertura_baja':
        case 'full_minimo':
            return ['url' => '?p=full&tab=cobertura', 'accion' => 'Planear envío', 'tono' => 'azul'];
        case 'ajuste_grande':
            return ['url' => '?p=conteo', 'accion' => 'Ver conteo', 'tono' => 'rojo'];
        default:
            return ['url' => '?p=producto&id=' . $pid, 'accion' => 'Ver producto', 'tono' => 'gris'];
    }
}

/* ---------- Viñeta de actividad para el administrador principal ----------
   Cuenta lo que hicieron los demás usuarios desde la última vez que lo revisó.
   Las entradas y salidas del sistema no cuentan (son ruido); la última vista vive en usuarios.actividad_vista_id (008). */

const TIPOS_SIN_VINETA = ['acceso', 'salida', 'sesion_expirada'];

function actividad_vista_id(int $uid): int
{
    try {
        return (int)valor('SELECT actividad_vista_id FROM usuarios WHERE id = ?', [$uid]);
    } catch (Throwable $ex) {
        return (int)ajuste_app('actividad_vista_' . $uid, 0); // antes de correr la migración 008
    }
}

/** Actividad nueva de los demás: ['total' => n, 'ultimas' => [...]]. Solo para el principal. */
function actividad_nueva(int $limite = 6): array
{
    $u = usuario();
    if (!$u || !es_admin_principal((int)$u['id'])) return ['total' => 0, 'ultimas' => []];
    $desde = actividad_vista_id((int)$u['id']);
    $marcas = implode(',', array_fill(0, count(TIPOS_SIN_VINETA), '?'));
    $cond = "b.id > ? AND b.usuario_id IS NOT NULL AND b.usuario_id <> ? AND b.tipo NOT IN ($marcas)";
    $par = array_merge([$desde, (int)$u['id']], TIPOS_SIN_VINETA);
    $total = (int)valor("SELECT COUNT(*) FROM bitacora b WHERE $cond", $par);
    $ultimas = $total ? filas("SELECT b.id, b.creado, b.tipo, b.detalle, b.entidad, b.entidad_id, u.nombre
                                FROM bitacora b LEFT JOIN usuarios u ON u.id = b.usuario_id
                               WHERE $cond ORDER BY b.id DESC LIMIT " . max(1, min(20, $limite)), $par) : [];
    return ['total' => $total, 'ultimas' => $ultimas];
}

/** [usuario_id => acciones nuevas] desde la última revisión del principal (vacío para los demás). */
function nuevas_por_usuario(): array
{
    $u = usuario();
    if (!$u || !es_admin_principal((int)$u['id'])) return [];
    $marcas = implode(',', array_fill(0, count(TIPOS_SIN_VINETA), '?'));
    return array_map('intval', array_column(filas("SELECT usuario_id, COUNT(*) n FROM bitacora
        WHERE id > ? AND usuario_id IS NOT NULL AND usuario_id <> ? AND tipo NOT IN ($marcas) GROUP BY usuario_id",
        array_merge([actividad_vista_id((int)$u['id']), (int)$u['id']], TIPOS_SIN_VINETA)), 'n', 'usuario_id'));
}

/** Marca como vista toda la actividad hasta hoy (al abrir Seguridad → Por usuario o la bitácora). */
function marcar_actividad_vista(): void
{
    $u = usuario();
    if (!$u || !es_admin_principal((int)$u['id'])) return;
    $max = (int)valor('SELECT COALESCE(MAX(id), 0) FROM bitacora');
    try {
        q('UPDATE usuarios SET actividad_vista_id = ? WHERE id = ?', [$max, (int)$u['id']]);
    } catch (Throwable $ex) {
        guardar_ajuste('actividad_vista_' . $u['id'], (string)$max);
    }
}

/**
 * Nombre corto arriba a la derecha (idea 1): el principal es "Admin"; los demás administradores
 * "Admin" + su nombre; los demás roles, su nombre de rol + nombre.
 */
function etiqueta_usuario(array $u): string
{
    $primer = explode(' ', trim((string)$u['nombre']))[0] ?? '';
    if (($u['rol'] ?? '') === 'admin') return es_admin_principal((int)$u['id']) ? 'Admin' : trim('Admin ' . $primer);
    return trim((NOMBRES_ROL[$u['rol']] ?? $u['rol']) . ' · ' . $primer);
}

/**
 * Íconos de línea (SVG en la página, sin archivos extra; trazo 1.8, 24×24, color del texto).
 * $clase se agrega a "icono ico" (p. ej. 'ico-luna' para el botón de tema).
 */
function icono(string $nombre, string $clase = ''): string
{
    static $trazos = [
        // Secciones
        'inicio' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h5v-6h4v6h5V9.5"/>',
        'escanear' => '<path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M7 8v8M10.5 8v8M14 8v8M17 8v8"/>',
        'full' => '<path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7" cy="18" r="1.8"/><circle cx="17" cy="18" r="1.8"/>',
        'pedidos' => '<path d="M21 8 12 3 3 8v8l9 5 9-5V8Z"/><path d="m3 8 9 5 9-5M12 13v8"/>',
        'productos' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'reportes' => '<path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/>',
        'campana' => '<path d="M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
        // Controles deslizantes: antes era un engrane que se confundía con el sol del modo claro
        'ajustes' => '<path d="M4 6h8M18 6h2M4 12h2M12 12h8M4 18h9M19 18h1"/><circle cx="15" cy="6" r="2.4"/><circle cx="9" cy="12" r="2.4"/><circle cx="16" cy="18" r="2.4"/>',
        'precios' => '<path d="M12.6 3H20a1 1 0 0 1 1 1v7.4a2 2 0 0 1-.6 1.4l-8 8a2 2 0 0 1-2.8 0l-6.4-6.4a2 2 0 0 1 0-2.8l8-8a2 2 0 0 1 1.4-.6Z"/><circle cx="16" cy="8" r="1.6"/>',
        'historial' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/>',
        'importar' => '<path d="M12 15V3M7 8l5-5 5 5"/><path d="M5 15v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/>',
        'bitacora' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h5"/><path d="m12.5 16.5 1.5 1.5 3-3"/>',
        'usuarios' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M16 4a4 4 0 0 1 0 8M22 21a7 7 0 0 0-4-6.3"/>',
        'listas' => '<path d="M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
        'integraciones' => '<path d="M9 2v5M15 2v5M6 7h12v4a6 6 0 0 1-12 0V7ZM12 17v5"/>',
        'telegram' => '<path d="M21.5 3.5 2.5 11l6.5 2.5L11.5 20l10-16.5Z"/><path d="M9 13.5 21.5 3.5"/>',
        'seguridad' => '<path d="M12 3 4 6v6c0 5 3.4 8 8 9 4.6-1 8-4 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
        'guia' => '<circle cx="12" cy="12" r="9"/><path d="M9.3 9.2a2.8 2.8 0 0 1 5.4 1c0 1.8-2.7 2.3-2.7 3.8M12 17.2h0"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'actividad' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M17 11l2 2 4-4"/>',
        // Interfaz (diseño Titanio)
        'cuenta' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'salir' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'sol' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'luna' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/>',
        'camara' => '<path d="M14.5 4h-5L8 6H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-3Z"/><circle cx="12" cy="13" r="3.5"/>',
        'mas' => '<path d="M12 5v14M5 12h14"/>',
        'menos' => '<path d="M5 12h14"/>',
        'buscar' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'descargar' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 21h14"/>',
        'deshacer' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
        'ok' => '<path d="M20 6 9 17l-5-5"/>',
        'x' => '<path d="M18 6 6 18M6 6l12 12"/>',
        'aviso' => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h0"/>',
        'imprimir' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/>',
        'flecha' => '<path d="m9 18 6-6-6-6"/>',
        'atras' => '<path d="m15 18-6-6 6-6"/>',
        'entrada' => '<path d="M12 4v12M7 11l5 5 5-5"/><path d="M4 20h16"/>',
        'salida' => '<path d="M12 20V8M7 13l5-5 5 5"/><path d="M4 4h16"/>',
        'devolucion' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
        'ajuste' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'chequeo' => '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
        'kit' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'codigo' => '<path d="M4 6v12M8 6v12M11 6v12M15 6v12M18 6v12M21 6v12"/>',
    ];
    return '<svg class="icono ico' . ($clase !== '' ? ' ' . htmlspecialchars($clase, ENT_QUOTES) : '') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($trazos[$nombre] ?? '') . '</svg>';
}
