<?php
declare(strict_types=1);

// Qué puede hacer cada rol. Para cambiar permisos, edita solo esta lista.
// Roles y reglas de docs (sistema de roles, dic-2026). Cada rol ve y hace solo lo suyo; el servidor
// valida cada permiso (exigir / puede) y la interfaz solo muestra lo permitido.
//   - Administrador (admin): todo. El administrador principal (el dueño, marcado en ajustes_app 'admin_principal')
//     es el único que crea o cambia cuentas de Administrador y de Admin CFO, y el único que ve Auditoría.
//   - Admin CFO (admin_cfo): el "Administrador" del documento: todo (dinero, cancelaciones, ajustes, reportes,
//     usuarios), pero no crea ni cambia cuentas de Administrador ni de Admin CFO. Lo que hace lo ve el principal.
//   - Paquetero (clave 'paqueteria'): escanea y verifica los productos de cada venta, empaca y entrega.
//     Consulta productos y existencias, sin descargar la lista ni ver los movimientos de los demás.
//     Su escaneo confirma la salida física de lo ya vendido: nunca descuenta dos veces.
//   - Ventas: inventario disponible, notas de venta y clientes. Sin costos, sin cancelar, sin tocar existencias.
//   - Compras: solo consulta: inventario, faltantes (Por resurtir), mínimos y sugeridos, alertas y su CSV.
//   - Bajador de inventario: solo salidas (bajas) por escaneo, con motivo; ve solo su propio historial.
//   - Inventarios (clave 'bodega'): entradas, bajas, devoluciones, dañados, ajustes, conteos, productos,
//     códigos y ubicaciones. Sin costos ni precios; no cancela ventas ni administra usuarios.
//   - Full: el área de Mercado Libre Full (otra persona). Sin precios ni ajustes.
// 'costos' = ver y editar costo y precio, y las cifras en dinero de Reportes (información financiera).
// 'exportar' = descargar la lista de productos (Excel o CSV).
// 'historial_propio' = Historial solo con sus propios movimientos (quien no tiene 'historial').
// 'posventa' = reclamos y devoluciones de ML; 'preguntas' = responder preguntas de ML.
const PERMISOS_ADMIN = ['ver', 'exportar', 'entrada', 'salida', 'devolucion', 'ajuste', 'chequeo', 'editar_producto',
    'alertas', 'reglas', 'sugeridos', 'historial', 'importar', 'usuarios', 'deshacer', 'listas', 'danado',
    'dashboard', 'ventas_registrar', 'ventas_validar', 'ventas_empacar_despachar', 'ventas_cancelar',
    'cuentas', 'seguridad', 'configuracion', 'integraciones', 'ligar_publicaciones',
    'full_planear', 'full_preparar', 'costos', 'conteo', 'conteo_aprobar', 'compras', 'resurtir', 'posventa', 'preguntas'];
const PERMISOS = [
    'admin' => PERMISOS_ADMIN,
    'admin_cfo' => PERMISOS_ADMIN,
    'paqueteria' => ['ver', 'ventas_validar', 'ventas_empacar_despachar', 'historial_propio'],
    'ventas' => ['ver', 'exportar', 'ventas_registrar'],
    'compras' => ['ver', 'exportar', 'resurtir', 'alertas'],
    'bajador' => ['salida', 'historial_propio'],
    'bodega' => ['ver', 'exportar', 'entrada', 'salida', 'devolucion', 'danado', 'ajuste', 'chequeo', 'editar_producto', 'listas',
                 'conteo', 'historial', 'resurtir', 'alertas', 'posventa'],
    'full' => ['ver', 'exportar', 'chequeo', 'alertas', 'full_planear', 'full_preparar', 'ligar_publicaciones'],
];
// Roles de administración: todo lo operativo y financiero (los dos), y reglas "solo un administrador".
const ROLES_ADMIN = ['admin', 'admin_cfo'];
// Una persona puede tener varios roles (usuarios.roles_extra): sus permisos se suman. Los adicionales solo
// pueden ser operativos; Administrador y Admin CFO van siempre como rol principal.
const ROLES_EXTRA = ['paqueteria', 'ventas', 'compras', 'bajador', 'bodega', 'full'];

/** Roles adicionales válidos a partir de lo guardado o lo que llega del formulario (sin repetir el principal). */
function limpiar_roles_extra($valor, string $principal): array
{
    $lista = is_array($valor) ? $valor : explode(',', (string)$valor);
    $lista = array_map(fn($r) => trim((string)$r), $lista);
    if (in_array($principal, ROLES_ADMIN, true)) return [];   // un administrador ya tiene todo
    return array_values(array_intersect(ROLES_EXTRA, array_diff($lista, [$principal])));
}

/** Todos los roles de la persona: el principal primero. */
function roles_de(array $u): array
{
    return array_values(array_unique(array_merge([(string)($u['rol'] ?? '')], limpiar_roles_extra($u['roles_extra'] ?? '', (string)($u['rol'] ?? '')))));
}

/**
 * ¿Ve los movimientos y avisos en la página de un producto? Paquetero ve el producto y su existencia, no lo que
 * hicieron los demás. Si además tiene otro rol que consulta productos, sí.
 */
function ve_movimientos_producto(): bool
{
    $u = usuario();
    if (!$u) return false;
    if (roles_de($u) === ['paqueteria']) return false;
    foreach (roles_de($u) as $rol) if ($rol !== 'paqueteria' && in_array('ver', PERMISOS[$rol] ?? [], true)) return true;
    return puede('historial');
}

