<?php
declare(strict_types=1);

/* ---------- Auditoría · ?p=auditoria (solo el administrador principal) ----------
   Todo lo que hace cada persona en una sola línea de tiempo, para que el dueño revise a los Admin CFO
   y a cualquier otro usuario:
     - movimientos de inventario (con existencia antes y después, motivo, venta),
     - acciones de la bitácora (ventas, cancelaciones, pagos, cambios de productos, precios, cuentas, accesos…),
     - verificaciones con el escáner (correcto, no coincide, no registrado).
   Es solo lectura: nadie puede editar ni borrar ese historial. Por omisión no muestra lo del propio principal. */

const CLASES_AUDITORIA = [
    'movimiento' => 'Movimiento de inventario',
    'accion' => 'Acción',
    'verificacion' => 'Verificación',
];

/**
 * SQL de la línea de tiempo con los filtros de la pantalla: [sql sin ORDER BY, parámetros, desde, hasta].
 * Las fechas se aplican dentro de cada parte para usar sus índices por fecha.
 */
function consulta_auditoria(): array
{
    $desde = fecha_get('desde', date('Y-m-d', strtotime('-6 days')));
    $hasta = fecha_get('hasta', date('Y-m-d'));
    if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
    $rango = [$desde . ' 00:00:00', $hasta . ' 23:59:59'];
    $clase = is_string($_GET['clase'] ?? null) && isset(CLASES_AUDITORIA[$_GET['clase']]) ? $_GET['clase'] : '';

    $partes = [];
    $par = [];
    if ($clase === '' || $clase === 'movimiento') {
        $partes[] = "SELECT 'movimiento' clase, m.id, m.creado fecha, m.usuario_id, m.tipo subtipo, '' detalle,
                            p.nombre producto, m.producto_id, m.cantidad, m.stock_antes, m.stock_despues,
                            COALESCE(NULLIF(m.motivo, ''), NULLIF(m.nota, ''), m.referencia) motivo, v.folio, m.venta_id, NULL entidad
                       FROM movimientos m JOIN productos p ON p.id = m.producto_id LEFT JOIN ventas v ON v.id = m.venta_id
                      WHERE m.creado BETWEEN ? AND ?";
        array_push($par, ...$rango);
    }
    if ($clase === '' || $clase === 'accion') {
        $partes[] = "SELECT 'accion', b.id, b.creado, b.usuario_id, b.tipo, b.detalle,
                            NULL, b.entidad_id, NULL, NULL, NULL, NULL, NULL, NULL, b.entidad
                       FROM bitacora b WHERE b.creado BETWEEN ? AND ?";
        array_push($par, ...$rango);
    }
    if ($clase === '' || $clase === 'verificacion') {
        $partes[] = "SELECT 'verificacion', c.id, c.creado, c.usuario_id, c.resultado, c.codigo,
                            p.nombre, c.producto_id, NULL, NULL, NULL, c.referencia, v.folio, c.venta_id, NULL
                       FROM chequeos c LEFT JOIN productos p ON p.id = c.producto_id LEFT JOIN ventas v ON v.id = c.venta_id
                      WHERE c.creado BETWEEN ? AND ?";
        array_push($par, ...$rango);
    }

    $w = ['t.usuario_id IS NOT NULL'];
    $usuario = entero($_GET['usuario'] ?? 0);
    if ($usuario > 0) { $w[] = 't.usuario_id = ?'; $par[] = $usuario; }
    elseif (($_GET['mias'] ?? '') !== '1') { $w[] = 't.usuario_id <> ?'; $par[] = admin_principal_id(); }
    $rol = is_string($_GET['rol'] ?? null) ? $_GET['rol'] : '';
    if (isset(NOMBRES_ROL[$rol])) { $w[] = '(u.rol = ? OR FIND_IN_SET(?, u.roles_extra))'; array_push($par, $rol, $rol); }
    $q = is_scalar($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';
    if ($q !== '') {
        $like = patron_like($q);
        $w[] = '(t.detalle LIKE ? OR t.producto LIKE ? OR t.motivo LIKE ? OR t.folio LIKE ?)';
        array_push($par, $like, $like, $like, $like);
    }
    $sql = 'SELECT t.*, u.nombre usuario, u.rol FROM (' . implode(' UNION ALL ', $partes) . ') t
              LEFT JOIN usuarios u ON u.id = t.usuario_id WHERE ' . implode(' AND ', $w);
    return [$sql, $par, $desde, $hasta];
}

/** Texto de un renglón de la línea de tiempo (pantalla y CSV). */
function texto_auditoria(array $r): string
{
    if ($r['clase'] === 'movimiento') {
        $c = (int)$r['cantidad'];
        return etiqueta_movimiento(['tipo' => $r['subtipo'], 'venta_id' => $r['venta_id']]) . ' de ' . ($c > 0 ? '+' : '') . $c
            . ' · ' . $r['producto'] . ' · existencia ' . (int)$r['stock_antes'] . ' → ' . (int)$r['stock_despues'];
    }
    if ($r['clase'] === 'verificacion') {
        $res = ['ok' => 'Correcto', 'no_coincide' => 'No coincide', 'no_encontrado' => 'Código no registrado'][$r['subtipo']] ?? $r['subtipo'];
        return "Verificó {$r['detalle']}: $res" . ($r['producto'] ? ' · ' . $r['producto'] : '');
    }
    return (string)$r['detalle'];
}

function pagina_auditoria(string $metodo): void
{
    if (!usuario()) redirigir('?p=login');
    if (!es_admin_principal()) {
        http_response_code(403);
        vista('error', ['titulo' => 'Sin permiso', 'mensaje' => 'La auditoría solo la ve el administrador principal.']);
        return;
    }
    [$sql, $par, $desde, $hasta] = consulta_auditoria();

    if (($_GET['csv'] ?? '') === 'bitacora') {
        // La bitácora completa con su hash: con el CSV se puede comprobar después que nadie la cambió.
        $cadena = verificar_cadena_bitacora();
        $out = csv_descarga('bitacora-' . date('Y-m-d') . '.csv', ['Id', 'Fecha', 'Usuario', 'Tipo', 'Entidad', 'Id entidad', 'IP', 'Detalle', 'Hash']);
        $desde_id = 0;
        do {
            $filas = filas('SELECT b.*, u.nombre usuario FROM bitacora b LEFT JOIN usuarios u ON u.id = b.usuario_id WHERE b.id > ? ORDER BY b.id LIMIT 5000', [$desde_id]);
            foreach ($filas as $r) {
                $desde_id = (int)$r['id'];
                fputcsv($out, array_map('celda_csv', [$r['id'], $r['creado'], (string)$r['usuario'], TIPOS_BITACORA[$r['tipo']] ?? $r['tipo'], (string)$r['entidad'],
                    (string)$r['entidad_id'], (string)$r['ip'], $r['detalle'], (string)($r['hash'] ?? '')]));
            }
        } while (count($filas) === 5000);
        fputcsv($out, ['', '', '', '', '', '', '', $cadena['roto_en'] ? 'CADENA ROTA desde el renglón ' . $cadena['roto_en'] : 'Cadena íntegra: ' . $cadena['sellados'] . ' renglones sellados, ' . $cadena['sin_sellar'] . ' por sellar', '']);
        exit;
    }
    if (($_GET['csv'] ?? '') === '1') {
        $out = csv_descarga('auditoria-' . $desde . '-a-' . $hasta . '.csv',
            ['Fecha', 'Usuario', 'Rol', 'Clase', 'Tipo', 'Detalle', 'Producto', 'Cantidad', 'Existencia antes', 'Existencia después', 'Motivo', 'Venta']);
        $st = q($sql . ' ORDER BY t.fecha DESC, t.id DESC', $par);
        while ($r = $st->fetch()) {
            fputcsv($out, array_map('celda_csv', [$r['fecha'], $r['usuario'], NOMBRES_ROL[$r['rol']] ?? $r['rol'], CLASES_AUDITORIA[$r['clase']],
                $r['clase'] === 'accion' ? (TIPOS_BITACORA[$r['subtipo']] ?? $r['subtipo']) : $r['subtipo'], texto_auditoria($r), $r['producto'],
                $r['cantidad'], $r['stock_antes'], $r['stock_despues'], $r['motivo'], $r['folio']]));
        }
        exit;
    }

    $pg = paginar('SELECT COUNT(*) FROM (' . $sql . ') x', $sql . ' ORDER BY t.fecha DESC, t.id DESC', $par, 50);
    // Resumen por persona en el periodo (con los mismos filtros): cuántos registros de cada clase.
    $resumen = filas('SELECT x.usuario_id, x.usuario, x.rol, SUM(x.clase = \'movimiento\') movimientos, SUM(x.clase = \'accion\') acciones,
                             SUM(x.clase = \'verificacion\') verificaciones, MAX(x.fecha) ultimo
                        FROM (' . $sql . ') x GROUP BY x.usuario_id, x.usuario, x.rol ORDER BY ultimo DESC', $par);
    vista('auditoria', [
        'titulo' => 'Auditoría',
        'pg' => $pg,
        'resumen' => $resumen,
        'desde' => $desde,
        'hasta' => $hasta,
        'usuarios' => filas('SELECT id, nombre, rol FROM usuarios WHERE usuario <> ? ORDER BY nombre', [USUARIO_INTEGRACIONES]),
    ]);
}
