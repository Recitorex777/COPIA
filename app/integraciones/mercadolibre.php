<?php
declare(strict_types=1);

/* ---------- Mercado Libre: conexión de las cuentas (7.3) e importación de publicaciones (7.4) ----------
   - Una sola app de ML conecta todas las cuentas. Su Client ID y su clave secreta se escriben una vez en
     Integraciones → Datos de la app (la clave queda cifrada) o van en config.php (ml_client_id / ml_client_secret).
   - ml_token() es la ÚNICA función que lee tokens. Renueva con candado por cuenta, porque el refresh
     token es de un solo uso: si dos procesos renuevan a la vez, uno lo gasta y la cuenta se desconecta.
   - ml_api() es el ÚNICO cliente HTTP de ML: 401 → renueva una vez; 429/5xx → espera creciente
     (respeta Retry-After) hasta 5 intentos; límite de llamadas por segundo; todo al log sin el token. */

const ML_API = 'https://api.mercadolibre.com';
const ML_AUTORIZACION = 'https://auth.mercadolibre.com.mx/authorization';
const ML_RENOVAR_ANTES_MIN = 60;   // el cron renueva lo que vence en menos de 60 min (el token dura 6 h)
const ML_INTENTOS = 5;

/** Client ID de la app de ML: el guardado en Integraciones o, si no hay, el de config.php. '' si falta. */
function ml_client_id(): string
{
    $id = trim((string)ajuste_app('ml_client_id', ''));
    if ($id !== '') return $id;
    $id = trim((string)config('ml_client_id', ''));
    return str_starts_with($id, 'CAMBIAR') ? '' : $id;
}

/** ¿Los datos de la app vienen de la pantalla, de config.php o faltan? */
function ml_origen_credenciales(): string
{
    if (trim((string)ajuste_app('ml_client_id', '')) !== '') return ajuste_app('ml_client_secret_cifrado', '') !== '' ? 'pantalla' : '';
    $secreto = trim((string)config('ml_client_secret', ''));
    return ml_client_id() !== '' && $secreto !== '' && !str_starts_with($secreto, 'CAMBIAR') ? 'config' : '';
}

function ml_redirect_uri(): string
{
    $r = trim((string)config('ml_redirect_uri', ''));
    return $r !== '' ? $r : rtrim((string)config('url', ''), '/') . '/integraciones/ml_callback.php';
}

/** client_id, client_secret y redirect_uri, o excepción clara si faltan. */
function ml_config(): array
{
    $origen = ml_origen_credenciales();
    if ($origen === '') throw new RuntimeException('Faltan el Client ID y la clave secreta de la app de Mercado Libre. Escríbelos en Integraciones → Datos de la app.');
    $secreto = $origen === 'pantalla' ? descifrar((string)ajuste_app('ml_client_secret_cifrado', '')) : trim((string)config('ml_client_secret', ''));
    return ['id' => ml_client_id(), 'secreto' => $secreto, 'redirect' => ml_redirect_uri()];
}

/**
 * Guarda los datos de la app de ML. La clave se guarda cifrada y nunca se vuelve a mostrar; vacía = se deja la que estaba.
 * Con otro Client ID los permisos de las cuentas ya conectadas dejan de servir: quedan en "Reautorizar", sin mandar stock.
 */
function ml_guardar_credenciales(string $id, string $secreto, array $u): string
{
    if ($p = problemas_integraciones()) throw new RuntimeException('No se puede guardar todavía: ' . implode(' ', $p));
    $id = trim($id);
    $secreto = trim($secreto);
    if (!preg_match('/^\d{6,25}$/D', $id)) throw new RuntimeException('El Client ID son solo números. Cópialo de tu app en developers.mercadolibre.com.mx → Mis aplicaciones.');
    $antes = ml_client_id();
    $cambia = $antes !== $id;
    if ($secreto === '' && ($cambia || ml_origen_credenciales() === '')) throw new RuntimeException('Escribe también la clave secreta (Client Secret) de esa app.');
    if ($secreto === '' && ml_origen_credenciales() === 'pantalla') return '';   // nada cambió
    if ($secreto === '') $secreto = trim((string)config('ml_client_secret', ''));   // la de config.php pasa a quedar guardada aquí
    elseif (!preg_match('/^[\x21-\x7E]{16,100}$/D', $secreto)) throw new RuntimeException('La clave secreta no parece completa: cópiala de nuevo, sin espacios.');
    exigir_reautenticacion($u, 'cambiar los datos de la app de Mercado Libre');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        guardar_ajuste('ml_client_id', $id);
        guardar_ajuste('ml_client_secret_cifrado', cifrar($secreto));
        $n = 0;
        if ($cambia && $antes !== '') {
            $n = q("UPDATE cuentas_ml SET estado_conexion = 'reautorizar', sincronizar_stock = 0, ultimo_error = 'Cambió la app de Mercado Libre: hay que volver a conectar esta cuenta.'
                     WHERE estado_conexion IN ('conectada','pausada')")->rowCount();
        }
        bitacora('integracion', $u['nombre'] . ' guardó los datos de la app de Mercado Libre (Client ID ' . $id . ')' . ($n ? "; $n " . ($n === 1 ? 'cuenta quedó' : 'cuentas quedaron') . ' por reconectar' : ''), 'cuenta_ml');
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        olvidar_caches();
        throw $ex;
    }
    avisar_alto_impacto($u, 'cambió los datos de la app de Mercado Libre.');
    return $n ? "$n " . ($n === 1 ? 'cuenta se conectó' : 'cuentas se conectaron') . ' con la app anterior: dale Reconectar.' : '';
}

/** Mercado Libre solo regresa a una dirección pública con https. Mensaje si la de esta instalación no lo es; '' si está bien. */
function ml_problema_direccion(): string
{
    if (str_starts_with(strtolower(ml_redirect_uri()), 'https://')) return '';
    return 'Esta instalación abre en ' . (rtrim((string)config('url', ''), '/') ?: 'una dirección local') . '. Mercado Libre solo deja conectar cuentas desde una dirección pública con https.';
}

/* ---------- Conectar (authorization code) ---------- */

/** Base64url sin relleno (RFC 4648 §5), como lo pide PKCE (RFC 7636). */
function ml_base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * URL de autorización con un state aleatorio guardado en la sesión (contra CSRF). Vale 15 minutos.
 * PKCE (S256): la app de ML lo exige. El code_verifier se queda en la sesión junto al state (nunca viaja
 * por la URL ni se registra); a ML solo va su huella: code_challenge = base64url(sha256(verifier)).
 * $cuenta_id = 0: perfil nuevo ("Agregar perfil"). La cuenta se crea al regresar, con $alias o su nombre en ML.
 */
