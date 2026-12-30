# PKCE en la conexión de cuentas de Mercado Libre + temas de notificación sin procesador

La app de Mercado Libre ahora tiene activada la casilla **PKCE** en el DevCenter. Desde ya, Mercado Libre rechaza
cualquier conexión de cuenta que no mande PKCE. Hoy ninguna cuenta está conectada, así que este cambio debe estar en
Hostinger antes de conectar la primera.

Usa el método **S256** (nunca `plain`). No hace falta migración de base de datos: todo vive en la sesión.

## Cambios

### 1. `app/integraciones/mercadolibre.php`: función que arma la URL de autorización (cerca de la línea 31)

- Genera un `code_verifier` aleatorio en base64url sin relleno, de 43 a 128 caracteres:
  `rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=')` da 64 caracteres.
- Calcula `code_challenge = base64url_sin_relleno(hash('sha256', $verifier, true))`.
- Guarda el verifier junto al state que ya existe:
  `$_SESSION['ml_oauth'][$state] = ['cuenta' => …, 't' => time(), 'verificador' => $verifier];`
- Agrega a la URL de autorización `'code_challenge' => $challenge` y `'code_challenge_method' => 'S256'`.
- Saca la conversión a base64url a una función pequeña `ml_base64url(string $bytes): string` y úsala en los dos lugares.

### 2. `ml_completar_conexion()` (cerca de la línea 46)

- Lee el verifier de la misma entrada de sesión que ya valida el state (`$s['verificador']`).
- Si falta, lanza una excepción clara: "La conexión expiró o se abrió en otra ventana. Vuelve a dar clic en Conectar."
- Agrega `'code_verifier' => $s['verificador']` al arreglo que se manda a `ml_pedir_token()` con
  `grant_type = authorization_code`.
- El verifier se usa una sola vez: el `unset` que ya existe del state también lo borra.

### 3. Lo que NO cambia

- La renovación con `refresh_token` (cerca de la línea 186) no lleva PKCE; déjala igual.
- `integraciones/ml_callback.php` no cambia: el verifier nunca viaja por la URL, solo vive en la sesión del admin.
- No registres el verifier ni el challenge en `log_llamada` ni en la bitácora.

### 4. Pruebas (`tests/`)

Agrega una prueba que verifique:
- La URL de autorización trae `code_challenge_method=S256` y un `code_challenge` de 43 caracteres base64url.
- `code_challenge === base64url(sha256(verifier guardado en sesión))` (vector conocido del RFC 7636:
  verifier `dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk` → challenge `E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM`).
- `ml_completar_conexion` manda `code_verifier` en el intercambio, falla con el mensaje claro si la sesión no lo tiene,
  y la renovación con refresh_token no lo manda.


---

# Parte 2 · Notificaciones de ML de temas sin procesador

En el DevCenter quedaron suscritos estos tópicos: orders_v2, messages (created), items, questions, stock-locations,
shipments, fbm_stock_operations, user-products (created/updated/purged), user-products-families, claims,
claims_actions e invoices.

**Problema:** `procesar_eventos()` (app/integraciones/eventos.php, cerca de la línea 58) deja un evento de un tema
sin procesador como `pendiente` y lo reintenta cada 5 minutos **para siempre**. Hoy `messages` no tiene procesador,
y Mercado Libre puede mandar nombres de tema con otra escritura (por ejemplo `user_products_families` o subtemas).
Esos eventos se juntarían sin fin en la cola y harían ruido en Integraciones → Resumen.

**Cambios:**

1. Registra `messages` como ignorado, igual que `invoices`. La app lee los mensajes cuando los necesita (ml_metricas.php,
   cerca de la línea 282). Registra también la variante `user_products_families` con el mismo procesador que
   `user-products-families`.
2. En `procesar_eventos()`, si un evento de un tema sin procesador ya lleva **más de 24 horas** en cola (por su fecha de
   creación), márcalo `ignorado` con `error = 'Tema sin procesador: <tema>'` en lugar de reintentarlo. Si tiene menos
   de 24 horas, déjalo como hoy, por si llega un despliegue con el procesador nuevo.
3. En Integraciones → Resumen, muestra los temas ignorados por no tener procesador en los últimos 7 días (tema y
   cantidad). Así se detecta si Mercado Libre manda un nombre de tema que no esperábamos.
4. Pruebas: un evento `messages` queda ignorado; un tema inventado de 25 horas queda ignorado con el mensaje; uno de
   1 hora sigue pendiente; `user_products_families` llega al procesador de user products.

---

Todo debe seguir siendo compatible con PHP 8.0 y no necesita migración. Corre todas las pruebas y haz dos commits:
1. "PKCE (S256) en la conexión de cuentas de Mercado Libre"
2. "Notificaciones de ML: messages ignorado y temas sin procesador se descartan a las 24 h"
