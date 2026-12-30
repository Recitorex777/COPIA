# PROMPT · Reclamos por el tema `post_purchase` + prioridad en la cola de eventos

## Contexto (revisado en el servidor el 27-dic-2026, con las 11 cuentas conectadas)

### 1. Los reclamos de ML llegan con el tema `post_purchase`, no con `claims`

- Integraciones muestra: **"Notificaciones de temas sin procesador: post_purchase (ML): 141"**.
- En `eventos_entrantes` hay **194 avisos** con `tema = 'post_purchase'` (CHROME/ADICANO) desde el 23-dic, y **0** con `claims` o `claims_actions`.
- Los `recurso` que manda ML son, por ejemplo:
  - `/post-purchase/v1/claims/5638375222`
  - `/post-purchase/v1/claims/5638375222/actions-history`
- Todos traen `claims/{id}`. Ninguno trae `returns`.
- **Resultado hoy:** el procesador `ml_procesar_reclamo` nunca corre por notificación. Los avisos se descartan a las 24 h (`HORAS_SIN_PROCESADOR`). Los reclamos solo se detectan con el barrido de cada hora (`/post-purchase/v1/claims/search` en `ml_posventa.php`, cron `ml_cada_hora`). Un reclamo urgente puede tardar hasta 1 hora en aparecer en Avisos.

### 2. La cola de eventos es FIFO y las órdenes esperan detrás de ráfagas de publicaciones

- Entre 11:20 y 11:30 llegaron **3,638** avisos, casi todos `user_products` e `items` de la cuenta EDGE: unos 2,000 recursos distintos. Son cambios masivos de publicaciones, no duplicados.
- `procesar_eventos` saca unos **110 por minuto**; el límite es de 200 por vuelta y 40 s.
- La cola llegó a **3,695 pendientes**.
- `tomar_evento()` ordena por `siguiente_intento, id`. Una `orders_v2`, un `shipments` o un reclamo que llega después de la ráfaga espera hasta que se vacíe.
- En modo sombra no afecta el inventario. **En modo real retrasaría Pedidos** (apartar stock, guías, colecta del día), y esa sección es crítica.
- Hay pocos duplicados: `user_products` tiene 2,188 pendientes y 2,047 distintos.

## Lo que hay que hacer

### A. Registrar `post_purchase` (en `app/integraciones/ml_posventa.php`)

1. Junto a los registros de `claims` y `claims_actions`, agrega:
   ```php
   registrar_procesador('ml', 'post_purchase', 'ml_procesar_reclamo');
   ```
2. Revisa que `ml_procesar_reclamo` acepte un recurso con sufijo, por ejemplo `/post-purchase/v1/claims/{id}/actions-history`. `ml_id_reclamo()` ya usa `#claims/(\d+)#`, así que debería funcionar; confírmalo con una prueba.
3. Si el recurso **no** trae `claims/{id}` (por ejemplo, un futuro `/post-purchase/v2/returns/{id}`), regresa `'ignorado'`. Así no truena ni se queda reintentando. Deja un comentario de que se agregará cuando ML lo mande.
4. Pruebas nuevas en `tests/prueba_integraciones.php`:
   - `notificar_ml(1, 'post_purchase', '/post-purchase/v1/claims/5201')` crea el reclamo en `reclamos_ml` y el aviso urgente, igual que con `claims`.
   - Con `/post-purchase/v1/claims/5201/actions-history` actualiza el **mismo** reclamo y no duplica el aviso.
   - Con un recurso sin `claims/` el evento queda `ignorado`, sin error.

### B. Prioridad en la cola (en `app/integraciones/eventos.php` → `tomar_evento()`)

1. Ordena primero por prioridad del tema y luego como ahora:
   ```sql
   ORDER BY CASE
       WHEN origen = 'ml' AND tema IN ('orders_v2','shipments') THEN 0
       WHEN origen = 'ml' AND tema IN ('post_purchase','claims','claims_actions','questions') THEN 1
       WHEN origen = 'woo' AND tema LIKE 'order.%' THEN 0
       WHEN tema IN ('importar_publicaciones','importar_ordenes','importar_productos') THEN 3
       ELSE 2
   END, siguiente_intento, id
   ```
2. Revisa que el índice `estado_intento (estado, siguiente_intento)` siga sirviendo. Si con 4,000 pendientes el `SELECT … FOR UPDATE` tarda más de unos milisegundos, cambia a dos consultas: primero busca un evento de prioridad 0–1, y si no hay, toma el siguiente FIFO. Mide antes y después.
3. Las importaciones van al final a propósito. Son páginas largas y no deben frenar órdenes ni reclamos.

### C. Juntar avisos repetidos del mismo recurso (en `procesar_eventos()`)

1. Al terminar bien un evento `items`, `user_products` o `user_products_families`, marca como `ignorado` los **otros pendientes** con el mismo `origen`, `cuenta_ml_id`, `tema` y `recurso` que llegaron **antes** de que empezara a procesarse (`recibido <= hora de inicio`). Pon el error `"Duplicado: ya se procesó el evento #ID"`.
2. **No** lo hagas para `orders_v2`, `shipments` ni reclamos. Cada aviso de esos puede traer un cambio de estado que importa.
3. Prueba: con 3 avisos `items` del mismo MLM pendientes, la vuelta llama a ML **una vez** y los otros 2 quedan `ignorado` con el texto de duplicado.

### D. Que se vea en Integraciones

En el Resumen, debajo de "eventos por procesar", muestra el desglose de pendientes por tema (los 5 con más) y la antigüedad del más viejo de prioridad 0–1, por ejemplo: *"Órdenes y envíos: 3 pendientes · el más viejo hace 40 s"*. Si una orden lleva más de 10 minutos esperando, ponlo en rojo. Nada debe fallar en silencio.

## Reglas

- Compatible con **PHP 8.0**: sin `readonly`, `never`, `enum` ni first-class callables.
- **No requiere migración.** Si al final ves que sí, debe ser idempotente (`information_schema` + `PREPARE`).
- No cambies `ESPERAS_EVENTO_MIN`, `MAX_INTENTOS_EVENTO` ni `HORAS_SIN_PROCESADOR`.
- No toques `config.php`.
- Corre todas las pruebas: `INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php`. Hoy son 115; deben pasar todas más las nuevas.
- Un commit por parte (A, B, C, D), con mensajes en español.
