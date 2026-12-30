# PROMPT · Correcciones de seguridad que se pueden hacer en código, y resultados de la revisión pantalla por pantalla

Base: versión 14 (commit `9734029`). La revisión se hizo el 29-dic-2026 contra `pruebas-inventario.xtremechiwas.com` con sesión de administrador, y contra el código.

## 0. Resultado de la revisión pantalla por pantalla

| Qué se revisó | Resultado |
| --- | --- |
| Pantallas, pestañas, filtros y detalles por GET (todos los enlaces internos, hasta 2 variantes por pantalla) | 231 URLs, promedio de 114 ms, ninguna arriba de 2.5 s |
| Errores de PHP en el HTML (`Fatal`, `Warning`, `Notice`, `SQLSTATE`, `Uncaught`) | Ninguno |
| Respuestas distintas de 200 | **1:** `?p=listas&tab=submarca&marca=105` dio **500 una vez** durante el recorrido. Tres reintentos dieron 200. Ver la parte H |
| Errores de JavaScript en consola, en 21 pantallas con scripts | Ninguno |
| Archivos de `assets/` referenciados (10) | Todos responden 200 |
| Formularios | 1,836 en total, 1,161 por POST; **todos los POST llevan `csrf`** |
| Rutas internas desde internet (`config.php`, `sql/`, `app/`, `tests/`, `docs/`, `herramientas/`, `cron/`, `datos/`, `.htaccess`, `.gitignore`, `LEEME.md`) | Todas 403 (o 404) |
| Encabezados de `index.php` | `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy: same-origin`, HSTS |
| Encabezados de `integraciones/*.php` y `assets/` | Sin `X-Frame-Options` ni `nosniff` |
| **Nuevo:** `X-Powered-By: PHP/8.0.30` | El servidor anuncia la versión de PHP, que ya no tiene soporte |
| **Nuevo:** `Server: hcdn` | Hay un CDN de Hostinger delante. Hay que confirmar que `REMOTE_ADDR` es la IP real del usuario (ver la parte C) |
| CSP real | Solo `upgrade-insecure-requests`, que pone Hostinger; no protege contra scripts |

No se apretaron botones que guardan, borran o cambian el modo de una cuenta. Esos los cubren las 129 pruebas.

## Qué entra en esta instrucción y qué no

Entra todo lo que se arregla cambiando archivos del repositorio. **No** entra lo que depende del servidor o de las cuentas, porque ningún cambio de código lo resuelve:

- separar la app del sitio principal;
- los respaldos en la laptop;
- subir PHP en hPanel;
- la verificación en dos pasos de Hostinger, GitHub y ML;
- los perfiles de Chrome conectados a asistentes;
- los permisos del usuario de la base;
- el aviso de privacidad.

El código sí puede preparar algunas de esas cosas, como leer `config.php` desde fuera de la carpeta pública. Eso viene marcado en cada parte.

Reglas para todas las partes:

- Compatible con PHP 8.0: sin `readonly`, `never`, `enum` ni first-class callables.
- Migraciones idempotentes con `information_schema` y `PREPARE`, sin `DELIMITER`. Si una migración cambia fechas, que empiece con `SET time_zone = '-06:00';`, porque phpMyAdmin trabaja en UTC.
- No toques `config.php`.
- Las 129 pruebas deben seguir pasando, más las nuevas de cada parte.
- Haz un commit por parte, con mensajes en español.

---

## A. Webhook de Mercado Libre: rechazar avisos falsos (hallazgo 1, gravedad alta)

`integraciones/ml_notificaciones.php` y `guardar_evento()`.

1. Rechaza con 200 y sin guardar (para que ML no reintente) si `application_id` no es igual a `ml_client_id` de la configuración. Registra el rechazo en un contador, no un renglón por aviso.
2. Acepta solo los temas que tienen procesador registrado. Los demás se cuentan en `ajustes_app` (`ml_temas_desconocidos`, un JSON con tema y conteo) y no se guardan en `eventos_entrantes`. El recuadro amarillo de Integraciones lee de ahí.
3. Límite por IP: más de 120 avisos por minuto desde la misma IP se rechazan con 429. Usa una tabla `ml_avisos_ip (minuto, ip, n)` con `INSERT … ON DUPLICATE KEY UPDATE` y purga en `purgar_logs`.
4. Guarda en `cuerpo` solo `topic`, `resource`, `user_id`, `application_id`, `sent` y `attempts`, no el cuerpo entero.
5. Si ya hay un pendiente de la misma cuenta, tema y recurso, no guardes otro (además de la dedupe actual por `sent`).
6. Pruebas:
   - Un aviso con `application_id` ajeno no crea evento.
   - Un tema desconocido no crea evento y suma al contador.
   - El aviso 121 de la misma IP en un minuto recibe 429.
   - El cuerpo guardado no trae campos extra.

