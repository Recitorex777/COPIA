# ML: la importación lee 5,604 publicaciones pero no guarda ninguna (formato de `/items/bulk`)

## Qué pasó en producción (23-dic, cuenta ADICANO)

- `GET /users/{id}/items/search` → 200. Recorrió 58 páginas y `ml_importacion_1_cuenta` = 5604 "leídas".
- `GET /items/bulk?ids=…` → **200** en todas las llamadas.
- Los 58 eventos `importar_publicaciones` quedaron en `hecho`.
- **`publicaciones` no creció**: sigue en 44, todas llegadas por notificaciones (`ml_procesar_item`, que usa `GET /items/{id}`).

Conclusión: la respuesta real de `/items/bulk` no tiene la forma que espera `ml_normalizar_bulk()`, y cada elemento se
descarta en silencio. La documentación de ML dice que en bulk *"la respuesta incluye `id` en el nivel raíz de cada
elemento"*. Lo más probable:
- El elemento trae `body` pero **no trae `code`**. Hoy `code` cae en 0 y el `if ((int)$m['code'] !== 200) continue;` lo salta.
- O el `id` viene en la raíz y no dentro de `body`. Entonces `ml_publicaciones_de_item()` recibe un item sin `id`.

No sabemos la forma exacta porque el log no guarda cuerpos. Por eso la solución debe funcionar con cualquiera de esas
formas y **no volver a fallar en silencio**.

## Cambios

### 1. `ml_normalizar_bulk()` (`app/integraciones/mercadolibre.php`)

Cada elemento debe quedar como `['code' => int, 'body' => array|null, 'id' => string]`:
- **`code`:** usa el que traiga (`code`, `status` o `status_code`). Si no trae ninguno y `body` es un arreglo con
  datos, toma **200**.
- **`body`:** si viene como texto JSON, decodifícalo. Si el elemento no tiene `body` pero sí parece un item (trae
  `id` y `title`, o `id` y `status`), el elemento mismo es el body.
- **`id`:** el de la raíz, o si no hay, `body['id']`. Si `body` no trae `id`, cópialo de la raíz
  (`$body['id'] = $id`).

Acepta también la envoltura `{results: […]}` y el mapa `{ "MLM123": {...} }`, como hoy.

### 2. Respaldo uno por uno (`ml_items_bulk()`)

Si después de normalizar un id pedido no aparece con `code` 200 y `body` útil (con `id` y `title` o `status`),
pídelo solo con `GET /items/{id}` (y `include_attributes=all` en la importación). Si ese también falla, sáltalo y
cuéntalo como error, sin frenar a los demás. Un 401, 429 o 5xx de toda la llamada sigue siendo excepción, sin
multiplicar peticiones.

### 3. Que nunca vuelva a fallar en silencio

- En `ml_procesar_pagina_importacion()` lleva dos contadores por corrida en `ajustes_app`:
  `ml_importacion_{id}_guardadas` (publicaciones guardadas o actualizadas) y `ml_importacion_{id}_errores`.
- Si una página tenía ids pero **no guardó ninguna**, lanza una excepción con un mensaje claro. Así el evento queda
  con error visible en "Eventos con error" y no marca `hecho`. El mensaje debe ser: "Mercado Libre respondió la
  página pero ninguna publicación se pudo leer (formato de /items/bulk)".
- Guarda en `ajustes_app` `ml_bulk_muestra`, **solo las llaves** del primer elemento de la última respuesta bulk y de
  su `body`. Por ejemplo: `raiz: id,code,body · body: id,title,status,…`. Sin valores, para poder diagnosticar.
- En la tarjeta de la cuenta (Integraciones → Resumen) muestra "Importación: terminada · X leídas · Y guardadas · Z
  con error". Si Y = 0 y X > 0, ponlo en rojo.

### 4. Verificación de stock (`ml_stock.php`)

Usa el mismo `ml_items_bulk`, así que hereda la corrección. Revisa que lea `available_quantity` y `variations` aunque
el `id` venga en la raíz.

### 5. Pruebas

En `tests/simuladores/ml_falso.php`, haz que `/items/bulk` pueda responder en tres formas, elegibles por la prueba:
- (a) `[{code, body}]`, la de hoy.
- (b) `[{id, body}]`, sin `code` y con `id` en la raíz.
- (c) `[{id, body sin id}]`.

Pruebas:
- Con cada forma, una importación de 3 publicaciones termina con 3 guardadas.
- Si bulk responde algo ilegible, cae al respaldo `GET /items/{id}` y las guarda igual.
- Si nada se puede leer, el evento queda en error con el mensaje claro, no en `hecho`.
- `ml_bulk_muestra` guarda solo llaves.

Debe seguir siendo compatible con PHP 8.0 y no necesita migración (`ajustes_app` ya existe). Un solo commit:
"ML: /items/bulk acepta la forma real de la respuesta, respaldo uno por uno y la importación ya no falla en silencio".