function ml_url_autorizacion(int $cuenta_id, string $alias = ''): string
{
    $cfg = ml_config();
    $state = bin2hex(random_bytes(24));
    $verificador = ml_base64url(random_bytes(48));   // 64 caracteres (PKCE pide de 43 a 128)
    $_SESSION['ml_oauth'] = array_slice(array_filter($_SESSION['ml_oauth'] ?? [], fn($s) => $s['t'] > time() - 900), -5, null, true);
    $_SESSION['ml_oauth'][$state] = ['cuenta' => $cuenta_id, 't' => time(), 'verificador' => $verificador, 'alias' => $alias];
    return ML_AUTORIZACION . '?' . http_build_query([
        'response_type' => 'code', 'client_id' => $cfg['id'], 'redirect_uri' => $cfg['redirect'], 'state' => $state,
        'code_challenge' => ml_base64url(hash('sha256', $verificador, true)), 'code_challenge_method' => 'S256',
    ]);
}

/**
 * Callback: valida el state, cambia el code por tokens, consulta /users/me, revisa que ese usuario de ML
 * no esté ligado a OTRA cuenta, guarda los tokens cifrados y marca la cuenta conectada.
 * Regresa la fila de la cuenta actualizada.
 */
function ml_completar_conexion(string $state, string $code, array $usuario): array
{
    $s = $_SESSION['ml_oauth'][$state] ?? null;
    unset($_SESSION['ml_oauth'][$state]);   // el state y su verifier se usan una sola vez
    if (!$s || $s['t'] < time() - 900) throw new RuntimeException('La autorización expiró o no la inició esta sesión. Vuelve a dar clic en Conectar.');
    if (empty($s['verificador'])) throw new RuntimeException('La conexión expiró o se abrió en otra ventana. Vuelve a dar clic en Conectar.');
    if ($code === '') throw new RuntimeException('Mercado Libre no regresó el código de autorización.');
    $nueva = (int)$s['cuenta'] === 0;   // "Agregar perfil": todavía no existe la cuenta
    $cuenta = $nueva ? ['id' => 0, 'alias' => '', 'ml_user_id' => null] : fila('SELECT * FROM cuentas_ml WHERE id = ?', [(int)$s['cuenta']]);
    if (!$cuenta) throw new RuntimeException('Esa cuenta ya no existe.');
    $cfg = ml_config();

    $tok = ml_pedir_token(['grant_type' => 'authorization_code', 'client_id' => $cfg['id'], 'client_secret' => $cfg['secreto'],
                           'code' => $code, 'redirect_uri' => $cfg['redirect'], 'code_verifier' => $s['verificador']], (int)$cuenta['id']);
    if (empty($tok['refresh_token'])) throw new RuntimeException('Mercado Libre no entregó refresh token: activa "offline_access" en los permisos de la app.');

    $r = ml_llamar((int)$cuenta['id'], 'GET', '/users/me', null, (string)$tok['access_token']);
    if ($r['http'] !== 200 || empty($r['datos']['id'])) throw new RuntimeException('No se pudo leer el usuario de Mercado Libre (HTTP ' . $r['http'] . ').');
    $yo = $r['datos'];
    if ($nueva) $cuenta = ml_cuenta_para_perfil($yo, (string)($s['alias'] ?? ''), $usuario);
    $otra = fila('SELECT id, alias FROM cuentas_ml WHERE ml_user_id = ? AND id <> ?', [(string)$yo['id'], (int)$cuenta['id']]);
    if ($otra) throw new RuntimeException('Ese usuario de Mercado Libre (' . ($yo['nickname'] ?? $yo['id']) . ') ya está conectado como "' . $otra['alias'] . '". Cierra sesión en ML y entra con la cuenta correcta.');
    if ($cuenta['ml_user_id'] && (string)$cuenta['ml_user_id'] !== (string)$yo['id']) {
        throw new RuntimeException('Esta cuenta estaba conectada a otro usuario de ML. Para cambiarlo, da de alta otra cuenta en Listas.');
    }

    // Tokens nuevos en UNA sola sentencia: nunca queda uno sin el otro.
    q("UPDATE cuentas_ml SET ml_user_id = ?, nickname = ?, site_id = ?, access_token_cifrado = ?, refresh_token_cifrado = ?,
                             token_expira = NOW() + INTERVAL ? SECOND, estado_conexion = 'conectada', ultimo_error = NULL WHERE id = ?",
        [(string)$yo['id'], mb_substr((string)($yo['nickname'] ?? ''), 0, 80), mb_substr((string)($yo['site_id'] ?? 'MLM'), 0, 3),
         cifrar((string)$tok['access_token']), cifrar((string)$tok['refresh_token']), max(60, (int)($tok['expires_in'] ?? 21600) - 60), (int)$cuenta['id']]);
    ml_guardar_tags((int)$cuenta['id'], $yo);
    bitacora('integracion', $usuario['nombre'] . ' conectó la cuenta de ML ' . $cuenta['alias'] . ' (' . ($yo['nickname'] ?? $yo['id']) . ')', 'cuenta_ml', (int)$cuenta['id']);
    return fila('SELECT * FROM cuentas_ml WHERE id = ?', [(int)$cuenta['id']]);
}

/**
 * La cuenta donde se guarda un perfil nuevo. Si ese usuario de ML ya estaba, se usa la suya: Mercado Libre anula
 * los permisos anteriores al dar otros, así que descartar los nuevos la desconectaría.
 */
function ml_cuenta_para_perfil(array $yo, string $alias, array $usuario): array
{
    $ya = fila('SELECT * FROM cuentas_ml WHERE ml_user_id = ?', [(string)$yo['id']]);
    if ($ya) {
        // Estaba desactivada: vuelve como una nueva, sin mandar stock ni registrar ventas hasta que se encienda a propósito.
        if (!$ya['activo']) q("UPDATE cuentas_ml SET activo = 1, sincronizar_stock = 0, modo_ventas = 'sombra' WHERE id = ?", [(int)$ya['id']]);
        avisar_alto_impacto($usuario, 'volvió a conectar la cuenta de ML ' . $ya['alias'] . '.');
        return ['activo' => 1] + $ya;
    }
    $base = mayus(mb_substr($alias !== '' ? $alias : (string)($yo['nickname'] ?? ('ML ' . $yo['id'])), 0, 70));
    // Una cuenta dada de alta en Listas con ese nombre y sin conectar es esta misma.
    $libre = fila("SELECT * FROM cuentas_ml WHERE alias = ? AND ml_user_id IS NULL AND estado_conexion = 'sin_conectar'", [$base]);
    if ($libre) {
        q("UPDATE cuentas_ml SET activo = 1, sincronizar_stock = 0, modo_ventas = 'sombra' WHERE id = ?", [(int)$libre['id']]);
        return ['activo' => 1] + $libre;
    }
    $a = $base;
    for ($i = 2; valor('SELECT 1 FROM cuentas_ml WHERE alias = ?', [$a]); $i++) $a = "$base $i";
    q('INSERT INTO cuentas_ml (alias) VALUES (?)', [$a]);
    return fila('SELECT * FROM cuentas_ml WHERE id = ?', [(int)db()->lastInsertId()]);
}