## B. Encabezados para todo el sitio y no anunciar la versión de PHP (hallazgo 17 y nuevo)

1. En `.htaccess`, dentro de `<IfModule mod_headers.c>`:
   - `Header always set X-Content-Type-Options "nosniff"`
   - `Header always set X-Frame-Options "DENY"`
   - `Header always set Referrer-Policy "same-origin"`
   - `Header always unset X-Powered-By`
   - `Header unset X-Powered-By`
2. En `app/bootstrap.php`: `header_remove('X-Powered-By');` lo antes posible, por si el servidor ignora el `.htaccess`.
3. Agrega la nueva comprobación a `tests/prueba_vistas.php`: `index.php` no manda `X-Powered-By` (con `headers_list()`).

## C. Entrada y sesiones (hallazgos 5 y 6, y el CDN)

1. **Bloqueo por usuario e IP juntos.** Cambia la regla `(ip = ? OR usuario = ?)`:
   - 8 fallos del mismo usuario **desde la misma IP** en 15 minutos bloquean esa combinación.
   - 30 fallos de una IP con cualquier usuario bloquean la IP.
   - Un usuario con muchos fallos desde muchas IPs no se bloquea, pero cada intento fallido espera 1 segundo más, hasta 5, y se manda un aviso urgente a los administradores.
2. **IP real detrás del CDN.** Agrega `ip_cliente()` con esta regla: si `REMOTE_ADDR` es una IP de la lista `cdn_ips` de la configuración (vacía por defecto), toma la primera IP de `X-Forwarded-For`; si no, usa `REMOTE_ADDR` como hoy. Agrega a Ajustes → Seguridad un renglón de diagnóstico, solo para el administrador principal: "Tu IP según el servidor: X · X-Forwarded-For: Y". Así se ve si el CDN la esconde.
3. **Valores de fábrica más seguros:** `sesion_inactividad_min` de 720 a 60, y `sesion_max_horas` de 0 a 12. Los que ya estén guardados en `ajustes_app` se respetan. Para administradores, una inactividad aparte (`sesion_inactividad_admin_min`, 30 de fábrica).
4. **Reautenticación para acciones de alto impacto.** Pasar a modo real, encender o apagar la sincronización de stock, reconectar una cuenta, crear o revocar llaves de API y cambiar el rol de un usuario piden la contraseña otra vez si no se confirmó en los últimos 10 minutos. Cada una avisa por Telegram a los administradores.
5. **`primer_admin`** exige una `llave_instalacion` de `config.php`. Si falta, la pantalla no aparece aunque la tabla de usuarios esté vacía.
6. Pruebas:
   - Bloqueo por combinación de usuario e IP.
   - Un intruso desde otra IP no deja fuera al administrador.
   - Las acciones de alto impacto piden contraseña.
   - `primer_admin` sin llave responde 404.

## D. Verificación en dos pasos para administradores (hallazgo 4, gravedad alta)

1. TOTP (RFC 6238, 30 s, 6 dígitos, SHA-1) en PHP puro, sin librerías. El secreto se guarda cifrado con `cifrar()` en `usuarios.totp_secreto_cifrado`, en la migración 018.
2. En Mi cuenta: activar con QR (`otpauth://…`, dibujado con el JsBarcode o un QR en JS ya incluido; si no hay QR, mostrar la clave en texto) y 8 códigos de respaldo de un solo uso, guardados como hash.
3. **Obligatorio para `admin` y `admin_cfo`.** Si no lo tienen activo, al entrar se les manda a activarlo antes de cualquier otra pantalla.
4. El segundo paso usa el mismo bloqueo por intentos que la contraseña.
5. Pruebas:
   - El código válido entra, el vencido no.
   - El código de respaldo sirve una sola vez.
   - Un administrador sin TOTP solo puede abrir la pantalla de activarlo.

## E. Política de contenido (CSP), primero solo en reporte (hallazgo 8)

1. Genera un nonce por petición en `bootstrap.php`.
2. Manda `Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`, con `report-uri ?p=api_csp`. El endpoint guarda los reportes en `log_integracion`, con origen `csp` y un límite de 100 por hora.
3. Saca los 8 bloques `<script>` en línea de `app/views/` a archivos de `assets/`, o ponles `nonce`.
4. Después de una semana sin reportes, se cambia a `Content-Security-Policy`. Deja un ajuste `csp_modo` con los valores `reporte` y `bloquear`.

## F. Datos y secretos (hallazgos 7, 14, 15, 16, y preparar el hallazgo 2)