/** Id del administrador principal: el marcado en ajustes, o el admin activo más antiguo. */
function admin_principal_id(): int
{
    $id = (int)ajuste_app('admin_principal', 0);
    if ($id && valor("SELECT id FROM usuarios WHERE id = ? AND rol = 'admin' AND activo = 1", [$id])) return $id;
    return (int)valor("SELECT MIN(id) FROM usuarios WHERE rol = 'admin' AND activo = 1 AND usuario <> ?", [USUARIO_INTEGRACIONES]);
}

function es_admin_principal(?int $usuario_id = null): bool
{
    $usuario_id ??= (int)(usuario()['id'] ?? 0);
    return $usuario_id > 0 && $usuario_id === admin_principal_id();
}

/** Nombre del rol para mostrar: "Administrador principal" o el del rol. */
function nombre_rol(array $u): string
{
    if (($u['rol'] ?? '') === 'admin' && es_admin_principal((int)$u['id'])) return 'Administrador principal';
    return implode(' + ', array_map(fn($r) => NOMBRES_ROL[$r] ?? $r, roles_de($u)));
}

/** ¿Es Administrador o Admin CFO? (el usuario actual si no se pasa otro) */
function es_admin(?array $u = null): bool
{
    $u ??= usuario();
    return $u !== null && in_array($u['rol'] ?? '', ROLES_ADMIN, true);
}

/** ¿Tiene al menos uno de estos permisos? */
function puede_alguno(string ...$permisos): bool
{
    foreach ($permisos as $p) if (puede($p)) return true;
    return false;
}

// Las claves 'bodega' y 'paqueteria' se conservan (alertas, reglas y datos guardados las usan); solo cambia el nombre.
const NOMBRES_ROL = [
    'admin' => 'Administrador',
    'admin_cfo' => 'Admin CFO',
    'paqueteria' => 'Paquetero',
    'ventas' => 'Ventas',
    'compras' => 'Compras',
    'bajador' => 'Bajador de inventario',
    'bodega' => 'Inventarios',
    'full' => 'Full (Mercado Libre)',
];

// Tipos de movimiento que acepta registrar_movimiento() hoy.
const TIPOS_MOVIMIENTO = [
    'entrada' => 'Entrada',
    'salida' => 'Salida',
    'devolucion' => 'Devolución',
    'danado' => 'Dañado',
    'ajuste' => 'Ajuste',
    'envio_full' => 'Envío a Full',      // solo desde Envíos a Full (no hay permiso con ese nombre: api_mover lo rechaza)
    'retorno_full' => 'Retorno de Full', // solo desde Envíos a Full → Retorno
];

// Motivos de un dañado (5.6). "OTRO" pide escribir el detalle. En mayúsculas, como todo lo capturado.
const MOTIVOS_DANADO = ['GOLPEADO', 'INCOMPLETO', 'DEFECTO DE FÁBRICA', 'OTRO'];

// Etiquetas visibles de los movimientos: el único lugar donde se definen.
// Incluye los tipos que llegan en etapas siguientes (dañado, Full) para que las pantallas no cambien.
const ETIQUETAS_MOVIMIENTO = [
    'entrada' => 'Entrada',
    'salida' => 'Salida',
    'salida_venta' => 'Salida por venta',
    'devolucion' => 'Devolución',
    'danado' => 'Dañado',
    'ajuste' => 'Ajuste',
    'envio_full' => 'Envío a Full',
    'retorno_full' => 'Retorno de Full',
];

/** Etiqueta de un renglón de movimientos: una salida ligada a una venta es "Salida por venta". */
function etiqueta_movimiento(array $m): string
{
    $tipo = (string)($m['tipo'] ?? '');
    if ($tipo === 'salida' && !empty($m['venta_id'])) return ETIQUETAS_MOVIMIENTO['salida_venta'];
    return ETIQUETAS_MOVIMIENTO[$tipo] ?? $tipo;
}

function usuario(): ?array
{
    // api.php actúa en nombre de una llave: usuario "Integraciones" con los permisos de la llave.
    if (isset($GLOBALS['__usuario_api'])) return $GLOBALS['__usuario_api'];
    static $u = false;
    if ($u !== false) return $u;
    $id = $_SESSION['uid'] ?? null;
    $u = $id ? fila('SELECT id, nombre, usuario, email, rol, roles_extra FROM usuarios WHERE id = ? AND activo = 1', [$id]) : null;
    return $u;
}

function puede(string $permiso): bool
{
    $u = usuario();
    if (!$u) return false;
    if (isset($u['permisos'])) return in_array($permiso, $u['permisos'], true);   // llave de la API
    foreach (roles_de($u) as $r) if (in_array($permiso, PERMISOS[$r] ?? [], true)) return true;
    return false;
}

/** Como exigir(), pero basta con uno de los permisos. */
function exigir_alguno(string ...$permisos): void
{
    if (!usuario()) redirigir('?p=login');
    if (!puede_alguno(...$permisos)) exigir($permisos[0]);
}

function exigir(string $permiso): void
{
    if (!usuario()) {
        redirigir('?p=login');
    }
    if (!puede($permiso)) {
        http_response_code(403);
        vista('error', ['titulo' => 'Sin permiso', 'mensaje' => 'Tu rol no tiene acceso a esta sección.']);
        exit;
    }
}