/* ---------- Modo de stock de la cuenta (009) ----------
   Mercado Libre marca cada cuenta con etiquetas (GET /users/me → tags):
     user_product_seller           → la cuenta usa User Products: varias publicaciones del mismo UP comparten
                                     stock (ML copia available_quantity a todas). Se manda por PUT /items a una.
     multiwarehouse / warehouse_management → varios depósitos (multiorigen): el stock va al depósito de la
                                     bodega con PUT /user-products/{UP}/stock/type/seller_warehouse.
     ninguna                       → PUT /items de siempre.
   selling_address solo se edita en Argentina y Chile; en México no se usa.
   CONFIRMAR con una cuenta real antes de encender la sincronización: el modo se puede corregir en la ficha. */

const MODOS_STOCK_ML = [
    'items' => 'Por publicación (normal)',
    'user_products' => 'User Products (las publicaciones del mismo producto comparten stock)',
    'multiorigen' => 'Multiorigen (stock por depósitos)',
];
const ML_TAGS_MULTIORIGEN = ['multiwarehouse', 'warehouse_management'];
const ML_TAG_USER_PRODUCTS = 'user_product_seller';

function ml_modo_stock_de(array $usuario_ml): string
{
    $tags = array_map('strval', (array)($usuario_ml['tags'] ?? []));
    if (array_intersect(ML_TAGS_MULTIORIGEN, $tags)) return 'multiorigen';
    if (in_array(ML_TAG_USER_PRODUCTS, $tags, true)) return 'user_products';
    return 'items';
}

/** Guarda las etiquetas de ML de la cuenta y el modo que corresponde. Regresa el modo. */
function ml_guardar_tags(int $cuenta_id, array $usuario_ml): string
{
    $modo = ml_modo_stock_de($usuario_ml);
    $tags = implode(',', array_map('strval', (array)($usuario_ml['tags'] ?? [])));
    q('UPDATE cuentas_ml SET modo_stock = ?, tags_ml = ? WHERE id = ?', [$modo, mb_substr($tags, 0, 500), $cuenta_id]);
    return $modo;
}

/** Vuelve a leer las etiquetas de la cuenta en ML (botón "Volver a detectar"). Regresa el modo. */
function ml_detectar_modo(int $cuenta_id): string
{
    return ml_guardar_tags($cuenta_id, ml_api_ok($cuenta_id, 'GET', '/users/me'));
}

/**
 * Depósitos de la cuenta (multiorigen): [['store_id', 'network_node_id', 'nombre'], …].
 * GET /users/{id}/stores/search?tags=stock_location. CONFIRMAR la forma con una cuenta real.
 */
