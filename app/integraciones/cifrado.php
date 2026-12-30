<?php
declare(strict_types=1);

/* ---------- Secretos cifrados (tokens de ML, llaves de Woo) ----------
   sodium_crypto_secretbox con una llave maestra de 32 bytes que vive SOLO en config.php
   ('llave_cifrado', en base64). Nunca en la base, nunca en GitHub, nunca en logs.
   Formato guardado: "v1:" + base64(nonce + texto cifrado). */

const PREFIJO_CIFRADO = 'v1:';

/** La llave maestra, o una excepción clara si falta o está mal. */
function llave_cifrado(): string
{
    static $memo = [];
    if (!function_exists('sodium_crypto_secretbox')) throw new RuntimeException('Falta la extensión sodium de PHP: actívala en Hostinger (Avanzado → Configuración de PHP).');
    $b64 = (string)config('llave_cifrado', '');
    if (isset($memo[$b64])) return $memo[$b64];
    $bin = $b64 !== '' ? base64_decode($b64, true) : false;
    if ($bin === false || strlen($bin) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('Falta "llave_cifrado" en config.php o no mide 32 bytes. Genérala con: php -r "echo base64_encode(random_bytes(32));"');
    }
    return $memo[$b64] = $bin;
}

function cifrar(string $texto): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return PREFIJO_CIFRADO . base64_encode($nonce . sodium_crypto_secretbox($texto, $nonce, llave_cifrado()));
}

function descifrar(string $guardado): string
{
    return descifrar_con_llave($guardado)[0];
}

/**
 * Llave anterior (llave_cifrado_anterior en config.php) mientras se rota: descifrar() prueba la nueva y luego
 * esta. herramientas/rotar_llave.php vuelve a cifrar todo con la nueva; después se quita de config.php.
 */
function llave_cifrado_anterior(): ?string
{
    $b64 = (string)config('llave_cifrado_anterior', '');
    $bin = $b64 !== '' ? base64_decode($b64, true) : false;
    return $bin !== false && strlen($bin) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $bin : null;
}

/** [texto, 'nueva' | 'anterior']: con cuál llave abrió. */
function descifrar_con_llave(string $guardado): array
{
    if (!str_starts_with($guardado, PREFIJO_CIFRADO)) throw new RuntimeException('Secreto con formato desconocido.');
    $bin = base64_decode(substr($guardado, strlen(PREFIJO_CIFRADO)), true);
    if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) throw new RuntimeException('Secreto dañado.');
    $nonce = substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $caja = substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $texto = sodium_crypto_secretbox_open($caja, $nonce, llave_cifrado());
    if ($texto !== false) return [$texto, 'nueva'];
    $vieja = llave_cifrado_anterior();
    if ($vieja !== null && ($texto = sodium_crypto_secretbox_open($caja, $nonce, $vieja)) !== false) return [$texto, 'anterior'];
    // Si cambió la llave de config.php sin poner la anterior, los secretos viejos ya no abren: hay que volver a conectar.
    throw new RuntimeException('No se pudo descifrar un secreto: ¿cambió la llave_cifrado de config.php? Pon la vieja como llave_cifrado_anterior y corre herramientas/rotar_llave.php, o vuelve a conectar la cuenta o la tienda.');
}

/** Columnas con secretos cifrados: tabla => [columnas]. */
const COLUMNAS_CIFRADAS = [
    'cuentas_ml' => ['access_token_cifrado', 'refresh_token_cifrado'],
    'tiendas_woo' => ['consumer_key_cifrado', 'consumer_secret_cifrado', 'webhook_secret_cifrado'],
    'usuarios' => ['totp_secreto_cifrado'],
];

/**
 * Vuelve a cifrar con la llave nueva todo secreto que todavía abre solo con la anterior.
 * Regresa ['cambiados', 'ya_nuevos', 'errores' (secretos que no abren con ninguna)].
 */
function rotar_secretos(): array
{
    $r = ['cambiados' => 0, 'ya_nuevos' => 0, 'errores' => 0];
    foreach (COLUMNAS_CIFRADAS as $tabla => $columnas) {
        foreach ($columnas as $col) {
            if (!columna_existe($tabla, $col)) continue;
            foreach (filas("SELECT id, $col v FROM $tabla WHERE $col IS NOT NULL AND $col <> ''") as $f) {
                try {
                    [$texto, $cual] = descifrar_con_llave((string)$f['v']);
                } catch (Throwable $ex) {
                    $r['errores']++;
                    continue;
                }
                if ($cual === 'nueva') { $r['ya_nuevos']++; continue; }
                q("UPDATE $tabla SET $col = ? WHERE id = ? AND $col = ?", [cifrar($texto), (int)$f['id'], (string)$f['v']]);
                $r['cambiados']++;
            }
        }
    }
    // La clave de la app de ML vive en ajustes_app (Integraciones → Datos de la app).
    $v = ajuste_app_fresco('ml_client_secret_cifrado');
    if ($v !== '') {
        try {
            [$texto, $cual] = descifrar_con_llave($v);
            if ($cual === 'nueva') $r['ya_nuevos']++;
            else { guardar_ajuste('ml_client_secret_cifrado', cifrar($texto)); $r['cambiados']++; }
        } catch (Throwable $ex) {
            $r['errores']++;
        }
    }
    return $r;
}

/**
 * Requisitos de las integraciones (7.10): extensiones de PHP y llave de cifrado.
 * Regresa la lista de problemas (vacía = todo bien). La app sigue funcionando sin ellos;
 * solo las integraciones y sus cron se niegan a correr.
 */
function problemas_integraciones(): array
{
    $p = [];
    foreach (['curl' => 'curl', 'sodium' => 'sodium', 'pdo_mysql' => 'pdo_mysql', 'mbstring' => 'mbstring'] as $ext => $nombre) {
        if (!extension_loaded($ext)) $p[] = "Falta la extensión $nombre de PHP.";
    }
    if (extension_loaded('sodium')) {
        try { llave_cifrado(); } catch (Throwable $ex) { $p[] = $ex->getMessage(); }
    }
    return $p;
}

/** Texto para mostrar un secreto sin revelarlo: "••••••a1b2". */
function enmascarar(string $secreto): string
{
    return $secreto === '' ? '' : str_repeat('•', 6) . substr($secreto, -4);
}
