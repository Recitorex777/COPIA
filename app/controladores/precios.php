<?php
declare(strict_types=1);

/* ---------- Precios y envíos · ?p=precios ----------
   Tipo de cambio, calculadora de envíos y tarifas por paquetería y zona. Todo se captura a mano.
   Solo quien ve el dinero (permiso 'costos'). La cuenta del envío está en app/envios.php. */

function pagina_precios(string $metodo): void
{
    exigir('costos');
    if ($metodo === 'POST') {
        $accion = is_scalar($_POST['accion'] ?? null) ? (string)$_POST['accion'] : '';
        $en_transaccion = $accion !== 'tipo_cambio';   // cambiar_tipo_cambio() abre la suya
        try {
            if ($en_transaccion) db()->beginTransaction();
            accion_precios($accion, usuario());
            if ($en_transaccion) db()->commit();
        } catch (Throwable $ex) {
            if (db()->inTransaction()) db()->rollBack();
            olvidar_caches();
            if ($ex instanceof PDOException) error_log('precios: ' . $ex->getMessage());
            $msg = $ex instanceof PDOException ? 'No se pudo guardar. Revisa los datos e intenta otra vez.' : $ex->getMessage();
            if ($accion === 'tarifa') {
                $_SESSION['tarifa_form'] = ['ok' => false, 'mensaje' => $msg];   // junto al formulario y con lo que se había escrito
                foreach (['paqueteria', 'zona', 'hasta_kg', 'costo'] as $k) $_SESSION['tarifa_form'][$k] = is_scalar($_POST[$k] ?? '') ? mb_substr(mb_scrub((string)($_POST[$k] ?? '')), 0, 100) : '';
            } else flash($msg, 'error');
        }
        redirigir('?p=precios' . ($accion === 'tarifa' ? '#tarifas' : ''));
    }
    $tarifa_form = $_SESSION['tarifa_form'] ?? null;
    unset($_SESSION['tarifa_form']);
    // Calculadora: va por GET, no guarda nada
    $calculo = $error_calculo = null;
    if (isset($_GET['peso_kg'])) {
        try {
            $calculo = peso_envio(leer_paquete($_GET));
            if (!$calculo) throw new RuntimeException('Escribe el peso y las tres medidas.');
        } catch (RuntimeException $ex) {
            $error_calculo = $ex->getMessage();
        }
    }
    vista('precios', ['titulo' => 'Precios y envíos', 'tarifas' => tarifas_envio(), 'tarifa_form' => $tarifa_form, 'calculo' => $calculo, 'error_calculo' => $error_calculo,
        'sin_precio' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND precio IS NULL AND precio_usd IS NULL'),
        'sin_medidas' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND (peso_kg IS NULL OR largo_cm IS NULL)'),
        'en_dolares' => (int)valor('SELECT COUNT(*) FROM productos WHERE activo = 1 AND precio_usd IS NOT NULL'),
        'paqueterias' => array_unique(array_merge(array_column(tarifas_envio(), 'paqueteria'), array_column(filas('SELECT nombre FROM paqueterias WHERE activo = 1 ORDER BY nombre'), 'nombre'))),
        'cambios' => filas("SELECT detalle, creado FROM bitacora WHERE tipo = 'precios' AND entidad = 'tipo_cambio' ORDER BY id DESC LIMIT 5")]);
}