function ml_depositos(int $cuenta_id): array
{
    $uid = valor('SELECT ml_user_id FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    if (!$uid) return [];
    $r = ml_api_ok($cuenta_id, 'GET', '/users/' . rawurlencode((string)$uid) . '/stores/search?' . http_build_query(['tags' => 'stock_location']));
    $out = [];
    foreach ((array)($r['results'] ?? $r) as $d) {
        if (!is_array($d) || empty($d['id'])) continue;
        $dir = $d['location']['address_line'] ?? ($d['location']['address'] ?? '');
        $out[] = ['store_id' => (string)$d['id'], 'network_node_id' => (string)($d['network_node_id'] ?? ''),
                  'nombre' => mb_substr(trim((string)($d['description'] ?? ('Depósito ' . $d['id'])) . (is_string($dir) && $dir !== '' ? " · $dir" : '')), 0, 120)];
    }
    return $out;
}

/** POST /oauth/token. Regresa el JSON; lanza excepción con el código de ML si falla. */
function ml_pedir_token(array $form, int $cuenta_id): array
{
    $GLOBALS['__ml_ultimo_error_token'] = '';
    $ini = microtime(true);
    $r = http_externo('POST', ML_API . '/oauth/token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
    $datos = json_decode((string)$r['cuerpo'], true) ?: [];
    $err = $r['error'] ?? ($r['http'] !== 200 ? (string)($datos['error'] ?? 'HTTP ' . $r['http']) : null);
    log_llamada('ml', $cuenta_id, null, 'POST', '/oauth/token (' . $form['grant_type'] . ')', $r['http'] ?: null, (int)round((microtime(true) - $ini) * 1000), $err);
    if ($r['http'] !== 200 || empty($datos['access_token'])) {
        $e = new RuntimeException('Mercado Libre rechazó el token: ' . ($datos['error'] ?? $r['error'] ?? 'HTTP ' . $r['http']));
        $GLOBALS['__ml_ultimo_error_token'] = (string)($datos['error'] ?? '');
        throw $e;
    }
    return $datos;
}

/* ---------- Tokens ---------- */

/** Token válido de la cuenta. Renueva si vence en menos de 5 minutos (o si $forzar). ÚNICA lectura de tokens. */
function ml_token(int $cuenta_id, bool $forzar = false): string
{
    $c = fila('SELECT estado_conexion, access_token_cifrado, token_expira FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    if (!$c || !$c['access_token_cifrado']) throw new RuntimeException('La cuenta no está conectada con Mercado Libre.');
    if ($c['estado_conexion'] === 'reautorizar') throw new RuntimeException('La cuenta necesita volver a autorizarse en Integraciones.');
    if (!$forzar && $c['token_expira'] && strtotime($c['token_expira']) > time() + 300) return descifrar($c['access_token_cifrado']);
    return ml_renovar_token($cuenta_id, $forzar);
}

/**
 * Renueva con candado por cuenta (GET_LOCK). Dentro del candado se vuelve a leer la fila: si otro proceso
 * ya renovó, se usa ese token y NO se gasta el refresh token. invalid_grant → 'reautorizar' + aviso al admin.
 */
function ml_renovar_token(int $cuenta_id, bool $forzar = false): string
{
    $candado = "ml_token_$cuenta_id";
    if ((int)valor('SELECT GET_LOCK(?, 20)', [$candado]) !== 1) throw new RuntimeException('Otro proceso está renovando el token de esta cuenta.');
    try {
        $c = fila('SELECT * FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
        if (!$c || !$c['refresh_token_cifrado']) throw new RuntimeException('La cuenta no está conectada con Mercado Libre.');
        if ($c['estado_conexion'] === 'reautorizar') throw new RuntimeException('La cuenta necesita volver a autorizarse en Integraciones.');
        // Otro proceso la renovó mientras esperábamos el candado.
        $vence = $c['token_expira'] ? strtotime($c['token_expira']) : 0;
        if ($vence > time() + ($forzar ? 5 * 3600 : ML_RENOVAR_ANTES_MIN * 60)) return descifrar($c['access_token_cifrado']);

        $cfg = ml_config();
        try {
            $tok = ml_pedir_token(['grant_type' => 'refresh_token', 'client_id' => $cfg['id'], 'client_secret' => $cfg['secreto'],
                                   'refresh_token' => descifrar($c['refresh_token_cifrado'])], $cuenta_id);
        } catch (RuntimeException $ex) {
            if (($GLOBALS['__ml_ultimo_error_token'] ?? '') === 'invalid_grant') {
                q("UPDATE cuentas_ml SET estado_conexion = 'reautorizar', sincronizar_stock = 0, ultimo_error = ? WHERE id = ?",
                    ['Mercado Libre retiró la autorización (invalid_grant). Hay que volver a conectar la cuenta.', $cuenta_id]);
                bitacora('integracion', 'La cuenta de ML ' . $c['alias'] . ' perdió la autorización: hay que reconectarla', 'cuenta_ml', $cuenta_id);
                avisar_admins('reconectar la cuenta de ML ' . $c['alias'],
                    'Mercado Libre retiró la autorización de la cuenta "' . $c['alias'] . '". Sus ventas no entran ni se manda su stock hasta reconectarla.'
                    . "\nEntra a Integraciones y da clic en Reconectar. Las demás cuentas siguen funcionando.");
            } else {
                q('UPDATE cuentas_ml SET ultimo_error = ? WHERE id = ?', [mb_substr($ex->getMessage(), 0, 500), $cuenta_id]);
            }
            throw $ex;
        }
        // Los dos tokens en la misma sentencia (atómica).
        q('UPDATE cuentas_ml SET access_token_cifrado = ?, refresh_token_cifrado = ?, token_expira = NOW() + INTERVAL ? SECOND, ultimo_error = NULL WHERE id = ?',
            [cifrar((string)$tok['access_token']), cifrar((string)($tok['refresh_token'] ?? descifrar($c['refresh_token_cifrado']))),
             max(60, (int)($tok['expires_in'] ?? 21600) - 60), $cuenta_id]);
        return (string)$tok['access_token'];
    } finally {
        valor('SELECT RELEASE_LOCK(?)', [$candado]);
    }
}

/** Renueva las cuentas conectadas cuyo token vence pronto (cron cada 10 minutos). */
function ml_renovar_tokens_por_vencer(): array
{
    $r = ['renovadas' => 0, 'errores' => 0];
    foreach (filas("SELECT id FROM cuentas_ml WHERE activo = 1 AND estado_conexion IN ('conectada','pausada') AND refresh_token_cifrado IS NOT NULL
                     AND (token_expira IS NULL OR token_expira < NOW() + INTERVAL ? MINUTE)", [ML_RENOVAR_ANTES_MIN]) as $c) {
        try { ml_renovar_token((int)$c['id']); $r['renovadas']++; }
        catch (Throwable $ex) { $r['errores']++; error_log('Renovar token ML cuenta ' . $c['id'] . ': ' . $ex->getMessage()); }
    }
    return $r;
}

/* ---------- Cliente HTTP único ---------- */

/**
 * Llamada a la API de ML con el token de la cuenta. $ruta con query incluida (/items/bulk?ids=…).
 * Regresa ['http', 'datos' (JSON decodificado), 'error']. No lanza excepción por HTTP: el que llama decide.
 */
function ml_api(int $cuenta_id, string $metodo, string $ruta, $cuerpo = null, array $encabezados = []): array
{
    $renovado = false;
    for ($intento = 1; ; $intento++) {
        try {
            $token = ml_token($cuenta_id, $renovado);
        } catch (Throwable $ex) {
            return ['http' => 0, 'datos' => null, 'error' => $ex->getMessage()];
        }
        $r = ml_llamar($cuenta_id, $metodo, $ruta, $cuerpo, $token, $encabezados);
        if ($r['http'] === 401 && !$renovado) { $renovado = true; continue; }   // token vencido o revocado: renueva una vez
        $reintentable = $r['http'] === 429 || $r['http'] >= 500 || $r['http'] === 0;
        if (!$reintentable || $intento >= ML_INTENTOS) return $r;
        dormir(espera_reintento($intento, $r['retry_after']));
    }
}

/** ml_api() que lanza excepción si no es 2xx. Para los importadores y procesadores. */
function ml_api_ok(int $cuenta_id, string $metodo, string $ruta, ?array $cuerpo = null): array
{
    $r = ml_api($cuenta_id, $metodo, $ruta, $cuerpo);
    if ($r['http'] < 200 || $r['http'] >= 300) {
        $msg = is_array($r['datos']) ? (string)($r['datos']['message'] ?? $r['datos']['error'] ?? '') : '';
        throw new RuntimeException("Mercado Libre respondió {$r['http']} en $metodo " . strtok($ruta, '?') . ($msg !== '' ? ": $msg" : '') . ($r['error'] ? ': ' . $r['error'] : ''));
    }
    return is_array($r['datos']) ? $r['datos'] : [];
}

/** Una sola llamada HTTP (con el freno compartido de llamadas por segundo y log sin token). */
function ml_llamar(int $cuenta_id, string $metodo, string $ruta, $cuerpo, string $token, array $extra = []): array
{
    $familia = ml_familia($ruta);
    ml_esperar_turno(null, $familia);
    $enc = array_merge(['Authorization: Bearer ' . $token, 'Accept: application/json'], $extra);
    // Desde el 12 oct 2025 /shipments responde solo con el formato nuevo si se pide con este encabezado.
    if (str_starts_with($ruta, '/shipments') && !preg_grep('/^x-format-new:/i', $enc)) $enc[] = 'x-format-new: true';
    // $cuerpo: arreglo (se manda como JSON), texto ya armado (form-data de un archivo: el Content-Type va en $extra) o null (sin cuerpo).
    if (is_array($cuerpo)) $enc[] = 'Content-Type: application/json';
    $ini = microtime(true);
    $r = http_externo($metodo, ML_API . $ruta, $enc, is_array($cuerpo) ? json_encode($cuerpo, JSON_UNESCAPED_UNICODE) : $cuerpo);
    $ms = (int)round((microtime(true) - $ini) * 1000);
    $datos = $r['cuerpo'] !== '' && $r['cuerpo'][0] !== '%' && !str_starts_with((string)$r['cuerpo'], 'PK') ? json_decode((string)$r['cuerpo'], true) : null;
    $err = $r['error'] ?? null;
    if ($err === null && ($r['http'] < 200 || $r['http'] >= 300) && is_array($datos)) $err = mb_substr((string)($datos['message'] ?? $datos['error'] ?? ''), 0, 300) ?: null;
    log_llamada('ml', $cuenta_id, null, $metodo, $ruta, $r['http'] ?: null, $ms, $err);
    // Un 429 frena a su familia de endpoints en toda la app (no solo a este proceso): Retry-After, o la espera del
    // primer reintento si no viene. Solo si tres familias o más reciben 429 casi a la vez se frena todo.
    if ((int)$r['http'] === 429) ml_registrar_429($familia, espera_reintento(1, $r['encabezados']['retry-after'] ?? null));
    return ['http' => (int)$r['http'], 'datos' => $datos, 'error' => $r['error'] ?? null, 'retry_after' => $r['encabezados']['retry-after'] ?? null,
            'encabezados' => $r['encabezados'] ?? [], 'cuerpo' => (string)$r['cuerpo']];   // cuerpo crudo: PDF y ZPL de las guías
}

/* ---------- Freno de llamadas compartido (012, 017) ----------
   Mercado Libre cuenta el límite por aplicación (Client ID) y por endpoint, no por cuenta: las 11 cuentas usan
   la misma aplicación y varios crons corren a la vez. Por eso el freno vive en la base y lo comparten todos los
   procesos: ml_cupo_llamadas lleva las llamadas de cada segundo (cupo global de N por segundo).
   Cada ruta pertenece a una familia (post-purchase, orders, shipments, items, users u otros):
   - un 429 pausa solo a su familia (ajustes_app.ml_pausa_hasta:<familia>): un 429 de posventa ya no frena
     órdenes ni envíos. La pausa global (ml_pausa_hasta) queda solo si en 10 s llegan 429 de 3 familias o más;
   - una familia puede tener cupo propio por segundo (ajustes_app.ml_llamadas_por_segundo:<familia>), contado en
     ml_cupo_familias; post-purchase trae 1 de fábrica. El cupo global se respeta siempre, además del propio.
   Cada llamada sigue saliendo con el token de su propia cuenta: esto solo ordena la velocidad. */

const ML_PAUSA_MAX = 120.0;   // un 429 nunca frena más de esto
const ML_FAMILIAS = ['post-purchase', 'orders', 'shipments', 'items', 'users'];   // las demás rutas son 'otros'
const ML_CUPO_FAMILIA_FABRICA = ['post-purchase' => 1];   // llamadas por segundo si no hay ajuste propio
const ML_FAMILIAS_PAUSA_GLOBAL = 3;   // 429 de tantas familias distintas…
const ML_VENTANA_PAUSA_GLOBAL = 10.0; // …en estos segundos frenan a toda la app

/** Familia de endpoints de una ruta: ml_familia('/post-purchase/v2/claims/1/returns') === 'post-purchase'. */
function ml_familia(string $ruta): string
{
    $primero = explode('/', ltrim(explode('?', $ruta, 2)[0], '/'), 2)[0];
    return in_array($primero, ML_FAMILIAS, true) ? $primero : 'otros';
}

/** Conexión para el freno: la de siempre, salvo que esté en una transacción (así el contador no queda bloqueado). */
function ml_cupo_pdo(): PDO
{
    if (!db()->inTransaction()) return db();
    static $aparte = null;
    if (!$aparte) {
        $c = config('db');
        $aparte = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    }
    return $aparte;
}

/** Llamadas por segundo para toda la app (Ajustes, 1 a 20). */
function ml_llamadas_por_segundo(): int
{
    return max(1, min(20, (int)ajuste_app('ml_llamadas_por_segundo', 5)));
}

/** Cupo propio de una familia (1 a 20) o null si no tiene (solo el global). Un ajuste en 0 quita el de fábrica. */
function ml_llamadas_por_segundo_familia(string $familia): ?int
{
    $v = ajuste_app('ml_llamadas_por_segundo:' . $familia, ML_CUPO_FAMILIA_FABRICA[$familia] ?? null);
    if ($v === null || (int)$v <= 0) return null;
    return max(1, min(20, (int)$v));
}

/** Clave de la pausa: la global (null) o la de una familia. */
function ml_clave_pausa(?string $familia): string
{
    return $familia === null ? 'ml_pausa_hasta' : 'ml_pausa_hasta:' . $familia;
}

/** Hasta cuándo está pausada la app (null) o una familia por un 429 (Unix; 0 = sin pausa). Se lee fresco, sin caché. */
function ml_pausa_hasta(?PDO $pdo = null, ?string $familia = null): float
{
    $st = ($pdo ?? ml_cupo_pdo())->prepare('SELECT valor FROM ajustes_app WHERE clave = ?');
    $st->execute([ml_clave_pausa($familia)]);
    return (float)($st->fetchColumn() ?: 0);
}

/** Un 429: frena a la app (null) o a una familia $segundos (Retry-After o el backoff). Nunca acorta una pausa más larga. */
function ml_pausar(float $segundos, ?PDO $pdo = null, ?string $familia = null): void
{
    $hasta = sprintf('%.3f', ml_ahora() + max(0.5, min(ML_PAUSA_MAX, $segundos)));
    ($pdo ?? ml_cupo_pdo())->prepare("INSERT INTO ajustes_app (clave, valor) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE valor = IF(CAST(valor AS DECIMAL(16,3)) < CAST(? AS DECIMAL(16,3)), ?, valor)")->execute([ml_clave_pausa($familia), $hasta, $hasta, $hasta]);
}

/**
 * Un 429 de una familia: pausa esa familia y anota cuándo llegó (ml_429:<familia>). Si en la ventana ya hay 429
 * de ML_FAMILIAS_PAUSA_GLOBAL familias o más, ML está frenando a toda la aplicación: también pausa todo.
 */
function ml_registrar_429(string $familia, float $segundos, ?PDO $pdo = null): void
{
    $pdo = $pdo ?? ml_cupo_pdo();
    ml_pausar($segundos, $pdo, $familia);
    $ahora = sprintf('%.3f', ml_ahora());
    $pdo->prepare('INSERT INTO ajustes_app (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute(['ml_429:' . $familia, $ahora]);
    $st = $pdo->prepare("SELECT COUNT(*) FROM ajustes_app WHERE clave LIKE 'ml\_429:%' AND CAST(valor AS DECIMAL(16,3)) >= ?");
    $st->execute([sprintf('%.3f', ml_ahora() - ML_VENTANA_PAUSA_GLOBAL)]);
    if ((int)$st->fetchColumn() >= ML_FAMILIAS_PAUSA_GLOBAL) ml_pausar($segundos, $pdo);
}

/** La pausa que aplica a una familia: la suya o la global, la que dure más. */
function ml_pausa_para(PDO $pdo, string $familia): float
{
    $st = $pdo->prepare('SELECT MAX(CAST(valor AS DECIMAL(16,3))) FROM ajustes_app WHERE clave IN (?, ?)');
    $st->execute([ml_clave_pausa(null), ml_clave_pausa($familia)]);
    return (float)($st->fetchColumn() ?: 0);
}

/**
 * Pide un lugar del cupo propio de la familia en este segundo. true si hay lugar (o si la tabla 017 aún no
 * existe: entonces solo cuenta el cupo global). Mismo truco atómico de LAST_INSERT_ID que el cupo global.
 */
function ml_tomar_cupo_familia(PDO $pdo, string $familia, int $segundo, int $cupo): bool
{
    static $sin_tabla = false;
    if ($sin_tabla) return true;
    try {
        $pdo->prepare('INSERT INTO ml_cupo_familias (segundo, familia, llamadas) VALUES (?, ?, LAST_INSERT_ID(1))
                       ON DUPLICATE KEY UPDATE llamadas = LAST_INSERT_ID(llamadas + 1)')->execute([$segundo, $familia]);
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '42S02') throw $ex;   // falta la migración 017: sin cupo por familia
        $sin_tabla = true;
        return true;
    }
    return (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn() <= $cupo;
}

/**
 * Espera turno antes de cada llamada a ML: respeta la pausa de su familia (y la global), el cupo propio de la
 * familia si tiene, y el cupo de N llamadas por segundo para toda la app. Atómico entre procesos: el INSERT …
 * ON DUPLICATE KEY suma y LAST_INSERT_ID() regresa el valor que dejó ESTA conexión, sin transacciones. Si el
 * segundo ya se llenó, espera al siguiente y vuelve a pedir.
 */
function ml_esperar_turno(?PDO $pdo = null, string $familia = 'otros'): void
{
    $pdo = $pdo ?? ml_cupo_pdo();
    $n = ml_llamadas_por_segundo();
    $nf = ml_llamadas_por_segundo_familia($familia);
    $pedir = $pdo->prepare('INSERT INTO ml_cupo_llamadas (segundo, llamadas) VALUES (?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE llamadas = LAST_INSERT_ID(llamadas + 1)');
    for ($i = 0; $i < 1000; $i++) {
        $pausa = ml_pausa_para($pdo, $familia) - ml_ahora();
        if ($pausa > 0) { dormir(min($pausa, 5.0)); continue; }
        $segundo = (int)floor(ml_ahora());
        if ($nf !== null && !ml_tomar_cupo_familia($pdo, $familia, $segundo, $nf)) { dormir(max(0.001, $segundo + 1 - ml_ahora() + 0.001)); continue; }
        $pedir->execute([$segundo]);
        if ((int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn() <= $n) return;
        dormir(max(0.001, $segundo + 1 - ml_ahora() + 0.001));
    }
}

/** Borra el conteo de más de 1 hora (cron/purgar_logs.php). */
function ml_purgar_cupo(): int
{
    $antes = (int)floor(ml_ahora()) - 3600;
    $n = q('DELETE FROM ml_cupo_llamadas WHERE segundo < ?', [$antes])->rowCount();
    try {
        q('DELETE FROM ml_cupo_familias WHERE segundo < ?', [$antes]);
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '42S02') throw $ex;   // sin la migración 017 no hay qué borrar
    }
    return $n;
}

/** Para Integraciones → Resumen: llamadas a ML, 429 en 24 h (total y por familia), pausas activas y cupos. */
function ml_resumen_llamadas(): array
{
    $r = fila("SELECT SUM(creado >= NOW() - INTERVAL 1 MINUTE) minuto, SUM(creado >= NOW() - INTERVAL 1 HOUR) hora, SUM(http = 429) limite
                 FROM log_integracion WHERE origen = 'ml' AND creado >= NOW() - INTERVAL 24 HOUR");
    $por_familia = [];
    foreach (filas("SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(ruta, '?', 1), '/', 2) inicio, COUNT(*) n FROM log_integracion
                     WHERE origen = 'ml' AND http = 429 AND creado >= NOW() - INTERVAL 24 HOUR GROUP BY inicio") as $f) {
        $fam = ml_familia((string)$f['inicio']);
        $por_familia[$fam] = ($por_familia[$fam] ?? 0) + (int)$f['n'];
    }
    arsort($por_familia);
    $ahora = ml_ahora();
    $pausas = [];
    foreach (filas("SELECT clave, valor FROM ajustes_app WHERE clave LIKE 'ml\_pausa\_hasta:%'") as $p) {
        if ((float)$p['valor'] > $ahora) $pausas[substr((string)$p['clave'], strlen('ml_pausa_hasta:'))] = (float)$p['valor'];
    }
    $cupos = [];
    foreach (array_merge(ML_FAMILIAS, ['otros']) as $fam) if (($c = ml_llamadas_por_segundo_familia($fam)) !== null) $cupos[$fam] = $c;
    $global = ml_pausa_hasta();
    return ['minuto' => (int)($r['minuto'] ?? 0), 'hora' => (int)($r['hora'] ?? 0), 'limite_24h' => (int)($r['limite'] ?? 0),
            'limite_por_familia' => $por_familia, 'pausas_familia' => $pausas, 'cupos_familia' => $cupos,
            'pausa_hasta' => $global > $ahora ? $global : null, 'por_segundo' => ml_llamadas_por_segundo()];
}

/* ---------- Importar publicaciones (7.4) ----------
   Se hace por la bandeja de eventos: cada evento 'importar_publicaciones' procesa una página del scan
   (hasta 100 items: 1 búsqueda + 5 multiget de 20) y encola la siguiente con su scroll_id. Así una cuenta
   con miles de publicaciones no rebasa el tiempo del cron, y si algo falla se reintenta solo esa página. */

/** Empieza la importación de una cuenta. Regresa el id del evento (null si ya había una en curso). */
/** Una importación completa cuesta cientos de llamadas: sin forzar no se repite antes de estas horas. */
const ML_IMPORTACION_CANDADO_HORAS = 6;
const ORIGENES_IMPORTACION = ['boton' => 'por el botón', 'conexion' => 'al conectar', 'nocturna' => 'nocturna'];

/**
 * Importación completa de las publicaciones de una cuenta (por eventos, página por página).
 * Nunca dos a la vez. Sin $forzar (el cron nocturno) no se inicia si la última terminó hace menos de
 * 6 horas; el botón "Importar publicaciones" y la conexión de la cuenta fuerzan. Regresa el id del evento o null.
 * $origen: 'boton', 'conexion' o 'nocturna' (se muestra en la tarjeta de la cuenta).
 */
function ml_iniciar_importacion(int $cuenta_id, bool $forzar = false, string $origen = 'nocturna'): ?int
{
    $en_curso = valor("SELECT id FROM eventos_entrantes WHERE origen = 'ml' AND cuenta_ml_id = ? AND tema = 'importar_publicaciones'
                         AND estado IN ('pendiente','procesando') LIMIT 1", [$cuenta_id]);
    if ($en_curso) return null;
    $fin = ajuste_app_fresco("ml_importacion_{$cuenta_id}_fin");
    if (!$forzar && $fin !== '' && strtotime($fin) > time() - ML_IMPORTACION_CANDADO_HORAS * 3600) return null;
    $corrida = date('YmdHis') . '-' . bin2hex(random_bytes(3));   // única aunque otra corrida haya empezado en el mismo segundo
    guardar_ajuste("ml_importacion_{$cuenta_id}_inicio", date('Y-m-d H:i:s'));
    guardar_ajuste("ml_importacion_{$cuenta_id}_origen", isset(ORIGENES_IMPORTACION[$origen]) ? $origen : 'nocturna');
    foreach (['cuenta', 'guardadas', 'errores'] as $k) guardar_ajuste("ml_importacion_{$cuenta_id}_$k", '0');
    return guardar_evento('ml', $cuenta_id, null, 'importar_publicaciones', 'pagina:1', json_encode(['corrida' => $corrida, 'pagina' => 1, 'scroll_id' => null]), $corrida);
}

/**
 * Varias publicaciones en una sola llamada: GET /items/bulk?ids=… (de 20 en 20).
 * ML retiró /items?ids= (responde 410 Gone desde oct-2026). Regresa una lista de
 * ['code' => int, 'body' => item|null, 'id' => string], uno por id pedido.
 * - $atributos: solo esos campos del item; en bulk van con el prefijo body. (body.id, body.status…).
 * - $extra: otros parámetros de la consulta (la importación manda include_attributes=all).
 * - Un id que no llega legible en bulk se pide solo con GET /items/{id} (respaldo). Si tampoco se puede,
 *   queda con code ≠ 200 y el que llama lo cuenta como error, sin frenar a los demás.
 * - Un 401, 429 o 5xx de toda la llamada sigue siendo excepción (ml_api_ok): no se multiplican peticiones.
 */
function ml_items_bulk(int $cuenta_id, array $ids, ?array $atributos = null, array $extra = []): array
{
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_filter(array_map('strval', $ids)))), 20) as $grupo) {
        $q = ['ids' => implode(',', $grupo)] + $extra;
        if ($atributos) $q['attributes'] = implode(',', array_map(fn($a) => str_starts_with($a, 'body.') ? $a : "body.$a", $atributos));
        $r = ml_api_ok($cuenta_id, 'GET', '/items/bulk?' . http_build_query($q));
        ml_guardar_muestra_bulk($r);
        $leidos = [];
        foreach (ml_normalizar_bulk($r) as $m) {
            if ($m['code'] === 200 && ml_item_util($m['body']) && in_array($m['id'], $grupo, true)) $leidos[$m['id']] = $m;
        }
        foreach ($grupo as $id) {
            $out[] = $leidos[$id] ?? ml_item_uno_por_uno($cuenta_id, $id, $atributos, $extra);
        }
    }
    return $out;
}

/** ¿Es un item con el que se puede trabajar? (trae id y título o estado) */
function ml_item_util($body): bool
{
    return is_array($body) && ($body['id'] ?? '') !== '' && (isset($body['title']) || isset($body['status']));
}

/**
 * Respaldo de bulk: GET /items/{id} solo. 401, 429, 5xx o sin conexión → excepción (el evento se reintenta
 * más tarde sin seguir llamando); cualquier otro error → ese item queda como no leído.
 */
function ml_item_uno_por_uno(int $cuenta_id, string $id, ?array $atributos, array $extra): array
{
    $q = $extra + ($atributos ? ['attributes' => implode(',', array_map(fn($a) => preg_replace('/^body\./', '', $a), $atributos))] : []);
    $r = ml_api($cuenta_id, 'GET', '/items/' . rawurlencode($id) . ($q ? '?' . http_build_query($q) : ''));
    if ($r['http'] === 0 || $r['http'] === 401 || $r['http'] === 429 || $r['http'] >= 500) {
        throw new RuntimeException('Mercado Libre no respondió al leer ' . $id . ' (HTTP ' . $r['http'] . '). Se reintenta más tarde.');
    }
    $body = is_array($r['datos']) ? $r['datos'] : null;
    if ($body !== null && ($body['id'] ?? '') === '') $body['id'] = $id;
    $ok = $r['http'] === 200 && ml_item_util($body);
    return ['code' => $ok ? 200 : (int)$r['http'], 'body' => $ok ? $body : null, 'id' => $id];
}

/**
 * Respuesta de /items/bulk → [['code', 'body', 'id'], …], con la forma que venga:
 * [{code, body}], [{id, body}] sin code, [{id, body sin id}], body como texto JSON, items sueltos,
 * la envoltura {results: […]} o el mapa {"MLM123": {…}}.
 */
function ml_normalizar_bulk($r): array
{
    if (!is_array($r)) return [];
    if (isset($r['results']) && is_array($r['results'])) $r = $r['results'];
    $out = [];
    foreach ($r as $k => $m) {
        if (!is_array($m)) continue;
        $body = $m['body'] ?? null;
        if (is_string($body)) $body = json_decode($body, true);
        if (!array_key_exists('body', $m) && isset($m['id']) && (isset($m['title']) || isset($m['status']))) $body = $m;   // el elemento es el item
        if (!is_array($body)) $body = null;
        $id = (string)($m['id'] ?? $body['id'] ?? (is_string($k) ? $k : ''));
        if ($body !== null && $id !== '' && ($body['id'] ?? '') === '') $body['id'] = $id;
        // code, status o status_code: solo si es número (el "status" de un item es "active", "paused"…)
        $code = null;
        foreach (['code', 'status_code', 'status'] as $c) {
            if (isset($m[$c]) && is_numeric($m[$c]) && $body !== $m) { $code = (int)$m[$c]; break; }
        }
        if ($code === null) $code = $body ? 200 : 0;
        $out[] = ['code' => $code, 'body' => $body, 'id' => $id];
    }
    return $out;
}

/** Guarda en ajustes_app solo las LLAVES del primer elemento de la respuesta bulk y de su body (sin valores). */
function ml_guardar_muestra_bulk($r): void
{
    try {
        if (is_array($r) && isset($r['results']) && is_array($r['results'])) $r = $r['results'];
        $primero = is_array($r) ? reset($r) : null;
        if (!is_array($primero)) { guardar_ajuste('ml_bulk_muestra', 'respuesta sin elementos (' . gettype($r) . ')'); return; }
        $body = $primero['body'] ?? null;
        if (is_string($body)) $body = json_decode($body, true);
        $txt = 'raiz: ' . implode(',', array_map('strval', array_keys($primero)));
        if (is_array($body)) $txt .= ' · body: ' . implode(',', array_map('strval', array_keys($body)));
        elseif (array_key_exists('body', $primero)) $txt .= ' · body: (' . gettype($primero['body']) . ')';
        guardar_ajuste('ml_bulk_muestra', mb_substr($txt, 0, 1000));
    } catch (Throwable $ex) {
        error_log('ml_bulk_muestra: ' . $ex->getMessage());
    }
}

/** Procesador de una página de la importación. */
function ml_procesar_pagina_importacion(array $evento): string
{
    $cuenta_id = (int)$evento['cuenta_ml_id'];
    $estado = json_decode($evento['cuerpo'], true) ?: [];
    $c = fila('SELECT ml_user_id, estado_conexion FROM cuentas_ml WHERE id = ?', [$cuenta_id]);
    if (!$c || !$c['ml_user_id'] || $c['estado_conexion'] === 'sin_conectar') return 'ignorado';

    $q = ['search_type' => 'scan', 'limit' => 100];
    if (!empty($estado['scroll_id'])) $q['scroll_id'] = $estado['scroll_id'];
    $busqueda = ml_api_ok($cuenta_id, 'GET', '/users/' . $c['ml_user_id'] . '/items/search?' . http_build_query($q));
    $ids = array_values(array_filter(array_map('strval', (array)($busqueda['results'] ?? []))));
    $n = ['nuevas' => 0, 'ligadas' => 0, 'guardadas' => 0, 'errores' => 0, 'leidos' => 0];
    // El item completo (sin "attributes"). include_attributes=all trae los atributos de cada variación,
    // de donde sale su SELLER_SKU. Si algún día ML lo rechaza en bulk, quitarlo de aquí: el SKU del item
    // sigue llegando en sus atributos, pero las variaciones quedarían sin el suyo.
    foreach (ml_items_bulk($cuenta_id, $ids, null, ['include_attributes' => 'all']) as $m) {
        if ($m['code'] !== 200 || !ml_item_util($m['body'])) { $n['errores']++; continue; }
        $n['leidos']++;
        foreach (ml_publicaciones_de_item($cuenta_id, $m['body']) as $pub) {
            $res = guardar_publicacion($pub);
            $n['guardadas']++;
            $n['nuevas'] += $res['nueva'] ? 1 : 0;
            $n['ligadas'] += $res['ligada'] ? 1 : 0;
        }
    }
    // Nunca más en silencio: si la página traía publicaciones y no se pudo leer ninguna, el evento queda en
    // error (visible en Integraciones → Eventos, con Reintentar) en lugar de "hecho". Reintentar solo no lo arregla.
    if ($ids && $n['leidos'] === 0) {
        throw new EventoSinReintento('Mercado Libre respondió la página pero ninguna publicación se pudo leer (formato de /items/bulk)');
    }
    // Contadores de la corrida: leídas (de la búsqueda), guardadas (filas de publicaciones) y con error.
    $primera = (int)($estado['pagina'] ?? 1) === 1;
    foreach (['cuenta' => count($ids), 'guardadas' => $n['guardadas'], 'errores' => $n['errores']] as $k => $v) {
        $clave = "ml_importacion_{$cuenta_id}_$k";
        guardar_ajuste($clave, (string)($primera ? $v : (int)ajuste_app_fresco($clave) + $v));
    }
    if ($ids && !empty($busqueda['scroll_id'])) {
        $pagina = (int)($estado['pagina'] ?? 1) + 1;
        guardar_evento('ml', $cuenta_id, null, 'importar_publicaciones', "pagina:$pagina",
            json_encode(['corrida' => $estado['corrida'] ?? '', 'pagina' => $pagina, 'scroll_id' => $busqueda['scroll_id']]), (string)($estado['corrida'] ?? '') . ":$pagina");
    } else {
        guardar_ajuste("ml_importacion_{$cuenta_id}_fin", date('Y-m-d H:i:s'));
        guardar_ajuste("ml_up_pendientes_{$cuenta_id}", '');   // la importación completa ya cubrió los User Products pendientes
    }
    return 'hecho';
}

/**
 * Traduce un item de ML a filas de publicaciones: una si no tiene variaciones, una por variación si tiene.
 * SKU: atributo SELLER_SKU (también en cada variación); solo si no hay, seller_custom_field.
 */
function ml_publicaciones_de_item(int $cuenta_id, array $it): array
{
    $sku_de = function (array $x): ?string {
        foreach ((array)($x['attributes'] ?? []) as $a) {
            if (($a['id'] ?? '') === 'SELLER_SKU' && trim((string)($a['value_name'] ?? '')) !== '') return trim((string)$a['value_name']);
        }
        $scf = trim((string)($x['seller_custom_field'] ?? ''));
        return $scf !== '' ? $scf : null;
    };
    $base = [
        'origen' => 'ml', 'cuenta_ml_id' => $cuenta_id, 'externo_id' => (string)$it['id'],
        'titulo' => (string)($it['title'] ?? ''), 'estado_externo' => ml_estado_publicacion($it),
        'logistica' => (string)($it['shipping']['logistic_type'] ?? ''), 'inventory_id' => $it['inventory_id'] ?? null,
        'kit_ml' => ml_es_kit($it),
    ];
    $vars = (array)($it['variations'] ?? []);
    if (!$vars) return [$base + ['variacion_id' => '', 'sku_externo' => $sku_de($it), 'user_product_id' => $it['user_product_id'] ?? null]];
    $out = [];
    foreach ($vars as $v) {
        $out[] = array_merge($base, [
            'variacion_id' => (string)$v['id'],
            'sku_externo' => $sku_de($v),
            'user_product_id' => $v['user_product_id'] ?? null,
            'inventory_id' => $v['inventory_id'] ?? $base['inventory_id'],
        ]);
    }
    return $out;
}

/**
 * ¿Es un kit virtual de Mercado Libre? Su stock lo calcula ML a partir de los componentes y cada venta llega
 * como una orden por componente (ya ligados a su producto): la app nunca le manda stock.
 * CONFIRMAR el nombre exacto de la etiqueta con una publicación real; aquí se aceptan las variantes conocidas.
 */
const ML_TAGS_KIT = ['kit', 'virtual_kit', 'kit_virtual', 'is_kit', 'bundle'];

function ml_es_kit(array $it): bool
{
    return (bool)array_intersect(ML_TAGS_KIT, array_map('strval', (array)($it['tags'] ?? [])));
}

/**
 * Estado de la publicación. Una pausada por falta de stock ('paused' + sub_status out_of_stock) se guarda como
 * 'paused_sin_stock': se le sigue mandando stock (mandar más de 0 la reactiva). Una pausada a mano no se toca.
 */
function ml_estado_publicacion(array $it): string
{
    $st = (string)($it['status'] ?? '');
    if ($st === 'paused' && in_array('out_of_stock', array_map('strval', (array)($it['sub_status'] ?? [])), true)) return 'paused_sin_stock';
    return $st;
}

registrar_procesador('ml', 'importar_publicaciones', 'ml_procesar_pagina_importacion');