1. **`config.php` fuera de la carpeta pública:** `bootstrap.php` busca primero `dirname(BASE_DIR) . '/inventario-config.php'` y, si no existe, el `config.php` de siempre. Documenta en `LEEME.md` cómo moverlo en Hostinger. Este movimiento lo hace el dueño.
2. **Evidencias fuera de la carpeta pública:** la constante `CARPETA_EVIDENCIAS` se lee de la configuración (`carpeta_evidencias`). Si es una ruta absoluta fuera de `BASE_DIR`, se usa esa; si no, `datos/evidencias` como hoy. Las fotos se sirven solo por PHP, con permiso, como ya se hace. Agrega un script `herramientas/mover_evidencias.php` que las mueva y actualice las rutas.
3. **Bitácora a prueba de cambios:** columna `hash` en `bitacora` (migración 018), con `sha256(hash_anterior | campos del renglón)`. Agrega `herramientas/verificar_bitacora.php`, que recorre la tabla y dice desde qué renglón se rompe la cadena. Un botón en Auditoría la exporta a CSV.
4. **Rotar la llave de cifrado:** `cifrado.php` acepta `llave_cifrado_anterior` en la configuración. `descifrar()` prueba la nueva y luego la anterior. `herramientas/rotar_llave.php` vuelve a cifrar todos los secretos con la nueva y dice cuántos cambió.
5. **Retención de la cola:** `purgar_logs` borra de `eventos_entrantes` lo que esté en `hecho` o `ignorado` desde hace más de `retencion_eventos_dias` (14 de fábrica), por lotes de 5,000 y respetando el tiempo del cron. La tabla ya pesa unos 130 MB.
6. Pruebas:
   - Config fuera de la carpeta.
   - Cadena de la bitácora rota y detectada.
   - Rotación de llave.
   - La purga respeta los pendientes y los errores.

## G. Webhooks, API y cron (hallazgos 12 y 13, y llaves sin vencimiento)

1. **Woo:** guarda `X-WC-Webhook-Delivery-ID` en la clave única del evento. Un id repetido no crea otro evento.
2. **API:** columna `vence` en `llaves_api` (migración 018), de 180 días por defecto al crearla, con aviso 15 días antes. Una llave vencida responde 401 con el código `llave_vencida`.
3. **Cron:** `.htaccess` ya niega `cron/` por URL (verificado: 403). Quita de `cron/_comun.php` la llave por `?llave=` y deja solo la línea de comandos. Si algún día hace falta por URL, que sea con el encabezado `X-Cron-Llave`.
4. Pruebas: una entrega de Woo repetida no se duplica; una llave vencida da 401.

## H. Freno de seguridad para el stock, y el error 500 intermitente

1. **Paro de emergencia:** un botón en Integraciones, solo para administradores y con reautenticación, que apaga la sincronización de stock de todas las cuentas y tiendas de un golpe. Deja un aviso urgente.
2. **Freno de ceros:** si en 5 minutos se encolan más de 200 publicaciones que pasarían de stock mayor a 0 a stock 0, la sincronización se pausa sola y avisa. Se reanuda a mano. El límite vive en `ajustes_app`.
3. **500 intermitente en Listas → Submarcas:** `?p=listas&tab=submarca&marca=105` dio 500 una vez y 200 en tres reintentos.
   - Revisa si la consulta de esa pestaña puede fallar por un bloqueo de tabla mientras corren los cron.
   - Haz que cualquier `PDOException` en una pantalla escriba en `error_log` la pantalla y el código SQLSTATE, y muestre "Intenta de nuevo" en lugar de un 500 en blanco.
   - Agrega la pantalla a la prueba de vistas con una marca que tenga submarcas.

## I. Integración continua y control de lo que se sube (hallazgo 9)

1. Agrega `.github/workflows/pruebas.yml`:
   - PHP 8.0 y MariaDB 10.6 como servicio.
   - `php -l` a todo el código.
   - Las pruebas con `INVENTARIO_CONFIG` apuntando a un `config.pruebas.php` que se genere en el workflow, sin secretos.
   - [gitleaks](https://github.com/gitleaks/gitleaks) para detectar secretos.
   - Que corra en cada push y en cada pull request.
2. Agrega `herramientas/manifiesto.php`, que genera `manifiesto.json` con la ruta y el sha256 de cada archivo del commit. El zip lo incluye. En Ajustes → Seguridad, el administrador principal ve los archivos del servidor que no están en el manifiesto o que no coinciden. Así se encuentran archivos sobrantes de versiones viejas.
3. Agrega `README.md` corto en la raíz (GitHub no muestra `LEEME.md` como portada) que diga qué es el proyecto y mande a `LEEME.md`.