/** Las acciones de la pantalla. Lanza un error que se puede mostrar si algo no cuadra. */
function accion_precios(string $accion, array $u): void
{
    switch ($accion) {
        case 'tipo_cambio':
            $v = leer_decimal($_POST['tipo_cambio'] ?? '', 'Tipo de cambio', 1000, 4);
            if ($v === null || (float)$v < 1) throw new RuntimeException('Escribe cuántos pesos cuesta un dólar, por ejemplo 18.50.');
            $n = cambiar_tipo_cambio($v, $u);
            flash('Tipo de cambio guardado: 1 dólar = ' . sin_ceros($v) . ' pesos.' . ($n ? ' Se actualizaron los pesos de ' . number_format($n) . ($n === 1 ? ' producto' : ' productos') . ' con precio en dólares.' : ''));
            return;
        case 'divisor':
            $v = entero($_POST['divisor'] ?? 0);
            if ($v < 1000 || $v > 10000) throw new RuntimeException('El divisor debe estar entre 1,000 y 10,000. Lo más común es 5,000.');
            $antes = divisor_volumetrico();
            guardar_ajuste('divisor_volumetrico', (string)$v);
            bitacora('precios', $u['nombre'] . ' cambió el divisor del peso volumétrico ' . antes_despues($antes, $v), 'envio');
            flash('Divisor guardado.');
            return;
        case 'descuento':
            $t = is_scalar($_POST['descuento'] ?? null) ? str_replace(',', '.', trim((string)$_POST['descuento'], " \t%")) : '';
            if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/D', $t) || (float)$t > 90) throw new RuntimeException('El descuento debe ser un número entre 0 y 90.');
            $v = number_format((float)$t, 2, '.', '');
            $antes = number_format(descuento_envio(), 2, '.', '');
            guardar_ajuste('descuento_envio', $v);
            bitacora('precios', $u['nombre'] . ' cambió el descuento sobre el envío al público ' . antes_despues(sin_ceros($antes) . '%', sin_ceros($v) . '%'), 'envio');
            flash('Descuento guardado: ' . sin_ceros($v) . '% menos que al público.');
            return;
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
            bitacora('precios', $u['nombre'] . ($habia === null ? " agregó la tarifa $nombre: " . dinero($precio) : " cambió la tarifa $nombre " . antes_despues($habia, $precio)), 'envio');
            // La paquetería y la zona se quedan puestas para capturar el siguiente peso
            $_SESSION['tarifa_form'] = ['ok' => true, 'paqueteria' => $paq, 'zona' => $zona,
                'mensaje' => ($habia === null ? 'Tarifa agregada: ' : 'Tarifa actualizada, ya había una: ') . "$nombre, " . dinero($precio) . ' al público.' . fijar_zona_habitual($en_uso)];
            return;
        case 'zona_habitual':
            $v = $_POST['zona'] ?? null;
            if (!in_array($v, destinos_envio(), true)) throw new RuntimeException('Esa zona ya no tiene tarifas. Elige otra.');
            $antes = zona_habitual();
            guardar_ajuste('zona_envio', $v);
            bitacora('precios', $u['nombre'] . ' cambió la zona habitual de envío ' . antes_despues(nombre_destino($antes), nombre_destino($v)), 'envio');
            flash('Zona habitual guardada: ' . nombre_destino($v) . '.');
            return;
        case 'quitar_tarifa':
            $t = fila('SELECT * FROM tarifas_envio WHERE id = ? FOR UPDATE', [entero($_POST['id'] ?? 0)]);
            if (!$t) throw new RuntimeException('Esa tarifa ya no existe.');
            $en_uso = zona_habitual();
            q('DELETE FROM tarifas_envio WHERE id = ?', [$t['id']]);
            bitacora('precios', $u['nombre'] . ' quitó la tarifa ' . nombre_tarifa($t['paqueteria'], $t['zona']) . ' hasta ' . sin_ceros($t['hasta_kg']) . ' kg (' . dinero($t['precio']) . ')', 'envio');
            flash('Tarifa quitada.' . fijar_zona_habitual($en_uso));
            return;
        default:
            throw new RuntimeException('Acción no válida.');
    }
}

/** GET ?p=api_envio&peso_kg=&largo_cm=… · el costo del envío mientras se escriben el peso y las medidas. */
function pagina_api_envio(string $metodo): void
{
    exigir('ver');
    $datos = [];
    foreach (CAMPOS_PAQUETE as $k) $datos[$k] = is_scalar($_GET[$k] ?? null) ? trim((string)$_GET[$k]) : '';
    header('Cache-Control: no-store');
    try {
        // Primero cada campo por separado: un dato mal escrito se avisa aunque falten los demás.
        foreach ($datos as $k => $v) {
            if (preg_match('/^0*[.,]?0*$/D', $v)) $datos[$k] = '';   // va empezando a escribir "0.5"
            else leer_decimal($v, MEDIDAS[$k] ?? 'Peso', 1000, $k === 'peso_kg' ? 3 : 1);
        }
        if (in_array('', $datos, true)) json_respuesta(['html' => '<p class="ayuda">' . FALTA_PAQUETE . '</p>']);
        $w = peso_envio(leer_paquete($datos));
        // La página pudo quedarse abierta con una zona que alguien ya quitó: mejor avisar que dar el precio de otra.
        if (puede('costos') && isset($_GET['zona_envio']) && zona_elegida() !== $_GET['zona_envio']) throw new RuntimeException('Esa zona ya no tiene tarifas. Recarga la página para elegir otra.');
    } catch (RuntimeException $ex) {
        json_respuesta(['html' => '<p class="ayuda ayuda-error">' . e($ex->getMessage()) . '</p>']);
    }
    ob_start();
    parcial('costos_envio', ['w' => $w]);
    json_respuesta(['html' => (string)ob_get_clean()]);
}
