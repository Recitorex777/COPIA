# PROMPT · Avisos de posventa que se cierran solos, pausa 429 por endpoint e historial en la tarjeta

## Contexto (medido en el servidor el 28-dic-2026, 17:45)

La cola de eventos está sana. Desde las 15:00 se procesaron 8,097 avisos, la espera promedio fue de unos 10 minutos y quedan 11 pendientes. Los 9 cron corren. Lo que "no se mueve" son otras tres cosas.

### 1. Los avisos de reclamos y devoluciones nunca se cierran solos

Integraciones muestra **245 avisos por atender (122 urgentes)**: 122 de reclamos y 123 de devoluciones. 183 se crearon hoy, porque con `post_purchase` ya registrado entraron de golpe los reclamos atrasados.

- `ml_procesar_reclamo` crea el aviso `reclamo_ml` solo la primera vez que ve el reclamo abierto (`!$antes && status === 'opened'`). Cuando el reclamo se cierra en ML, el aviso sigue abierto: hoy hay **18 avisos de reclamos ya cerrados**.
- La devolución crea `devolucion_ml` la primera vez que se ve, **sin importar su estado**. Hoy hay avisos abiertos de devoluciones `cancelled` (7), `expired` (4) y `delivered` (29).
- `atender_aviso()` solo cierra uno por uno, a mano.

La clave del aviso es `sha256('reclamo_ml|claim:<cuenta>:<claim>')` y `sha256('devolucion_ml|return:<cuenta>:<return>')`.

### 2. Un 429 de posventa frena a toda la app

En 24 h hubo **464 respuestas 429**: 352 de `/post-purchase/v2…` y 71 de `/orders/search`. `ml_pausar()` guarda una pausa **global** en `ajustes_app.ml_pausa_hasta`, y `ml_esperar_turno()` frena todas las llamadas, incluidas órdenes y envíos. El comentario del freno ya dice que ML limita por aplicación **y por endpoint**.

### 3. La tarjeta de cada cuenta dice "sin traer" aunque el historial terminó

En `app/controladores/integraciones.php`, el `SELECT … FROM cuentas_ml` de la vista no trae `historial_desde` ni `historial_estado`. Por eso `ml_resumen_historial()` recibe `null` y la vista pone "sin traer". En la base, las 11 cuentas tienen `historial_estado = 'terminado'`.

## Lo que hay que hacer

### A. Cerrar solos los avisos de posventa (`app/integraciones/ml_posventa.php`, `ventas_externas.php`)

1. Agrega `cerrar_aviso_auto(string $tipo, string $clave, string $nota): bool`. Calcula la misma clave que `crear_aviso`, pone `atendido = NOW()`, `atendido_por = NULL` y `nota` (por ejemplo `"Cerrado solo: el reclamo se cerró en ML"`), solo si `atendido IS NULL`.
2. En `ml_procesar_reclamo`, si el reclamo ya existía y su estado nuevo es `closed`, cierra su aviso.
3. En devoluciones:
   - Crea el aviso solo si el estado de la devolución sigue activo (`label_generated`, `shipped`, `pending` u otro que no sea final).
   - Si el estado pasa a `cancelled` o `expired`, cierra el aviso solo.
   - Si pasa a `delivered`, **no** lo cierres: deja el aviso con el mensaje "La devolución ya llegó: revísala y recíbela en bodega". El cierre lo hace la recepción en la app.
4. El barrido de cada hora (`ml_cada_hora`) también cierra los avisos de reclamos que ya no están `opened`.
5. **Migración 016, idempotente:** cierra los avisos abiertos cuyos reclamos ya están `closed` y los de devoluciones `cancelled` o `expired`, con la nota `"Cerrado al migrar"`. Usa `SHA2(CONCAT(…), 256)` para emparejar las claves, igual que la función.
6. En Integraciones → Avisos agrega un botón **"Atender seleccionados"** con casillas, más un filtro por cuenta y por tipo. Exige el permiso que ya pide `atender_aviso` y deja nota en la bitácora.

### B. Pausa por familia de endpoint (`app/integraciones/mercadolibre.php`)

1. Clasifica cada ruta en una familia: `post-purchase`, `orders`, `shipments`, `items`, `users` y `otros` (por ejemplo, `ml_familia('/post-purchase/v2/claims/1/returns') === 'post-purchase'`).
2. Un 429 guarda la pausa en `ml_pausa_hasta:<familia>`, no en la global. `ml_esperar_turno()` respeta solo la pausa de su familia, más el cupo global de N por segundo, que no cambia.
3. Conserva la pausa global solo si en 10 segundos llegan 429 de tres familias o más.
4. Agrega un cupo opcional por familia en `ajustes_app` (por ejemplo `ml_llamadas_por_segundo:post-purchase = 1`) y ponle 1 de fábrica a `post-purchase`.
5. En Integraciones → Resumen, muestra los 429 de 24 h por familia y cualquier pausa activa por familia.
6. Pruebas en `tests/prueba_freno_ml.php`:
   - Un 429 en `/post-purchase/…` no frena una llamada a `/orders/…`.
   - Tres familias con 429 sí activan la pausa global.
   - El cupo de `post-purchase` se respeta aunque el global sea mayor.

### C. Historial en la tarjeta (`app/controladores/integraciones.php`)

Agrega `historial_desde, historial_estado` al `SELECT` de `cuentas_ml`. Agrega una prueba de vista: con `historial_estado = 'terminado'`, la tarjeta no dice "sin traer".

## Reglas

- Compatible con PHP 8.0: sin `readonly`, `never`, `enum` ni first-class callables.
- La migración 016 tiene que ser idempotente: `information_schema` y `PREPARE` si cambia el esquema, y `UPDATE … WHERE atendido IS NULL` para los datos. No uses `DELIMITER`.
- No toques `config.php`.
- Corre todas las pruebas con `INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php`. Hoy son 121; deben pasar todas, más las nuevas.
- Haz un commit por parte (A, B, C), con mensajes en español.
